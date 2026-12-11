<?php
/**
 * Form inspection service.
 *
 * @package ClickTrail
 */

namespace CLICUTCL\Services;

use CLICUTCL\Admin\Form_Field_Connector;
use CLICUTCL\Integrations\Form_Integration_Manager;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * `inspect-form`: which forms of the builders the one-click field setup supports carry the standard
 * `ct_*` fields (spec 040 US1).
 *
 * Reads `Form_Field_Connector::list_forms()` only; never connects anything. Form titles are written by
 * site users and appear only in `data` (marked untrusted), never in a finding message. `build()`
 * performs no permission check and must never be wired to an external surface.
 */
final class Form_Inspection_Service {

	public const SCHEMA = 'clicktrail/form-inspection.v1';

	public const MAX_FORMS = 100;

	public const DEFAULT_LIMIT = 50;

	public const MAX_FINDINGS = 20;

	/**
	 * Builder slug => integration key (`Form_Integration_Manager::PLATFORM_KEYS` value).
	 */
	public const BUILDER_PLATFORMS = array(
		'gravity'    => 'gravityforms',
		'wpforms'    => 'wpforms',
		'formidable' => 'formidable',
		'forminator' => 'forminator',
	);

	/**
	 * Builder slug => label, the only builder text a message names.
	 */
	public const BUILDER_LABELS = array(
		'gravity'    => 'Gravity Forms',
		'wpforms'    => 'WPForms',
		'formidable' => 'Formidable Forms',
		'forminator' => 'Forminator',
	);

	public const STATES = array( 'connected', 'partial', 'none' );

