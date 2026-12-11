<?php
/**
 * Attribution summary service.
 *
 * @package ClickTrail
 */

namespace CLICUTCL\Services;

use CLICUTCL\Admin\Conversions_Query;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * `get-attribution-summary`: stored conversions of a window grouped by source, medium and/or campaign,
 * with status counts and revenue per currency (spec 040 US2), and counts per interaction type and
 * conversion origin over the scanned rows (spec 045 hand-over).
 *
 * Reads through `Conversions_Query::each()` with at most `ROW_CAP` rows; adds no SQL. Source, medium
 * and campaign are visitor-supplied and pass through `Redactor::text()` before they are grouped.
 * `build()` performs no permission check and must never be wired to an external surface.
 */
final class Attribution_Summary_Service {

	public const SCHEMA = 'clicktrail/attribution-summary.v1';

	public const MAX_DAYS = 90;

	public const DEFAULT_DAYS = 30;

	public const ROW_CAP = 5000;

	public const MAX_GROUPS = 50;

	public const MAX_CURRENCIES = 5;

	public const MODELS = array( 'last_touch', 'first_touch' );

	public const GROUP_BY = array( 'source_medium', 'campaign', 'source_medium_campaign' );

	/**
	 * Build the summary envelope.
	 *
	 * @param array<string,mixed> $input `days`, `model`, `event`, `group_by`.
	 * @param int|null            $now   Generation time (Unix); defaults to now.
	 * @return Result
	 */
	public static function build( array $input = array(), ?int $now = null ): Result {
		$now      = $now ?? time();
		$result   = new Result( self::SCHEMA, $now );
		$days     = isset( $input['days'] ) && is_numeric( $input['days'] ) ? (int) $input['days'] : self::DEFAULT_DAYS;
		$days     = max( 1, min( self::MAX_DAYS, $days ) );
		$model    = Redactor::enum( $input['model'] ?? 'last_touch', self::MODELS, 'last_touch' );
		$event    = Redactor::enum( $input['event'] ?? '', array_keys( Conversions_Query::CONVERSION_EVENTS ), '' );
		$group_by = Redactor::enum( $input['group_by'] ?? 'source_medium', self::GROUP_BY, 'source_medium' );
		$to       = (string) wp_date( 'Y-m-d', $now );
		$from     = (string) wp_date( 'Y-m-d', $now - ( ( $days - 1 ) * DAY_IN_SECONDS ) );
		$prefix   = 'first_touch' === $model ? 'ft_' : 'touch_';

		$totals      = self::empty_bucket();
		$groups      = array();
		$scanned     = 0;
		$interaction = array_fill_keys( Conversions_Service::INTERACTION_TYPES, 0 );
		$origin      = array_fill_keys( Conversions_Service::ORIGIN_TYPES, 0 );
		$ready       = Conversions_Query::storage_ready();

		if ( $ready ) {
			$filters = Conversions_Query::normalize_filters(
				array(
					'from'  => $from,
					'to'    => $to,
					'event' => $event,
				)
			);
			$scanned = Conversions_Query::each(
				$filters,
				static function ( array $row ) use ( &$totals, &$groups, &$interaction, &$origin, $prefix, $group_by ): bool {
					$status = Conversions_Query::status_for( $row );
					++$interaction[ Redactor::enum( $row['interaction_type'] ?? '', Conversions_Service::INTERACTION_TYPES, 'unknown' ) ];
					++$origin[ Redactor::enum( $row['conversion_origin'] ?? '', Conversions_Service::ORIGIN_TYPES, 'unknown' ) ];
					$source = Redactor::text( $row[ $prefix . 'source' ] ?? '' );
					$medium = Redactor::text( $row[ $prefix . 'medium' ] ?? '' );
					$camp   = Redactor::text( $row[ $prefix . 'campaign' ] ?? '' );
					$parts  = 'campaign' === $group_by ? array( $camp ) : ( 'source_medium' === $group_by ? array( $source, $medium ) : array( $source, $medium, $camp ) );
					$key    = implode( "\x1f", array_map( array( self::class, 'fold' ), $parts ) );

					if ( ! isset( $groups[ $key ] ) ) {
						$groups[ $key ] = self::empty_bucket() + array(
							'source'   => $source,
							'medium'   => $medium,
							'campaign' => $camp,
						);
					}
					self::count_row( $totals, $status, $row );
					self::count_row( $groups[ $key ], $status, $row );
					return true;
				},
				self::ROW_CAP
			);
		} else {
			$result->add_warning( 'storage.not_ready', __( 'The conversions table is not ready; no stored conversion was read.', 'click-trail-handler' ) );
		}

		$list = array_values( $groups );
		usort(
			$list,
			static function ( array $a, array $b ): int {
				return array( $b['conversions'], self::fold( $a['source'] ), self::fold( $a['medium'] ), self::fold( $a['campaign'] ) )
					<=> array( $a['conversions'], self::fold( $b['source'] ), self::fold( $b['medium'] ), self::fold( $b['campaign'] ) );
			}
		);

		$other = null;
		if ( count( $list ) > self::MAX_GROUPS ) {
			$rest  = array_slice( $list, self::MAX_GROUPS );
			$other = array(
				'groups'      => count( $rest ),
				'conversions' => array_sum( array_column( $rest, 'conversions' ) ),
			);
			$list  = array_slice( $list, 0, self::MAX_GROUPS );
		}

		$out_groups = array();
		foreach ( $list as $group ) {
			$item = array();
			if ( 'campaign' !== $group_by ) {
				$item['source'] = $group['source'];
				$item['medium'] = $group['medium'];
			}
			if ( 'source_medium' !== $group_by ) {
				$item['campaign'] = $group['campaign'];
			}
			$out_groups[] = $item + self::public_bucket( $group );
		}

		$total_out = self::public_bucket( $totals );

		$result->set_data(
			array(
				'window'         => array(
					'days' => $days,
					'from' => $from,
					'to'   => $to,
				),
				'model'          => $model,
				'group_by'       => $group_by,
				'rows_scanned'   => $scanned,
				'totals'         => array(
					'conversions'      => $total_out['conversions'],
					'by_status'        => $total_out['by_status'],
					'revenue'          => $total_out['revenue'],
					'other_currencies' => $total_out['other_currencies'],
				),
				'by_interaction' => $interaction,
				'by_origin'      => $origin,
				'groups'         => $out_groups,
				'other'          => $other,
			)
		);

		if ( $scanned >= self::ROW_CAP ) {
			$result->mark_truncated();
		}

		$result->add_evidence( 'conversions.window', 'runtime', $now, __( 'Stored server-side conversions in the window.', 'click-trail-handler' ) );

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
				'days'     => array(
					'type'        => 'integer',
					'default'     => self::DEFAULT_DAYS,
					'description' => 'Window in days, ending today (site timezone). 1 to 90; values outside are clamped.',
				),
				'model'    => array(
					'type'        => 'string',
					'enum'        => self::MODELS,
					'default'     => 'last_touch',
					'description' => 'Which touch the groups are keyed on.',
				),
				'event'    => array(
					'type'        => 'string',
					'enum'        => array_merge( array( '' ), array_keys( Conversions_Query::CONVERSION_EVENTS ) ),
					'default'     => '',
					'description' => 'Conversion type; empty for all.',
				),
				'group_by' => array(
					'type'        => 'string',
					'enum'        => self::GROUP_BY,
					'default'     => 'source_medium',
					'description' => 'Group key.',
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
		$int       = array( 'type' => 'integer' );
		$by_status = array(
			'type'       => 'object',
			'properties' => array(
				'attributed'   => $int,
				'partial'      => $int,
				'unattributed' => $int,
			),
		);
		$revenue   = array(
			'type'        => 'array',
			'description' => 'Sum of attributed and partially attributed rows per currency; at most 5 currencies, never added across currencies.',
			'items'       => array(
				'type'       => 'object',
				'properties' => array(
					'currency' => array(
						'type'        => 'string',
						'description' => 'ISO 4217 code (three upper-case letters).',
					),
					'amount'   => array( 'type' => 'number' ),
				),
			),
		);
		$counts    = static function ( array $types, string $description ) use ( $int ): array {
			return array(
				'type'        => 'object',
				'description' => $description,
				'properties'  => array_fill_keys( $types, $int ),
			);
		};
		$untrusted = static function ( string $what ): array {
			return array(
				'type'        => 'string',
				'description' => Result::UNTRUSTED . ' ' . $what . ' At most 128 characters; empty when none was recorded.',
			);
		};

		return Result::envelope_schema(
			self::SCHEMA,
			array(
				'type'       => 'object',
				'properties' => array(
					'window'         => array(
						'type'       => 'object',
						'properties' => array(
							'days' => $int,
							'from' => array(
								'type'        => 'string',
								'description' => 'YYYY-MM-DD, site timezone.',
							),
							'to'   => array(
								'type'        => 'string',
								'description' => 'YYYY-MM-DD, site timezone.',
							),
						),
					),
					'model'          => array(
						'type' => 'string',
						'enum' => self::MODELS,
					),
					'group_by'       => array(
						'type' => 'string',
						'enum' => self::GROUP_BY,
					),
					'rows_scanned'   => array(
						'type'        => 'integer',
						'description' => 'At most 5000; when it reaches 5000 the result is truncated and every sum is a lower bound.',
					),
					'totals'         => array(
						'type'       => 'object',
						'properties' => array(
							'conversions'      => $int,
							'by_status'        => $by_status,
							'revenue'          => $revenue,
							'other_currencies' => $int,
						),
					),
					'by_interaction' => $counts( Conversions_Service::INTERACTION_TYPES, 'Scanned conversions per interaction type; `unknown` when a row carries none (for example a row stored before the schema-7 columns). `browser_agent` includes crawlers and link previewers.' ),
					'by_origin'      => $counts( Conversions_Service::ORIGIN_TYPES, 'Scanned conversions per conversion origin; `unknown` when a row carries none.' ),
					'groups'         => array(
						'type'        => 'array',
						'description' => 'At most 50 groups, by conversions descending.',
						'items'       => array(
							'type'       => 'object',
							'properties' => array(
								'source'           => $untrusted( 'Source.' ),
								'medium'           => $untrusted( 'Medium.' ),
								'campaign'         => $untrusted( 'Campaign.' ),
								'conversions'      => $int,
								'by_status'        => $by_status,
								'revenue'          => $revenue,
								'other_currencies' => $int,
							),
						),
					),
					'other'          => array(
						'type'        => array( 'object', 'null' ),
						'description' => 'Groups beyond the first 50; null when there are none.',
						'properties'  => array(
							'groups'      => $int,
							'conversions' => $int,
						),
					),
				),
			)
		);
	}

	/**
	 * Case-folded comparison key.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	private static function fold( string $value ): string {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $value, 'UTF-8' ) : strtolower( $value );
	}

	/**
	 * Empty counters.
	 *
	 * @return array{conversions:int,by_status:array<string,int>,currencies:array<string,array{rows:int,amount:float}>}
	 */
	private static function empty_bucket(): array {
		return array(
			'conversions' => 0,
			'by_status'   => array(
				Conversions_Query::STATUS_ATTRIBUTED   => 0,
				Conversions_Query::STATUS_PARTIAL      => 0,
				Conversions_Query::STATUS_UNATTRIBUTED => 0,
			),
			'currencies'  => array(),
		);
	}

	/**
	 * Add one row to a bucket. Revenue counts only for attributed and partial rows with a finite amount
	 * and a three-letter currency.
	 *
	 * @param array<string,mixed> $bucket Bucket (by reference).
	 * @param string              $status Row status.
	 * @param array<string,mixed> $row    Row.
	 * @return void
	 */
	private static function count_row( array &$bucket, string $status, array $row ): void {
		++$bucket['conversions'];
		++$bucket['by_status'][ $status ];

		if ( Conversions_Query::STATUS_UNATTRIBUTED === $status ) {
			return;
		}
		$amount   = $row['amount'] ?? null;
		$currency = is_string( $row['currency'] ?? null ) ? strtoupper( trim( $row['currency'] ) ) : '';
		if ( ! is_numeric( $amount ) || ! is_finite( (float) $amount ) || ! preg_match( '/^[A-Z]{3}$/', $currency ) ) {
			return;
		}
		if ( ! isset( $bucket['currencies'][ $currency ] ) ) {
			$bucket['currencies'][ $currency ] = array(
				'rows'   => 0,
				'amount' => 0.0,
			);
		}
		++$bucket['currencies'][ $currency ]['rows'];
		$bucket['currencies'][ $currency ]['amount'] += (float) $amount;
	}

	/**
	 * A bucket in its output shape: the 5 currencies with the most contributing rows.
	 *
	 * @param array<string,mixed> $bucket Bucket.
	 * @return array{conversions:int,by_status:array<string,int>,revenue:array<int,array{currency:string,amount:float}>,other_currencies:int}
	 */
	private static function public_bucket( array $bucket ): array {
		$currencies = $bucket['currencies'];
		uksort(
			$currencies,
			static function ( $a, $b ) use ( $currencies ): int {
				return array( $currencies[ $b ]['rows'], (string) $a ) <=> array( $currencies[ $a ]['rows'], (string) $b );
			}
		);
		$revenue = array();
		foreach ( array_slice( $currencies, 0, self::MAX_CURRENCIES, true ) as $code => $sum ) {
			$revenue[] = array(
				'currency' => (string) $code,
				'amount'   => round( $sum['amount'], 4 ),
			);
		}

		return array(
			'conversions'      => $bucket['conversions'],
			'by_status'        => $bucket['by_status'],
			'revenue'          => $revenue,
			'other_currencies' => max( 0, count( $currencies ) - self::MAX_CURRENCIES ),
		);
	}
}
