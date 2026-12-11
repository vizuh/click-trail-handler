<?php
/**
 * Diagnostics "Purge Tracking Data" clears every table uninstall drops and each transient it is meant to
 * clear, and keeps what the docs say it keeps.
 *
 * The purge keeps its own list of tables and transient names, so this test compares it with the two
 * sources that own them: uninstall.php (tables) and the private constants of the owning classes
 * (transients, read by reflection so a renamed constant fails here).
 *
 * @package ClickTrail
 */

declare(strict_types=1);

namespace {
	use PHPUnit\Framework\TestCase;

	/**
	 * Runs in separate processes: the real Dispatcher and Admin classes are needed, while other unit
	 * tests declare namespace-level Dispatcher doubles in the shared process.
	 *
	 * @runTestsInSeparateProcesses
	 * @preserveGlobalState disabled
	 */
	final class DiagnosticsPurgeScopeTest extends TestCase {
		/**
		 * Transients the purge deletes: owning class and private constant that holds the name.
		 */
		private const PURGED_TRANSIENTS = array(
			array( \CLICUTCL\Server_Side\Dispatcher::class, 'LAST_ERROR_TRANSIENT' ),
			array( \CLICUTCL\Server_Side\Dispatcher::class, 'DISPATCH_BUFFER_TRANSIENT' ),
			array( \CLICUTCL\Server_Side\Dispatcher::class, 'FAILURE_TELEMETRY_TRANSIENT' ),
			array( \CLICUTCL\Server_Side\Dispatcher::class, 'FAILURE_TELEMETRY_FLUSH_LOCK' ),
			array( \CLICUTCL\Tracking\Dedup_Store::class, 'STATS_KEY' ),
			array( \CLICUTCL\Api\Tracking_Controller::class, 'INTAKE_DEBUG_TRANSIENT' ),
		);

		/**
		 * Legacy option fallbacks of the diagnostics buffers; the purge deletes them too.
		 */
		private const PURGED_OPTIONS = array( 'clicutcl_last_error', 'clicutcl_dispatch_log', 'clicutcl_attempts' );

		/**
		 * Rows the purge leaves alone on purpose, with the reason. Each must survive a purge.
		 *
		 * `clicutcl_debug_until`, the stats flush lock and the claim lock row are not named by the docs as
		 * purge targets: docs/architecture/DATA-MODEL.md lists the first two under "Diagnostics and Queue
		 * Transients" (line 383) and the claim locks under WordPress Options (line 44, removed by the daily
		 * cleanup and uninstall only). The settings are configuration, not tracking data.
		 */
		private const KEPT_TRANSIENTS = array(
			'clicutcl_debug_until',
			'clicutcl_v2_dedup_stats_flush_lock',
		);
		private const KEPT_OPTIONS    = array(
			'clicutcl_purchase_lock_42',
			'clicutcl_tracking_v2',
		);

		/*
		 * Kept in order metadata, not asserted here (tests/unit/EddOrderPrivacyTest.php and
		 * WooCommercePurchaseDispatchLockTest.php pin it): `_clicutcl_tracking_sent` and
		 * `_clicutcl_woo_milestone_sent_*` survive the purge, docs/architecture/DATA-MODEL.md lines 15-16,
		 * 295 and 297.
		 */

		/**
		 * Tables the $wpdb double saw truncated.
		 *
		 * @var string[]
		 */
		private array $truncated = array();

		protected function setUp(): void {
			// Declared here, not at file level, so it only exists in this test's own process.
			if ( ! function_exists( 'get_users' ) ) {
				// The purge also clears registration user meta; no users carry any here.
				function get_users( $args = array() ) {
					return array();
				}
			}
			require_once __DIR__ . '/AdminSettingsSaveStubs.php';

			$GLOBALS['clicktrail_test_current_user_can'] = true;
			$GLOBALS['clicktrail_test_nonce_ok']         = true;
			$GLOBALS['clicktrail_test_options']          = array();
			$GLOBALS['clicktrail_test_transients']       = array();

			$test            = $this;
			$GLOBALS['wpdb'] = new class( $test ) {
				public $prefix  = 'wp_';
				public $options = 'wp_options';
				public $posts   = 'wp_posts';

				/** @var DiagnosticsPurgeScopeTest */
				private $test;

				public function __construct( $test ) {
					$this->test = $test;
				}

				public function prepare( $query, ...$args ) {
					return $args[0] ?? $query;
				}

				public function esc_like( $text ) {
					return $text;
				}

				// Every table exists, so the purge has to truncate each one.
				public function get_var( $query ) {
					return $query;
				}

				public function get_col( $query ) {
					return array();
				}

				public function get_results( $query, $output = null ) {
					return array();
				}

				public function query( $query ) {
					$this->test->record_statement( (string) $query );
					return 0;
				}
			};
		}

