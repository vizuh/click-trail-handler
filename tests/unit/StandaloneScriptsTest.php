<?php
/**
 * Standalone frontend script printing: init guard and single print per request.
 *
 * @package ClickTrail
 */

declare(strict_types=1);

namespace {
	require_once dirname( __DIR__, 2 ) . '/includes/class-clicutcl-core.php';

	if ( ! function_exists( 'did_action' ) ) {
		function did_action( $hook_name ) {
			return ! empty( $GLOBALS['clicktrail_test_did_action'][ $hook_name ] );
		}
	}

	if ( ! function_exists( '_doing_it_wrong' ) ) {
		function _doing_it_wrong( $function_name, $message, $version ) {
			$GLOBALS['clicktrail_test_doing_it_wrong'][] = $function_name;
		}
	}

	if ( ! function_exists( 'wp_print_scripts' ) ) {
		function wp_print_scripts( $handles = false ) {
			$GLOBALS['clicktrail_test_printed_scripts'][] = $handles;
		}
	}
}

namespace CLICUTCL {
	/**
	 * Plugin double whose enqueue step is counted instead of registering real assets.
	 */
	class Plugin_Print_Double extends Plugin {
		/**
		 * Count enqueue calls.
		 *
		 * @return void
		 */
		public function enqueue_scripts() {
			$GLOBALS['clicktrail_test_enqueues'] = ( $GLOBALS['clicktrail_test_enqueues'] ?? 0 ) + 1;
		}
	}
}

namespace {
	use CLICUTCL\Plugin;
	use CLICUTCL\Plugin_Print_Double;
	use PHPUnit\Framework\TestCase;

	/**
	 * Each test runs in its own process because the print guard keeps static state.
	 *
	 * @runTestsInSeparateProcesses
	 * @preserveGlobalState disabled
	 */
	final class StandaloneScriptsTest extends TestCase {
		protected function setUp(): void {
			$GLOBALS['clicktrail_test_did_action']      = array();
			$GLOBALS['clicktrail_test_doing_it_wrong']  = array();
			$GLOBALS['clicktrail_test_printed_scripts'] = array();
			$GLOBALS['clicktrail_test_enqueues']        = 0;

			$property = new \ReflectionProperty( Plugin::class, 'instance' );
			$property->setAccessible( true );
			$property->setValue( null, ( new \ReflectionClass( Plugin_Print_Double::class ) )->newInstanceWithoutConstructor() );
		}

		public function test_nothing_is_printed_before_init(): void {
			Plugin::print_standalone_scripts();

			$this->assertSame( array( 'CLICUTCL\\Plugin::print_standalone_scripts' ), $GLOBALS['clicktrail_test_doing_it_wrong'] );
			$this->assertSame( 0, $GLOBALS['clicktrail_test_enqueues'] );
			$this->assertSame( array(), $GLOBALS['clicktrail_test_printed_scripts'] );
		}

		public function test_scripts_print_once_after_init_even_when_called_twice(): void {
			$GLOBALS['clicktrail_test_did_action']['init'] = true;

			Plugin::print_standalone_scripts();
			Plugin::print_standalone_scripts();

			$this->assertSame( 1, $GLOBALS['clicktrail_test_enqueues'] );
			$this->assertCount( 1, $GLOBALS['clicktrail_test_printed_scripts'] );
			$this->assertSame( array(), $GLOBALS['clicktrail_test_doing_it_wrong'] );
		}
	}
}
