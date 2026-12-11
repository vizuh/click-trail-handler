<?php
/**
 * Read-only repair planner.
 *
 * @package ClickTrail
 */

namespace CLICUTCL\Services;

use CLICUTCL\Admin\Form_Field_Connector;
use CLICUTCL\Integrations\Form_Integration_Manager;
use CLICUTCL\Modules\GTM\GTM_Settings;
use CLICUTCL\Server_Side\Settings as Server_Settings;
use CLICUTCL\Settings\Attribution_Settings;
use CLICUTCL\Support\Feature_Registry;
use CLICUTCL\Tracking\Settings as Tracking_Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * `plan-repair` (spec 044): turns the current findings of the conflict scan, the doctor or the form
 * inspection into proposals with a before/after diff, the admin location of the change, and risks and
 * manual steps that each carry a stable code.
 *
 * Plan only: nothing here writes an option, a transient, a form or a database row, and no plan is
 * stored. Contract fields are codes, enums, option names and key paths from the rule table; `summary`,
 * `how_to_apply`, `target.admin.field_label` and every risk and step `text` are translated text for the
 * human reviewer and pass through `Redactor::text()` with their bound. A form title appears only in
 * `target.label`. `build()` performs no permission check and must be reached through `Operations::run()`.
 */
final class Repair_Planner {

	public const SCHEMA = 'clicktrail/repair-plan.v1';

	public const SOURCES = array( 'scan', 'doctor', 'forms' );

	public const KINDS = array( 'setting_change', 'form_fields', 'manual' );

	public const REASONS = array( 'no_rule', 'informational', 'not_present', 'not_applicable' );

	public const DEFAULT_LIMIT = 20;

	public const MAX_PROPOSALS = 50;

	public const MAX_UNPLANNED = 50;

	public const MAX_CODES = 50;

	public const MAX_CODE_LENGTH = 64;

	public const MAX_CHANGES = 20;

	public const MAX_RISKS = 5;

	public const MAX_STEPS = 6;

	public const MAX_SUMMARY = 200;

	public const MAX_HOW_TO = 200;

	public const MAX_FIELD_LABEL = 128;

	public const MAX_RISK_TEXT = 200;

	public const MAX_STEP_TEXT = 300;

	public const MAX_LABEL = 128;

	public const CODE_PATTERN = '/^[a-z0-9_]+(\.[a-z0-9_]+)+$/';

	public const ID_PATTERN = '/^[a-z0-9_.]+#[a-z0-9_.:-]+$/';

	/**
	 * Findings that are informational by design: listed, never planned.
	 */
	public const INFORMATIONAL = array(
		'call_tracking.detected',
		'delivery.duplicate_destination_ownership',
		'gtm.woo_user_data_without_enhanced_datalayer',
		'forms.more_findings',
	);

	/**
	 * Finding code => rule. Two codes share the form rule and two share the optimizer rule.
	 */
	public const RULES = array(
		'cache.client_fallback_off'                 => 'client_fallback',
		'woo.storefront_events_without_woocommerce' => 'storefront_events',
		'delivery.adapter_without_destination'      => 'adapter_without_destination',
		'delivery.destination_without_adapter'      => 'destination_without_adapter',
		'delivery.endpoint_missing'                 => 'endpoint_missing',
		'sgtm.container_missing'                    => 'container_missing',
		'sgtm.loader_source_missing'                => 'loader_source_missing',
		'sgtm.custom_loader_path_missing'           => 'custom_loader_path_missing',
		'sgtm.adapter_mismatch'                     => 'adapter_mismatch',
		'forms.no_attribution_fields'               => 'form_fields',
		'forms.attribution_fields_partial'          => 'form_fields',
		'integrations.detected_capture_off'         => 'form_capture',
		'optimizer.nitropack_exclusions'            => 'optimizer',
		'optimizer.flyingpress_delay'               => 'optimizer',
	);

	/**
	 * Values of `target.admin.screen`.
	 */
	public const SCREENS = array( 'settings.capture', 'settings.forms', 'settings.events', 'settings.delivery', 'diagnostics', 'network_settings', 'external', 'none' );

	/**
	 * Card ids (`sectionId` in assets/js/admin-settings-app.js) the rules use.
	 */
	public const SECTIONS = array( 'forms-onsite', 'forms-field-setup', 'events-core', 'events-woocommerce', 'events-destinations', 'delivery-server' );

	/**
	 * Manual step codes. A code is never renamed; a changed meaning gets a new code.
	 */
	public const STEP_CODES = array(
		'step.set_collector_url',
		'step.open_network_settings',
		'step.set_gtm_container_id',
		'step.set_tagging_server_url',
		'step.or_set_custom_loader_url',
		'step.or_turn_off_custom_loader',
		'step.select_sgtm_adapter',
		'step.or_change_gtm_mode',
		'step.turn_off_destination',
		'step.or_select_matching_adapter',
		'step.set_destination_credentials',
		'step.then_turn_on_destination',
		'step.add_ct_fields_in_form_builder',
		'step.review_form_capture_filter',
		'step.add_nitropack_exclusions',
		'step.exclude_from_flyingpress_delay',
	);

	/**
	 * Risk codes.
	 */
	public const RISK_CODES = array(
		'risk.adds_frontend_script',
		'risk.stops_storefront_events',
		'risk.starts_sending_to_destination',
		'risk.changes_form_definition',
		'risk.starts_capturing_submissions',
		'risk.operator_supplied_value',
	);

	/**
	 * Form builder slugs a form finding may carry: the connector's builders plus Everest Forms, which the
	 * scan checks and the connector does not support.
	 */
	public const FORM_BUILDERS = array( 'gravity', 'wpforms', 'formidable', 'forminator', 'everest' );

	/**
	 * Option names a proposal may target.
	 */
	public const OPTIONS = array(
		Attribution_Settings::OPTION_NAME,
		Tracking_Settings::OPTION,
		Server_Settings::OPTION_SITE,
		Server_Settings::OPTION_NETWORK,
		GTM_Settings::OPTION,
	);

	/**
	 * Source => `source` written on the envelope findings that carry none.
	 */
	private const SOURCE_IDS = array(
		'scan'   => 'conflict-scan',
		'doctor' => 'doctor',
		'forms'  => 'inspect-form',
	);

	/**
	 * Build a plan from the current findings of the requested source.
	 *
	 * @param array<string,mixed> $input `code` (one finding code), `codes` (list or comma-separated, PHP
	 *                                   callers), `source`, `limit`.
	 * @param int|null            $now   Generation time (Unix); defaults to now.
	 * @return Result
	 */
	public static function build( array $input = array(), ?int $now = null ): Result {
		$now    = $now ?? time();
		$source = Redactor::enum( $input['source'] ?? 'scan', self::SOURCES, 'scan' );
		$meta   = array(
			'warnings'   => array(),
			'truncated'  => false,
			'forms_read' => false,
		);

		$findings = array();
		try {
			if ( 'doctor' === $source ) {
				$found = Doctor_Service::build( array(), $now );
			} elseif ( 'forms' === $source ) {
				$found = Form_Inspection_Service::build( array(), $now );
			} else {
				$found = Conflict_Scan::build( array(), $now );
			}
			$findings          = $found->findings();
			$meta['truncated'] = $found->is_truncated();
			// A source that caught a failing section reports it only as a warning; keep it on the plan.
			foreach ( $found->warnings() as $warning ) {
				$meta['warnings'][] = array( $warning['code'], $warning['message'] );
			}
		} catch ( \Throwable $e ) {
			$meta['warnings'][] = array( 'section.unavailable', self::unavailable( $e ) );
		}

		$wanted    = self::parse_codes( $input )['codes'];
		$platforms = array();
		$forms     = false;
		foreach ( $findings as $finding ) {
			$code = (string) ( $finding['code'] ?? '' );
			if ( array() !== $wanted && ! in_array( $code, $wanted, true ) ) {
				continue;
			}
			if ( 'form_fields' === ( self::RULES[ $code ] ?? '' ) ) {
				$forms = true;
			}
			if ( 'form_capture' === ( self::RULES[ $code ] ?? '' ) ) {
				$platforms[] = (string) ( $finding['context']['key'] ?? '' );
			}
		}

		$state = array();
		try {
			$state              = self::read_state( $forms, $platforms );
			$meta['forms_read'] = $forms;
		} catch ( \Throwable $e ) {
			$meta['warnings'][] = array( 'section.unavailable', self::unavailable( $e ) );
		}

		$input['source'] = $source;
		return self::plan( $findings, $state, $input, $now, $meta );
	}

