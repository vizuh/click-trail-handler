<?php
/**
 * Conflict scan, extracted from the admin diagnostics trait.
 *
 * @package ClickTrail
 */

namespace CLICUTCL\Services;

use CLICUTCL\Admin\Setup_Detector;
use CLICUTCL\Modules\GTM\GTM_Settings;
use CLICUTCL\Server_Side\Settings;
use CLICUTCL\Settings\Attribution_Settings;
use CLICUTCL\Support\Feature_Registry;
use CLICUTCL\Tracking\Settings as Tracking_Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Conflict scan (spec 040 US3, FR-031 to FR-033, FR-040, FR-041).
 *
 * `legacy_report()` is the Diagnostics screen's report, unchanged except for a `code` per finding;
 * its titles still name form titles. `build()` is the envelope: messages come from a fixed template per
 * code and never carry a title, detail, form title or admin URL.
 *
 * Not a catalog operation; consumed by the doctor and by the repair planner.
 */
final class Conflict_Scan {

	public const SCHEMA = 'clicktrail/conflict-scan.v1';

	/**
	 * Legacy severity => envelope severity.
	 */
	private const SEVERITY_MAP = array(
		'high'   => 'high',
		'medium' => 'medium',
		'warn'   => 'medium',
		'info'   => 'info',
	);

	/**
	 * Evidence basis per code: settings say so (configuration) or the environment suggests it (inference).
	 */
	private const BASIS = array(
		'cache.client_fallback_off'                    => 'inference',
		'call_tracking.detected'                       => 'inference',
		'optimizer.nitropack_exclusions'               => 'inference',
		'optimizer.flyingpress_delay'                  => 'inference',
		'delivery.endpoint_missing'                    => 'configuration',
		'woo.storefront_events_without_woocommerce'    => 'configuration',
		'sgtm.container_missing'                       => 'configuration',
		'sgtm.loader_source_missing'                   => 'configuration',
		'sgtm.custom_loader_path_missing'              => 'configuration',
		'sgtm.adapter_mismatch'                        => 'configuration',
		'gtm.woo_user_data_without_enhanced_datalayer' => 'configuration',
		'delivery.adapter_without_destination'         => 'configuration',
		'delivery.destination_without_adapter'         => 'configuration',
		'delivery.duplicate_destination_ownership'     => 'configuration',
		'forms.no_attribution_fields'                  => 'configuration',
	);

	/**
	 * Builder slug => label, the only builder text a message may name.
	 */
	public const BUILDER_LABELS = array(
		'gravity'    => 'Gravity Forms',
		'wpforms'    => 'WPForms',
		'everest'    => 'Everest Forms',
		'formidable' => 'Formidable Forms',
		'forminator' => 'Forminator',
	);

	/**
	 * Today's Diagnostics report: `summary` and `findings[]` (`code`, `severity`, `title`, `detail`,
	 * optional `actions`, `target_tab`, `target_section`).
	 *
	 * @return array{summary:string,findings:array<int,array<string,mixed>>}
	 */
	public static function legacy_report(): array {
		$report             = self::scan();
		$report['findings'] = array_map( array( self::class, 'strip_context' ), $report['findings'] );
		return $report;
	}

	/**
	 * The form-field part of the scan, as the admin trait returned it, with `code` per finding.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function form_field_findings(): array {
		return array_map( array( self::class, 'strip_context' ), self::form_items() );
	}

	/**
	 * The three unified-settings values the scan reads, from the same options and with the same
	 * expressions as `Admin::get_unified_admin_settings()`.
	 *
	 * @return array{forms:array{client_fallback:int},events:array{woocommerce_storefront_events:int,destinations:array<string,int>}}
	 */
	public static function settings_view(): array {
		$attribution = get_option( Attribution_Settings::OPTION_NAME, array() );
		// Admin merges the stored option over its schema defaults; `enable_js_injection` defaults to 1.
		$fallback     = is_array( $attribution ) && array_key_exists( 'enable_js_injection', $attribution ) ? $attribution['enable_js_injection'] : 1;
		$tracking     = Tracking_Settings::get_for_admin();
		$flags        = isset( $tracking['feature_flags'] ) && is_array( $tracking['feature_flags'] ) ? $tracking['feature_flags'] : array();
		$destinations = isset( $tracking['destinations'] ) && is_array( $tracking['destinations'] ) ? $tracking['destinations'] : array();
		$state        = array();

		foreach ( Feature_Registry::destinations() as $destination_key => $destination_row ) {
			$destination_key           = sanitize_key( (string) $destination_key );
			$state[ $destination_key ] = ! empty( $destinations[ $destination_key ]['enabled'] ) ? 1 : 0;
		}

		return array(
			'forms'  => array(
				'client_fallback' => ! empty( $fallback ) ? 1 : 0,
			),
			'events' => array(
				'woocommerce_storefront_events' => ! empty( $flags['woocommerce_storefront_events'] ) ? 1 : 0,
				'destinations'                  => $state,
			),
		);
	}

