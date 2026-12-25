<?php
/**
 * Uninstall removes every ClickTrail attribution key from WooCommerce and Easy Digital Downloads orders.
 *
 * WordPress includes uninstall.php without the plugin, so only what uninstall.php itself loads decides
 * which order keys count as ClickTrail's. Nothing in this file loads `Attribution_Provider` before
 * uninstall.php runs: the tests first assert that it is absent, then run the real uninstall.php.
 *
 * @package ClickTrail
 */

declare(strict_types=1);

namespace {
	use PHPUnit\Framework\TestCase;

	/** Order double with the WC_Order meta methods the purge calls. */
	final class Uninstall_Order_Double {
		/** @var array<string,string> */
		public array $meta;
		private int $id;

		public function __construct( int $id, array $meta ) {
			$this->id   = $id;
			$this->meta = $meta;
		}

		public function get_id(): int {
			return $this->id;
		}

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

		public function delete_meta_data( string $key ): void {
			unset( $this->meta[ $key ] );
		}

		public function save(): int {
			return $this->id;
		}
	}

	/** Options table and table drops are no-ops here (UninstallCompletenessTest covers them). */
	final class Uninstall_Order_Fake_Wpdb {
		public string $prefix  = 'wp_';
		public string $options = 'wp_options';

		public function esc_like( string $text ): string {
			return addcslashes( $text, '_%\\' );
		}

		public function prepare( string $query, ...$args ): string {
			return $query;
		}

		public function query( $q ) {
			return 0;
		}

		public function get_var( $q ) {
			return null;
		}
	}

	/**
	 * Class UninstallOrderMetaTest
	 *
	 * @runTestsInSeparateProcesses
	 * @preserveGlobalState disabled
	 */
	final class UninstallOrderMetaTest extends TestCase {
		private const PROVIDER = 'CLICUTCL\\Core\\Attribution_Provider';

		/** Order meta of other owners, which must stay. */
		private const FOREIGN_META = array(
			'_billing_email'                => 'customer@example.test',
			'_clicutcl_other_plugin_state'  => 'x',
		);

		/** Unprefixed touch fields: accepted on orders, but not in the field mapping. */
		private const UNPREFIXED_TOUCH_KEYS = array(
			'_clicutcl_source',
			'_clicutcl_medium',
			'_clicutcl_campaign',
			'_clicutcl_term',
			'_clicutcl_content',
			'_clicutcl_utm_id',
			'_clicutcl_utm_source_platform',
			'_clicutcl_utm_creative_format',
			'_clicutcl_utm_marketing_tactic',
			'_clicutcl_channel',
		);

		protected function setUp(): void {
			$GLOBALS['wpdb']                      = new Uninstall_Order_Fake_Wpdb();
			$GLOBALS['clicktrail_test_options']   = array();
			$GLOBALS['clicktrail_test_filters']   = array();
			$GLOBALS['clicktrail_test_actions']   = array();
			$GLOBALS['clicktrail_test_wc_orders'] = array();

			define( 'WP_UNINSTALL_PLUGIN', 'click-trail-handler/clicutcl.php' );
			// Declared here, not at file level, so they only exist in this test's own process.
			if ( ! function_exists( 'wp_clear_scheduled_hook' ) ) {
				function wp_clear_scheduled_hook( $hook ) {
					return 0;
				}
			}
			if ( ! function_exists( 'wc_get_orders' ) ) {
				function wc_get_orders( $args = array() ) {
					return array_slice( $GLOBALS['clicktrail_test_wc_orders'], (int) ( $args['offset'] ?? 0 ), (int) $args['limit'] );
				}
			}
			require_once dirname( __DIR__ ) . '/helpers/edd-functions.php';
		}