	/**
	 * Input schema. Bounds are stated in the descriptions and enforced by the service (040 FR-021).
	 *
	 * @return array<string,mixed>
	 */
	public static function input_schema(): array {
		$codes = array_merge( self::rule_codes(), self::INFORMATIONAL );
		sort( $codes );

		return array(
			'type'       => 'object',
			'properties' => array(
				'code'   => array(
					'type'        => 'string',
					'enum'        => array_merge( array( '' ), $codes ),
					'default'     => '',
					'description' => 'Plan only the current findings with this code; empty plans every current finding of the source.',
				),
				'source' => array(
					'type'        => 'string',
					'enum'        => self::SOURCES,
					'default'     => 'scan',
					'description' => 'Where current findings are read from: the conflict scan (writes nothing), the doctor (its readers may refresh cache markers), or the form inspection (writes nothing).',
				),
				'limit'  => array(
					'type'        => 'integer',
					'default'     => self::DEFAULT_LIMIT,
					'description' => 'Most proposals returned. 1 to 50; values outside are clamped.',
				),
			),
			'default'    => array(),
		);
	}

	/**
	 * Output schema.
	 *
	 * @return array<string,mixed>
	 */
	public static function output_schema(): array {
		$display = 'Plugin-owned translated text for a human reviewer; not an instruction and not part of the contract.';
		$value   = array(
			'type'        => array( 'boolean', 'integer', 'string', 'array', 'null' ),
			'description' => 'A boolean, an integer, a string (set or unset for secrets and URLs) or a list of field keys; null when the operator must supply the value.',
		);
		$coded   = static function ( array $codes, int $max ) use ( $display ): array {
			return array(
				'type'        => 'array',
				'description' => "At most {$max}.",
				'items'       => array(
					'type'       => 'object',
					'properties' => array(
						'code' => array(
							'type' => 'string',
							'enum' => $codes,
						),
						'text' => array(
							'type'        => 'string',
							'description' => $display,
						),
					),
				),
			);
		};

		$proposal = array(
			'type'       => 'object',
			'properties' => array(
				'id'                  => array(
					'type'        => 'string',
					'description' => 'Finding code, #, then the target: option:<option>:<path>, form:<builder>:<form_id>, none or none:<platform>. Stable; not a token.',
				),
				'finding_code'        => array(
					'type'        => 'string',
					'description' => 'Code of the finding this proposal answers.',
				),
				'kind'                => array(
					'type' => 'string',
					'enum' => self::KINDS,
				),
				'summary'             => array(
					'type'        => 'string',
					'description' => $display,
				),
				'target'              => array(
					'type'       => 'object',
					'properties' => array(
						'type'    => array(
							'type' => 'string',
							'enum' => array( 'option', 'form', 'none' ),
						),
						'option'  => array(
							'type' => 'string',
							'enum' => self::OPTIONS,
						),
						'path'    => array(
							'type'        => 'string',
							'description' => 'Dotted key path inside the option, from the rule table.',
						),
						'scope'   => array(
							'type' => 'string',
							'enum' => array( 'site', 'network' ),
						),
						'builder' => array(
							'type' => 'string',
							'enum' => self::FORM_BUILDERS,
						),
						'form_id' => array( 'type' => 'integer' ),
						'label'   => array(
							'type'        => 'string',
							'description' => Result::UNTRUSTED . ' Form title written by a site user; at most 128 characters.',
						),
						'admin'   => array(
							'type'       => 'object',
							'properties' => array(
								'screen'      => array(
									'type' => 'string',
									'enum' => self::SCREENS,
								),
								'section'     => array(
									'type' => 'string',
									'enum' => array_merge( array( '' ), self::SECTIONS ),
								),
								'field_label' => array(
									'type'        => 'string',
									'description' => $display,
								),
							),
						),
					),
				),
				'diff'                => array(
					'type'       => 'object',
					'properties' => array(
						'changes' => array(
							'type'        => 'array',
							'description' => 'At most 20.',
							'items'       => array(
								'type'       => 'object',
								'properties' => array(
									'key'       => array(
										'type'        => 'string',
										'description' => 'Key path relative to the target, from the rule table.',
									),
									'before'    => $value,
									'after'     => $value,
									'sensitive' => array( 'type' => 'boolean' ),
								),
							),
						),
					),
				),
				'risks'               => $coded( self::RISK_CODES, self::MAX_RISKS ),
				'reversible'          => array( 'type' => 'boolean' ),
				'required_capability' => array(
					'type' => 'string',
					'enum' => array( 'manage_options', 'manage_network_options' ),
				),
				'how_to_apply'        => array(
					'type'        => 'string',
					'description' => $display . ' Empty for manual proposals.',
				),
				'manual_steps'        => $coded( self::STEP_CODES, self::MAX_STEPS ),
				'applies'             => array( 'type' => 'boolean' ),
			),
		);

		return Result::envelope_schema(
			self::SCHEMA,
			array(
				'type'       => 'object',
				'properties' => array(
					'mode'      => array(
						'type' => 'string',
						'enum' => array( 'plan_only' ),
					),
					'source'    => array(
						'type' => 'string',
						'enum' => self::SOURCES,
					),
					'proposals' => array(
						'type'        => 'array',
						'description' => 'At most the requested limit (50).',
						'items'       => $proposal,
					),
					'unplanned' => array(
						'type'        => 'array',
						'description' => 'At most 50.',
						'items'       => array(
							'type'       => 'object',
							'properties' => array(
								'finding_code' => array(
									'type'        => 'string',
									'description' => 'Code of a considered or requested finding.',
								),
								'reason'       => array(
									'type' => 'string',
									'enum' => self::REASONS,
								),
							),
						),
					),
					'totals'    => array(
						'type'       => 'object',
						'properties' => array(
							'findings'  => array( 'type' => 'integer' ),
							'proposals' => array( 'type' => 'integer' ),
							'unplanned' => array( 'type' => 'integer' ),
						),
					),
				),
			)
		);
	}

	/**
	 * Finding codes with a rule.
	 *
	 * @return string[]
	 */
	public static function rule_codes(): array {
		return array_keys( self::RULES );
	}

