<?php
/**
 * Daily retention: every step of `Cleanup::run_cleanup()` runs whether or not another step's table exists.
 *
 * `$wpdb` is an in-memory set of the plugin's tables that applies the retention DELETE statements to
 * its rows and fails the test when a statement reaches a table that does not exist. Orders and users
 * come from the WooCommerce, Easy Digital Downloads and user-meta doubles.
 *
 * @package ClickTrail
 */

declare(strict_types=1);

namespace {
	use PHPUnit\Framework\TestCase;

	/** Order double with the WC_Order methods the retention purge calls. */
	final class Cleanup_Order_Double {
		/** @var array<string,string> */
		public array $meta;
		public string $date_created;

		public function __construct( array $meta, string $date_created ) {
			$this->meta         = $meta;
			$this->date_created = $date_created;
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
			return 1;
		}
	}

	/** In-memory plugin tables: name => list of rows with `created_at` and `status`. */
	final class Cleanup_Tables_Wpdb {
		public string $prefix  = 'wp_';
		public string $options = 'wp_options';
		/** @var array<string,array<int,array<string,string>>> */
		public array $tables = array();
		/** @var string[] DELETE statements on plugin tables, with their arguments. */
		public array $deletes = array();

		public function esc_like( string $text ): string {
			return addcslashes( $text, '_%\\' );
		}

		public function prepare( string $query, ...$args ): array {
			return array(
				'sql'  => $query,
				'args' => $args,
			);
		}

		public function get_results( $q, $output = null ): array {
			return array();
		}

		public function get_var( $q ) {
			if ( 0 === strpos( $q['sql'], 'SHOW TABLES LIKE' ) ) {
				return isset( $this->tables[ $q['args'][0] ] ) ? $q['args'][0] : null;
			}
			if ( preg_match( '/^SHOW COLUMNS FROM (\S+) LIKE/', $q['sql'], $m ) ) {
				$this->require_table( $m[1] );
				return 'status';
			}
			throw new RuntimeException( 'Unexpected query: ' . $q['sql'] );
		}

		public function query( $q ) {
			if ( ! preg_match( '/^DELETE FROM (\S+) WHERE (.+) LIMIT (\S+)$/', $q['sql'], $m ) ) {
				throw new RuntimeException( 'Unexpected query: ' . $q['sql'] );
			}
			$table = $m[1];
			$this->require_table( $table );
			$this->deletes[] = vsprintf( $q['sql'], array_map( static fn( $arg ) => is_int( $arg ) ? $arg : '<date>', $q['args'] ) );
			$limit           = '%d' === $m[3] ? (int) end( $q['args'] ) : (int) $m[3];
			$cutoff          = is_int( $q['args'][0] ) ? gmdate( 'Y-m-d H:i:s', time() - $q['args'][0] * DAY_IN_SECONDS ) : $q['args'][1];
			$deleted         = 0;
			foreach ( $this->tables[ $table ] as $index => $row ) {
				if ( $deleted >= $limit ) {
					break;
				}
				if ( $row['created_at'] >= $cutoff
					|| ( false !== strpos( $m[2], "status <> 'failed'" ) && 'failed' === $row['status'] )
					|| ( false !== strpos( $m[2], "status = 'failed'" ) && 'failed' !== $row['status'] )
				) {
					continue;
				}
				unset( $this->tables[ $table ][ $index ] );
				++$deleted;
			}
			return $deleted;
		}

		private function require_table( string $table ): void {
			if ( ! isset( $this->tables[ $table ] ) ) {
				throw new RuntimeException( "Statement on the missing table {$table}." );
			}
		}
	}

	/**
	 * Class CleanupIndependentStepsTest
	 *
	 * @runTestsInSeparateProcesses
	 * @preserveGlobalState disabled
	 */
	final class CleanupIndependentStepsTest extends TestCase {
		private const TABLES = array( 'wp_clicutcl_events', 'wp_clicutcl_touch_events', 'wp_clicutcl_queue', 'wp_clicutcl_whatsapp_refs' );

		private Cleanup_Tables_Wpdb $db;

