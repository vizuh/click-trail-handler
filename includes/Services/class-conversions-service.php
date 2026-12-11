<?php
/**
 * Conversions list service.
 *
 * @package ClickTrail
 */

namespace CLICUTCL\Services;

use CLICUTCL\Admin\Conversions_Query;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * `list-conversions`: one page of stored conversions, newest first (spec 040 US2).
 *
 * Personal-adjacent: row id, time, amount, landing path and campaign values; the order id only when
 * asked for. No visitor, session or event identifier and no click id is returned. `build()` performs
 * no permission check and must never be wired to an external surface.
 */
final class Conversions_Service {

	public const SCHEMA = 'clicktrail/conversions.v1';

	public const MAX_PAGE = 100;

	public const MAX_PER_PAGE = 100;

	public const DEFAULT_PER_PAGE = 20;

	public const INTAKES = array( 'server', 'webhook', 'lifecycle', 'browser', 'unknown' );

	public const INTERACTION_TYPES = array( 'human_browser', 'browser_agent', 'api_client', 'unknown' );

	public const ORIGIN_TYPES = array( 'web_form', 'checkout', 'rest_api', 'commerce_protocol', 'booking_system', 'unknown' );

	public const PROVENANCES = array( 'declared', 'observed', 'verified', 'unknown' );

	public const STATUSES = array( 'attributed', 'partial', 'unattributed' );

