<?php
/**
 * WooCommerce order attribution coverage (#260, step 1): window counts, consent-denied
 * separation, the Site Health threshold and result shape, the dashboard widget capability gate,
 * and the WooCommerce-inactive path.
 *
 * Every test runs in its own process: `wc_get_orders()` is a global function, so declaring it for
 * the active-store tests would otherwise leak into the inactive-store test (and into the doubles
 * other test files declare).
 *
 * The fake store behaves like WooCommerce where it matters for correctness: on legacy (post)
 * storage `wc_get_orders()` drops `meta_query` (so a count that relies on it reads 100%), refunds
 * and Checkout-block drafts are returned unless `type` / `status` exclude them, and a key
 * comparison other than `IN` is rejected the way MySQL 8.0.22+ rejects the HPOS REGEXP clause.
 *
 * @package ClickTrail
 */

// phpcs:disable WordPress.Files.FileName, WordPress.NamingConventions, Squiz.Commenting

namespace {
	require_once dirname( __DIR__, 2 ) . '/includes/Consent/class-decision-v1.php';
	require_once dirname( __DIR__, 2 ) . '/includes/Consent/class-resolver-v1.php';
	require_once dirname( __DIR__, 2 ) . '/includes/Consent/class-snapshot-v1.php';
	require_once dirname( __DIR__, 2 ) . '/includes/Core/class-attribution-provider.php';
	require_once dirname( __DIR__, 2 ) . '/includes/Intelligence/class-order-attribution-coverage.php';
	require_once dirname( __DIR__, 2 ) . '/includes/admin/class-sitehealth.php';

	use CLICUTCL\Admin\SiteHealth;
	use CLICUTCL\Consent\Snapshot_V1;
	use CLICUTCL\Intelligence\Order_Attribution_Coverage;
	use PHPUnit\Framework\TestCase;

	if ( ! function_exists( 'esc_html' ) ) {
		function esc_html( $text ) {
			return htmlspecialchars( (string) $text, ENT_QUOTES );
		}
	}

	/**
	 * Order store shared by the fake `wc_get_orders()` and the fake `WP_Query`.
	 *
	 * An order is `array( 'created' => int, 'meta' => array<string,string>, 'type' => string, 'status' => string )`.
	 */
	final class ClickTrailCoverageFakeStore {

		public const STATUSES = array(
			'wc-pending'        => 'Pending payment',
			'wc-processing'     => 'Processing',
			'wc-on-hold'        => 'On hold',
			'wc-completed'      => 'Completed',
			'wc-cancelled'      => 'Cancelled',
			'wc-refunded'       => 'Refunded',
			'wc-failed'         => 'Failed',
			'wc-checkout-draft' => 'Draft',
		);

		/**
		 * Evaluate one meta-query clause (or a nested AND group) against an order's meta.
		 *
		 * Mirrors the engines: only `key` + `compare_key => IN` (with `value != ''`) and a plain
		 * `LIKE` clause exist; anything else (REGEXP, BINARY key casts) is an SQL error in production.
		 *
		 * @param array $clause Clause or group.
		 * @param array $meta   Order meta.
		 * @return bool
		 */
		public static function meta_matches( array $clause, array $meta ): bool {
			if ( isset( $clause['relation'] ) ) {
				foreach ( $clause as $key => $child ) {
					if ( 'relation' !== $key && ! self::meta_matches( $child, $meta ) ) {
						return false;
					}
				}
				return true;
			}
			if ( isset( $clause['compare_key'] ) || isset( $clause['type_key'] ) ) {
				if ( 'IN' !== ( $clause['compare_key'] ?? '' ) || isset( $clause['type_key'] ) || ! is_array( $clause['key'] ) ) {
					throw new RuntimeException( 'Unsupported meta key comparison: ' . wp_json_encode( $clause ) );
				}
				foreach ( $meta as $key => $value ) {
					if ( in_array( $key, $clause['key'], true ) && ( '!=' !== $clause['compare'] || (string) $value !== (string) $clause['value'] ) ) {
						return true;
					}
				}
				return false;
			}
			$stored = $meta[ $clause['key'] ] ?? null;
			return null !== $stored && 'LIKE' === $clause['compare'] && false !== strpos( (string) $stored, (string) $clause['value'] );
		}

