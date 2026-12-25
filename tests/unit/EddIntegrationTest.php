<?php
/**
 * Easy Digital Downloads: consented order attribution and one confirmation-page purchase (#173).
 *
 * @package ClickTrail
 */

declare(strict_types=1);

namespace {
	require_once dirname( __DIR__, 2 ) . '/includes/server-side/class-adapter-result.php';
	require_once dirname( __DIR__, 2 ) . '/includes/Consent/class-decision-v1.php';
	require_once dirname( __DIR__, 2 ) . '/includes/Consent/class-resolver-v1.php';
	require_once dirname( __DIR__, 2 ) . '/includes/Consent/class-snapshot-v1.php';
	require_once dirname( __DIR__, 2 ) . '/includes/server-side/class-consent.php';
	require_once dirname( __DIR__, 2 ) . '/includes/Core/class-attribution-provider.php';
	require_once dirname( __DIR__, 2 ) . '/includes/tracking/class-claim-lock.php';
	require_once dirname( __DIR__, 2 ) . '/includes/tracking/class-bot-request.php';
	require_once dirname( __DIR__, 2 ) . '/includes/privacy/class-woo-order-privacy.php';
	require_once dirname( __DIR__, 2 ) . '/includes/privacy/class-edd-order-privacy.php';
	require_once dirname( __DIR__, 2 ) . '/includes/Core/Storage/class-option-cache.php';
	require_once dirname( __DIR__, 2 ) . '/includes/settings/class-attribution-settings.php';
	require_once dirname( __DIR__, 2 ) . '/includes/integrations/class-woocommerce.php';
	require_once dirname( __DIR__, 2 ) . '/includes/integrations/class-edd.php';
	require_once dirname( __DIR__ ) . '/helpers/edd-functions.php';

	use CLICUTCL\Integrations\Edd;
	use CLICUTCL\Privacy\Edd_Order_Privacy;
	use PHPUnit\Framework\TestCase;

	if ( ! function_exists( 'current_time' ) ) {
		function current_time( $type ) {
			return 'mysql' === $type ? '2026-10-31 00:00:00' : time();
		}
	}

	if ( ! function_exists( 'wp_parse_args' ) ) {
		function wp_parse_args( $args, $defaults = array() ) {
			return array_merge( (array) $defaults, (array) $args );
		}
	}

	/**
	 * Minimal `$wpdb` double for the row-conditional lock delete.
	 */
	final class EddTest_Wpdb {
		use \Claim_Options_Wpdb;

		public string $options = 'wp_options';

		public function delete( $table, $where ) {
			$name = (string) $where['option_name'];
			if ( ! isset( $GLOBALS['clicktrail_test_options'][ $name ] ) || (string) $GLOBALS['clicktrail_test_options'][ $name ] !== (string) $where['option_value'] ) {
				return 0;
			}
			unset( $GLOBALS['clicktrail_test_options'][ $name ] );
			return 1;
		}
	}

	/**
	 * Shape of `EDD\Orders\Order` the integration reads.
	 */
	final class EddTest_Order {
		public int $id                = 4815;
		public string $type           = 'sale';
		public string $status         = 'complete';
		public string $email          = 'buyer@example.com';
		public string $ip             = '203.0.113.9';
		public string $currency       = 'EUR';
		public string $gateway        = 'manual';
		public int $customer_id       = 7;
		public int $user_id           = 0;
		public float $subtotal        = 100.0;
		public float $tax             = 23.0;
		public float $discount        = 10.0;
		public float $total           = 113.0;
		public string $date_created   = '';
		public string $date_completed = '';
		public string $order_number   = '';
		public string $payment_key    = 'purchase-key-4815';

		/**
		 * Build an order created `$age` seconds ago (default: an hour).
		 *
		 * @param int $age Seconds since creation.
		 */
		public function __construct( int $age = 3600 ) {
			$this->date_created = gmdate( 'Y-m-d H:i:s', time() - $age );
		}

		public function get_number() {
			return 'EDD-' . $this->id;
		}

		public function get_items() {
			return array(
				(object) array(
					'product_id'   => 21,
					'product_name' => 'Pro Plugin — Single Site',
					'price_id'     => 1,
					'quantity'     => 2,
					'amount'       => 50.0,
					'subtotal'     => 100.0,
					'tax'          => 23.0,
					'discount'     => 10.0,
					'total'        => 113.0,
				),
			);
		}

		public function get_discounts() {
			return array( (object) array( 'description' => 'SPRING10' ) );
		}

		public function get_address() {
			return (object) array( 'country' => 'PT' );
		}
	}

	/**
	 * Class EddIntegrationTest
	 *
	 * @runTestsInSeparateProcesses
	 * @preserveGlobalState disabled
	 */
	final class EddIntegrationTest extends TestCase {
		private const ORDER_ID = 4815;
		private const LOCK_KEY = 'clicutcl_edd_purchase_lock_4815';

		protected function setUp(): void {
			// Declared per test process: a file-level Identity_Resolver double would collide with
			// suites that load the real class during discovery.
			require_once dirname( __DIR__ ) . '/helpers/edd-doubles.php';

			// Process-local doubles: kept out of the file scope so other tests never see them.
			if ( ! function_exists( 'is_admin' ) ) {
				function is_admin() {
					return (bool) ( $GLOBALS['clicktrail_test_is_admin'] ?? false );
				}
			}
			if ( ! function_exists( 'wp_doing_ajax' ) ) {
				function wp_doing_ajax() {
					return (bool) ( $GLOBALS['clicktrail_test_doing_ajax'] ?? false );
				}
			}
			if ( ! function_exists( 'wp_doing_cron' ) ) {
				function wp_doing_cron() {
					return (bool) ( $GLOBALS['clicktrail_test_doing_cron'] ?? false );
				}
			}
			if ( ! function_exists( 'wp_slash' ) ) {
				function wp_slash( $value ) {
					return is_string( $value ) ? addslashes( $value ) : $value;
				}
			}

			$_COOKIE = array(
				'ct_consent_state' => wp_json_encode( array( 'marketing' => true, 'source' => 'cookiebot' ) ),
				'attribution'      => wp_json_encode(
					array(
						'ft_source'    => 'google',
						'ft_medium'    => 'cpc',
						'lt_source'    => 'newsletter',
						'lt_medium'    => 'email',
						'lt_gclid'     => 'GCLID-1',
						'unlisted_key' => 'must-not-persist',
					)
				),
				'ct_visitor_id'    => 'visitor-1',
			);

			$GLOBALS['wpdb']                             = new EddTest_Wpdb();
			$GLOBALS['clicktrail_test_dispatches']       = array();
			$GLOBALS['clicktrail_test_filters']          = array();
			$GLOBALS['clicktrail_test_options']          = array();
			$GLOBALS['clicktrail_test_cache']            = array();
			$GLOBALS['clicktrail_test_ext_object_cache'] = false;
			$GLOBALS['clicktrail_test_edd_meta']         = array();
			$GLOBALS['clicktrail_test_is_admin']         = false;
			$GLOBALS['clicktrail_test_doing_ajax']       = false;
			$GLOBALS['clicktrail_test_doing_cron']       = false;
		}

		protected function tearDown(): void {
			$_COOKIE = array();
			unset(
				$GLOBALS['wpdb'],
				$GLOBALS['clicktrail_test_dispatches'],
				$GLOBALS['clicktrail_test_dispatch_fails'],
				$GLOBALS['clicktrail_test_filters'],
				$GLOBALS['clicktrail_test_options'],
				$GLOBALS['clicktrail_test_cache'],
				$GLOBALS['clicktrail_test_ext_object_cache'],
				$GLOBALS['clicktrail_test_edd_meta'],
				$GLOBALS['clicktrail_test_is_admin'],
				$GLOBALS['clicktrail_test_doing_ajax'],
				$GLOBALS['clicktrail_test_doing_cron'],
				$GLOBALS['clicktrail_test_identity_input'],
				$GLOBALS['clicktrail_test_edd_order_by_id'],
				$GLOBALS['clicktrail_test_edd_purchase_session'],
				$_SERVER['HTTP_USER_AGENT']
			);
		}

