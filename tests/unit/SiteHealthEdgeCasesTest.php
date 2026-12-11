<?php
/**
 * Edge cases of the spec 043 Site Health change found in QA: a partial deploy without the 040
 * services, the Info section field bound, the WP-CLI and cron runtimes of the access gate, a cookie
 * domain with markup, out-of-range queue numbers, and the no-side-effect rules of the delivery test.
 *
 * @package ClickTrail
 */

namespace {
	use CLICUTCL\Admin\SiteHealth;
	use CLICUTCL\Core\Storage\Option_Cache;
	use PHPUnit\Framework\TestCase;

	/**
	 * Class SiteHealthEdgeCasesTest
	 */
	final class SiteHealthEdgeCasesTest extends TestCase {

		private const STATUS        = 'CLICUTCL\\Services\\Status_Service';
		private const COMPATIBILITY = 'CLICUTCL\\Services\\Compatibility_Service';
		private const DELIVERY      = 'CLICUTCL\\Services\\Delivery_Health_Service';

		/**
		 * Legacy keys registered on a site without WooCommerce.
		 */
		private const LEGACY_KEYS = array(
			'clicutcl_cache_detect',
			'clicutcl_flyingpress_delay',
			'clicutcl_js_seen',
			'clicutcl_cookie_seen',
			'clicutcl_conversion_semantics',
		);

		protected function tearDown(): void {
			if ( class_exists( Option_Cache::class ) ) {
				Option_Cache::delete( 'clicutcl_attribution_settings' );
			}
			unset( $GLOBALS['clicktrail_test_home_url'], $GLOBALS['clicktrail_test_current_user_id'], $GLOBALS['clicktrail_test_doing_cron'] );
			$GLOBALS['clicktrail_test_current_user_can'] = false;
			$_COOKIE                                     = array();
		}

		/**
		 * Resolver seeding the three services the Info section reads.
		 *
		 * @return SiteHealth
		 */
		private static function info_health(): SiteHealth {
			return new SiteHealth(
				Site_Health_Test::resolver(
					array(
						self::STATUS        => Site_Health_Test::seed_result( 'clicktrail/status.v1', array( 'plugin_version' => '2.0.0' ) ),
						self::COMPATIBILITY => Site_Health_Test::seed_result( 'clicktrail/compatibility.v1', array( 'caching' => array() ) ),
						self::DELIVERY      => Site_Health_Test::seed_result( 'clicktrail/delivery-health.v1', array( 'enabled' => false ) ),
					)
				)
			);
		}

		// ----- Partial deploy (spec Edge Cases "040 classes missing", FR-001) -----

		/**
		 * Without `includes/Services/` the legacy tests still register and run, the cache test reads the
		 * detector, the five service-backed tests are not registered and the Info section is not added.
		 *
		 * @runInSeparateProcess
		 * @preserveGlobalState disabled
		 */
		public function test_without_the_services_only_the_legacy_tests_run(): void {
			$root = dirname( __DIR__, 2 );
			if ( ! defined( 'CLICUTCL_DIR' ) ) {
				define( 'CLICUTCL_DIR', $root . '/' );
			}
			foreach (
				array(
					'includes/Core/class-cookie-scope.php',
					'includes/Core/Storage/class-option-cache.php',
					'includes/settings/class-attribution-settings.php',
					'includes/integrations/class-optimizer-compat.php',
					'includes/admin/class-setup-detector.php',
					'includes/Intelligence/class-order-attribution-coverage.php',
					'includes/admin/class-sitehealth.php',
				) as $file
			) {
				require_once $root . '/' . $file;
			}
			if ( ! function_exists( 'esc_html' ) ) {
				function esc_html( $text ) {
					return htmlspecialchars( (string) $text, ENT_QUOTES );
				}
			}
			if ( ! function_exists( 'esc_html__' ) ) {
				function esc_html__( $text, $domain = 'default' ) {
					return htmlspecialchars( (string) $text, ENT_QUOTES );
				}
			}
			$this->assertFalse( class_exists( 'CLICUTCL\\Services\\Result', false ) );
			define( 'WP_ROCKET_VERSION', '3.0' );
			$GLOBALS['clicktrail_test_current_user_can'] = true;

			$health = new SiteHealth();
			$tests  = $health->add_tests( array() )['direct'];

			$this->assertSame( self::LEGACY_KEYS, array_keys( $tests ) );
			foreach ( $tests as $key => $test ) {
				$result = call_user_func( $test['test'] );
				$this->assertSame( $key, $result['test'], $key );
				$this->assertContains( $result['status'], array( 'good', 'recommended', 'critical' ), $key );
			}
			$this->assertStringContainsString( 'Detected: WP Rocket.', $health->test_cache_conflicts()['description'] );
			$this->assertSame( 'ClickTrail check could not run', $health->test_capture_evidence()['label'] );

			$info = array( 'wp-core' => array( 'label' => 'WordPress' ) );
			$this->assertSame( $info, $health->add_debug_information( $info ) );
		}