		/**
		 * Count orders the way a correct query would.
		 *
		 * @param int          $since      Unix timestamp.
		 * @param string[]     $types      Order types.
		 * @param string[]     $statuses   Prefixed statuses.
		 * @param array        $meta_query Meta query; empty matches every order.
		 * @return int
		 */
		public static function count( int $since, array $types, array $statuses, array $meta_query ): int {
			$total = 0;
			foreach ( $GLOBALS['clicktrail_test_wc_orders'] as $order ) {
				if ( $order['created'] < $since || ! in_array( $order['type'], $types, true ) || ! in_array( $order['status'], $statuses, true ) ) {
					continue;
				}
				// A plain list of clauses and an explicit AND group both mean "all clauses match".
				if ( empty( $meta_query ) || self::meta_matches( array( 'relation' => 'AND' ) + $meta_query, $order['meta'] ) ) {
					++$total;
				}
			}
			return $total;
		}
	}

	/**
	 * Stands in for `Automattic\WooCommerce\Utilities\OrderUtil` (aliased inside the tests).
	 */
	final class ClickTrailCoverageFakeOrderUtil {
		public static function custom_orders_table_usage_is_enabled(): bool {
			return (bool) $GLOBALS['clicktrail_test_hpos'];
		}
	}

	/**
	 * Stands in for `WP_Query` (aliased inside the tests): a count-only query on post storage.
	 */
	final class ClickTrailCoverageFakeWpQuery {

		public int $found_posts = 0;

		public function __construct( array $args = array() ) {
			$GLOBALS['clicktrail_test_wp_query_calls'][] = $args;
			$after                                       = strtotime( $args['date_query'][0]['after'] . ' UTC' );
			$this->found_posts                           = ClickTrailCoverageFakeStore::count(
				$after,
				(array) $args['post_type'],
				(array) $args['post_status'],
				$args['meta_query'] ?? array()
			);
		}
	}

	/**
	 * @runTestsInSeparateProcesses
	 * @preserveGlobalState disabled
	 */
	final class OrderAttributionCoverageTest extends TestCase {

		private const DAY = 86400;

		protected function setUp(): void {
			$GLOBALS['clicktrail_test_transients']      = array();
			$GLOBALS['clicktrail_test_filters']         = array();
			$GLOBALS['clicktrail_test_wc_orders']       = array();
			$GLOBALS['clicktrail_test_wc_queries']      = 0;
			$GLOBALS['clicktrail_test_wc_calls']        = array();
			$GLOBALS['clicktrail_test_wp_query_calls']  = array();
			$GLOBALS['clicktrail_test_wc_meta_ignored'] = 0;
			$GLOBALS['clicktrail_test_hpos']            = true;
		}

		/**
		 * Declare the WooCommerce and WordPress doubles for the chosen order storage.
		 *
		 * @param bool $hpos True for the HPOS custom orders table, false for legacy post storage.
		 */
		private static function use_fake_store( bool $hpos = true ): void {
			$GLOBALS['clicktrail_test_hpos'] = $hpos;

			class_alias( ClickTrailCoverageFakeOrderUtil::class, 'Automattic\WooCommerce\Utilities\OrderUtil' );
			class_alias( ClickTrailCoverageFakeWpQuery::class, 'WP_Query' );

			function wc_get_order_statuses() {
				return ClickTrailCoverageFakeStore::STATUSES;
			}

			/**
			 * @param array $args wc_get_orders arguments.
			 * @return object
			 */
			function wc_get_orders( $args = array() ) {
				++$GLOBALS['clicktrail_test_wc_queries'];
				$GLOBALS['clicktrail_test_wc_calls'][] = $args;
				$since                                 = (int) ltrim( (string) $args['date_created'], '>=' );
				$meta_query                            = $args['meta_query'] ?? array();
				if ( ! $GLOBALS['clicktrail_test_hpos'] && ! empty( $meta_query ) ) {
					// WooCommerce drops meta_query on post-backed orders (and raises wc_doing_it_wrong).
					++$GLOBALS['clicktrail_test_wc_meta_ignored'];
					$meta_query = array();
				}
				return (object) array(
					'total' => ClickTrailCoverageFakeStore::count(
						$since,
						(array) ( $args['type'] ?? array( 'shop_order', 'shop_order_refund' ) ),
						(array) ( $args['status'] ?? array_keys( ClickTrailCoverageFakeStore::STATUSES ) ),
						$meta_query
					),
				);
			}
		}