		protected function setUp(): void {
			$root = dirname( __DIR__, 2 );
			if ( ! defined( 'CLICUTCL_DIR' ) ) {
				define( 'CLICUTCL_DIR', $root . '/' );
			}
			if ( ! defined( 'ARRAY_A' ) ) {
				define( 'ARRAY_A', 'ARRAY_A' );
			}
			// Declared here, not at file level, so they only exist in this test's own process.
			if ( ! function_exists( 'esc_sql' ) ) {
				function esc_sql( $value ) {
					return $value;
				}
			}
			if ( ! function_exists( 'delete_transient' ) ) {
				function delete_transient( $name ) {
					return true;
				}
			}
			if ( ! function_exists( 'wc_get_orders' ) ) {
				function wc_get_orders( $args = array() ) {
					$cutoff = ltrim( (string) $args['date_created'], '<' );
					$orders = array_filter(
						$GLOBALS['clicktrail_test_wc_orders'],
						static fn( $order ) => $order->date_created < $cutoff && array() !== \CLICUTCL\Privacy\Woo_Order_Privacy::managed_meta( $order->get_meta_data() )
					);
					return array_slice( array_values( $orders ), 0, (int) $args['limit'] );
				}
			}
			require_once $root . '/tests/helpers/edd-functions.php';
			require_once $root . '/tests/helpers/user-meta-stubs.php';
			require_once $root . '/includes/class-autoloader.php';
			\CLICUTCL\Autoloader::run();

			$this->db                               = new Cleanup_Tables_Wpdb();
			$GLOBALS['wpdb']                        = $this->db;
			$GLOBALS['clicktrail_test_options']     = array();
			$GLOBALS['clicktrail_test_filters']     = array();
			$GLOBALS['clicktrail_test_actions']     = array();
			$GLOBALS['clicktrail_test_wc_orders']   = array();
			$GLOBALS['clicktrail_test_edd_orders']  = array();
			$GLOBALS['clicktrail_test_edd_meta']    = array();
			$GLOBALS['clicktrail_test_user_meta']   = array();
		}

		private static function days_ago( int $days ): string {
			return gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		}

		/**
		 * One expired and one fresh record of every kind, plus $extra more expired orders and users.
		 *
		 * @param string[] $missing Tables that do not exist.
		 * @param int      $extra   Further expired orders and users of each kind.
		 */
		private function seed( array $missing, int $extra = 0 ): void {
			foreach ( array_diff( self::TABLES, $missing ) as $table ) {
				$this->db->tables[ $table ] = array(
					array( 'created_at' => self::days_ago( 400 ), 'status' => 'pending' ),
					array( 'created_at' => self::days_ago( 0 ), 'status' => 'pending' ),
				);
			}
			if ( isset( $this->db->tables['wp_clicutcl_queue'] ) ) {
				$this->db->tables['wp_clicutcl_queue'][] = array( 'created_at' => self::days_ago( 400 ), 'status' => 'failed' );
				$this->db->tables['wp_clicutcl_queue'][] = array( 'created_at' => self::days_ago( 10 ), 'status' => 'failed' );
			}

			$fresh_id = 2 + $extra;
			for ( $id = 1; $id <= $fresh_id; $id++ ) {
				$date                                  = self::days_ago( $id === $fresh_id ? 0 : 400 );
				$GLOBALS['clicktrail_test_wc_orders'][] = new Cleanup_Order_Double( array( '_clicutcl_gclid' => 'g' ), $date );
				$GLOBALS['clicktrail_test_edd_orders'][] = (object) array(
					'id'           => $id,
					'email'        => 'customer@example.test',
					'date_created' => $date,
				);
				$GLOBALS['clicktrail_test_edd_meta'][ $id ] = array( '_clicutcl_gclid' => 'g' );
				if ( $id !== $fresh_id ) { // The get_users() double does not filter by registration date.
					$GLOBALS['clicktrail_test_user_meta'][ $id ] = array( '_clicutcl_gclid' => 'g' );
				}
			}
		}

