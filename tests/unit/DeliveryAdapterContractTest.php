<?php
/**
 * Contract of every delivery adapter in the feature registry.
 *
 * Each registered adapter loads through the plugin autoloader, implements Adapter_Interface and posts the
 * canonical event plus its own schema and collector tags, nothing else, to the configured endpoint. A
 * `purchase` sent when an order is paid (`purchase_trigger = paid`) reaches each of them (#309). None of
 * them calls an ad platform; the transport is the stub `wp_remote_post` in delivery-resilience-doubles.php.
 *
 * @package ClickTrail
 */

declare(strict_types=1);

use CLICUTCL\Consent\Snapshot_V1;
use CLICUTCL\Integrations\Edd;
use CLICUTCL\Integrations\WooCommerce;
use CLICUTCL\Server_Side\Adapter_Interface;
use CLICUTCL\Server_Side\Dispatcher;
use CLICUTCL\Server_Side\Event;
use CLICUTCL\Support\Feature_Registry;
use PHPUnit\Framework\TestCase;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class DeliveryAdapterContractTest extends TestCase {

	private const ENDPOINT = 'https://collector.test/a';
	private const ORDER_ID = 4815;

	/**
	 * Registry key => array( adapter name, tags added to the event ). A new registry entry needs a row.
	 */
	private const ADAPTERS = array(
		'generic'           => array( 'generic_collector', array( 'schema_version' => 1 ) ),
		'sgtm'              => array(
			'sgtm',
			array(
				'schema_version' => 1,
				'collector'      => 'sgtm',
			),
		),
		'meta_capi'         => array(
			'meta_capi',
			array(
				'schema_version' => 2,
				'collector'      => 'meta_capi',
			),
		),
		'google_ads'        => array(
			'google_ads',
			array(
				'schema_version' => 2,
				'collector'      => 'google_ads',
			),
		),
		'linkedin_capi'     => array(
			'linkedin_capi',
			array(
				'schema_version' => 2,
				'collector'      => 'linkedin_capi',
			),
		),
		'pinterest_capi'    => array(
			'pinterest_capi',
			array(
				'schema_version' => 2,
				'collector'      => 'pinterest_capi',
			),
		),
		'tiktok_events_api' => array(
			'tiktok_events_api',
			array(
				'schema_version' => 2,
				'collector'      => 'tiktok_events_api',
			),
		),
	);

	protected function setUp(): void {
		if ( ! defined( 'CLICUTCL_DIR' ) ) {
			define( 'CLICUTCL_DIR', dirname( __DIR__, 2 ) . '/' );
		}
		// The integrations need the real settings and order-privacy classes, so they load before the doubles.
		foreach ( array(
			'class-autoloader.php',
			'Core/Storage/class-option-cache.php',
			'settings/class-attribution-settings.php',
			'privacy/class-woo-order-privacy.php',
			'privacy/class-edd-order-privacy.php',
		) as $file ) {
			require_once CLICUTCL_DIR . 'includes/' . $file;
		}
		require_once dirname( __DIR__ ) . '/helpers/delivery-resilience-doubles.php';
		require_once dirname( __DIR__ ) . '/helpers/edd-functions.php';
		\CLICUTCL\Autoloader::run();

		if ( ! function_exists( 'is_admin' ) ) {
			function is_admin() {
				return false;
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
		if ( ! function_exists( 'wc_get_order' ) ) {
			function wc_get_order( $order_id ) {
				return $GLOBALS['clicktrail_test_wc_orders'][ (int) $order_id ] ?? false;
			}
		}

		$_COOKIE = array();
		$this->fresh_world( 'generic' );
	}

	public function test_registry_and_this_contract_list_the_same_adapters(): void {
		$this->assertSame( array_keys( self::ADAPTERS ), array_keys( Feature_Registry::delivery_adapters() ) );
	}

	public function test_every_registered_adapter_posts_the_event_plus_its_own_tags(): void {
		$event = new Event(
			array(
				'event_name'  => 'purchase',
				'event_id'    => 'purchase_1',
				'timestamp'   => 1767225600,
				'source'      => 'server',
				'commerce'    => array(
					'transaction_id' => '1',
					'value'          => 113.5,
					'currency'       => 'EUR',
				),
				'attribution' => array( 'lt_gclid' => 'GCLID-1' ),
				'identity'    => array( 'hashed_email' => str_repeat( 'a', 64 ) ),
				'consent'     => array( 'marketing' => true ),
				'meta'        => array( 'platform' => 'test' ),
			)
		);
		$this->assertSame( 'purchase', $event->to_array()['event_name'], 'The sample event is valid.' );

		foreach ( Feature_Registry::delivery_adapters() as $key => $row ) {
			$this->fresh_world( $key );
			list( $name, $tags ) = self::ADAPTERS[ $key ];

			$this->assertTrue( class_exists( $row['class'] ), $key . ': the registered class loads.' );
			$adapter = Dispatcher::build_adapter( $key, self::ENDPOINT, 7 );
			$this->assertSame( ltrim( $row['class'], '\\' ), get_class( $adapter ), $key . ': no silent fallback to the generic adapter.' );
			$this->assertInstanceOf( Adapter_Interface::class, $adapter );
			$this->assertSame( $name, $adapter->get_name() );
			$this->assertSame( get_class( $adapter ), get_class( Dispatcher::build_adapter( $name, self::ENDPOINT, 7 ) ), $key . ': a queued row, stored under the adapter name, is retried by the same adapter.' );

			$result = $adapter->send( $event );

			$this->assertTrue( $result->success, $key );
			$this->assertSame( array( self::ENDPOINT ), $GLOBALS['ct_http']['urls'], $key );
			$request = $GLOBALS['ct_http']['requests'][0];
			$this->assertSame( 'application/json', $request['headers']['content-type'], $key );
			$this->assertTrue( $request['reject_unsafe_urls'], $key );
			$this->assertSame( 7, $request['timeout'], $key );
			$this->assertSame( $this->expected_body( $event, $tags ), json_decode( $request['body'], true ), $key . ': body.' );
		}
	}

	/**
	 * @return array<string,array{string}>
	 */
	public static function shops(): array {
		return array(
			'WooCommerce' => array( 'woocommerce' ),
			'EDD'         => array( 'edd' ),
		);
	}

	/**
	 * The buyer pays later and never returns: the paid hook alone sends the purchase.
	 *
	 * @dataProvider shops
	 */
	public function test_a_purchase_sent_when_the_order_is_paid_reaches_every_adapter( string $shop ): void {
		foreach ( self::ADAPTERS as $key => list( $name, $tags ) ) {
			$this->fresh_world( $key );
			\CLICUTCL\Core\Storage\Option_Cache::set( 'clicutcl_attribution_settings', array( 'purchase_trigger' => 'paid' ) );
			// The payment is reported outside the buyer's request and consent is required: the stored checkout grant decides.
			$GLOBALS['clicktrail_test_doing_cron'] = true;
			$GLOBALS['ct_queue_consent_strict']    = true;

			$payload = null;
			$GLOBALS['clicktrail_test_filters'][ 'clicutcl_' . $shop . '_purchase_payload' ] = static function ( $built ) use ( &$payload ) {
				$built['timestamp'] = 1767225600;
				$payload            = $built;
				return $built;
			};

			$marker = 'edd' === $shop ? $this->pay_edd_order() : $this->pay_woo_order();

			$this->assertIsArray( $payload, $key );
			$sent = array();
			foreach ( $GLOBALS['ct_http']['requests'] as $request ) {
				$body = json_decode( $request['body'], true );
				if ( 'purchase' === $body['event_name'] ) {
					$sent[] = $body;
				}
			}
			$this->assertCount( 1, $sent, $key . ': exactly one purchase.' );
			$this->assertSame( $this->expected_body( Event::from_purchase( $payload ), $tags ), $sent[0], $key . ': body.' );
			$this->assertSame( ( 'edd' === $shop ? 'purchase_edd_' : 'purchase_' ) . self::ORDER_ID, $sent[0]['event_id'], $key );
			$this->assertEquals( 113.0, $sent[0]['commerce']['value'], $key );
			$this->assertSame( 'EUR', $sent[0]['commerce']['currency'], $key );
			$this->assertSame( 'GCLID-1', $sent[0]['marketing_trail']['click_ids']['gclid'], $key );
			$this->assertTrue( $sent[0]['consent']['marketing'], $key );
			$this->assertSame( 'server', $marker, $key . ': the order records the server copy as sent.' );
		}
	}

	/**
	 * Clean options, transients, transport and order storage with one adapter configured.
	 */
	private function fresh_world( string $adapter ): void {
		ct_delivery_boot();
		$GLOBALS['ct_delivery_settings']['adapter'] = $adapter;
		$GLOBALS['ct_http']['status']               = 200;
		$GLOBALS['ct_http']['requests']             = array();
		$GLOBALS['clicktrail_test_edd_meta']        = array();
		$GLOBALS['clicktrail_test_edd_order_by_id'] = array();
		$GLOBALS['clicktrail_test_wc_orders']       = array();
		$GLOBALS['clicktrail_test_cache']           = array();
	}

	/**
	 * The canonical event plus the adapter's tags, as they look after a JSON round trip.
	 */
	private function expected_body( Event $event, array $tags ): array {
		return json_decode( (string) wp_json_encode( array_merge( $event->to_array(), $tags ) ), true );
	}

	/**
	 * Order meta saved at a checkout where the buyer granted consent.
	 *
	 * @return array<string,string>
	 */
	private function checkout_meta(): array {
		return array(
			'_clicutcl_lt_source' => 'google',
			'_clicutcl_lt_gclid'  => 'GCLID-1',
			'_clicutcl_consent'   => (string) wp_json_encode(
				Snapshot_V1::capture(
					array(
						'marketing' => true,
						'analytics' => true,
					),
					true
				)
			),
		);
	}

	/**
	 * Complete an EDD order and return its purchase marker.
	 */
	private function pay_edd_order(): string {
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
		$GLOBALS['clicktrail_test_edd_meta'][ self::ORDER_ID ]        = $this->checkout_meta();

		( new Edd() )->on_status_change( self::ORDER_ID, 'complete', 'pending' );

		return (string) ( $GLOBALS['clicktrail_test_edd_meta'][ self::ORDER_ID ][ Edd::SENT_META_KEY ] ?? '' );
	}

	/**
	 * Report the payment of a WooCommerce order and return its purchase marker.
	 */
	private function pay_woo_order(): string {
		$order = new class( $this->checkout_meta() ) {
			/** @var array<string,mixed> */
			public array $meta;

			public function __construct( array $meta ) {
				$this->meta = $meta;
			}

			public function get_id() {
				return 4815;
			}

			public function get_meta( $key, $single = true ) {
				return $this->meta[ $key ] ?? '';
			}

			public function get_meta_data() {
				$out = array();
				foreach ( $this->meta as $key => $value ) {
					$out[] = (object) array(
						'key'   => $key,
						'value' => $value,
					);
				}
				return $out;
			}

			public function update_meta_data( $key, $value ): void {
				$this->meta[ (string) $key ] = $value;
			}

			public function read_meta_data( $force = false ): void {}

			public function save(): void {}

			public function get_date_created() {
				return new class( '-1 hour' ) extends \DateTime {
					public function date( $format ) {
						return $this->format( $format );
					}
				};
			}

			public function get_created_via() {
				return 'checkout';
			}

			public function get_order_number() {
				return '4815';
			}

			public function get_status() {
				return 'processing';
			}

			public function get_total() {
				return 113.0;
			}

			public function get_currency() {
				return 'EUR';
			}

			public function get_coupon_codes() {
				return array();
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
				return '203.0.113.9';
			}

			public function get_customer_user_agent() {
				return 'BuyerBrowser/1.0';
			}
		};

		$GLOBALS['clicktrail_test_wc_orders'][ self::ORDER_ID ] = $order;

		( new WooCommerce() )->track_paid_milestone( self::ORDER_ID );

		return (string) $order->get_meta( WooCommerce::PURCHASE_MARKER_META_KEY );
	}
}
