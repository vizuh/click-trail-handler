<?php
/**
 * WooCommerce order attribution coverage (#260, step 1).
 *
 * Counts recent orders that carry ClickTrail attribution so the dashboard widget, Diagnostics and
 * Site Health can show when capture stops. Read-only: no table, no external call, one short-lived
 * transient.
 *
 * @package ClickTrail
 */

namespace CLICUTCL\Intelligence;

use CLICUTCL\Core\Attribution_Provider;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Order_Attribution_Coverage
 *
 * Orders are counted by a query that really applies the meta clause on the active order storage:
 *
 * - HPOS (custom orders table): `wc_get_orders()` count queries (`paginate`, `return => ids`).
 * - Legacy post storage: a count-only `WP_Query` on `shop_order`. WooCommerce ignores `meta_query` in
 *   `wc_get_orders()` on post-backed orders (and warns), so that API cannot be used there.
 *
 * Both paths count only real orders (`shop_order`, never refunds) in the statuses WooCommerce lists
 * except `wc-checkout-draft` (Checkout-block drafts), because attribution is written when the order is
 * created, before payment. The attributed clause is one `meta_key IN (...)` clause (one join on both
 * engines); no `REGEXP`, which MySQL 8.0.22+ rejects on the binary-cast key HPOS generates.
 *
 * "Consent denied" is read from the consent snapshot ClickTrail stores on every order it sees
 * (`_clicutcl_consent`, written before the consent gate that skips attribution). A snapshot whose
 * marketing flag is false means the buyer had not granted consent at checkout (denied, or no choice
 * made yet), so no attribution was allowed to be stored. Orders created before the snapshot existed
 * (or before ClickTrail was active) have no snapshot and are counted as unattributed: the snapshot is
 * the only consent marker an order carries, so their consent state is unknown.
 *
 * Not separated out: orders not placed through the storefront checkout (admin-created, REST, renewals)
 * and buyers who only ever arrived direct. Neither gets attribution, so both count as unattributed.
 */
final class Order_Attribution_Coverage {

	/**
	 * Transient that caches the computed windows.
	 */
	public const TRANSIENT_KEY = 'clicutcl_order_attribution_coverage';

	/**
	 * Seconds the computed windows are cached.
	 */
	public const CACHE_TTL = 5 * MINUTE_IN_SECONDS;

	/**
	 * Windows reported, in days.
	 *
	 * @var int[]
	 */
	public const WINDOWS = array( 7, 30 );

	/**
	 * Default share of eligible orders (percent) below which Site Health recommends action.
	 */
	public const DEFAULT_THRESHOLD = 50;

	/**
	 * Default minimum eligible orders in the 7-day window before the share is judged.
	 */
	public const DEFAULT_MIN_ORDERS = 10;

	/**
	 * Order meta key of the consent snapshot stored at checkout.
	 */
	private const CONSENT_META_KEY = '_clicutcl_consent';

	/**
	 * Substring of the snapshot JSON that marks a checkout without marketing consent.
	 */
	private const CONSENT_DENIED_NEEDLE = '"marketing":false';

	/**
	 * Whether WooCommerce order queries are available.
	 *
	 * @return bool
	 */
	public static function is_available(): bool {
		return function_exists( 'wc_get_orders' );
	}

	/**
	 * Coverage per window, cached for a few minutes.
	 *
	 * @param bool $refresh Skip the cache and recompute.
	 * @return array<int,array{total:int,attributed:int,consent_denied:int,unattributed:int}> Keyed by days; empty when WooCommerce is inactive.
	 */
	public static function get_coverage( bool $refresh = false ): array {
		if ( ! self::is_available() ) {
			return array();
		}

		if ( ! $refresh ) {
			$cached = get_transient( self::TRANSIENT_KEY );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}

		$now      = time();
		$coverage = array();
		foreach ( self::WINDOWS as $days ) {
			$coverage[ $days ] = self::count_window( $now - ( $days * DAY_IN_SECONDS ) );
		}

		set_transient( self::TRANSIENT_KEY, $coverage, self::CACHE_TTL );

		return $coverage;
	}

