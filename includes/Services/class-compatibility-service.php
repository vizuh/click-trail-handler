<?php
/**
 * Compatibility service.
 *
 * @package ClickTrail
 */

namespace CLICUTCL\Services;

use CLICUTCL\Abilities\Registrar;
use CLICUTCL\Admin\Setup_Detector;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * `get-compatibility`: WordPress and PHP versions, the Abilities API, caching and optimizer plugins,
 * call tracking, WooCommerce order storage and the object cache (spec 040 US1).
 *
 * All evidence is `inference`. FlyingPress and call tracking use the conflict scan's codes
 * (`optimizer.flyingpress_delay`, `call_tracking.detected`): one condition, one code (FR-041). `build()` performs no permission check and must never be wired to an
 * external surface.
 */
final class Compatibility_Service {

	public const SCHEMA = 'clicktrail/compatibility.v1';

	public const WP_MINIMUM = '6.5';

	public const PHP_MINIMUM = '8.1';

	private const MAX_LABELS = 20;

	/**
	 * Build the compatibility envelope.
	 *
	 * @param array<string,mixed> $input Unused; the operation takes no input.
	 * @param int|null            $now   Generation time (Unix); defaults to now.
	 * @return Result
	 */
	public static function build( array $input = array(), ?int $now = null ): Result {
		$now       = $now ?? time();
		$result    = new Result( self::SCHEMA, $now );
		$abilities = Registrar::available();
		$caching   = self::labels( Setup_Detector::detect_caching() );
		$calls     = self::labels( Setup_Detector::detect_call_tracking() );
		$delay     = '' !== Setup_Detector::flyingpress_delay_warning();

		$result->set_data(
			array(
				'wordpress'        => array(
					'version' => self::version( get_bloginfo( 'version' ) ),
					'minimum' => self::WP_MINIMUM,
				),
				'php'              => array(
					'version' => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION,
					'minimum' => self::PHP_MINIMUM,
				),
				'abilities_api'    => array(
					'available' => $abilities,
				),
				'wp_cli'           => array(
					'runtime' => defined( 'WP_CLI' ) && WP_CLI,
				),
				'caching'          => $caching,
				'optimizer'        => array(
					'flyingpress'               => Setup_Detector::detect_flyingpress(),
					'flyingpress_delay_warning' => $delay,
				),
				'call_tracking'    => $calls,
				'woocommerce'      => array(
					'active' => Setup_Detector::detect_woocommerce(),
					'hpos'   => self::hpos(),
				),
				'action_scheduler' => function_exists( 'as_schedule_recurring_action' ),
				'object_cache'     => (bool) wp_using_ext_object_cache(),
				'multisite'        => (bool) is_multisite(),
			)
		);

		if ( ! $abilities ) {
			$result->add_finding(
				'compat.abilities_api_unavailable',
				'info',
				'inference',
				__( 'The WordPress Abilities API is not available (WordPress 6.9 or later).', 'click-trail-handler' )
			);
		}
		if ( array() !== $caching ) {
			$result->add_finding(
				'compat.caching_detected',
				'info',
				'inference',
				__( 'A caching or script optimization plugin is active.', 'click-trail-handler' ),
				array( 'count' => count( $caching ) )
			);
		}
		if ( $delay ) {
			$result->add_finding(
				'optimizer.flyingpress_delay',
				'medium',
				'inference',
				__( 'FlyingPress detected; check that Delay JavaScript excludes the ClickTrail scripts.', 'click-trail-handler' )
			);
		}
		if ( array() !== $calls ) {
			$result->add_finding(
				'call_tracking.detected',
				'info',
				'inference',
				/* translators: %d: number of call tracking providers detected. */
				sprintf( __( 'Call tracking script detected (%d provider).', 'click-trail-handler' ), count( $calls ) ),
				array( 'count' => count( $calls ) )
			);
		}

		$result->add_evidence( 'compat.environment', 'inference', $now, __( 'Versions, functions, constants and active plugins.', 'click-trail-handler' ) );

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
		$bool    = array( 'type' => 'boolean' );
		$version = array(
			'type'       => 'object',
			'properties' => array(
				'version' => array(
					'type'        => 'string',
					'description' => 'Version string (digits, letters, dots and hyphens).',
				),
				'minimum' => array(
					'type'        => 'string',
					'description' => 'Minimum version this plugin supports.',
				),
			),
		);
		$labels  = static function ( string $what ): array {
			return array(
				'type'        => 'array',
				'description' => $what . ' At most 20.',
				'items'       => array(
					'type'        => 'string',
					'description' => 'Plugin-owned detection label.',
				),
			);
		};

		return Result::envelope_schema(
			self::SCHEMA,
			array(
				'type'       => 'object',
				'properties' => array(
					'wordpress'        => $version,
					'php'              => $version,
					'abilities_api'    => array(
						'type'       => 'object',
						'properties' => array( 'available' => $bool ),
					),
					'wp_cli'           => array(
						'type'       => 'object',
						'properties' => array( 'runtime' => $bool ),
					),
					'caching'          => $labels( 'Caching and optimization plugins detected.' ),
					'optimizer'        => array(
						'type'       => 'object',
						'properties' => array(
							'flyingpress'               => $bool,
							'flyingpress_delay_warning' => $bool,
						),
					),
					'call_tracking'    => $labels( 'Call tracking tools detected.' ),
					'woocommerce'      => array(
						'type'       => 'object',
						'properties' => array(
							'active' => $bool,
							'hpos'   => array(
								'type'        => array( 'boolean', 'null' ),
								'description' => 'Whether WooCommerce stores orders in its own tables; null when unknown.',
							),
						),
					),
					'action_scheduler' => $bool,
					'object_cache'     => $bool,
					'multisite'        => $bool,
				),
			)
		);
	}

	/**
	 * Detection labels as a bounded list of strings.
	 *
	 * @param array<int,mixed> $labels Labels.
	 * @return string[]
	 */
	private static function labels( array $labels ): array {
		$out = array();
		foreach ( array_slice( array_values( $labels ), 0, self::MAX_LABELS ) as $label ) {
			$out[] = Redactor::text( $label, 64 );
		}
		return $out;
	}

	/**
	 * A version string reduced to digits, letters, dots and hyphens.
	 *
	 * @param mixed $version Version.
	 * @return string
	 */
	private static function version( $version ): string {
		return is_scalar( $version ) ? substr( (string) preg_replace( '/[^0-9A-Za-z.\-]/', '', (string) $version ), 0, 20 ) : '';
	}

	/**
	 * Whether WooCommerce uses its order tables (HPOS); null when WooCommerce cannot say. Same check as
	 * `Order_Attribution_Coverage`.
	 *
	 * @return bool|null
	 */
	private static function hpos(): ?bool {
		$util = '\Automattic\WooCommerce\Utilities\OrderUtil';
		if ( ! class_exists( $util ) ) {
			return null;
		}
		$check = array( $util, 'custom_orders_table_usage_is_enabled' );
		return is_callable( $check ) ? (bool) call_user_func( $check ) : null;
	}
}