	/**
	 * The scan as an envelope.
	 *
	 * @param array<string,mixed> $input Unused; the scan takes no input.
	 * @param int|null            $now   Generation time (Unix); defaults to now.
	 * @return Result
	 */
	public static function build( array $input = array(), ?int $now = null ): Result {
		$now    = $now ?? time();
		$result = new Result( self::SCHEMA, $now );
		$report = self::scan();

		foreach ( $report['findings'] as $finding ) {
			$code    = (string) $finding['code'];
			$context = isset( $finding['_context'] ) && is_array( $finding['_context'] ) ? $finding['_context'] : array();
			$result->add_finding(
				$code,
				self::SEVERITY_MAP[ (string) $finding['severity'] ] ?? 'info',
				self::BASIS[ $code ] ?? 'configuration',
				self::message( $code, $context ),
				$context
			);
		}

		$result->set_data( array( 'total_findings' => count( $report['findings'] ) ) );
		$result->add_evidence( 'scan.settings', 'configuration', $now, __( 'ClickTrail, GTM and delivery settings as stored.', 'click-trail-handler' ) );
		$result->add_evidence( 'scan.environment', 'inference', $now, __( 'Active plugins, constants and published forms of the supported builders.', 'click-trail-handler' ) );

		return $result;
	}

	/**
	 * Input schema (the scan takes no input).
	 *
	 * @return array<string,mixed>
	 */
	public static function input_schema(): array {
		return array(
			'type'       => 'object',
			'properties' => array(),
			'default'    => array(),
		);
	}

	/**
	 * Output schema.
	 *
	 * @return array<string,mixed>
	 */
	public static function output_schema(): array {
		return Result::envelope_schema(
			self::SCHEMA,
			array(
				'type'       => 'object',
				'properties' => array(
					'total_findings' => array( 'type' => 'integer' ),
				),
			)
		);
	}

	/**
	 * Fixed message for a code. Interpolates only a builder label from BUILDER_LABELS and integer counts.
	 *
	 * @param string              $code    Finding code.
	 * @param array<string,mixed> $context Finding context.
	 * @return string
	 */
	private static function message( string $code, array $context ): string {
		switch ( $code ) {
			case 'cache.client_fallback_off':
				return __( 'Caching or script optimization detected while the client-side capture fallback is off.', 'click-trail-handler' );
			case 'call_tracking.detected':
				return sprintf(
					/* translators: %d: number of call tracking providers detected. */
					__( 'Call tracking script detected (%d provider).', 'click-trail-handler' ),
					(int) ( $context['count'] ?? 0 )
				);
			case 'optimizer.nitropack_exclusions':
				return __( 'NitroPack detected; check that its JavaScript postpone exclusions list the ClickTrail scripts.', 'click-trail-handler' );
			case 'optimizer.flyingpress_delay':
				return __( 'FlyingPress detected; check that Delay JavaScript excludes the ClickTrail scripts.', 'click-trail-handler' );
			case 'delivery.endpoint_missing':
				return __( 'Server-side delivery is enabled, but the collector URL is empty.', 'click-trail-handler' );
			case 'woo.storefront_events_without_woocommerce':
				return __( 'Woo storefront events are enabled without WooCommerce.', 'click-trail-handler' );
			case 'sgtm.container_missing':
				return __( 'sGTM mode is enabled without a web container.', 'click-trail-handler' );
			case 'sgtm.loader_source_missing':
				return __( 'sGTM mode has no loader source.', 'click-trail-handler' );
			case 'sgtm.custom_loader_path_missing':
				return __( 'The custom loader is enabled without a path.', 'click-trail-handler' );
			case 'sgtm.adapter_mismatch':
				return __( 'sGTM mode does not match the active delivery adapter.', 'click-trail-handler' );
			case 'gtm.woo_user_data_without_enhanced_datalayer':
				return __( 'Woo user_data is enabled without the richer dataLayer contract.', 'click-trail-handler' );
			case 'delivery.adapter_without_destination':
				return __( 'The delivery adapter is selected without its matching destination toggle.', 'click-trail-handler' );
			case 'delivery.destination_without_adapter':
				return __( 'A destination toggle does not match the active delivery adapter.', 'click-trail-handler' );
			case 'delivery.duplicate_destination_ownership':
				return __( 'GTM is configured alongside native destination toggles; check that each platform has one owner.', 'click-trail-handler' );
			case 'forms.no_attribution_fields':
				return sprintf(
					/* translators: %s: form builder name, such as Gravity Forms. */
					__( 'A %s form has no ct_* attribution fields.', 'click-trail-handler' ),
					self::BUILDER_LABELS[ (string) ( $context['builder'] ?? '' ) ] ?? __( 'supported', 'click-trail-handler' )
				);
		}
		return __( 'Conflict scan finding.', 'click-trail-handler' );
	}