		/**
		 * @param float                $age_days Age in days.
		 * @param array<string,string> $meta     Order meta.
		 * @param string               $status   Prefixed status.
		 * @param string               $type     Order type.
		 */
		private static function add_order( float $age_days, array $meta = array(), string $status = 'wc-processing', string $type = 'shop_order' ): void {
			$GLOBALS['clicktrail_test_wc_orders'][] = array(
				'created' => time() - (int) ( $age_days * self::DAY ),
				'meta'    => $meta,
				'type'    => $type,
				'status'  => $status,
			);
		}

		private static function consent( bool $granted ): array {
			return array( '_clicutcl_consent' => wp_json_encode( Snapshot_V1::capture( array( 'marketing' => $granted, 'analytics' => $granted ), true ) ) );
		}

		/**
		 * The shape of a checkout the plugin saw: a consent snapshot, plus attribution when consent allowed it.
		 */
		private static function seed_mixed_orders(): void {
			self::add_order( 1, array( '_clicutcl_ft_source' => 'google' ) + self::consent( true ) );
			self::add_order( 2, array( '_clicutcl_gclid' => 'abc' ) + self::consent( true ) );
			self::add_order( 3, array( '_clicutcl_lt_fbclid' => 'def' ) + self::consent( true ) );
			self::add_order( 1, self::consent( true ) );
			self::add_order( 2, array( '_clicutcl_ft_source' => '' ) + self::consent( true ) );
			self::add_order( 6, array( '_clicutcl_visitor_id' => 'visitor-only' ) + self::consent( true ) );
			self::add_order( 4, self::consent( false ) );
			self::add_order( 5, array( '_clicutcl_consent' => '{"marketing":false,"analytics":false}' ) );
			// Denied snapshot yet attribution stored (should not happen): counted as attributed, never as denied.
			self::add_order( 6, array( '_clicutcl_ft_source' => 'newsletter' ) + self::consent( false ) );
			// Only in the 30-day window.
			self::add_order( 10, array( '_clicutcl_ft_source' => 'google' ) + self::consent( true ) );
			self::add_order( 10, self::consent( false ) );
			// Outside both windows.
			self::add_order( 40, array( '_clicutcl_ft_source' => 'google' ) + self::consent( true ) );
		}

		/**
		 * Rows WooCommerce stores next to real orders but that never carry ClickTrail meta.
		 */
		private static function seed_non_orders(): void {
			self::add_order( 1, array(), 'wc-processing', 'shop_order_refund' );
			self::add_order( 2, array(), 'wc-completed', 'shop_order_refund' );
			self::add_order( 1, array(), 'wc-checkout-draft' );
			self::add_order( 2, array(), 'wc-checkout-draft' );
			self::add_order( 3, array(), 'wc-checkout-draft' );
			self::add_order( 3, array(), 'trash' );
			self::add_order( 4, array(), 'auto-draft' );
		}

		public static function storageProvider(): array {
			return array(
				'HPOS'               => array( true ),
				'legacy post storage' => array( false ),
			);
		}

		/**
		 * @dataProvider storageProvider
		 */
		public function test_counts_attributed_unattributed_and_consent_denied_per_window( bool $hpos ): void {
			self::use_fake_store( $hpos );
			self::seed_mixed_orders();

			$coverage = Order_Attribution_Coverage::get_coverage();

			$this->assertSame(
				array(
					'total'          => 9,
					'attributed'     => 4,
					'consent_denied' => 2,
					'unattributed'   => 3,
				),
				$coverage[7]
			);
			$this->assertSame(
				array(
					'total'          => 11,
					'attributed'     => 5,
					'consent_denied' => 3,
					'unattributed'   => 3,
				),
				$coverage[30]
			);
		}

