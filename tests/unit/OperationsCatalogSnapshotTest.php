<?php
/**
 * Operations catalog: snapshot, names, schema keywords, untrusted-text markers and the provider seam
 * (spec 040 US4, FR-012 to FR-016, FR-021, SC-008).
 *
 * @package ClickTrail
 */

declare(strict_types=1);

use CLICUTCL\Services\Core_Operations;
use CLICUTCL\Services\Operations;
use CLICUTCL\Services\Result;
use PHPUnit\Framework\TestCase;

/**
 * Class OperationsCatalogSnapshotTest
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class OperationsCatalogSnapshotTest extends TestCase {

	private const SNAPSHOT = '/docs/reference/agent-operations/core.json';

	/**
	 * Untrusted-text properties (plan.md): operation id => paths under `data`. `[]` steps into `items`.
	 */
	private const UNTRUSTED_PATHS = array(
		'list-conversions'        => array(
			'rows[].first_touch.source',
			'rows[].first_touch.medium',
			'rows[].first_touch.campaign',
			'rows[].last_touch.source',
			'rows[].last_touch.medium',
			'rows[].last_touch.campaign',
			'rows[].landing_path',
			'rows[].integration',
		),
		'get-attribution-summary' => array(
			'groups[].source',
			'groups[].medium',
			'groups[].campaign',
		),
		'inspect-form'            => array( 'builders[].forms[].title' ),
		'get-delivery-health'     => array( 'last_error.message' ),
		'list-integrations'       => array( 'runtime_keys_unmatched[]' ),
		'plan-repair'             => array( 'proposals[].target.label' ),
	);

	/**
	 * String properties under `data` that carry no enum and are not untrusted: each returns a fixed
	 * format, a plugin-owned label or a value from a closed set. A new free-text field fails until it is
	 * either marked untrusted or added here with a reason.
	 */
	private const FIXED_FORMAT_STRINGS = array(
		'get-status'              => array( 'plugin_version' ), // Version constant.
		'list-integrations'       => array( 'items[].key', 'items[].label' ), // Plugin-owned slugs and labels.
		'get-tracking-health'     => array( 'heartbeat.last_seen', 'cookie_scope.domain' ), // ISO time; hostname characters.
		'get-attribution-summary' => array( 'window.from', 'window.to', 'totals.revenue[].currency', 'groups[].revenue[].currency' ), // Dates; ISO 4217.
		'list-conversions'        => array( 'rows[].currency', 'rows[].created_at' ), // ISO 4217; ISO time.
		'get-delivery-health'     => array( 'adapter', 'endpoint_host', 'queue.oldest_next_attempt', 'last_error.code', 'last_error.at' ), // Key; host; ISO times; key.
		'inspect-form'            => array( 'builders[].label' ), // Plugin-owned label.
		'check-consent'           => array( 'consent_mode.gcm_analytics_key', 'detected_cmps[].label' ), // Key; plugin-owned label.
		'get-compatibility'       => array( 'wordpress.version', 'wordpress.minimum', 'php.version', 'php.minimum', 'caching[]', 'call_tracking[]' ), // Versions; plugin-owned labels.
		'doctor'                  => array( 'sections[].schema' ), // Schema id.
		// Spec 044: codes and key paths from the rule table; plugin-owned translated text for the reviewer; set/unset, booleans or ct_* key lists.
		'plan-repair'             => array( 'proposals[].id', 'proposals[].finding_code', 'proposals[].summary', 'proposals[].target.path', 'proposals[].target.admin.field_label', 'proposals[].diff.changes[].key', 'proposals[].diff.changes[].before', 'proposals[].diff.changes[].after', 'proposals[].risks[].text', 'proposals[].how_to_apply', 'proposals[].manual_steps[].text', 'unplanned[].finding_code' ),
	);

	private const INPUT_KEYWORDS  = array( 'type', 'properties', 'enum', 'default', 'description', 'format' );
	private const OUTPUT_KEYWORDS = array( 'type', 'properties', 'items', 'enum', 'description' );

	protected function setUp(): void {
		require_once dirname( __DIR__ ) . '/helpers/services-doubles.php';
		Services_Test::reset();
	}

	protected function tearDown(): void {
		Operations::reset();
	}

	// ----- T029: snapshot and names -----

	public function test_export_equals_the_committed_snapshot(): void {
		$snapshot = json_decode( (string) file_get_contents( dirname( __DIR__, 2 ) . self::SNAPSHOT ), true );

		$this->assertIsArray( $snapshot );
		$this->assertSame( $snapshot, Operations::export( Core_Operations::class ) );
	}

	public function test_snapshot_shape(): void {
		$export = Operations::export( Core_Operations::class );

		$this->assertSame( array( 'provider', 'contract', 'capability', 'operations', 'reserved' ), array_keys( $export ) );
		$this->assertSame( 'core', $export['provider'] );
		$this->assertSame( 1, $export['contract'] );
		$this->assertSame( 'manage_options', $export['capability'] );
		$this->assertSame(
			array(
				array(
					'id'      => 'plan-repair',
					'ability' => 'clicktrail/plan-repair',
					'cli'     => 'repair plan',
					'status'  => 'planned',
				),
				array(
					'id'      => 'run-test',
					'ability' => 'clicktrail/run-test',
					'cli'     => null,
					'status'  => 'planned',
				),
				array(
					'id'      => 'apply-repair',
					'ability' => 'clicktrail/apply-repair',
					'cli'     => null,
					'status'  => 'planned',
				),
			),
			$export['reserved']
		);
	}

	public function test_every_operation_is_readonly_admin_only_and_has_both_names(): void {
		$export = Operations::export( Core_Operations::class );

		$this->assertCount( 10, $export['operations'] );
		foreach ( $export['operations'] as $operation ) {
			$this->assertSame( array( 'id', 'ability', 'cli', 'label', 'description', 'schema', 'readonly', 'capability', 'input_schema', 'output_schema' ), array_keys( $operation ), $operation['id'] );
			$this->assertTrue( $operation['readonly'] );
			$this->assertSame( 'manage_options', $operation['capability'] );
			$this->assertMatchesRegularExpression( '/^[a-z]+(?:-[a-z]+)*$/', $operation['id'] );
			$this->assertMatchesRegularExpression( '#^clicktrail/[a-z]+(?:-[a-z]+)*$#', $operation['ability'] );
			$this->assertMatchesRegularExpression( '/^[a-z]+(?: [a-z]+)*$/', $operation['cli'] );
			$this->assertMatchesRegularExpression( Result::SCHEMA_PATTERN, $operation['schema'] );
			$this->assertNotSame( '', $operation['label'] );
			$this->assertNotSame( '', $operation['description'] );
		}
		foreach ( array( 'id', 'ability', 'cli', 'schema' ) as $key ) {
			$values = array_column( $export['operations'], $key );
			$this->assertSame( array_unique( $values ), $values, "{$key} unique" );
		}
		$by_id = array_column( $export['operations'], null, 'id' );
		$this->assertSame( 'clicktrail/run-doctor', $by_id['doctor']['ability'] );
		$this->assertSame( 'tracking health', $by_id['get-tracking-health']['cli'] );
		$this->assertSame( 'attribution summary', $by_id['get-attribution-summary']['cli'] );
	}

	public function test_every_callable_returns_its_schema_and_the_export_holds_no_callable(): void {
		$GLOBALS['clicktrail_test_options'] = array(
			'clicutcl_queue_table_ready'      => 0,
			'clicutcl_queue_table_checked_at' => time(),
		);

		foreach ( Operations::all() as $id => $operation ) {
			$this->assertTrue( is_callable( $operation['callable'] ), $id );
			$result = call_user_func( $operation['callable'], array(), 1797508800 );
			$this->assertInstanceOf( Result::class, $result, $id );
			$this->assertSame( $operation['schema'], $result->schema(), $id );
		}

		$walk = static function ( $value ) use ( &$walk ): bool {
			if ( $value instanceof \Closure || is_object( $value ) ) {
				return false;
			}
			if ( is_array( $value ) ) {
				if ( 2 === count( $value ) && isset( $value[0], $value[1] ) && is_string( $value[0] ) && is_string( $value[1] ) && class_exists( $value[0] ) && method_exists( $value[0], $value[1] ) ) {
					return false;
				}
				foreach ( $value as $item ) {
					if ( ! $walk( $item ) ) {
						return false;
					}
				}
			}
			return true;
		};
		$this->assertTrue( $walk( Operations::export( Core_Operations::class ) ) );
		$this->assertStringNotContainsString( 'callable', (string) wp_json_encode( Operations::export( Core_Operations::class ) ) );
	}

	// ----- T055: schema keywords and untrusted text -----

	public function test_input_schemas_use_only_allowed_keywords_and_state_their_bounds(): void {
		foreach ( Operations::all() as $id => $operation ) {
			$schema = $operation['input_schema'];
			$this->assertSame( 'object', $schema['type'], $id );
			$this->assertSame( array(), $schema['default'], $id . ': top-level default {}' );
			$this->assertSame( array(), self::keyword_violations( $schema, self::INPUT_KEYWORDS, true ), $id );

			foreach ( $operation['input_rules'] as $field => $rule ) {
				$description = (string) $schema['properties'][ $field ]['description'];
				if ( isset( $rule['min'], $rule['max'] ) ) {
					$this->assertStringContainsString( "{$rule['min']} to {$rule['max']}", $description, "{$id}.{$field}" );
				} elseif ( isset( $rule['min'] ) ) {
					$this->assertStringContainsString( "{$rule['min']} or more", $description, "{$id}.{$field}" );
				}
			}
		}
	}

	public function test_output_schemas_use_only_allowed_keywords(): void {
		foreach ( Operations::all() as $id => $operation ) {
			$this->assertSame( array(), self::keyword_violations( $operation['output_schema'], self::OUTPUT_KEYWORDS, false ), $id );
		}
	}

	public function test_untrusted_properties_carry_the_marker(): void {
		foreach ( self::UNTRUSTED_PATHS as $id => $paths ) {
			$data = Operations::get( $id )['output_schema']['properties']['data'];
			foreach ( $paths as $path ) {
				$node = self::resolve( $data, $path );
				$this->assertNotNull( $node, "{$id}: {$path} resolves" );
				$this->assertSame( 'string', $node['type'], "{$id}: {$path}" );
				$this->assertStringStartsWith( Result::UNTRUSTED, (string) ( $node['description'] ?? '' ), "{$id}: {$path}" );
			}
		}
	}

	public function test_no_other_string_property_returns_free_text(): void {
		foreach ( Operations::all() as $id => $operation ) {
			$strings = array();
			self::string_paths( $operation['output_schema']['properties']['data'], '', $strings );
			$allowed = array_merge( self::UNTRUSTED_PATHS[ $id ] ?? array(), self::FIXED_FORMAT_STRINGS[ $id ] ?? array() );
			$this->assertSame( array(), array_values( array_diff( $strings, $allowed ) ), $id );
			foreach ( $strings as $path ) {
				$marked = 0 === strpos( (string) ( self::resolve( $operation['output_schema']['properties']['data'], $path )['description'] ?? '' ), Result::UNTRUSTED );
				$this->assertSame( in_array( $path, self::UNTRUSTED_PATHS[ $id ] ?? array(), true ), $marked, "{$id}: {$path}" );
			}
		}
	}

	// ----- T056: provider seam -----

	public function test_missing_provider_is_skipped(): void {
		Operations::use_providers( array( Core_Operations::class, 'CLICUTCL\\Tests\\Doubles\\Missing_Operations' ) );

		$this->assertCount( 10, Operations::all() );
	}

	public function test_a_provider_makes_a_reserved_name_available(): void {
		self::declare_fake_repair();
		Operations::use_providers( array( Core_Operations::class, 'CLICUTCL\\Tests\\Doubles\\Fake_Repair_Operations' ) );

		$this->assertNotNull( Operations::get( 'plan-repair' ) );
		$this->assertSame( array( 'run-test', 'apply-repair' ), array_column( Operations::reserved(), 'id' ) );
		$this->assertSame( 'fake_repair', Operations::export( 'CLICUTCL\\Tests\\Doubles\\Fake_Repair_Operations' )['provider'] );
	}

	public function test_only_core_leaves_the_reserved_names_unavailable(): void {
		Operations::use_providers( array( Core_Operations::class ) );
		$GLOBALS['clicktrail_test_current_user_can'] = true;

		$this->assertSame( array( 'plan-repair', 'run-test', 'apply-repair' ), array_column( Operations::reserved(), 'id' ) );
		$error = Operations::run( 'plan-repair', array(), \CLICUTCL\Services\Access::for_current_user(), 1797508800 );
		$this->assertSame( 'clicktrail_operation_unavailable', $error->get_error_code() );
	}

	public function test_only_core_ignores_a_loadable_repair_provider(): void {
		self::declare_fake_repair();
		// Once spec 044 ships the real class it is loadable as is; until then the double stands in for it.
		if ( ! class_exists( 'CLICUTCL\\Services\\Repair_Operations' ) ) {
			class_alias( 'CLICUTCL\\Tests\\Doubles\\Fake_Repair_Operations', 'CLICUTCL\\Services\\Repair_Operations' );
		}
		Operations::use_providers( array( Core_Operations::class ) );
		$GLOBALS['clicktrail_test_current_user_can'] = true;

		$error = Operations::run( 'plan-repair', array(), \CLICUTCL\Services\Access::for_current_user(), 1797508800 );

		$this->assertSame( 'clicktrail_operation_unavailable', $error->get_error_code() );
		Operations::reset();
		$this->assertNotNull( Operations::get( 'plan-repair' ), 'the default list picks the real provider up' );
	}

	public function test_catalog_is_memoised_per_provider_list_and_reset_restores_the_default(): void {
		self::declare_fake_repair();
		$fake = 'CLICUTCL\\Tests\\Doubles\\Fake_Repair_Operations';

		Operations::use_providers( array( $fake ) );
		Operations::all();
		Operations::all();
		Operations::get( 'plan-repair' );
		$this->assertSame( 1, $GLOBALS['ct_fake_repair_calls'] );

		Operations::use_providers( array( Core_Operations::class, $fake ) );
		Operations::all();
		$this->assertSame( 2, $GLOBALS['ct_fake_repair_calls'] );

		Operations::reset();
		// Spec 044 ships the repair provider, so the default list is core plus `plan-repair`.
		$this->assertSame( array_keys( Operations::all() ), array_merge( array_column( Core_Operations::operations(), 'id' ), array( 'plan-repair' ) ) );
		$this->assertSame( array( 'run-test', 'apply-repair' ), array_column( Operations::reserved(), 'id' ) );
	}

	public function test_use_providers_is_called_only_from_tests(): void {
		$offenders = array();
		$root      = dirname( __DIR__, 2 );
		$it        = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root . '/includes', \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $file ) {
			if ( 'php' !== $file->getExtension() || 'class-operations.php' === $file->getFilename() ) {
				continue;
			}
			if ( false !== strpos( (string) file_get_contents( $file->getPathname() ), 'use_providers(' ) ) {
				$offenders[] = $file->getPathname();
			}
		}
		if ( file_exists( $root . '/clicutcl.php' ) && false !== strpos( (string) file_get_contents( $root . '/clicutcl.php' ), 'use_providers(' ) ) {
			$offenders[] = 'clicutcl.php';
		}

		$this->assertSame( array(), $offenders );
	}

	// ----- Helpers -----

	/**
	 * A repair provider double under a test-only name; counts its operations() calls.
	 *
	 * @return void
	 */
	private static function declare_fake_repair(): void {
		$GLOBALS['ct_fake_repair_calls'] = 0;
		eval(
			'namespace CLICUTCL\\Tests\\Doubles;
			final class Fake_Repair_Operations {
				public static function operations(): array {
					++$GLOBALS["ct_fake_repair_calls"];
					return array(
						array(
							"id" => "plan-repair", "ability" => "clicktrail/plan-repair", "cli" => "repair plan",
							"label" => "Plan repair", "description" => "Test double.", "schema" => "clicktrail/repair-plan.v1",
							"readonly" => true, "capability" => "manage_options",
							"input_schema" => array( "type" => "object", "properties" => array(), "default" => array() ),
							"output_schema" => array( "type" => "object" ),
							"callable" => array( self::class, "build" ),
						),
					);
				}
				public static function build( array $input = array(), ?int $now = null ) { return new \\CLICUTCL\\Services\\Result( "clicktrail/repair-plan.v1", (int) $now ); }
			}'
		);
	}

	/**
	 * Keywords outside the allowed list, as paths. In input schemas `format` may only be `date`.
	 *
	 * @param array<string,mixed> $schema  Schema.
	 * @param string[]            $allowed Allowed keywords.
	 * @param bool                $input   Input schema.
	 * @param string              $path    Path.
	 * @return string[]
	 */
	private static function keyword_violations( array $schema, array $allowed, bool $input, string $path = '' ): array {
		$out = array();
		foreach ( $schema as $keyword => $value ) {
			if ( ! in_array( $keyword, $allowed, true ) ) {
				$out[] = "{$path}.{$keyword}";
				continue;
			}
			if ( 'format' === $keyword && 'date' !== $value ) {
				$out[] = "{$path}.format={$value}";
			}
			if ( 'properties' === $keyword ) {
				foreach ( $value as $name => $child ) {
					$out = array_merge( $out, self::keyword_violations( $child, $allowed, $input, "{$path}.{$name}" ) );
				}
			}
			if ( 'items' === $keyword ) {
				$out = array_merge( $out, self::keyword_violations( $value, $allowed, $input, "{$path}[]" ) );
			}
		}
		return $out;
	}

	/**
	 * The schema node at a path like `rows[].first_touch.source`.
	 *
	 * @param array<string,mixed> $schema Schema of `data`.
	 * @param string              $path   Path.
	 * @return array<string,mixed>|null
	 */
	private static function resolve( array $schema, string $path ): ?array {
		$node = $schema;
		foreach ( explode( '.', $path ) as $part ) {
			$list = '[]' === substr( $part, -2 );
			$name = $list ? substr( $part, 0, -2 ) : $part;
			if ( ! isset( $node['properties'][ $name ] ) ) {
				return null;
			}
			$node = $node['properties'][ $name ];
			if ( $list ) {
				if ( ! isset( $node['items'] ) ) {
					return null;
				}
				$node = $node['items'];
			}
		}
		return $node;
	}

	/**
	 * Paths of string properties without an enum.
	 *
	 * @param array<string,mixed> $schema Schema node.
	 * @param string              $path   Path so far.
	 * @param string[]            $out    Paths (by reference).
	 * @return void
	 */
	private static function string_paths( array $schema, string $path, array &$out ): void {
		foreach ( $schema['properties'] ?? array() as $name => $child ) {
			$here = '' === $path ? (string) $name : "{$path}.{$name}";
			if ( isset( $child['items'] ) ) {
				$item = $child['items'];
				if ( in_array( 'string', (array) ( $item['type'] ?? array() ), true ) && ! isset( $item['enum'] ) ) {
					$out[] = "{$here}[]";
				}
				self::string_paths( $item, "{$here}[]", $out );
				continue;
			}
			if ( in_array( 'string', (array) ( $child['type'] ?? array() ), true ) && ! isset( $child['enum'] ) ) {
				$out[] = $here;
			}
			self::string_paths( $child, $here, $out );
		}
	}
}
