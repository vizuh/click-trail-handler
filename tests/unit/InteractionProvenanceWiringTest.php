<?php
/**
 * Spec 045 wiring through the real Dispatcher and the 040 conversions service.
 *
 * - FR-011, FR-021, US1 scenario 13: a built-in bot token reaches the stored interaction on the
 *   `server` intake as on `browser`, and has no effect on `lifecycle` or `unknown` intake.
 * - SC-005, US3: with the marker set, `list-conversions` issues a select naming the four columns and
 *   returns the stored values; without it, the select is the base commit's and the values read unknown.
 *
 * Each test loads the plugin through tests/helpers/services-doubles.php, so each runs in its own process.
 *
 * @package ClickTrail
 */

declare(strict_types=1);

use CLICUTCL\Services\Access;
use CLICUTCL\Services\Operations;
use PHPUnit\Framework\TestCase;

/**
 * Class InteractionProvenanceWiringTest
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class InteractionProvenanceWiringTest extends TestCase {

	private const GOOGLEBOT = 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)';

	protected function setUp(): void {
		require_once dirname( __DIR__ ) . '/helpers/services-doubles.php';
		require_once dirname( __DIR__ ) . '/helpers/interaction-provenance-doubles.php';
	}

	/**
	 * Dispatch one event through the real Dispatcher on a schema-7 site and return the touch INSERT.
	 *
	 * @param string $intake      Intake.
	 * @param string $integration Integration.
	 * @param array  $meta        Event meta.
	 * @return string
	 */
	private function dispatch( string $intake, string $integration = '', array $meta = array() ): string {
		$GLOBALS['clicktrail_test_options']['clicutcl_db_version']                    = 7;
		$GLOBALS['clicktrail_test_options']['clicutcl_touch_events_table_ready']      = 1;
		$GLOBALS['clicktrail_test_options']['clicutcl_touch_events_provenance_ready'] = 1;
		$wpdb                       = new Interaction_Provenance_Wpdb();
		$GLOBALS['wpdb']            = $wpdb;
		$_SERVER['HTTP_USER_AGENT'] = self::GOOGLEBOT;

		\CLICUTCL\Server_Side\Dispatcher::dispatch_from_v2(
			array(
				'event_name' => 'lead',
				'event_id'   => 'lead_' . $intake,
				'meta'       => $meta,
			),
			$intake,
			$integration
		);

		$inserts = $wpdb->matching( 'INSERT INTO wp_clicutcl_touch_events' );
		$this->assertCount( 1, $inserts );
		return $inserts[0];
	}

	public function test_a_listed_crawler_on_the_server_intake_is_stored_as_browser_agent_observed(): void {
		$insert = $this->dispatch( 'server', '', array( 'interaction_type' => 'human_browser' ) );

		$this->assertStringContainsString( "'server', NULL, NULL, 'browser_agent', 'observed', 'unknown', 'unknown'", $insert );
		$this->assertStringNotContainsString( 'googlebot', strtolower( $insert ), 'The user agent and the token are not stored.' );
	}

	public function test_a_listed_crawler_on_the_lifecycle_intake_has_no_effect(): void {
		$insert = $this->dispatch( 'lifecycle' );

		$this->assertStringContainsString( "'lifecycle', NULL, NULL, 'api_client', 'verified', 'rest_api', 'verified'", $insert );
	}

	public function test_a_listed_crawler_on_the_unknown_intake_has_no_effect(): void {
		$insert = $this->dispatch( 'unknown', '', array( 'interaction_type' => 'human_browser' ) );

		$this->assertStringContainsString( "'unknown', NULL, NULL, 'human_browser', 'declared', 'unknown', 'unknown'", $insert );
	}

	/**
	 * Seed a site for the conversions service: one row written after the upgrade, one before.
	 *
	 * @param int|null $marker Provenance marker, null = never written.
	 * @return \Services_Test_Wpdb
	 */
	private function conversions_site( ?int $marker ): \Services_Test_Wpdb {
		$options = null === $marker ? array() : array( 'clicutcl_touch_events_provenance_ready' => $marker );
		$wpdb    = \Services_Test::seed_site( $options );
		if ( null === $marker ) {
			unset( $GLOBALS['clicktrail_test_options']['clicutcl_touch_events_provenance_ready'] );
		}
		$wpdb->touch_rows = array(
			\Services_Test::touch_row(
				1,
				array(
					'interaction_type'             => 'browser_agent',
					'interaction_provenance'       => 'observed',
					'conversion_origin'            => 'checkout',
					'conversion_origin_provenance' => 'verified',
				)
			),
			\Services_Test::touch_row(
				2,
				array(
					'interaction_type'             => 'unknown',
					'interaction_provenance'       => 'unknown',
					'conversion_origin'            => 'unknown',
					'conversion_origin_provenance' => 'unknown',
				)
			),
		);
		return $wpdb;
	}

	/**
	 * Run list-conversions as a capable user.
	 *
	 * @return array<string,mixed>
	 */
	private function list_conversions(): array {
		$GLOBALS['clicktrail_test_current_user_can'] = true;
		$envelope                                   = Operations::run( 'list-conversions', array(), Access::for_current_user(), \Services_Test::NOW );
		$this->assertIsArray( $envelope );
		return array_column( $envelope['data']['rows'], null, 'id' );
	}

	/**
	 * The touch-events SELECT statements the run issued (page() rows, not COUNT).
	 *
	 * @param \Services_Test_Wpdb $wpdb Recording double.
	 * @return string[]
	 */
	private function selects( \Services_Test_Wpdb $wpdb ): array {
		$out = array();
		foreach ( $wpdb->log as $entry ) {
			if ( 'get_results' === $entry[0] && 0 === strpos( $entry[1], 'SELECT id, event_name' ) ) {
				$out[] = $entry[1];
			}
		}
		$this->assertNotSame( array(), $out );
		return $out;
	}

	public function test_with_the_marker_the_service_selects_and_returns_the_stored_values(): void {
		$wpdb = $this->conversions_site( 1 );

		$rows = $this->list_conversions();

		foreach ( $this->selects( $wpdb ) as $sql ) {
			$this->assertStringContainsString( ', interaction_type, interaction_provenance, conversion_origin, conversion_origin_provenance FROM ', $sql );
			foreach ( array( 'visitor_id', 'session_id', 'event_id' ) as $absent ) {
				$this->assertStringNotContainsString( $absent, $sql );
			}
		}
		$this->assertSame(
			array(
				'type'       => 'browser_agent',
				'provenance' => 'observed',
			),
			$rows[1]['interaction']
		);
		$this->assertSame(
			array(
				'type'       => 'checkout',
				'provenance' => 'verified',
			),
			$rows[1]['origin']
		);
		$unknown = array(
			'type'       => 'unknown',
			'provenance' => 'unknown',
		);
		$this->assertSame( $unknown, $rows[2]['interaction'], 'A pre-upgrade row reads unknown.' );
		$this->assertSame( $unknown, $rows[2]['origin'] );
	}

	/**
	 * @return array<string,array{?int}>
	 */
	public static function markerOffProvider(): array {
		return array(
			'marker 0'      => array( 0 ),
			'marker absent' => array( null ),
		);
	}

	/**
	 * @dataProvider markerOffProvider
	 *
	 * @param int|null $marker Marker.
	 */
	public function test_without_the_marker_the_service_issues_the_base_select_and_reads_unknown( ?int $marker ): void {
		$wpdb = $this->conversions_site( $marker );
		// What a schema-6 select returns: the four columns are not in the result set.
		foreach ( $wpdb->touch_rows as $i => $row ) {
			$wpdb->touch_rows[ $i ] = array_diff_key( $row, array_flip( array( 'interaction_type', 'interaction_provenance', 'conversion_origin', 'conversion_origin_provenance' ) ) );
		}

		$rows = $this->list_conversions();

		foreach ( $this->selects( $wpdb ) as $sql ) {
			$this->assertStringContainsString( 'landing_path, order_id, amount, currency, created_at FROM ', $sql );
			$this->assertStringNotContainsString( 'interaction_type', $sql );
			$this->assertStringNotContainsString( 'conversion_origin', $sql );
		}
		$this->assertCount( 2, $rows, 'The conversions list keeps working without the columns.' );
		foreach ( $rows as $row ) {
			$this->assertSame( 'unknown', $row['interaction']['type'] );
			$this->assertSame( 'unknown', $row['origin']['type'] );
		}
	}
}
