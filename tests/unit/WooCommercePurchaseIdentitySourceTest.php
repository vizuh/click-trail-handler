<?php
/**
 * Whose IP address and user agent a WooCommerce order event carries.
 *
 * WooCommerce stores the buyer's IP address and user agent on every checkout order before ClickTrail's
 * hooks run. An order without them (created in wp-admin, by the REST API or by an import) may borrow
 * them from the current request only when that request is the buyer's own.
 *
 * @package ClickTrail
 */

declare(strict_types=1);

namespace CLICUTCL\Server_Side {
	if ( ! class_exists( Dispatcher::class, false ) ) {
		/**
		 * Recording Dispatcher double; the real one needs the full server-side stack.
		 */
		class Dispatcher {
			public static function dispatch_commerce_event( $payload, $consent_authority = null ) {
				$GLOBALS['clicktrail_test_dispatches'][] = array(
					'payload'   => $payload,
					'authority' => $consent_authority,
				);
				return Adapter_Result::success( 200, 'sent' );
			}

			public static function record_failure( $code ) {
				$GLOBALS['clicktrail_test_failures'][] = $code;
			}

			public static function get_adapter_key() {
				return 'generic';
			}
		}
	}
}

namespace {
	use CLICUTCL\Integrations\WooCommerce;
	use PHPUnit\Framework\TestCase;

	/**
	 * Minimal WC_Order double whose stored customer IP address and user agent a test sets.
	 */
	final class ClickTrail_Identity_Source_Order {
		/** @var array<string,mixed> */
		public array $meta = array( '_clicutcl_lt_source' => 'google' );
		private int $id;
		private string $ip;
		private string $user_agent;

		public function __construct( int $id, string $ip = '', string $user_agent = '' ) {
			$this->id         = $id;
			$this->ip         = $ip;
			$this->user_agent = $user_agent;
		}

		public function get_id() {
			return $this->id;
		}

		public function get_meta( $key, $single = true ) {
			return $this->meta[ $key ] ?? '';
		}

		public function update_meta_data( $key, $value ): void {
			$this->meta[ (string) $key ] = $value;
		}

		public function save(): void {}

		public function get_meta_data(): array {
			$out = array();
			foreach ( $this->meta as $key => $value ) {
				$out[] = (object) array(
					'key'   => $key,
					'value' => $value,
				);
			}
			return $out;
		}

		public function get_order_number() {
			return (string) $this->id;
		}

		public function get_total() {
			return 80.0;
		}

		public function get_currency() {
			return 'EUR';
		}

		public function get_coupon_codes() {
			return array();
		}

		public function get_status() {
			return 'processing';
		}

		public function get_items() {
			return array();
		}

		public function get_billing_email() {
			return 'buyer@example.com';
		}

		public function get_billing_phone() {
			return '';
		}

		public function get_billing_country() {
			return 'PT';
		}

		public function get_customer_ip_address() {
			return $this->ip;
		}

		public function get_customer_user_agent() {
			return $this->user_agent;
		}
	}

	/**
	 * @runTestsInSeparateProcesses
	 * @preserveGlobalState disabled
	 */
	final class WooCommercePurchaseIdentitySourceTest extends TestCase {
		private const ORDER_ID   = 601;
		private const REQUEST_IP = '198.51.100.77';
		private const REQUEST_UA = 'RequesterBrowser/1.0';
		private const STORED_IP  = '203.0.113.7';
		private const STORED_UA  = 'BuyerBrowser/1.0';