	/**
	 * Build the form-inspection envelope.
	 *
	 * @param array<string,mixed> $input `builder`, `form_id`, `limit`.
	 * @param int|null            $now   Generation time (Unix); defaults to now.
	 * @return Result
	 */
	public static function build( array $input = array(), ?int $now = null ): Result {
		$now      = $now ?? time();
		$result   = new Result( self::SCHEMA, $now );
		$builder  = Redactor::enum( $input['builder'] ?? '', array_merge( array( '' ), Form_Field_Connector::BUILDERS ), '' );
		$form_id  = isset( $input['form_id'] ) && is_numeric( $input['form_id'] ) ? max( 0, (int) $input['form_id'] ) : 0;
		$limit    = isset( $input['limit'] ) && is_numeric( $input['limit'] ) ? (int) $input['limit'] : self::DEFAULT_LIMIT;
		$limit    = max( 1, min( self::MAX_FORMS, $limit ) );
		$standard = array_map(
			static function ( string $key ): string {
				return 'ct_' . $key;
			},
			Form_Field_Connector::STANDARD_KEYS
		);

		$builders = array();
		$problems = array();
		$total    = 0;
		$left     = $limit;

		foreach ( ( new Form_Field_Connector() )->list_forms() as $group ) {
			$slug = (string) ( $group['builder'] ?? '' );
			if ( ! isset( self::BUILDER_PLATFORMS[ $slug ] ) || ( '' !== $builder && $builder !== $slug ) ) {
				continue;
			}
			$platform = self::BUILDER_PLATFORMS[ $slug ];
			$capture  = (bool) Form_Integration_Manager::capture_enabled( $platform );
			$forms    = array();

			if ( ! $capture ) {
				$problems[] = array( 'integrations.detected_capture_off', 'medium', array( 'key' => $platform ) );
			}

			foreach ( isset( $group['forms'] ) && is_array( $group['forms'] ) ? $group['forms'] : array() as $form ) {
				$id = absint( $form['id'] ?? 0 );
				if ( $form_id > 0 && $id !== $form_id ) {
					continue;
				}
				++$total;
				$state = Redactor::enum( $form['state'] ?? '', self::STATES, 'none' );
				if ( 'none' === $state ) {
					$problems[] = array(
						'forms.no_attribution_fields',
						'medium',
						array(
							'builder' => $slug,
							'form_id' => $id,
						),
					);
				} elseif ( 'partial' === $state ) {
					$problems[] = array(
						'forms.attribution_fields_partial',
						'low',
						array(
							'builder' => $slug,
							'form_id' => $id,
						),
					);
				}
				if ( $left < 1 ) {
					continue;
				}
				--$left;
				$forms[] = array(
					'id'      => $id,
					'title'   => Redactor::text( $form['title'] ?? '', 128 ),
					'state'   => $state,
					'present' => array_values( array_intersect( $standard, (array) ( $form['present'] ?? array() ) ) ),
					'missing' => array_values( array_intersect( $standard, (array) ( $form['missing'] ?? array() ) ) ),
				);
			}

			$builders[] = array(
				'builder'         => $slug,
				'label'           => self::BUILDER_LABELS[ $slug ],
				'platform'        => $platform,
				'capture_enabled' => $capture,
				'can_connect'     => ! empty( $group['can_connect'] ),
				'forms'           => $forms,
			);
		}

		$result->set_data(
			array(
				'builders'    => $builders,
				'total_forms' => $total,
			)
		);
		if ( $total > $limit ) {
			$result->mark_truncated();
		}

		foreach ( array_slice( $problems, 0, self::MAX_FINDINGS ) as $problem ) {
			$result->add_finding( $problem[0], $problem[1], 'configuration', self::message( $problem[0], $problem[2] ), $problem[2] );
		}
		if ( count( $problems ) > self::MAX_FINDINGS ) {
			$result->add_finding(
				'forms.more_findings',
				'info',
				'configuration',
				__( 'More forms need attention than are listed.', 'click-trail-handler' ),
				array( 'count' => count( $problems ) - self::MAX_FINDINGS )
			);
		}

		$result->add_evidence( 'forms.fields', 'configuration', $now, __( 'Published forms of the supported builders and their ct_* fields.', 'click-trail-handler' ) );
		$result->add_evidence( 'forms.capture', 'configuration', $now, __( 'Form capture switches in the tracking settings.', 'click-trail-handler' ) );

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
				'builder' => array(
					'type'        => 'string',
					'enum'        => array_merge( array( '' ), Form_Field_Connector::BUILDERS ),
					'default'     => '',
					'description' => 'Form builder; empty for all.',
				),
				'form_id' => array(
					'type'        => 'integer',
					'default'     => 0,
					'description' => 'Form id; 0 for all forms. 0 or more; negative values are clamped to 0.',
				),
				'limit'   => array(
					'type'        => 'integer',
					'default'     => self::DEFAULT_LIMIT,
					'description' => 'Most forms returned. 1 to 100; values outside are clamped.',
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
		$keys = array(
			'type'  => 'array',
			'items' => array(
				'type' => 'string',
				'enum' => array_map(
					static function ( string $key ): string {
						return 'ct_' . $key;
					},
					Form_Field_Connector::STANDARD_KEYS
				),
			),
		);

		$title = array(
			'type'        => 'string',
			'description' => Result::UNTRUSTED . ' Form title written by a site user; at most 128 characters.',
		);

		return Result::envelope_schema(
			self::SCHEMA,
			array(
				'type'       => 'object',
				'properties' => array(
					'builders'    => array(
						'type'        => 'array',
						'description' => 'At most 4 builders.',
						'items'       => array(
							'type'       => 'object',
							'properties' => array(
								'builder'         => array(
									'type' => 'string',
									'enum' => Form_Field_Connector::BUILDERS,
								),
								'label'           => array(
									'type'        => 'string',
									'description' => 'Plugin-owned builder label.',
								),
								'platform'        => array(
									'type' => 'string',
									'enum' => array_values( self::BUILDER_PLATFORMS ),
								),
								'capture_enabled' => array( 'type' => 'boolean' ),
								'can_connect'     => array( 'type' => 'boolean' ),
								'forms'           => array(
									'type'  => 'array',
									'items' => array(
										'type'       => 'object',
										'properties' => array(
											'id'      => array( 'type' => 'integer' ),
											'title'   => $title,
											'state'   => array(
												'type' => 'string',
												'enum' => self::STATES,
											),
											'present' => $keys,
											'missing' => $keys,
										),
									),
								),
							),
						),
					),
					'total_forms' => array(
						'type'        => 'integer',
						'description' => 'Matching forms before the limit.',
					),
				),
			)
		);
	}

	/**
	 * Fixed message for a code; interpolates only a builder label from BUILDER_LABELS. A builder with
	 * capture off uses the integrations code (`integrations.detected_capture_off`, context `key`): one
	 * condition, one code (FR-041).
	 *
	 * @param string              $code    Finding code.
	 * @param array<string,mixed> $context Finding context.
	 * @return string
	 */
	private static function message( string $code, array $context ): string {
		$label = self::BUILDER_LABELS[ (string) ( $context['builder'] ?? '' ) ] ?? '';
		switch ( $code ) {
			case 'forms.no_attribution_fields':
				/* translators: %s: form builder name, such as Gravity Forms. */
				return sprintf( __( 'A %s form has no ct_* attribution fields.', 'click-trail-handler' ), $label );
			case 'forms.attribution_fields_partial':
				/* translators: %s: form builder name, such as Gravity Forms. */
				return sprintf( __( 'A %s form has only some of the standard ct_* attribution fields.', 'click-trail-handler' ), $label );
		}
		return __( 'An integration is detected, but its form capture is switched off.', 'click-trail-handler' );
	}
}
