<?php
/**
 * Repair planner write guarantee: no option, transient, database, remote or form-builder write for
 * any source, access denial before any read, the source fallback and the source scan (spec 044 US3;
 * FR-020, FR-022 to FR-024, FR-029 to FR-031).
 *
 * Fails on the base: `CLICUTCL\Services\Repair_Planner` and `plan-repair` do not exist.
 *
 * @package ClickTrail
 */

declare(strict_types=1);

use CLICUTCL\Services\Access;
use CLICUTCL\Services\Operations;
use CLICUTCL\Services\Repair_Planner;
use PHPUnit\Framework\TestCase;

/**
 * Class RepairPlannerNoWriteTest
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class RepairPlannerNoWriteTest extends TestCase {

	private const ROOT = __DIR__ . '/../..';

	private const NOW = 1797508800;

	/**
	 * Writes the doctor's reused readers may make (040 FR-022); the planner adds none.
	 */
	private const DOCTOR_OPTION_WRITES    = array( 'clicutcl_queue_table_checked_at', 'clicutcl_queue_table_ready' );
	private const DOCTOR_TRANSIENT_WRITES = array( 'clicutcl_order_attribution_coverage' );

	protected function setUp(): void {
		require_once dirname( __DIR__ ) . '/helpers/repair-planner-doubles.php';
		require_once __DIR__ . '/ServicesResultContractTest.php';
		Services_Test::reset();
		Repair_Test::translate( null );
	}

	protected function tearDown(): void {
		Operations::reset();
	}

	/**
	 * Run `plan-repair` as a capable web user.
	 *
	 * @param array<string,mixed> $input  Input.
	 * @param Access|null         $access Gate; the current user's when null.
	 * @return array<string,mixed>|\WP_Error
	 */
	private static function run_plan( array $input, ?Access $access = null ) {
		return Operations::run( 'plan-repair', $input, $access ?? Access::for_current_user(), self::NOW );
	}

	/**
	 * Assert that nothing was written since `$before`, except the allowed names.
	 *
	 * @param array{options:array,transients:array} $before            Snapshot.
	 * @param Services_Test_Wpdb                    $wpdb              Recording `$wpdb`.
	 * @param string[]                              $allow_options     Option names that may change.
	 * @param string[]                              $allow_transients  Transient names that may change.
	 * @return void
	 */
	private function assertNothingWritten( array $before, Services_Test_Wpdb $wpdb, array $allow_options = array(), array $allow_transients = array() ): void {
		$writes = Services_Test::writes( $before );
		$this->assertSame( array(), array_values( array_diff( $writes['options'], $allow_options ) ), 'option writes' );
		$this->assertSame( array(), array_values( array_diff( $writes['transients'], $allow_transients ) ), 'transient writes' );
		$this->assertSame( array(), $GLOBALS['ct_services_remote_calls'], 'remote calls' );
		$this->assertSame( 0, $GLOBALS['clicktrail_test_form_writes'], 'form builder writes' );
		foreach ( $wpdb->log as $entry ) {
			$this->assertContains( $entry[0], array( 'get_results', 'get_var', 'get_col', 'get_row' ), $entry[1] );
			$this->assertMatchesRegularExpression( '/^(SELECT|SHOW) /', $entry[1] );
		}
	}

	/**
	 * @return array<string,array{0:string}>
	 */
	public function write_free_sources(): array {
		return array(
			'scan'  => array( 'scan' ),
			'forms' => array( 'forms' ),
		);
	}

	// ----- T019: no writes -----

	/**
	 * @dataProvider write_free_sources
	 *
	 * @param string $source Source.
	 */
	public function test_source_writes_nothing_even_when_run_three_times( string $source ): void {
		$wpdb   = Repair_Test::seed_every_rule();
		$before = Services_Test::snapshot();
		$forms  = $GLOBALS['ct_repair_gf'];

		$first = self::run_plan( array( 'source' => $source, 'limit' => 50 ) );
		$this->assertIsArray( $first );
		ServicesResultContractTest::assertValidEnvelope( $first );
		$this->assertNotSame( array(), $first['data']['proposals'], 'the seed must produce proposals' );
		$this->assertSame( 'plan_only', $first['data']['mode'] );
		$this->assertNothingWritten( $before, $wpdb );
		$this->assertSame( $forms, $GLOBALS['ct_repair_gf'], 'stored forms unchanged' );

		for ( $i = 0; $i < 2; $i++ ) {
			$again = self::run_plan( array( 'source' => $source, 'limit' => 50 ) );
			$this->assertIsArray( $again );
			$this->assertSame( $first['data'], $again['data'], 'same plan on every run' );
		}
		$this->assertNothingWritten( $before, $wpdb );
		$this->assertSame( $forms, $GLOBALS['ct_repair_gf'], 'stored forms unchanged after three runs' );
	}

	public function test_forms_source_plans_form_fields_without_connecting(): void {
		$wpdb   = Repair_Test::seed_every_rule();
		$before = Services_Test::snapshot();

		$envelope = self::run_plan( array( 'source' => 'forms' ) );

		$this->assertIsArray( $envelope );
		$kinds = array_column( $envelope['data']['proposals'], 'kind', 'finding_code' );
		$this->assertSame( 'form_fields', $kinds['forms.no_attribution_fields'] ?? null );
		$this->assertGreaterThan( 0, $GLOBALS['ct_repair_form_reads'], 'forms were read' );
		$this->assertNothingWritten( $before, $wpdb );
	}

	public function test_doctor_source_writes_only_the_markers_040_allows(): void {
		$wpdb = Repair_Test::seed_every_rule();
		$GLOBALS['clicktrail_test_options']['clicutcl_queue_table_checked_at'] = 0; // Stale: the doctor's queue reader refreshes it.
		$before = Services_Test::snapshot();

		$envelope = self::run_plan( array( 'source' => 'doctor', 'limit' => 50 ) );

		$this->assertIsArray( $envelope );
		$this->assertSame( 'doctor', $envelope['data']['source'] );
		$this->assertNothingWritten( $before, $wpdb, self::DOCTOR_OPTION_WRITES, self::DOCTOR_TRANSIENT_WRITES );
	}

	public function test_web_user_without_the_capability_is_refused_before_any_read(): void {
		$wpdb = Repair_Test::seed_every_rule();
		$GLOBALS['clicktrail_test_current_user_can'] = false;
		$GLOBALS['ct_services_option_reads']         = array();
		$before                                      = Services_Test::snapshot();

		$result = self::run_plan( array( 'source' => 'forms' ) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'clicktrail_forbidden', $result->get_error_code() );
		$this->assertSame( 0, $GLOBALS['ct_repair_form_reads'], 'no builder read' );
		$this->assertSame( array(), $wpdb->log, 'no query' );
		$this->assertSame( array(), $GLOBALS['ct_services_option_reads'], 'no option read' );
		$this->assertNothingWritten( $before, $wpdb );
	}

	public function test_invalid_source_is_refused_by_the_surface_and_falls_back_to_scan_in_build(): void {
		$wpdb   = Repair_Test::seed_every_rule();
		$before = Services_Test::snapshot();

		$result = self::run_plan( array( 'source' => 'everything' ) );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'clicktrail_invalid_input', $result->get_error_code() );

		$direct = Repair_Planner::build( array( 'source' => 'everything' ), self::NOW )->to_array();
		$this->assertSame( 'scan', $direct['data']['source'] );
		$this->assertNothingWritten( $before, $wpdb );
	}

	public function test_operator_access_plans_without_a_user(): void {
		$wpdb = Repair_Test::seed_every_rule();
		$GLOBALS['clicktrail_test_current_user_can'] = false;
		$before                                      = Services_Test::snapshot();

		$envelope = self::run_plan( array(), Access::operator() );

		$this->assertIsArray( $envelope );
		$this->assertSame( 'scan', $envelope['data']['source'] );
		$this->assertNotSame( array(), $envelope['data']['proposals'] );
		$this->assertNothingWritten( $before, $wpdb );
	}

	public function test_a_throwing_source_gives_a_warning_and_empty_lists(): void {
		$wpdb                   = Repair_Test::seed_every_rule();
		$GLOBALS['ct_repair_gf'] = 'not a form list in /home/site/public_html/wp-content/plugins/x.php';
		$before                 = Services_Test::snapshot();

		$envelope = self::run_plan( array( 'source' => 'forms' ) );

		$this->assertIsArray( $envelope );
		ServicesResultContractTest::assertValidEnvelope( $envelope );
		$this->assertSame( array(), $envelope['data']['proposals'] );
		$this->assertSame( array(), $envelope['data']['unplanned'] );
		$this->assertContains( 'section.unavailable', array_column( $envelope['warnings'], 'code' ) );
		$json = (string) wp_json_encode( $envelope, JSON_UNESCAPED_SLASHES );
		$this->assertStringNotContainsString( '/home/site', $json );
		$this->assertNothingWritten( $before, $wpdb );
	}

	// ----- T020: source scan and catalog -----

	public function test_planner_sources_name_no_writer(): void {
		$forbidden = array( '->connect(', 'update_option', 'add_option', 'delete_option', 'update_site_option', 'set_transient', 'delete_transient', '$wpdb', 'wp_remote_', 'requeue_failed', 'health_check', 'wp_schedule_', 'file_put_contents', 'eval(', 'add_action', 'add_filter', 'apply_filters', 'do_action', 'Tracking_Settings::get(' );
		foreach ( array( 'class-repair-planner.php', 'class-repair-operations.php' ) as $file ) {
			$source = (string) file_get_contents( self::ROOT . '/includes/Services/' . $file );
			$this->assertNotSame( '', $source, $file );
			foreach ( $forbidden as $needle ) {
				$this->assertStringNotContainsString( $needle, $source, "{$file} names {$needle}" );
			}
			$this->assertDoesNotMatchRegularExpression( '/(?<![A-Za-z_])Settings::get\(/', $source, "{$file} reads the unmasked tracking settings" );
		}
	}

	public function test_catalog_marks_the_operation_read_only_and_plan_only(): void {
		$operation = Operations::get( 'plan-repair' );

		$this->assertIsArray( $operation );
		$this->assertTrue( $operation['readonly'] );
		$this->assertSame( array( 'plan_only' ), $operation['output_schema']['properties']['data']['properties']['mode']['enum'] );
	}
}
