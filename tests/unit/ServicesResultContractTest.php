<?php
/**
 * Result envelope contract (spec 040 US1, FR-001 to FR-007).
 *
 * @package ClickTrail
 */

declare(strict_types=1);

use CLICUTCL\Services\Result;
use PHPUnit\Framework\TestCase;

/**
 * Class ServicesResultContractTest
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class ServicesResultContractTest extends TestCase {

	private const NOW = 1797508800; // 2026-12-17T12:00:00Z.

	protected function setUp(): void {
		require_once dirname( __DIR__ ) . '/helpers/services-doubles.php';
	}

	/**
	 * Assertions every envelope must pass; reused by the operation-wide cases.
	 *
	 * @param mixed $envelope Value returned by a service or Operations::run().
	 */
	public static function assertValidEnvelope( $envelope ): void {
		self::assertIsArray( $envelope );
		self::assertSame( array( 'schema', 'generated_at', 'status', 'data', 'findings', 'evidence', 'warnings', 'truncated' ), array_keys( $envelope ) );
		self::assertMatchesRegularExpression( Result::SCHEMA_PATTERN, $envelope['schema'] );
		self::assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $envelope['generated_at'] );
		self::assertContains( $envelope['status'], Result::STATUSES );
		self::assertIsArray( $envelope['data'] );
		self::assertIsBool( $envelope['truncated'] );

		$severities = array();
		foreach ( $envelope['findings'] as $finding ) {
			self::assertSame( array( 'code', 'severity', 'basis', 'message', 'context' ), array_slice( array_keys( $finding ), 0, 5 ) );
			self::assertMatchesRegularExpression( Result::CODE_PATTERN, $finding['code'] );
			self::assertContains( $finding['severity'], Result::SEVERITIES );
			self::assertContains( $finding['basis'], Result::BASES );
			self::assertIsString( $finding['message'] );
			self::assertLessThanOrEqual( 300, mb_strlen( $finding['message'] ) );
			self::assertIsArray( $finding['context'] );
			foreach ( $finding['context'] as $value ) {
				self::assertTrue( null === $value || is_scalar( $value ), 'context holds scalars only' );
			}
			$severities[] = $finding['severity'];
		}
		foreach ( $envelope['evidence'] as $item ) {
			self::assertSame( array( 'id', 'basis', 'as_of', 'summary' ), array_keys( $item ) );
			self::assertContains( $item['basis'], Result::BASES );
			self::assertTrue( null === $item['as_of'] || 1 === preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $item['as_of'] ) );
			self::assertLessThanOrEqual( 200, mb_strlen( $item['summary'] ) );
		}
		foreach ( $envelope['warnings'] as $warning ) {
			self::assertSame( array( 'code', 'message' ), array_keys( $warning ) );
		}

		$expected = in_array( 'critical', $severities, true ) ? 'critical' : ( array_intersect( array( 'high', 'medium' ), $severities ) ? 'attention' : 'ok' );
		self::assertSame( $expected, $envelope['status'], 'status is derived from the findings only' );

		// Surfaces encode floats with their zero fraction (6.0 stays a number with a fraction).
		$json = wp_json_encode( $envelope, JSON_PRESERVE_ZERO_FRACTION );
		self::assertIsString( $json, 'the envelope is JSON-encodable' );
		self::assertSame( $envelope, json_decode( $json, true ), 'the JSON round trip returns the same array' );
	}

	public function test_empty_envelope_has_the_fixed_keys_in_order(): void {
		$envelope = ( new Result( 'clicktrail/status.v1', self::NOW ) )->to_array();

		self::assertValidEnvelope( $envelope );
		$this->assertSame(
			array(
				'schema'       => 'clicktrail/status.v1',
				'generated_at' => '2026-12-17T12:00:00Z',
				'status'       => 'ok',
				'data'         => array(),
				'findings'     => array(),
				'evidence'     => array(),
				'warnings'     => array(),
				'truncated'    => false,
			),
			$envelope
		);
	}

	public function test_finding_evidence_and_warning_shapes(): void {
		$result = new Result( 'clicktrail/delivery-health.v1', self::NOW );
		$result->set_data( array( 'enabled' => true, 'ratio' => 0.5, 'none' => null ) );
		$result->add_finding( 'delivery.pending_past_retry_interval', 'high', 'runtime', 'Rows are overdue.', array( 'due_now' => 4 ) );
		$result->add_evidence( 'queue.stats', 'runtime', self::NOW - 60, 'Queue counts.' );
		$result->add_evidence( 'queue.unknown', 'inference', null, 'No time.' );
		$result->add_warning( 'input.clamped', 'per_page was clamped to 100.' );
		$result->mark_truncated();

		$envelope = $result->to_array();
		self::assertValidEnvelope( $envelope );
		$this->assertSame( 'attention', $envelope['status'] );
		$this->assertSame(
			array(
				'code'     => 'delivery.pending_past_retry_interval',
				'severity' => 'high',
				'basis'    => 'runtime',
				'message'  => 'Rows are overdue.',
				'context'  => array( 'due_now' => 4 ),
			),
			$envelope['findings'][0]
		);
		$this->assertSame( '2026-12-17T11:59:00Z', $envelope['evidence'][0]['as_of'] );
		$this->assertNull( $envelope['evidence'][1]['as_of'] );
		$this->assertSame( array( array( 'code' => 'input.clamped', 'message' => 'per_page was clamped to 100.' ) ), $envelope['warnings'] );
		$this->assertTrue( $envelope['truncated'] );
	}

	/**
	 * @return array<string,array{0:string[],1:string}>
	 */
	public function status_cases(): array {
		return array(
			'none'              => array( array(), 'ok' ),
			'low and info'      => array( array( 'low', 'info' ), 'ok' ),
			'medium'            => array( array( 'info', 'medium' ), 'attention' ),
			'high'              => array( array( 'high', 'low' ), 'attention' ),
			'critical wins'     => array( array( 'high', 'critical', 'info' ), 'critical' ),
		);
	}

	/**
	 * @dataProvider status_cases
	 */
	public function test_status_is_derived_from_findings( array $severities, string $expected ): void {
		$result = new Result( 'clicktrail/doctor.v1', self::NOW );
		foreach ( $severities as $i => $severity ) {
			$result->add_finding( 'test.finding_' . $i, $severity, 'configuration', 'x' );
		}

		$this->assertSame( $expected, $result->status() );
		$this->assertSame( $expected, $result->to_array()['status'] );
	}

	/**
	 * @return array<string,array{0:string}>
	 */
	public function bad_codes(): array {
		return array(
			'uppercase'  => array( 'Delivery.Missing' ),
			'space'      => array( 'delivery.endpoint missing' ),
			'undotted'   => array( 'delivery_endpoint_missing' ),
			'trailing'   => array( 'delivery.' ),
			'hyphen'     => array( 'delivery.end-point' ),
			'empty'      => array( '' ),
		);
	}

	/**
	 * @dataProvider bad_codes
	 */
	public function test_malformed_code_is_rejected( string $code ): void {
		$this->expectException( \InvalidArgumentException::class );
		( new Result( 'clicktrail/status.v1', self::NOW ) )->add_finding( $code, 'info', 'runtime', 'x' );
	}

	public function test_unknown_severity_basis_and_schema_are_rejected(): void {
		$result = new Result( 'clicktrail/status.v1', self::NOW );
		foreach (
			array(
				static fn() => $result->add_finding( 'a.b', 'warn', 'runtime', 'x' ),
				static fn() => $result->add_finding( 'a.b', 'info', 'observed', 'x' ),
				static fn() => $result->add_evidence( 'a.b', 'guess', null, 'x' ),
				static fn() => $result->add_finding( 'a.b', 'info', 'runtime', 'x', array( 'list' => array( 1 ) ) ),
				static fn() => new Result( 'status.v1', self::NOW ),
				static fn() => new Result( 'clicktrail/Status.v1', self::NOW ),
			) as $i => $call
		) {
			try {
				$call();
				$this->fail( "case {$i} was accepted" );
			} catch ( \InvalidArgumentException $e ) {
				$this->addToAssertionCount( 1 );
			}
		}
	}

	public function test_non_finite_float_and_invalid_utf8_are_rejected(): void {
		$result = new Result( 'clicktrail/status.v1', self::NOW );
		foreach (
			array(
				array( 'x' => INF ),
				array( 'x' => NAN ),
				array( 'x' => "bad \xff byte" ),
				array( "k\xff" => 1 ),
				array( 'x' => new \stdClass() ),
				array( 'nested' => array( 'x' => -INF ) ),
			) as $i => $data
		) {
			try {
				$result->set_data( $data );
				$this->fail( "data case {$i} was accepted" );
			} catch ( \InvalidArgumentException $e ) {
				$this->addToAssertionCount( 1 );
			}
		}
		$this->assertSame( array(), $result->data() );
	}

	public function test_merge_findings_sets_source_and_keeps_one_copy_per_code_and_context(): void {
		$scan = new Result( 'clicktrail/conflict-scan.v1', self::NOW );
		$scan->add_finding( 'delivery.endpoint_missing', 'high', 'configuration', 'scan' );
		$health = new Result( 'clicktrail/delivery-health.v1', self::NOW );
		$health->add_finding( 'delivery.endpoint_missing', 'high', 'configuration', 'health' );
		$health->add_finding( 'delivery.failed_rows_present', 'medium', 'runtime', 'failed', array( 'failed' => 2 ) );

		$doctor = new Result( 'clicktrail/doctor.v1', self::NOW );
		$doctor->merge_findings( $health, 'get-delivery-health' );
		$doctor->merge_findings( $scan, 'conflict-scan' );

		$findings = $doctor->findings();
		$this->assertCount( 2, $findings );
		$this->assertSame( array( 'get-delivery-health', 'get-delivery-health' ), array_column( $findings, 'source' ) );
		$this->assertSame( 'health', $findings[0]['message'], 'the first section merged wins' );
		self::assertValidEnvelope( $doctor->to_array() );
	}

	public function test_sort_findings_orders_by_severity_then_source_then_code_and_caps(): void {
		$a = new Result( 'clicktrail/status.v1', self::NOW );
		$a->add_finding( 'z.low', 'low', 'runtime', 'x' );
		$a->add_finding( 'b.high', 'high', 'runtime', 'x' );
		$b = new Result( 'clicktrail/compatibility.v1', self::NOW );
		$b->add_finding( 'a.high', 'high', 'runtime', 'x' );
		$b->add_finding( 'c.critical', 'critical', 'runtime', 'x' );

		$doctor = new Result( 'clicktrail/doctor.v1', self::NOW );
		$doctor->merge_findings( $a, 'get-status' );
		$doctor->merge_findings( $b, 'get-compatibility' );
		$doctor->sort_findings( 3 );

		$this->assertSame( array( 'c.critical', 'b.high', 'a.high' ), array_column( $doctor->findings(), 'code' ) );
		$this->assertTrue( $doctor->to_array()['truncated'] );
	}

	public function test_message_and_summary_are_bounded(): void {
		$result = new Result( 'clicktrail/status.v1', self::NOW );
		$result->add_finding( 'a.b', 'info', 'runtime', str_repeat( 'é', 400 ) );
		$result->add_evidence( 'a.b', 'runtime', null, str_repeat( 'x', 400 ) );

		$envelope = $result->to_array();
		$this->assertSame( 300, mb_strlen( $envelope['findings'][0]['message'] ) );
		$this->assertSame( 200, mb_strlen( $envelope['evidence'][0]['summary'] ) );
		self::assertValidEnvelope( $envelope );
	}

	public function test_generated_at_is_utc_iso_from_the_injected_time(): void {
		$this->assertSame( '1970-01-01T00:00:00Z', ( new Result( 'clicktrail/status.v1', 0 ) )->to_array()['generated_at'] );
		$this->assertSame( '2026-12-17T12:00:00Z', Result::iso( self::NOW ) );
	}
}
