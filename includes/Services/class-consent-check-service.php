<?php
/**
 * Consent configuration check.
 *
 * @package ClickTrail
 */

namespace CLICUTCL\Services;

use CLICUTCL\Admin\Setup_Detector;
use CLICUTCL\Modules\Consent_Mode\Consent_Mode_Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * `check-consent`: the consent-mode configuration and the consent platforms detected (spec 040 US1).
 *
 * Says nothing about whether consent works in a browser: every evidence item is `configuration` or
 * `inference`, and an enabled consent mode always carries `consent.needs_verification`. `build()`
 * performs no permission check and must never be wired to an external surface.
 */
final class Consent_Check_Service {

	public const SCHEMA = 'clicktrail/consent-check.v1';

	private const MAX_CMPS = 10;

	/**
	 * Build the consent-check envelope.
	 *
	 * @param array<string,mixed> $input Unused; the operation takes no input.
	 * @param int|null            $now   Generation time (Unix); defaults to now.
	 * @return Result
	 */
	public static function build( array $input = array(), ?int $now = null ): Result {
		$now       = $now ?? time();
		$result    = new Result( self::SCHEMA, $now );
		$settings  = new Consent_Mode_Settings();
		$enabled   = (bool) $settings->is_consent_mode_enabled();
		$sources   = array_keys( Consent_Mode_Settings::ALLOWED_CMP_SOURCES );
		$source    = Redactor::enum( $settings->get_cmp_source(), $sources, 'auto' );
		$regions   = $settings->get_regions();
		$suggested = Redactor::enum( Setup_Detector::suggested_cmp_source(), $sources, 'auto' );
		$detected  = array();
		$found     = array();

		foreach ( array_slice( Setup_Detector::detect_cmp(), 0, self::MAX_CMPS ) as $cmp ) {
			$found[]    = Redactor::enum( $cmp['cmp_source'] ?? '', $sources, 'auto' );
			$detected[] = array(
				'key'   => Redactor::enum( $cmp['key'] ?? '', $sources, 'custom' ),
				'label' => Redactor::text( $cmp['label'] ?? '', 64 ),
			);
		}

		$result->set_data(
			array(
				'consent_mode'         => array(
					'enabled'           => $enabled,
					'mode'              => Redactor::enum( $settings->get_mode(), array_keys( Consent_Mode_Settings::ALLOWED_MODES ), 'strict' ),
					'cmp_source'        => $source,
					'cmp_timeout_ms'    => (int) $settings->get_cmp_timeout_ms(),
					'regions_count'     => is_array( $regions ) ? count( $regions ) : 0,
					'gcm_analytics_key' => Redactor::key( $settings->get_gcm_analytics_key() ),
				),
				'detected_cmps'        => $detected,
				'suggested_cmp_source' => $suggested,
				'wp_consent_api'       => function_exists( 'wp_has_consent' ),
			)
		);

		if ( $enabled ) {
			$result->add_finding(
				'consent.needs_verification',
				'info',
				'configuration',
				__( 'Consent mode is enabled; verify in a browser that the banner choice reaches ClickTrail.', 'click-trail-handler' )
			);
			if ( array() === $detected ) {
				$result->add_finding(
					'consent.enabled_without_cmp',
					'low',
					'inference',
					__( 'Consent mode is enabled, but no consent platform was detected.', 'click-trail-handler' )
				);
			} elseif ( 'auto' !== $source && ! in_array( $source, $found, true ) ) {
				// Compared with every detected source, not with the suggestion: the suggestion is
				// `auto` whenever two sources are detected (a CMP plus the WP Consent API, typically).
				$result->add_finding(
					'consent.cmp_source_mismatch',
					'medium',
					'configuration',
					__( 'The configured consent source differs from the consent platform detected.', 'click-trail-handler' ),
					array(
						'cmp_source' => $source,
						'suggested'  => $suggested,
					)
				);
			}
		} elseif ( array() !== $detected ) {
			$result->add_finding(
				'consent.disabled_with_cmp_detected',
				'medium',
				'inference',
				__( 'A consent platform is active, but consent mode is disabled.', 'click-trail-handler' )
			);
		}

		$result->add_evidence( 'consent.settings', 'configuration', $now, __( 'Stored consent-mode settings.', 'click-trail-handler' ) );
		$result->add_evidence( 'consent.detection', 'inference', $now, __( 'Active consent platform plugins and constants.', 'click-trail-handler' ) );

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
		$sources = array(
			'type' => 'string',
			'enum' => array_keys( Consent_Mode_Settings::ALLOWED_CMP_SOURCES ),
		);

		return Result::envelope_schema(
			self::SCHEMA,
			array(
				'type'       => 'object',
				'properties' => array(
					'consent_mode'         => array(
						'type'       => 'object',
						'properties' => array(
							'enabled'           => array( 'type' => 'boolean' ),
							'mode'              => array(
								'type' => 'string',
								'enum' => array_keys( Consent_Mode_Settings::ALLOWED_MODES ),
							),
							'cmp_source'        => $sources,
							'cmp_timeout_ms'    => array( 'type' => 'integer' ),
							'regions_count'     => array( 'type' => 'integer' ),
							'gcm_analytics_key' => array(
								'type'        => 'string',
								'description' => 'Consent key (a-z, 0-9, underscore, hyphen).',
							),
						),
					),
					'detected_cmps'        => array(
						'type'        => 'array',
						'description' => 'At most 10.',
						'items'       => array(
							'type'       => 'object',
							'properties' => array(
								'key'   => $sources,
								'label' => array(
									'type'        => 'string',
									'description' => 'Plugin-owned consent platform label.',
								),
							),
						),
					),
					'suggested_cmp_source' => $sources,
					'wp_consent_api'       => array( 'type' => 'boolean' ),
				),
			)
		);
	}
}