	/**
	 * A finding without its private `_context`.
	 *
	 * @param array<string,mixed> $finding Finding.
	 * @return array<string,mixed>
	 */
	private static function strip_context( array $finding ): array {
		unset( $finding['_context'] );
		return $finding;
	}

	/**
	 * Build deterministic conflict-scan findings. Each finding carries `code` and a private `_context`
	 * (allow-listed scalars for the envelope) that the public methods strip.
	 *
	 * @return array<string,mixed>
	 */
	private static function scan(): array {
		$settings         = self::settings_view();
		$server_effective = Settings::get();
		$gtm_settings     = get_option( GTM_Settings::OPTION, array() );
		$findings         = array();
		$detected_cache   = Setup_Detector::detect_caching();
		$current_adapter  = isset( $server_effective['adapter'] ) ? sanitize_key( (string) $server_effective['adapter'] ) : 'generic';
		$adapter_meta     = Feature_Registry::delivery_adapters();
		$destination_meta = Feature_Registry::destinations();

		if ( ! empty( $detected_cache ) && empty( $settings['forms']['client_fallback'] ) ) {
			$findings[] = array(
				'code'     => 'cache.client_fallback_off',
				'severity' => 'high',
				'title'    => __( 'Caching or script optimization detected', 'click-trail-handler' ),
				'detail'   => sprintf(
					/* translators: %s: detected plugin labels. */
					__( 'Detected: %s. Turn on the client-side capture fallback to reduce stale attribution and delayed event issues.', 'click-trail-handler' ),
					implode( ', ', $detected_cache )
				),
				'_context' => array( 'count' => count( $detected_cache ) ),
			);
		}

		$detected_call_tracking = Setup_Detector::detect_call_tracking();
		if ( ! empty( $detected_call_tracking ) ) {
			$findings[] = array(
				'code'     => 'call_tracking.detected',
				'severity' => 'info',
				'title'    => sprintf(
					/* translators: %s: detected call tracking provider labels. */
					__( 'Call tracking script detected: %s', 'click-trail-handler' ),
					implode( ', ', $detected_call_tracking )
				),
				'detail'   => __( 'A call tracking script was detected. ClickTrail skips tel: link decoration automatically. No action needed unless you are seeing unexpected behaviour.', 'click-trail-handler' ),
				'_context' => array( 'count' => count( $detected_call_tracking ) ),
			);
		}

		if ( defined( 'NITROPACK_VERSION' ) ) {
			$findings[] = array(
				'code'           => 'optimizer.nitropack_exclusions',
				'severity'       => 'warn',
				'title'          => __( 'NitroPack detected — check JS postpone exclusions', 'click-trail-handler' ),
				'detail'         => __( 'NitroPack\'s "Postpone JS" feature can prevent attribution scripts from running before the user interacts with the page, causing empty UTM data on leads. ClickTrail attempts to exclude its scripts automatically. To verify: NitroPack > Optimization > JavaScript > Script exclusions -- confirm clicutcl-attribution.js and clicutcl-consent-bridge.js are listed.', 'click-trail-handler' ),
				'target_tab'     => 'capture',
				'target_section' => 'capture-general',
			);
		}

		$flyingpress_warning = Setup_Detector::flyingpress_delay_warning();
		if ( '' !== $flyingpress_warning ) {
			$findings[] = array(
				'code'           => 'optimizer.flyingpress_delay',
				'severity'       => 'warn',
				'title'          => __( 'FlyingPress detected — check Delay JavaScript exclusions', 'click-trail-handler' ),
				'detail'         => $flyingpress_warning,
				'target_tab'     => 'capture',
				'target_section' => 'capture-general',
			);
		}

		if ( ! empty( $server_effective['enabled'] ) && empty( $server_effective['endpoint_url'] ) ) {
			$findings[] = array(
				'code'     => 'delivery.endpoint_missing',
				'severity' => 'high',
				'title'    => __( 'Server-side delivery has no endpoint', 'click-trail-handler' ),
				'detail'   => __( 'Delivery is enabled, but the collector URL is empty.', 'click-trail-handler' ),
			);
		}

		if ( ! class_exists( 'WooCommerce' ) && ! empty( $settings['events']['woocommerce_storefront_events'] ) ) {
			$findings[] = array(
				'code'     => 'woo.storefront_events_without_woocommerce',
				'severity' => 'high',
				'title'    => __( 'Woo storefront events enabled without WooCommerce', 'click-trail-handler' ),
				'detail'   => __( 'Disable Woo storefront events or activate WooCommerce on this site.', 'click-trail-handler' ),
			);
		}

		$gtm_mode = isset( $gtm_settings['mode'] ) ? sanitize_key( (string) $gtm_settings['mode'] ) : 'standard';
		if ( 'sgtm' === $gtm_mode && empty( $gtm_settings['container_id'] ) ) {
			$findings[] = array(
				'code'     => 'sgtm.container_missing',
				'severity' => 'high',
				'title'    => __( 'sGTM mode enabled without a web container', 'click-trail-handler' ),
				'detail'   => __( 'Add a GTM web container ID before testing sGTM mode.', 'click-trail-handler' ),
			);
		}

		if ( 'sgtm' === $gtm_mode && empty( $gtm_settings['tagging_server_url'] ) && empty( $gtm_settings['custom_loader_url'] ) ) {
			$findings[] = array(
				'code'     => 'sgtm.loader_source_missing',
				'severity' => 'high',
				'title'    => __( 'sGTM mode has no loader source', 'click-trail-handler' ),
				'detail'   => __( 'Provide a tagging server URL or a custom loader path so ClickTrail can deliver the GTM script in sGTM mode.', 'click-trail-handler' ),
			);
		}

		if ( ! empty( $gtm_settings['custom_loader_enabled'] ) && empty( $gtm_settings['custom_loader_url'] ) ) {
			$findings[] = array(
				'code'     => 'sgtm.custom_loader_path_missing',
				'severity' => 'medium',
				'title'    => __( 'Custom loader enabled without a path', 'click-trail-handler' ),
				'detail'   => __( 'Add a same-site path or loader URL before enabling the custom loader option.', 'click-trail-handler' ),
			);
		}

		if ( 'sgtm' === $gtm_mode && ! empty( $server_effective['enabled'] ) && 'sgtm' !== $current_adapter ) {
			$findings[] = array(
				'code'     => 'sgtm.adapter_mismatch',
				'severity' => 'medium',
				'title'    => __( 'sGTM mode does not match the active delivery adapter', 'click-trail-handler' ),
				'detail'   => __( 'GTM is configured for sGTM mode, but Delivery is not currently using the sGTM adapter.', 'click-trail-handler' ),
				'_context' => array( 'adapter' => Redactor::key( $current_adapter ) ),
			);
		}

		if ( ! empty( $gtm_settings['woo_include_user_data'] ) && empty( $gtm_settings['woo_enhanced_datalayer'] ) ) {
			$findings[] = array(
				'code'     => 'gtm.woo_user_data_without_enhanced_datalayer',
				'severity' => 'info',
				'title'    => __( 'Woo user_data is enabled without the richer contract', 'click-trail-handler' ),
				'detail'   => __( 'Turn on the richer Woo dataLayer contract if you want ClickTrail to emit consent-aware user_data objects.', 'click-trail-handler' ),
			);
		}

		if ( ! empty( $adapter_meta[ $current_adapter ]['destination'] ) ) {
			$destination_key = sanitize_key( (string) $adapter_meta[ $current_adapter ]['destination'] );
			if ( empty( $settings['events']['destinations'][ $destination_key ] ) ) {
				$findings[] = array(
					'code'     => 'delivery.adapter_without_destination',
					'severity' => 'medium',
					'title'    => __( 'Adapter selected without matching destination toggle', 'click-trail-handler' ),
					'detail'   => sprintf(
						/* translators: 1: adapter label, 2: destination label. */
						__( '%1$s is selected as the delivery adapter, but %2$s is off in Events.', 'click-trail-handler' ),
						Feature_Registry::adapter_label( $current_adapter ),
						Feature_Registry::destination_label( $destination_key )
					),
					'_context' => array(
						'adapter'     => Redactor::key( $current_adapter ),
						'destination' => Redactor::key( $destination_key ),
					),
				);
			}
		}

		foreach ( $destination_meta as $destination_key => $destination_row ) {
			$destination_key = sanitize_key( (string) $destination_key );
			$enabled         = ! empty( $settings['events']['destinations'][ $destination_key ] );
			if ( ! $enabled ) {
				continue;
			}

			$adapter_keys = isset( $destination_row['adapter_keys'] ) && is_array( $destination_row['adapter_keys'] ) ? $destination_row['adapter_keys'] : array();
			if ( empty( $adapter_keys ) ) {
				continue;
			}

			if ( ! in_array( $current_adapter, $adapter_keys, true ) && 'generic' !== $current_adapter && 'sgtm' !== $current_adapter ) {
				$findings[] = array(
					'code'     => 'delivery.destination_without_adapter',
					'severity' => 'medium',
					'title'    => __( 'Destination toggle does not match the active adapter', 'click-trail-handler' ),
					'detail'   => sprintf(
						/* translators: 1: destination label, 2: adapter label. */
						__( '%1$s is enabled in Events, but Delivery currently uses %2$s.', 'click-trail-handler' ),
						Feature_Registry::destination_label( $destination_key ),
						Feature_Registry::adapter_label( $current_adapter )
					),
					'_context' => array(
						'adapter'     => Redactor::key( $current_adapter ),
						'destination' => Redactor::key( $destination_key ),
					),
				);
			}
		}

		if ( ! empty( $gtm_settings['container_id'] ) ) {
			$native_destinations = array_filter(
				(array) $settings['events']['destinations']
			);
			if ( ! empty( $native_destinations ) ) {
				$findings[] = array(
					'code'     => 'delivery.duplicate_destination_ownership',
					'severity' => 'info',
					'title'    => __( 'Review duplicate destination ownership', 'click-trail-handler' ),
					'detail'   => __( 'GTM is configured alongside native destination toggles. Confirm each platform is owned by only one runtime path.', 'click-trail-handler' ),
				);
			}
		}

		// Check GF / WPForms / Everest / Formidable / Forminator for missing ct_* hidden fields.
		foreach ( self::form_items() as $item ) {
			$findings[] = $item;
		}

		if ( empty( $findings ) ) {
			return array(
				'summary'  => __( 'No common conflicts detected in the current ClickTrail configuration.', 'click-trail-handler' ),
				'findings' => array(),
			);
		}

		return array(
			'summary'  => sprintf(
				/* translators: %d: findings count. */
				_n( 'Conflict scan found %d item worth reviewing.', 'Conflict scan found %d items worth reviewing.', count( $findings ), 'click-trail-handler' ),
				count( $findings )
			),
			'findings' => $findings,
		);
	}