		/**
		 * @dataProvider storageProvider
		 */
		public function test_refunds_and_checkout_drafts_are_not_counted_as_orders( bool $hpos ): void {
			self::use_fake_store( $hpos );
			self::seed_mixed_orders();
			self::seed_non_orders();
			// Real orders in every other status stay in.
			self::add_order( 1, array(), 'wc-refunded' );
			self::add_order( 1, array(), 'wc-failed' );

			$coverage = Order_Attribution_Coverage::get_coverage();

			$this->assertSame( 11, $coverage[7]['total'], 'Refund rows and checkout drafts must not inflate the total.' );
			$this->assertSame( 5, $coverage[7]['unattributed'] );
			$this->assertSame( 13, $coverage[30]['total'] );
		}

		public function test_legacy_storage_counts_with_a_wp_query_that_applies_the_meta_clause(): void {
			self::use_fake_store( false );
			self::seed_mixed_orders();

			$coverage = Order_Attribution_Coverage::get_coverage();

			$this->assertSame( 0, $GLOBALS['clicktrail_test_wc_queries'], 'wc_get_orders() ignores meta_query on post storage, so it must not be used there.' );
			$this->assertSame( 0, $GLOBALS['clicktrail_test_wc_meta_ignored'] );
			$this->assertCount( 8, $GLOBALS['clicktrail_test_wp_query_calls'], 'Four counts per window, two windows.' );
			$this->assertLessThan( $coverage[7]['total'], $coverage[7]['attributed'], 'Legacy storage must not read 100% attributed.' );

			$with_meta = 0;
			foreach ( $GLOBALS['clicktrail_test_wp_query_calls'] as $args ) {
				$this->assertSame( 'shop_order', $args['post_type'] );
				$this->assertSame( 'ids', $args['fields'] );
				$this->assertFalse( $args['no_found_rows'] );
				$this->assertContains( 'wc-processing', $args['post_status'] );
				$this->assertContains( 'wc-refunded', $args['post_status'] );
				$this->assertNotContains( 'wc-checkout-draft', $args['post_status'] );
				if ( ! empty( $args['meta_query'] ) ) {
					++$with_meta;
				}
			}
			$this->assertSame( 6, $with_meta, 'Every count but the total carries a meta clause.' );
		}

		public function test_hpos_counts_through_wc_get_orders_with_type_status_and_key_in(): void {
			self::use_fake_store( true );
			self::seed_mixed_orders();

			Order_Attribution_Coverage::get_coverage();

			$this->assertSame( array(), $GLOBALS['clicktrail_test_wp_query_calls'], 'HPOS orders are not posts.' );
			$this->assertCount( 8, $GLOBALS['clicktrail_test_wc_calls'] );

			$attributed_clauses = 0;
			foreach ( $GLOBALS['clicktrail_test_wc_calls'] as $args ) {
				$this->assertSame( 'shop_order', $args['type'], 'Refunds are a different order type.' );
				$this->assertContains( 'wc-processing', $args['status'] );
				$this->assertNotContains( 'wc-checkout-draft', $args['status'] );

				$encoded = (string) wp_json_encode( $args );
				$this->assertStringNotContainsString( 'REGEXP', $encoded );
				$this->assertStringNotContainsString( 'type_key', $encoded );
				$this->assertStringNotContainsString( 'BINARY', $encoded );

				foreach ( $args['meta_query'] ?? array() as $clause ) {
					if ( is_array( $clause ) && is_array( $clause['key'] ?? null ) ) {
						++$attributed_clauses;
						$this->assertSame( 'IN', $clause['compare_key'] );
						$this->assertContains( '_clicutcl_ft_source', $clause['key'] );
						$this->assertContains( '_clicutcl_gclid', $clause['key'] );
						$this->assertContains( '_clicutcl_ft_fbclid', $clause['key'] );
						$this->assertContains( '_clicutcl_lt_msclkid', $clause['key'] );
					}
				}
			}
			$this->assertSame( 4, $attributed_clauses, 'The attributed clause is in two counts per window.' );
		}

		public function test_result_is_cached_until_refresh_is_requested(): void {
			self::use_fake_store();
			self::add_order( 1, array( '_clicutcl_ft_source' => 'google' ) );

			$first   = Order_Attribution_Coverage::get_coverage();
			$queries = $GLOBALS['clicktrail_test_wc_queries'];
			self::add_order( 1 );

			$this->assertSame( $first, Order_Attribution_Coverage::get_coverage() );
			$this->assertSame( $queries, $GLOBALS['clicktrail_test_wc_queries'], 'A cached read must not query orders.' );

			$fresh = Order_Attribution_Coverage::get_coverage( true );
			$this->assertSame( 2, $fresh[7]['total'] );
			$this->assertGreaterThan( $queries, $GLOBALS['clicktrail_test_wc_queries'] );
		}