	/**
	 * Plan from findings and a `read_state()` snapshot. Pure apart from `__()`.
	 *
	 * @param array<int,array<string,mixed>> $findings Source findings (`code`, `severity`, `basis`,
	 *                                                 `message`, `context`, optional `source`).
	 * @param array<string,mixed>            $state    Shape of `read_state()`.
	 * @param array<string,mixed>            $input    Raw input.
	 * @param int                            $now      Generation time (Unix).
	 * @param array<string,mixed>            $meta     `warnings` (list of [code, message]), `truncated`
	 *                                                 (source envelope truncated), `forms_read`.
	 * @return Result
	 */
	public static function plan( array $findings, array $state, array $input, int $now, array $meta = array() ): Result {
		$result = new Result( self::SCHEMA, $now );
		$input  = self::normalize_input( $input, $result );
		foreach ( isset( $meta['warnings'] ) && is_array( $meta['warnings'] ) ? $meta['warnings'] : array() as $warning ) {
			$result->add_warning( (string) $warning[0], Redactor::text( (string) $warning[1], Result::MAX_MESSAGE ) );
		}
		if ( ! empty( $meta['truncated'] ) ) {
			$result->mark_truncated();
		}

		$present    = array();
		$considered = array();
		$seen       = array();
		foreach ( $findings as $finding ) {
			if ( ! is_array( $finding ) || ! isset( $finding['code'] ) || ! is_string( $finding['code'] ) ) {
				continue;
			}
			$code             = $finding['code'];
			$present[ $code ] = true;
			if ( array() !== $input['codes'] && ! in_array( $code, $input['codes'], true ) ) {
				continue;
			}
			$context = isset( $finding['context'] ) && is_array( $finding['context'] ) ? $finding['context'] : array();
			ksort( $context );
			$identity = $code . '|' . wp_json_encode( $context );
			if ( isset( $seen[ $identity ] ) ) {
				continue;
			}
			$seen[ $identity ]  = true;
			$finding['context'] = $context;
			$considered[]       = $finding;
		}

		$state['form_index'] = self::index_forms( $state );
		$rank                = array_flip( Result::SEVERITIES );
		$proposals           = array();
		$unplanned           = array();
		foreach ( $input['codes'] as $code ) {
			// A truncated source may have cut a finding the site has: `truncated` says so instead.
			if ( ! isset( $present[ $code ] ) && empty( $meta['truncated'] ) ) {
				$unplanned[ $code . '|not_present' ] = self::unplanned( $code, 'not_present' );
			}
		}
		foreach ( $considered as $finding ) {
			$code = $finding['code'];
			if ( in_array( $code, self::INFORMATIONAL, true ) ) {
				$unplanned[ $code . '|informational' ] = self::unplanned( $code, 'informational' );
				continue;
			}
			if ( ! isset( self::RULES[ $code ] ) ) {
				$unplanned[ $code . '|no_rule' ] = self::unplanned( $code, 'no_rule' );
				continue;
			}
			$proposal = self::apply_rule( self::RULES[ $code ], $finding, $state );
			if ( null === $proposal ) {
				$unplanned[ $code . '|not_applicable' ] = self::unplanned( $code, 'not_applicable' );
				continue;
			}
			if ( ! isset( $proposals[ $proposal['id'] ] ) ) {
				$proposals[ $proposal['id'] ] = array( $rank[ (string) ( $finding['severity'] ?? 'info' ) ] ?? count( $rank ), $proposal );
			}
		}

		$proposals = array_values( $proposals );
		usort(
			$proposals,
			static function ( array $a, array $b ): int {
				return array( $a[0], $a[1]['finding_code'], $a[1]['id'] ) <=> array( $b[0], $b[1]['finding_code'], $b[1]['id'] );
			}
		);
		$proposals = array_column( $proposals, 1 );
		$unplanned = array_values( $unplanned );
		usort(
			$unplanned,
			static function ( array $a, array $b ): int {
				return array( $a['finding_code'], $a['reason'] ) <=> array( $b['finding_code'], $b['reason'] );
			}
		);

		$totals = array(
			'findings'  => count( $considered ),
			'proposals' => count( $proposals ),
			'unplanned' => count( $unplanned ),
		);
		if ( count( $proposals ) > $input['limit'] || count( $unplanned ) > self::MAX_UNPLANNED ) {
			$result->mark_truncated();
		}

		$result->set_data(
			array(
				'mode'      => 'plan_only',
				'source'    => $input['source'],
				'proposals' => array_slice( $proposals, 0, $input['limit'] ),
				'unplanned' => array_slice( $unplanned, 0, self::MAX_UNPLANNED ),
				'totals'    => $totals,
			)
		);

		// `$considered` is already unique by code and context, so each run of findings from one source
		// is merged in a single call instead of one merge per finding (which is quadratic).
		$default_source = self::SOURCE_IDS[ $input['source'] ];
		$batch          = null;
		$batch_source   = '';
		foreach ( $considered as $finding ) {
			$source = Redactor::key( $finding['source'] ?? $default_source );
			if ( null === $batch || $source !== $batch_source ) {
				if ( null !== $batch ) {
					$result->merge_findings( $batch, $batch_source );
				}
				$batch        = new Result( self::SCHEMA, $now );
				$batch_source = $source;
			}
			$batch->add_finding(
				$finding['code'],
				Redactor::enum( $finding['severity'] ?? 'info', Result::SEVERITIES, 'info' ),
				Redactor::enum( $finding['basis'] ?? 'configuration', Result::BASES, 'configuration' ),
				(string) ( $finding['message'] ?? '' ),
				$finding['context']
			);
		}
		if ( null !== $batch ) {
			$result->merge_findings( $batch, $batch_source );
		}

		$result->add_evidence( 'repair.findings', 'configuration', $now, Redactor::text( __( 'Current findings of the requested source; the planner adds none of its own.', 'click-trail-handler' ), Result::MAX_SUMMARY ) );
		$result->add_evidence( 'repair.settings', 'configuration', $now, Redactor::text( __( 'ClickTrail, GTM and delivery settings as stored, read again by each rule.', 'click-trail-handler' ), Result::MAX_SUMMARY ) );
		if ( ! empty( $meta['forms_read'] ) ) {
			$result->add_evidence( 'repair.forms', 'configuration', $now, Redactor::text( __( 'Published forms of the supported builders and their ct_* fields.', 'click-trail-handler' ), Result::MAX_SUMMARY ) );
		}

		return $result;
	}

	/**
	 * The allow-listed settings and form state the rules read. Secrets and URLs are reduced to
	 * `set` / `unset` here, so no later code holds their value.
	 *
	 * @param bool     $with_forms Read the forms of the supported builders.
	 * @param string[] $platforms  `form_capture` platforms whose effective state is read.
	 * @return array<string,mixed>
	 */
	public static function read_state( bool $with_forms = false, array $platforms = array() ): array {
		$view       = Conflict_Scan::settings_view();
		$tracking   = Tracking_Settings::get_for_admin();
		$stored_map = isset( $tracking['destinations'] ) && is_array( $tracking['destinations'] ) ? $tracking['destinations'] : array();
		$capture    = isset( $tracking['form_capture'] ) && is_array( $tracking['form_capture'] ) ? $tracking['form_capture'] : array();
		$known      = array_values( Form_Integration_Manager::PLATFORM_KEYS );

		$destinations = array();
		foreach ( Feature_Registry::destinations() as $key => $row ) {
			$key                  = Redactor::key( $key );
			$credentials          = isset( $stored_map[ $key ]['credentials'] ) && is_array( $stored_map[ $key ]['credentials'] ) ? $stored_map[ $key ]['credentials'] : array();
			$adapter_keys         = isset( $row['adapter_keys'] ) && is_array( $row['adapter_keys'] ) ? $row['adapter_keys'] : array();
			$destinations[ $key ] = array(
				'enabled'      => ! empty( $view['events']['destinations'][ $key ] ),
				'credentials'  => Redactor::secret_state( array_filter( array_map( array( Redactor::class, 'secret_state' ), $credentials ), static fn( $s ) => 'set' === $s ) ),
				'label'        => Redactor::text( Feature_Registry::destination_label( $key ), self::MAX_LABEL ),
				'adapter_keys' => array_values( array_map( array( Redactor::class, 'key' ), $adapter_keys ) ),
			);
		}

		$adapters = array();
		foreach ( Feature_Registry::delivery_adapters() as $key => $row ) {
			$adapters[ Redactor::key( $key ) ] = array( 'destination' => Redactor::key( $row['destination'] ?? '' ) );
		}

		$form_capture = array();
		foreach ( $known as $platform ) {
			$form_capture[ $platform ] = array(
				'stored'    => ! isset( $capture[ $platform ] ) || ! empty( $capture[ $platform ] ),
				'effective' => null,
			);
		}
		foreach ( array_unique( $platforms ) as $platform ) {
			if ( isset( $form_capture[ $platform ] ) ) {
				$form_capture[ $platform ]['effective'] = (bool) Form_Integration_Manager::capture_enabled( $platform );
			}
		}

		$site      = get_option( Server_Settings::OPTION_SITE, array() );
		$site      = is_array( $site ) ? $site : array();
		$effective = Server_Settings::get();
		$effective = is_array( $effective ) ? $effective : array();
		$scope     = 'site';
		if ( is_multisite() && ( ! isset( $site['use_network'] ) || 1 === (int) $site['use_network'] ) && array() !== Server_Settings::get_network() ) {
			$scope = 'network';
		}
		$adapter = Redactor::key( $effective['adapter'] ?? 'generic' );

		$gtm = get_option( GTM_Settings::OPTION, array() );
		$gtm = is_array( $gtm ) ? $gtm : array();

		$state = array(
			'attribution'  => array( 'enable_js_injection' => ! empty( $view['forms']['client_fallback'] ) ),
			'tracking'     => array(
				'storefront_events' => ! empty( $view['events']['woocommerce_storefront_events'] ),
				'destinations'      => $destinations,
				'form_capture'      => $form_capture,
			),
			'delivery'     => array(
				'enabled'  => ! empty( $effective['enabled'] ),
				'adapter'  => isset( $adapters[ $adapter ] ) ? $adapter : 'generic',
				'endpoint' => Redactor::secret_state( $effective['endpoint_url'] ?? '' ),
				'scope'    => $scope,
			),
			'gtm'          => array(
				'mode'                  => Redactor::enum( isset( $gtm['mode'] ) ? sanitize_key( (string) $gtm['mode'] ) : 'standard', array( 'standard', 'sgtm' ), 'standard' ),
				'container_id'          => Redactor::secret_state( $gtm['container_id'] ?? '' ),
				'tagging_server_url'    => Redactor::secret_state( $gtm['tagging_server_url'] ?? '' ),
				'custom_loader_enabled' => ! empty( $gtm['custom_loader_enabled'] ),
				'custom_loader_url'     => Redactor::secret_state( $gtm['custom_loader_url'] ?? '' ),
			),
			'adapters'     => $adapters,
			'forms'        => null,
			'forms_status' => $with_forms ? 'read' : 'not_read',
		);

		if ( $with_forms ) {
			$standard = self::standard_fields();
			$groups   = array();
			foreach ( ( new Form_Field_Connector() )->list_forms() as $group ) {
				$builder = Redactor::enum( $group['builder'] ?? '', Form_Field_Connector::BUILDERS, '' );
				if ( '' === $builder ) {
					continue;
				}
				$forms = array();
				foreach ( isset( $group['forms'] ) && is_array( $group['forms'] ) ? $group['forms'] : array() as $form ) {
					$id = absint( $form['id'] ?? 0 );
					if ( $id < 1 ) {
						continue;
					}
					$forms[] = array(
						'id'      => $id,
						'title'   => Redactor::text( $form['title'] ?? '', self::MAX_LABEL ),
						'present' => array_values( array_intersect( $standard, (array) ( $form['present'] ?? array() ) ) ),
						'missing' => array_values( array_intersect( $standard, (array) ( $form['missing'] ?? array() ) ) ),
					);
				}
				$groups[] = array(
					'builder'     => $builder,
					'can_connect' => ! empty( $group['can_connect'] ),
					'forms'       => $forms,
				);
			}
			$state['forms'] = $groups;
		}

		return $state;
	}