	/**
	 * Judge one window for Site Health.
	 *
	 * Consent-denied orders are excluded from the denominator: they could not carry attribution, so
	 * they say nothing about whether capture works.
	 *
	 * @param array $window One entry of `get_coverage()`.
	 * @return array{status:string,eligible:int,attributed:int,share:?float,threshold:int,min_orders:int}
	 *         `status` is `insufficient` (too few eligible orders to judge), `good` or `recommended`.
	 */
	public static function assess( array $window ): array {
		$threshold  = self::threshold();
		$min_orders = self::min_orders();
		$total      = absint( $window['total'] ?? 0 );
		$denied     = absint( $window['consent_denied'] ?? 0 );
		$attributed = absint( $window['attributed'] ?? 0 );
		$eligible   = max( 0, $total - $denied );

		$result = array(
			'status'     => 'insufficient',
			'eligible'   => $eligible,
			'attributed' => min( $attributed, $eligible ),
			'share'      => null,
			'threshold'  => $threshold,
			'min_orders' => $min_orders,
		);

		if ( $eligible < 1 || $eligible < $min_orders ) {
			return $result;
		}

		$result['share']  = ( $result['attributed'] / $eligible ) * 100;
		$result['status'] = $result['share'] < $threshold ? 'recommended' : 'good';

		return $result;
	}

	/**
	 * Share threshold in percent (1-100).
	 *
	 * @return int
	 */
	public static function threshold(): int {
		/**
		 * Filters the share of eligible WooCommerce orders (percent) that must carry attribution.
		 *
		 * Site Health recommends action when the last-7-day share falls below this value.
		 *
		 * @param int $threshold Percent, 1-100. Default 50.
		 */
		$threshold = (int) apply_filters( 'clicutcl_attribution_coverage_threshold', self::DEFAULT_THRESHOLD );

		return max( 1, min( 100, $threshold ) );
	}

	/**
	 * Minimum eligible orders in the 7-day window before Site Health judges the share.
	 *
	 * @return int
	 */
	public static function min_orders(): int {
		/**
		 * Filters the minimum eligible orders in the last 7 days before coverage is judged.
		 *
		 * @param int $min_orders Default 10.
		 */
		$min_orders = (int) apply_filters( 'clicutcl_attribution_coverage_min_orders', self::DEFAULT_MIN_ORDERS );

		return max( 1, $min_orders );
	}

	/**
	 * One-line summary for the dashboard widget and Diagnostics.
	 *
	 * @param array $window One entry of `get_coverage()`.
	 * @param int   $days   Window length in days.
	 * @return string Plain text (escape on output); empty when the window has no orders.
	 */
	public static function describe( array $window, int $days ): string {
		$total  = absint( $window['total'] ?? 0 );
		$denied = absint( $window['consent_denied'] ?? 0 );
		if ( $total < 1 ) {
			return '';
		}

		$eligible   = max( 0, $total - $denied );
		$attributed = min( absint( $window['attributed'] ?? 0 ), $eligible );

		$line = sprintf(
			/* translators: 1: orders with attribution, 2: orders counted, 3: window length in days. */
			__( '%1$d of %2$d orders carry attribution (last %3$d days)', 'click-trail-handler' ),
			$attributed,
			$eligible,
			$days
		);

		if ( $denied > 0 ) {
			$line .= ' ' . sprintf(
				/* translators: %d: orders placed without marketing consent, left out of the count. */
				__( '+ %d without consent, not counted', 'click-trail-handler' ),
				$denied
			);
		}

		return $line;
	}

	/**
	 * Summary lines for every window that has orders, for the dashboard widget and Diagnostics.
	 *
	 * @return string[] Plain text lines (escape on output); empty when WooCommerce is inactive or no window has orders.
	 */
	public static function summary_lines(): array {
		$lines = array();
		foreach ( self::get_coverage() as $days => $window ) {
			$line = self::describe( (array) $window, (int) $days );
			if ( '' !== $line ) {
				$lines[] = $line;
			}
		}

		return $lines;
	}

	/**
	 * Count the orders created at or after a timestamp.
	 *
	 * @param int $since Unix timestamp.
	 * @return array{total:int,attributed:int,consent_denied:int,unattributed:int}
	 */
	private static function count_window( int $since ): array {
		$custom_table      = self::uses_custom_orders_table();
		$attributed_clause = self::attributed_clause();
		$denied_clause     = array(
			'key'     => self::CONSENT_META_KEY,
			'value'   => self::CONSENT_DENIED_NEEDLE,
			'compare' => 'LIKE',
		);

		$total                 = self::count_orders( $since, array(), $custom_table );
		$attributed            = self::count_orders( $since, array( $attributed_clause ), $custom_table );
		$denied                = self::count_orders( $since, array( $denied_clause ), $custom_table );
		$denied_and_attributed = self::count_orders(
			$since,
			array(
				'relation' => 'AND',
				$attributed_clause,
				$denied_clause,
			),
			$custom_table
		);

		// An attributed order is never reported as consent-denied, so the three buckets add up to the total.
		$attributed   = min( $attributed, $total );
		$denied       = max( 0, min( $denied - $denied_and_attributed, $total - $attributed ) );
		$unattributed = max( 0, $total - $attributed - $denied );

		return array(
			'total'          => $total,
			'attributed'     => $attributed,
			'consent_denied' => $denied,
			'unattributed'   => $unattributed,
		);
	}

