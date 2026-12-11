<?php
/**
 * Cross-surface parity: for every operation of the exported catalog, the ability's execute callback
 * (041), the `wp clicktrail <path> --format=json` line (042) and `Operations::run()` (040) return the
 * same envelope for the same input, `plan-repair` (044) included.
 *
 * @package ClickTrail
 */

declare(strict_types=1);

use CLICUTCL\Abilities\Registrar;
use CLICUTCL\CLI\Commands;
use CLICUTCL\Core\Storage\Option_Cache;
use CLICUTCL\Services\Access;
use CLICUTCL\Services\Operations;
use CLICUTCL\Tracking\Settings;
use PHPUnit\Framework\TestCase;

/**
 * Class AgentSurfaceParityTest
 *
 * Every test runs in its own process: the WP-CLI doubles define `WP_CLI` and the Abilities API doubles
 * declare global functions, and `tests/helpers/services-doubles.php` may only be loaded there.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class AgentSurfaceParityTest extends TestCase {

	private const SNAPSHOTS = '/docs/reference/agent-operations/*.json';

	protected function setUp(): void {
		$GLOBALS['clicktrail_test_wp_cli'] = array(
			'classes'  => true,
			'constant' => true,
		);
		require_once dirname( __DIR__ ) . '/helpers/services-doubles.php';
		require_once dirname( __DIR__ ) . '/helpers/wp-cli-doubles.php';
		require_once dirname( __DIR__ ) . '/helpers/abilities-api-doubles.php';
		Services_Test::reset();
		$GLOBALS['clicktrail_test_ability_categories'] = array();
		$GLOBALS['clicktrail_test_abilities']          = array();
		$GLOBALS['clicktrail_test_ability_hooks']      = array();
		$GLOBALS['clicktrail_test_cli_hooks']          = array();
	}

	protected function tearDown(): void {
		Operations::reset();
	}

	/**
	 * Operations of the committed snapshots, id => [ability, cli path, input schema]. Read from the files
	 * because data providers run in the parent process, where the catalog may not be built.
	 *
	 * @return array<string,array{ability:string,cli:string,input_schema:array<string,mixed>}>
	 */
	private static function snapshot_operations(): array {
		$operations = array();
		foreach ( (array) glob( dirname( __DIR__, 2 ) . self::SNAPSHOTS ) as $file ) {
			$snapshot = json_decode( (string) file_get_contents( (string) $file ), true );
			foreach ( $snapshot['operations'] as $operation ) {
				$operations[ $operation['id'] ] = array(
					'ability'      => $operation['ability'],
					'cli'          => $operation['cli'],
					'input_schema' => $operation['input_schema'],
				);
			}
		}
		return $operations;
	}

	/**
	 * @return array<string,array{0:string}>
	 */
	public function operation_provider(): array {
		$cases = array();
		foreach ( array_keys( self::snapshot_operations() ) as $id ) {
			$cases[ $id ] = array( $id );
		}
		return $cases;
	}

	/**
	 * Inputs for one operation, taken from its input schema: no input, then one valid non-default value
	 * per property (every enum value, a small and an oversized integer, both booleans, a date, a key).
	 *
	 * @param array<string,mixed> $schema Input schema.
	 * @return array<int,array<string,mixed>>
	 */
	private static function vectors( array $schema ): array {
		$vectors = array( array() );
		foreach ( $schema['properties'] ?? array() as $name => $property ) {
			$default = $property['default'] ?? null;
			$values  = array();
			if ( isset( $property['enum'] ) ) {
				$values = array_values( array_filter( $property['enum'], static fn( $v ) => '' !== $v && $v !== $default ) );
			} elseif ( 'integer' === $property['type'] ) {
				$values = array( 2, 5000 );
			} elseif ( 'boolean' === $property['type'] ) {
				$values = array( true, false );
			} elseif ( 'date' === ( $property['format'] ?? null ) ) {
				$values = array( 'from' === $name ? '2026-12-01' : '2026-12-17' );
			} else {
				$values = array( 'gravityforms' );
			}
			foreach ( $values as $value ) {
				$vectors[] = array( $name => $value );
			}
		}
		return $vectors;
	}

	/**
	 * The CLI flags for an input: `foo_bar` as `foo-bar`, every value as the string WP-CLI passes.
	 *
	 * @param array<string,mixed> $input Input.
	 * @return array<string,string>
	 */
	private static function flags( array $input ): array {
		$flags = array( 'format' => 'json' );
		foreach ( $input as $name => $value ) {
			$flags[ str_replace( '_', '-', (string) $name ) ] = is_bool( $value ) ? ( $value ? 'true' : 'false' ) : (string) $value;
		}
		return $flags;
	}

	/**
	 * A site with stored conversions, a Gravity Forms form without fields, the abilities flag on, an
	 * administrator for the abilities and no user for WP-CLI (operator mode).
	 */
	private static function seed(): void {
		$wpdb = Services_Test::seed_site();
		for ( $i = 1; $i <= 30; $i++ ) {
			$wpdb->touch_rows[] = Services_Test::touch_row( $i, 0 === $i % 3 ? array( 'touch_source' => '' ) : array() );
		}
		Services_Test::declare_gravity(
			array(
				7 => array(
					'id'     => 7,
					'title'  => 'Contact',
					'fields' => array(),
				),
			)
		);
		$tracking = $GLOBALS['clicktrail_test_options'][ Settings::OPTION ] ?? array();
		$tracking = is_array( $tracking ) ? $tracking : array();
		$tracking['feature_flags']['abilities_enabled'] = 1;
		$GLOBALS['clicktrail_test_options'][ Settings::OPTION ] = $tracking;
		Option_Cache::delete( Settings::OPTION );
		$GLOBALS['clicktrail_test_current_user_can'] = true;
	}

	/**
	 * Register both surfaces and fire their hooks.
	 */
	private static function boot(): void {
		Registrar::register();
		Commands::register();
		foreach ( $GLOBALS['clicktrail_test_ability_hooks'] as $entry ) {
			call_user_func( $entry[1] );
		}
		foreach ( $GLOBALS['clicktrail_test_cli_hooks'] as $hook ) {
			if ( 'init' === $hook['hook'] ) {
				call_user_func( $hook['callback'] );
			}
		}
	}

	/**
	 * Run the registered `wp clicktrail <path>` closure.
	 *
	 * @param string               $path  CLI path.
	 * @param array<string,string> $flags Flags.
	 * @return array{exit:int,stdout:string[],stderr:string[]}
	 */
	private function cli( string $path, array $flags ): array {
		$closure = null;
		foreach ( $GLOBALS['clicktrail_test_cli']['commands'] as $command ) {
			if ( 'clicktrail ' . $path === $command[0] ) {
				$closure = $command[1];
			}
		}
		$this->assertInstanceOf( Closure::class, $closure, $path );

		$GLOBALS['clicktrail_test_cli']['stdout'] = array();
		$GLOBALS['clicktrail_test_cli']['stderr'] = array();
		$exit                                     = 0;
		try {
			$closure( array(), $flags );
		} catch ( CLICUTCL_Test_CLI_Exit $e ) {
			$exit = $e->getCode();
		}
		return array(
			'exit'   => $exit,
			'stdout' => $GLOBALS['clicktrail_test_cli']['stdout'],
			'stderr' => $GLOBALS['clicktrail_test_cli']['stderr'],
		);
	}

	public function test_snapshot_operations_are_the_catalog_and_on_both_surfaces(): void {
		self::seed();
		self::boot();

		$snapshot = self::snapshot_operations();
		$this->assertSame( array_keys( $snapshot ), array_keys( Operations::all() ) );
		$this->assertArrayHasKey( 'plan-repair', $snapshot );

		$abilities = array_column( $GLOBALS['clicktrail_test_abilities'], 0 );
		$map       = Commands::command_map();
		foreach ( $snapshot as $id => $operation ) {
			$this->assertContains( $operation['ability'], $abilities, $id );
			$this->assertArrayHasKey( $operation['cli'], $map, $id );
			$this->assertSame( $id, $map[ $operation['cli'] ]['id'], $id );
			$this->assertTrue( $map[ $operation['cli'] ]['available'], $id );
		}
	}

	/**
	 * @dataProvider operation_provider
	 *
	 * @param string $id Operation id.
	 */
	public function test_ability_cli_and_service_return_the_same_envelope( string $id ): void {
		self::seed();
		self::boot();

		$operation = self::snapshot_operations()[ $id ];
		$abilities = array();
		foreach ( $GLOBALS['clicktrail_test_abilities'] as $entry ) {
			$abilities[ $entry[0] ] = $entry[1];
		}
		$execute = $abilities[ $operation['ability'] ]['execute_callback'];

		$vectors = self::vectors( $operation['input_schema'] );
		$this->assertGreaterThanOrEqual( 1 + count( $operation['input_schema']['properties'] ?? array() ), count( $vectors ), $id . ': one vector per input property at least' );
		foreach ( $vectors as $input ) {
			$label = $id . ' ' . (string) wp_json_encode( $input );
			$flags = self::flags( $input );

			// Warm-up, so read caches (the order-coverage transient) are filled before the compared calls.
			Operations::run( $id, $input, Access::for_current_user() );
			$attempts = 0;
			do {
				$before  = time();
				$direct  = Operations::run( $id, $input, Access::for_current_user() );
				$ability = call_user_func( $execute, $input );
				$cli     = $this->cli( $operation['cli'], $flags );
				++$attempts;
			} while ( time() !== $before && $attempts < 5 );
			$this->assertSame( $before, time(), $label . ': the three calls did not run within one second' );

			$this->assertIsArray( $direct, $label );
			$this->assertSame( $direct, $ability, $label . ': ability' );
			$this->assertSame( array(), $cli['stderr'], $label . ': CLI stderr' );
			$this->assertCount( 1, $cli['stdout'], $label . ': CLI prints one JSON line' );
			$this->assertSame( $direct, json_decode( $cli['stdout'][0], true ), $label . ': CLI' );
			$gated = 'doctor' === $id && 'critical' === $direct['status'];
			$this->assertSame( $gated ? 2 : 0, $cli['exit'], $label . ': CLI exit code' );
		}
	}

	/**
	 * A value the service refuses is refused by every surface, and none of them prints an envelope.
	 */
	public function test_invalid_input_is_refused_on_every_surface(): void {
		self::seed();
		self::boot();

		$input = array( 'from' => '2026-13-45' );
		$direct  = Operations::run( 'list-conversions', $input, Access::for_current_user() );
		$ability = call_user_func( Registrar_Parity_Lookup::execute( 'clicktrail/list-conversions' ), $input );
		$cli     = $this->cli( 'conversions list', self::flags( $input ) );

		$this->assertInstanceOf( WP_Error::class, $direct );
		$this->assertInstanceOf( WP_Error::class, $ability );
		$this->assertSame( 'clicktrail_invalid_input', $direct->get_error_code() );
		$this->assertSame( $direct->get_error_code(), $ability->get_error_code() );
		$this->assertSame( 1, $cli['exit'] );
		$this->assertSame( array(), $cli['stdout'] );
		$this->assertStringContainsString( '--from', implode( "\n", $cli['stderr'] ) );
	}
}

/**
 * Lookup of a recorded ability's execute callback.
 */
final class Registrar_Parity_Lookup {
	/**
	 * @param string $name Ability name.
	 * @return callable
	 */
	public static function execute( string $name ): callable {
		foreach ( $GLOBALS['clicktrail_test_abilities'] as $entry ) {
			if ( $name === $entry[0] ) {
				return $entry[1]['execute_callback'];
			}
		}
		throw new LogicException( 'Ability not registered: ' . $name );
	}
}