		/**
		 * A deploy with `Services\Result` but without two service classes registers only the tests whose
		 * service exists, and the Info section replaces the missing delivery service by one field.
		 *
		 * @runInSeparateProcess
		 * @preserveGlobalState disabled
		 */
		public function test_each_service_backed_test_needs_its_own_service_class(): void {
			$root = dirname( __DIR__, 2 );
			if ( ! defined( 'CLICUTCL_DIR' ) ) {
				define( 'CLICUTCL_DIR', $root . '/' );
			}
			foreach (
				array(
					'includes/Services/class-result.php',
					'includes/Services/class-access.php',
					'includes/Services/class-redactor.php',
					'includes/Services/class-tracking-health-service.php',
					'includes/Services/class-integrations-service.php',
					'includes/Services/class-consent-check-service.php',
					'includes/Services/class-compatibility-service.php',
					'includes/Services/class-status-service.php',
					'includes/Core/class-cookie-scope.php',
					'includes/Core/Storage/class-option-cache.php',
					'includes/settings/class-attribution-settings.php',
					'includes/integrations/class-optimizer-compat.php',
					'includes/admin/class-setup-detector.php',
					'includes/Intelligence/class-order-attribution-coverage.php',
					'includes/admin/class-sitehealth.php',
				) as $file
			) {
				require_once $root . '/' . $file;
			}
			$this->assertFalse( class_exists( 'CLICUTCL\\Services\\Form_Inspection_Service', false ) );
			$this->assertFalse( class_exists( 'CLICUTCL\\Services\\Delivery_Health_Service', false ) );
			$GLOBALS['clicktrail_test_current_user_can'] = true;
			$health = new SiteHealth(
				static function ( string $service_class ) {
					return new \CLICUTCL\Services\Result( 'clicktrail/test.v1', 1797508800 );
				}
			);

			$keys = array_keys( $health->add_tests( array() )['direct'] );

			$this->assertSame( array_merge( self::LEGACY_KEYS, array( 'clicutcl_capture_evidence', 'clicutcl_integration_evidence', 'clicutcl_consent_verification' ) ), $keys );
			$fields = $health->add_debug_information( array() )['clicktrail']['fields'];
			$this->assertArrayHasKey( 'delivery_unavailable', $fields );
			$this->assertArrayNotHasKey( 'delivery_enabled', $fields );
			$this->assertArrayHasKey( 'plugin_version', $fields );
		}

		// ----- Info section bound (FR-012) -----

		public function test_the_field_builder_refuses_a_31st_field(): void {
			require_once dirname( __DIR__ ) . '/helpers/site-health-doubles.php';
			$health    = new SiteHealth( Site_Health_Test::resolver( array() ) );
			$add_field = new \ReflectionMethod( SiteHealth::class, 'add_field' );
			$add_field->setAccessible( true );
			$fields = array();

			for ( $i = 0; $i < SiteHealth::MAX_DEBUG_FIELDS + 5; $i++ ) {
				$add_field->invokeArgs(
					$health,
					array(
						&$fields,
						'field_' . $i,
						array(
							'label' => 'L',
							'value' => (string) $i,
						),
					)
				);
			}

			$this->assertSame( 30, SiteHealth::MAX_DEBUG_FIELDS );
			$this->assertCount( SiteHealth::MAX_DEBUG_FIELDS, $fields );
			$this->assertArrayHasKey( 'field_29', $fields );
			$this->assertArrayNotHasKey( 'field_30', $fields );
			$this->assertSame( '0', $fields['field_0']['value'], 'Earlier fields are not replaced.' );
		}

		// ----- Access gate runtimes (FR-017, SEC-001) -----

		/**
		 * `wp site-health`-style WP-CLI run with no user: operator mode, so the section is added.
		 *
		 * @runInSeparateProcess
		 * @preserveGlobalState disabled
		 */
		public function test_wp_cli_without_a_user_gets_the_section(): void {
			require_once dirname( __DIR__ ) . '/helpers/site-health-doubles.php';
			define( 'WP_CLI', true );
			$GLOBALS['clicktrail_test_current_user_can'] = false;
			$GLOBALS['clicktrail_test_current_user_id']  = 0;

			$info = self::info_health()->add_debug_information( array() );

			$this->assertArrayHasKey( 'clicktrail', $info );
			$this->assertSame( '2.0.0', $info['clicktrail']['fields']['plugin_version']['value'] );
		}

		/**
		 * WP-CLI with `--user` lacking `manage_options`, and a WP-CLI cron run: no section, no service built.
		 *
		 * @runInSeparateProcess
		 * @preserveGlobalState disabled
		 */
		public function test_wp_cli_with_an_unprivileged_user_or_in_cron_gets_nothing(): void {
			require_once dirname( __DIR__ ) . '/helpers/site-health-doubles.php';
			define( 'WP_CLI', true );
			$GLOBALS['clicktrail_test_current_user_can'] = false;
			$info                                        = array( 'wp-core' => array( 'label' => 'WordPress' ) );

			$GLOBALS['clicktrail_test_current_user_id'] = 5;
			$health                                     = self::info_health();
			$this->assertSame( $info, $health->add_debug_information( $info ) );
			$this->assertSame( array(), Site_Health_Test::$calls );

			$GLOBALS['clicktrail_test_current_user_id'] = 0;
			$GLOBALS['clicktrail_test_doing_cron']      = true;
			$health                                     = self::info_health();
			$this->assertSame( $info, $health->add_debug_information( $info ) );
			$this->assertSame( array(), Site_Health_Test::$calls );
		}

