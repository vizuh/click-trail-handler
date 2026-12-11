<?php
/**
 * Repair provider: catalog entry, committed snapshot, schema keywords and code lists (spec 044 US6,
 * FR-001 to FR-003, FR-017, FR-030, FR-034).
 *
 * Fails on the base: `CLICUTCL\Services\Repair_Operations` and `Repair_Planner` do not exist,
 * `plan-repair` is reserved and `repair.json` is absent.
 *
 * @package ClickTrail
 */

declare(strict_types=1);

use CLICUTCL\Services\Access;
use CLICUTCL\Services\Core_Operations;
use CLICUTCL\Services\Operations;
use CLICUTCL\Services\Repair_Operations;
use CLICUTCL\Services\Repair_Planner;
use CLICUTCL\Services\Result;
use PHPUnit\Framework\TestCase;

/**
 * Class RepairOperationsSnapshotTest
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class RepairOperationsSnapshotTest extends TestCase {

	private const ROOT = __DIR__ . '/../..';

	private const OUTPUT_KEYWORDS = array( 'type', 'properties', 'items', 'enum', 'description' );

	/**
	 * The fourteen codes with a rule. Spec FR-017 lists fifteen; `forms.capture_disabled` does not exist
	 * in 040 as built (inspect-form raises `integrations.detected_capture_off` with `key`).
	 */
	private const RULE_CODES = array(
		'cache.client_fallback_off',
		'woo.storefront_events_without_woocommerce',
		'delivery.adapter_without_destination',
		'delivery.destination_without_adapter',
		'delivery.endpoint_missing',
		'sgtm.container_missing',
		'sgtm.loader_source_missing',
		'sgtm.custom_loader_path_missing',
		'sgtm.adapter_mismatch',
		'forms.no_attribution_fields',
		'forms.attribution_fields_partial',
		'integrations.detected_capture_off',
		'optimizer.nitropack_exclusions',
		'optimizer.flyingpress_delay',
	);

	protected function setUp(): void {
		require_once dirname( __DIR__ ) . '/helpers/repair-planner-doubles.php';
		Services_Test::reset();
	}

	protected function tearDown(): void {
		Operations::reset();
	}

	public function test_catalog_entry(): void {
		$operation = Operations::get( 'plan-repair' );

		$this->assertNotNull( $operation );
		$this->assertSame( 'plan-repair', $operation['id'] );
		$this->assertSame( 'clicktrail/plan-repair', $operation['ability'] );
		$this->assertSame( 'repair plan', $operation['cli'] );
		$this->assertSame( 'clicktrail/repair-plan.v1', $operation['schema'] );
		$this->assertSame( 'manage_options', $operation['capability'] );
		$this->assertTrue( $operation['readonly'] );
		$this->assertTrue( is_callable( $operation['callable'] ) );
		$this->assertSame( array( Repair_Planner::class, 'build' ), $operation['callable'] );
		$this->assertCount( 1, Repair_Operations::operations() );
	}

	public function test_reserved_names(): void {
		$this->assertSame( array( 'run-test', 'apply-repair' ), array_column( Operations::reserved(), 'id' ) );
	}

	public function test_core_only_makes_plan_repair_reserved_again_and_reset_restores_it(): void {
		Operations::use_providers( array( Core_Operations::class ) );
		$GLOBALS['clicktrail_test_current_user_can'] = true;

		$this->assertSame( array( 'plan-repair', 'run-test', 'apply-repair' ), array_column( Operations::reserved(), 'id' ) );
		$error = Operations::run( 'plan-repair', array(), Access::for_current_user(), Repair_Test::NOW );
		$this->assertInstanceOf( WP_Error::class, $error );
		$this->assertSame( 'clicktrail_operation_unavailable', $error->get_error_code() );

		Operations::reset();
		$this->assertNotNull( Operations::get( 'plan-repair' ) );
	}

	public function test_export_equals_the_committed_snapshot(): void {
		$snapshot = json_decode( (string) file_get_contents( self::ROOT . '/docs/reference/agent-operations/repair.json' ), true );

		$this->assertIsArray( $snapshot );
		$this->assertSame( $snapshot, Operations::export( Repair_Operations::class ) );
		$this->assertSame( 'repair', $snapshot['provider'] );
		$this->assertSame( array( 'run-test', 'apply-repair' ), array_column( $snapshot['reserved'], 'id' ) );
	}

	public function test_core_snapshot_is_unchanged(): void {
		$core = json_decode( (string) file_get_contents( self::ROOT . '/docs/reference/agent-operations/core.json' ), true );

		$this->assertSame( $core, Operations::export( Core_Operations::class ) );
		$this->assertContains( 'plan-repair', array_column( $core['reserved'], 'id' ), 'core.json is not edited by this slice' );
	}

	public function test_input_schema(): void {
		$schema = Operations::get( 'plan-repair' )['input_schema'];

		$this->assertSame( 'object', $schema['type'] );
		$this->assertSame( array(), $schema['default'] );
		$this->assertSame( array( 'code', 'source', 'limit' ), array_keys( $schema['properties'] ) );
		$this->assertSame( array( 'scan', 'doctor', 'forms' ), $schema['properties']['source']['enum'] );
		$this->assertSame( 'scan', $schema['properties']['source']['default'] );
		$this->assertSame( 20, $schema['properties']['limit']['default'] );
		$this->assertStringContainsString( '1 to 50', $schema['properties']['limit']['description'] );

		$codes = array_merge( self::RULE_CODES, Repair_Planner::INFORMATIONAL );
		sort( $codes );
		$this->assertSame( array_merge( array( '' ), $codes ), $schema['properties']['code']['enum'] );

		$forbidden = array();
		self::walk_keys(
			$schema,
			static function ( string $key ) use ( &$forbidden ): void {
				if ( in_array( $key, array( 'minimum', 'maximum', 'pattern', 'additionalProperties', 'items', 'maxItems', 'maxLength' ), true ) ) {
					$forbidden[] = $key;
				}
			}
		);
		$this->assertSame( array(), $forbidden );
		$this->assertSame( array( 'limit' => array( 'min' => 1, 'max' => 50 ) ), Operations::get( 'plan-repair' )['input_rules'] );
	}

	public function test_output_schema(): void {
		$schema   = Operations::get( 'plan-repair' )['output_schema'];
		$proposal = $schema['properties']['data']['properties']['proposals']['items']['properties'];

		$this->assertStringStartsWith( 'UNTRUSTED:', $proposal['target']['properties']['label']['description'] );
		$this->assertSame( Repair_Planner::SCREENS, $proposal['target']['properties']['admin']['properties']['screen']['enum'] );
		$this->assertCount( 8, Repair_Planner::SCREENS );
		$this->assertSame( array( 'code', 'text' ), array_keys( $proposal['risks']['items']['properties'] ) );
		$this->assertSame( Repair_Planner::RISK_CODES, $proposal['risks']['items']['properties']['code']['enum'] );
		$this->assertSame( array( 'code', 'text' ), array_keys( $proposal['manual_steps']['items']['properties'] ) );
		$this->assertSame( Repair_Planner::STEP_CODES, $proposal['manual_steps']['items']['properties']['code']['enum'] );
		$this->assertSame( array( 'plan_only' ), $schema['properties']['data']['properties']['mode']['enum'] );
		$this->assertSame( array( 'boolean' ), (array) $proposal['applies']['type'] );

		$bad = array();
		self::walk_keys(
			$schema,
			static function ( string $key ) use ( &$bad ): void {
				if ( ! in_array( $key, self::OUTPUT_KEYWORDS, true ) ) {
					$bad[] = $key;
				}
			},
			true
		);
		$this->assertSame( array(), $bad );

		$untrusted = array();
		self::untrusted_paths( $schema['properties']['data'], '', $untrusted );
		$this->assertSame( array( 'proposals[].target.label' ), $untrusted );
	}

	public function test_names_are_unique_across_the_catalog(): void {
		$all = Operations::all();
		foreach ( array( 'ability', 'cli', 'schema' ) as $key ) {
			$values = array_column( $all, $key );
			$this->assertSame( array_values( array_unique( $values ) ), array_values( $values ), $key );
		}
		$this->assertSame( 11, count( $all ) );
	}

	// ----- T005: code drift and code lists -----

	public function test_rule_codes_are_the_spec_codes_and_exist_in_the_finding_code_table(): void {
		$this->assertSame( self::RULE_CODES, Repair_Planner::rule_codes() );

		$table = self::finding_codes();
		$this->assertNotEmpty( $table );
		foreach ( array_merge( Repair_Planner::rule_codes(), Repair_Planner::INFORMATIONAL ) as $code ) {
			$this->assertContains( $code, $table, "{$code} is not a 040 finding code" );
		}
		$this->assertNotContains( 'forms.capture_disabled', $table );
		$this->assertSame( array(), array_intersect( Repair_Planner::rule_codes(), Repair_Planner::INFORMATIONAL ) );
	}

	public function test_step_and_risk_code_lists(): void {
		foreach ( array( '/^step\.[a-z0-9_]+$/' => Repair_Planner::STEP_CODES, '/^risk\.[a-z0-9_]+$/' => Repair_Planner::RISK_CODES ) as $pattern => $codes ) {
			$this->assertSame( array_values( array_unique( $codes ) ), $codes );
			foreach ( $codes as $code ) {
				$this->assertMatchesRegularExpression( $pattern, $code );
			}
		}

		$plan = (string) file_get_contents( self::ROOT . '/specs/044-repair-planner/plan.md' );
		$this->assertSame( self::table_codes( $plan, '| Step code |', 'step' ), Repair_Planner::STEP_CODES );
		$this->assertSame( self::table_codes( $plan, '| Risk code |', 'risk' ), Repair_Planner::RISK_CODES );
	}

	// ----- Helpers -----

	/**
	 * Codes of the 040 finding-code table.
	 *
	 * @return string[]
	 */
	private static function finding_codes(): array {
		$doc   = (string) file_get_contents( self::ROOT . '/docs/reference/APPLICATION-SERVICES.md' );
		$start = strpos( $doc, '| code | severity | basis | context keys | raised by | condition |' );
		if ( false === $start ) {
			return array();
		}
		$codes = array();
		foreach ( array_slice( explode( "\n", substr( $doc, $start ) ), 2 ) as $line ) {
			if ( 0 !== strpos( $line, '|' ) ) {
				break;
			}
			$cells   = explode( '|', trim( $line, '| ' ) );
			$codes[] = trim( trim( $cells[0] ), '`' );
		}
		return $codes;
	}

	/**
	 * Codes in the first column of the markdown table that starts with `$header`.
	 *
	 * @param string $doc    Markdown.
	 * @param string $header Header start.
	 * @param string $prefix `step` or `risk`.
	 * @return string[]
	 */
	private static function table_codes( string $doc, string $header, string $prefix ): array {
		$start = strpos( $doc, $header );
		if ( false === $start ) {
			return array();
		}
		$codes = array();
		foreach ( array_slice( explode( "\n", substr( $doc, $start ) ), 2 ) as $line ) {
			if ( 1 !== preg_match( '/^\| `(' . $prefix . '\.[a-z0-9_]+)` \|/', $line, $m ) ) {
				break;
			}
			$codes[] = $m[1];
		}
		return $codes;
	}

	/**
	 * Call `$visit` with every schema keyword. Property names are not keywords.
	 *
	 * @param array<string,mixed> $schema Schema node.
	 * @param callable            $visit  Visitor.
	 * @param bool                $output Unused marker for readability.
	 * @return void
	 */
	private static function walk_keys( array $schema, callable $visit, bool $output = false ): void {
		foreach ( $schema as $key => $value ) {
			$visit( (string) $key );
			if ( 'properties' === $key && is_array( $value ) ) {
				foreach ( $value as $child ) {
					if ( is_array( $child ) ) {
						self::walk_keys( $child, $visit, $output );
					}
				}
			} elseif ( 'items' === $key && is_array( $value ) ) {
				self::walk_keys( $value, $visit, $output );
			}
		}
	}

	/**
	 * Paths of properties whose description starts with the untrusted marker.
	 *
	 * @param array<string,mixed> $schema Schema node.
	 * @param string              $path   Path so far.
	 * @param string[]            $out    Paths (by reference).
	 * @return void
	 */
	private static function untrusted_paths( array $schema, string $path, array &$out ): void {
		foreach ( $schema['properties'] ?? array() as $name => $child ) {
			$here = '' === $path ? (string) $name : "{$path}.{$name}";
			if ( 0 === strpos( (string) ( $child['description'] ?? '' ), Result::UNTRUSTED ) ) {
				$out[] = $here;
			}
			if ( isset( $child['items'] ) ) {
				self::untrusted_paths( $child['items'], "{$here}[]", $out );
				continue;
			}
			self::untrusted_paths( $child, $here, $out );
		}
	}
}