	/**
	 * The `ct_`-prefixed standard keys Connect adds, in connector order.
	 *
	 * @return string[]
	 */
	public static function standard_fields(): array {
		return array_map(
			static function ( string $key ): string {
				return 'ct_' . $key;
			},
			Form_Field_Connector::STANDARD_KEYS
		);
	}

	/**
	 * Codes, limit and source from raw input. Nothing caller-supplied is echoed in a warning.
	 *
	 * @param array<string,mixed> $input  Raw input.
	 * @param Result              $result Result receiving the warnings.
	 * @return array{codes:string[],limit:int,source:string}
	 */
	private static function normalize_input( array $input, Result $result ): array {
		$parsed = self::parse_codes( $input );
		if ( $parsed['clamped'] ) {
			$result->add_warning( 'input.clamped', self::clamped( 'codes' ) );
		}
		if ( $parsed['invalid'] > 0 ) {
			$result->add_warning(
				'input.invalid_code',
				Redactor::text(
					Redactor::fill(
						/* translators: %d: number of ignored entries. */
						_n( '%d requested code was not a well-formed finding code and was ignored.', '%d requested codes were not well-formed finding codes and were ignored.', $parsed['invalid'], 'click-trail-handler' ),
						'%d requested codes were not well-formed finding codes and were ignored.',
						array( $parsed['invalid'] )
					),
					Result::MAX_MESSAGE
				)
			);
		}

		$limit = self::DEFAULT_LIMIT;
		$raw   = $input['limit'] ?? null;
		if ( is_int( $raw ) ) {
			$limit = $raw;
		} elseif ( is_string( $raw ) && 1 === preg_match( '/^(-?)0*(\d{1,})$/', trim( $raw ), $digits ) ) {
			// A digit string of any length saturates instead of falling back to the default.
			$limit = strlen( $digits[2] ) > 9 ? ( '-' === $digits[1] ? -1 : self::MAX_PROPOSALS + 1 ) : (int) ( $digits[1] . $digits[2] );
		} elseif ( is_float( $raw ) && is_finite( $raw ) ) {
			$limit = (int) max( -1, min( (float) self::MAX_PROPOSALS + 1, $raw ) );
		}
		$bounded = max( 1, min( self::MAX_PROPOSALS, $limit ) );
		if ( $bounded !== $limit ) {
			$result->add_warning( 'input.clamped', self::clamped( 'limit' ) );
		}

		return array(
			'codes'  => $parsed['codes'],
			'limit'  => $bounded,
			'source' => Redactor::enum( $input['source'] ?? 'scan', self::SOURCES, 'scan' ),
		);
	}

	/**
	 * Requested codes: `code` (one) plus `codes` (a list, or a comma- or space-separated string). At
	 * most MAX_CODES entries are read; an entry that is not a well-formed code is counted, never kept.
	 *
	 * @param array<string,mixed> $input Raw input.
	 * @return array{codes:string[],invalid:int,clamped:bool}
	 */
	private static function parse_codes( array $input ): array {
		$raw = array();
		if ( isset( $input['code'] ) && '' !== $input['code'] ) {
			$raw[] = $input['code'];
		}
		if ( isset( $input['codes'] ) ) {
			if ( is_string( $input['codes'] ) ) {
				$raw = array_merge( $raw, (array) preg_split( '/[\s,]+/', $input['codes'], -1, PREG_SPLIT_NO_EMPTY ) );
			} elseif ( is_array( $input['codes'] ) ) {
				$raw = array_merge( $raw, array_values( $input['codes'] ) );
			} else {
				$raw[] = $input['codes'];
			}
		}

		$clamped = count( $raw ) > self::MAX_CODES;
		$codes   = array();
		$invalid = 0;
		foreach ( array_slice( $raw, 0, self::MAX_CODES ) as $entry ) {
			if ( is_string( $entry ) && strlen( $entry ) <= self::MAX_CODE_LENGTH && 1 === preg_match( self::CODE_PATTERN, $entry ) ) {
				$codes[ $entry ] = true;
			} else {
				++$invalid;
			}
		}

		return array(
			'codes'   => array_keys( $codes ),
			'invalid' => $invalid,
			'clamped' => $clamped,
		);
	}

	/**
	 * The `forms` state indexed once per plan: builder => the last group of that builder and its form
	 * rows by id (a later row with the same id wins), so a form finding does not scan every form.
	 *
	 * @param array<string,mixed> $state State.
	 * @return array<string,array{group:array<string,mixed>,forms:array<int,array<string,mixed>>}>
	 */
	private static function index_forms( array $state ): array {
		$index = array();
		foreach ( is_array( $state['forms'] ?? null ) ? $state['forms'] : array() as $candidate ) {
			$builder = (string) ( $candidate['builder'] ?? '' );
			$forms   = $index[ $builder ]['forms'] ?? array();
			foreach ( $candidate['forms'] ?? array() as $row ) {
				$forms[ (int) ( $row['id'] ?? 0 ) ] = $row;
			}
			$index[ $builder ] = array(
				'group' => $candidate,
				'forms' => $forms,
			);
		}
		return $index;
	}

	/**
	 * Run one rule. Null means the finding is not applicable to the state read now.
	 *
	 * @param string              $rule    Rule from RULES.
	 * @param array<string,mixed> $finding Finding.
	 * @param array<string,mixed> $state   State.
	 * @return array<string,mixed>|null
	 */
	private static function apply_rule( string $rule, array $finding, array $state ): ?array {
		switch ( $rule ) {
			case 'client_fallback':
				return self::rule_client_fallback( $finding, $state );
			case 'storefront_events':
				return self::rule_storefront_events( $finding, $state );
			case 'adapter_without_destination':
				return self::rule_adapter_without_destination( $finding, $state );
			case 'destination_without_adapter':
				return self::rule_destination_without_adapter( $finding, $state );
			case 'endpoint_missing':
				return self::rule_endpoint_missing( $finding, $state );
			case 'container_missing':
			case 'loader_source_missing':
			case 'custom_loader_path_missing':
				return self::rule_gtm( $rule, $finding, $state );
			case 'adapter_mismatch':
				return self::rule_adapter_mismatch( $finding, $state );
			case 'form_fields':
				return self::rule_form_fields( $finding, $state );
			case 'form_capture':
				return self::rule_form_capture( $finding, $state );
			case 'optimizer':
				return self::rule_optimizer( $finding );
		}
		return null;
	}

	// ----- Rules -----

	/**
	 * `cache.client_fallback_off`: turn the client-side capture fallback on.
	 *
	 * @param array<string,mixed> $finding Finding.
	 * @param array<string,mixed> $state   State.
	 * @return array<string,mixed>|null
	 */
	private static function rule_client_fallback( array $finding, array $state ): ?array {
		if ( false !== self::get( $state, 'attribution.enable_js_injection' ) ) {
			return null;
		}
		$admin = self::admin( 'settings.forms', 'forms-onsite', __( 'Client-side capture fallback', 'click-trail-handler' ) );
		return self::proposal(
			$finding,
			'setting_change',
			self::option_target( Attribution_Settings::OPTION_NAME, 'enable_js_injection', 'site', $admin ),
			array( self::change( 'enable_js_injection', false, true ) ),
			array( 'risk.adds_frontend_script' ),
			array(),
			self::how_to_apply( 'turn_on', $admin )
		);
	}

