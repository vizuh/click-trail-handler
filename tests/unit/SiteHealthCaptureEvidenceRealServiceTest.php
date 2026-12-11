<?php
/**
 * Site Health capture evidence on the real tracking-health service (spec 043 FR-026 with spec 040's
 * `data.conversions_seen`): a site without a stored conversion is `good` ("No conversions recorded yet"),
 * a site whose stored conversions all lack campaign data is `recommended`.
 *
 * Runs the real `Tracking_Health_Service` on the seeded site of spec 040 (`tests/helpers/services-doubles.php`),
 * which may only be loaded in separate processes.
 *
 * @package ClickTrail
 */

use CLICUTCL\Admin\SiteHealth;
use PHPUnit\Framework\TestCase;

/**
 * Class SiteHealthCaptureEvidenceRealServiceTest
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class SiteHealthCaptureEvidenceRealServiceTest extends TestCase {

	protected function setUp(): void {
		require_once dirname( __DIR__ ) . '/helpers/services-doubles.php';
		require_once dirname( __DIR__ ) . '/helpers/site-health-doubles.php';
	}

	/**
	 * Seeded site with the given conversion rows; returns the capture evidence result.
	 *
	 * @param array<int,array<string,mixed>> $rows Touch rows.
	 * @return array<string,mixed>
	 */
	private static function capture_evidence( array $rows ): array {
		$wpdb             = Services_Test::seed_site();
		$wpdb->touch_rows = $rows;
		return ( new SiteHealth() )->test_capture_evidence();
	}

	public function test_no_stored_conversion_is_good(): void {
		$result = self::capture_evidence( array() );

		$this->assertSame( array( 'good', 'No conversions recorded yet' ), array( $result['status'], $result['label'] ) );
		$this->assertStringNotContainsString( 'cannot tell yet', $result['description'] );
	}

	public function test_stored_conversions_without_campaign_data_are_recommended(): void {
		$result = self::capture_evidence( array( Services_Test::touch_row( 1, array( 'touch_source' => '' ) ) ) );

		$this->assertSame( array( 'recommended', 'No stored conversion carries campaign data yet' ), array( $result['status'], $result['label'] ) );
		$this->assertStringNotContainsString( 'cannot tell yet', $result['description'] );
	}

	public function test_an_attributed_conversion_is_good(): void {
		$result = self::capture_evidence( array( Services_Test::touch_row( 1 ) ) );

		$this->assertSame( array( 'good', 'A stored conversion carries campaign data' ), array( $result['status'], $result['label'] ) );
	}
}