		/**
		 * Field mapping, read in a child PHP process so this process never loads the provider itself.
		 *
		 * @return string[] Order meta keys, one per mapped field.
		 */
		private static function mapped_order_keys(): array {
			$root = dirname( __DIR__, 2 );
			$code = 'define( "ABSPATH", "/" );'
				. ' require ' . var_export( $root . '/includes/Core/class-attribution-provider.php', true ) . ';'
				. ' echo json_encode( \\' . self::PROVIDER . '::get_field_mapping() );';
			$json   = (string) shell_exec( escapeshellarg( PHP_BINARY ) . ' -r ' . escapeshellarg( $code ) );
			$fields = json_decode( $json, true );
			self::assertIsArray( $fields, $json );
			self::assertContains( 'gclid', $fields );
			return array_map( static fn( $field ) => '_clicutcl_' . $field, array_values( $fields ) );
		}

		/**
		 * One order per key, so an order that carries nothing but an unrecognised key is still noticed.
		 *
		 * @return array<int,array<string,string>> Order ID => meta.
		 */
		private static function order_meta(): array {
			$orders = array();
			foreach ( array_merge( self::mapped_order_keys(), self::UNPREFIXED_TOUCH_KEYS ) as $index => $key ) {
				$orders[ $index + 1 ] = array( $key => 'v' ) + self::FOREIGN_META;
			}
			return $orders;
		}

		/**
		 * ClickTrail keys still stored across orders.
		 *
		 * @param array<int,array<string,string>> $orders Order ID => meta.
		 * @return string[]
		 */
		private static function leftovers( array $orders ): array {
			$keys = array();
			foreach ( $orders as $meta ) {
				$keys = array_merge( $keys, array_keys( array_diff_key( $meta, self::FOREIGN_META ) ) );
				self::assertSame( self::FOREIGN_META, array_intersect_key( $meta, self::FOREIGN_META ), 'meta of other owners must stay' );
			}
			return $keys;
		}

		private function run_uninstall( bool $preserve = false ): void {
			$this->assertFalse( class_exists( self::PROVIDER ), 'the plugin must not be loaded before uninstall.php runs' );
			$GLOBALS['clicktrail_test_filters']['clicutcl_preserve_data_on_uninstall'] = static fn() => $preserve;
			require dirname( __DIR__, 2 ) . '/uninstall.php';
		}

		public function test_uninstall_without_the_plugin_loaded_clears_every_mapped_key_from_woo_orders(): void {
			foreach ( self::order_meta() as $id => $meta ) {
				$GLOBALS['clicktrail_test_wc_orders'][] = new Uninstall_Order_Double( $id, $meta );
			}

			$this->run_uninstall();

			$this->assertSame( array(), self::leftovers( array_map( static fn( $order ) => $order->meta, $GLOBALS['clicktrail_test_wc_orders'] ) ) );
			$this->assertSame( array(), $GLOBALS['clicktrail_test_actions'] );
		}

		public function test_uninstall_without_the_plugin_loaded_clears_every_mapped_key_from_edd_orders(): void {
			$GLOBALS['clicktrail_test_edd_meta']   = self::order_meta();
			$GLOBALS['clicktrail_test_edd_orders'] = array_map(
				static fn( $id ) => (object) array(
					'id'           => $id,
					'email'        => 'customer@example.test',
					'date_created' => '2026-01-01 00:00:00',
				),
				array_keys( $GLOBALS['clicktrail_test_edd_meta'] )
			);

			$this->run_uninstall();

			$this->assertSame( array(), self::leftovers( $GLOBALS['clicktrail_test_edd_meta'] ) );
			$this->assertSame( array(), $GLOBALS['clicktrail_test_actions'] );
		}

		public function test_preserved_data_keeps_order_keys_and_loads_no_field_mapping(): void {
			$order                                = new Uninstall_Order_Double( 1, array( '_clicutcl_gclid' => 'g' ) );
			$GLOBALS['clicktrail_test_wc_orders'] = array( $order );

			$this->run_uninstall( true );

			$this->assertSame( array( '_clicutcl_gclid' => 'g' ), $order->meta );
			$this->assertFalse( class_exists( self::PROVIDER ) );
		}
	}
}