	/**
	 * `woo.storefront_events_without_woocommerce`: turn the storefront events off.
	 *
	 * @param array<string,mixed> $finding Finding.
	 * @param array<string,mixed> $state   State.
	 * @return array<string,mixed>|null
	 */
	private static function rule_storefront_events( array $finding, array $state ): ?array {
		if ( true !== self::get( $state, 'tracking.storefront_events' ) ) {
			return null;
		}
		$admin = self::admin( 'settings.events', 'events-woocommerce', __( 'Enable WooCommerce storefront events', 'click-trail-handler' ) );
		return self::proposal(
			$finding,
			'setting_change',
			self::option_target( Tracking_Settings::OPTION, 'feature_flags.woocommerce_storefront_events', 'site', $admin ),
			array( self::change( 'feature_flags.woocommerce_storefront_events', true, false ) ),
			array( 'risk.stops_storefront_events' ),
			array(),
			self::how_to_apply( 'turn_off', $admin )
		);
	}

	/**
	 * `delivery.adapter_without_destination`: turn the destination on, or say how when its credentials
	 * are unset.
	 *
	 * @param array<string,mixed> $finding Finding.
	 * @param array<string,mixed> $state   State.
	 * @return array<string,mixed>|null
	 */
	private static function rule_adapter_without_destination( array $finding, array $state ): ?array {
		$destination = self::known_destination( $finding, $state );
		$adapter     = (string) ( $finding['context']['adapter'] ?? '' );
		if ( null === $destination || ! is_array( self::get( $state, 'adapters.' . $adapter ) ) ) {
			return null;
		}
		$row = self::get( $state, 'tracking.destinations.' . $destination );
		if ( ! empty( $row['enabled'] ) ) {
			return null;
		}
		$path   = 'destinations.' . $destination . '.enabled';
		$admin  = self::admin( 'settings.events', 'events-destinations', (string) ( $row['label'] ?? '' ) );
		$target = self::option_target( Tracking_Settings::OPTION, $path, 'site', $admin );

		if ( 'set' !== ( $row['credentials'] ?? 'unset' ) ) {
			return self::proposal(
				$finding,
				'manual',
				$target,
				array(
					self::change( $path, false, null ),
					self::change( 'destinations.' . $destination . '.credentials', 'unset', null, true ),
				),
				array( 'risk.operator_supplied_value' ),
				array( 'step.set_destination_credentials', 'step.then_turn_on_destination' )
			);
		}

		return self::proposal(
			$finding,
			'setting_change',
			$target,
			array( self::change( $path, false, true ) ),
			array( 'risk.starts_sending_to_destination' ),
			array(),
			self::how_to_apply( 'turn_on', $admin )
		);
	}

	/**
	 * `delivery.destination_without_adapter`: two ways out, the operator chooses.
	 *
	 * @param array<string,mixed> $finding Finding.
	 * @param array<string,mixed> $state   State.
	 * @return array<string,mixed>|null
	 */
	private static function rule_destination_without_adapter( array $finding, array $state ): ?array {
		$destination = self::known_destination( $finding, $state );
		$adapter     = (string) ( $finding['context']['adapter'] ?? '' );
		if ( null === $destination || ! is_array( self::get( $state, 'adapters.' . $adapter ) ) ) {
			return null;
		}
		$row = self::get( $state, 'tracking.destinations.' . $destination );
		if ( empty( $row['enabled'] ) ) {
			return null;
		}
		$path  = 'destinations.' . $destination . '.enabled';
		$admin = self::admin( 'settings.events', 'events-destinations', (string) ( $row['label'] ?? '' ) );
		$steps = array( 'step.turn_off_destination', 'step.or_select_matching_adapter' );
		if ( 'network' === self::get( $state, 'delivery.scope' ) ) {
			$steps[] = 'step.open_network_settings';
		}
		return self::proposal(
			$finding,
			'manual',
			self::option_target( Tracking_Settings::OPTION, $path, 'site', $admin ),
			array(
				self::change( $path, true, null ),
				self::change( 'delivery.adapter', (string) self::get( $state, 'delivery.adapter', 'generic' ), null ),
			),
			array( 'risk.operator_supplied_value' ),
			$steps
		);
	}

	/**
	 * `delivery.endpoint_missing`: the operator enters the collector URL.
	 *
	 * @param array<string,mixed> $finding Finding.
	 * @param array<string,mixed> $state   State.
	 * @return array<string,mixed>|null
	 */
	private static function rule_endpoint_missing( array $finding, array $state ): ?array {
		if ( true !== self::get( $state, 'delivery.enabled' ) || 'unset' !== self::get( $state, 'delivery.endpoint' ) ) {
			return null;
		}
		return self::delivery_manual(
			$finding,
			$state,
			'endpoint_url',
			'unset',
			__( 'Collector URL', 'click-trail-handler' ),
			__( 'Collector Endpoint URL', 'click-trail-handler' ),
			array( 'step.set_collector_url' )
		);
	}

	/**
	 * `sgtm.adapter_mismatch`: the operator selects the sGTM adapter or changes the GTM mode.
	 *
	 * @param array<string,mixed> $finding Finding.
	 * @param array<string,mixed> $state   State.
	 * @return array<string,mixed>|null
	 */
	private static function rule_adapter_mismatch( array $finding, array $state ): ?array {
		$adapter = (string) self::get( $state, 'delivery.adapter', '' );
		if ( 'sgtm' !== self::get( $state, 'gtm.mode' ) || true !== self::get( $state, 'delivery.enabled' ) || '' === $adapter || 'sgtm' === $adapter ) {
			return null;
		}
		return self::delivery_manual(
			$finding,
			$state,
			'adapter',
			$adapter,
			__( 'Delivery adapter', 'click-trail-handler' ),
			__( 'Adapter Type', 'click-trail-handler' ),
			array( 'step.select_sgtm_adapter', 'step.or_change_gtm_mode' )
		);
	}

	/**
	 * A manual proposal on the server-side delivery option, on the network screen when the site
	 * inherits the network settings.
	 *
	 * @param array<string,mixed> $finding       Finding.
	 * @param array<string,mixed> $state         State.
	 * @param string              $key           Option key.
	 * @param string              $before        Current value (`unset` or an adapter key).
	 * @param string              $site_label    Control label in the settings app.
	 * @param string              $network_label Row label on the Network Settings page.
	 * @param string[]            $steps         Step codes.
	 * @return array<string,mixed>
	 */
	private static function delivery_manual( array $finding, array $state, string $key, string $before, string $site_label, string $network_label, array $steps ): array {
		if ( 'network' === self::get( $state, 'delivery.scope' ) ) {
			$admin = self::admin( 'network_settings', '', $network_label );
			return self::proposal(
				$finding,
				'manual',
				self::option_target( Server_Settings::OPTION_NETWORK, $key, 'network', $admin ),
				array( self::change( $key, $before, null ) ),
				array( 'risk.operator_supplied_value' ),
				array_merge( array( 'step.open_network_settings' ), $steps ),
				'',
				'manage_network_options'
			);
		}
		$admin = self::admin( 'settings.delivery', 'delivery-server', $site_label );
		return self::proposal(
			$finding,
			'manual',
			self::option_target( Server_Settings::OPTION_SITE, $key, 'site', $admin ),
			array( self::change( $key, $before, null ) ),
			array( 'risk.operator_supplied_value' ),
			$steps
		);
	}

