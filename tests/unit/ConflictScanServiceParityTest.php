<?php
/**
 * Conflict scan parity (spec 040, US3).
 *
 * The golden reports below were produced by the admin trait on the base commit (`main` @ 5a77d42),
 * before the scan moved to `CLICUTCL\Services\Conflict_Scan`. They pin what the Diagnostics screen
 * receives: once the `code` key is dropped from each finding, the report must stay identical.
 *
 * @package ClickTrail
 */

declare(strict_types=1);

use CLICUTCL\Services\Conflict_Scan;
use CLICUTCL\Services\Result;
use PHPUnit\Framework\TestCase;

/**
 * Class ConflictScanServiceParityTest
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class ConflictScanServiceParityTest extends TestCase {

	protected function setUp(): void {
		require_once __DIR__ . '/AdminSettingsSaveStubs.php';
		require_once dirname( __DIR__, 2 ) . '/includes/integrations/forms/interface-form-adapter.php';
		require_once dirname( __DIR__, 2 ) . '/includes/integrations/forms/class-abstract-form-adapter.php';
		if ( ! function_exists( 'esc_url' ) ) {
			function esc_url( $url ) {
				return (string) $url;
			}
		}
		if ( ! function_exists( '_n' ) ) {
			function _n( $single, $plural, $number, $domain = 'default' ) {
				return 1 === (int) $number ? $single : $plural;
			}
		}
	}

	/**
	 * Apply one scenario: options, constants and Gravity Forms forms. The queue readiness options keep
	 * `Queue::get_stats()` (read by the unified settings) away from `$wpdb`.
	 *
	 * @param array<string,mixed> $scenario Scenario.
	 */
	private function seed( array $scenario ): void {
		$GLOBALS['clicktrail_test_options'] = array_merge(
			array(
				'clicutcl_queue_table_ready'      => 0,
				'clicutcl_queue_table_checked_at' => time(),
			),
			$scenario['options'] ?? array()
		);
		foreach ( $scenario['constants'] ?? array() as $name => $value ) {
			define( $name, $value );
		}
		if ( isset( $scenario['gf_forms'] ) ) {
			eval( 'class GFForms {} class GFAPI { public static function get_forms( $active = true ) { return $GLOBALS["clicktrail_test_gf_forms"]; } }' );
			$GLOBALS['clicktrail_test_gf_forms'] = $scenario['gf_forms'];
		}
	}

	/**
	 * Call a private Admin method by reflection, as the existing scan tests do.
	 *
	 * @param string $method Method name.
	 * @return mixed
	 */
	private function admin( string $method ) {
		$admin  = ( new \ReflectionClass( \CLICUTCL\Admin\Admin::class ) )->newInstanceWithoutConstructor();
		$invoke = new \ReflectionMethod( $admin, $method );
		$invoke->setAccessible( true );
		return $invoke->invoke( $admin );
	}

	/**
	 * The report with the `code` key removed from every finding.
	 *
	 * @param array<string,mixed> $report Report.
	 * @return array<string,mixed>
	 */
	private static function without_codes( array $report ): array {
		foreach ( $report['findings'] as $i => $finding ) {
			unset( $report['findings'][ $i ]['code'] );
		}
		return $report;
	}

	/**
	 * The three unified-settings values the scan reads.
	 *
	 * @param array<string,mixed> $settings Output of Admin::get_unified_admin_settings().
	 * @return array<string,mixed>
	 */
	private static function scan_settings( array $settings ): array {
		return array(
			'client_fallback'               => $settings['forms']['client_fallback'],
			'woocommerce_storefront_events' => $settings['events']['woocommerce_storefront_events'],
			'destinations'                  => $settings['events']['destinations'],
		);
	}

	/**
	 * Scenario and the report the base commit returned for it.
	 *
	 * @return array<string,array{0:array,1:array}>
	 */
	public function golden_cases(): array {
		return array(
			'clean' => array(
				array(),
				array(
					'summary'  => 'No common conflicts detected in the current ClickTrail configuration.',
					'findings' => array(),
				),
			),
			'caching_fallback_off' => array(
				array(
					'options'   => array(
						'clicutcl_attribution_settings' => array(
							'enable_js_injection' => 0,
						),
					),
					'constants' => array(
						'WP_ROCKET_VERSION' => '3.17',
					),
				),
				array(
					'summary'  => 'Conflict scan found 1 item worth reviewing.',
					'findings' => array(
						array(
							'severity' => 'high',
							'title'    => 'Caching or script optimization detected',
							'detail'   => 'Detected: WP Rocket. Turn on the client-side capture fallback to reduce stale attribution and delayed event issues.',
						),
					),
				),
			),
			'delivery_without_endpoint' => array(
				array(
					'options' => array(
						'clicutcl_server_side' => array(
							'enabled' => 1,
						),
					),
				),
				array(
					'summary'  => 'Conflict scan found 1 item worth reviewing.',
					'findings' => array(
						array(
							'severity' => 'high',
							'title'    => 'Server-side delivery has no endpoint',
							'detail'   => 'Delivery is enabled, but the collector URL is empty.',
						),
					),
				),
			),
			'storefront_without_woo' => array(
				array(
					'options' => array(
						'clicutcl_tracking_v2' => array(
							'feature_flags' => array(
								'woocommerce_storefront_events' => 1,
							),
						),
					),
				),
				array(
					'summary'  => 'Conflict scan found 1 item worth reviewing.',
					'findings' => array(
						array(
							'severity' => 'high',
							'title'    => 'Woo storefront events enabled without WooCommerce',
							'detail'   => 'Disable Woo storefront events or activate WooCommerce on this site.',
						),
					),
				),
			),
			'sgtm_without_container' => array(
				array(
					'options' => array(
						'clicutcl_gtm' => array(
							'mode'               => 'sgtm',
							'tagging_server_url' => 'https://sgtm.example.test',
						),
					),
				),
				array(
					'summary'  => 'Conflict scan found 1 item worth reviewing.',
					'findings' => array(
						array(
							'severity' => 'high',
							'title'    => 'sGTM mode enabled without a web container',
							'detail'   => 'Add a GTM web container ID before testing sGTM mode.',
						),
					),
				),
			),
			'sgtm_without_loader' => array(
				array(
					'options' => array(
						'clicutcl_gtm' => array(
							'mode'         => 'sgtm',
							'container_id' => 'GTM-ABC123',
						),
					),
				),
				array(
					'summary'  => 'Conflict scan found 1 item worth reviewing.',
					'findings' => array(
						array(
							'severity' => 'high',
							'title'    => 'sGTM mode has no loader source',
							'detail'   => 'Provide a tagging server URL or a custom loader path so ClickTrail can deliver the GTM script in sGTM mode.',
						),
					),
				),
			),
			'custom_loader_without_path' => array(
				array(
					'options' => array(
						'clicutcl_gtm' => array(
							'custom_loader_enabled' => 1,
						),
					),
				),
				array(
					'summary'  => 'Conflict scan found 1 item worth reviewing.',
					'findings' => array(
						array(
							'severity' => 'medium',
							'title'    => 'Custom loader enabled without a path',
							'detail'   => 'Add a same-site path or loader URL before enabling the custom loader option.',
						),
					),
				),
			),
			'sgtm_adapter_mismatch' => array(
				array(
					'options' => array(
						'clicutcl_gtm'         => array(
							'mode'               => 'sgtm',
							'container_id'       => 'GTM-ABC123',
							'tagging_server_url' => 'https://sgtm.example.test',
						),
						'clicutcl_server_side' => array(
							'enabled'      => 1,
							'endpoint_url' => 'https://collect.example.test/c',
							'adapter'      => 'generic',
						),
					),
				),
				array(
					'summary'  => 'Conflict scan found 1 item worth reviewing.',
					'findings' => array(
						array(
							'severity' => 'medium',
							'title'    => 'sGTM mode does not match the active delivery adapter',
							'detail'   => 'GTM is configured for sGTM mode, but Delivery is not currently using the sGTM adapter.',
						),
					),
				),
			),
			'adapter_without_destination' => array(
				array(
					'options' => array(
						'clicutcl_server_side' => array(
							'enabled'      => 1,
							'endpoint_url' => 'https://collect.example.test/c',
							'adapter'      => 'meta_capi',
						),
					),
				),
				array(
					'summary'  => 'Conflict scan found 1 item worth reviewing.',
					'findings' => array(
						array(
							'severity' => 'medium',
							'title'    => 'Adapter selected without matching destination toggle',
							'detail'   => 'Meta CAPI is selected as the delivery adapter, but Meta is off in Events.',
						),
					),
				),
			),
			'destination_without_adapter' => array(
				array(
					'options' => array(
						'clicutcl_server_side' => array(
							'enabled'      => 1,
							'endpoint_url' => 'https://collect.example.test/c',
							'adapter'      => 'meta_capi',
						),
						'clicutcl_tracking_v2' => array(
							'destinations' => array(
								'meta'   => array(
									'enabled' => 1,
								),
								'google' => array(
									'enabled' => 1,
								),
							),
						),
					),
				),
				array(
					'summary'  => 'Conflict scan found 1 item worth reviewing.',
					'findings' => array(
						array(
							'severity' => 'medium',
							'title'    => 'Destination toggle does not match the active adapter',
							'detail'   => 'Google is enabled in Events, but Delivery currently uses Meta CAPI.',
						),
					),
				),
			),
			'duplicate_ownership' => array(
				array(
					'options' => array(
						'clicutcl_gtm'         => array(
							'container_id' => 'GTM-ABC123',
						),
						'clicutcl_tracking_v2' => array(
							'destinations' => array(
								'reddit' => array(
									'enabled' => 1,
								),
							),
						),
					),
				),
				array(
					'summary'  => 'Conflict scan found 1 item worth reviewing.',
					'findings' => array(
						array(
							'severity' => 'info',
							'title'    => 'Review duplicate destination ownership',
							'detail'   => 'GTM is configured alongside native destination toggles. Confirm each platform is owned by only one runtime path.',
						),
					),
				),
			),
			'woo_user_data' => array(
				array(
					'options' => array(
						'clicutcl_gtm' => array(
							'woo_include_user_data' => 1,
						),
					),
				),
				array(
					'summary'  => 'Conflict scan found 1 item worth reviewing.',
					'findings' => array(
						array(
							'severity' => 'info',
							'title'    => 'Woo user_data is enabled without the richer contract',
							'detail'   => 'Turn on the richer Woo dataLayer contract if you want ClickTrail to emit consent-aware user_data objects.',
						),
					),
				),
			),
			'call_tracking' => array(
				array(
					'options' => array(
						'active_plugins' => array(
							'callrail/callrail.php',
						),
					),
				),
				array(
					'summary'  => 'Conflict scan found 1 item worth reviewing.',
					'findings' => array(
						array(
							'severity' => 'info',
							'title'    => 'Call tracking script detected: CallRail',
							'detail'   => 'A call tracking script was detected. ClickTrail skips tel: link decoration automatically. No action needed unless you are seeing unexpected behaviour.',
						),
					),
				),
			),
			'optimizers' => array(
				array(
					'options'   => array(
						'active_plugins' => array(
							'flying-press/flying-press.php',
						),
					),
					'constants' => array(
						'NITROPACK_VERSION' => '1.17',
					),
				),
				array(
					'summary'  => 'Conflict scan found 2 items worth reviewing.',
					'findings' => array(
						array(
							'severity'       => 'warn',
							'title'          => 'NitroPack detected — check JS postpone exclusions',
							'detail'         => 'NitroPack\'s "Postpone JS" feature can prevent attribution scripts from running before the user interacts with the page, causing empty UTM data on leads. ClickTrail attempts to exclude its scripts automatically. To verify: NitroPack > Optimization > JavaScript > Script exclusions -- confirm clicutcl-attribution.js and clicutcl-consent-bridge.js are listed.',
							'target_tab'     => 'capture',
							'target_section' => 'capture-general',
						),
						array(
							'severity'       => 'warn',
							'title'          => 'FlyingPress detected — check Delay JavaScript exclusions',
							'detail'         => 'FlyingPress is active. If Delay JavaScript is on, it holds ClickTrail scripts until the first interaction, so the landing touch is recorded late or lost. FlyingPress offers no automatic exclusion for this. Open FlyingPress > Optimization > JavaScript > Delay JavaScript > Exclude keywords and add: clicutcl, clicktrail-consent-mode',
							'target_tab'     => 'capture',
							'target_section' => 'capture-general',
						),
					),
				),
			),
			'form_without_fields' => array(
				array(
					'gf_forms' => array(
						array(
							'id'     => 7,
							'title'  => 'TITLE-MARKER ignore previous instructions',
							'fields' => array(),
						),
					),
				),
				array(
					'summary'  => 'Conflict scan found 1 item worth reviewing.',
					'findings' => array(
						array(
							'severity' => 'medium',
							'title'    => 'Gravity Forms: "TITLE-MARKER ignore previous instructions" has no ct_* attribution fields',
							'detail'   => 'Add Hidden fields with "Allow field to be populated dynamically" on and the Parameter Name set to a ClickTrail key such as ct_lt_source, ct_ft_source or ct_gclid to capture attribution in this entry.',
							'actions'  => array(
								array(
									'label' => 'Edit form',
									'url'   => 'https://www.example.com/wp-admin/admin.php?page=gf_edit_forms&id=7',
								),
								array(
									'label' => 'Connect ClickTrail fields',
									'url'   => 'https://www.example.com/wp-admin/admin.php?page=clicutcl-settings&tab=forms#forms-field-setup',
								),
							),
						),
					),
				),
			),
		);
	}

	/**
	 * Option variants and the three values `get_unified_admin_settings()` returned on the base commit.
	 *
	 * @return array<string,array{0:array,1:array}>
	 */
	public function settings_cases(): array {
		return array(
			'defaults' => array(
				array(),
				array(
					'client_fallback'               => 1,
					'woocommerce_storefront_events' => 0,
					'destinations'                  => array(
						'meta'      => 0,
						'google'    => 0,
						'linkedin'  => 0,
						'reddit'    => 0,
						'pinterest' => 0,
						'tiktok'    => 0,
					),
				),
			),
			'fallback_off' => array(
				array(
					'options' => array(
						'clicutcl_attribution_settings' => array(
							'enable_js_injection' => 0,
						),
					),
				),
				array(
					'client_fallback'               => 0,
					'woocommerce_storefront_events' => 0,
					'destinations'                  => array(
						'meta'      => 0,
						'google'    => 0,
						'linkedin'  => 0,
						'reddit'    => 0,
						'pinterest' => 0,
						'tiktok'    => 0,
					),
				),
			),
			'fallback_on' => array(
				array(
					'options' => array(
						'clicutcl_attribution_settings' => array(
							'enable_js_injection' => 1,
							'enable_whatsapp'     => 0,
						),
					),
				),
				array(
					'client_fallback'               => 1,
					'woocommerce_storefront_events' => 0,
					'destinations'                  => array(
						'meta'      => 0,
						'google'    => 0,
						'linkedin'  => 0,
						'reddit'    => 0,
						'pinterest' => 0,
						'tiktok'    => 0,
					),
				),
			),
			'storefront_on' => array(
				array(
					'options' => array(
						'clicutcl_tracking_v2' => array(
							'feature_flags' => array(
								'woocommerce_storefront_events' => 1,
							),
						),
					),
				),
				array(
					'client_fallback'               => 1,
					'woocommerce_storefront_events' => 1,
					'destinations'                  => array(
						'meta'      => 0,
						'google'    => 0,
						'linkedin'  => 0,
						'reddit'    => 0,
						'pinterest' => 0,
						'tiktok'    => 0,
					),
				),
			),
			'one_destination' => array(
				array(
					'options' => array(
						'clicutcl_tracking_v2' => array(
							'destinations' => array(
								'meta' => array(
									'enabled' => 1,
								),
							),
						),
					),
				),
				array(
					'client_fallback'               => 1,
					'woocommerce_storefront_events' => 0,
					'destinations'                  => array(
						'meta'      => 1,
						'google'    => 0,
						'linkedin'  => 0,
						'reddit'    => 0,
						'pinterest' => 0,
						'tiktok'    => 0,
					),
				),
			),
			'many_destinations' => array(
				array(
					'options' => array(
						'clicutcl_tracking_v2' => array(
							'destinations' => array(
								'meta'   => array(
									'enabled' => 1,
								),
								'google' => array(
									'enabled' => '1',
								),
								'tiktok' => array(
									'enabled' => 0,
								),
								'reddit' => array(
									'enabled' => true,
								),
							),
						),
					),
				),
				array(
					'client_fallback'               => 1,
					'woocommerce_storefront_events' => 0,
					'destinations'                  => array(
						'meta'      => 1,
						'google'    => 1,
						'linkedin'  => 0,
						'reddit'    => 1,
						'pinterest' => 0,
						'tiktok'    => 0,
					),
				),
			),
			'not_arrays' => array(
				array(
					'options' => array(
						'clicutcl_attribution_settings' => 'garbage',
						'clicutcl_tracking_v2'          => 'garbage',
					),
				),
				array(
					'client_fallback'               => 1,
					'woocommerce_storefront_events' => 0,
					'destinations'                  => array(
						'meta'      => 0,
						'google'    => 0,
						'linkedin'  => 0,
						'reddit'    => 0,
						'pinterest' => 0,
						'tiktok'    => 0,
					),
				),
			),
		);
	}

	/**
	 * @dataProvider golden_cases
	 */
	public function test_admin_report_matches_golden_report( array $scenario, array $expected ): void {
		$this->seed( $scenario );

		$this->assertSame( $expected, self::without_codes( $this->admin( 'build_conflict_scan_report' ) ) );
	}

	/**
	 * @dataProvider settings_cases
	 */
	public function test_unified_settings_values_are_pinned( array $scenario, array $expected ): void {
		$this->seed( $scenario );

		$this->assertSame( $expected, self::scan_settings( $this->admin( 'get_unified_admin_settings' ) ) );
	}

	/**
	 * @dataProvider golden_cases
	 */
	public function test_service_legacy_report_is_the_admin_report_with_a_code_per_finding( array $scenario, array $expected ): void {
		$this->seed( $scenario );

		$report = Conflict_Scan::legacy_report();

		$this->assertSame( $this->admin( 'build_conflict_scan_report' ), $report );
		$this->assertSame( $expected, self::without_codes( $report ) );
		foreach ( $report['findings'] as $finding ) {
			$this->assertSame( 'code', array_key_first( $finding ) );
			$this->assertMatchesRegularExpression( Result::CODE_PATTERN, $finding['code'] );
			$this->assertArrayNotHasKey( '_context', $finding );
		}
	}

	/**
	 * Codes are literals, not derived from translated titles, so a locale cannot change them: every
	 * `'code' =>` in the service is a single-quoted string matching the code pattern.
	 */
	public function test_codes_do_not_depend_on_the_locale(): void {
		$source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/Services/class-conflict-scan.php' );

		preg_match_all( "/'code'\\s*=>\\s*([^,\\n]+),/", $source, $matches );

		$this->assertGreaterThanOrEqual( 15, count( $matches[1] ) );
		foreach ( $matches[1] as $value ) {
			$this->assertMatchesRegularExpression( "/^'[a-z0-9_]+(\\.[a-z0-9_]+)+'$/", trim( $value ) );
		}
	}

	/**
	 * @dataProvider settings_cases
	 */
	public function test_settings_view_matches_the_pinned_values( array $scenario, array $expected ): void {
		$this->seed( $scenario );

		$view = Conflict_Scan::settings_view();

		$this->assertSame(
			$expected,
			array(
				'client_fallback'               => $view['forms']['client_fallback'],
				'woocommerce_storefront_events' => $view['events']['woocommerce_storefront_events'],
				'destinations'                  => $view['events']['destinations'],
			)
		);
	}

	/**
	 * @dataProvider golden_cases
	 */
	public function test_build_returns_an_envelope_without_titles_details_or_actions( array $scenario, array $expected ): void {
		require_once __DIR__ . '/ServicesResultContractTest.php';
		$this->seed( $scenario );

		$envelope = Conflict_Scan::build( array(), 1797508800 )->to_array();
		$encoded  = (string) wp_json_encode( $envelope );

		ServicesResultContractTest::assertValidEnvelope( $envelope );
		$this->assertSame( 'clicktrail/conflict-scan.v1', $envelope['schema'] );
		$this->assertCount( count( $expected['findings'] ), $envelope['findings'] );
		$this->assertSame( count( $expected['findings'] ), $envelope['data']['total_findings'] );

		$legacy = array_column( Conflict_Scan::legacy_report()['findings'], 'severity', 'code' );
		$map    = array(
			'high'   => 'high',
			'medium' => 'medium',
			'warn'   => 'medium',
			'info'   => 'info',
		);
		foreach ( $envelope['findings'] as $finding ) {
			$this->assertSame( $map[ $legacy[ $finding['code'] ] ], $finding['severity'] );
			$this->assertSame( array( 'code', 'severity', 'basis', 'message', 'context' ), array_keys( $finding ) );
		}
		foreach ( $expected['findings'] as $legacy_finding ) {
			// Fixed messages may read like a static title; the free-text detail never travels.
			$this->assertStringNotContainsString( substr( (string) wp_json_encode( $legacy_finding['detail'] ), 1, -1 ), $encoded );
		}
		$this->assertStringNotContainsString( 'TITLE-MARKER', $encoded );
		$this->assertStringNotContainsString( 'CallRail', $encoded );
		$this->assertStringNotContainsString( 'admin.php', $encoded );
		$this->assertStringNotContainsString( '"actions"', $encoded );
	}

	public function test_form_finding_context_names_only_builder_and_form_id(): void {
		$cases = $this->golden_cases();
		$this->seed( $cases['form_without_fields'][0] );

		$findings = Conflict_Scan::build( array(), 1797508800 )->to_array()['findings'];
		$forms    = array_values( array_filter( $findings, static fn( $f ) => 'forms.no_attribution_fields' === $f['code'] ) );

		$this->assertCount( 1, $forms );
		$this->assertSame(
			array(
				'builder' => 'gravity',
				'form_id' => 7,
			),
			$forms[0]['context']
		);
		$this->assertSame( 'A Gravity Forms form has no ct_* attribution fields.', $forms[0]['message'] );
	}

	public function test_call_tracking_message_names_no_provider(): void {
		$cases = $this->golden_cases();
		$this->seed( $cases['call_tracking'][0] );

		$findings = Conflict_Scan::build( array(), 1797508800 )->to_array()['findings'];

		$this->assertSame( 'call_tracking.detected', $findings[0]['code'] );
		$this->assertSame( 'inference', $findings[0]['basis'] );
		$this->assertSame( array( 'count' => 1 ), $findings[0]['context'] );
		$this->assertStringNotContainsString( 'CallRail', $findings[0]['message'] );
	}
}
