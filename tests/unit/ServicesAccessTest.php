<?php
/**
 * Access gate (spec 040 FR-008 to FR-010, FR-042; SEC-001, SC-009).
 *
 * Each test runs in its own process; the WP-CLI cases define `WP_CLI` in theirs.
 *
 * @package ClickTrail
 */

declare(strict_types=1);

use CLICUTCL\Services\Access;
use PHPUnit\Framework\TestCase;

/**
 * Class ServicesAccessTest
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class ServicesAccessTest extends TestCase {

	private const ROOT = __DIR__ . '/../..';

	protected function setUp(): void {
		require_once dirname( __DIR__ ) . '/helpers/services-doubles.php';
		Services_Test::reset();
	}

	private function assertForbidden( $result ): void {
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'clicktrail_forbidden', $result->get_error_code() );
		$this->assertSame( array( 'status' => 403 ), $result->get_error_data() );
	}

	private function cli(): void {
		define( 'WP_CLI', true );
	}

	// ----- Web runtime (no WP_CLI) -----

	public function test_web_user_without_capability_is_forbidden(): void {
		$this->assertForbidden( Access::from_runtime()->check() );
		$this->assertForbidden( Access::for_current_user()->check() );
		$this->assertFalse( Access::from_runtime()->is_operator() );
	}

	public function test_web_user_with_capability_is_allowed(): void {
		$GLOBALS['clicktrail_test_current_user_can'] = true;
		$GLOBALS['clicktrail_test_current_user_id']  = 1;

		$this->assertTrue( Access::from_runtime()->check() );
		$this->assertTrue( Access::for_current_user()->check() );
	}

	public function test_web_request_without_user_is_never_operator(): void {
		$this->assertFalse( Access::from_runtime()->is_operator(), 'no WP_CLI constant, no operator mode' );
		$this->assertForbidden( Access::from_runtime()->check() );
	}

	public function test_explicit_operator_is_allowed_without_user(): void {
		$this->assertTrue( Access::operator()->is_operator() );
		$this->assertTrue( Access::operator()->check() );
	}

	// ----- WP-CLI runtime -----

	public function test_cli_without_user_outside_cron_is_operator(): void {
		$this->cli();

		$access = Access::from_runtime();
		$this->assertTrue( $access->is_operator() );
		$this->assertTrue( $access->check() );
	}

	public function test_cli_with_restricted_user_is_forbidden(): void {
		$this->cli();
		$GLOBALS['clicktrail_test_current_user_id'] = 7;

		$access = Access::from_runtime();
		$this->assertFalse( $access->is_operator(), '--user is honoured' );
		$this->assertForbidden( $access->check() );
	}

	public function test_cli_with_capable_user_is_allowed_and_not_operator(): void {
		$this->cli();
		$GLOBALS['clicktrail_test_current_user_id']  = 1;
		$GLOBALS['clicktrail_test_current_user_can'] = true;

		$access = Access::from_runtime();
		$this->assertFalse( $access->is_operator() );
		$this->assertTrue( $access->check() );
	}

	public function test_cli_cron_run_without_user_is_forbidden(): void {
		$this->cli();
		$GLOBALS['clicktrail_test_doing_cron'] = true;

		$access = Access::from_runtime();
		$this->assertFalse( $access->is_operator() );
		$this->assertForbidden( $access->check() );
	}

	public function test_for_current_user_is_never_operator_under_cli(): void {
		$this->cli();

		$this->assertFalse( Access::for_current_user()->is_operator() );
		$this->assertForbidden( Access::for_current_user()->check() );
	}

	public function test_mode_is_fixed_when_the_gate_is_built(): void {
		$this->cli();
		$access = Access::from_runtime();
		$GLOBALS['clicktrail_test_current_user_id'] = 7;

		$this->assertTrue( $access->check(), 'a gate built before the user switch keeps its mode' );
		$this->assertForbidden( Access::from_runtime()->check() );
	}

	// ----- Source-level rules -----

	public function test_constructor_is_private(): void {
		$this->assertTrue( ( new \ReflectionMethod( Access::class, '__construct' ) )->isPrivate() );
	}

	public function test_operator_gate_is_built_only_in_allowed_paths(): void {
		$offenders = array();
		foreach ( self::php_files() as $file ) {
			$relative = substr( $file, strlen( realpath( self::ROOT ) ) + 1 );
			if ( 'includes/Services/class-access.php' === $relative || 0 === strpos( $relative, 'includes/CLI/' ) || 0 === strpos( $relative, 'tests/' ) ) {
				continue;
			}
			$source = (string) file_get_contents( $file );
			if ( 1 === preg_match( '/Access::operator\s*\(|new\s+\\\\?(?:CLICUTCL\\\\Services\\\\)?Access\s*\(/', $source ) ) {
				$offenders[] = $relative;
			}
		}

		$this->assertSame( array(), $offenders );
	}

	public function test_services_never_end_the_request(): void {
		foreach ( glob( self::ROOT . '/includes/Services/*.php' ) as $file ) {
			$source = (string) file_get_contents( $file );
			$source = (string) preg_replace( '#/\*.*?\*/|//[^\n]*#s', '', $source );
			$this->assertDoesNotMatchRegularExpression( '/\b(?:wp_die|wp_send_json\w*)\s*\(|\bexit\b|\bdie\s*[(;]/', self::without_abspath_guard( $source ), basename( $file ) );
		}
	}

	/**
	 * The source without the standard `if ( ! defined( 'ABSPATH' ) ) { exit; }` guard every plugin file starts with.
	 *
	 * @param string $source PHP source.
	 * @return string
	 */
	private static function without_abspath_guard( string $source ): string {
		return (string) preg_replace( "/if \\( ! defined\\( 'ABSPATH' \\) \\) \\{\\s*exit;\\s*\\}/", '', $source, 1 );
	}

	/**
	 * Every PHP file of the repository outside vendor/ and .git/.
	 *
	 * @return string[]
	 */
	private static function php_files(): array {
		$root  = realpath( self::ROOT );
		$files = array();
		$it    = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $file ) {
			$path = $file->getPathname();
			if ( 'php' !== $file->getExtension() || preg_match( '#/(?:vendor|node_modules|\.git)/#', $path ) ) {
				continue;
			}
			$files[] = $path;
		}
		return $files;
	}
}
