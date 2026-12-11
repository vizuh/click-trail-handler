<?php
/**
 * Surface boot seam (spec 040 US5, FR-050 to FR-053, SC-007).
 *
 * @package ClickTrail
 */

declare(strict_types=1);

use CLICUTCL\Services\Surfaces;
use PHPUnit\Framework\TestCase;

/**
 * Class SurfacesBootTest
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class SurfacesBootTest extends TestCase {

	protected function setUp(): void {
		require_once dirname( __DIR__ ) . '/helpers/services-doubles.php';
	}

	public function test_boot_without_surfaces_touches_nothing(): void {
		$wpdb = Services_Test::reset();

		Surfaces::boot();

		// Both surfaces ship (041, 042) and boot() loads them; without the Abilities API (WordPress < 6.9)
		// and outside WP-CLI each must stay inert: no hook, option read, write, query or failure.
		$this->assertFalse( function_exists( 'wp_register_ability' ) );
		$this->assertFalse( defined( 'WP_CLI' ) && WP_CLI );
		$this->assertTrue( class_exists( 'CLICUTCL\\Abilities\\Registrar', false ) );
		$this->assertTrue( class_exists( 'CLICUTCL\\CLI\\Commands', false ) );
		$this->assertSame( array(), $GLOBALS['ct_services_hooks'] );
		$this->assertSame( array(), $GLOBALS['ct_services_option_reads'] );
		$this->assertSame( array(), $GLOBALS['clicktrail_test_update_option_calls'] );
		$this->assertSame( array(), $wpdb->log );
		$this->assertSame( array(), Surfaces::failures() );
	}

	public function test_each_surface_is_registered_once(): void {
		Services_Test::reset();
		Services_Test::declare_surface_doubles();

		Surfaces::boot();
		Surfaces::boot();

		$this->assertSame( array( 'CLICUTCL\\Abilities\\Registrar', 'CLICUTCL\\CLI\\Commands' ), $GLOBALS['ct_services_registered'] );
		$this->assertSame( array(), Surfaces::failures() );
	}

	public function test_a_throwing_surface_does_not_stop_the_other(): void {
		Services_Test::reset();
		Services_Test::declare_surface_doubles( array( 'CLICUTCL\\Abilities\\Registrar' ) );

		Surfaces::boot();

		$this->assertSame( array( 'CLICUTCL\\Abilities\\Registrar', 'CLICUTCL\\CLI\\Commands' ), $GLOBALS['ct_services_registered'] );
		$failures = Surfaces::failures();
		$this->assertCount( 1, $failures );
		$this->assertSame( 'CLICUTCL\\Abilities\\Registrar', $failures[0]['class'] );
		$this->assertStringContainsString( 'boot failed', $failures[0]['error'] );
		$this->assertStringNotContainsString( '/home/site', $failures[0]['error'] );
		$this->assertStringNotContainsString( '203.0.113.5', $failures[0]['error'] );
	}

	public function test_surfaces_lists_the_two_planned_classes(): void {
		$this->assertSame( array( 'CLICUTCL\\Abilities\\Registrar', 'CLICUTCL\\CLI\\Commands' ), Surfaces::SURFACES );
	}

	public function test_plugin_file_boots_surfaces_once_at_load_behind_class_exists(): void {
		$source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/clicutcl.php' );

		$this->assertSame( 1, substr_count( $source, 'Surfaces::boot()' ) );
		$guarded = "if ( class_exists( 'CLICUTCL\\\\Services\\\\Surfaces' ) ) {\n\tCLICUTCL\\Services\\Surfaces::boot();\n}";
		$this->assertStringContainsString( $guarded, $source );

		$init_start = strpos( $source, 'function clicutcl_init()' );
		$this->assertNotFalse( $init_start );
		$init_end = strpos( $source, "\n}\n", (int) $init_start );
		$this->assertNotFalse( $init_end );
		$boot_at = strpos( $source, 'Surfaces::boot()' );
		$this->assertTrue( $boot_at < $init_start || $boot_at > $init_end );
		$this->assertGreaterThan( strpos( $source, 'Option_Cache::register_hooks();' ), $boot_at );
	}
}
