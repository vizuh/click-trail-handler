<?php
/**
 * Every live admin AJAX handler refuses a user without the capability and a bad nonce before it does
 * any work, and the nonce action it checks is one the plugin creates.
 *
 * The handlers come from the `add_action( 'wp_ajax_...', array( $this, '...' ) )` registrations in the
 * plugin's code, so a new handler is covered without editing this file, or fails here until the class
 * that owns it is listed in OWNERS.
 *
 * @package ClickTrail
 */

declare(strict_types=1);

namespace {
	use PHPUnit\Framework\TestCase;

	/**
	 * `$wpdb` that records every property read and method call.
	 */
	final class Admin_Ajax_Tripwire_Wpdb {
		/** @var string[] */
		public array $touched = array();

		public function __get( $name ) {
			$this->touched[] = '$wpdb->' . $name;
			return null;
		}

		public function __call( $name, $args ) {
			$this->touched[] = '$wpdb->' . $name . '()';
			return null;
		}
	}

	/**
	 * Class AdminAjaxAuthorizationTest
	 *
	 * @runTestsInSeparateProcesses
	 * @preserveGlobalState disabled
	 */
	final class AdminAjaxAuthorizationTest extends TestCase {
		/**
		 * Class that owns the `$this` callbacks each file registers.
		 */
		private const OWNERS = array(
			'includes/admin/class-admin.php'      => 'CLICUTCL\\Admin\\Admin',
			'includes/admin/class-sitehealth.php' => 'CLICUTCL\\Admin\\SiteHealth',
		);

		/**
		 * Files whose `wp_ajax_` registrations never run, with the class no other code may reference
		 * while that holds (its init() call is commented out in includes/class-clicutcl-core.php).
		 */
		private const NOT_REGISTERED = array(
			'includes/admin/class-gtm-lead-magnet.php' => 'GTM_Lead_Magnet',
		);

		private const SENTINEL = 'clicutcl_test_sentinel';

		private string $printed = '';

		protected function setUp(): void {
			require_once __DIR__ . '/AdminSettingsSaveStubs.php';
		}

