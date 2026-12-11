<?php
/**
 * Integrations service.
 *
 * @package ClickTrail
 */

namespace CLICUTCL\Services;

use CLICUTCL\Admin\Conversions_Query;
use CLICUTCL\Admin\Setup_Detector;
use CLICUTCL\Integrations\Form_Integration_Manager;
use CLICUTCL\Integrations\Ultimate_Member;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * `list-integrations`: which integrations are detected, whether capture is on, and whether a
 * conversion from each was ever stored (spec 040 US1).
 *
 * Detection is inference; a stored conversion is runtime evidence. `build()` performs no permission
 * check and must never be wired to an external surface.
 */
final class Integrations_Service {

	public const SCHEMA = 'clicktrail/integrations.v1';

	/**
	 * `Setup_Detector::detect_forms()` key => integration key as stored on conversions
	 * (`Form_Integration_Manager::PLATFORM_KEYS` value).
	 */
	public const DETECTOR_PLATFORMS = array(
		'cf7'            => 'contact-form-7',
		'gf'             => 'gravityforms',
		'wpforms'        => 'wpforms',
		'elementor'      => 'elementor_forms',
		'everest'        => 'everestforms',
		'fluent'         => 'fluentform',
		'formidable'     => 'formidable',
		'forminator'     => 'forminator',
		'jetformbuilder' => 'jetformbuilder',
		'kadence_forms'  => 'kadence_forms',
		'metform'        => 'metform',
		'ninja'          => 'ninjaforms',
		'sureforms'      => 'sureforms',
	);

	public const KINDS = array( 'all', 'form', 'commerce', 'membership' );

	public const STATES = array( 'not_detected', 'detected_capture_off', 'detected_not_runtime_tested', 'runtime_observed' );

	private const MAX_ITEMS = 40;

	private const MAX_UNMATCHED = 50;

