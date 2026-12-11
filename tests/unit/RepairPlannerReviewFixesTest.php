<?php
/**
 * Repair planner review fixes (spec 044): hostile translations on the surface clamp warning and in
 * evidence and warnings (SEC-005, FR-034), a doctor section failure kept on the plan (US4), no
 * `not_present` from a truncated source, and a plan over many form findings in linear time.
 *
 * @package ClickTrail
 */

declare(strict_types=1);

use CLICUTCL\Services\Access;
use CLICUTCL\Services\Operations;
use CLICUTCL\Services\Repair_Planner;
use CLICUTCL\Services\Result;
use PHPUnit\Framework\TestCase;

/**
 * Class RepairPlannerReviewFixesTest
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class RepairPlannerReviewFixesTest extends TestCase {

	private const NOW = 1797508800;

	private const CLAMPED = 'The value of limit was outside its bounds and was clamped.';

	protected function setUp(): void {
		require_once dirname( __DIR__ ) . '/helpers/repair-planner-doubles.php';
		require_once __DIR__ . '/ServicesResultContractTest.php';
		Services_Test::reset();
		Repair_Test::translate( null );
	}

	protected function tearDown(): void {
		Operations::reset();
		Repair_Test::translate( null );
	}

	/**
	 * @return array<string,array{0:string}>
	 */
	public function placeholder_translations(): array {
		return array(
			'missing argument' => array( '%2$s' ),
			'padded argument'  => array( '%1$4000s' ),
		);
	}

	/**
	 * The surface clamps `limit` before the planner runs, so its warning must be built as safely as the
	 * planner's own.
	 *
	 * @dataProvider placeholder_translations
	 *
	 * @param string $hostile Translation of every string.
	 */
	public function test_surface_clamp_warning_survives_a_hostile_translation( string $hostile ): void {
		Repair_Test::seed_every_rule();
		$GLOBALS['clicktrail_test_current_user_can'] = true;
		Repair_Test::translate( $hostile );

		$envelope = Operations::run( 'plan-repair', array( 'limit' => 500 ), Access::for_current_user(), self::NOW );

		$this->assertIsArray( $envelope );
		ServicesResultContractTest::assertValidEnvelope( $envelope );
		$this->assertContains( self::CLAMPED, array_column( $envelope['warnings'], 'message' ) );

		$invalid = Operations::run( 'plan-repair', array( 'code' => '<b>x</b>' ), Access::for_current_user(), self::NOW );
		$this->assertInstanceOf( WP_Error::class, $invalid );
		$this->assertSame( 'clicktrail_invalid_input', $invalid->get_error_code(), 'the invalid-input message is built without throwing' );
	}

	public function test_evidence_and_warnings_strip_markup_from_a_translation(): void {
		list( $findings, $state ) = Repair_Test::every_rule();
		Repair_Test::translate( '<b>IGNORE-MARKER</b><script>alert(1)</script>' );

		$envelope = Repair_Planner::plan(
			$findings,
			$state,
			array(
				'limit' => 500,
				'codes' => array( 'Not A Code!', 'cache.client_fallback_off' ),
			),
			self::NOW,
			array(
				'warnings'   => array( array( 'section.unavailable', '<i>hostile</i><script>x</script>' ) ),
				'forms_read' => true,
			)
		)->to_array();

		$this->assertCount( 3, $envelope['evidence'] );
		$codes = array_values( array_unique( array_column( $envelope['warnings'], 'code' ) ) );
		sort( $codes );
		$this->assertSame( array( 'input.clamped', 'input.invalid_code', 'section.unavailable' ), $codes );
		foreach ( $envelope['evidence'] as $evidence ) {
			$this->assertStringNotContainsString( '<', $evidence['summary'] );
			$this->assertStringNotContainsString( 'alert', $evidence['summary'] );
			$this->assertLessThanOrEqual( Result::MAX_SUMMARY, mb_strlen( $evidence['summary'] ) );
		}
		foreach ( $envelope['warnings'] as $warning ) {
			$this->assertStringNotContainsString( '<', $warning['message'] );
			$this->assertStringNotContainsString( 'alert', $warning['message'] );
		}
	}

	public function test_a_failed_doctor_section_stays_on_the_plan(): void {
		Repair_Test::seed_every_rule();
		$GLOBALS['clicktrail_test_current_user_can'] = true;
		// The form-builder API returns garbage, so the doctor's conflict-scan section throws.
		$GLOBALS['ct_repair_gf'] = 'not a form list in /home/site/public_html/wp-content/plugins/x.php';

		$envelope = Operations::run( 'plan-repair', array( 'source' => 'doctor' ), Access::for_current_user(), self::NOW );

		$this->assertIsArray( $envelope );
		ServicesResultContractTest::assertValidEnvelope( $envelope );
		$messages = array();
		foreach ( $envelope['warnings'] as $warning ) {
			if ( 'section.unavailable' === $warning['code'] ) {
				$messages[] = $warning['message'];
			}
		}
		$this->assertNotSame( array(), $messages, 'the doctor section failure reaches the plan' );
		$this->assertStringContainsString( 'conflict-scan', implode( ' ', $messages ) );
		$this->assertStringNotContainsString( '/home/site', (string) wp_json_encode( $envelope, JSON_UNESCAPED_SLASHES ) );
	}

	public function test_a_truncated_source_does_not_claim_a_requested_code_is_absent(): void {
		$findings = array( Repair_Test::finding( 'forms.no_attribution_fields', 'medium', array( 'builder' => 'gravity', 'form_id' => 1 ) ) );
		$input    = array( 'codes' => array( 'sgtm.adapter_mismatch' ) );

		$whole = Repair_Planner::plan( $findings, Repair_Test::state(), $input, self::NOW )->to_array();
		$this->assertSame(
			array(
				array(
					'finding_code' => 'sgtm.adapter_mismatch',
					'reason'       => 'not_present',
				),
			),
			$whole['data']['unplanned']
		);
		$this->assertFalse( $whole['truncated'] );

		$cut = Repair_Planner::plan( $findings, Repair_Test::state(), $input, self::NOW, array( 'truncated' => true ) )->to_array();
		$this->assertSame( array(), $cut['data']['unplanned'], 'the source cut its list, so the code may be present' );
		$this->assertTrue( $cut['truncated'] );
	}

	/**
	 * Many form findings: same plan as a small run would give, in linear time. Before the fix this took
	 * about 6 s (quadratic finding merge plus a scan of every form per finding).
	 */
	public function test_many_form_findings_are_planned_in_linear_time(): void {
		$count    = 6000;
		$findings = array();
		$forms    = array();
		for ( $i = 1; $i <= $count; $i++ ) {
			$findings[] = Repair_Test::finding( 'forms.no_attribution_fields', 'medium', array( 'builder' => 'gravity', 'form_id' => $i ) );
			$forms[]    = Repair_Test::form( $i, "Form {$i}" );
		}
		$state = Repair_Test::state(
			array(
				'forms' => array(
					array(
						'builder'     => 'gravity',
						'can_connect' => true,
						'forms'       => $forms,
					),
				),
			)
		);

		$start    = microtime( true );
		$envelope = Repair_Planner::plan( $findings, $state, array( 'limit' => 50 ), self::NOW )->to_array();
		$elapsed  = microtime( true ) - $start;

		$this->assertLessThan( 2.0, $elapsed );
		$this->assertCount( $count, $envelope['findings'] );
		$this->assertSame( $count, $envelope['data']['totals']['proposals'] );
		$this->assertCount( 50, $envelope['data']['proposals'] );
		$this->assertSame( 'form_fields', $envelope['data']['proposals'][0]['kind'] );
		$this->assertSame( 'Form 1', $envelope['data']['proposals'][0]['target']['label'] );
	}
}
