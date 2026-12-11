<?php
/**
 * Abilities API surface (spec 041): registration, flag gate, permission and pass-through.
 *
 * @package ClickTrail
 */

declare(strict_types=1);

use CLICUTCL\Abilities\Registrar;
use CLICUTCL\Core\Storage\Option_Cache;
use CLICUTCL\Services\Access;
use CLICUTCL\Services\Operations;
use CLICUTCL\Services\Surfaces;
use CLICUTCL\Tracking\Settings;
use PHPUnit\Framework\TestCase;

/**
 * Class AbilitiesRegistrarTest
 *
 * Every test runs in its own process: the Abilities API doubles declare global functions that the
 * "API absent" tests must never see, and one test defines `WP_CLI`.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class AbilitiesRegistrarTest extends TestCase {

	/**
	 * Keywords of WordPress's JSON Schema subset that a registered schema may use (FR-011).
	 */
	private const SCHEMA_KEYWORDS = array( 'type', 'properties', 'items', 'enum', 'required', 'default', 'minimum', 'maximum', 'minLength', 'maxLength', 'minItems', 'maxItems', 'format', 'additionalProperties', 'description', 'title' );

	/**
	 * Keywords an input schema must not carry: core would reject what Operations::run() clamps or ignores (FR-018).
	 */
	private const INPUT_FORBIDDEN = array( 'minimum', 'maximum', 'pattern', 'additionalProperties' );

	private const ARG_KEYS = array( 'label', 'description', 'category', 'input_schema', 'output_schema', 'execute_callback', 'permission_callback', 'meta' );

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

	private function load_api_doubles(): void {
		require_once dirname( __DIR__ ) . '/helpers/abilities-api-doubles.php';
	}

	private function store_flag( ?int $value ): void {
		$tracking = $GLOBALS['clicktrail_test_options'][ Settings::OPTION ] ?? array();
		$tracking = is_array( $tracking ) ? $tracking : array();
		if ( null === $value ) {
			unset( $tracking['feature_flags']['abilities_enabled'] );
		} else {
			$tracking['feature_flags']['abilities_enabled'] = $value;
		}
		$GLOBALS['clicktrail_test_options'][ Settings::OPTION ] = $tracking;
		Option_Cache::delete( Settings::OPTION );
	}

	private function enable_abilities(): void {
		$this->store_flag( 1 );
	}

	/**
	 * Call every recorded callback of a hook.
	 *
	 * @param string $hook Hook name.
	 */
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
	 * Recorded abilities, name => args, in registration order.
	 *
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
	 * Ability names of the runnable read-only operations in every exported catalog snapshot.
	 *
	 * @return string[]
	 */
	private function snapshot_ability_names(): array {
		$names = array();
		$files = glob( dirname( __DIR__, 2 ) . '/docs/reference/agent-operations/*.json' );
		$this->assertNotEmpty( $files );
		foreach ( (array) $files as $file ) {
			$catalog = json_decode( (string) file_get_contents( $file ), true );
			$this->assertIsArray( $catalog, $file );
			foreach ( $catalog['operations'] as $operation ) {
				if ( true === $operation['readonly'] && 'planned' !== ( $operation['status'] ?? null ) && null !== $operation['ability'] ) {
					$names[] = $operation['ability'];
				}
			}
		}
		return $names;
	}

	/**
	 * An operation definition built by hand.
	 *
	 * @param array<string,mixed> $over Replacing keys.
	 * @return array<string,mixed>
	 */
	private static function operation( array $over = array() ): array {
		return array_merge(
			array(
				'id'            => 'get-status',
				'ability'       => 'clicktrail/get-status',
				'cli'           => 'status',
				'label'         => 'Label',
				'description'   => 'Description',
				'schema'        => 'clicktrail/status.v1',
				'readonly'      => true,
				'capability'    => 'manage_options',
				'input_schema'  => array(
					'type'       => 'object',
					'properties' => array(),
				),
				'output_schema' => array( 'type' => 'object' ),
				'callable'      => 'time',
			),
			$over
		);
	}

	/**
	 * Keywords outside `$allowed` used anywhere in a schema, as `path:keyword`.
	 *
	 * @param mixed    $schema  Schema.
	 * @param string[] $allowed Allowed keywords.
	 * @param string   $path    Path so far.
	 * @return string[]
	 */
	private static function keywords_outside( $schema, array $allowed, string $path = '' ): array {
		if ( ! is_array( $schema ) ) {
			return array();
		}
		$bad = array();
		foreach ( $schema as $keyword => $value ) {
			if ( ! in_array( $keyword, $allowed, true ) ) {
				$bad[] = $path . ':' . $keyword;
			}
			if ( 'properties' === $keyword && is_array( $value ) ) {
				foreach ( $value as $name => $sub ) {
					$bad = array_merge( $bad, self::keywords_outside( $sub, $allowed, $path . '/' . $name ) );
				}
			} elseif ( in_array( $keyword, array( 'items', 'additionalProperties' ), true ) && is_array( $value ) ) {
				$subs = array_is_list( $value ) ? $value : array( $value );
				foreach ( $subs as $sub ) {
					$bad = array_merge( $bad, self::keywords_outside( $sub, $allowed, $path . '/' . $keyword ) );
				}
			}
		}
		return $bad;
	}

	/**
	 * Run `$first` and `$second` within one second (after a warm-up call that fills read caches), so
	 * that the call-time stamps match. Returns both results.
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

	private function seed_capable_site(): Services_Test_Wpdb {
		$wpdb = Services_Test::seed_site();
		for ( $i = 1; $i <= 150; $i++ ) {
			$wpdb->touch_rows[] = Services_Test::touch_row( $i );
		}
		$this->enable_abilities();
		$GLOBALS['clicktrail_test_current_user_can'] = true;
		return $wpdb;
	}

	// ----- User Story 2: no Abilities API (WordPress 6.5 to 6.8) -----

	public function test_register_without_abilities_api_adds_no_hook_and_raises_nothing(): void {
		$this->enable_abilities();
		$this->assertFalse( function_exists( 'wp_register_ability' ) );
		$this->assertFalse( function_exists( 'wp_register_ability_category' ) );

		Registrar::register();

		$this->assertSame( array(), $GLOBALS['clicktrail_test_ability_hooks'] );
		$this->assertSame( array(), $GLOBALS['clicktrail_test_ability_categories'] );
		$this->assertSame( array(), $GLOBALS['clicktrail_test_abilities'] );
		$this->assertFalse( function_exists( 'CLICUTCL\\Abilities\\add_action' ) );
	}

	public function test_register_with_only_one_api_function_is_inert(): void {
		$this->enable_abilities();
		eval( 'function wp_register_ability( $name, $args ) { $GLOBALS["clicktrail_test_abilities"][] = array( $name, $args ); return null; }' );
		$this->assertFalse( function_exists( 'wp_register_ability_category' ) );

		Registrar::register();

		$this->assertSame( array(), $GLOBALS['clicktrail_test_ability_hooks'] );
		$this->assertSame( array(), $GLOBALS['clicktrail_test_ability_categories'] );
		$this->assertSame( array(), $GLOBALS['clicktrail_test_abilities'] );
	}

	public function test_api_defined_after_register_is_not_available(): void {
		$this->enable_abilities();
		Registrar::register();
		$this->load_api_doubles();
		$this->assertTrue( function_exists( 'wp_register_ability' ) );

		$this->assertFalse( Registrar::available() );
		$this->assertSame( array(), $GLOBALS['clicktrail_test_ability_hooks'] );
	}

	public function test_available_once_register_attached_the_hooks(): void {
		$this->load_api_doubles();
		$this->assertFalse( Registrar::available() );

		Registrar::register();

		$this->assertTrue( Registrar::available() );
	}

	// ----- User Story 1: abilities from the catalog -----

	public function test_register_hooks_both_actions_and_registers_nothing_yet(): void {
		$this->load_api_doubles();

		Registrar::register();
		$this->assertSame(
			array(
				array( 'wp_abilities_api_categories_init', array( Registrar::class, 'register_category' ), 10 ),
				array( 'wp_abilities_api_init', array( Registrar::class, 'register_abilities' ), 10 ),
			),
			$GLOBALS['clicktrail_test_ability_hooks']
		);

		$GLOBALS['clicktrail_test_ability_hooks'] = array();
		$this->enable_abilities();
		Registrar::register();
		$this->assertSame( array( 'wp_abilities_api_categories_init', 'wp_abilities_api_init' ), array_column( $GLOBALS['clicktrail_test_ability_hooks'], 0 ) );

		$this->assertSame( array(), $GLOBALS['clicktrail_test_ability_categories'] );
		$this->assertSame( array(), $GLOBALS['clicktrail_test_abilities'] );
	}

	public function test_surfaces_boot_attaches_the_registrar_hooks(): void {
		$this->load_api_doubles();

		Surfaces::boot();

		$this->assertSame( array( 'wp_abilities_api_categories_init', 'wp_abilities_api_init' ), array_column( $GLOBALS['clicktrail_test_ability_hooks'], 0 ) );
		$this->assertSame( array(), Surfaces::failures() );
	}

	public function test_category_callback_registers_clicktrail_category_once(): void {
		$this->enable_abilities();
		$this->register_and_fire();

		$this->assertCount( 1, $GLOBALS['clicktrail_test_ability_categories'] );
		list( $slug, $args ) = $GLOBALS['clicktrail_test_ability_categories'][0];
		$this->assertSame( 'clicktrail', $slug );
		$this->assertSame( array( 'label', 'description' ), array_keys( $args ) );
		$this->assertIsString( $args['label'] );
		$this->assertNotSame( '', $args['label'] );
		$this->assertIsString( $args['description'] );
		$this->assertNotSame( '', $args['description'] );
	}

	public function test_registered_names_match_catalog_snapshot(): void {
		$this->enable_abilities();
		$this->register_and_fire();

		$names = array_column( $GLOBALS['clicktrail_test_abilities'], 0 );
		$this->assertSame( $this->snapshot_ability_names(), $names );
		$this->assertCount( 11, $names );
		$this->assertContains( 'clicktrail/run-doctor', $names );
		$this->assertContains( 'clicktrail/get-tracking-health', $names );
		$this->assertContains( 'clicktrail/get-attribution-summary', $names );
		$this->assertContains( 'clicktrail/plan-repair', $names );
		$this->assertNotContains( 'clicktrail/run-test', $names );
		$this->assertNotContains( 'clicktrail/apply-repair', $names );
	}

	public function test_ability_args_use_only_supported_keys(): void {
		$this->enable_abilities();
		$this->register_and_fire();

		$this->assertNotEmpty( $this->abilities() );
		foreach ( $this->abilities() as $name => $args ) {
			$this->assertSame( self::ARG_KEYS, array_keys( $args ), $name );
			$this->assertArrayNotHasKey( 'required_capabilities', $args, $name );
			$this->assertArrayNotHasKey( 'ability_class', $args, $name );
			$this->assertSame( array( 'annotations', 'show_in_rest', 'public' ), array_keys( $args['meta'] ), $name );
			$this->assertSame( 'clicktrail', $args['category'], $name );
			$this->assertIsCallable( $args['execute_callback'], $name );
			$this->assertIsCallable( $args['permission_callback'], $name );
			$this->assertIsString( $args['label'], $name );
			$this->assertNotSame( '', $args['label'], $name );
			$this->assertIsString( $args['description'], $name );
			$this->assertNotSame( '', $args['description'], $name );
		}
	}

	public function test_every_ability_is_annotated_readonly(): void {
		$this->enable_abilities();
		$this->register_and_fire();

		$this->assertNotEmpty( $this->abilities() );
		foreach ( $this->abilities() as $name => $args ) {
			$this->assertSame(
				array(
					'readonly'    => true,
					'destructive' => false,
					'idempotent'  => true,
				),
				$args['meta']['annotations'],
				$name
			);
		}
	}

	public function test_input_schema_is_object_with_top_level_default(): void {
		$this->enable_abilities();
		$this->register_and_fire();

		foreach ( $this->abilities() as $name => $args ) {
			$this->assertSame( 'object', $args['input_schema']['type'], $name );
			$this->assertArrayHasKey( 'default', $args['input_schema'], $name );
			$this->assertIsArray( $args['input_schema']['default'], $name );
		}

		$catalog = Operations::all();
		foreach ( $this->abilities() as $name => $args ) {
			$operation = null;
			foreach ( $catalog as $candidate ) {
				if ( $name === $candidate['ability'] ) {
					$operation = $candidate;
				}
			}
			$this->assertNotNull( $operation, $name );
			$this->assertSame( $operation['output_schema'], $args['output_schema'], $name );
			$this->assertSame( $operation['label'], $args['label'], $name );
			$this->assertSame( $operation['description'], $args['description'], $name );
		}
	}

	/**
	 * @return array<string,array{0:array<string,mixed>,1:array<string,mixed>}>
	 */
	public function input_schema_cases(): array {
		$properties = array(
			'kind' => array(
				'type'        => 'string',
				'enum'        => array( 'a', 'b' ),
				'default'     => 'a',
				'description' => 'Kind.',
			),
		);
		return array(
			'no default gains an empty one'  => array(
				array(
					'type'       => 'object',
					'properties' => $properties,
				),
				array(
					'type'       => 'object',
					'properties' => $properties,
					'default'    => array(),
				),
			),
			'existing default is kept'       => array(
				array(
					'type'       => 'object',
					'properties' => $properties,
					'default'    => array( 'kind' => 'b' ),
				),
				array(
					'type'       => 'object',
					'properties' => $properties,
					'default'    => array( 'kind' => 'b' ),
				),
			),
			'empty properties is dropped'    => array(
				array(
					'type'       => 'object',
					'properties' => array(),
				),
				array(
					'type'    => 'object',
					'default' => array(),
				),
			),
			'no type becomes an object'      => array(
				array(),
				array(
					'type'    => 'object',
					'default' => array(),
				),
			),
			'bounds are neither added nor stripped' => array(
				array(
					'type'                 => 'object',
					'properties'           => array(
						'n' => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
					),
					'additionalProperties' => false,
					'default'              => array(),
				),
				array(
					'type'                 => 'object',
					'properties'           => array(
						'n' => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
					),
					'additionalProperties' => false,
					'default'              => array(),
				),
			),
		);
	}

	/**
	 * @dataProvider input_schema_cases
	 *
	 * @param array<string,mixed> $catalog  Catalog input schema.
	 * @param array<string,mixed> $expected Registered input schema.
	 */
	public function test_input_schema_normalisation( array $catalog, array $expected ): void {
		$args = Registrar::ability_args( self::operation( array( 'input_schema' => $catalog ) ), true );

		$this->assertSame( $expected, $args['input_schema'] );
	}

	public function test_schemas_use_only_wordpress_supported_keywords(): void {
		$this->enable_abilities();
		$this->register_and_fire();

		$this->assertNotEmpty( $this->abilities() );
		foreach ( $this->abilities() as $name => $args ) {
			$this->assertSame( array(), self::keywords_outside( $args['input_schema'], self::SCHEMA_KEYWORDS ), $name . ' input_schema' );
			$this->assertSame( array(), self::keywords_outside( $args['output_schema'], self::SCHEMA_KEYWORDS ), $name . ' output_schema' );

			$allowed = array_values( array_diff( self::SCHEMA_KEYWORDS, self::INPUT_FORBIDDEN ) );
			$this->assertSame(
				array(),
				self::keywords_outside( $args['input_schema'], $allowed ),
				$name . ': input schemas must not declare minimum, maximum, pattern or additionalProperties (core would reject what Operations::run() clamps). Fix the providing catalog (040 Core_Operations, 044 Repair_Operations), not the registrar.'
			);
		}
	}

	public function test_registered_input_schemas_never_encode_properties_as_a_json_array(): void {
		$this->enable_abilities();
		$this->register_and_fire();

		$this->assertNotEmpty( $this->abilities() );
		foreach ( $this->abilities() as $name => $args ) {
			$json = (string) wp_json_encode( $args['input_schema'] );
			$this->assertStringNotContainsString( '"properties":[]', $json, $name . ': JSON Schema requires properties to be an object' );
		}
	}

	public function test_keyword_walk_finds_nested_keywords(): void {
		$schema = array(
			'type'       => 'object',
			'properties' => array(
				'codes' => array(
					'type'  => 'array',
					'items' => array(
						'type'    => 'string',
						'pattern' => '^a$',
					),
				),
				'oneOf' => array( 'type' => 'string' ),
			),
			'anyOf'      => array(),
		);

		$this->assertSame( array( '/codes/items:pattern', ':anyOf' ), self::keywords_outside( $schema, self::SCHEMA_KEYWORDS ) );
	}

	public function test_execute_returns_the_operations_run_result_unchanged(): void {
		$this->seed_capable_site();
		$this->register_and_fire();

		$catalog = Operations::all();
		$this->assertCount( 11, $this->abilities() );
		foreach ( $catalog as $id => $operation ) {
			$args  = $this->abilities()[ $operation['ability'] ];
			$input = 'list-conversions' === $id ? array( 'per_page' => 5 ) : array();

			list( $direct, $through ) = $this->same_second(
				static fn() => Operations::run( $id, $input, Access::for_current_user() ),
				static fn() => call_user_func( $args['execute_callback'], $input )
			);

			$this->assertIsArray( $direct, $id );
			$this->assertIsArray( $through, $id );
			$this->assertSame( $direct, $through, $id );
			$this->assertSame( array_keys( $direct ), array_keys( $through ), $id );
		}

		$conversions = $this->abilities()['clicktrail/list-conversions'];
		$this->assertCount( 5, call_user_func( $conversions['execute_callback'], array( 'per_page' => 5 ) )['data']['rows'] );

		$invalid = call_user_func( $conversions['execute_callback'], array( 'from' => 'yesterday' ) );
		$this->assertInstanceOf( WP_Error::class, $invalid );
		$this->assertSame( 'clicktrail_invalid_input', $invalid->get_error_code() );

		$status = $this->abilities()['clicktrail/get-status'];
		foreach ( array( null, 'not an array', 42 ) as $raw ) {
			list( $direct, $through ) = $this->same_second(
				static fn() => Operations::run( 'get-status', array(), Access::for_current_user() ),
				static fn() => call_user_func( $status['execute_callback'], $raw )
			);
			$this->assertSame( $direct, $through );
		}
	}

	public function test_oversized_input_is_clamped_not_rejected(): void {
		$this->seed_capable_site();
		$this->register_and_fire();

		$result = call_user_func( $this->abilities()['clicktrail/list-conversions']['execute_callback'], array( 'per_page' => 5000 ) );

		$this->assertIsArray( $result );
		$this->assertCount( 100, $result['data']['rows'] );
		$this->assertContains( 'input.clamped', array_column( $result['warnings'], 'code' ) );
	}

	/**
	 * @return array<string,array{0:array<string,mixed>}>
	 */
	public function non_registrable_cases(): array {
		return array(
			'not read-only'           => array( array( 'readonly' => false ) ),
			'read-only not boolean'   => array( array( 'readonly' => 1 ) ),
			'planned entry'           => array(
				array(
					'id'       => 'run-test',
					'ability'  => 'clicktrail/run-test',
					'status'   => 'planned',
					'callable' => null,
				),
			),
			'no ability name'         => array( array( 'ability' => null ) ),
			'no callable'             => array( array( 'callable' => null ) ),
			'callable not callable'   => array( array( 'callable' => 'clicktrail_no_such_function' ) ),
			'no id'                   => array( array( 'id' => '' ) ),
			'uppercase name'          => array( array( 'ability' => 'clicktrail/Bad_Name' ) ),
			'other namespace'         => array( array( 'ability' => 'other/get-status' ) ),
			'nested name'             => array( array( 'ability' => 'clicktrail/a/b' ) ),
			'trailing newline'        => array( array( 'ability' => "clicktrail/get-status\n" ) ),
		);
	}

	/**
	 * @dataProvider non_registrable_cases
	 *
	 * @param array<string,mixed> $over Replacing keys.
	 */
	public function test_non_registrable_operations_are_skipped( array $over ): void {
		$operation = self::operation( $over );
		$this->assertFalse( Registrar::is_registrable( $operation ) );

		AbilitiesRegistrarTest_Provider::$operations = array( $operation );
		Operations::use_providers( array( AbilitiesRegistrarTest_Provider::class ) );
		$this->enable_abilities();
		$this->register_and_fire();

		$this->assertSame( array(), $GLOBALS['clicktrail_test_abilities'] );
	}

	public function test_provider_operations_register_without_a_registrar_change(): void {
		$this->assertTrue( Registrar::is_registrable( self::operation() ) );
		$this->assertTrue(
			Registrar::is_registrable(
				self::operation(
					array(
						'id'      => 'plan-repair',
						'ability' => 'clicktrail/plan-repair',
					)
				)
			)
		);
		$this->assertTrue(
			Registrar::is_registrable(
				self::operation(
					array(
						'id'      => 'doctor',
						'ability' => 'clicktrail/run-doctor',
					)
				)
			)
		);

		AbilitiesRegistrarTest_Provider::$operations = array(
			self::operation(
				array(
					'id'      => 'plan-repair',
					'ability' => 'clicktrail/plan-repair',
					'label'   => 'First',
				)
			),
			self::operation(
				array(
					'id'      => 'plan-repair-copy',
					'ability' => 'clicktrail/plan-repair',
					'label'   => 'Second',
				)
			),
		);
		Operations::use_providers( array( 'CLICUTCL\\Services\\Core_Operations', AbilitiesRegistrarTest_Provider::class ) );
		$this->enable_abilities();
		$this->register_and_fire();

		$names = array_column( $GLOBALS['clicktrail_test_abilities'], 0 );
		$this->assertSame( 1, count( array_keys( $names, 'clicktrail/plan-repair', true ) ) );
		$this->assertSame( 'clicktrail/plan-repair', end( $names ) );
		$this->assertSame( 'First', $this->abilities()['clicktrail/plan-repair']['label'] );
		$this->assertCount( 11, $names );
	}

	public function test_execute_converts_a_throwable_into_a_fixed_error(): void {
		AbilitiesRegistrarTest_Provider::$operations = array(
			self::operation(
				array(
					'id'       => 'explode',
					'ability'  => 'clicktrail/explode',
					'callable' => array( AbilitiesRegistrarTest_Provider::class, 'explode' ),
				)
			),
		);
		Operations::use_providers( array( AbilitiesRegistrarTest_Provider::class ) );
		$this->enable_abilities();
		$GLOBALS['clicktrail_test_current_user_can'] = true;
		$this->register_and_fire();

		$error = call_user_func( $this->abilities()['clicktrail/explode']['execute_callback'], array() );

		$this->assertInstanceOf( WP_Error::class, $error );
		$this->assertSame( 'clicktrail_ability_failed', $error->get_error_code() );
		$dump = serialize( $error ) . var_export( $error->get_error_data(), true );
		$this->assertStringNotContainsString( 'secret-token-123', $dump );
		$this->assertStringNotContainsString( '/var/www', $dump );
		$this->assertStringNotContainsString( 'RuntimeException', $dump );
		$this->assertStringContainsString( "__( 'The ClickTrail operation could not be completed.', 'click-trail-handler' )", (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/Abilities/class-registrar.php' ) );
	}

	public function test_registrar_performs_no_write_and_no_query(): void {
		$source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/Abilities/class-registrar.php' );

		foreach ( array( '$wpdb', 'update_option', 'add_option', 'delete_option', 'set_transient', 'delete_transient', 'wp_remote_', 'register_rest_route', 'WP_CLI', 'wp_doing_cron', 'wp_unregister_ability', 'Settings::get(', 'Settings::get_for_admin(', 'Conversions_Query', 'Queue::', 'Dispatcher::', 'from_runtime', 'Access::operator', 'new Access', 'to_array(', 'required_capabilities\'', 'wp_schedule_' ) as $needle ) {
			$this->assertStringNotContainsString( $needle, $source, $needle );
		}
		$this->assertSame( 2, substr_count( $source, 'Settings::feature_enabled( self::ENABLED_FLAG )' ) );
		$this->assertSame( 1, substr_count( $source, 'foreach ( Operations::all() as' ) );
		// One call into the catalog; its envelope is returned through Result::json_shape() (FR-014 parity).
		$this->assertSame( 1, substr_count( $source, 'Operations::run(' ) );
		$this->assertSame( 1, substr_count( $source, 'Result::json_shape( $result )' ) );
	}

	public function test_executing_every_ability_writes_nothing(): void {
		$wpdb = $this->seed_capable_site();
		$this->register_and_fire();
		// Warm the caches the reused readers may fill (040 FR-022), then measure.
		foreach ( $this->abilities() as $args ) {
			call_user_func( $args['execute_callback'], array() );
		}
		$before                                         = Services_Test::snapshot();
		$GLOBALS['clicktrail_test_update_option_calls'] = array();
		$GLOBALS['ct_services_remote_calls']            = array();
		$wpdb->log                                      = array();

		foreach ( $this->abilities() as $args ) {
			call_user_func( $args['execute_callback'], array() );
		}

		$writes = Services_Test::writes( $before );
		$this->assertSame( array(), array_diff( $writes['options'], array( 'clicutcl_queue_table_checked_at', 'clicutcl_queue_table_ready' ) ) );
		$this->assertSame( array(), array_diff( $writes['transients'], array( 'clicutcl_order_attribution_coverage' ) ) );
		$this->assertSame( array(), $GLOBALS['ct_services_remote_calls'] );
		$this->assertSame( array(), array_filter( $wpdb->log, static fn( $entry ) => in_array( $entry[0], array( 'query', 'insert', 'update', 'delete', 'replace' ), true ) ) );
	}

	// ----- User Story 3: administrators only -----

	public function test_permission_callback_denies_without_capability(): void {
		$this->enable_abilities();
		$this->register_and_fire();

		$this->assertCount( 11, $this->abilities() );
		foreach ( $this->abilities() as $name => $args ) {
			$allowed = call_user_func( $args['permission_callback'], array() );
			$this->assertNotInstanceOf( WP_Error::class, $allowed, $name );
			$this->assertFalse( $allowed, $name );
		}
	}

	public function test_permission_callback_allows_with_capability(): void {
		$this->enable_abilities();
		$this->register_and_fire();
		$GLOBALS['clicktrail_test_current_user_can'] = true;

		foreach ( $this->abilities() as $name => $args ) {
			$this->assertTrue( call_user_func( $args['permission_callback'], array() ), $name );
			$this->assertTrue( call_user_func( $args['permission_callback'] ), $name );
		}
	}

	public function test_permission_callback_checks_the_operation_capability(): void {
		$GLOBALS['clicktrail_test_current_user_can'] = true;
		$args                                        = Registrar::ability_args( self::operation( array( 'capability' => 'manage_woocommerce' ) ), true );

		$this->assertTrue( call_user_func( $args['permission_callback'] ) );
		$GLOBALS['clicktrail_test_current_user_can'] = false;
		$this->assertFalse( call_user_func( $args['permission_callback'] ) );
	}

	public function test_execute_without_capability_returns_denial_not_data(): void {
		$this->seed_capable_site();
		$this->register_and_fire();
		$GLOBALS['clicktrail_test_current_user_can'] = false;

		$this->assertCount( 11, $this->abilities() );
		foreach ( $this->abilities() as $name => $args ) {
			$result = call_user_func( $args['execute_callback'], array() );
			$this->assertInstanceOf( WP_Error::class, $result, $name );
			$this->assertSame( 'clicktrail_forbidden', $result->get_error_code(), $name );
		}
	}

	public function test_flag_and_exposed_argument_do_not_change_permission(): void {
		$this->enable_abilities();
		$this->register_and_fire();

		foreach ( $this->abilities() as $name => $args ) {
			$this->assertFalse( call_user_func( $args['permission_callback'], array() ), $name );
		}
		foreach ( Operations::all() as $id => $operation ) {
			$this->assertFalse( call_user_func( Registrar::ability_args( $operation, true )['permission_callback'] ), $id );
			$this->assertFalse( call_user_func( Registrar::ability_args( $operation, false )['permission_callback'] ), $id );
			$this->assertInstanceOf( WP_Error::class, call_user_func( Registrar::ability_args( $operation, false )['execute_callback'], array() ), $id );
		}
	}

	public function test_wp_cli_process_does_not_bypass_the_capability(): void {
		$this->seed_capable_site();
		$this->load_api_doubles();
		define( 'WP_CLI', true );
		$GLOBALS['clicktrail_test_current_user_id']  = 0;
		$GLOBALS['clicktrail_test_doing_cron']       = false;
		$GLOBALS['clicktrail_test_current_user_can'] = false;
		// Precondition: this process is one where 040's runtime gate would be operator mode.
		$this->assertTrue( Access::from_runtime()->is_operator() );

		$this->register_and_fire();
		$this->assertCount( 11, $this->abilities() );
		foreach ( $this->abilities() as $name => $args ) {
			$this->assertFalse( call_user_func( $args['permission_callback'], array() ), $name );
			$result = call_user_func( $args['execute_callback'], array() );
			$this->assertInstanceOf( WP_Error::class, $result, $name );
			$this->assertSame( 'clicktrail_forbidden', $result->get_error_code(), $name );
		}

		$GLOBALS['clicktrail_test_current_user_can'] = true;
		foreach ( $this->abilities() as $name => $args ) {
			$this->assertTrue( call_user_func( $args['permission_callback'], array() ), $name );
			$this->assertIsArray( call_user_func( $args['execute_callback'], array() ), $name );
		}
	}

	// ----- User Story 4: nothing registered unless enabled -----

	public function test_enable_flag_defaults_to_off(): void {
		$this->assertSame( 0, Settings::defaults()['feature_flags']['abilities_enabled'] );
		$this->assertSame( 'abilities_enabled', Registrar::ENABLED_FLAG );

		$this->assertFalse( Settings::feature_enabled( 'abilities_enabled' ) );

		$GLOBALS['clicktrail_test_options'][ Settings::OPTION ] = array(
			'feature_flags' => array(
				'event_v2'            => 1,
				'lifecycle_ingestion' => 1,
			),
		);
		Option_Cache::delete( Settings::OPTION );
		$this->assertFalse( Settings::feature_enabled( 'abilities_enabled' ) );
		$this->assertSame( 0, Settings::get()['feature_flags']['abilities_enabled'] );
	}

	public function test_enable_flag_off_registers_nothing(): void {
		foreach ( array( null, 0 ) as $stored ) {
			$GLOBALS['clicktrail_test_ability_categories'] = array();
			$GLOBALS['clicktrail_test_abilities']          = array();
			$GLOBALS['clicktrail_test_ability_hooks']      = array();
			$this->store_flag( $stored );

			$this->register_and_fire();

			$this->assertCount( 2, $GLOBALS['clicktrail_test_ability_hooks'] );
			$this->assertSame( array(), $GLOBALS['clicktrail_test_ability_categories'] );
			$this->assertSame( array(), $GLOBALS['clicktrail_test_abilities'] );
		}
	}

	public function test_enable_flag_off_does_not_build_the_catalog(): void {
		Operations::use_providers( array( AbilitiesRegistrarTest_Exploding_Provider::class ) );
		$this->store_flag( 0 );

		$this->register_and_fire();
		$this->assertSame( array(), $GLOBALS['clicktrail_test_abilities'] );

		// The same provider does throw once the flag is on, so the case above did not build the catalog.
		$this->enable_abilities();
		$this->expectException( LogicException::class );
		$this->fire( 'wp_abilities_api_init' );
	}

	public function test_enable_flag_on_registers_with_rest_listing_and_not_public(): void {
		$this->enable_abilities();
		$this->register_and_fire();

		$this->assertCount( 1, $GLOBALS['clicktrail_test_ability_categories'] );
		$this->assertCount( 11, $this->abilities() );
		foreach ( $this->abilities() as $name => $args ) {
			$this->assertTrue( $args['meta']['show_in_rest'], $name );
			$this->assertFalse( $args['meta']['public'], $name );
		}

		$hidden = Registrar::ability_args( self::operation(), false )['meta'];
		$this->assertFalse( $hidden['show_in_rest'] );
		$this->assertFalse( $hidden['public'] );
		$this->assertFalse( Registrar::ability_args( self::operation(), true )['meta']['public'] );
	}

	public function test_enable_flag_survives_a_save_that_omits_it(): void {
		$this->enable_abilities();
		$kept = Settings::sanitize( array( 'feature_flags' => array( 'event_v2' => 1 ) ) );
		$this->assertSame( 1, $kept['feature_flags']['abilities_enabled'] );

		$this->store_flag( 0 );
		$on = Settings::sanitize( array( 'feature_flags' => array( 'abilities_enabled' => 'yes' ) ) );
		$this->assertSame( 1, $on['feature_flags']['abilities_enabled'] );

		$this->enable_abilities();
		$off = Settings::sanitize( array( 'feature_flags' => array( 'abilities_enabled' => 0 ) ) );
		$this->assertSame( 0, $off['feature_flags']['abilities_enabled'] );
	}
}

/**
 * Test provider: serves `$operations` to `Operations::all()`.
 */
final class AbilitiesRegistrarTest_Provider {

	/**
	 * @var array<int,array<string,mixed>>
	 */
	public static $operations = array();

	/**
	 * @return array<int,array<string,mixed>>
	 */
	public static function operations(): array {
		return self::$operations;
	}

	/**
	 * Operation callable that fails with a message carrying a secret and a path.
	 *
	 * @return never
	 */
	public static function explode() {
		throw new RuntimeException( 'secret-token-123 at /var/www' );
	}
}

/**
 * Test provider whose catalog cannot be built.
 */
final class AbilitiesRegistrarTest_Exploding_Provider {

	/**
	 * @return array<int,array<string,mixed>>
	 */
	public static function operations(): array {
		throw new LogicException( 'catalog built' );
	}
}