		protected function setUp(): void {
			$includes = dirname( __DIR__, 2 ) . '/includes/';
			if ( ! defined( 'CLICUTCL_DIR' ) ) {
				define( 'CLICUTCL_DIR', dirname( __DIR__, 2 ) . '/' );
			}
			require_once dirname( __DIR__ ) . '/helpers/consent-mode-settings-stub.php';
			foreach ( array(
				'server-side/class-adapter-result.php',
				'Consent/class-decision-v1.php',
				'Consent/class-resolver-v1.php',
				'Consent/class-snapshot-v1.php',
				'server-side/class-consent.php',
				'Core/class-attribution-provider.php',
				'privacy/class-woo-order-privacy.php',
				'Core/Storage/class-option-cache.php',
				'support/class-feature-registry.php',
				'tracking/class-settings.php',
				'tracking/class-consentdecisioninterface.php',
				'tracking/class-consent-decision.php',
				'tracking/class-identityresolverinterface.php',
				'tracking/class-phone-calling-codes.php',
				'tracking/class-identity-resolver.php',
				'tracking/class-canonicaleventinterfacev2.php',
				'tracking/class-eventv2.php',
				'tracking/class-event-translator-v1-to-v2.php',
				'tracking/class-claim-lock.php',
				'settings/class-attribution-settings.php',
				'integrations/class-woocommerce.php',
			) as $file ) {
				require_once $includes . $file;
			}

			// Process-local WordPress and WooCommerce functions.
			if ( ! function_exists( 'is_admin' ) ) {
				function is_admin() {
					return ! empty( $GLOBALS['clicktrail_test_is_admin'] );
				}
			}
			if ( ! function_exists( 'did_action' ) ) {
				function did_action( $hook_name ) {
					return (int) ( $GLOBALS['clicktrail_test_did_action'][ $hook_name ] ?? 0 );
				}
			}
			if ( ! function_exists( 'wc_get_order' ) ) {
				function wc_get_order( $order_id ) {
					return $GLOBALS['clicktrail_test_wc_orders'][ (int) $order_id ] ?? null;
				}
			}
			if ( ! function_exists( 'current_time' ) ) {
				function current_time( $type ) {
					return 'mysql' === $type ? '2026-11-10 00:00:00' : time();
				}
			}
			if ( ! function_exists( 'wp_parse_args' ) ) {
				function wp_parse_args( $args, $defaults = array() ) {
					return array_merge( (array) $defaults, (array) $args );
				}
			}

			$_COOKIE                    = array();
			$_SERVER['REMOTE_ADDR']     = self::REQUEST_IP;
			$_SERVER['HTTP_USER_AGENT'] = self::REQUEST_UA;

			$GLOBALS['clicktrail_test_consent_mode_enabled'] = false;
			$GLOBALS['clicktrail_test_consent_required']     = false;
			$GLOBALS['clicktrail_test_dispatches']           = array();
			$GLOBALS['clicktrail_test_filters']              = array();
			$GLOBALS['clicktrail_test_actions']              = array();
			$GLOBALS['clicktrail_test_wc_orders']            = array();
		}

		/**
		 * Requests that are not the buyer's own.
		 *
		 * @return array<string,array{string}>
		 */
		public static function other_requests(): array {
			return array(
				'wp-admin or admin-ajax'   => array( 'admin' ),
				'cron'                     => array( 'cron' ),
				'REST'                     => array( 'rest' ),
				'WP-CLI'                   => array( 'cli' ),
				'cookieless ?wc-api= call' => array( 'gateway' ),
			);
		}

		/**
		 * @dataProvider other_requests
		 */
		public function test_another_persons_request_never_supplies_the_buyers_ip_or_user_agent( string $context ): void {
			$this->enter( $context );

			$identity = $this->paid_identity( new ClickTrail_Identity_Source_Order( self::ORDER_ID ) );

			$this->assertArrayNotHasKey( 'ip_address', $identity );
			$this->assertArrayNotHasKey( 'user_agent', $identity );
			$this->assertSame( hash( 'sha256', 'buyer@example.com' ), $identity['hashed_email'] ?? null, 'The buyer\'s own order data is still sent.' );
		}

		/**
		 * @dataProvider other_requests
		 */
		public function test_values_stored_on_the_order_are_sent_from_any_request( string $context ): void {
			$this->enter( $context );

			$this->assert_identity_from( self::STORED_IP, self::STORED_UA, $this->paid_identity( $this->checkout_order() ) );
		}

		public function test_stored_values_win_over_the_front_end_request(): void {
			$this->assert_identity_from( self::STORED_IP, self::STORED_UA, $this->paid_identity( $this->checkout_order() ) );
		}