		/**
		 * The direct tests run in the weekly cron check without a user (spec Edge Cases "Cron"): they do
		 * not depend on the access gate.
		 */
		public function test_service_backed_tests_run_without_a_user(): void {
			require_once dirname( __DIR__ ) . '/helpers/site-health-doubles.php';
			$GLOBALS['clicktrail_test_current_user_can'] = false;
			$GLOBALS['clicktrail_test_doing_cron']       = true;
			$health                                      = new SiteHealth(
				Site_Health_Test::resolver(
					array( self::DELIVERY => Site_Health_Test::seed_result( 'clicktrail/delivery-health.v1', array( 'enabled' => false ) ) )
				)
			);

			$this->assertSame( array( 'good', 'Server-side delivery is off' ), array( $health->test_delivery_backlog()['status'], $health->test_delivery_backlog()['label'] ) );
		}

		// ----- Escaping of the cookie scope line (FR-022) -----

		/**
		 * A home URL host with markup (a `home_url` filter, a mapped domain) resolves to a custom cookie
		 * domain that is printed in the description; it must be escaped where it is interpolated.
		 */
		public function test_cookie_domain_with_markup_is_escaped(): void {
			require_once dirname( __DIR__ ) . '/helpers/site-health-doubles.php';
			$GLOBALS['clicktrail_test_home_url'] = 'https://www.a<svg onload=alert(1)>.example.com';
			Option_Cache::set(
				'clicutcl_attribution_settings',
				array(
					'cookie_scope'         => 'custom',
					'cookie_custom_domain' => 'a<svg onload=alert(1)>.example.com',
				)
			);
			$_COOKIE['attribution'] = 'utm_source=test';

			$description = ( new SiteHealth() )->test_cookie_seen()['description'];

			$this->assertStringNotContainsString( '<svg', $description );
			$this->assertStringContainsString( 'Cookie scope: custom (a&lt;svg onload=alert(1)&gt;.example.com).', $description );
		}

		// ----- Out-of-range numbers (huge limits, negative values) -----

		public function test_queue_numbers_out_of_range_never_print_a_negative_or_a_marker(): void {
			require_once dirname( __DIR__ ) . '/helpers/site-health-doubles.php';
			$health = new SiteHealth(
				Site_Health_Test::resolver(
					array(
						self::DELIVERY => Site_Health_Test::seed_result(
							'clicktrail/delivery-health.v1',
							array(
								'enabled' => true,
								'queue'   => array(
									'ready'           => true,
									'pending'         => -7,
									'due_now'         => '12<b>',
									'failed'          => array( 'x' ),
									'overdue_seconds' => -300,
								),
							)
						),
					)
				)
			);

			$result = $health->test_delivery_backlog();

			$this->assertSame( 'good', $result['status'] );
			$this->assertStringNotContainsString( '-', $result['description'] );
			$this->assertStringNotContainsString( '<b>', $result['description'] );
			$this->assertStringContainsString( 'The oldest due delivery has waited 0 seconds.', $result['description'] );
		}

		public function test_huge_order_window_counts_are_printed_as_numbers(): void {
			require_once dirname( __DIR__ ) . '/helpers/site-health-doubles.php';
			$health = new SiteHealth(
				Site_Health_Test::resolver(
					array(
						'CLICUTCL\\Services\\Tracking_Health_Service' => Site_Health_Test::seed_result(
							'clicktrail/tracking-health.v1',
							array(
								'storage_ready'              => true,
								'conversions_seen'           => true,
								'attributed_conversion_seen' => false,
								'order_coverage'             => array(
									'available' => true,
									'windows'   => array(
										array(
											'days'       => 7,
											'attributed' => 2000000,
											'eligible'   => 3000000,
										),
									),
								),
							)
						),
					)
				)
			);

			$result = $health->test_capture_evidence();

			$this->assertSame( array( 'good', 'Recent WooCommerce orders carry campaign data' ), array( $result['status'], $result['label'] ) );
			$this->assertStringContainsString( '2,000,000 of 3,000,000 eligible WooCommerce orders', $result['description'] );
		}

		// ----- No side effects (FR-008, SEC-007; multisite: no blog switch) -----

		public function test_source_triggers_no_queue_run_requeue_hook_or_blog_switch(): void {
			$source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/admin/class-sitehealth.php' );

			foreach ( array( 'Queue::', 'Dispatcher', 'requeue(', 'process_queue', 'do_action(', 'wp_schedule', 'spawn_cron', 'switch_to_blog', 'wp_die(', 'wp_send_json_error' ) as $needle ) {
				$count = substr_count( $source, $needle );
				if ( 'wp_send_json_error' === $needle ) {
					$this->assertSame( 1, $count, 'Only ajax_ping() answers with JSON.' );
					continue;
				}
				$this->assertSame( 0, $count, $needle );
			}
		}
	}
}