		/**
		 * Run the receipt hook and return what it printed.
		 *
		 * @param EddTest_Order|null $order Order double.
		 * @return string
		 */
		private function receipt( ?EddTest_Order $order = null ): string {
			ob_start();
			try {
				( new Edd() )->push_purchase_event( $order ?? new EddTest_Order(), array() );
				return (string) ob_get_contents();
			} finally {
				ob_end_clean();
			}
		}

		private function meta(): array {
			return $GLOBALS['clicktrail_test_edd_meta'][ self::ORDER_ID ] ?? array();
		}

		/**
		 * Count dataLayer `purchase` pushes (the `ct_thank_you_view` step is a separate push).
		 *
		 * @param string $output Receipt output.
		 * @return int
		 */
		private static function purchase_pushes( string $output ): int {
			return substr_count( $output, 'window.dataLayer.push({"event":"purchase"' );
		}

		private function decode_push( string $output ): array {
			$this->assertSame( 1, preg_match( '/window\.dataLayer\.push\((\{"event":"purchase".*)\);\s*<\/script>/sU', $output, $match ), 'One dataLayer purchase push expected.' );
			$decoded = json_decode( $match[1], true );
			$this->assertIsArray( $decoded );
			return $decoded;
		}

		public function test_integration_is_registered_before_edd_handles_the_checkout_post(): void {
			// EDD builds the order on init:10 (edd_post_actions); the plugin's own init runs at 20.
			$source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/clicutcl.php' );

			$this->assertStringContainsString( "add_action( 'plugins_loaded', 'clicutcl_init_edd' );", $source );
			$this->assertStringContainsString( "class_exists( 'Easy_Digital_Downloads' )", $source );
			$this->assertStringNotContainsString( 'Integrations\\Edd', (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/class-clicutcl-core.php' ), 'Registering from the init:20 bootstrap would miss the checkout POST.' );
		}

		public function test_built_order_stores_consent_snapshot_and_only_known_attribution_keys(): void {
			( new Edd() )->save_order_attribution( self::ORDER_ID, array() );

			$meta = $this->meta();
			$this->assertArrayHasKey( Edd::CONSENT_META_KEY, $meta );
			$this->assertTrue( json_decode( $meta[ Edd::CONSENT_META_KEY ], true )['marketing'] );
			$this->assertSame( 'google', $meta['_clicutcl_ft_source'] );
			$this->assertSame( 'cpc', $meta['_clicutcl_ft_medium'] );
			$this->assertSame( 'newsletter', $meta['_clicutcl_lt_source'] );
			$this->assertSame( 'GCLID-1', $meta['_clicutcl_lt_gclid'] );
			$this->assertSame( 'GCLID-1', $meta['_clicutcl_gclid'], 'The canonical click ID follows the last touch.' );
			$this->assertSame( 'visitor-1', $meta['_clicutcl_visitor_id'] );
			$this->assertArrayNotHasKey( '_clicutcl_unlisted_key', $meta, 'Keys the privacy lifecycle cannot erase are never written.' );
			foreach ( array_keys( $meta ) as $key ) {
				$this->assertTrue( \CLICUTCL\Privacy\Woo_Order_Privacy::is_managed_meta_key( (string) $key ), $key . ' must be covered by export/erase/retention.' );
			}
		}

		/**
		 * EDD twin of WooCommerceConsentBoundaryTest::test_cookie_payload_cannot_write_control_or_unknown_order_meta_keys().
		 */
		public function test_cookie_payload_cannot_write_control_or_unknown_order_meta_keys(): void {
			$_COOKIE['attribution'] = wp_json_encode(
				array(
					'ft_source'                     => 'google',
					'gclid'                         => 'cookie-click-id',
					'tracking_sent'                 => 'yes',
					'consent'                       => '{"marketing":true,"forged":true}',
					'woo_trace_snapshot'            => 'forged-trace',
					'woo_milestone_sent_order_paid' => '2020-01-01 00:00:00',
					'foo'                           => 'bar',
					'ft_foo'                        => 'bar',
					'lt_bar'                        => 'baz',
				)
			);

			( new Edd() )->save_order_attribution( self::ORDER_ID, array() );

			$meta = $this->meta();
			$this->assertSame( 'google', $meta['_clicutcl_ft_source'] );
			$this->assertSame( 'cookie-click-id', $meta['_clicutcl_gclid'] );
			$snapshot = json_decode( (string) $meta[ Edd::CONSENT_META_KEY ], true );
			$this->assertIsArray( $snapshot );
			$this->assertArrayNotHasKey( 'forged', $snapshot, 'The checkout consent snapshot must not be overwritten by a cookie key.' );
			$this->assertSame( 1, $snapshot['schema_version'] ?? null );
			foreach ( array( '_clicutcl_tracking_sent', '_clicutcl_woo_trace_snapshot', '_clicutcl_woo_milestone_sent_order_paid', '_clicutcl_foo', '_clicutcl_ft_foo', '_clicutcl_lt_bar' ) as $key ) {
				$this->assertArrayNotHasKey( $key, $meta, $key . ' must not be written from the cookie payload.' );
			}

			$this->decode_push( $this->receipt() );
			$this->assertCount( 1, $GLOBALS['clicktrail_test_dispatches'], 'A forged sent marker must not suppress the purchase.' );
		}

		public function test_every_mapped_attribution_field_in_the_cookie_is_stored(): void {
			$cookie = array();
			foreach ( \CLICUTCL\Core\Attribution_Provider::get_field_mapping() as $field ) {
				$cookie[ $field ] = in_array( $field, array( 'session_count', 'session_number' ), true ) ? 3 : 'v-' . $field;
			}
			$_COOKIE['attribution'] = wp_json_encode( $cookie );
			$_COOKIE['ct_session']  = wp_json_encode( array( 'session_id' => 'session-1' ) );

			$expected = \CLICUTCL\Core\Attribution_Provider::get_payload();
			$this->assertSame( 'visitor-1', $expected['visitor_id'] );
			$this->assertSame( 'session-1', $expected['session_id'] );
			$this->assertSame( array(), array_diff( array_keys( $cookie ), array_keys( $expected ) ), 'The provider payload carries the whole mapping.' );

			( new Edd() )->save_order_attribution( self::ORDER_ID, array() );

			$stored = $this->meta();
			unset( $stored[ Edd::CONSENT_META_KEY ] );
			$wanted = array();
			foreach ( $expected as $field => $value ) {
				$wanted[ '_clicutcl_' . $field ] = (string) $value;
			}
			ksort( $stored );
			ksort( $wanted );
			$this->assertSame( $wanted, $stored );
		}

		public function test_receipt_sends_only_known_attribution_from_an_order_tampered_before_the_allowlist(): void {
			( new Edd() )->save_order_attribution( self::ORDER_ID, array() );
			$GLOBALS['clicktrail_test_edd_meta'][ self::ORDER_ID ] += array(
				'_clicutcl_ft_foo'                         => 'forged-ft',
				'_clicutcl_lt_bar'                         => 'forged-lt',
				'_clicutcl_woo_trace_snapshot'             => 'forged-trace',
				'_clicutcl_woo_milestone_sent_order_paid' => 'forged-milestone',
			);

			$output = $this->receipt();

			$this->assertStringNotContainsString( 'forged-', $output, 'dataLayer push.' );
			$this->assertCount( 1, $GLOBALS['clicktrail_test_dispatches'] );
			$attribution = $GLOBALS['clicktrail_test_dispatches'][0]['attribution'];
			$this->assertStringNotContainsString( 'forged-', (string) wp_json_encode( $attribution ), 'Server payload.' );
			$this->assertArrayNotHasKey( 'consent', $attribution );
			$this->assertSame( 'google', $attribution['first_touch']['source'] );
			$this->assertSame( 'GCLID-1', $attribution['last_touch']['gclid'] );
			$this->assertSame( 'GCLID-1', $attribution['gclid'] );
			$this->assertSame( 'visitor-1', $attribution['visitor_id'] );
		}

		public function test_stored_values_survive_the_slash_round_trip_of_core_metadata(): void {
			$_COOKIE['attribution'] = wp_json_encode( array( 'lt_landing_page' => '/p?q=a\\b' ) );

			( new Edd() )->save_order_attribution( self::ORDER_ID, array() );

			$this->assertSame( '/p?q=a\\b', $this->meta()['_clicutcl_lt_landing_page'] );
		}

		public function test_denied_consent_keeps_the_snapshot_but_drops_attribution(): void {
			require_once dirname( __DIR__ ) . '/helpers/consent-mode-settings-stub.php';
			$GLOBALS['clicktrail_test_consent_mode_enabled'] = true;
			$GLOBALS['clicktrail_test_consent_required']     = true;
			$_COOKIE['production_consent']                   = 'denied';

			( new Edd() )->save_order_attribution( self::ORDER_ID, array() );

			$this->assertSame( array( Edd::CONSENT_META_KEY ), array_keys( $this->meta() ) );
			$this->assertFalse( json_decode( $this->meta()[ Edd::CONSENT_META_KEY ], true )['marketing'] );
		}

		public function test_cron_and_admin_page_requests_write_nothing(): void {
			$GLOBALS['clicktrail_test_doing_cron'] = true;
			( new Edd() )->save_order_attribution( self::ORDER_ID, array() );
			$this->assertSame( array(), $this->meta(), 'Renewals created by cron carry no visitor.' );

			$GLOBALS['clicktrail_test_doing_cron'] = false;
			$GLOBALS['clicktrail_test_is_admin']   = true;
			( new Edd() )->save_order_attribution( self::ORDER_ID, array() );
			$this->assertSame( array(), $this->meta(), 'An admin screen request is not the buyer.' );
		}

		public function test_admin_ajax_checkout_is_a_customer_request(): void {
			$GLOBALS['clicktrail_test_is_admin']   = true;
			$GLOBALS['clicktrail_test_doing_ajax'] = true;

			( new Edd() )->save_order_attribution( self::ORDER_ID, array() );

			$this->assertSame( 'GCLID-1', $this->meta()['_clicutcl_gclid'], 'EDD processes checkout through admin-ajax.php.' );
		}

		public function test_receipt_pushes_one_purchase_with_stable_event_id_and_saved_attribution(): void {
			( new Edd() )->save_order_attribution( self::ORDER_ID, array() );
			$_COOKIE['attribution'] = '';

			$output = $this->receipt();
			$push   = $this->decode_push( $output );

			$this->assertSame( 'purchase', $push['event'] );
			$this->assertSame( 'purchase_edd_4815', $push['event_id'] );
			$this->assertSame( 'EDD-4815', $push['ecommerce']['transaction_id'] );
			$this->assertEquals( 113.0, $push['ecommerce']['value'] );
			$this->assertSame( 'EUR', $push['ecommerce']['currency'] );
			$this->assertSame( 'SPRING10', $push['ecommerce']['discount_codes'][0] );
			$this->assertSame( 21, $push['ecommerce']['items'][0]['item_id'] );
			$this->assertEquals( 50.0, $push['ecommerce']['items'][0]['price'] );
			$this->assertSame( 2, $push['ecommerce']['items'][0]['quantity'] );
			$this->assertSame( 'GCLID-1', $push['gclid'], 'Saved order attribution, not the viewer cookie, is flattened into the push.' );
			$this->assertSame( 'newsletter', $push['lt_source'] );

			$this->assertCount( 1, $GLOBALS['clicktrail_test_dispatches'] );
			$dispatch = $GLOBALS['clicktrail_test_dispatches'][0];
			$this->assertSame( 'purchase', $dispatch['event_name'] );
			$this->assertSame( 'purchase_edd_4815', $dispatch['event_id'] );
			$this->assertSame( 4815, $dispatch['order_id'] );
			$this->assertSame( 'EDD-4815', $dispatch['transaction_id'] );
			$this->assertSame( 'google', $dispatch['attribution']['first_touch']['source'] );
			$this->assertSame( 'newsletter', $dispatch['attribution']['last_touch']['source'] );
			$this->assertTrue( $dispatch['consent']['marketing'], 'The checkout consent snapshot travels with the event.' );
			$this->assertSame( 'yes', $this->meta()[ Edd::SENT_META_KEY ] );
			$this->assertArrayNotHasKey( self::LOCK_KEY, $GLOBALS['clicktrail_test_options'], 'Lock released after the marker is saved.' );
		}

		public function test_reloading_the_receipt_does_not_fire_a_second_event(): void {
			( new Edd() )->save_order_attribution( self::ORDER_ID, array() );

			$first  = $this->receipt();
			$second = $this->receipt();

			$this->assertSame( 1, self::purchase_pushes( $first ) );
			$this->assertSame( 0, self::purchase_pushes( $second ) );
			$this->assertCount( 1, $GLOBALS['clicktrail_test_dispatches'] );
		}

		public function test_withdrawn_marketing_consent_blocks_the_receipt_purchase(): void {
			require_once dirname( __DIR__ ) . '/helpers/consent-mode-settings-stub.php';
			$GLOBALS['clicktrail_test_consent_mode_enabled'] = true;
			$GLOBALS['clicktrail_test_consent_required']     = true;
			$_COOKIE['production_consent']                   = 'denied';

			$this->assertSame( '', $this->receipt() );
			$this->assertSame( array(), $GLOBALS['clicktrail_test_dispatches'] );
			$this->assertArrayNotHasKey( Edd::SENT_META_KEY, $this->meta(), 'A blocked view must not burn the one-shot marker.' );
			$this->assertSame( array(), $GLOBALS['clicktrail_test_options'], 'No lock is taken without consent.' );
		}

		public function test_unpaid_and_refund_orders_do_not_fire(): void {
			$pending         = new EddTest_Order();
			$pending->status = 'pending';
			$this->assertSame( 0, self::purchase_pushes( $this->receipt( $pending ) ) );

			$refunded         = new EddTest_Order();
			$refunded->status = 'refunded';
			$this->assertSame( 0, self::purchase_pushes( $this->receipt( $refunded ) ) );

			$refund_row       = new EddTest_Order();
			$refund_row->type = 'refund';
			$this->assertSame( '', $this->receipt( $refund_row ) );

			$this->assertSame( array(), $GLOBALS['clicktrail_test_dispatches'] );
			$this->assertArrayNotHasKey( Edd::SENT_META_KEY, $this->meta() );
		}

		public function test_a_pending_order_fires_once_after_it_completes(): void {
			$order         = new EddTest_Order();
			$order->status = 'pending';
			$this->assertSame( 0, self::purchase_pushes( $this->receipt( $order ) ) );

			$order->status = 'complete';
			$this->assertSame( 1, self::purchase_pushes( $this->receipt( $order ) ) );
			$this->assertCount( 1, $GLOBALS['clicktrail_test_dispatches'] );
		}

		public function test_racing_receipt_loads_dispatch_once(): void {
			$reentered = false;
			$GLOBALS['clicktrail_test_filters']['clicutcl_edd_purchase_payload'] = function ( $payload ) use ( &$reentered ) {
				if ( ! $reentered ) {
					$reentered = true;
					$this->assertSame( 0, self::purchase_pushes( $this->receipt() ), 'The rival request loses the lock.' );
				}
				return $payload;
			};

			$output = $this->receipt();

			$this->assertSame( 1, self::purchase_pushes( $output ) );
			$this->assertCount( 1, $GLOBALS['clicktrail_test_dispatches'] );
			$this->assertSame( 'yes', $this->meta()[ Edd::SENT_META_KEY ] );
		}

		/**
		 * @return array<string,array{string,string}>
		 */
		public static function botUserAgentProvider(): array {
			require_once dirname( __DIR__ ) . '/helpers/thank-you-user-agents.php';
			return ClickTrail_Test_User_Agents::bots();
		}

		/**
		 * @dataProvider botUserAgentProvider
		 */
		public function test_bot_receipt_load_emits_nothing_and_the_buyer_load_still_counts( string $token, string $user_agent ): void {
			( new Edd() )->save_order_attribution( self::ORDER_ID, array() );
			$before = $this->meta();

			$_SERVER['HTTP_USER_AGENT'] = $user_agent;
			try {
				$this->assertSame( '', $this->receipt(), $token . ': no dataLayer script.' );
			} finally {
				unset( $_SERVER['HTTP_USER_AGENT'] );
			}
			$this->assertSame( array(), $GLOBALS['clicktrail_test_dispatches'], 'No server dispatch.' );
			$this->assertSame( array(), $GLOBALS['clicktrail_test_options'], 'No lock taken.' );
			$this->assertSame( $before, $this->meta(), 'No sent marker written.' );

			$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 Instagram 307.0.0.34.111 (iPhone15,2; iOS 17_1; en_US; en; scale=3.00; 1179x2556; 532277011)';
			try {
				$output = $this->receipt();
			} finally {
				unset( $_SERVER['HTTP_USER_AGENT'] );
			}
			$this->assertSame( 1, self::purchase_pushes( $output ), 'The buyer (in-app browser) still gets the purchase.' );
			$this->assertCount( 1, $GLOBALS['clicktrail_test_dispatches'] );
			$this->assertSame( 'yes', $this->meta()[ Edd::SENT_META_KEY ] );
		}

		public function test_preexisting_marker_returns_before_taking_a_lock(): void {
			$GLOBALS['clicktrail_test_edd_meta'][ self::ORDER_ID ][ Edd::SENT_META_KEY ] = 'yes';

			$this->assertSame( 0, self::purchase_pushes( $this->receipt() ) );
			$this->assertSame( array(), $GLOBALS['clicktrail_test_options'], 'The marker is checked before any lock is taken.' );
			$this->assertSame( array(), $GLOBALS['clicktrail_test_dispatches'] );
		}

		public function test_an_order_older_than_the_retention_window_emits_nothing(): void {
			$old = new EddTest_Order( 91 * DAY_IN_SECONDS );

			$this->assertSame( 0, self::purchase_pushes( $this->receipt( $old ) ), 'Retention already expired this order; its receipt must not count it again.' );
			$this->assertSame( array(), $GLOBALS['clicktrail_test_dispatches'] );
			$this->assertSame( array(), $GLOBALS['clicktrail_test_options'], 'No lock is taken.' );
			$this->assertArrayNotHasKey( Edd::SENT_META_KEY, $this->meta() );

			$inside = new EddTest_Order( 89 * DAY_IN_SECONDS );
			$this->assertSame( 1, self::purchase_pushes( $this->receipt( $inside ) ), 'An order still inside the window is unaffected.' );
		}

		public function test_an_old_order_completed_just_now_still_pushes(): void {
			$order                 = new EddTest_Order( 100 * DAY_IN_SECONDS );
			$order->date_completed = gmdate( 'Y-m-d H:i:s' );
			$this->assertSame( 1, self::purchase_pushes( $this->receipt( $order ) ) );
		}

		public function test_an_order_created_and_completed_long_ago_emits_nothing(): void {
			$order                 = new EddTest_Order( 200 * DAY_IN_SECONDS );
			$order->date_completed = gmdate( 'Y-m-d H:i:s', time() - 100 * DAY_IN_SECONDS );
			$this->assertSame( 0, self::purchase_pushes( $this->receipt( $order ) ) );
		}

		public function test_an_unreadable_creation_date_emits_nothing(): void {
			$order               = new EddTest_Order();
			$order->date_created = '';

			$this->assertSame( 0, self::purchase_pushes( $this->receipt( $order ) ) );
			$this->assertSame( array(), $GLOBALS['clicktrail_test_dispatches'] );
		}

		public function test_revisiting_the_receipt_after_retention_and_erase_does_not_push_again(): void {
			( new Edd() )->save_order_attribution( self::ORDER_ID, array() );
			$this->assertSame( 1, self::purchase_pushes( $this->receipt() ) );
			$this->assertCount( 1, $GLOBALS['clicktrail_test_dispatches'] );

			// Subject erase and the Diagnostics purge remove the consent snapshot and attribution, not the marker.
			$GLOBALS['clicktrail_test_edd_orders'] = array(
				(object) array(
					'id'           => self::ORDER_ID,
					'email'        => 'buyer@example.com',
					'date_created' => gmdate( 'Y-m-d H:i:s', time() - 3600 ),
				),
			);
			$erase = ( new Edd_Order_Privacy() )->erase_order_data( 'buyer@example.com' );
			( new Edd_Order_Privacy() )->purge_all_order_metadata();

			$this->assertTrue( $erase['items_removed'] );
			$this->assertSame( array( Edd::SENT_META_KEY => 'yes' ), $this->meta(), 'Only the personal-data-free marker is left.' );
			$this->assertSame( 0, self::purchase_pushes( $this->receipt() ), 'A later receipt visit must not push the purchase again.' );
			$this->assertCount( 1, $GLOBALS['clicktrail_test_dispatches'], 'And must not dispatch a second server copy.' );
		}

		public function test_marker_written_between_the_first_check_and_the_lock_claim_wins(): void {
			// Request A finished and released its lock after B's first marker read but before B's claim.
			$edd = new class() extends Edd {
				public int $checks = 0;

				protected function is_purchase_sent( int $order_id ): bool {
					++$this->checks;
					return $this->checks > 1;
				}
			};

			ob_start();
			try {
				$edd->push_purchase_event( new EddTest_Order(), array() );
				$this->assertSame( 0, self::purchase_pushes( (string) ob_get_contents() ) );
			} finally {
				ob_end_clean();
			}

			$this->assertSame( 2, $edd->checks );
			$this->assertSame( array(), $GLOBALS['clicktrail_test_dispatches'] );
			$this->assertArrayNotHasKey( self::LOCK_KEY, $GLOBALS['clicktrail_test_options'], 'The lock is released on the early return.' );
		}

		/**
		 * This request read the order meta, then another request saved the purchase marker.
		 *
		 * @param string $marker Marker the other request saved.
		 */
		private function given_a_request_copy_older_than_the_marker( string $marker ): void {
			$GLOBALS['clicktrail_test_cache']['edd_order_meta'][ self::ORDER_ID ] = $this->meta();
			$GLOBALS['clicktrail_test_edd_meta'][ self::ORDER_ID ][ Edd::SENT_META_KEY ] = $marker;
		}

		public function test_receipt_reads_the_marker_from_storage_after_the_claim(): void {
			$this->given_a_request_copy_older_than_the_marker( 'yes' );

			$output = $this->receipt();

			$this->assertSame( 0, self::purchase_pushes( $output ), 'No second dataLayer purchase.' );
			$this->assertSame( array(), $GLOBALS['clicktrail_test_dispatches'], 'No second server dispatch.' );
			$this->assertSame( 'yes', $this->marker() );
			$this->assertArrayNotHasKey( self::LOCK_KEY, $GLOBALS['clicktrail_test_options'], 'The lock is released on the early return.' );
		}

		public function test_paid_mode_receipt_reads_the_marker_from_storage_after_the_claim(): void {
			self::paid_mode();
			$this->given_a_request_copy_older_than_the_marker( 'yes' );

			$output = $this->receipt();

			$this->assertSame( 0, self::purchase_pushes( $output ), 'No second dataLayer purchase.' );
			$this->assertSame( array(), $GLOBALS['clicktrail_test_dispatches'], 'No second server dispatch.' );
			$this->assertSame( 'yes', $this->marker() );
		}

		public function test_status_hook_reads_the_marker_from_storage_after_the_claim(): void {
			self::paid_mode();
			self::stored_order();
			$this->given_a_request_copy_older_than_the_marker( 'server' );

			( new Edd() )->on_status_change( self::ORDER_ID, 'complete', 'pending' );

			$this->assertSame( array(), $GLOBALS['clicktrail_test_dispatches'], 'No second server purchase.' );
			$this->assertSame( 'server', $this->marker() );
			$this->assertArrayNotHasKey( self::LOCK_KEY, $GLOBALS['clicktrail_test_options'] );
		}

		public function test_lock_held_by_another_request_skips_without_marking(): void {
			$rival = 'other-request|' . time();
			$GLOBALS['clicktrail_test_options'][ self::LOCK_KEY ] = $rival;

			$this->assertSame( 0, self::purchase_pushes( $this->receipt() ) );

			$this->assertSame( array(), $GLOBALS['clicktrail_test_dispatches'] );
			$this->assertArrayNotHasKey( Edd::SENT_META_KEY, $this->meta() );
			$this->assertSame( $rival, $GLOBALS['clicktrail_test_options'][ self::LOCK_KEY ] );
		}

		public function test_failed_dispatch_stays_retryable_and_releases_the_lock(): void {
			$GLOBALS['clicktrail_test_dispatch_fails'] = true;

			$this->receipt();

			$this->assertCount( 1, $GLOBALS['clicktrail_test_dispatches'] );
			$this->assertArrayNotHasKey( Edd::SENT_META_KEY, $this->meta() );
			$this->assertArrayNotHasKey( self::LOCK_KEY, $GLOBALS['clicktrail_test_options'] );
		}

		public function test_legacy_terminal_rejection_leaves_the_marker_open_so_each_reload_pushes_again(): void {
			// Spec 014 FR-006 keeps `thankyou` mode as in 1.13.0, and spec 031 leaves this reprint there:
			// a terminal rejection (what Dispatcher::dispatch() returns for a 400) is neither queued nor skipped.
			$rejected       = \CLICUTCL\Server_Side\Adapter_Result::from_http( 400, '' );
			$rejected->meta = array( 'queued' => false );
			$this->assertFalse( $rejected->retryable );
			$GLOBALS['clicktrail_test_dispatch_result'] = $rejected;

			$output = $this->receipt() . $this->receipt();

			$this->assertSame( 2, self::purchase_pushes( $output ), 'Each reload pushes the purchase again.' );
			$this->assertCount( 2, $GLOBALS['clicktrail_test_dispatches'], 'Each reload re-sends a payload the collector rejected.' );
			$this->assertSame( '', $this->marker() );
		}

		public function test_payload_filter_can_adjust_the_dispatch(): void {
			$GLOBALS['clicktrail_test_filters']['clicutcl_edd_purchase_payload'] = static function ( $payload ) {
				$payload['value'] = 1.5;
				return $payload;
			};

			$this->receipt();

			$this->assertSame( 1.5, $GLOBALS['clicktrail_test_dispatches'][0]['value'] );
		}

		/*
		 * Conversion semantics (spec 014): `purchase_trigger = paid` and the receipt step event.
		 */

		private static function paid_mode( array $extra = array() ): void {
			\CLICUTCL\Core\Storage\Option_Cache::set( 'clicutcl_attribution_settings', array_merge( array( 'purchase_trigger' => 'paid' ), $extra ) );
		}

		/**
		 * Register an order for edd_get_order() and return it.
		 *
		 * @param string $status Order status.
		 * @param int    $age    Seconds since creation.
		 * @return EddTest_Order
		 */
		private static function stored_order( string $status = 'complete', int $age = 3600 ): EddTest_Order {
			$order         = new EddTest_Order( $age );
			$order->status = $status;
			$GLOBALS['clicktrail_test_edd_order_by_id'][ self::ORDER_ID ] = $order;
			return $order;
		}

		private function marker(): string {
			return (string) ( $this->meta()[ Edd::SENT_META_KEY ] ?? '' );
		}

		public function test_receipt_pushes_the_step_event_for_any_status(): void {
			$pending         = new EddTest_Order();
			$pending->status = 'pending';

			$output = $this->receipt( $pending );

			$this->assertSame( 1, substr_count( $output, '"event":"ct_thank_you_view"' ) );
			$this->assertStringContainsString( '"thank_you":{"context":"order_confirmation","order_status":"pending","payment_state":"unpaid","transaction_id":"EDD-4815"}', $output );
			$this->assertStringContainsString( 'ct_thankyou_view_edd_4815', $output );
			$this->assertSame( 0, self::purchase_pushes( $output ) );

			$complete = $this->receipt();
			$this->assertStringContainsString( '"order_status":"complete","payment_state":"paid"', $complete );
			$this->assertSame( 1, self::purchase_pushes( $complete ), 'Legacy mode: receipt purchase unchanged.' );
		}

		public function test_legacy_mode_status_change_dispatches_nothing(): void {
			self::stored_order();

			( new Edd() )->on_status_change( self::ORDER_ID, 'complete', 'pending' );

			$this->assertSame( array(), $GLOBALS['clicktrail_test_dispatches'] );
			$this->assertSame( '', $this->marker() );
		}

		public function test_pending_then_complete_counts_once_per_channel(): void {
			self::paid_mode();
			( new Edd() )->save_order_attribution( self::ORDER_ID, array() );
			$order = self::stored_order( 'pending' );

			$this->assertSame( 0, self::purchase_pushes( $this->receipt( $order ) ), 'Off-site gateway: receipt while pending.' );
			$this->assertSame( array(), $GLOBALS['clicktrail_test_dispatches'] );

			$order->status = 'complete';
			( new Edd() )->on_status_change( self::ORDER_ID, 'complete', 'pending' );
			( new Edd() )->on_status_change( self::ORDER_ID, 'complete', 'publish' );

			$this->assertCount( 1, $GLOBALS['clicktrail_test_dispatches'] );
			$this->assertSame( 'purchase_edd_4815', $GLOBALS['clicktrail_test_dispatches'][0]['event_id'] );
			$this->assertTrue( $GLOBALS['clicktrail_test_dispatches'][0]['consent']['marketing'] );
			$this->assertSame( 'server', $this->marker() );

			$output = $this->receipt( $order );
			$this->assertSame( 1, self::purchase_pushes( $output ), 'The returning buyer gets the browser purchase once.' );
			$this->assertSame( 'purchase_edd_4815', $this->decode_push( $output )['event_id'] );
			$this->assertCount( 1, $GLOBALS['clicktrail_test_dispatches'], 'No second server dispatch.' );
			$this->assertSame( 'yes', $this->marker() );

			$this->assertSame( 0, self::purchase_pushes( $this->receipt( $order ) ) );
		}

		public function test_paid_mode_receipt_of_a_completed_order_sends_both_copies_under_its_own_lock(): void {
			self::paid_mode();

			$output = $this->receipt();

			$this->assertSame( 1, self::purchase_pushes( $output ) );
			$this->assertCount( 1, $GLOBALS['clicktrail_test_dispatches'] );
			$this->assertSame( 'yes', $this->marker() );
			$this->assertArrayNotHasKey( self::LOCK_KEY, $GLOBALS['clicktrail_test_options'] );
		}

		public function test_status_change_racing_the_receipt_dispatches_once(): void {
			self::paid_mode();
			self::stored_order();
			$GLOBALS['clicktrail_test_filters']['clicutcl_edd_purchase_payload'] = static function ( $payload ) {
				static $reentered = false;
				if ( ! $reentered ) {
					$reentered = true;
					( new Edd() )->on_status_change( 4815, 'complete', 'pending' );
				}
				return $payload;
			};

			$this->assertSame( 1, self::purchase_pushes( $this->receipt() ) );
			$this->assertCount( 1, $GLOBALS['clicktrail_test_dispatches'] );
			$this->assertSame( 'yes', $this->marker() );
		}

		/**
		 * @return array<string,array{string,string,string}>
		 */
		public static function nonPurchaseProvider(): array {
			return array(
				'refunded'               => array( 'sale', 'refunded', 'refunded' ),
				'failed'                 => array( 'sale', 'failed', 'failed' ),
				'pending'                => array( 'sale', 'pending', 'pending' ),
				'recurring renewal'      => array( 'sale', 'edd_subscription', 'edd_subscription' ),
				'refund row'             => array( 'refund', 'complete', 'complete' ),
				'hook says complete only' => array( 'sale', 'pending', 'complete' ),
			);
		}

		/**
		 * @dataProvider nonPurchaseProvider
		 */
		public function test_paid_mode_never_dispatches_a_non_sale_or_unpaid_order( string $type, string $status, string $hook_status ): void {
			self::paid_mode();
			$order       = self::stored_order( $status );
			$order->type = $type;

			( new Edd() )->on_status_change( self::ORDER_ID, $hook_status, 'pending' );

			$this->assertSame( array(), $GLOBALS['clicktrail_test_dispatches'] );
			$this->assertSame( '', $this->marker() );
		}

		public function test_server_refuses_an_order_created_before_the_retention_window(): void {
			self::paid_mode();
			self::stored_order( 'complete', 200 * DAY_IN_SECONDS );

			( new Edd() )->on_status_change( self::ORDER_ID, 'complete', 'pending' );

			$this->assertSame( array(), $GLOBALS['clicktrail_test_dispatches'] );
		}

		public function test_administrator_cookie_never_decides_the_buyers_consent(): void {
			self::paid_mode( array( 'require_consent' => 1 ) );
			self::stored_order();
			$GLOBALS['clicktrail_test_is_admin'] = true;
			$GLOBALS['clicktrail_test_edd_meta'][ self::ORDER_ID ][ Edd::CONSENT_META_KEY ] = wp_json_encode( \CLICUTCL\Consent\Snapshot_V1::capture( array( 'marketing' => true ), true ) );
			$_COOKIE['ct_consent_state'] = wp_json_encode( array( 'marketing' => false ) );

			( new Edd() )->on_status_change( self::ORDER_ID, 'complete', 'pending' );

			$this->assertCount( 1, $GLOBALS['clicktrail_test_dispatches'], 'Granted snapshot wins over the denied admin cookie.' );
			$this->assertTrue( $GLOBALS['clicktrail_test_dispatches'][0]['consent']['marketing'] );
			$this->assertArrayNotHasKey( 'user_agent', $GLOBALS['clicktrail_test_identity_input'], "The administrator's user agent is not the buyer's." );
			$this->assertSame( 'server', $this->marker() );
		}

		public function test_denied_snapshot_wins_over_a_granted_administrator_cookie(): void {
			self::paid_mode( array( 'require_consent' => 1 ) );
			self::stored_order();
			$GLOBALS['clicktrail_test_is_admin'] = true;
			$GLOBALS['clicktrail_test_edd_meta'][ self::ORDER_ID ][ Edd::CONSENT_META_KEY ] = wp_json_encode( \CLICUTCL\Consent\Snapshot_V1::capture( array( 'marketing' => false ), true ) );

			( new Edd() )->on_status_change( self::ORDER_ID, 'complete', 'pending' );

			$this->assertSame( array(), $GLOBALS['clicktrail_test_dispatches'] );
			$this->assertSame( '', $this->marker() );
		}

		/**
		 * The cookie the consent bridge writes when no answer arrived within its timeout
		 * (`startTimeoutFallback()` in assets/js/clicutcl-consent-bridge.js).
		 */
		private const TIMEOUT_COOKIE = '{"marketing":false,"analytics":false,"updatedAt":1767225600000,"source":"timeout-fallback-denied"}';

		/**
		 * Requests that EDD checks out through, but that can also be a staff member's.
		 *
		 * @return array<string,array{string}>
		 */
		public static function requestsStaffCanMake(): array {
			return array(
				'admin-ajax' => array( 'admin-ajax' ),
				'REST'       => array( 'REST' ),
			);
		}

		/**
		 * @dataProvider requestsStaffCanMake
		 */
		public function test_a_denial_stored_at_checkout_beats_a_staff_members_granted_cookie( string $request ): void {
			self::paid_mode( array( 'require_consent' => 1 ) );
			self::stored_order();
			$staff_cookie                = $_COOKIE['ct_consent_state'];
			$_COOKIE['ct_consent_state'] = self::TIMEOUT_COOKIE;
			( new Edd() )->save_order_attribution( self::ORDER_ID, array() );
			$_COOKIE['ct_consent_state'] = $staff_cookie;

			$GLOBALS['clicktrail_test_is_admin']   = 'admin-ajax' === $request;
			$GLOBALS['clicktrail_test_doing_ajax'] = 'admin-ajax' === $request;
			if ( 'REST' === $request ) {
				define( 'REST_REQUEST', true );
			}
			$this->assertTrue( \CLICUTCL\Server_Side\Consent::marketing_allowed(), 'The request carries a granted cookie.' );

			( new Edd() )->on_status_change( self::ORDER_ID, 'complete', 'pending' );

			$this->assertSame( array(), $GLOBALS['clicktrail_test_dispatches'] );
			$this->assertSame( '', $this->marker() );
		}

		/**
		 * Order consent meta that holds no current decision of the buyer, per request staff can make.
		 *
		 * @return array<string,array{string,string}>
		 */
		public static function ordersWithoutUsableConsent(): array {
			$now     = time();
			$granted = \CLICUTCL\Consent\Snapshot_V1::capture( array( 'marketing' => true ), true, $now - 120 );
			$denied  = \CLICUTCL\Consent\Snapshot_V1::capture( array( 'marketing' => false ), true, $now - 120 );
			$stored  = array(
				'none (import, REST ability, erased)' => '',
				'malformed'                           => '{not json',
				'not answered at checkout'            => (string) wp_json_encode( \CLICUTCL\Consent\Snapshot_V1::capture( array(), true ) ),
				'expired grant'                       => (string) wp_json_encode( array_merge( $granted, array( 'expires_at' => $now - 60 ) ) ),
				'expired denial'                      => (string) wp_json_encode( array_merge( $denied, array( 'expires_at' => $now - 60 ) ) ),
			);
			$rows    = array();
			foreach ( array( 'admin-ajax', 'REST' ) as $request ) {
				foreach ( $stored as $name => $snapshot ) {
					$rows[ "$request, $name" ] = array( $request, $snapshot );
				}
			}
			return $rows;
		}

		/**
		 * @dataProvider ordersWithoutUsableConsent
		 */
		public function test_an_order_without_usable_consent_does_not_follow_a_staff_members_cookie( string $request, string $snapshot ): void {
			self::paid_mode( array( 'require_consent' => 1 ) );
			$order = self::stored_order();
			if ( '' !== $snapshot ) {
				$GLOBALS['clicktrail_test_edd_meta'][ self::ORDER_ID ][ Edd::CONSENT_META_KEY ] = $snapshot;
			}
			$GLOBALS['clicktrail_test_is_admin']   = 'admin-ajax' === $request;
			$GLOBALS['clicktrail_test_doing_ajax'] = 'admin-ajax' === $request;
			if ( 'REST' === $request ) {
				define( 'REST_REQUEST', true );
			}

			( new Edd() )->on_status_change( self::ORDER_ID, 'complete', 'pending' );

			$this->assertSame( array(), $GLOBALS['clicktrail_test_dispatches'] );
			$this->assertSame( '', $this->marker(), 'The server channel stays open for the receipt.' );

			if ( 'REST' === $request ) {
				return;
			}

			// The buyer opens the receipt with their own granted cookie.
			$GLOBALS['clicktrail_test_is_admin']   = false;
			$GLOBALS['clicktrail_test_doing_ajax'] = false;

			$this->assertSame( 1, self::purchase_pushes( $this->receipt( $order ) ) );
			$this->assertCount( 1, $GLOBALS['clicktrail_test_dispatches'] );
			$this->assertSame( 'yes', $this->marker() );
		}

		public function test_an_order_without_a_snapshot_is_still_sent_when_consent_is_not_required(): void {
			self::paid_mode();
			self::stored_order();
			$GLOBALS['clicktrail_test_is_admin']   = true;
			$GLOBALS['clicktrail_test_doing_ajax'] = true;

			( new Edd() )->on_status_change( self::ORDER_ID, 'complete', 'pending' );

			$this->assertCount( 1, $GLOBALS['clicktrail_test_dispatches'] );
		}

		/**
		 * PayPal builds the order in one admin-ajax request and completes it in the next.
		 */
		public function test_a_checkout_completed_by_a_second_ajax_request_is_sent(): void {
			self::paid_mode( array( 'require_consent' => 1 ) );
			self::stored_order();
			$GLOBALS['clicktrail_test_is_admin']   = true;
			$GLOBALS['clicktrail_test_doing_ajax'] = true;

			( new Edd() )->save_order_attribution( self::ORDER_ID, array() );
			( new Edd() )->on_status_change( self::ORDER_ID, 'complete', 'pending' );

			$this->assertCount( 1, $GLOBALS['clicktrail_test_dispatches'] );
			$this->assertSame( 'server', $this->marker() );
		}

		/**
		 * Mark the current request as one that EDD checks out through and staff also make.
		 */
		private static function enter_request( string $request ): void {
			$GLOBALS['clicktrail_test_is_admin']   = 'admin-ajax' === $request;
			$GLOBALS['clicktrail_test_doing_ajax'] = 'admin-ajax' === $request;
			if ( 'REST' === $request ) {
				define( 'REST_REQUEST', true );
			}
			$_SERVER['HTTP_USER_AGENT'] = 'RequestBrowser/1.0';
		}

		/**
		 * EDD stores the requester's address on an order inserted without one, so the address on an order that
		 * no checkout built can be the staff member's.
		 *
		 * @dataProvider requestsStaffCanMake
		 */
		public function test_a_staff_request_sends_no_address_or_browser_for_an_order_no_checkout_built( string $request ): void {
			self::enter_request( $request );
			$cookies = $_COOKIE;

			foreach ( array( $cookies, array() ) as $_COOKIE ) {
				self::paid_mode();
				self::stored_order();
				$GLOBALS['clicktrail_test_edd_meta']   = array();
				$GLOBALS['clicktrail_test_dispatches'] = array();

				( new Edd() )->on_status_change( self::ORDER_ID, 'complete', 'pending' );

				$this->assertCount( 1, $GLOBALS['clicktrail_test_dispatches'], 'Consent is not required: the purchase is sent.' );
				$this->assertSame( 'buyer@example.com', $GLOBALS['clicktrail_test_identity_input']['email'] );
				$this->assertArrayNotHasKey( 'ip', $GLOBALS['clicktrail_test_identity_input'] );
				$this->assertArrayNotHasKey( 'user_agent', $GLOBALS['clicktrail_test_identity_input'] );
			}
		}

		/**
		 * @dataProvider requestsStaffCanMake
		 */
		public function test_a_staff_request_keeps_the_address_a_checkout_stored_but_not_the_browser( string $request ): void {
			self::paid_mode( array( 'require_consent' => 1 ) );
			self::stored_order();
			( new Edd() )->save_order_attribution( self::ORDER_ID, array() );
			$GLOBALS['clicktrail_test_edd_purchase_session'] = array( 'purchase_key' => 'another-order' );
			self::enter_request( $request );

			( new Edd() )->on_status_change( self::ORDER_ID, 'complete', 'pending' );

			$this->assertCount( 1, $GLOBALS['clicktrail_test_dispatches'] );
			$this->assertSame( '203.0.113.9', $GLOBALS['clicktrail_test_identity_input']['ip'] );
			$this->assertArrayNotHasKey( 'user_agent', $GLOBALS['clicktrail_test_identity_input'] );
		}

		/**
		 * @dataProvider requestsStaffCanMake
		 */
		public function test_a_checkout_request_that_built_the_order_keeps_the_buyers_identity( string $request ): void {
			self::paid_mode( array( 'require_consent' => 1 ) );
			self::stored_order();
			self::enter_request( $request );
			$edd = new Edd();

			$edd->save_order_attribution( self::ORDER_ID, array() );
			$edd->on_status_change( self::ORDER_ID, 'complete', 'pending' );

			$this->assertCount( 1, $GLOBALS['clicktrail_test_dispatches'] );
			$this->assertSame( '203.0.113.9', $GLOBALS['clicktrail_test_identity_input']['ip'] );
			$this->assertSame( 'RequestBrowser/1.0', $GLOBALS['clicktrail_test_identity_input']['user_agent'] );
		}

		/**
		 * PayPal completes the order in a second request of the same browser, whose EDD session holds the key.
		 *
		 * @dataProvider requestsStaffCanMake
		 */
		public function test_a_second_checkout_request_with_the_buyers_edd_session_keeps_the_identity( string $request ): void {
			self::paid_mode( array( 'require_consent' => 1 ) );
			self::stored_order();
			( new Edd() )->save_order_attribution( self::ORDER_ID, array() );
			$GLOBALS['clicktrail_test_edd_purchase_session'] = array( 'purchase_key' => 'purchase-key-4815' );
			self::enter_request( $request );

			( new Edd() )->on_status_change( self::ORDER_ID, 'complete', 'pending' );

			$this->assertCount( 1, $GLOBALS['clicktrail_test_dispatches'] );
			$this->assertSame( '203.0.113.9', $GLOBALS['clicktrail_test_identity_input']['ip'] );
			$this->assertSame( 'RequestBrowser/1.0', $GLOBALS['clicktrail_test_identity_input']['user_agent'] );
		}

		public function test_the_front_end_receipt_keeps_the_stored_address_and_the_visitors_browser(): void {
			self::paid_mode();
			$_SERVER['HTTP_USER_AGENT'] = 'RequestBrowser/1.0';

			$this->receipt();

			$this->assertSame( '203.0.113.9', $GLOBALS['clicktrail_test_identity_input']['ip'] );
			$this->assertSame( 'RequestBrowser/1.0', $GLOBALS['clicktrail_test_identity_input']['user_agent'] );
		}

		/**
		 * @return array<string,array{string}>
		 */
		public static function receiptModes(): array {
			return array(
				'thankyou' => array( 'thankyou' ),
				'paid'     => array( 'paid' ),
			);
		}

		/**
		 * The stored denial can be the bridge's timeout, not a refusal, so the buyer's own receipt follows the
		 * live cookie.
		 *
		 * @dataProvider receiptModes
		 */
		public function test_a_buyer_who_answers_the_banner_after_checkout_is_counted_on_the_receipt( string $trigger ): void {
			self::paid_mode(
				array(
					'purchase_trigger' => $trigger,
					'require_consent'  => 1,
				)
			);
			$granted                     = $_COOKIE['ct_consent_state'];
			$_COOKIE['ct_consent_state'] = self::TIMEOUT_COOKIE;
			( new Edd() )->save_order_attribution( self::ORDER_ID, array() );
			$this->assertSame( 'denied', json_decode( $this->meta()[ Edd::CONSENT_META_KEY ], true )['decision'], 'The snapshot does not tell a timeout from a refusal.' );
			$_COOKIE['ct_consent_state'] = $granted;

			$output = $this->receipt();

			$this->assertCount( 1, $GLOBALS['clicktrail_test_dispatches'] );
			$this->assertSame( 1, self::purchase_pushes( $output ) );
			$this->assertSame( 'yes', $this->marker() );
		}

		/**
		 * Checkouts that EDD completes in the request that placed the order: policy, cookie, purchases sent.
		 *
		 * @return array<string,array{int,bool|null,int}>
		 */
		public static function checkoutRequests(): array {
			return array(
				'granted'                          => array( 1, true, 1 ),
				'denied'                           => array( 1, false, 0 ),
				'no answer yet'                    => array( 1, null, 0 ),
				'denied, but consent not required' => array( 0, false, 1 ),
				'no cookie, consent not required'  => array( 0, null, 1 ),
			);
		}

		/**
		 * @dataProvider checkoutRequests
		 */
		public function test_the_checkout_request_itself_follows_the_cookie_it_just_stored( int $required, ?bool $cookie, int $sent ): void {
			self::paid_mode( array( 'require_consent' => $required ) );
			self::stored_order();
			$GLOBALS['clicktrail_test_is_admin']   = true;
			$GLOBALS['clicktrail_test_doing_ajax'] = true;
			unset( $_COOKIE['ct_consent_state'] );
			if ( null !== $cookie ) {
				$_COOKIE['ct_consent_state'] = wp_json_encode( array( 'marketing' => $cookie, 'source' => 'cookiebot' ) );
			}

			( new Edd() )->save_order_attribution( self::ORDER_ID, array() );
			( new Edd() )->on_status_change( self::ORDER_ID, 'complete', 'pending' );

			$this->assertCount( $sent, $GLOBALS['clicktrail_test_dispatches'] );
		}

		public function test_a_buyer_who_had_not_answered_at_checkout_is_counted_after_granting(): void {
			self::paid_mode( array( 'require_consent' => 1 ) );
			$granted = $_COOKIE['ct_consent_state'];
			unset( $_COOKIE['ct_consent_state'] );
			( new Edd() )->save_order_attribution( self::ORDER_ID, array() );
			$_COOKIE['ct_consent_state'] = $granted;

			$this->receipt();

			$this->assertCount( 1, $GLOBALS['clicktrail_test_dispatches'], 'Without a cookie the checkout stores no denial.' );
		}

		public function test_missing_snapshot_with_consent_required_fails_closed(): void {
			self::paid_mode( array( 'require_consent' => 1 ) );
			self::stored_order();
			$GLOBALS['clicktrail_test_doing_cron'] = true;

			( new Edd() )->on_status_change( self::ORDER_ID, 'complete', 'pending' );

			$this->assertSame( array(), $GLOBALS['clicktrail_test_dispatches'] );
		}

		public function test_failed_server_dispatch_leaves_the_channel_open_for_the_receipt(): void {
			self::paid_mode();
			self::stored_order();
			$GLOBALS['clicktrail_test_dispatch_fails'] = true;
			( new Edd() )->on_status_change( self::ORDER_ID, 'complete', 'pending' );
			unset( $GLOBALS['clicktrail_test_dispatch_fails'] );
			$this->assertSame( '', $this->marker() );

			$this->assertSame( 1, self::purchase_pushes( $this->receipt() ) );
			$this->assertCount( 2, $GLOBALS['clicktrail_test_dispatches'] );
			$this->assertSame( 'yes', $this->marker() );
		}

		/**
		 * A receipt request with no consent cookie, in geo mode, from a location where consent is not required.
		 *
		 * @param bool $granted Marketing decision of the stored checkout snapshot.
		 */
		private function given_cookieless_geo_receipt( bool $granted ): void {
			require_once dirname( __DIR__ ) . '/helpers/consent-mode-settings-stub.php';
			$GLOBALS['clicktrail_test_consent_mode_enabled'] = true;
			$GLOBALS['clicktrail_test_consent_mode']         = 'geo';
			$GLOBALS['clicktrail_test_consent_required']     = false;
			$_COOKIE = array();
			$GLOBALS['clicktrail_test_edd_meta'][ self::ORDER_ID ][ Edd::CONSENT_META_KEY ] = wp_json_encode(
				\CLICUTCL\Consent\Snapshot_V1::capture(
					array(
						'marketing' => $granted,
						'analytics' => $granted,
					),
					true
				)
			);
		}

		/**
		 * Region-based consent, asked from a location where none is required.
		 */
		private static function outside_the_consent_region(): void {
			require_once dirname( __DIR__ ) . '/helpers/consent-mode-settings-stub.php';
			$GLOBALS['clicktrail_test_consent_mode_enabled'] = true;
			$GLOBALS['clicktrail_test_consent_mode']         = 'geo';
			$GLOBALS['clicktrail_test_consent_required']     = false;
		}

		/**
		 * @dataProvider ordersWithoutUsableConsent
		 */
		public function test_staff_outside_the_consent_region_cannot_send_an_order_without_usable_consent( string $request, string $snapshot ): void {
			self::paid_mode();
			self::outside_the_consent_region();
			$cookies = array( array( 'production_consent' => 'granted' ) );
			// Without a cookie the stored grant decides whatever its age, as on WooCommerce.
			if ( empty( json_decode( $snapshot, true )['marketing'] ) ) {
				$cookies[] = array();
			}

			foreach ( $cookies as $_COOKIE ) {
				self::stored_order();
				$GLOBALS['clicktrail_test_edd_meta'] = '' === $snapshot ? array() : array( self::ORDER_ID => array( Edd::CONSENT_META_KEY => $snapshot ) );
				if ( ! defined( 'REST_REQUEST' ) ) {
					self::enter_request( $request );
				}

				( new Edd() )->on_status_change( self::ORDER_ID, 'complete', 'pending' );

				$this->assertSame( array(), $GLOBALS['clicktrail_test_dispatches'] );
				$this->assertSame( '', $this->marker(), 'The server channel stays open for the receipt.' );
			}
		}

		/**
		 * @dataProvider requestsStaffCanMake
		 */
		public function test_a_checkout_outside_the_consent_region_is_sent( string $request ): void {
			self::paid_mode();
			self::outside_the_consent_region();
			self::stored_order();
			$_COOKIE = array();
			self::enter_request( $request );

			$edd = new Edd();
			$edd->save_order_attribution( self::ORDER_ID, array() );
			$edd->on_status_change( self::ORDER_ID, 'complete', 'pending' );

			$this->assertCount( 1, $GLOBALS['clicktrail_test_dispatches'] );
			$this->assertSame( 'server', $this->marker() );
		}

		/**
		 * EDD's receipt block previews a random completed order in the block editor, over REST.
		 *
		 * @dataProvider receiptModes
		 */
		public function test_a_block_editor_preview_leaves_the_orders_purchase_for_the_buyer( string $mode ): void {
			if ( 'paid' === $mode ) {
				self::paid_mode();
			}
			define( 'REST_REQUEST', true );

			$this->assertSame( '', $this->receipt( self::stored_order() ) );
			$this->assertSame( array(), $GLOBALS['clicktrail_test_dispatches'] );
			$this->assertSame( array(), $this->meta(), 'No marker: the buyer\'s own receipt still counts.' );
		}

		public function test_cookieless_receipt_in_geo_mode_follows_a_denied_snapshot(): void {
			$this->given_cookieless_geo_receipt( false );

			$output = $this->receipt();

			$this->assertSame( 1, self::purchase_pushes( $output ), 'The browser push follows the visitor\'s current consent.' );
			$this->assertSame( array(), $GLOBALS['clicktrail_test_dispatches'], 'The requester\'s geography does not override a denied snapshot.' );
			$this->assertSame( 'yes', $this->marker() );
		}

		public function test_cookieless_paid_mode_receipt_in_geo_mode_follows_a_denied_snapshot(): void {
			self::paid_mode();
			$this->given_cookieless_geo_receipt( false );

			$output = $this->receipt();

			$this->assertSame( 1, self::purchase_pushes( $output ) );
			$this->assertSame( array(), $GLOBALS['clicktrail_test_dispatches'], 'The requester\'s geography does not override a denied snapshot.' );
			$this->assertSame( 'browser', $this->marker(), 'A consent skip leaves the server channel open, as in the status hook.' );
		}

		public function test_cookieless_receipt_in_geo_mode_sends_with_a_granted_snapshot(): void {
			$this->given_cookieless_geo_receipt( true );
			$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0 Safari/537.36';

			try {
				$output = $this->receipt();
			} finally {
				unset( $_SERVER['HTTP_USER_AGENT'] );
			}

			$this->assertSame( 1, self::purchase_pushes( $output ) );
			$this->assertCount( 1, $GLOBALS['clicktrail_test_dispatches'] );
			$this->assertTrue( $GLOBALS['clicktrail_test_dispatches'][0]['consent']['marketing'] );
			$this->assertSame( 'legacy_unversioned', $GLOBALS['clicktrail_test_dispatches'][0]['consent']['basis'] );
			$this->assertArrayHasKey( 'user_agent', $GLOBALS['clicktrail_test_identity_input'], 'The receipt is the buyer\'s own page load.' );
			$this->assertSame( 'yes', $this->marker() );
		}

		public function test_registers_the_status_hook(): void {
			$source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/integrations/class-edd.php' );

			$this->assertStringContainsString( "add_action( 'edd_update_payment_status', array( \$this, 'on_status_change' ), 20, 3 );", $source );
		}
	}
}