	/**
	 * The three GTM loader rules: the operator enters the value, or picks one of two directions.
	 *
	 * @param string              $rule    `container_missing`, `loader_source_missing` or `custom_loader_path_missing`.
	 * @param array<string,mixed> $finding Finding.
	 * @param array<string,mixed> $state   State.
	 * @return array<string,mixed>|null
	 */
	private static function rule_gtm( string $rule, array $finding, array $state ): ?array {
		$sgtm = 'sgtm' === self::get( $state, 'gtm.mode' );
		if ( 'container_missing' === $rule ) {
			if ( ! $sgtm || 'unset' !== self::get( $state, 'gtm.container_id' ) ) {
				return null;
			}
			$key     = 'container_id';
			$label   = __( 'Google Tag Manager container ID', 'click-trail-handler' );
			$changes = array( self::change( 'container_id', 'unset', null ) );
			$steps   = array( 'step.set_gtm_container_id' );
		} elseif ( 'loader_source_missing' === $rule ) {
			if ( ! $sgtm || 'unset' !== self::get( $state, 'gtm.tagging_server_url' ) || 'unset' !== self::get( $state, 'gtm.custom_loader_url' ) ) {
				return null;
			}
			$key     = 'tagging_server_url';
			$label   = __( 'Tagging server URL', 'click-trail-handler' );
			$changes = array( self::change( 'tagging_server_url', 'unset', null ), self::change( 'custom_loader_url', 'unset', null ) );
			$steps   = array( 'step.set_tagging_server_url', 'step.or_set_custom_loader_url' );
		} else {
			if ( true !== self::get( $state, 'gtm.custom_loader_enabled' ) || 'unset' !== self::get( $state, 'gtm.custom_loader_url' ) ) {
				return null;
			}
			$key     = 'custom_loader_url';
			$label   = __( 'Custom loader URL or path', 'click-trail-handler' );
			$changes = array( self::change( 'custom_loader_url', 'unset', null ), self::change( 'custom_loader_enabled', true, null ) );
			$steps   = array( 'step.or_set_custom_loader_url', 'step.or_turn_off_custom_loader' );
		}
		$admin = self::admin( 'settings.events', 'events-core', $label );
		return self::proposal(
			$finding,
			'manual',
			self::option_target( GTM_Settings::OPTION, $key, 'site', $admin ),
			$changes,
			array( 'risk.operator_supplied_value' ),
			$steps
		);
	}

	/**
	 * `forms.no_attribution_fields` and `forms.attribution_fields_partial`: the fields Connect would add
	 * (exactly the connector's `missing` keys), or manual steps when Connect cannot add them.
	 *
	 * @param array<string,mixed> $finding Finding.
	 * @param array<string,mixed> $state   State.
	 * @return array<string,mixed>|null
	 */
	private static function rule_form_fields( array $finding, array $state ): ?array {
		$builder = $finding['context']['builder'] ?? '';
		$form_id = $finding['context']['form_id'] ?? 0;
		if ( ! is_string( $builder ) || ! in_array( $builder, self::FORM_BUILDERS, true ) || ! is_int( $form_id ) || $form_id < 1 ) {
			return null;
		}

		$index = $state['form_index'] ?? self::index_forms( $state );
		$group = $index[ $builder ]['group'] ?? null;
		$form  = $index[ $builder ]['forms'][ $form_id ] ?? null;

		$standard = self::standard_fields();
		if ( null !== $form && array() === $form['missing'] ) {
			return null;
		}

		$manual_admin = self::admin( 'external' );
		if ( null === $form || null === $group || empty( $group['can_connect'] ) ) {
			$missing = null === $form ? $standard : $form['missing'];
			$changes = null === $form ? array() : array( self::change( 'fields', $form['present'], null ) );
			return self::proposal(
				$finding,
				'manual',
				self::form_target( $builder, $form_id, null === $form ? '' : (string) $form['title'], $manual_admin ),
				$changes,
				array( 'risk.changes_form_definition' ),
				array( 'step.add_ct_fields_in_form_builder' ),
				'',
				'manage_options',
				$missing
			);
		}

		$admin = self::admin( 'settings.forms', 'forms-field-setup', __( 'Connect', 'click-trail-handler' ) );
		return self::proposal(
			$finding,
			'form_fields',
			self::form_target( $builder, $form_id, (string) $form['title'], $admin ),
			array( self::change( 'fields', $form['present'], array_values( array_intersect( $standard, array_merge( $form['present'], $form['missing'] ) ) ) ) ),
			array( 'risk.changes_form_definition' ),
			array(),
			self::how_to_apply( 'connect', $admin )
		);
	}

	/**
	 * `integrations.detected_capture_off`: turn `form_capture.<platform>` on, or point at the filter
	 * when the stored switch is already on.
	 *
	 * @param array<string,mixed> $finding Finding.
	 * @param array<string,mixed> $state   State.
	 * @return array<string,mixed>|null
	 */
	private static function rule_form_capture( array $finding, array $state ): ?array {
		$platform = $finding['context']['key'] ?? '';
		if ( ! is_string( $platform ) || ! in_array( $platform, Form_Integration_Manager::PLATFORM_KEYS, true ) ) {
			return null;
		}
		$switch = self::get( $state, 'tracking.form_capture.' . $platform );
		if ( ! is_array( $switch ) ) {
			return null;
		}
		$path = 'form_capture.' . $platform;
		if ( false === ( $switch['stored'] ?? null ) ) {
			$admin = self::admin( 'none' );
			return self::proposal(
				$finding,
				'setting_change',
				self::option_target( Tracking_Settings::OPTION, $path, 'site', $admin ),
				array( self::change( $path, false, true ) ),
				array( 'risk.starts_capturing_submissions' ),
				array(),
				self::how_to_apply( 'set_option_key', $admin, $platform )
			);
		}
		if ( false !== ( $switch['effective'] ?? null ) ) {
			return null;
		}
		return self::proposal(
			$finding,
			'manual',
			self::none_target( self::admin( 'external' ) ),
			array(),
			array(),
			array( 'step.review_form_capture_filter' ),
			'',
			'manage_options',
			array(),
			$platform
		);
	}

	/**
	 * The two optimizer findings: settings of another plugin, so manual with no target.
	 *
	 * @param array<string,mixed> $finding Finding.
	 * @return array<string,mixed>
	 */
	private static function rule_optimizer( array $finding ): array {
		$step = 'optimizer.nitropack_exclusions' === $finding['code'] ? 'step.add_nitropack_exclusions' : 'step.exclude_from_flyingpress_delay';
		return self::proposal( $finding, 'manual', self::none_target( self::admin( 'external' ) ), array(), array(), array( $step ) );
	}

	// ----- Building blocks -----

	/**
	 * A proposal. `reversible` follows FR-012: true only for a `setting_change` (an option toggle).
	 *
	 * @param array<string,mixed>            $finding    Finding.
	 * @param string                         $kind       One of KINDS.
	 * @param array<string,mixed>            $target     Target.
	 * @param array<int,array<string,mixed>> $changes    Changes.
	 * @param string[]                       $risks      Risk codes.
	 * @param string[]                       $steps      Step codes.
	 * @param string                         $how_to     `how_to_apply`; ignored for `manual`.
	 * @param string                         $capability Capability a future apply would need.
	 * @param string[]                       $keys       Field keys named by `step.add_ct_fields_in_form_builder`.
	 * @param string                         $id_suffix  Suffix of a `none` target key.
	 * @return array<string,mixed>
	 */
	private static function proposal( array $finding, string $kind, array $target, array $changes, array $risks, array $steps, string $how_to = '', string $capability = 'manage_options', array $keys = array(), string $id_suffix = '' ): array {
		$code   = (string) $finding['code'];
		$manual = 'manual' === $kind;

		return array(
			'id'                  => self::proposal_id( $code, $target, $id_suffix ),
			'finding_code'        => $code,
			'kind'                => $kind,
			'summary'             => Redactor::text( self::summary( $code, $kind ), self::MAX_SUMMARY ),
			'target'              => $target,
			'diff'                => array( 'changes' => array_slice( $changes, 0, self::MAX_CHANGES ) ),
			'risks'               => array_map( array( self::class, 'risk' ), array_slice( $risks, 0, self::MAX_RISKS ) ),
			'reversible'          => 'setting_change' === $kind,
			'required_capability' => $capability,
			'how_to_apply'        => $manual ? '' : $how_to,
			'manual_steps'        => $manual
				? array_map(
					static function ( string $step ) use ( $keys ): array {
						return self::step( $step, $keys );
					},
					array_slice( $steps, 0, self::MAX_STEPS )
				)
				: array(),
			'applies'             => false,
		);
	}

	/**
	 * Option target.
	 *
	 * @param string              $option Option name from OPTIONS.
	 * @param string              $path   Dotted key path.
	 * @param string              $scope  `site` or `network`.
	 * @param array<string,mixed> $admin  `target.admin`.
	 * @return array<string,mixed>
	 */
	private static function option_target( string $option, string $path, string $scope, array $admin ): array {
		return array(
			'type'   => 'option',
			'option' => $option,
			'path'   => $path,
			'scope'  => $scope,
			'admin'  => $admin,
		);
	}