		public function test_front_end_request_fills_values_the_order_does_not_have(): void {
			$this->assert_identity_from( self::REQUEST_IP, self::REQUEST_UA, $this->paid_identity( new ClickTrail_Identity_Source_Order( self::ORDER_ID ) ) );
		}

		public function test_buyer_returning_through_wc_api_with_a_consent_cookie_fills_the_missing_values(): void {
			$this->enter( 'gateway' );
			$_COOKIE['ct_consent_state'] = wp_json_encode( array( 'marketing' => true ) );

			$this->assert_identity_from( self::REQUEST_IP, self::REQUEST_UA, $this->paid_identity( new ClickTrail_Identity_Source_Order( self::ORDER_ID ) ) );
		}

		/**
		 * Block checkout: the Store API stores both values itself before it fires the action.
		 */
		public function test_block_checkout_order_keeps_the_stored_buyer_values(): void {
			$this->enter( 'rest' );
			$integration = new WooCommerce();
			$order       = $this->checkout_order();
			$integration->save_store_api_order_attribution( $order );

			$this->assert_identity_from( self::STORED_IP, self::STORED_UA, $this->paid_identity( $order, $integration ) );
		}

		/**
		 * Block "pay for order" on an order staff created: WooCommerce 11.3.2 stores neither value
		 * (`StoreApi/Routes/V1/CheckoutOrder.php`), and the REST request is the buyer's own.
		 */
		public function test_store_api_payment_of_an_order_without_stored_values_uses_the_buyers_request(): void {
			$this->enter( 'rest' );
			$integration = new WooCommerce();
			$order       = new ClickTrail_Identity_Source_Order( self::ORDER_ID );
			$integration->save_store_api_order_attribution( $order );

			$this->assert_identity_from( self::REQUEST_IP, self::REQUEST_UA, $this->paid_identity( $order, $integration ) );

			// Only the order being paid: another order changed in the same request is not this buyer's.
			$GLOBALS['clicktrail_test_dispatches'] = array();
			$this->assertArrayNotHasKey( 'ip_address', $this->paid_identity( new ClickTrail_Identity_Source_Order( 602 ), $integration ) );
		}

		private function checkout_order(): ClickTrail_Identity_Source_Order {
			return new ClickTrail_Identity_Source_Order( self::ORDER_ID, self::STORED_IP, self::STORED_UA );
		}

		/**
		 * Model the current request.
		 *
		 * @param string $context admin, cron, rest, cli or gateway.
		 */
		private function enter( string $context ): void {
			switch ( $context ) {
				case 'admin':
					// is_admin() is true on admin-ajax.php as well.
					$GLOBALS['clicktrail_test_is_admin'] = true;
					break;
				case 'cron':
					$GLOBALS['clicktrail_test_doing_cron'] = true;
					break;
				case 'rest':
					define( 'REST_REQUEST', true );
					break;
				case 'cli':
					define( 'WP_CLI', true );
					break;
				case 'gateway':
					$GLOBALS['clicktrail_test_did_action'] = array( 'woocommerce_api_request' => 1 );
					break;
			}
		}

		/**
		 * Send the order_paid milestone and return the identity it carried.
		 */
		private function paid_identity( ClickTrail_Identity_Source_Order $order, ?WooCommerce $integration = null ): array {
			$GLOBALS['clicktrail_test_wc_orders'][ $order->get_id() ] = $order;

			( $integration ?? new WooCommerce() )->track_paid_milestone( $order->get_id() );

			$this->assertCount( 1, $GLOBALS['clicktrail_test_dispatches'], 'Exactly one dispatch.' );
			return $GLOBALS['clicktrail_test_dispatches'][0]['payload']['identity'];
		}

		private function assert_identity_from( string $ip, string $user_agent, array $identity ): void {
			$this->assertSame( $ip, $identity['ip_address'] ?? null );
			$this->assertSame( $user_agent, $identity['user_agent'] ?? null );
		}
	}
}
