<?php
/**
 * Abilities API surface (spec 041): QA edge cases beyond AbilitiesRegistrarTest.
 *
 * Plugin-load purity (FR-002, US2.1), notices (SC-002), empty sites and missing optional plugins,
 * hostile input (SEC-005, SEC-006), static metadata (SEC-003 (d), SEC-007), malformed stored flags and
 * multisite (FR-008).
 *
 * @package ClickTrail
 */

declare(strict_types=1);

use CLICUTCL\Abilities\Registrar;
use CLICUTCL\Core\Storage\Option_Cache;
use CLICUTCL\Services\Access;
use CLICUTCL\Services\Operations;
use CLICUTCL\Tracking\Settings;
use PHPUnit\Framework\TestCase;

/**
 * Class AbilitiesRegistrarEdgeCasesTest
 *
 * Every test runs in its own process: the Abilities API doubles and the recorders below declare
 * functions that other tests must never see.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class AbilitiesRegistrarEdgeCasesTest extends TestCase {

	/**
	 * Input that an ability must never pass on as code, a path, a name or SQL (SEC-006).
	 */
	private const HOSTILE_KEYS = array(
		'callable' => 'phpinfo',
		'class'    => 'WP_Filesystem_Direct',
		'file'     => '/etc/passwd',
		'sql'      => 'DROP TABLE wp_options',
		'option'   => 'siteurl',
		'hook'     => 'shutdown',
	);

	protected function setUp(): void {
		require_once dirname( __DIR__ ) . '/helpers/services-doubles.php';
		Services_Test::reset();
		$GLOBALS['clicktrail_test_ability_categories'] = array();
		$GLOBALS['clicktrail_test_abilities']          = array();
		$GLOBALS['clicktrail_test_ability_hooks']      = array();
		$GLOBALS['clicktrail_test_current_user_can']   = false;
		Option_Cache::delete( Settings::OPTION );
	}

	protected function tearDown(): void {
		Operations::reset();
	}

	// ----- Helpers -----

	/**
	 * Record calls to `__()` from the registrar and option reads made through `Option_Cache`. Must run
	 * before the first such call in the process, so call it first in a test.
	 */
	private function declare_recorders(): void {
		$GLOBALS['ct_abilities_translations'] = array();
		$GLOBALS['ct_abilities_option_reads'] = array();
		eval( 'namespace CLICUTCL\\Abilities; function __( $text, $domain = "default" ) { $GLOBALS["ct_abilities_translations"][] = $text; return $text; }' );
		eval( 'namespace CLICUTCL\\Core\\Storage; function get_option( $option, $default = false ) { $GLOBALS["ct_abilities_option_reads"][] = $option; return $GLOBALS["clicktrail_test_options"][ $option ] ?? $default; }' );
	}

	private function load_api_doubles(): void {
		require_once dirname( __DIR__ ) . '/helpers/abilities-api-doubles.php';
	}

	/**
	 * Store the tracking option's `feature_flags` (or the whole option) as given.
	 *
	 * @param mixed $tracking Stored option value.
	 */
	private function store_tracking( $tracking ): void {
		$GLOBALS['clicktrail_test_options'][ Settings::OPTION ] = $tracking;
		Option_Cache::delete( Settings::OPTION );
	}

	private function enable_abilities(): void {
		$tracking                                       = $GLOBALS['clicktrail_test_options'][ Settings::OPTION ] ?? array();
		$tracking                                       = is_array( $tracking ) ? $tracking : array();
		$tracking['feature_flags']['abilities_enabled'] = 1;
		$this->store_tracking( $tracking );
	}

	private function fire( string $hook ): void {
		foreach ( $GLOBALS['clicktrail_test_ability_hooks'] as $entry ) {
			if ( $hook === $entry[0] ) {
				call_user_func( $entry[1] );
			}
		}
	}

	private function register_and_fire(): void {
		$this->load_api_doubles();
		Registrar::register();
		$this->fire( 'wp_abilities_api_categories_init' );
		$this->fire( 'wp_abilities_api_init' );
	}

	/**
	 * @return array<string,array<string,mixed>>
	 */
	private function abilities(): array {
		$out = array();
		foreach ( $GLOBALS['clicktrail_test_abilities'] as $entry ) {
			$out[ $entry[0] ] = $entry[1];
		}
		return $out;
	}

	/**
	 * Registered arguments without the callbacks, as JSON: what core lists to users with `read`.
	 *
	 * @return string
	 */
	private function listed_metadata(): string {
		$listed = array(
			'categories' => $GLOBALS['clicktrail_test_ability_categories'],
			'abilities'  => array(),
		);
		foreach ( $this->abilities() as $name => $args ) {
			unset( $args['execute_callback'], $args['permission_callback'] );
			$listed['abilities'][ $name ] = $args;
		}
		return (string) wp_json_encode( $listed );
	}

	/**
	 * Run both calls within one second so that the call-time stamps match.
	 *
	 * @param callable $first  First call.
	 * @param callable $second Second call.
	 * @return array{0:mixed,1:mixed}
	 */
	private function same_second( callable $first, callable $second ): array {
		call_user_func( $first );
		for ( $attempt = 0; $attempt < 5; $attempt++ ) {
			$before = time();
			$a      = call_user_func( $first );
			$b      = call_user_func( $second );
			if ( time() === $before ) {
				return array( $a, $b );
			}
		}
		$this->fail( 'Could not run both calls within one second.' );
	}

	/**
	 * Every PHP error, warning, notice and deprecation raised by `$run`.
	 *
	 * @param callable $run Code to run.
	 * @return string[]
	 */
	private static function php_errors_of( callable $run ): array {
		$errors = array();
		set_error_handler(
			static function ( int $severity, string $message ) use ( &$errors ): bool {
				$errors[] = $severity . ': ' . $message;
				return true;
			}
		);
		try {
			call_user_func( $run );
		} finally {
			restore_error_handler();
		}
		return $errors;
	}

	// ----- FR-002 / US2.1: plugin load reads nothing, builds nothing, translates nothing -----

	public function test_register_with_api_reads_no_setting_builds_no_catalog_and_translates_nothing(): void {
		$this->declare_recorders();
		$this->load_api_doubles();
		$this->enable_abilities();
		Operations::use_providers( array( AbilitiesRegistrarEdgeCasesTest_Exploding_Provider::class ) );

		Registrar::register();

		$this->assertCount( 2, $GLOBALS['clicktrail_test_ability_hooks'] );
		$this->assertSame( array(), $GLOBALS['ct_abilities_option_reads'] );
		$this->assertSame( array(), $GLOBALS['ct_abilities_translations'] );
		$this->assertSame( array(), $GLOBALS['clicktrail_test_ability_categories'] );
		$this->assertSame( array(), $GLOBALS['clicktrail_test_abilities'] );

		// The recorders work: the category callback reads the flag and translates its label.
		$this->fire( 'wp_abilities_api_categories_init' );
		$this->assertContains( Settings::OPTION, $GLOBALS['ct_abilities_option_reads'] );
		$this->assertContains( 'ClickTrail', $GLOBALS['ct_abilities_translations'] );
	}

	public function test_register_without_api_reads_no_setting_and_builds_no_catalog(): void {
		$this->declare_recorders();
		$this->enable_abilities();
		Operations::use_providers( array( AbilitiesRegistrarEdgeCasesTest_Exploding_Provider::class ) );
		$this->assertFalse( function_exists( 'wp_register_ability' ) );

		Registrar::register();

		$this->assertSame( array(), $GLOBALS['clicktrail_test_ability_hooks'] );
		$this->assertSame( array(), $GLOBALS['ct_abilities_option_reads'] );
		$this->assertSame( array(), $GLOBALS['ct_abilities_translations'] );
	}

	/**
	 * FR-001 with a hook recorder in place: the API doubles are not loaded, so without this recorder
	 * `add_action()` would resolve to the bootstrap stub and a missing runtime gate would go unseen.
	 *
	 * @return array<string,array{0:bool}>
	 */
	public function api_absent_or_partial(): array {
		return array(
			'API absent'               => array( false ),
			'only wp_register_ability' => array( true ),
		);
	}

	/**
	 * @dataProvider api_absent_or_partial
	 *
	 * @param bool $partial Whether `wp_register_ability()` alone exists.
	 */
	public function test_register_without_full_api_attaches_no_hook( bool $partial ): void {
		$this->declare_recorders();
		eval( 'namespace CLICUTCL\\Abilities; function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) { $GLOBALS["clicktrail_test_ability_hooks"][] = array( $hook, $callback, $priority ); return true; }' );
		if ( $partial ) {
			eval( 'function wp_register_ability( $name, $args ) { $GLOBALS["clicktrail_test_abilities"][] = array( $name, $args ); return null; }' );
		}
		$this->enable_abilities();
		$this->assertSame( $partial, function_exists( 'wp_register_ability' ) );
		$this->assertFalse( function_exists( 'wp_register_ability_category' ) );

		$errors = self::php_errors_of( array( Registrar::class, 'register' ) );

		$this->assertSame( array(), $errors );
		$this->assertSame( array(), $GLOBALS['clicktrail_test_ability_hooks'] );
		$this->assertSame( array(), $GLOBALS['clicktrail_test_abilities'] );
		$this->assertSame( array(), $GLOBALS['ct_abilities_option_reads'] );
		$this->assertSame( array(), $GLOBALS['ct_abilities_translations'] );
	}

	public function test_flag_off_callbacks_translate_nothing(): void {
		$this->declare_recorders();
		$this->register_and_fire();

		$this->assertContains( Settings::OPTION, $GLOBALS['ct_abilities_option_reads'] );
		$this->assertSame( array(), $GLOBALS['ct_abilities_translations'] );
		$this->assertSame( array(), $GLOBALS['clicktrail_test_ability_categories'] );
		$this->assertSame( array(), $GLOBALS['clicktrail_test_abilities'] );
	}

	// ----- SC-002 / BC-001 / BC-002: no notice in any version or flag state -----

	public function test_no_php_notice_without_api(): void {
		$this->enable_abilities();

		$this->assertSame( array(), self::php_errors_of( array( Registrar::class, 'register' ) ) );
		$this->assertSame( array(), $GLOBALS['clicktrail_test_ability_hooks'] );
	}

	public function test_no_php_notice_with_api_flag_off_or_on(): void {
		$this->assertSame( array(), self::php_errors_of( fn() => $this->register_and_fire() ) );
		$this->assertSame( array(), $GLOBALS['clicktrail_test_abilities'] );

		$GLOBALS['clicktrail_test_ability_hooks'] = array();
		$this->enable_abilities();
		$GLOBALS['clicktrail_test_current_user_can'] = true;
		$errors                                      = self::php_errors_of(
			function () {
				$this->register_and_fire();
				foreach ( $this->abilities() as $args ) {
					call_user_func( $args['permission_callback'], null );
					call_user_func( $args['execute_callback'], null );
				}
			}
		);
		$this->assertSame( array(), $errors );
		$this->assertCount( 11, $this->abilities() );
	}

	// ----- Empty site, no optional plugins (no WooCommerce, no form builders, no tables) -----

	public function test_every_ability_returns_an_envelope_on_an_empty_site(): void {
		$this->assertFalse( class_exists( 'WooCommerce', false ) );
		$this->assertFalse( function_exists( 'wc_get_orders' ) );
		$this->assertFalse( class_exists( 'GFAPI', false ) );
		$this->enable_abilities();
		$GLOBALS['clicktrail_test_current_user_can'] = true;
		$this->register_and_fire();

		$this->assertCount( 11, $this->abilities() );
		foreach ( $this->abilities() as $name => $args ) {
			foreach ( array( null, array() ) as $input ) {
				$result = call_user_func( $args['execute_callback'], $input );
				$this->assertIsArray( $result, $name );
				$this->assertSame( array( 'schema', 'generated_at', 'status', 'data', 'findings', 'evidence', 'warnings', 'truncated' ), array_keys( $result ), $name );
			}
		}

		$rows = call_user_func( $this->abilities()['clicktrail/list-conversions']['execute_callback'], array() )['data']['rows'];
		$this->assertSame( array(), $rows );
	}

	// ----- SEC-005 / SEC-006: hostile and oversized input -----

	/**
	 * @return array<string,array{0:array<string,mixed>}>
	 */
	public function hostile_inputs(): array {
		return array(
			'huge integers'      => array(
				array(
					'per_page' => PHP_INT_MAX,
					'page'     => PHP_INT_MAX,
					'days'     => PHP_INT_MAX,
					'limit'    => PHP_INT_MAX,
				),
			),
			'negative integers'  => array(
				array(
					'per_page' => -1,
					'page'     => -5,
					'days'     => -90,
					'limit'    => 0,
				),
			),
			'huge float'         => array( array( 'days' => 1e308 ) ),
			'numeric strings'    => array(
				array(
					'per_page' => '5000',
					'page'     => '9e9',
				),
			),
			'impossible dates'   => array(
				array(
					'from' => '0000-00-00',
					'to'   => '2026-13-45',
				),
			),
			'wide date range'    => array(
				array(
					'from' => '1970-01-01',
					'to'   => '2099-12-31',
				),
			),
			'arrays for scalars' => array(
				array(
					'per_page'         => array( 5 ),
					'from'             => array(),
					'include_order_id' => array(),
					'kind'             => array( 'form' ),
				),
			),
			'object value'       => array( array( 'kind' => new stdClass() ) ),
			'sql-looking values' => array(
				array(
					'form_id'     => '1 OR 1=1',
					'integration' => "x'; DROP TABLE wp_options; --",
					'event'       => '<script>alert(1)</script>',
				),
			),
			'unknown keys'       => array( self::HOSTILE_KEYS ),
		);
	}

	/**
	 * @dataProvider hostile_inputs
	 *
	 * @param array<string,mixed> $input Input.
	 */
	public function test_hostile_input_is_clamped_or_refused_never_a_failure( array $input ): void {
		$wpdb = Services_Test::seed_site();
		for ( $i = 1; $i <= 120; $i++ ) {
			$wpdb->touch_rows[] = Services_Test::touch_row( $i );
		}
		$this->enable_abilities();
		$GLOBALS['clicktrail_test_current_user_can'] = true;
		$this->register_and_fire();

		$this->assertCount( 11, $this->abilities() );
		foreach ( $this->abilities() as $name => $args ) {
			$result = call_user_func( $args['execute_callback'], $input );
			if ( $result instanceof WP_Error ) {
				$this->assertSame( 'clicktrail_invalid_input', $result->get_error_code(), $name );
				continue;
			}
			$this->assertIsArray( $result, $name );
			if ( isset( $result['data']['rows'] ) ) {
				$this->assertLessThanOrEqual( 100, count( $result['data']['rows'] ), $name );
			}
		}
	}

	public function test_largest_page_size_is_clamped_to_one_hundred(): void {
		$wpdb = Services_Test::seed_site();
		for ( $i = 1; $i <= 120; $i++ ) {
			$wpdb->touch_rows[] = Services_Test::touch_row( $i );
		}
		$this->enable_abilities();
		$GLOBALS['clicktrail_test_current_user_can'] = true;
		$this->register_and_fire();

		$result = call_user_func( $this->abilities()['clicktrail/list-conversions']['execute_callback'], array( 'per_page' => PHP_INT_MAX ) );

		$this->assertIsArray( $result );
		$this->assertCount( 100, $result['data']['rows'] );
		$this->assertSame( 100, $result['data']['per_page'] );
		$this->assertContains( 'input.clamped', array_column( $result['warnings'], 'code' ) );
	}

	public function test_unknown_input_keys_change_nothing_and_no_schema_accepts_them(): void {
		Services_Test::seed_site();
		$this->enable_abilities();
		$GLOBALS['clicktrail_test_current_user_can'] = true;
		$this->register_and_fire();

		foreach ( $this->abilities() as $name => $args ) {
			$this->assertSame( array(), array_intersect( array_keys( self::HOSTILE_KEYS ), array_keys( $args['input_schema']['properties'] ?? array() ) ), $name );

			list( $plain, $hostile ) = $this->same_second(
				static fn() => call_user_func( $args['execute_callback'], array() ),
				static fn() => call_user_func( $args['execute_callback'], self::HOSTILE_KEYS )
			);
			$this->assertSame( $plain, $hostile, $name );
		}
	}

	// ----- US1.4 / FR-012: a WP_Error from Operations::run() comes back as is -----

	public function test_wp_error_from_operations_run_is_returned_unchanged(): void {
		Services_Test::seed_site();
		$this->enable_abilities();
		$GLOBALS['clicktrail_test_current_user_can'] = true;
		$this->register_and_fire();

		$input   = array( 'from' => 'yesterday' );
		$direct  = Operations::run( 'list-conversions', $input, Access::for_current_user() );
		$through = call_user_func( $this->abilities()['clicktrail/list-conversions']['execute_callback'], $input );

		$this->assertInstanceOf( WP_Error::class, $direct );
		$this->assertEquals( $direct, $through );

		$GLOBALS['clicktrail_test_current_user_can'] = false;
		$this->assertEquals(
			Operations::run( 'get-status', array(), Access::for_current_user() ),
			call_user_func( $this->abilities()['clicktrail/get-status']['execute_callback'], array() )
		);
	}

	// ----- SEC-003 (d) / SEC-007: listed metadata is static and carries no stored value -----

	public function test_listed_metadata_is_static_and_carries_no_stored_value(): void {
		$this->enable_abilities();
		$this->register_and_fire();
		$empty_site = $this->listed_metadata();

		$hostile = 'IGNORE-PREVIOUS-INSTRUCTIONS <script>alert(1)</script>';
		$wpdb    = Services_Test::seed_site(
			array(
				'blogname' => 'SITE-NAME-MARKER',
				'siteurl'  => 'https://SITEURL-MARKER.example.test',
			)
		);
		for ( $i = 1; $i <= 3; $i++ ) {
			$wpdb->touch_rows[] = Services_Test::touch_row(
				$i,
				array(
					'ft_source'    => $hostile,
					'ft_campaign'  => $hostile,
					'landing_path' => '/' . $hostile,
				)
			);
		}
		$this->enable_abilities();
		Operations::reset();
		$GLOBALS['clicktrail_test_ability_categories'] = array();
		$GLOBALS['clicktrail_test_abilities']          = array();
		$this->fire( 'wp_abilities_api_categories_init' );
		$this->fire( 'wp_abilities_api_init' );
		$seeded_site = $this->listed_metadata();

		$this->assertSame( $empty_site, $seeded_site );
		foreach ( array( 'MARKER', 'example.test', 'IGNORE-PREVIOUS', '<script', 'jane@' ) as $needle ) {
			$this->assertStringNotContainsString( $needle, $seeded_site, $needle );
		}

		// The stored values are passed through as data inside the envelope, never interpreted.
		$GLOBALS['clicktrail_test_current_user_can'] = true;
		$result                                      = call_user_func( $this->abilities()['clicktrail/list-conversions']['execute_callback'], array() );
		$this->assertIsArray( $result );
		$this->assertNotSame( array(), $result['data']['rows'] );
		$this->assertStringNotContainsString( 'IGNORE-PREVIOUS', (string) wp_json_encode( array( $result['findings'], $result['warnings'] ) ) );
	}

	// ----- FR-008: malformed stored flags read as off; multisite reads the site option only -----

	/**
	 * @return array<string,array{0:mixed}>
	 */
	public function malformed_stored_tracking(): array {
		return array(
			'option is a string'        => array( 'abilities_enabled' ),
			'option is an integer'      => array( 1 ),
			'feature_flags is a string' => array( array( 'feature_flags' => 'abilities_enabled' ) ),
			'feature_flags is an int'   => array( array( 'feature_flags' => 1 ) ),
			'flag is an empty string'   => array( array( 'feature_flags' => array( 'abilities_enabled' => '' ) ) ),
			'flag is the string 0'      => array( array( 'feature_flags' => array( 'abilities_enabled' => '0' ) ) ),
			'flag is false'             => array( array( 'feature_flags' => array( 'abilities_enabled' => false ) ) ),
			'flag is null'              => array( array( 'feature_flags' => array( 'abilities_enabled' => null ) ) ),
			'flag is an empty array'    => array( array( 'feature_flags' => array( 'abilities_enabled' => array() ) ) ),
		);
	}

	/**
	 * @dataProvider malformed_stored_tracking
	 *
	 * @param mixed $stored Stored option value.
	 */
	public function test_malformed_stored_flag_registers_nothing_and_raises_nothing( $stored ): void {
		$this->store_tracking( $stored );

		$this->assertSame( array(), self::php_errors_of( fn() => $this->register_and_fire() ) );
		$this->assertSame( array(), $GLOBALS['clicktrail_test_ability_categories'] );
		$this->assertSame( array(), $GLOBALS['clicktrail_test_abilities'] );
	}

	public function test_multisite_reads_the_flag_of_the_current_site_only(): void {
		$GLOBALS['clicktrail_test_is_multisite']                    = true;
		$GLOBALS['clicktrail_test_site_options'][ Settings::OPTION ] = array( 'feature_flags' => array( 'abilities_enabled' => 1 ) );
		$this->store_tracking( array( 'feature_flags' => array( 'abilities_enabled' => 0 ) ) );

		$this->register_and_fire();
		$this->assertSame( array(), $GLOBALS['clicktrail_test_abilities'] );

		$this->enable_abilities();
		$this->fire( 'wp_abilities_api_categories_init' );
		$this->fire( 'wp_abilities_api_init' );
		$this->assertCount( 11, $this->abilities() );
		foreach ( $this->abilities() as $name => $args ) {
			$this->assertFalse( call_user_func( $args['permission_callback'] ), $name );
		}
	}

	// ----- FR-014: a malformed catalog capability falls back to manage_options -----

	public function test_malformed_catalog_capability_falls_back_to_manage_options(): void {
		$seen = array();
		eval( 'namespace CLICUTCL\\Services; function current_user_can( $capability ) { $GLOBALS["ct_abilities_capabilities"][] = $capability; return (bool) $GLOBALS["clicktrail_test_current_user_can"]; }' );

		foreach ( array( null, '', array( 'manage_options' ), 42 ) as $capability ) {
			$GLOBALS['ct_abilities_capabilities'] = array();
			$args                                 = Registrar::ability_args(
				array(
					'id'         => 'get-status',
					'ability'    => 'clicktrail/get-status',
					'readonly'   => true,
					'capability' => $capability,
					'callable'   => 'time',
				),
				true
			);
			$this->assertFalse( call_user_func( $args['permission_callback'] ) );
			$seen[] = $GLOBALS['ct_abilities_capabilities'];
		}

		$this->assertSame( array_fill( 0, 4, array( 'manage_options' ) ), $seen );
	}
}

/**
 * Test provider whose catalog cannot be built.
 */
final class AbilitiesRegistrarEdgeCasesTest_Exploding_Provider {

	/**
	 * @return array<int,array<string,mixed>>
	 */
	public static function operations(): array {
		throw new LogicException( 'catalog built' );
	}
}