		/**
		 * Records left per retention step.
		 *
		 * @return array<string,int>
		 */
		private function left(): array {
			$left = array();
			foreach ( $this->db->tables as $table => $rows ) {
				$left[ $table ] = count( $rows );
			}
			$left['woo order meta'] = count( array_filter( $GLOBALS['clicktrail_test_wc_orders'], static fn( $order ) => array() !== $order->meta ) );
			$left['edd order meta'] = count( array_filter( $GLOBALS['clicktrail_test_edd_meta'] ) );
			$left['user meta']      = count( array_filter( $GLOBALS['clicktrail_test_user_meta'] ) );
			return $left;
		}

		/**
		 * @return array<string,array{0:string[]}>
		 */
		public static function missing_tables(): array {
			$cases = array(
				'no table missing' => array( array() ),
				'every table'      => array( self::TABLES ),
			);
			foreach ( self::TABLES as $table ) {
				$cases[ $table ] = array( array( $table ) );
			}
			return $cases;
		}

		/**
		 * @dataProvider missing_tables
		 *
		 * @param string[] $missing Tables that do not exist.
		 */
		public function test_every_other_step_still_expires_its_data( array $missing ): void {
			$this->seed( $missing );

			( new \CLICUTCL\Utils\Cleanup() )->run_cleanup();

			$expected = array_diff_key(
				array(
					'wp_clicutcl_events'        => 1,
					'wp_clicutcl_touch_events'  => 1,
					'wp_clicutcl_queue'         => 2, // The fresh row and the dead letter still inside its own retention.
					'wp_clicutcl_whatsapp_refs' => 1,
					'woo order meta'            => 1,
					'edd order meta'            => 1,
					'user meta'                 => 0,
				),
				array_flip( $missing )
			);
			$this->assertSame( $expected, $this->left() );
		}

		/**
		 * @dataProvider missing_tables
		 *
		 * @param string[] $missing Tables that do not exist.
		 */
		public function test_statements_limits_order_and_actions_do_not_depend_on_other_tables( array $missing ): void {
			$this->seed( $missing, 150 );

			( new \CLICUTCL\Utils\Cleanup() )->run_cleanup();

			$created_before = 'created_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL %d DAY) LIMIT 1000';
			$deletes        = array(
				array( 'wp_clicutcl_whatsapp_refs', 'DELETE FROM wp_clicutcl_whatsapp_refs WHERE expires_at < <date> OR created_at < <date> LIMIT 1000' ),
				array( 'wp_clicutcl_events', 'DELETE FROM wp_clicutcl_events WHERE ' . sprintf( $created_before, 90 ) ),
				array( 'wp_clicutcl_touch_events', 'DELETE FROM wp_clicutcl_touch_events WHERE ' . sprintf( $created_before, 90 ) ),
				array( 'wp_clicutcl_queue', "DELETE FROM wp_clicutcl_queue WHERE status <> 'failed' AND " . sprintf( $created_before, 7 ) ),
				array( 'wp_clicutcl_queue', "DELETE FROM wp_clicutcl_queue WHERE status = 'failed' AND " . sprintf( $created_before, 30 ) ),
			);
			$this->assertSame(
				array_column( array_filter( $deletes, static fn( $delete ) => ! in_array( $delete[0], $missing, true ) ), 1 ),
				$this->db->deletes
			);

			// 151 expired orders and users of each kind: one batch of 100 goes, the rest is announced.
			$batch   = array(
				'processed' => 100,
				'removed'   => 100,
				'failed'    => 0,
				'remaining' => true,
			);
			$actions = array(
				array( 'tag' => 'clicutcl_cleanup_batch_incomplete', 'args' => array( 'woocommerce_order_meta', $batch ) ),
				array( 'tag' => 'clicutcl_cleanup_batch_incomplete', 'args' => array( 'edd_order_meta', $batch ) ),
				array( 'tag' => 'clicutcl_cleanup_batch_incomplete', 'args' => array( 'registration_user_meta', $batch ) ),
			);
			if ( ! in_array( 'wp_clicutcl_queue', $missing, true ) ) {
				$actions[] = array( 'tag' => 'clicutcl_queue_pending_expired', 'args' => array( 1 ) );
			}
			$this->assertSame( $actions, $GLOBALS['clicktrail_test_actions'] );
		}
	}
}
