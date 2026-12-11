<?php
/**
 * A queued EDD server purchase under strict consent (spec 014 plan, Risks): the queued result
 * closes the order's server channel, and Queue::process() sends the row only when a
 * `clicutcl_queue_consent_snapshot` resolver returns a current grant.
 *
 * Every test runs in its own process: the delivery doubles declare namespaced stand-ins that
 * other test files declare differently. The transport is the stub `wp_remote_post` in those
 * doubles, so `$GLOBALS['ct_http']['attempts']` counts the outbound sends.
 *
 * @package ClickTrail
 */

declare(strict_types=1);

use CLICUTCL\Consent\Snapshot_V1;
use CLICUTCL\Integrations\Edd;
use CLICUTCL\Server_Side\Queue;
use PHPUnit\Framework\TestCase;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class EddQueuedPurchaseConsentTest extends TestCase {

	private const ORDER_ID = 4815;

	/**
	 * Paid mode, strict consent for queue workers, a completed order with a granted checkout
	 * snapshot, a cron request, and a collector that answers 503.
	 *
	 * @return \Delivery_Wpdb
	 */
	private function boot(): \Delivery_Wpdb {
		if ( ! defined( 'CLICUTCL_DIR' ) ) {
			define( 'CLICUTCL_DIR', dirname( __DIR__, 2 ) . '/' );
		}
		// The integration needs the real settings and order-privacy classes, so they load before the doubles.
		foreach ( array(
			'Core/Storage/class-option-cache.php',
			'settings/class-attribution-settings.php',
			'privacy/class-woo-order-privacy.php',
			'privacy/class-edd-order-privacy.php',
		) as $file ) {
			require_once CLICUTCL_DIR . 'includes/' . $file;
		}
		require_once dirname( __DIR__ ) . '/helpers/delivery-resilience-doubles.php';
		foreach ( array(
			'Consent/class-decision-v1.php',
			'Consent/class-resolver-v1.php',
			'Consent/class-snapshot-v1.php',
			'server-side/class-consent.php',
			'server-side/class-event.php',
			'server-side/class-adapter-interface.php',
			'server-side/class-adapter-result.php',
			'server-side/class-generic-collector-adapter.php',
			'support/class-feature-registry.php',
			'tracking/class-claim-lock.php',
			'server-side/class-dispatcher.php',
			'server-side/class-queue.php',
			'Core/class-attribution-provider.php',
			'tracking/class-bot-request.php',
			'tracking/class-consentdecisioninterface.php',
			'tracking/class-consent-decision.php',
			'tracking/class-identityresolverinterface.php',
			'tracking/class-phone-calling-codes.php',
			'tracking/class-settings.php',
			'tracking/class-identity-resolver.php',
			'integrations/class-woocommerce.php',
			'integrations/class-edd.php',
		) as $file ) {
			require_once CLICUTCL_DIR . 'includes/' . $file;
		}
		require_once dirname( __DIR__ ) . '/helpers/edd-functions.php';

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
		if ( ! function_exists( 'wp_parse_args' ) ) {
			function wp_parse_args( $args, $defaults = array() ) {
				return array_merge( (array) $defaults, (array) $args );
			}
		}
		if ( ! function_exists( 'wp_get_referer' ) ) {
			function wp_get_referer() {
				return false;
			}
		}

		$wpdb = ct_delivery_boot();
		\CLICUTCL\Core\Storage\Option_Cache::set( 'clicutcl_attribution_settings', array( 'purchase_trigger' => 'paid' ) );
		$GLOBALS['ct_queue_consent_strict']    = true;
		$GLOBALS['clicktrail_test_doing_cron'] = true;
		$_COOKIE                               = array();

		$order               = new class() {
			public int $id                = 4815;
			public string $type           = 'sale';
			public string $status         = 'complete';
			public string $email          = 'buyer@example.com';
			public string $ip             = '203.0.113.9';
			public string $currency       = 'EUR';
			public string $gateway        = 'manual';
			public int $customer_id       = 7;
			public int $user_id           = 0;
			public float $subtotal        = 113.0;
			public float $tax             = 0.0;
			public float $discount        = 0.0;
			public float $total           = 113.0;
			public string $date_created   = '';
			public string $date_completed = '';

			public function get_number() {
				return 'EDD-4815';
			}

			public function get_items() {
				return array(
					(object) array(
						'product_id'   => 21,
						'product_name' => 'Pro Plugin',
						'quantity'     => 1,
						'amount'       => 113.0,
					),
				);
			}

			public function get_discounts() {
				return array();
			}

			public function get_address() {
				return (object) array( 'country' => 'PT' );
			}
		};
		$order->date_created = gmdate( 'Y-m-d H:i:s', time() - 3600 );

		$GLOBALS['clicktrail_test_edd_order_by_id'][ self::ORDER_ID ] = $order;
		$GLOBALS['clicktrail_test_edd_meta'][ self::ORDER_ID ]        = array(
			Edd::CONSENT_META_KEY => wp_json_encode(
				Snapshot_V1::capture(
					array(
						'marketing' => true,
						'analytics' => true,
					),
					true
				)
			),
		);

		return $wpdb;
	}

	private function marker(): string {
		return (string) ( $GLOBALS['clicktrail_test_edd_meta'][ self::ORDER_ID ][ Edd::SENT_META_KEY ] ?? '' );
	}

	/**
	 * Move every queued row's next attempt into the past, as time passing would.
	 *
	 * @param \Delivery_Wpdb $wpdb Queue double.
	 */
	private function make_rows_due( \Delivery_Wpdb $wpdb ): void {
		foreach ( array_keys( $wpdb->rows ) as $id ) {
			$wpdb->rows[ $id ]['next_attempt_at'] = gmdate( 'Y-m-d H:i:s', time() - 5 );
		}
	}

	public function test_queued_purchase_closes_the_channel_and_is_never_sent_without_a_resolver(): void {
		$wpdb = $this->boot();

		( new Edd() )->on_status_change( self::ORDER_ID, 'complete', 'pending' );

		$this->assertSame( 1, $GLOBALS['ct_http']['attempts'], 'The first send reached the collector (503).' );
		$this->assertCount( 1, $wpdb->rows, 'The purchase is queued.' );
		$this->assertSame( 'server', $this->marker(), 'A queued result closes the server channel.' );

		// The collector recovers; cron runs the queue, and the status hook fires again.
		$GLOBALS['ct_http']['status'] = 200;
		for ( $run = 0; $run < 3; $run++ ) {
			$this->make_rows_due( $wpdb );
			Queue::process();
			( new Edd() )->on_status_change( self::ORDER_ID, 'complete', 'pending' );
		}

		$this->assertSame( 1, $GLOBALS['ct_http']['attempts'], 'Never sent again: the queue has no consent authority and the order counts it as sent.' );
		$this->assertCount( 1, $wpdb->rows );
		$row = reset( $wpdb->rows );
		$this->assertSame( 'pending', $row['status'], 'It waits until queue retention removes it.' );
		$this->assertSame( 'consent_unresolved', $row['last_error'] );
		$this->assertSame( 0, (int) $row['attempts'] );
		$this->assertTrue( json_decode( $row['payload'], true )['consent']['marketing'], 'The granted checkout snapshot travels with the row but is not authority.' );
	}

	public function test_queued_purchase_is_sent_once_a_resolver_returns_a_current_grant(): void {
		$wpdb = $this->boot();

		( new Edd() )->on_status_change( self::ORDER_ID, 'complete', 'pending' );
		$this->assertCount( 1, $wpdb->rows );

		$GLOBALS['ct_http']['status']                                          = 200;
		$GLOBALS['clicktrail_test_filters']['clicutcl_queue_consent_snapshot'] = static function () {
			return Snapshot_V1::capture(
				array(
					'marketing' => true,
					'analytics' => true,
				),
				true
			);
		};
		$this->make_rows_due( $wpdb );
		Queue::process();

		$this->assertSame( 2, $GLOBALS['ct_http']['attempts'] );
		$this->assertSame( array(), $wpdb->rows, 'Delivered and removed from the queue.' );
	}
}