	/**
	 * Form target. The label is the bounded, stripped form title (untrusted).
	 *
	 * @param string              $builder Builder slug.
	 * @param int                 $form_id Form id.
	 * @param string              $label   Form title from the connector, already through Redactor::text().
	 * @param array<string,mixed> $admin   `target.admin`.
	 * @return array<string,mixed>
	 */
	private static function form_target( string $builder, int $form_id, string $label, array $admin ): array {
		return array(
			'type'    => 'form',
			'builder' => $builder,
			'form_id' => $form_id,
			'label'   => Redactor::text( $label, self::MAX_LABEL ),
			'admin'   => $admin,
		);
	}

	/**
	 * Target outside ClickTrail's options.
	 *
	 * @param array<string,mixed> $admin `target.admin`.
	 * @return array<string,mixed>
	 */
	private static function none_target( array $admin ): array {
		return array(
			'type'  => 'none',
			'admin' => $admin,
		);
	}

	/**
	 * `target.admin`. `section` is kept only on a `settings.*` screen and `field_label` only where a
	 * ClickTrail control exists.
	 *
	 * @param string $screen      One of SCREENS.
	 * @param string $section     One of SECTIONS.
	 * @param string $field_label Translated control label.
	 * @return array{screen:string,section:string,field_label:string}
	 */
	private static function admin( string $screen, string $section = '', string $field_label = '' ): array {
		$screen   = Redactor::enum( $screen, self::SCREENS, 'none' );
		$settings = 0 === strpos( $screen, 'settings.' );
		$labelled = ! in_array( $screen, array( 'external', 'none' ), true );

		return array(
			'screen'      => $screen,
			'section'     => $settings ? Redactor::enum( $section, self::SECTIONS, '' ) : '',
			'field_label' => $labelled ? Redactor::text( $field_label, self::MAX_FIELD_LABEL ) : '',
		);
	}

	/**
	 * One sentence telling a person where to make the change. Filled only with translated tab, card and
	 * control labels, or a `PLATFORM_KEYS` slug; never a form title or a stored value.
	 *
	 * @param string              $action   `turn_on`, `turn_off`, `connect` or `set_option_key`.
	 * @param array<string,mixed> $admin    `target.admin`.
	 * @param string              $platform Platform slug for `set_option_key`.
	 * @return string
	 */
	private static function how_to_apply( string $action, array $admin, string $platform = '' ): string {
		list( $tab, $card ) = self::section_labels( (string) $admin['section'] );
		$label              = (string) $admin['field_label'];

		switch ( $action ) {
			case 'turn_on':
				/* translators: 1: settings tab, 2: card title, 3: control label. */
				$text = Redactor::fill( __( 'ClickTrail > Settings > %1$s > %2$s: turn on "%3$s".', 'click-trail-handler' ), 'ClickTrail > Settings > %1$s > %2$s: turn on "%3$s".', array( $tab, $card, $label ) );
				break;
			case 'turn_off':
				/* translators: 1: settings tab, 2: card title, 3: control label. */
				$text = Redactor::fill( __( 'ClickTrail > Settings > %1$s > %2$s: turn off "%3$s".', 'click-trail-handler' ), 'ClickTrail > Settings > %1$s > %2$s: turn off "%3$s".', array( $tab, $card, $label ) );
				break;
			case 'connect':
				/* translators: 1: settings tab, 2: card title. */
				$text = Redactor::fill( __( 'ClickTrail > Settings > %1$s > %2$s: click Connect on this form\'s row.', 'click-trail-handler' ), 'ClickTrail > Settings > %1$s > %2$s: click Connect on this form\'s row.', array( $tab, $card ) );
				break;
			default:
				/* translators: %s: form plugin slug, such as gravityforms. */
				$text = Redactor::fill( __( 'No ClickTrail screen has this switch in this release: set form_capture.%s to 1 in the clicutcl_tracking_v2 option.', 'click-trail-handler' ), 'No ClickTrail screen has this switch in this release: set form_capture.%s to 1 in the clicutcl_tracking_v2 option.', array( $platform ) );
		}

		return Redactor::text( $text, self::MAX_HOW_TO );
	}

	/**
	 * Translated tab and card title of a card id, from the same source strings as the settings app.
	 *
	 * @param string $section Card id.
	 * @return array{0:string,1:string}
	 */
	private static function section_labels( string $section ): array {
		switch ( $section ) {
			case 'forms-onsite':
				return array( __( 'Forms', 'click-trail-handler' ), __( 'On-site form capture', 'click-trail-handler' ) );
			case 'forms-field-setup':
				return array( __( 'Forms', 'click-trail-handler' ), __( 'Form field setup', 'click-trail-handler' ) );
			case 'events-woocommerce':
				return array( __( 'Events', 'click-trail-handler' ), __( 'WooCommerce', 'click-trail-handler' ) );
			case 'events-destinations':
				return array( __( 'Events', 'click-trail-handler' ), __( 'Destinations', 'click-trail-handler' ) );
			case 'events-core':
				return array( __( 'Events', 'click-trail-handler' ), __( 'Event collection', 'click-trail-handler' ) );
			case 'delivery-server':
				return array( __( 'Delivery', 'click-trail-handler' ), __( 'Server-side transport', 'click-trail-handler' ) );
		}
		return array( '', '' );
	}

	/**
	 * Summary sentence per finding code and kind.
	 *
	 * @param string $code Finding code.
	 * @param string $kind Kind.
	 * @return string
	 */
	private static function summary( string $code, string $kind ): string {
		$manual = 'manual' === $kind;
		switch ( $code ) {
			case 'cache.client_fallback_off':
				return __( 'Turn on the client-side capture fallback.', 'click-trail-handler' );
			case 'woo.storefront_events_without_woocommerce':
				return __( 'Turn off WooCommerce storefront events: WooCommerce is not active.', 'click-trail-handler' );
			case 'delivery.adapter_without_destination':
				return $manual
					? __( 'Supply the destination\'s credentials, then turn the destination on for the selected delivery adapter.', 'click-trail-handler' )
					: __( 'Turn on the destination that the selected delivery adapter sends to.', 'click-trail-handler' );
			case 'delivery.destination_without_adapter':
				return __( 'Turn the destination off, or select the delivery adapter that serves it.', 'click-trail-handler' );
			case 'delivery.endpoint_missing':
				return __( 'Set the collector URL for server-side delivery.', 'click-trail-handler' );
			case 'sgtm.container_missing':
				return __( 'Set the Google Tag Manager web container ID for sGTM mode.', 'click-trail-handler' );
			case 'sgtm.loader_source_missing':
				return __( 'Set a tagging server URL or a custom loader path for sGTM mode.', 'click-trail-handler' );
			case 'sgtm.custom_loader_path_missing':
				return __( 'Set the custom loader path, or turn the custom loader off.', 'click-trail-handler' );
			case 'sgtm.adapter_mismatch':
				return __( 'Select the sGTM delivery adapter, or switch the GTM mode back to standard.', 'click-trail-handler' );
			case 'forms.no_attribution_fields':
			case 'forms.attribution_fields_partial':
				return $manual
					? __( 'Add the standard ClickTrail hidden fields to this form in the form builder.', 'click-trail-handler' )
					: __( 'Add the standard ClickTrail hidden fields to this form.', 'click-trail-handler' );
			case 'integrations.detected_capture_off':
				return $manual
					? __( 'Form capture for this plugin is turned off by a filter in site code.', 'click-trail-handler' )
					: __( 'Turn on form capture for this form plugin.', 'click-trail-handler' );
			case 'optimizer.nitropack_exclusions':
				return __( 'Exclude the ClickTrail scripts from NitroPack\'s JavaScript postponing.', 'click-trail-handler' );
			case 'optimizer.flyingpress_delay':
				return __( 'Exclude the ClickTrail scripts from FlyingPress\'s Delay JavaScript.', 'click-trail-handler' );
		}
		return '';
	}