		/**
		 * @dataProvider assessProvider
		 */
		public function test_assess_applies_threshold_minimum_and_consent_exclusion( array $window, string $status ): void {
			$this->assertSame( $status, Order_Attribution_Coverage::assess( $window )['status'] );
		}

		public static function assessProvider(): array {
			return array(
				'share below 50% with enough orders'         => array( array( 'total' => 12, 'attributed' => 4, 'consent_denied' => 2 ), 'recommended' ),
				'share exactly at 50% is fine'               => array( array( 'total' => 10, 'attributed' => 5, 'consent_denied' => 0 ), 'good' ),
				'zero attributed with enough orders'         => array( array( 'total' => 10, 'attributed' => 0, 'consent_denied' => 0 ), 'recommended' ),
				'nine eligible orders are too few to judge'  => array( array( 'total' => 9, 'attributed' => 0, 'consent_denied' => 0 ), 'insufficient' ),
				'denied orders do not count toward the minimum' => array( array( 'total' => 20, 'attributed' => 0, 'consent_denied' => 12 ), 'insufficient' ),
				'denied orders leave the denominator'        => array( array( 'total' => 30, 'attributed' => 5, 'consent_denied' => 20 ), 'good' ),
				'no orders'                                  => array( array(), 'insufficient' ),
			);
		}

		public function test_threshold_and_minimum_are_filterable_and_clamped(): void {
			$window = array( 'total' => 10, 'attributed' => 6, 'consent_denied' => 0 );
			$this->assertSame( 'good', Order_Attribution_Coverage::assess( $window )['status'] );

			$GLOBALS['clicktrail_test_filters']['clicutcl_attribution_coverage_threshold'] = static fn(): int => 80;
			$this->assertSame( 'recommended', Order_Attribution_Coverage::assess( $window )['status'] );

			$GLOBALS['clicktrail_test_filters']['clicutcl_attribution_coverage_min_orders'] = static fn(): int => 11;
			$this->assertSame( 'insufficient', Order_Attribution_Coverage::assess( $window )['status'] );

			$GLOBALS['clicktrail_test_filters']['clicutcl_attribution_coverage_threshold'] = static fn(): int => 500;
			$this->assertSame( 100, Order_Attribution_Coverage::threshold() );
			$GLOBALS['clicktrail_test_filters']['clicutcl_attribution_coverage_threshold'] = static fn(): int => -5;
			$this->assertSame( 1, Order_Attribution_Coverage::threshold() );
			$GLOBALS['clicktrail_test_filters']['clicutcl_attribution_coverage_min_orders'] = static fn(): int => 0;
			$this->assertSame( 1, Order_Attribution_Coverage::min_orders() );
		}

		public function test_summary_lines_state_counts_and_leave_denied_orders_out_of_the_denominator(): void {
			self::use_fake_store();
			self::seed_mixed_orders();

			$this->assertSame(
				array(
					'4 of 7 orders carry attribution (last 7 days) + 2 without consent, not counted',
					'5 of 8 orders carry attribution (last 30 days) + 3 without consent, not counted',
				),
				Order_Attribution_Coverage::summary_lines()
			);
		}

		public function test_windows_without_orders_show_nothing(): void {
			self::use_fake_store();
			// Only a 10-day-old order: the 7-day window is empty and stays hidden.
			self::add_order( 10, array( '_clicutcl_ft_source' => 'google' ) );

			$this->assertSame( array( '1 of 1 orders carry attribution (last 30 days)' ), Order_Attribution_Coverage::summary_lines() );
		}

		/**
		 * @dataProvider storageProvider
		 */
		public function test_site_health_recommends_action_when_capture_stops_while_orders_keep_arriving( bool $hpos ): void {
			self::use_fake_store( $hpos );
			for ( $i = 0; $i < 12; $i++ ) {
				self::add_order( 1, $i < 3 ? array( '_clicutcl_ft_source' => 'google' ) : array() );
			}
			// Consent-denied orders must not push the share down further.
			self::add_order( 1, self::consent( false ) );
			// Neither do refunds or abandoned Checkout-block drafts.
			self::seed_non_orders();

			$result = ( new SiteHealth() )->test_order_attribution_coverage();

			$this->assertSame( 'recommended', $result['status'] );
			$this->assertSame( 'clicutcl_order_attribution_coverage', $result['test'] );
			$this->assertStringContainsString( '3 of 12 orders', $result['description'] );
		}