		/**
		 * The plugin's PHP files, relative to the repository root.
		 *
		 * @return string[]
		 */
		private static function plugin_files(): array {
			$root  = dirname( __DIR__, 2 );
			$files = array( 'clicutcl.php' );
			$iter  = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root . '/includes', FilesystemIterator::SKIP_DOTS ) );
			foreach ( $iter as $file ) {
				if ( 'php' === $file->getExtension() ) {
					$files[] = substr( $file->getPathname(), strlen( $root ) + 1 );
				}
			}
			sort( $files );
			return $files;
		}

		/**
		 * A file's PHP source without its comments, so commented-out code does not count.
		 */
		private static function code( string $file ): string {
			$code = '';
			foreach ( token_get_all( (string) file_get_contents( dirname( __DIR__, 2 ) . '/' . $file ) ) as $token ) {
				if ( is_array( $token ) && in_array( $token[0], array( T_COMMENT, T_DOC_COMMENT ), true ) ) {
					$code .= ' ';
					continue;
				}
				$code .= is_array( $token ) ? $token[1] : $token;
			}
			return $code;
		}

		/**
		 * Every `wp_ajax_` handler registered on `$this`, keyed by hook.
		 *
		 * @return array<string,array{string,string}> File and method.
		 */
		public static function handlers(): array {
			$rows = array();
			foreach ( self::plugin_files() as $file ) {
				if ( isset( self::NOT_REGISTERED[ $file ] ) ) {
					continue;
				}
				preg_match_all( "/add_action\(\s*'(wp_ajax_\w+)'\s*,\s*array\(\s*\\\$this\s*,\s*'(\w+)'\s*\)/", self::code( $file ), $found, PREG_SET_ORDER );
				foreach ( $found as $m ) {
					$rows[ $m[1] ] = array( $file, $m[2] );
				}
			}
			return $rows;
		}

		/**
		 * Actions of every `wp_create_nonce( '<action>' )` under includes/.
		 *
		 * @return string[]
		 */
		private static function created_nonce_actions(): array {
			$actions = array();
			foreach ( self::plugin_files() as $file ) {
				if ( 0 === strpos( $file, 'includes/' ) ) {
					preg_match_all( "/wp_create_nonce\(\s*'([^']+)'\s*\)/", self::code( $file ), $m );
					$actions = array_merge( $actions, $m[1] );
				}
			}
			return array_values( array_unique( $actions ) );
		}

		/**
		 * Run one handler with the given nonce and capability answers and return what stopped it.
		 */
		private function run_handler( string $file, string $method, bool $nonce_ok, bool $can ): \RuntimeException {
			$this->assertArrayHasKey( $file, self::OWNERS, "List the class that owns the wp_ajax_ callbacks of $file in OWNERS." );
			require_once dirname( __DIR__, 2 ) . '/' . $file;

			$GLOBALS['clicktrail_test_nonce_ok']            = $nonce_ok;
			$GLOBALS['clicktrail_test_current_user_can']    = $can;
			$GLOBALS['clicktrail_test_nonce_actions']       = array();
			$GLOBALS['clicktrail_test_options']             = array( self::SENTINEL => 'kept' );
			$GLOBALS['clicktrail_test_update_option_calls'] = array();
			$GLOBALS['clicktrail_test_transients']          = array( self::SENTINEL => 'kept' );
			$GLOBALS['clicktrail_test_actions']             = array();
			$GLOBALS['wpdb']                                = new Admin_Ajax_Tripwire_Wpdb();
			$_POST                                          = array( 'nonce' => 'n' );

			$handler = ( new \ReflectionClass( self::OWNERS[ $file ] ) )->newInstanceWithoutConstructor();
			ob_start();
			try {
				$handler->$method();
			} catch ( \RuntimeException $stop ) {
				return $stop;
			} finally {
				$this->printed = (string) ob_get_clean();
			}
			$this->fail( "$method returned without answering." );
		}

		private function assert_no_work(): void {
			$this->assertSame( '', $this->printed, 'nothing printed' );
			$this->assertSame( array( self::SENTINEL => 'kept' ), $GLOBALS['clicktrail_test_options'], 'options unchanged' );
			$this->assertSame( array(), $GLOBALS['clicktrail_test_update_option_calls'], 'no option written' );
			$this->assertSame( array( self::SENTINEL => 'kept' ), $GLOBALS['clicktrail_test_transients'], 'transients unchanged' );
			$this->assertSame( array(), $GLOBALS['clicktrail_test_actions'], 'no action fired' );
			$this->assertSame( array(), $GLOBALS['wpdb']->touched, 'database not used' );
		}

		/**
		 * @dataProvider handlers
		 */
		public function test_refuses_a_user_without_the_capability_before_any_work( string $file, string $method ): void {
			$stop = $this->run_handler( $file, $method, true, false );

			$this->assertInstanceOf( \AdminSettingsSaveResponse::class, $stop, 'answers with a JSON error' );
			$this->assertFalse( $stop->ok );
			$this->assertSame( 403, $stop->status );
			$this->assert_no_work();
		}

		/**
		 * @dataProvider handlers
		 */
		public function test_a_bad_nonce_aborts_before_any_work( string $file, string $method ): void {
			$stop = $this->run_handler( $file, $method, false, true );

			$this->assertNotInstanceOf( \AdminSettingsSaveResponse::class, $stop, 'aborts in check_ajax_referer()' );
			$this->assertSame( 'nonce_failed', $stop->getMessage() );
			$this->assert_no_work();
		}

		/**
		 * @dataProvider handlers
		 */
		public function test_checks_a_nonce_action_the_plugin_creates( string $file, string $method ): void {
			$this->run_handler( $file, $method, false, true );

			$this->assertCount( 1, $GLOBALS['clicktrail_test_nonce_actions'] );
			$this->assertContains( $GLOBALS['clicktrail_test_nonce_actions'][0], self::created_nonce_actions(), 'no wp_create_nonce() under includes/ creates this action, so no request can pass it' );
		}

		public function test_every_wp_ajax_registration_is_covered(): void {
			$covered = array_count_values( array_column( self::handlers(), 0 ) );
			foreach ( self::plugin_files() as $file ) {
				if ( isset( self::NOT_REGISTERED[ $file ] ) ) {
					continue;
				}
				$registered = preg_match_all( "/add_action\(\s*['\"]wp_ajax_/", self::code( $file ) );
				$this->assertSame( $registered, $covered[ $file ] ?? 0, "$file registers a wp_ajax_ hook this test cannot read: use the add_action( 'wp_ajax_<name>', array( \$this, '<method>' ) ) shape or extend handlers()" );
			}
			$this->assertNotEmpty( self::handlers() );
		}

		public function test_not_registered_files_stay_unreferenced(): void {
			foreach ( self::NOT_REGISTERED as $own_file => $class ) {
				foreach ( self::plugin_files() as $file ) {
					if ( $file !== $own_file ) {
						$this->assertDoesNotMatchRegularExpression( '/\b' . preg_quote( $class, '/' ) . '\b/', self::code( $file ),"$file uses $class, so the wp_ajax_ handlers of $own_file may be registered: move it to OWNERS" );
					}
				}
			}
		}
	}
}