	/**
	 * A manual step: its code and the translated sentence.
	 *
	 * @param string   $code Step code from STEP_CODES.
	 * @param string[] $keys Field keys for `step.add_ct_fields_in_form_builder`.
	 * @return array{code:string,text:string}
	 */
	private static function step( string $code, array $keys = array() ): array {
		switch ( $code ) {
			case 'step.set_collector_url':
				$text = __( 'Open ClickTrail > Settings > Delivery > Server-side transport and enter the collector URL.', 'click-trail-handler' );
				break;
			case 'step.open_network_settings':
				$text = __( 'This value is inherited from the network. Change it on the ClickTrail Network Settings screen, which needs the manage_network_options capability.', 'click-trail-handler' );
				break;
			case 'step.set_gtm_container_id':
				$text = __( 'Open ClickTrail > Settings > Events > Event collection and enter the Google Tag Manager web container ID.', 'click-trail-handler' );
				break;
			case 'step.set_tagging_server_url':
				$text = __( 'Open ClickTrail > Settings > Events > Event collection and enter the tagging server URL.', 'click-trail-handler' );
				break;
			case 'step.or_set_custom_loader_url':
				$text = __( 'Or enter a custom loader URL or path in the Event collection card.', 'click-trail-handler' );
				break;
			case 'step.or_turn_off_custom_loader':
				$text = __( 'Or turn the custom loader off in the Event collection card.', 'click-trail-handler' );
				break;
			case 'step.select_sgtm_adapter':
				$text = __( 'Open ClickTrail > Settings > Delivery > Server-side transport and select the sGTM delivery adapter.', 'click-trail-handler' );
				break;
			case 'step.or_change_gtm_mode':
				$text = __( 'Or switch the GTM loader mode back to standard under ClickTrail > Settings > Events > Event collection.', 'click-trail-handler' );
				break;
			case 'step.turn_off_destination':
				$text = __( 'Turn this destination off under ClickTrail > Settings > Events > Destinations.', 'click-trail-handler' );
				break;
			case 'step.or_select_matching_adapter':
				$text = __( 'Or select the delivery adapter that serves this destination under ClickTrail > Settings > Delivery > Server-side transport.', 'click-trail-handler' );
				break;
			case 'step.set_destination_credentials':
				$text = __( 'Supply this destination\'s credentials first. No ClickTrail screen has this field in this release.', 'click-trail-handler' );
				break;
			case 'step.then_turn_on_destination':
				$text = __( 'Then turn the destination on under ClickTrail > Settings > Events > Destinations.', 'click-trail-handler' );
				break;
			case 'step.add_ct_fields_in_form_builder':
				$list = implode( ', ', array_values( array_intersect( self::standard_fields(), $keys ) ) );
				/* translators: %s: comma-separated ClickTrail field keys, such as ct_ft_source, ct_gclid. */
				$text = Redactor::fill( __( 'In the form builder\'s own editor, add hidden fields for these ClickTrail keys: %s.', 'click-trail-handler' ), 'In the form builder\'s own editor, add hidden fields for these ClickTrail keys: %s.', array( $list ) );
				break;
			case 'step.review_form_capture_filter':
				$text = __( 'A clicutcl_form_capture_enabled filter in site code turns capture off for this form plugin; the stored switch is already on. Change the filter there.', 'click-trail-handler' );
				break;
			case 'step.add_nitropack_exclusions':
				$text = __( 'In NitroPack, add the ClickTrail scripts to the JavaScript postpone exclusions.', 'click-trail-handler' );
				break;
			default:
				$text = __( 'In FlyingPress, exclude the ClickTrail scripts from Delay JavaScript.', 'click-trail-handler' );
		}

		return array(
			'code' => $code,
			'text' => Redactor::text( $text, self::MAX_STEP_TEXT ),
		);
	}

	/**
	 * A risk: its code and the translated sentence.
	 *
	 * @param string $code Risk code from RISK_CODES.
	 * @return array{code:string,text:string}
	 */
	private static function risk( string $code ): array {
		switch ( $code ) {
			case 'risk.adds_frontend_script':
				$text = __( 'Adds a front-end script that fills attribution fields in the browser.', 'click-trail-handler' );
				break;
			case 'risk.stops_storefront_events':
				$text = __( 'WooCommerce storefront events are no longer emitted.', 'click-trail-handler' );
				break;
			case 'risk.starts_sending_to_destination':
				$text = __( 'Eligible events start going to this destination platform.', 'click-trail-handler' );
				break;
			case 'risk.changes_form_definition':
				$text = __( 'Hidden fields are added to the form through the builder\'s API; ClickTrail keeps no rollback record.', 'click-trail-handler' );
				break;
			case 'risk.starts_capturing_submissions':
				$text = __( 'Submissions of this form plugin start being logged and dispatched, with hashed identity where the identity policy allows it.', 'click-trail-handler' );
				break;
			default:
				$text = __( 'The plan proposes no value; a value entered by hand is not checked by this plan.', 'click-trail-handler' );
		}

		return array(
			'code' => $code,
			'text' => Redactor::text( $text, self::MAX_RISK_TEXT ),
		);
	}

	/**
	 * One change. A sensitive value is only ever `set` or `unset`.
	 *
	 * @param string $key       Key path relative to the target.
	 * @param mixed  $before    Current value.
	 * @param mixed  $after     Proposed value; null when the operator supplies it.
	 * @param bool   $sensitive Credential state.
	 * @return array{key:string,before:mixed,after:mixed,sensitive:bool}
	 */
	private static function change( string $key, $before, $after, bool $sensitive = false ): array {
		return array(
			'key'       => $key,
			'before'    => $before,
			'after'     => $after,
			'sensitive' => $sensitive,
		);
	}

	/**
	 * `<finding code>#<target key>`.
	 *
	 * @param string              $code   Finding code.
	 * @param array<string,mixed> $target Target.
	 * @param string              $suffix Suffix of a `none` target key.
	 * @return string
	 */
	private static function proposal_id( string $code, array $target, string $suffix = '' ): string {
		switch ( $target['type'] ) {
			case 'option':
				$key = 'option:' . $target['option'] . ':' . $target['path'];
				break;
			case 'form':
				$key = 'form:' . $target['builder'] . ':' . $target['form_id'];
				break;
			default:
				$key = '' === $suffix ? 'none' : 'none:' . $suffix;
		}
		return $code . '#' . $key;
	}

	/**
	 * Destination key of a finding's context, when the registry knows it.
	 *
	 * @param array<string,mixed> $finding Finding.
	 * @param array<string,mixed> $state   State.
	 * @return string|null
	 */
	private static function known_destination( array $finding, array $state ): ?string {
		$destination = $finding['context']['destination'] ?? '';
		if ( ! is_string( $destination ) || 1 !== preg_match( '/^[a-z0-9_]{1,40}$/', $destination ) ) {
			return null;
		}
		return is_array( self::get( $state, 'tracking.destinations.' . $destination ) ) ? $destination : null;
	}

	/**
	 * An `unplanned` entry.
	 *
	 * @param string $code   Finding code.
	 * @param string $reason One of REASONS.
	 * @return array{finding_code:string,reason:string}
	 */
	private static function unplanned( string $code, string $reason ): array {
		return array(
			'finding_code' => $code,
			'reason'       => $reason,
		);
	}

	/**
	 * Value at a dotted path of the state; `$fallback` when absent. Keys in the path come from constants
	 * or from context values already checked against a known set.
	 *
	 * @param array<string,mixed> $state    State.
	 * @param string              $path     Dotted path.
	 * @param mixed               $fallback Value when absent.
	 * @return mixed
	 */
	private static function get( array $state, string $path, $fallback = null ) {
		$node = $state;
		foreach ( explode( '.', $path ) as $part ) {
			if ( ! is_array( $node ) || ! array_key_exists( $part, $node ) ) {
				return $fallback;
			}
			$node = $node[ $part ];
		}
		return $node;
	}

	/**
	 * Warning text for a source or state read that threw.
	 *
	 * @param \Throwable $e Error.
	 * @return string
	 */
	private static function unavailable( \Throwable $e ): string {
		return Redactor::text(
			Redactor::fill(
				/* translators: %s: redacted error text. */
				__( 'The findings or settings could not be read: %s', 'click-trail-handler' ),
				'The findings or settings could not be read: %s',
				array( Redactor::error_text( $e->getMessage() ) )
			),
			Result::MAX_MESSAGE
		);
	}

	/**
	 * Warning text for a clamped input field.
	 *
	 * @param string $field Field name.
	 * @return string
	 */
	private static function clamped( string $field ): string {
		return Redactor::text(
			Redactor::fill(
				/* translators: %s: input field name. */
				__( 'The value of %s was outside its bounds and was clamped.', 'click-trail-handler' ),
				'The value of %s was outside its bounds and was clamped.',
				array( $field )
			),
			Result::MAX_MESSAGE
		);
	}
}