	/**
	 * Whether orders live in the HPOS custom orders table.
	 *
	 * @return bool
	 */
	private static function uses_custom_orders_table(): bool {
		$util = '\Automattic\WooCommerce\Utilities\OrderUtil';

		return class_exists( $util ) && (bool) $util::custom_orders_table_usage_is_enabled();
	}

	/**
	 * Order statuses that are counted: every status WooCommerce lists except Checkout-block drafts.
	 *
	 * @return string[] Prefixed statuses (`wc-processing`, ...).
	 */
	private static function counted_statuses(): array {
		return array_values( array_diff( array_keys( wc_get_order_statuses() ), array( 'wc-checkout-draft' ) ) );
	}

	/**
	 * Count orders created at or after a timestamp that match a meta query.
	 *
	 * @param int   $since        Unix timestamp.
	 * @param array $meta_query   WP meta query; empty counts every order.
	 * @param bool  $custom_table Whether orders live in the HPOS table.
	 * @return int
	 */
	private static function count_orders( int $since, array $meta_query, bool $custom_table ): int {
		return $custom_table
			? self::count_orders_hpos( $since, $meta_query )
			: self::count_orders_legacy( $since, $meta_query );
	}

	/**
	 * Count HPOS orders through `wc_get_orders()`.
	 *
	 * @param int   $since      Unix timestamp.
	 * @param array $meta_query WP meta query; empty counts every order.
	 * @return int
	 */
	private static function count_orders_hpos( int $since, array $meta_query ): int {
		$args = array(
			'type'         => 'shop_order',
			'status'       => self::counted_statuses(),
			'limit'        => 1,
			'paginate'     => true,
			'return'       => 'ids',
			'date_created' => '>=' . $since,
		);
		if ( ! empty( $meta_query ) ) {
			$args['meta_query'] = $meta_query; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Bounded to a date window and cached for minutes.
		}

		$result = wc_get_orders( $args );

		return is_object( $result ) && isset( $result->total ) ? absint( $result->total ) : 0;
	}

	/**
	 * Count post-backed orders with a count-only `WP_Query`.
	 *
	 * `wc_get_orders()` drops `meta_query` on post storage, so the meta clause would never apply.
	 *
	 * @param int   $since      Unix timestamp.
	 * @param array $meta_query WP meta query; empty counts every order.
	 * @return int
	 */
	private static function count_orders_legacy( int $since, array $meta_query ): int {
		$args = array(
			'post_type'              => 'shop_order',
			'post_status'            => self::counted_statuses(),
			'fields'                 => 'ids',
			'posts_per_page'         => 1,
			'no_found_rows'          => false,
			'orderby'                => 'none',
			'cache_results'          => false,
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
			'date_query'             => array(
				array(
					'column'    => 'post_date_gmt',
					'after'     => gmdate( 'Y-m-d H:i:s', $since ),
					'inclusive' => true,
				),
			),
		);
		if ( ! empty( $meta_query ) ) {
			$args['meta_query'] = $meta_query; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Bounded to a date window and cached for minutes.
		}

		$query = new \WP_Query( $args );

		return absint( $query->found_posts );
	}

	/**
	 * Meta clause matching an order that stores a first-touch source or any click ID with a value.
	 *
	 * One `meta_key IN (...)` clause over the explicit key list instead of one clause per key: each
	 * non-compatible clause costs a table join, and the click-ID keys alone would approach the 61-table
	 * join limit (see `Woo_Order_Privacy::managed_meta_query()`). No `REGEXP`: MySQL 8.0.22+ rejects it
	 * against the binary-cast key column HPOS generates.
	 *
	 * @return array<string,mixed>
	 */
	private static function attributed_clause(): array {
		$keys = array( '_clicutcl_ft_source' );
		foreach ( Attribution_Provider::get_click_id_fields() as $field ) {
			$keys[] = '_clicutcl_' . $field;
			$keys[] = '_clicutcl_ft_' . $field;
			$keys[] = '_clicutcl_lt_' . $field;
		}

		return array(
			'key'         => $keys,
			'compare_key' => 'IN',
			'value'       => '',
			'compare'     => '!=',
		);
	}
}
