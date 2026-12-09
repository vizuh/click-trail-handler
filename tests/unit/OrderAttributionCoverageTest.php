<?php
/**
 * WooCommerce order attribution coverage (#260, step 1): window counts, consent-denied
 * separation, the Site Health threshold, and the WooCommerce-inactive path.
 *
 * Every test runs in its own process: `wc_get_orders()` is a global function, so declaring it for
 * the active-store tests would otherwise leak into the inactive-store test (and into the doubles
 * other test files declare). The fake below interprets the same date and meta-query arguments the
 * class sends to WooCommerce, so classic and HPOS storage share one code path under test.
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
	 * @runTestsInSeparateProcesses
	 * @preserveGlobalState disabled
	 */
	final class OrderAttributionCoverageTest extends TestCase {

		private const DAY = 86400;

		protected function setUp(): void {
			$GLOBALS['clicktrail_test_transients'] = array();
			$GLOBALS['clicktrail_test_filters']    = array();
			$GLOBALS['clicktrail_test_wc_orders']  = array();
			$GLOBALS['clicktrail_test_wc_queries'] = 0;
		}

		/**
		 * Declare a `wc_get_orders()` that counts fake orders the way WooCommerce would.
		 *
		 * An order is `array( 'age_days' => float, 'meta' => array<string,string> )`.
		 */
		private static function use_fake_store(): void {
			/**
			 * Evaluate one meta-query clause (or a nested AND group) against an order's meta.
			 *
			 * @param array $clause Clause or group.
			 * @param array $meta   Order meta.
			 * @return bool
			 */
			function clicktrail_test_meta_clause_matches( array $clause, array $meta ): bool {
				if ( isset( $clause['relation'] ) ) {
					foreach ( $clause as $key => $child ) {
						if ( 'relation' !== $key && ! clicktrail_test_meta_clause_matches( $child, $meta ) ) {
							return false;
						}
					}
					return true;
				}
				if ( isset( $clause['compare_key'] ) ) {
					foreach ( $meta as $key => $value ) {
						if ( 1 === preg_match( '/' . str_replace( '/', '\/', $clause['key'] ) . '/', (string) $key ) && ( '!=' !== $clause['compare'] || (string) $value !== (string) $clause['value'] ) ) {
							return true;
						}
					}
					return false;
				}
				$stored = $meta[ $clause['key'] ] ?? null;
				return null !== $stored && 'LIKE' === $clause['compare'] && false !== strpos( (string) $stored, (string) $clause['value'] );
			}

			/**
			 * @param array $args wc_get_orders arguments.
			 * @return object
			 */
			function wc_get_orders( $args = array() ) {
				++$GLOBALS['clicktrail_test_wc_queries'];
				$since = (int) ltrim( (string) $args['date_created'], '>=' );
				$total = 0;
				foreach ( $GLOBALS['clicktrail_test_wc_orders'] as $order ) {
					if ( $order['created'] < $since ) {
						continue;
					}
					$meta_query = $args['meta_query'] ?? array();
					// A plain list of clauses and an explicit AND group both mean "all clauses match".
					$matches = empty( $meta_query ) || clicktrail_test_meta_clause_matches( array( 'relation' => 'AND' ) + $meta_query, $order['meta'] );
					if ( $matches ) {
						++$total;
					}
				}
				return (object) array( 'total' => $total );
			}
		}

		/**
		 * @param float                $age_days Age in days.
		 * @param array<string,string> $meta     Order meta.
		 */
		private static function add_order( float $age_days, array $meta = array() ): void {
			$GLOBALS['clicktrail_test_wc_orders'][] = array(
				'created' => time() - (int) ( $age_days * self::DAY ),
				'meta'    => $meta,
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

		public function test_counts_attributed_unattributed_and_consent_denied_per_window(): void {
			self::use_fake_store();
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

		public function test_site_health_recommends_action_when_capture_stops_while_orders_keep_arriving(): void {
			self::use_fake_store();
			for ( $i = 0; $i < 12; $i++ ) {
				self::add_order( 1, $i < 3 ? array( '_clicutcl_ft_source' => 'google' ) : array() );
			}
			// Consent-denied orders must not push the share down further.
			self::add_order( 1, self::consent( false ) );

			$result = ( new SiteHealth() )->test_order_attribution_coverage();

			$this->assertSame( 'recommended', $result['status'] );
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
			$this->assertStringContainsString( 'Not enough', $result['label'] );

			$GLOBALS['clicktrail_test_transients'] = array();
			for ( $i = 0; $i < 8; $i++ ) {
				self::add_order( 1, array( '_clicutcl_gclid' => 'x' ) );
			}
			$result = $health->test_order_attribution_coverage();
			$this->assertSame( 'good', $result['status'] );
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
	}
}
