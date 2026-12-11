<?php
/**
 * Plugin status service.
 *
 * @package ClickTrail
 */

namespace CLICUTCL\Services;

use CLICUTCL\Database\Installer;
use CLICUTCL\Modules\Consent_Mode\Consent_Mode_Settings;
use CLICUTCL\Modules\GTM\GTM_Settings;
use CLICUTCL\Server_Side\Dispatcher;
use CLICUTCL\Settings\Attribution_Settings;
use CLICUTCL\Tracking\Settings as Tracking_Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * `get-status`: versions, table readiness, feature flags and module switches (spec 040 US1).
 *
 * `build()` performs no permission check and must never be wired to an external surface; surfaces call
 * `Operations::run()`, which checks access first.
 */
final class Status_Service {

	public const SCHEMA = 'clicktrail/status.v1';

	/**
	 * Table readiness options owned by `Installer` (private constants there; pinned by a reflection test).
	 */
	private const READY_OPTIONS = array(
		'events'        => 'clicutcl_events_table_ready',
		'queue'         => 'clicutcl_queue_table_ready',
		'whatsapp_refs' => 'clicutcl_whatsapp_refs_table_ready',
	);

	/**
	 * Environment types `wp_get_environment_type()` can return.
	 */
	private const ENVIRONMENTS = array( 'local', 'development', 'staging', 'production' );

	/**
	 * Most surface failures listed.
	 */
	private const MAX_FAILED_SURFACES = 5;

	/**
	 * Build the status envelope.
	 *
	 * @param array<string,mixed> $input Unused; the operation takes no input.
	 * @param int|null            $now   Generation time (Unix); defaults to now.
	 * @return Result
	 */
	public static function build( array $input = array(), ?int $now = null ): Result {
		$now    = $now ?? time();
		$result = new Result( self::SCHEMA, $now );

		$db_version  = absint( get_option( Installer::DB_VERSION_OPTION, 0 ) );
		$tables      = array(
			'events'        => self::ready_option( self::READY_OPTIONS['events'] ),
			'queue'         => self::ready_option( self::READY_OPTIONS['queue'] ),
			'touch_events'  => Installer::touch_events_table_ready(),
			'whatsapp_refs' => self::ready_option( self::READY_OPTIONS['whatsapp_refs'] ),
		);
		$tracking    = Tracking_Settings::get_for_admin();
		$flags       = array();
		$defaults    = Tracking_Settings::defaults();
		$attribution = get_option( Attribution_Settings::OPTION_NAME, array() );
		$attribution = is_array( $attribution ) ? $attribution : array();
		$delivery_on = (bool) Dispatcher::is_enabled();

		foreach ( array_keys( $defaults['feature_flags'] ) as $flag ) {
			$flags[ (string) $flag ] = ! empty( $tracking['feature_flags'][ $flag ] );
		}

		$failed = array();
		foreach ( array_slice( Surfaces::failures(), 0, self::MAX_FAILED_SURFACES ) as $failure ) {
			$failed[] = (string) $failure['class'];
		}

		$result->set_data(
			array(
				'plugin_version' => defined( 'CLICUTCL_VERSION' ) ? (string) CLICUTCL_VERSION : '',
				'db'             => array(
					'version'          => $db_version,
					'expected_version' => Installer::DB_VERSION,
					'tables'           => $tables,
				),
				'feature_flags'  => $flags,
				'modules'        => array(
					'client_fallback'      => ! empty( self::attribution_value( $attribution, 'enable_js_injection', 1 ) ),
					'whatsapp'             => ! empty( self::attribution_value( $attribution, 'enable_whatsapp', 1 ) ),
					'cross_domain'         => ! empty( self::attribution_value( $attribution, 'enable_link_decoration', 0 ) ) || ! empty( self::attribution_value( $attribution, 'enable_cross_domain_token', 0 ) ),
					'consent_mode'         => (bool) ( new Consent_Mode_Settings() )->is_consent_mode_enabled(),
					'server_side_delivery' => $delivery_on,
					'gtm_mode'             => Redactor::enum( ( new GTM_Settings() )->get_mode(), array( 'standard', 'sgtm' ), 'standard' ),
				),
				'site'           => array(
					'multisite'   => (bool) is_multisite(),
					'environment' => Redactor::enum( wp_get_environment_type(), self::ENVIRONMENTS, 'production' ),
				),
				'surfaces'       => array(
					'failed' => $failed,
				),
			)
		);

		if ( $db_version < Installer::DB_VERSION ) {
			// Spec 045 FR-028 to FR-030, extended by the 2.0.0 release review: from TOUCH_EVENTS_LEGACY_DB_VERSION
			// (a 1.x table) on, conversions are recorded while the newer schema steps are pending, so the
			// message must not read as "capture stopped".
			$result->add_finding(
				'storage.db_version_behind',
				'high',
				'configuration',
				$db_version >= Installer::TOUCH_EVENTS_LEGACY_DB_VERSION
					? __( 'A ClickTrail database upgrade is pending. Conversions are still recorded; the columns added by the upgrade stay empty until it runs.', 'click-trail-handler' )
					: __( 'The ClickTrail database schema is older than this plugin version expects.', 'click-trail-handler' ),
				array(
					'version'  => $db_version,
					'expected' => Installer::DB_VERSION,
				)
			);
		}

		foreach ( $tables as $table => $ready ) {
			if ( false !== $ready ) {
				continue;
			}
			$result->add_finding(
				'storage.table_not_ready',
				self::table_severity( $table, $delivery_on, ! empty( self::attribution_value( $attribution, 'enable_whatsapp', 1 ) ) ),
				'configuration',
				__( 'A ClickTrail database table is not ready.', 'click-trail-handler' ),
				array( 'table' => $table )
			);
		}

		foreach ( $failed as $class ) {
			$result->add_finding(
				'surfaces.register_failed',
				'medium',
				'runtime',
				__( 'An agent or CLI surface failed to register.', 'click-trail-handler' ),
				array( 'class' => $class )
			);
		}

		$result->add_evidence( 'status.settings', 'configuration', $now, __( 'Stored ClickTrail settings and feature flags.', 'click-trail-handler' ) );
		$result->add_evidence( 'status.tables', 'runtime', null, __( 'Table readiness as last recorded by the installer.', 'click-trail-handler' ) );

		return $result;
	}

