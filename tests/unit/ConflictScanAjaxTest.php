<?php
/**
 * Conflict Scan AJAX failure reporting (#248).
 *
 * @package ClickTrail
 */

declare(strict_types=1);

namespace {
	use PHPUnit\Framework\TestCase;

	/**
	 * Class ConflictScanAjaxTest
	 *
	 * @runTestsInSeparateProcesses
	 * @preserveGlobalState disabled
	 */
	final class ConflictScanAjaxTest extends TestCase {
		protected function setUp(): void {
			require_once __DIR__ . '/AdminSettingsSaveStubs.php';

			$GLOBALS['clicktrail_test_current_user_can'] = true;
			$GLOBALS['clicktrail_test_nonce_ok']         = true;
			$GLOBALS['clicktrail_test_transients']       = array();
			$_POST                                       = array( 'nonce' => 'n' );
		}

		/**
		 * Admin whose scan step returns a fixed payload or throws.
		 *
		 * @param \Throwable|null $error Error the scan throws, or null for success.
		 */
		private function admin( ?\Throwable $error = null ): \CLICUTCL\Admin\Admin {
			$admin = new class() extends \CLICUTCL\Admin\Admin {
				public $error;

				public function __construct() {}

				protected function conflict_scan_payload(): array {
					if ( $this->error ) {
						throw $this->error;
					}
					return array(
						'message' => 'No conflicts found.',
						'html'    => '<p>ok</p>',
						'report'  => array( 'summary' => 'No conflicts found.' ),
					);
				}
			};
			$admin->error = $error;
			return $admin;
		}

		private function call( \CLICUTCL\Admin\Admin $admin ): \AdminSettingsSaveResponse {
			try {
				$admin->ajax_conflict_scan();
			} catch ( \AdminSettingsSaveResponse $response ) {
				return $response;
			}
			$this->fail( 'Handler did not respond.' );
		}

		public function test_successful_scan_payload_is_unchanged(): void {
			$response = $this->call( $this->admin() );

			$this->assertTrue( $response->ok );
			$this->assertNull( $response->status );
			$this->assertSame( array( 'message', 'html', 'report' ), array_keys( $response->data ) );
			$this->assertSame( 'No conflicts found.', $response->data['message'] );
			$this->assertArrayNotHasKey( 'clicutcl_last_error', $GLOBALS['clicktrail_test_transients'] );
		}

		public function test_thrown_error_returns_500_with_code_and_message(): void {
			$response = $this->call( $this->admin( new \Error( 'Call to undefined function wp_get_foo()' ) ) );

			$this->assertFalse( $response->ok );
			$this->assertSame( 500, $response->status );
			$this->assertSame( 'conflict_scan_failed', $response->data['code'] );
			$this->assertStringContainsString( 'Call to undefined function wp_get_foo()', $response->data['message'] );
			$this->assertStringContainsString( 'ConflictScanAjaxTest.php:', $response->data['message'] );
		}

		public function test_thrown_error_is_kept_as_diagnostics_last_error(): void {
			$this->call( $this->admin( new \RuntimeException( 'table missing' ) ) );

			$last = $GLOBALS['clicktrail_test_transients']['clicutcl_last_error'] ?? null;
			$this->assertIsArray( $last );
			$this->assertSame( 'conflict_scan_failed', $last['code'] );
			$this->assertStringContainsString( 'Conflict scan: table missing', $last['message'] );
		}

		public function test_capability_failure_returns_403_with_code(): void {
			$GLOBALS['clicktrail_test_current_user_can'] = false;

			$response = $this->call( $this->admin() );

			$this->assertFalse( $response->ok );
			$this->assertSame( 403, $response->status );
			$this->assertSame( 'forbidden', $response->data['code'] );
		}

		public function test_nonce_failure_aborts_before_scanning(): void {
			$GLOBALS['clicktrail_test_nonce_ok'] = false;
			$admin                               = $this->admin( new \Error( 'scan must not run' ) );

			try {
				$admin->ajax_conflict_scan();
				$this->fail( 'Nonce failure must abort.' );
			} catch ( \RuntimeException $e ) {
				$this->assertSame( 'nonce_failed', $e->getMessage() );
			}
			$this->assertArrayNotHasKey( 'clicutcl_last_error', $GLOBALS['clicktrail_test_transients'] );
		}
	}
}