	/**
	 * Detect common cache and optimization conflicts.
	 *
	 * @return array<int,string>
	 */

	/**
	 * Links offered with a "has no ct_* attribution fields" finding: the builder's form editor and the
	 * one-click field setup in Settings > Forms (#247).
	 *
	 * @param string $edit_url Form editor URL.
	 * @param bool   $connect  Whether the builder supports the one-click Connect action (not Everest Forms).
	 * @return array<int,array{label:string,url:string}>
	 */
	private static function form_finding_actions( string $edit_url, bool $connect = true ): array {
		$actions = array(
			array(
				'label' => __( 'Edit form', 'click-trail-handler' ),
				'url'   => $edit_url,
			),
		);

		if ( $connect ) {
			$actions[] = array(
				'label' => __( 'Connect ClickTrail fields', 'click-trail-handler' ),
				'url'   => admin_url( 'admin.php?page=clicutcl-settings&tab=forms#forms-field-setup' ),
			);
		}

		return $actions;
	}

	/**
	 * Check whether Gravity Forms, WPForms, Everest Forms, Formidable Forms and Forminator have ct_* hidden fields in active forms.
	 *
	 * Gravity Forms, WPForms and Forminator require manually placed ct_* hidden fields for
	 * attribution data to be captured in form entries. When those fields are absent,
	 * attribution silently fails. This check surfaces a warning per affected form
	 * with links to the form editor and to the one-click field setup (`actions`).
	 *
	 * @return array<int,array<string,mixed>> Findings with `code` and the private `_context`.
	 */
	private static function form_items(): array {
		$findings = array();

		// --- Gravity Forms ---
		if ( class_exists( 'GFForms' ) && class_exists( 'GFAPI' ) && class_exists( 'CLICUTCL\\Integrations\\Forms\\Gravity_Forms_Adapter' ) ) {
			// Same rule as Gravity_Forms_Adapter: dynamic population on and a `ct_<key>` parameter name for a mapped key.
			$gf_adapter = new \CLICUTCL\Integrations\Forms\Gravity_Forms_Adapter();
			$gf_forms   = \GFAPI::get_forms( true ); // active forms only.
			if ( is_array( $gf_forms ) ) {
				foreach ( $gf_forms as $form ) {
					$form_id    = isset( $form['id'] ) ? (int) $form['id'] : 0;
					$form_title = isset( $form['title'] ) ? (string) $form['title'] : "Form #{$form_id}";
					$fields     = isset( $form['fields'] ) && is_array( $form['fields'] ) ? $form['fields'] : array();

					$has_ct = false;
					foreach ( $fields as $field ) {
						if ( $gf_adapter->is_marked_field( $field ) ) {
							$has_ct = true;
							break;
						}
					}

					if ( ! $has_ct ) {
						$edit_url   = admin_url( 'admin.php?page=gf_edit_forms&id=' . $form_id );
						$findings[] = array(
							'code'     => 'forms.no_attribution_fields',
							'severity' => 'medium',
							'title'    => sprintf(
								/* translators: %s: form title. */
								__( 'Gravity Forms: "%s" has no ct_* attribution fields', 'click-trail-handler' ),
								$form_title
							),
							'detail'   => __( 'Add Hidden fields with "Allow field to be populated dynamically" on and the Parameter Name set to a ClickTrail key such as ct_lt_source, ct_ft_source or ct_gclid to capture attribution in this entry.', 'click-trail-handler' ),
							'actions'  => self::form_finding_actions( $edit_url ),
							'_context' => array(
								'builder' => 'gravity',
								'form_id' => $form_id,
							),
						);
					}
				}
			}
		}

		// --- WPForms ---
		if ( function_exists( 'wpforms' ) && class_exists( 'CLICUTCL\\Integrations\\Forms\\WPForms_Adapter' ) ) {
			$wpforms_obj = wpforms();
			if ( $wpforms_obj && isset( $wpforms_obj->form ) && method_exists( $wpforms_obj->form, 'get' ) ) {
				$wpf_forms = $wpforms_obj->form->get( '', array( 'status' => 'publish' ) );
				// Same rule as WPForms_Adapter: a CSS class token or a label that is exactly `ct_<key>` for a mapped key.
				$wpf_adapter = new \CLICUTCL\Integrations\Forms\WPForms_Adapter();
				if ( is_array( $wpf_forms ) ) {
					foreach ( $wpf_forms as $form ) {
						$form_id    = isset( $form->ID ) ? (int) $form->ID : 0;
						$form_title = isset( $form->post_title ) ? (string) $form->post_title : "Form #{$form_id}";
						$form_data  = isset( $form->post_content ) ? json_decode( $form->post_content, true ) : array();
						$form_data  = is_array( $form_data ) ? $form_data : array();
						$fields     = isset( $form_data['fields'] ) && is_array( $form_data['fields'] ) ? $form_data['fields'] : array();

						$has_ct = false;
						foreach ( $fields as $field ) {
							if ( $wpf_adapter->is_marked_field( $field ) ) {
								$has_ct = true;
								break;
							}
						}

						if ( ! $has_ct ) {
							$edit_url   = admin_url( 'admin.php?page=wpforms-builder&action=edit&form_id=' . $form_id );
							$findings[] = array(
								'code'     => 'forms.no_attribution_fields',
								'severity' => 'medium',
								'title'    => sprintf(
									/* translators: %s: form title. */
									__( 'WPForms: "%s" has no ct_* attribution fields', 'click-trail-handler' ),
									$form_title
								),
								'detail'   => __( 'Add fields with a ClickTrail key as their CSS class, such as ct_lt_source, ct_ft_source or ct_gclid, to capture attribution in this entry. Use a Hidden field (WPForms Pro) or, on WPForms Lite, a Single Line Text field hidden with CSS.', 'click-trail-handler' ),
								'actions'  => self::form_finding_actions( $edit_url ),
								'_context' => array(
									'builder' => 'wpforms',
									'form_id' => $form_id,
								),
							);
						}
					}
				}
			}
		}

		// --- Everest Forms ---
		if ( function_exists( 'evf' ) && class_exists( 'CLICUTCL\\Integrations\\Forms\\Everest_Forms_Adapter' ) ) {
			$evf_obj = evf();
			if ( is_object( $evf_obj ) && isset( $evf_obj->form ) && is_object( $evf_obj->form ) && method_exists( $evf_obj->form, 'get_multiple' ) ) {
				// Same rule as Everest_Forms_Adapter: a Hidden field whose label is exactly `ct_<key>` or whose CSS Classes carry a `ct_<key>` token, for a mapped key.
				$everest_adapter = new \CLICUTCL\Integrations\Forms\Everest_Forms_Adapter();
				$everest_forms   = $evf_obj->form->get_multiple();
				if ( is_array( $everest_forms ) ) {
					foreach ( $everest_forms as $form ) {
						$form_id    = isset( $form->ID ) ? (int) $form->ID : 0;
						$form_title = isset( $form->post_title ) && '' !== (string) $form->post_title ? (string) $form->post_title : "Form #{$form_id}";
						$form_data  = isset( $form->post_content ) ? json_decode( (string) $form->post_content, true ) : array();
						$fields     = is_array( $form_data ) && isset( $form_data['form_fields'] ) && is_array( $form_data['form_fields'] ) ? $form_data['form_fields'] : array();

						$has_ct = false;
						foreach ( $fields as $field ) {
							if ( $everest_adapter->is_marked_field( $field ) ) {
								$has_ct = true;
								break;
							}
						}

						if ( ! $has_ct ) {
							$edit_url   = admin_url( 'admin.php?page=evf-builder&tab=fields&form_id=' . $form_id );
							$findings[] = array(
								'code'     => 'forms.no_attribution_fields',
								'severity' => 'medium',
								'title'    => sprintf(
									/* translators: %s: form title. */
									__( 'Everest Forms: "%s" has no ct_* attribution fields', 'click-trail-handler' ),
									$form_title
								),
								'detail'   => __( 'Add Hidden fields labelled ct_lt_source, ct_gclid, etc. (or with that CSS class) to capture attribution in this entry. ClickTrail fills them when the form is submitted.', 'click-trail-handler' ),
								'actions'  => self::form_finding_actions( $edit_url, false ),
								'_context' => array(
									'builder' => 'everest',
									'form_id' => $form_id,
								),
							);
						}
					}
				}
			}
		}

		// --- Formidable Forms ---
		if ( class_exists( 'FrmForm' ) && class_exists( 'FrmField' ) && class_exists( 'CLICUTCL\\Integrations\\Forms\\Formidable_Adapter' ) && is_callable( array( 'FrmForm', 'get_published_forms' ) ) ) {
			// Same rule as Formidable_Adapter: a hidden field whose field key (or exact label) is `ct_<key>` for a mapped key.
			$formidable_adapter = new \CLICUTCL\Integrations\Forms\Formidable_Adapter();
			$formidable_forms   = \FrmForm::get_published_forms();
			if ( is_array( $formidable_forms ) ) {
				foreach ( $formidable_forms as $form ) {
					$form_id    = isset( $form->id ) ? (int) $form->id : 0;
					$form_title = isset( $form->name ) && '' !== (string) $form->name ? (string) $form->name : "Form #{$form_id}";
					$fields     = \FrmField::get_all_for_form( $form_id );

					$has_ct = false;
					foreach ( is_array( $fields ) ? $fields : array() as $field ) {
						if ( $formidable_adapter->is_marked_field( $field ) ) {
							$has_ct = true;
							break;
						}
					}

					if ( ! $has_ct ) {
						$edit_url   = admin_url( 'admin.php?page=formidable&frm_action=edit&id=' . $form_id );
						$findings[] = array(
							'code'     => 'forms.no_attribution_fields',
							'severity' => 'medium',
							'title'    => sprintf(
								/* translators: %s: form title. */
								__( 'Formidable Forms: "%s" has no ct_* attribution fields', 'click-trail-handler' ),
								$form_title
							),
							'detail'   => __( 'Add Hidden fields whose Field Key is ct_lt_source, ct_gclid, etc. (Formidable adds a number when a key is already used, e.g. ct_gclid2) to capture attribution in this entry.', 'click-trail-handler' ),
							'actions'  => self::form_finding_actions( $edit_url ),
							'_context' => array(
								'builder' => 'formidable',
								'form_id' => $form_id,
							),
						);
					}
				}
			}
		}

		// --- Forminator ---
		if ( class_exists( 'Forminator_API' ) && class_exists( 'CLICUTCL\\Integrations\\Forms\\Forminator_Adapter' ) ) {
			$forminator_forms = \Forminator_API::get_forms( null, 1, 100, 'publish' );
			// Same rule as Forminator_Adapter: a Hidden field with a `ct_<key>` custom CSS class token, a label that is exactly `ct_<key>`, or the Default value "Custom value" set to exactly `ct_<key>`, for a mapped key.
			$forminator_adapter = new \CLICUTCL\Integrations\Forms\Forminator_Adapter();
			if ( is_array( $forminator_forms ) ) {
				foreach ( $forminator_forms as $form ) {
					if ( ! is_object( $form ) || ! method_exists( $form, 'get_fields' ) ) {
						continue;
					}
					$form_id    = isset( $form->id ) ? (int) $form->id : 0;
					$form_title = isset( $form->settings['formName'] ) ? (string) $form->settings['formName'] : "Form #{$form_id}";

					$has_ct = false;
					foreach ( (array) $form->get_fields() as $field ) {
						$settings = is_object( $field ) && method_exists( $field, 'to_formatted_array' ) ? $field->to_formatted_array() : array();
						if ( $forminator_adapter->is_marked_field( $settings ) ) {
							$has_ct = true;
							break;
						}
					}

					if ( ! $has_ct ) {
						$edit_url   = admin_url( 'admin.php?page=forminator-cform-wizard&id=' . $form_id );
						$findings[] = array(
							'code'     => 'forms.no_attribution_fields',
							'severity' => 'medium',
							'title'    => sprintf(
								/* translators: %s: form title. */
								__( 'Forminator: "%s" has no ct_* attribution fields', 'click-trail-handler' ),
								$form_title
							),
							'detail'   => __( 'Add Hidden fields with a ClickTrail key as their custom CSS class, such as ct_lt_source, ct_ft_source or ct_gclid, to capture attribution in this entry. ClickTrail fills them when the form is submitted.', 'click-trail-handler' ),
							'actions'  => self::form_finding_actions( $edit_url ),
							'_context' => array(
								'builder' => 'forminator',
								'form_id' => $form_id,
							),
						);
					}
				}
			}
		}

		return $findings;
	}
}