		protected function tearDown(): void {
			unset(
				$GLOBALS['clicktrail_test_current_user_can'],
				$GLOBALS['clicktrail_test_nonce_ok'],
				$GLOBALS['clicktrail_test_options'],
				$GLOBALS['clicktrail_test_transients'],
				$GLOBALS['wpdb']
			);
		}

		/**
		 * Called by the $wpdb double.
		 */
		public function record_statement( string $statement ): void {
			if ( 0 === strpos( $statement, 'TRUNCATE TABLE ' ) ) {
				$this->truncated[] = trim( substr( $statement, strlen( 'TRUNCATE TABLE ' ) ) );
			}
		}

		private static function transient_name( string $class, string $constant ): string {
			$value = ( new \ReflectionClassConstant( $class, $constant ) )->getValue();
			self::assertIsString( $value );
			return $value;
		}

		/**
		 * Tables uninstall.php drops, with the site prefix.
		 *
		 * @return string[]
		 */
		private static function uninstall_tables(): array {
			$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/uninstall.php' );
			preg_match_all( '/DROP TABLE IF EXISTS \{\$(\w+)\}/', $src, $drops );
			$tables = array();
			foreach ( $drops[1] as $variable ) {
				self::assertSame( 1, preg_match( '/\$' . $variable . '\s*=\s*\$wpdb->prefix\s*\.\s*\'(clicutcl_\w+)\'/', $src, $m ), "table of \${$variable}" );
				$tables[] = 'wp_' . $m[1];
			}
			sort( $tables );
			return $tables;
		}

		private function purge(): \AdminSettingsSaveResponse {
			$admin = ( new \ReflectionClass( \CLICUTCL\Admin\Admin::class ) )->newInstanceWithoutConstructor();
			try {
				$admin->ajax_purge_tracking_data();
			} catch ( \AdminSettingsSaveResponse $response ) {
				return $response;
			}
			$this->fail( 'Handler did not respond.' );
		}

		public function test_purge_truncates_every_table_uninstall_drops(): void {
			$expected = self::uninstall_tables();
			$this->assertCount( 4, $expected, 'uninstall.php drops the queue, events, touch events and WhatsApp reference tables' );

			$response = $this->purge();

			$this->assertTrue( $response->ok );
			$truncated = $this->truncated;
			sort( $truncated );
			$this->assertSame( $expected, $truncated );
		}

		public function test_purge_deletes_each_transient_named_by_its_owning_class(): void {
			$names = array();
			foreach ( self::PURGED_TRANSIENTS as list( $class, $constant ) ) {
				$names[] = self::transient_name( $class, $constant );
			}
			$this->assertCount( 6, array_unique( $names ) );
			foreach ( array_merge( $names, self::KEPT_TRANSIENTS ) as $name ) {
				$GLOBALS['clicktrail_test_transients'][ $name ] = 'v';
			}
			foreach ( array_merge( self::PURGED_OPTIONS, self::KEPT_OPTIONS ) as $name ) {
				$GLOBALS['clicktrail_test_options'][ $name ] = 'v';
			}

			$this->assertTrue( $this->purge()->ok );

			foreach ( $names as $name ) {
				$this->assertArrayNotHasKey( $name, $GLOBALS['clicktrail_test_transients'], "transient {$name} is purged" );
			}
			foreach ( self::PURGED_OPTIONS as $name ) {
				$this->assertArrayNotHasKey( $name, $GLOBALS['clicktrail_test_options'], "option {$name} is purged" );
			}
			$this->assertSame( self::KEPT_TRANSIENTS, array_keys( $GLOBALS['clicktrail_test_transients'] ) );
			$this->assertSame( self::KEPT_OPTIONS, array_keys( $GLOBALS['clicktrail_test_options'] ) );
		}
	}
}
