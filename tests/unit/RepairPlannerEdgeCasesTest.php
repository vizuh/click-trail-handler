<?php
/**
 * Repair planner edge cases found by the QA pass (spec 044): multisite scope as read from the stored
 * options, empty and corrupt sites through every source, huge limits on both entry points, the single
 * `code` input on the surface, a site without the Abilities API or WP-CLI, bounded reads (SEC-003) and
 * translations with width placeholders (SEC-005).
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
 * Class RepairPlannerEdgeCasesTest
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class RepairPlannerEdgeCasesTest extends TestCase {

	private const NOW = 1797508800;

	protected function setUp(): void {
		require_once dirname( __DIR__ ) . '/helpers/repair-planner-doubles.php';
		require_once __DIR__ . '/ServicesResultContractTest.php';
		Services_Test::reset();
		Repair_Test::translate( null );
	}

	protected function tearDown(): void {
		Operations::reset();
		unset( $GLOBALS['clicktrail_test_is_multisite'], $GLOBALS['clicktrail_test_site_options'], $GLOBALS['clicktrail_test_filters'] );
	}

	/**
	 * Run `plan-repair` as a capable web user and check the envelope.
	 *
	 * @param array<string,mixed> $input Input.
	 * @return array<string,mixed>
	 */
	private function run_plan( array $input ): array {
		$GLOBALS['clicktrail_test_current_user_can'] = true;
		$envelope = Operations::run( 'plan-repair', $input, Access::for_current_user(), self::NOW );
		$this->assertIsArray( $envelope );
		ServicesResultContractTest::assertValidEnvelope( $envelope );
		$this->assertSame( array(), Repair_Test::schema_errors( $envelope, Repair_Planner::output_schema() ) );
		$this->assertSame( 'plan_only', $envelope['data']['mode'] );
		foreach ( $envelope['data']['proposals'] as $p ) {
			$this->assertFalse( $p['applies'] );
		}
		return $envelope;
	}

	/**
	 * A multisite whose site option leaves server-side delivery to the network.
	 *
	 * @param array<string,mixed> $site Site option `clicutcl_server_side`.
	 * @param array<string,mixed> $network Network option `clicutcl_server_side_network`.
	 * @return void
	 */
	private static function seed_multisite( array $site, array $network ): void {
		Services_Test::seed_site( array( 'clicutcl_server_side' => $site ) );
		$GLOBALS['clicktrail_test_is_multisite']  = true;
		$GLOBALS['clicktrail_test_site_options'] = array( 'clicutcl_server_side_network' => $network );
	}

	// ----- Multisite (US2.7, FR-013) read from the stored options -----

	public function test_multisite_site_inheriting_the_network_gets_a_network_proposal(): void {
		self::seed_multisite(
			array( 'enabled' => 0 ),
			array(
				'enabled'      => 1,
				'endpoint_url' => '',
				'adapter'      => 'generic',
			)
		);

		$envelope = $this->run_plan( array( 'code' => 'delivery.endpoint_missing' ) );

		$this->assertCount( 1, $envelope['data']['proposals'] );
		$p = $envelope['data']['proposals'][0];
		$this->assertSame( 'delivery.endpoint_missing#option:clicutcl_server_side_network:endpoint_url', $p['id'] );
		$this->assertSame( 'network', $p['target']['scope'] );
		$this->assertSame( 'network_settings', $p['target']['admin']['screen'] );
		$this->assertSame( 'manage_network_options', $p['required_capability'] );
		$this->assertSame( 'step.open_network_settings', $p['manual_steps'][0]['code'] );
		$this->assertSame( $envelope['data'], $this->run_plan( array( 'code' => 'delivery.endpoint_missing' ) )['data'], 'deterministic (US1.9)' );
	}

	public function test_multisite_site_that_opts_out_of_the_network_gets_a_site_proposal(): void {
		self::seed_multisite(
			array(
				'use_network'  => 0,
				'enabled'      => 1,
				'endpoint_url' => '',
				'adapter'      => 'generic',
			),
			array(
				'enabled'      => 1,
				'endpoint_url' => 'https://network.example.test/collect',
				'adapter'      => 'generic',
			)
		);

		$envelope = $this->run_plan( array( 'code' => 'delivery.endpoint_missing' ) );

		$this->assertCount( 1, $envelope['data']['proposals'] );
		$p = $envelope['data']['proposals'][0];
		$this->assertSame( 'delivery.endpoint_missing#option:clicutcl_server_side:endpoint_url', $p['id'] );
		$this->assertSame( 'site', $p['target']['scope'] );
		$this->assertSame( 'settings.delivery', $p['target']['admin']['screen'] );
		$this->assertSame( 'manage_options', $p['required_capability'] );
		$this->assertStringNotContainsString( 'network.example.test', (string) wp_json_encode( $envelope ) );
	}

	public function test_multisite_with_an_empty_network_option_plans_the_site_option(): void {
		self::seed_multisite(
			array(
				'enabled'      => 1,
				'endpoint_url' => '',
				'adapter'      => 'generic',
			),
			array()
		);

		$p = $this->run_plan( array( 'code' => 'delivery.endpoint_missing' ) )['data']['proposals'];

		$this->assertCount( 1, $p );
		$this->assertSame( 'site', $p[0]['target']['scope'] );
		$this->assertSame( 'manage_options', $p[0]['required_capability'] );
	}

	// ----- Empty and corrupt sites, every source -----

	/**
	 * @return array<string,array{0:string}>
	 */
	public function sources(): array {
		return array(
			'scan'   => array( 'scan' ),
			'doctor' => array( 'doctor' ),
			'forms'  => array( 'forms' ),
		);
	}

	/**
	 * A site with no ClickTrail option, no form builder, no WooCommerce and no optimizer.
	 *
	 * @dataProvider sources
	 *
	 * @param string $source Source.
	 */
	public function test_empty_site_without_optional_plugins( string $source ): void {
		$this->assertFalse( class_exists( 'GFAPI', false ), 'no form builder' );
		$this->assertFalse( class_exists( 'WooCommerce', false ), 'no WooCommerce' );

		$envelope = $this->run_plan(
			array(
				'source' => $source,
				'limit'  => 50,
			)
		);

		$this->assertSame( $source, $envelope['data']['source'] );
		$this->assertNotContains( 'section.unavailable', array_column( $envelope['warnings'], 'code' ) );
		foreach ( $envelope['data']['proposals'] as $p ) {
			$this->assertNotSame( 'form', $p['target']['type'], 'no form proposal without a builder' );
		}
		$this->assertSame( count( $envelope['findings'] ), $envelope['data']['totals']['findings'] );
	}

	/**
	 * Strings, integers and nested arrays where arrays or scalars are expected, in every option the
	 * planner reads.
	 *
	 * @dataProvider sources
	 *
	 * @param string $source Source.
	 */
	public function test_corrupt_stored_values_give_a_valid_plan( string $source ): void {
		Services_Test::seed_site(
			array(
				'clicutcl_attribution_settings' => 'not an array',
				'clicutcl_server_side'          => array(
					'enabled'      => array( 1 ),
					'endpoint_url' => array( 'https://x.example.test/<b>MARKUP-MARKER</b>' ),
					'adapter'      => array( 'meta_capi' ),
					'use_network'  => array( 'x' ),
				),
				'clicutcl_gtm'                  => array(
					'mode'                  => array( 'sgtm' ),
					'container_id'          => array( 'GTM-X' ),
					'tagging_server_url'    => 42,
					'custom_loader_enabled' => 'yes',
					'custom_loader_url'     => array(),
				),
				'clicutcl_tracking_v2'          => array(
					'feature_flags' => 'on',
					'form_capture'  => array( 'gravityforms' => array( 'nested' ) ),
					'destinations'  => array(
						'meta'   => 'enabled',
						'google' => array(
							'enabled'     => 1,
							'credentials' => array( 'api_secret' => array( 'SECRET-MARKER-NESTED' ) ),
						),
						'../x'   => array( 'enabled' => 1 ),
					),
				),
			)
		);

		$envelope = $this->run_plan(
			array(
				'source' => $source,
				'limit'  => 50,
			)
		);

		$json = (string) wp_json_encode( $envelope );
		$this->assertStringNotContainsString( 'SECRET-MARKER', $json );
		$this->assertStringNotContainsString( 'MARKUP-MARKER', $json );
		$this->assertStringNotContainsString( '../x', $json );
		foreach ( $envelope['data']['proposals'] as $p ) {
			if ( 'option' === $p['target']['type'] ) {
				$this->assertContains( $p['target']['option'], Repair_Planner::OPTIONS );
				$this->assertMatchesRegularExpression( '/^[a-z0-9_.-]+$/', $p['target']['path'] );
			}
		}
	}

	// ----- Input bounds on both entry points (FR-002, FR-003, SEC-003) -----

	/**
	 * @return array<string,array{0:mixed}>
	 */
	public function huge_limits(): array {
		return array(
			'eleven digit string' => array( '99999999999' ),
			'forty digit string'  => array( str_repeat( '9', 40 ) ),
			'PHP_INT_MAX'         => array( PHP_INT_MAX ),
			'float 1e12'          => array( 1e12 ),
		);
	}

	/**
	 * @dataProvider huge_limits
	 *
	 * @param mixed $limit Raw limit.
	 */
	public function test_huge_limit_is_clamped_on_the_surface_and_in_build( $limit ): void {
		Repair_Test::seed_every_rule();

		$surface = $this->run_plan( array( 'limit' => $limit ) );
		$this->assertContains( 'input.clamped', array_column( $surface['warnings'], 'code' ) );
		$this->assertLessThanOrEqual( Repair_Planner::MAX_PROPOSALS, count( $surface['data']['proposals'] ) );
		$this->assertSame( $surface['data']['totals']['proposals'], count( $surface['data']['proposals'] ), 'the seed has fewer than 50 proposals, so all are returned' );

		$direct = Repair_Planner::build( array( 'limit' => $limit ), self::NOW )->to_array();
		$this->assertContains( 'input.clamped', array_column( $direct['warnings'], 'code' ), 'build() clamps instead of falling back to the default' );
		$this->assertSame( $surface['data'], $direct['data'] );
	}

	public function test_huge_negative_limit_string_in_build_clamps_to_one(): void {
		Repair_Test::seed_every_rule();

		$direct = Repair_Planner::build( array( 'limit' => '-' . str_repeat( '9', 30 ) ), self::NOW )->to_array();

		$this->assertCount( 1, $direct['data']['proposals'] );
		$this->assertContains( 'input.clamped', array_column( $direct['warnings'], 'code' ) );
	}

	public function test_surface_accepts_only_a_known_single_code(): void {
		Repair_Test::seed_every_rule();
		$GLOBALS['clicktrail_test_current_user_can'] = true;

		foreach ( array( 'not.a.known_code', '<script>x</script>', 'cache.client_fallback_off,sgtm.container_missing' ) as $bad ) {
			$result = Operations::run( 'plan-repair', array( 'code' => $bad ), Access::for_current_user(), self::NOW );
			$this->assertInstanceOf( WP_Error::class, $result, $bad );
			$this->assertSame( 'clicktrail_invalid_input', $result->get_error_code() );
		}

		$one = $this->run_plan( array( 'code' => 'cache.client_fallback_off' ) );
		$this->assertSame( array( 'cache.client_fallback_off' ), array_values( array_unique( array_column( $one['data']['proposals'], 'finding_code' ) ) ) );
		$this->assertSame( array( 'cache.client_fallback_off' ), array_column( $one['findings'], 'code' ) );

		$informational = $this->run_plan( array( 'code' => 'call_tracking.detected' ) );
		$this->assertSame( array(), $informational['data']['proposals'] );
		$this->assertSame(
			array(
				array(
					'finding_code' => 'call_tracking.detected',
					'reason'       => 'not_present',
				),
			),
			$informational['data']['unplanned']
		);
	}

	// ----- WordPress without the Abilities API and without WP-CLI -----

	public function test_plans_through_operations_without_the_abilities_api_or_wp_cli(): void {
		$this->assertFalse( function_exists( 'wp_register_ability' ) );
		$this->assertFalse( class_exists( 'WP_CLI', false ) );
		Repair_Test::seed_every_rule();

		$envelope = $this->run_plan( array() );

		$this->assertNotSame( array(), $envelope['data']['proposals'] );
		$this->assertFalse( function_exists( 'wp_register_ability' ), 'the planner registers nothing' );
	}

	// ----- Bounded reads (SEC-003) -----

	public function test_capture_switch_is_read_at_most_once_per_platform(): void {
		$calls                                     = array();
		$GLOBALS['clicktrail_test_filters']        = array(
			'clicutcl_form_capture_enabled' => static function ( $enabled, $platform ) use ( &$calls ) {
				$calls[] = $platform;
				return $enabled;
			},
		);
		$findings = array();
		foreach ( Repair_Test::PLATFORMS as $platform ) {
			for ( $i = 0; $i < 4; $i++ ) {
				$findings[] = Repair_Test::finding( 'integrations.detected_capture_off', 'medium', array( 'key' => $platform ) );
			}
		}
		$findings[] = Repair_Test::finding( 'integrations.detected_capture_off', 'medium', array( 'key' => 'not-a-platform' ) );

		$state = Repair_Planner::read_state( false, array_column( array_column( $findings, 'context' ), 'key' ) );

		$this->assertCount( count( Repair_Test::PLATFORMS ), $calls );
		$this->assertSame( count( $calls ), count( array_unique( $calls ) ) );
		$this->assertNotContains( 'not-a-platform', $calls );
		$this->assertCount( 13, $state['tracking']['form_capture'] );
	}

	public function test_forms_are_listed_once_per_run_whatever_the_number_of_form_findings(): void {
		Repair_Test::seed_every_rule();
		$GLOBALS['clicktrail_test_current_user_can'] = true;

		$GLOBALS['ct_repair_form_reads'] = 0;
		$this->run_plan( array( 'code' => 'cache.client_fallback_off' ) );
		$scan_only = $GLOBALS['ct_repair_form_reads'];

		$GLOBALS['ct_repair_form_reads'] = 0;
		$this->run_plan( array( 'limit' => 50 ) );
		$with_forms = $GLOBALS['ct_repair_form_reads'];

		// One list_forms(): one GFAPI::get_forms() plus one get_form() per form (two forms seeded).
		$this->assertSame( 3, $with_forms - $scan_only );
	}

	// ----- No visitor data (FR-029) -----

	/**
	 * The seed's last delivery error carries an e-mail address, an IP, a URL path and a file path, and
	 * the dispatch buffer and failure telemetry carry markers; none of it reaches a plan.
	 *
	 * @dataProvider sources
	 *
	 * @param string $source Source.
	 */
	public function test_no_visitor_or_error_data_reaches_a_plan( string $source ): void {
		$wpdb             = Repair_Test::seed_every_rule();
		$wpdb->touch_rows = array( Services_Test::touch_row( 1 ) );

		$json = (string) wp_json_encode(
			$this->run_plan(
				array(
					'source' => $source,
					'limit'  => 50,
				)
			),
			JSON_UNESCAPED_SLASHES
		);

		foreach ( array( 'jane@example.test', '203.0.113.5', 'ERROR-URL-MARKER', 'DISPATCH-MARKER', 'FAILURE-TELEMETRY-MARKER', '/home/site', 'VISITOR-ID-MARKER', 'SESSION-ID-MARKER', 'EVENT-ID-MARKER', 'GCLID-MARKER', 'EMAIL-MARKER' ) as $marker ) {
			$this->assertStringNotContainsString( $marker, $json, "{$source} returns {$marker}" );
		}
		if ( 'doctor' !== $source ) {
			// The doctor's own readers may count rows (040); the scan and the form inspection read none.
			$this->assertSame( array(), $wpdb->log, 'no query' );
		}
	}

	// ----- Hostile translations (SEC-005) -----

	/**
	 * @return array<string,array{0:string}>
	 */
	public function width_placeholders(): array {
		return array(
			'padded first argument' => array( '%1$4000s' ),
			'padded plain'          => array( 'IGNORE-MARKER %4000s' ),
			'precision'             => array( '%.3s %.3s %.3s' ),
			'other conversion'      => array( '%x %b %e' ),
		);
	}

	/**
	 * A translation may change the sentence, but not use a width, precision or another conversion: the
	 * English template is used instead, so a pack cannot make vsprintf() allocate before the bound.
	 *
	 * @dataProvider width_placeholders
	 *
	 * @param string $hostile Translation of every string.
	 */
	public function test_translation_with_width_or_other_conversions_falls_back_to_english( string $hostile ): void {
		list( $findings, $state ) = Repair_Test::every_rule();
		Repair_Test::translate( $hostile );

		$envelope = Repair_Planner::plan( $findings, $state, array( 'limit' => 50 ), self::NOW )->to_array();
		$by_id    = array_column( $envelope['data']['proposals'], null, 'id' );

		$this->assertSame(
			'No ClickTrail screen has this switch in this release: set form_capture.gravityforms to 1 in the clicutcl_tracking_v2 option.',
			$by_id['integrations.detected_capture_off#option:clicutcl_tracking_v2:form_capture.gravityforms']['how_to_apply']
		);
		$this->assertStringNotContainsString( '    ', (string) wp_json_encode( $envelope['data'] ) );
	}
}
