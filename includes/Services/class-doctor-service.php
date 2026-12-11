<?php
/**
 * Doctor: one report over the read-only services.
 *
 * @package ClickTrail
 */

namespace CLICUTCL\Services;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * `doctor`: runs the section services in a fixed order and merges their findings (spec 040 US6).
 *
 * Findings carry `source` (the section id), are deduplicated by code and context (first section
 * wins), sorted by severity, section order and code, and cut at `MAX_FINDINGS`. Evidence is not
 * merged. A section that throws becomes the warning `section.unavailable` and the others still report.
 * Neither conversions listing nor the attribution summary is run. `build()` performs no permission
 * check and must never be wired to an external surface.
 */
final class Doctor_Service {

	public const SCHEMA = 'clicktrail/doctor.v1';

	public const MAX_FINDINGS = 100;

	/**
	 * Section id => service class, in report order.
	 */
	public const SECTIONS = array(
		'get-status'          => Status_Service::class,
		'get-compatibility'   => Compatibility_Service::class,
		'get-tracking-health' => Tracking_Health_Service::class,
		'get-delivery-health' => Delivery_Health_Service::class,
		'check-consent'       => Consent_Check_Service::class,
		'list-integrations'   => Integrations_Service::class,
		'conflict-scan'       => Conflict_Scan::class,
	);

	/**
	 * Build the doctor envelope.
	 *
	 * @param array<string,mixed> $input Unused; the operation takes no input.
	 * @param int|null            $now   Generation time (Unix); defaults to now.
	 * @return Result
	 */
	public static function build( array $input = array(), ?int $now = null ): Result {
		$now      = $now ?? time();
		$result   = new Result( self::SCHEMA, $now );
		$sections = array();

		foreach ( self::SECTIONS as $id => $class ) {
			$schema = (string) constant( $class . '::SCHEMA' );
			try {
				$section = call_user_func( array( $class, 'build' ), array(), $now );
			} catch ( \Throwable $e ) {
				$result->add_warning(
					'section.unavailable',
					sprintf(
						/* translators: 1: section id, such as get-status. 2: redacted error text. */
						__( 'Section %1$s could not run: %2$s', 'click-trail-handler' ),
						$id,
						Redactor::error_text( $e->getMessage() )
					)
				);
				$sections[] = array(
					'id'       => $id,
					'schema'   => $schema,
					'status'   => 'unavailable',
					'findings' => 0,
				);
				continue;
			}
			$result->merge_findings( $section, $id );
			$sections[] = array(
				'id'       => $id,
				'schema'   => $schema,
				'status'   => $section->status(),
				'findings' => count( $section->findings() ),
			);
		}

		$counts = array_fill_keys( Result::SEVERITIES, 0 );
		foreach ( $result->findings() as $finding ) {
			++$counts[ $finding['severity'] ];
		}

		$result->sort_findings( self::MAX_FINDINGS );
		$result->set_data(
			array(
				'overall'  => $result->status(),
				'sections' => $sections,
				'counts'   => $counts,
			)
		);
		$result->add_evidence( 'doctor.sections', 'inference', $now, __( 'Findings of the section operations; read those operations for their evidence.', 'click-trail-handler' ) );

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
		$int    = array( 'type' => 'integer' );
		$counts = array();
		foreach ( Result::SEVERITIES as $severity ) {
			$counts[ $severity ] = $int;
		}

		return Result::envelope_schema(
			self::SCHEMA,
			array(
				'type'       => 'object',
				'properties' => array(
					'overall'  => array(
						'type' => 'string',
						'enum' => Result::STATUSES,
					),
					'sections' => array(
						'type'        => 'array',
						'description' => 'Sections in fixed order.',
						'items'       => array(
							'type'       => 'object',
							'properties' => array(
								'id'       => array(
									'type' => 'string',
									'enum' => array_keys( self::SECTIONS ),
								),
								'schema'   => array(
									'type'        => 'string',
									'description' => 'Schema id of the section envelope.',
								),
								'status'   => array(
									'type' => 'string',
									'enum' => array_merge( Result::STATUSES, array( 'unavailable' ) ),
								),
								'findings' => $int,
							),
						),
					),
					'counts'   => array(
						'type'        => 'object',
						'description' => 'Findings per severity after de-duplication, before the cap of 100.',
						'properties'  => $counts,
					),
				),
			)
		);
	}
}