	/**
	 * Input schema.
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
		$bool      = array( 'type' => 'boolean' );
		$nullable  = array(
			'type'        => array( 'boolean', 'null' ),
			'description' => 'Readiness as last recorded; null when never checked.',
		);
		$flag_list = array();
		$defaults  = Tracking_Settings::defaults();
		foreach ( array_keys( $defaults['feature_flags'] ) as $flag ) {
			$flag_list[ (string) $flag ] = $bool;
		}

		return Result::envelope_schema(
			self::SCHEMA,
			array(
				'type'       => 'object',
				'properties' => array(
					'plugin_version' => array(
						'type'        => 'string',
						'description' => 'Plugin version.',
					),
					'db'             => array(
						'type'       => 'object',
						'properties' => array(
							'version'          => array( 'type' => 'integer' ),
							'expected_version' => array( 'type' => 'integer' ),
							'tables'           => array(
								'type'       => 'object',
								'properties' => array(
									'events'        => $nullable,
									'queue'         => $nullable,
									'touch_events'  => $nullable,
									'whatsapp_refs' => $nullable,
								),
							),
						),
					),
					'feature_flags'  => array(
						'type'       => 'object',
						'properties' => $flag_list,
					),
					'modules'        => array(
						'type'       => 'object',
						'properties' => array(
							'client_fallback'      => $bool,
							'whatsapp'             => $bool,
							'cross_domain'         => $bool,
							'consent_mode'         => $bool,
							'server_side_delivery' => $bool,
							'gtm_mode'             => array(
								'type' => 'string',
								'enum' => array( 'standard', 'sgtm' ),
							),
						),
					),
					'site'           => array(
						'type'       => 'object',
						'properties' => array(
							'multisite'   => $bool,
							'environment' => array(
								'type' => 'string',
								'enum' => self::ENVIRONMENTS,
							),
						),
					),
					'surfaces'       => array(
						'type'       => 'object',
						'properties' => array(
							'failed' => array(
								'type'        => 'array',
								'description' => 'Surface classes whose register() threw; at most 5.',
								'items'       => array(
									'type' => 'string',
									'enum' => Surfaces::SURFACES,
								),
							),
						),
					),
				),
			)
		);
	}

	/**
	 * A readiness option: true/false when recorded, null when never checked.
	 *
	 * @param string $option Option name.
	 * @return bool|null
	 */
	private static function ready_option( string $option ): ?bool {
		$value = get_option( $option, null );
		return null === $value ? null : (bool) absint( $value );
	}

	/**
	 * An attribution setting as `Admin::get_unified_admin_settings()` resolves it (stored value over the
	 * schema default).
	 *
	 * @param array<string,mixed> $options  Stored attribution option.
	 * @param string              $key      Key.
	 * @param int                 $fallback Schema default.
	 * @return mixed
	 */
	private static function attribution_value( array $options, string $key, int $fallback ) {
		return array_key_exists( $key, $options ) ? $options[ $key ] : $fallback;
	}

	/**
	 * Severity of a table that is not ready.
	 *
	 * @param string $table       Table key.
	 * @param bool   $delivery_on Server-side delivery enabled.
	 * @param bool   $whatsapp_on WhatsApp module enabled.
	 * @return string
	 */
	private static function table_severity( string $table, bool $delivery_on, bool $whatsapp_on ): string {
		switch ( $table ) {
			case 'events':
			case 'touch_events':
				return 'critical';
			case 'queue':
				return $delivery_on ? 'high' : 'info';
		}
		return $whatsapp_on ? 'low' : 'info';
	}
}