	/**
	 * Build the conversions envelope.
	 *
	 * @param array<string,mixed> $input `page`, `per_page`, `from`, `to`, `integration`, `event`, `status`, `include_order_id`.
	 * @param int|null            $now   Generation time (Unix); defaults to now.
	 * @return Result
	 */
	public static function build( array $input = array(), ?int $now = null ): Result {
		$now      = $now ?? time();
		$result   = new Result( self::SCHEMA, $now );
		$page     = isset( $input['page'] ) && is_numeric( $input['page'] ) ? (int) $input['page'] : 1;
		$page     = max( 1, min( self::MAX_PAGE, $page ) );
		$per_page = isset( $input['per_page'] ) && is_numeric( $input['per_page'] ) ? (int) $input['per_page'] : self::DEFAULT_PER_PAGE;
		$per_page = max( 1, min( self::MAX_PER_PAGE, $per_page ) );
		$order_id = ! empty( $input['include_order_id'] );
		$filters  = Conversions_Query::normalize_filters(
			array(
				'from'        => $input['from'] ?? '',
				'to'          => $input['to'] ?? '',
				'integration' => $input['integration'] ?? '',
				'event'       => $input['event'] ?? '',
				'status'      => $input['status'] ?? '',
			)
		);

		$rows  = array();
		$total = 0;
		if ( Conversions_Query::storage_ready() ) {
			$found = Conversions_Query::page( $filters, $page, $per_page );
			$total = (int) $found['total'];
			foreach ( array_slice( $found['rows'], 0, $per_page ) as $row ) {
				$rows[] = self::row( (array) $row, $order_id );
			}
			$result->add_evidence( 'conversions.page', 'runtime', $now, __( 'Stored server-side conversions.', 'click-trail-handler' ) );
		} else {
			$result->add_warning( 'storage.not_ready', __( 'The conversions table is not ready; no stored conversion was read.', 'click-trail-handler' ) );
		}

		$result->set_data(
			array(
				'page'     => $page,
				'per_page' => $per_page,
				'total'    => $total,
				'rows'     => $rows,
			)
		);

		if ( $page * $per_page < $total ) {
			$result->mark_truncated();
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
				'page'             => array(
					'type'        => 'integer',
					'default'     => 1,
					'description' => 'Page number. 1 to 100; values outside are clamped. Older rows are reached by narrowing from/to.',
				),
				'per_page'         => array(
					'type'        => 'integer',
					'default'     => self::DEFAULT_PER_PAGE,
					'description' => 'Rows per page. 1 to 100; values outside are clamped.',
				),
				'from'             => array(
					'type'        => 'string',
					'format'      => 'date',
					'default'     => '',
					'description' => 'First day (YYYY-MM-DD, site timezone) or empty.',
				),
				'to'               => array(
					'type'        => 'string',
					'format'      => 'date',
					'default'     => '',
					'description' => 'Last day (YYYY-MM-DD, site timezone) or empty.',
				),
				'integration'      => array(
					'type'        => 'string',
					'default'     => '',
					'description' => 'Integration key: empty, or 1 to 40 of a-z, 0-9, underscore and hyphen.',
				),
				'event'            => array(
					'type'        => 'string',
					'enum'        => array_merge( array( '' ), array_keys( Conversions_Query::CONVERSION_EVENTS ) ),
					'default'     => '',
					'description' => 'Conversion type; empty for all.',
				),
				'status'           => array(
					'type'        => 'string',
					'enum'        => array_merge( array( '' ), self::STATUSES ),
					'default'     => '',
					'description' => 'Attribution status; empty for all.',
				),
				'include_order_id' => array(
					'type'        => 'boolean',
					'default'     => false,
					'description' => 'Return the order id. It identifies an order and through it a customer; do not use with third-party agents.',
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
		$int   = array( 'type' => 'integer' );
		$touch = array(
			'type'       => 'object',
			'properties' => array(
				'source'   => array(
					'type'        => 'string',
					'description' => Result::UNTRUSTED . ' Source; at most 128 characters.',
				),
				'medium'   => array(
					'type'        => 'string',
					'description' => Result::UNTRUSTED . ' Medium; at most 128 characters.',
				),
				'campaign' => array(
					'type'        => 'string',
					'description' => Result::UNTRUSTED . ' Campaign; at most 128 characters.',
				),
			),
		);
		$typed = static function ( array $types, string $type_description ): array {
			return array(
				'type'       => 'object',
				'properties' => array(
					'type'       => array(
						'type'        => 'string',
						'enum'        => $types,
						'description' => $type_description,
					),
					'provenance' => array(
						'type'        => 'string',
						'enum'        => self::PROVENANCES,
						'description' => '`declared`: read from the event payload; `observed`: derived by the server from the request it received; `verified`: follows from a server-side fact the client cannot set. `verified` describes how the value was established, not the person.',
					),
				),
			);
		};

		return Result::envelope_schema(
			self::SCHEMA,
			array(
				'type'       => 'object',
				'properties' => array(
					'page'     => $int,
					'per_page' => $int,
					'total'    => $int,
					'rows'     => array(
						'type'        => 'array',
						'description' => 'At most 100 rows, newest first.',
						'items'       => array(
							'type'       => 'object',
							'properties' => array(
								'id'           => $int,
								'event'        => array(
									'type' => 'string',
									'enum' => array_merge( array_keys( Conversions_Query::CONVERSION_EVENTS ), array( 'unknown' ) ),
								),
								'intake'       => array(
									'type' => 'string',
									'enum' => self::INTAKES,
								),
								'integration'  => array(
									'type'        => 'string',
									'description' => Result::UNTRUSTED . ' Integration key as stored.',
								),
								'status'       => array(
									'type' => 'string',
									'enum' => self::STATUSES,
								),
								'first_touch'  => $touch,
								'last_touch'   => $touch,
								'landing_path' => array(
									'type'        => 'string',
									'description' => Result::UNTRUSTED . ' Landing page path; at most 255 characters.',
								),
								'amount'       => array( 'type' => array( 'number', 'null' ) ),
								'currency'     => array(
									'type'        => 'string',
									'description' => 'ISO 4217 code (three upper-case letters) or empty.',
								),
								'created_at'   => array(
									'type'        => 'string',
									'description' => 'UTC ISO 8601 time.',
								),
								'order_id'     => array(
									'type'        => 'integer',
									'description' => 'Present only when include_order_id is true.',
								),
								'interaction'  => $typed( self::INTERACTION_TYPES, 'Kind of client that produced the conversion. `browser_agent` includes crawlers and link previewers.' ),
								'origin'       => $typed( self::ORIGIN_TYPES, 'Channel through which the conversion arrived.' ),
							),
						),
					),
				),
			)
		);
	}

	/**
	 * One row in its output shape.
	 *
	 * @param array<string,mixed> $row      Stored row.
	 * @param bool                $order_id Include the order id.
	 * @return array<string,mixed>
	 */
	private static function row( array $row, bool $order_id ): array {
		$amount   = $row['amount'] ?? null;
		$currency = is_string( $row['currency'] ?? null ) ? strtoupper( trim( $row['currency'] ) ) : '';
		$out      = array(
			'id'           => absint( $row['id'] ?? 0 ),
			'event'        => Redactor::enum( $row['event_name'] ?? '', array_keys( Conversions_Query::CONVERSION_EVENTS ), 'unknown' ),
			'intake'       => Redactor::enum( $row['intake'] ?? '', self::INTAKES, 'unknown' ),
			'integration'  => Redactor::text( $row['integration'] ?? '', 40 ),
			'status'       => Conversions_Query::status_for( $row ),
			'first_touch'  => array(
				'source'   => Redactor::text( $row['ft_source'] ?? '' ),
				'medium'   => Redactor::text( $row['ft_medium'] ?? '' ),
				'campaign' => Redactor::text( $row['ft_campaign'] ?? '' ),
			),
			'last_touch'   => array(
				'source'   => Redactor::text( $row['touch_source'] ?? '' ),
				'medium'   => Redactor::text( $row['touch_medium'] ?? '' ),
				'campaign' => Redactor::text( $row['touch_campaign'] ?? '' ),
			),
			'landing_path' => Redactor::text( $row['landing_path'] ?? '', 255 ),
			'amount'       => is_numeric( $amount ) && is_finite( (float) $amount ) ? round( (float) $amount, 4 ) : null,
			'currency'     => preg_match( '/^[A-Z]{3}$/', $currency ) ? $currency : '',
			'created_at'   => (string) Redactor::iso( $row['created_at'] ?? '' ),
		);
		if ( $order_id ) {
			$out['order_id'] = absint( $row['order_id'] ?? 0 );
		}
		$out['interaction'] = array(
			'type'       => Redactor::enum( $row['interaction_type'] ?? '', self::INTERACTION_TYPES, 'unknown' ),
			'provenance' => Redactor::enum( $row['interaction_provenance'] ?? '', self::PROVENANCES, 'unknown' ),
		);
		$out['origin']      = array(
			'type'       => Redactor::enum( $row['conversion_origin'] ?? '', self::ORIGIN_TYPES, 'unknown' ),
			'provenance' => Redactor::enum( $row['conversion_origin_provenance'] ?? '', self::PROVENANCES, 'unknown' ),
		);
		return $out;
	}
}