		public function test_site_health_is_good_when_capture_works_and_when_there_are_too_few_orders(): void {
			self::use_fake_store();
			$health = new SiteHealth();

			for ( $i = 0; $i < 4; $i++ ) {
				self::add_order( 1 );
			}
			$result = $health->test_order_attribution_coverage();
			$this->assertSame( 'good', $result['status'], 'Four unattributed orders are below the minimum, so nothing is judged.' );
			$this->assertSame( 'clicutcl_order_attribution_coverage', $result['test'] );
			$this->assertStringContainsString( 'Not enough', $result['label'] );

			$GLOBALS['clicktrail_test_transients'] = array();
			for ( $i = 0; $i < 8; $i++ ) {
				self::add_order( 1, array( '_clicutcl_gclid' => 'x' ) );
			}
			$result = $health->test_order_attribution_coverage();
			$this->assertSame( 'good', $result['status'] );
			$this->assertSame( 'clicutcl_order_attribution_coverage', $result['test'] );
			$this->assertSame( 'WooCommerce orders carry attribution', $result['label'] );
		}

		public function test_inactive_woocommerce_reports_nothing_and_registers_no_site_health_test(): void {
			$this->assertFalse( function_exists( 'wc_get_orders' ) );

			$this->assertFalse( Order_Attribution_Coverage::is_available() );
			$this->assertSame( array(), Order_Attribution_Coverage::get_coverage() );
			$this->assertSame( array(), Order_Attribution_Coverage::summary_lines() );
			$this->assertArrayNotHasKey( 'clicutcl_order_attribution_coverage', ( new SiteHealth() )->add_tests( array() )['direct'] );
		}

		public function test_active_woocommerce_registers_the_site_health_test(): void {
			self::use_fake_store();

			$this->assertArrayHasKey( 'clicutcl_order_attribution_coverage', ( new SiteHealth() )->add_tests( array() )['direct'] );
		}

		/**
		 * Render the dashboard widget for a user with or without the shop-manager capability.
		 */
		private static function render_widget( bool $can_manage_woocommerce ): string {
			if ( ! defined( 'CLICUTCL_DIR' ) ) {
				define( 'CLICUTCL_DIR', dirname( __DIR__, 2 ) . '/' );
			}
			require_once dirname( __DIR__, 2 ) . '/includes/admin/class-admin.php';
			if ( ! function_exists( 'esc_html__' ) ) {
				function esc_html__( $text ) {
					return $text;
				}
			}
			if ( ! function_exists( 'esc_url' ) ) {
				function esc_url( $url ) {
					return (string) $url;
				}
			}
			if ( ! function_exists( 'admin_url' ) ) {
				function admin_url( $path = '' ) {
					return 'https://www.example.com/wp-admin/' . $path;
				}
			}

			$GLOBALS['clicktrail_test_current_user_can'] = $can_manage_woocommerce;
			$admin                                       = ( new ReflectionClass( \CLICUTCL\Admin\Admin::class ) )->newInstanceWithoutConstructor();

			ob_start();
			$admin->display_dashboard_widget();
			return (string) ob_get_clean();
		}

		public function test_dashboard_widget_shows_order_counts_only_to_users_who_can_manage_woocommerce(): void {
			self::use_fake_store();
			self::add_order( 1, array( '_clicutcl_ft_source' => 'google' ) );

			$visible = self::render_widget( true );
			$this->assertStringContainsString( 'Order Attribution', $visible );
			$this->assertStringContainsString( '1 of 1 orders carry attribution (last 7 days)', $visible );

			$hidden = self::render_widget( false );
			$this->assertStringNotContainsString( 'Order Attribution', $hidden );
			$this->assertStringNotContainsString( 'orders carry attribution', $hidden );
			$this->assertStringContainsString( 'Attribution Cookie', $hidden, 'The configuration rows stay for everyone who sees the widget.' );
		}
	}
}