	/**
	 * Build the integrations envelope.
	 *
	 * @param array<string,mixed> $input `kind`.
	 * @param int|null            $now   Generation time (Unix); defaults to now.
	 * @return Result
	 */
	public static function build( array $input = array(), ?int $now = null ): Result {
		$now    = $now ?? time();
		$result = new Result( self::SCHEMA, $now );
		$kind   = Redactor::enum( $input['kind'] ?? 'all', self::KINDS, 'all' );
		$ready  = Conversions_Query::storage_ready();
		$stored = $ready ? Conversions_Query::integrations() : array();
		$items  = array();
		$known  = array();

		foreach ( self::candidates() as $candidate ) {
			$known[ $candidate['key'] ] = true;
			if ( 'all' !== $kind && $kind !== $candidate['kind'] ) {
				continue;
			}
			$seen    = in_array( $candidate['key'], $stored, true );
			$capture = $candidate['capture_enabled'];
			if ( $seen ) {
				$state = 'runtime_observed';
			} elseif ( ! $candidate['detected'] ) {
				$state = 'not_detected';
			} elseif ( false === $capture ) {
				$state = 'detected_capture_off';
			} else {
				$state = 'detected_not_runtime_tested';
			}
			$items[] = array(
				'key'             => $candidate['key'],
				'label'           => $candidate['label'],
				'kind'            => $candidate['kind'],
				'detected'        => $candidate['detected'],
				'capture_enabled' => $capture,
				'runtime_seen'    => $seen,
				'state'           => $state,
			);
		}

		$unmatched = array();
		foreach ( $stored as $key ) {
			if ( ! isset( $known[ $key ] ) && count( $unmatched ) < self::MAX_UNMATCHED ) {
				$unmatched[] = Redactor::text( $key, 40 );
			}
		}

		$result->set_data(
			array(
				'items'                  => array_slice( $items, 0, self::MAX_ITEMS ),
				'runtime_keys_unmatched' => $unmatched,
				'storage_ready'          => $ready,
			)
		);

		foreach ( $items as $item ) {
			if ( 'detected_not_runtime_tested' === $item['state'] ) {
				$result->add_finding(
					'integrations.detected_not_runtime_tested',
					'info',
					'inference',
					__( 'An integration is detected, but no conversion from it has been stored yet.', 'click-trail-handler' ),
					array( 'key' => $item['key'] )
				);
			} elseif ( 'detected_capture_off' === $item['state'] ) {
				$result->add_finding(
					'integrations.detected_capture_off',
					'medium',
					'configuration',
					__( 'An integration is detected, but its form capture is switched off.', 'click-trail-handler' ),
					array( 'key' => $item['key'] )
				);
			}
		}

		if ( ! $ready ) {
			$result->add_warning( 'storage.not_ready', __( 'The conversions table is not ready; no stored conversion was read.', 'click-trail-handler' ) );
		}

		$result->add_evidence( 'integrations.detection', 'inference', $now, __( 'Active plugin classes and constants.', 'click-trail-handler' ) );
		$result->add_evidence( 'integrations.capture', 'configuration', $now, __( 'Form capture switches in the tracking settings.', 'click-trail-handler' ) );
		if ( array() !== $stored ) {
			$result->add_evidence( 'integrations.stored_conversions', 'runtime', $now, __( 'Integration keys of stored conversions.', 'click-trail-handler' ) );
		}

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
			'properties' => array(
				'kind' => array(
					'type'        => 'string',
					'enum'        => self::KINDS,
					'default'     => 'all',
					'description' => 'Which integrations to list.',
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
		return Result::envelope_schema(
			self::SCHEMA,
			array(
				'type'       => 'object',
				'properties' => array(
					'items'                  => array(
						'type'        => 'array',
						'description' => 'At most 40 items.',
						'items'       => array(
							'type'       => 'object',
							'properties' => array(
								'key'             => array(
									'type'        => 'string',
									'description' => 'Integration key as stored on conversions (plugin-owned slug).',
								),
								'label'           => array(
									'type'        => 'string',
									'description' => 'Plugin-owned integration label.',
								),
								'kind'            => array(
									'type' => 'string',
									'enum' => array( 'form', 'commerce', 'membership' ),
								),
								'detected'        => array( 'type' => 'boolean' ),
								'capture_enabled' => array(
									'type'        => array( 'boolean', 'null' ),
									'description' => 'Null where the integration has no capture switch.',
								),
								'runtime_seen'    => array( 'type' => 'boolean' ),
								'state'           => array(
									'type' => 'string',
									'enum' => self::STATES,
								),
							),
						),
					),
					'runtime_keys_unmatched' => array(
						'type'        => 'array',
						'description' => 'Stored integration keys with no item above, for example webhook providers; at most 50.',
						'items'       => array(
							'type'        => 'string',
							'description' => Result::UNTRUSTED . ' Integration key read from stored conversions.',
						),
					),
					'storage_ready'          => array( 'type' => 'boolean' ),
				),
			)
		);
	}

	/**
	 * Every integration this service knows, in a fixed order.
	 *
	 * @return array<int,array{key:string,label:string,kind:string,detected:bool,capture_enabled:?bool}>
	 */
	private static function candidates(): array {
		$out = array();
		foreach ( Setup_Detector::detect_forms() as $form ) {
			$platform = self::DETECTOR_PLATFORMS[ (string) $form['key'] ] ?? '';
			if ( '' === $platform ) {
				continue;
			}
			$out[] = array(
				'key'             => $platform,
				'label'           => (string) $form['label'],
				'kind'            => 'form',
				'detected'        => ! empty( $form['active'] ),
				'capture_enabled' => (bool) Form_Integration_Manager::capture_enabled( $platform ),
			);
		}
		$out[] = array(
			'key'             => 'woocommerce',
			'label'           => 'WooCommerce',
			'kind'            => 'commerce',
			'detected'        => Setup_Detector::detect_woocommerce(),
			'capture_enabled' => null,
		);
		$out[] = array(
			'key'             => 'edd',
			'label'           => 'Easy Digital Downloads',
			'kind'            => 'commerce',
			'detected'        => Setup_Detector::detect_edd(),
			'capture_enabled' => null,
		);
		$out[] = array(
			'key'             => Ultimate_Member::PLATFORM,
			'label'           => 'Ultimate Member',
			'kind'            => 'membership',
			'detected'        => Setup_Detector::detect_ultimate_member(),
			'capture_enabled' => null,
		);
		return $out;
	}
}
