<?php
/**
 * The ClickTrail section of Tools > Site Health > Info (spec 043, User Story 2).
 *
 * Shape, bounds, privacy flags and the failure path use seeded `Services\Result` objects passed through
 * the `SiteHealth` resolver seam. The redaction and read-only cases run the real services on the marker
 * site of spec 040 (`tests/helpers/services-doubles.php`) in a separate process, as do the hook
 * registration and translation cases, which need `CLICUTCL\Admin` namespace doubles.
 *
 * Every test here fails on the base: `add_debug_information()` does not exist there and `register()`
 * adds no `debug_information` filter.
 *
 * @package ClickTrail
 */

namespace {
	use CLICUTCL\Admin\SiteHealth;
	use PHPUnit\Framework\TestCase;

	/**
	 * Class SiteHealthDebugInformationTest
	 */
	final class SiteHealthDebugInformationTest extends TestCase {

		private const STATUS        = 'CLICUTCL\\Services\\Status_Service';
		private const COMPATIBILITY = 'CLICUTCL\\Services\\Compatibility_Service';
		private const DELIVERY      = 'CLICUTCL\\Services\\Delivery_Health_Service';

		/**
		 * Field keys in order (plan.md "Debug information section").
		 */
		private const FIELDS = array(
			'plugin_version',
			'db_version',
			'tables',
			'feature_flags',
			'module_client_fallback',
			'module_consent_mode',
			'module_cross_domain',
			'module_whatsapp',
			'module_gtm_mode',
			'surfaces_failed',
			'abilities_api',
			'caching',
			'flyingpress',
			'call_tracking',
			'woocommerce',
			'action_scheduler',
			'object_cache',
			'delivery_enabled',
			'delivery_adapter',
			'delivery_endpoint_host',
			'delivery_queue',
			'delivery_overdue_seconds',
			'delivery_scheduler',
			'delivery_last_error_code',
			'delivery_last_error_at',
			'delivery_last_error',
		);

		private const PRIVATE_FIELDS = array( 'delivery_endpoint_host', 'delivery_last_error' );

		protected function setUp(): void {
			require_once dirname( __DIR__ ) . '/helpers/site-health-doubles.php';
			$GLOBALS['clicktrail_test_current_user_can'] = true;
		}

		protected function tearDown(): void {
			$GLOBALS['clicktrail_test_current_user_can'] = false;
		}

		private static function status_data( array $overrides = array() ): array {
			return array_merge(
				array(
					'plugin_version' => '2.0.0',
					'db'             => array(
						'version'          => 6,
						'expected_version' => 6,
						'tables'           => array(
							'events'        => true,
							'queue'         => false,
							'touch_events'  => true,
							'whatsapp_refs' => null,
						),
					),
					'feature_flags'  => array(
						'destinations'   => true,
						'lifecycle'      => false,
						'external_forms' => true,
					),
					'modules'        => array(
						'client_fallback'      => true,
						'whatsapp'             => false,
						'cross_domain'         => false,
						'consent_mode'         => true,
						'server_side_delivery' => true,
						'gtm_mode'             => 'sgtm',
					),
					'site'           => array(
						'multisite'   => false,
						'environment' => 'production',
					),
					'surfaces'       => array( 'failed' => array( 'CLICUTCL\\CLI\\Commands' ) ),
				),
				$overrides
			);
		}

		private static function compatibility_data( array $overrides = array() ): array {
			return array_merge(
				array(
					'wordpress'        => array(
						'version' => '6.8',
						'minimum' => '6.5',
					),
					'php'              => array(
						'version' => '8.3.6',
						'minimum' => '8.1',
					),
					'abilities_api'    => array( 'available' => false ),
					'wp_cli'           => array( 'runtime' => false ),
					'caching'          => array( 'WP Rocket', 'Cloudflare' ),
					'optimizer'        => array(
						'flyingpress'               => false,
						'flyingpress_delay_warning' => false,
					),
					'call_tracking'    => array(),
					'woocommerce'      => array(
						'active' => true,
						'hpos'   => null,
					),
					'action_scheduler' => false,
					'object_cache'     => true,
					'multisite'        => false,
				),
				$overrides
			);
		}

		private static function delivery_data( array $overrides = array() ): array {
			return array_merge(
				array(
					'enabled'       => true,
					'adapter'       => 'generic',
					'endpoint_host' => 'collect.example.test',
					'queue'         => array(
						'ready'                => true,
						'pending'              => 3,
						'failed'               => 1,
						'due_now'              => 2,
						'max_attempts_seen'    => 4,
						'max_attempts_allowed' => 5,
						'oldest_next_attempt'  => '2026-12-17T11:50:00Z',
						'overdue_seconds'      => null,
					),
					'scheduler'     => array(
						'cron_scheduled'   => true,
						'action_scheduler' => false,
					),
					'last_error'    => array(
						'code'    => 'http_401',
						'message' => 'HTTP 401 from [redacted] for [redacted]',
						'at'      => '2026-12-17T11:55:00Z',
					),
					'recent'        => array(
						'dispatches'      => 2,
						'failure_buckets' => 1,
					),
				),
				$overrides
			);
		}

		/**
		 * A SiteHealth whose three services return seeded results.
		 *
		 * @param array<string,mixed> $replace Service class => Result or Throwable, replacing the default seed.
		 * @return SiteHealth
		 */
		private static function health( array $replace = array() ): SiteHealth {
			return new SiteHealth(
				Site_Health_Test::resolver(
					array_merge(
						array(
							self::STATUS        => Site_Health_Test::seed_result( 'clicktrail/status.v1', self::status_data() ),
							self::COMPATIBILITY => Site_Health_Test::seed_result( 'clicktrail/compatibility.v1', self::compatibility_data() ),
							self::DELIVERY      => Site_Health_Test::seed_result( 'clicktrail/delivery-health.v1', self::delivery_data() ),
						),
						$replace
					)
				)
			);
		}

		/**
		 * @param SiteHealth $health Instance.
		 * @return array<string,mixed>
		 */
		private static function section( SiteHealth $health ): array {
			$info = $health->add_debug_information( array() );
			return $info['clicktrail'];
		}

		// ----- T020: registration and gate -----

		/**
		 * @runInSeparateProcess
		 * @preserveGlobalState disabled
		 */
		public function test_register_attaches_to_debug_information_next_to_the_existing_hooks(): void {
			require_once dirname( __DIR__ ) . '/helpers/site-health-doubles.php';
			require_once dirname( __DIR__ ) . '/helpers/site-health-admin-namespace.php';
			$GLOBALS['clicktrail_test_site_health_hooks'] = array();
			$health = new SiteHealth();

			$health->register();

			$this->assertSame(
				array(
					array( 'add_filter', 'site_status_tests', array( $health, 'add_tests' ), 10 ),
					array( 'add_filter', 'debug_information', array( $health, 'add_debug_information' ), 10 ),
					array( 'add_action', 'admin_init', array( $health, 'maybe_schedule_status_update' ), 10 ),
					array( 'add_action', 'wp_ajax_clicutcl_sitehealth_ping', array( $health, 'ajax_ping' ), 10 ),
				),
				$GLOBALS['clicktrail_test_site_health_hooks']
			);
		}

		public function test_administrator_gets_the_section_and_every_other_section_is_untouched(): void {
			$info = array(
				'wp-core'   => array(
					'label'  => 'WordPress',
					'fields' => array( 'version' => array( 'label' => 'Version', 'value' => '6.8' ) ),
				),
				'wp-server' => array( 'label' => 'Server' ),
			);

			$out = self::health()->add_debug_information( $info );

			$this->assertArrayHasKey( 'clicktrail', $out );
			unset( $out['clicktrail'] );
			$this->assertSame( $info, $out );
		}

		public function test_user_without_manage_options_gets_info_unchanged_and_no_service_is_built(): void {
			$GLOBALS['clicktrail_test_current_user_can'] = false;
			$info                                        = array( 'wp-core' => array( 'label' => 'WordPress' ) );
			$health                                      = new SiteHealth( Site_Health_Test::resolver( array() ) );

			$this->assertSame( $info, $health->add_debug_information( $info ) );
			$this->assertSame( array(), Site_Health_Test::$calls );
		}

		public function test_non_array_input_is_returned_as_is(): void {
			$health = new SiteHealth( Site_Health_Test::resolver( array() ) );

			$this->assertSame( 'not an array', $health->add_debug_information( 'not an array' ) );
			$this->assertNull( $health->add_debug_information( null ) );
			$this->assertSame( array(), Site_Health_Test::$calls );
		}

		// ----- T021: shape and bounds -----

		public function test_section_shape_and_field_order(): void {
			$section = self::section( self::health() );

			$this->assertSame( 'ClickTrail', $section['label'] );
			$this->assertIsString( $section['description'] );
			$this->assertFalse( $section['show_count'] );
			$this->assertFalse( $section['private'] );
			$this->assertSame( self::FIELDS, array_keys( $section['fields'] ) );
			$this->assertLessThanOrEqual( SiteHealth::MAX_DEBUG_FIELDS, count( $section['fields'] ) );

			foreach ( $section['fields'] as $key => $field ) {
				$this->assertIsString( $field['label'], $key );
				$this->assertIsString( $field['debug'], $key );
				$this->assertNotSame( '', $field['debug'], $key );
				$this->assertIsBool( $field['private'], $key );
				$this->assertSame( in_array( $key, self::PRIVATE_FIELDS, true ), $field['private'], $key . ': private flag' );
				if ( is_array( $field['value'] ) ) {
					foreach ( $field['value'] as $sub_key => $sub_value ) {
						$this->assertIsString( $sub_key, $key );
						$this->assertIsString( $sub_value, $key );
					}
				} elseif ( ! is_int( $field['value'] ) ) {
					$this->assertIsString( $field['value'], $key );
					$this->assertNotSame( '', $field['value'], $key );
				}
			}
		}

		public function test_values_render_the_envelope_fields(): void {
			$fields = self::section( self::health() )['fields'];

			$this->assertSame( '2.0.0', $fields['plugin_version']['value'] );
			$this->assertSame( '6 (expected 6)', $fields['db_version']['debug'] );
			$this->assertSame(
				array(
					'events'        => 'ready',
					'queue'         => 'not ready',
					'touch_events'  => 'ready',
					'whatsapp_refs' => 'not checked',
				),
				$fields['tables']['value']
			);
			$this->assertSame( 'events=ready, queue=not_ready, touch_events=ready, whatsapp_refs=not_checked', $fields['tables']['debug'] );
			$this->assertSame( 'destinations, external_forms', $fields['feature_flags']['debug'] );
			$this->assertSame( array( 'Yes', 'true' ), array( $fields['module_client_fallback']['value'], $fields['module_client_fallback']['debug'] ) );
			$this->assertSame( array( 'No', 'false' ), array( $fields['module_whatsapp']['value'], $fields['module_whatsapp']['debug'] ) );
			$this->assertSame( 'sgtm', $fields['module_gtm_mode']['debug'] );
			$this->assertSame( 1, $fields['surfaces_failed']['value'] );
			$this->assertSame( array( 'not available', 'false' ), array( $fields['abilities_api']['value'], $fields['abilities_api']['debug'] ) );
			$this->assertSame( 'WP Rocket, Cloudflare', $fields['caching']['value'] );
			$this->assertSame( array( 'none', 'none' ), array( $fields['call_tracking']['value'], $fields['call_tracking']['debug'] ) );
			$this->assertSame( array( 'active, HPOS unknown', 'active, hpos=unknown' ), array( $fields['woocommerce']['value'], $fields['woocommerce']['debug'] ) );
			$this->assertSame( 'collect.example.test', $fields['delivery_endpoint_host']['value'] );
			$this->assertSame(
				array(
					'ready'   => 'Yes',
					'pending' => '3',
					'due_now' => '2',
					'failed'  => '1',
				),
				$fields['delivery_queue']['value']
			);
			$this->assertSame( 'ready=true, pending=3, due_now=2, failed=1', $fields['delivery_queue']['debug'] );
			$this->assertSame( array( 'none', 'none' ), array( $fields['delivery_overdue_seconds']['value'], $fields['delivery_overdue_seconds']['debug'] ) );
			$this->assertSame( 'cron', $fields['delivery_scheduler']['debug'] );
			$this->assertSame( 'http_401', $fields['delivery_last_error_code']['value'] );
			$this->assertSame( '2026-12-17T11:55:00Z', $fields['delivery_last_error_at']['debug'] );
			$this->assertSame( 'HTTP 401 from [redacted] for [redacted]', $fields['delivery_last_error']['value'] );
		}

		public function test_delivery_without_error_and_with_an_overdue_queue(): void {
			$fields = self::section(
				self::health(
					array(
						self::DELIVERY => Site_Health_Test::seed_result(
							'clicktrail/delivery-health.v1',
							self::delivery_data(
								array(
									'enabled'       => false,
									'endpoint_host' => '',
									'adapter'       => '',
									'queue'         => array(
										'ready'           => false,
										'pending'         => 0,
										'failed'          => 0,
										'due_now'         => 4,
										'overdue_seconds' => 900,
									),
									'scheduler'     => array(
										'cron_scheduled'   => true,
										'action_scheduler' => true,
									),
									'last_error'    => null,
								)
							)
						),
					)
				)
			)['fields'];

			$this->assertSame( array( 900, '900' ), array( $fields['delivery_overdue_seconds']['value'], $fields['delivery_overdue_seconds']['debug'] ) );
			$this->assertSame( array( 'cron, action scheduler', 'cron, action_scheduler' ), array( $fields['delivery_scheduler']['value'], $fields['delivery_scheduler']['debug'] ) );
			foreach ( array( 'delivery_adapter', 'delivery_endpoint_host', 'delivery_last_error_code', 'delivery_last_error_at', 'delivery_last_error' ) as $key ) {
				$this->assertSame( array( 'none', 'none' ), array( $fields[ $key ]['value'], $fields[ $key ]['debug'] ), $key );
			}
		}

		public function test_long_values_and_many_flags_stay_inside_the_bounds(): void {
			$flags = array();
			for ( $i = 0; $i < 40; $i++ ) {
				$flags[ 'flag_' . $i ] = true;
			}
			$long   = str_repeat( 'word ', 60 );
			$labels = array();
			for ( $i = 0; $i < 20; $i++ ) {
				$labels[] = 'Layer ' . $i;
			}
			$health = self::health(
				array(
					self::STATUS        => Site_Health_Test::seed_result(
						'clicktrail/status.v1',
						self::status_data(
							array(
								'plugin_version' => $long,
								'feature_flags'  => $flags,
							)
						)
					),
					self::COMPATIBILITY => Site_Health_Test::seed_result( 'clicktrail/compatibility.v1', self::compatibility_data( array( 'caching' => $labels ) ) ),
					self::DELIVERY      => Site_Health_Test::seed_result( 'clicktrail/delivery-health.v1', self::delivery_data( array( 'endpoint_host' => $long ) ) ),
				)
			);

			$fields = self::section( $health )['fields'];

			$this->assertLessThanOrEqual( SiteHealth::MAX_DEBUG_FIELDS, count( $fields ) );
			foreach ( $fields as $key => $field ) {
				foreach ( (array) $field['value'] as $value ) {
					$this->assertLessThanOrEqual( 200, mb_strlen( (string) $value ), $key );
				}
				$this->assertLessThanOrEqual( 200, mb_strlen( $field['debug'] ), $key );
			}
			$this->assertSame( 10, substr_count( $fields['feature_flags']['debug'], 'flag_' ) );
			$this->assertStringEndsWith( '(+30 more)', $fields['feature_flags']['debug'] );
			$this->assertStringContainsString( 'and 30 more', $fields['feature_flags']['value'] );
			$this->assertSame( 10, substr_count( $fields['caching']['value'], 'Layer ' ) );
			$this->assertStringContainsString( 'and 10 more', $fields['caching']['value'] );
		}

		/**
		 * Spec FR-016: a translated site gives a different `value` and the same `debug`.
		 *
		 * @runInSeparateProcess
		 * @preserveGlobalState disabled
		 */
		public function test_debug_values_do_not_depend_on_the_locale(): void {
			require_once dirname( __DIR__ ) . '/helpers/site-health-doubles.php';
			require_once dirname( __DIR__ ) . '/helpers/site-health-admin-namespace.php';
			$GLOBALS['clicktrail_test_current_user_can'] = true;

			$english = self::section( self::health() );
			$GLOBALS['clicktrail_test_site_health_locale'] = 'xx ';
			$other   = self::section( self::health() );

			$this->assertNotSame( $english['fields']['module_client_fallback']['value'], $other['fields']['module_client_fallback']['value'] );
			$this->assertSame( array_column( $english['fields'], 'debug' ), array_column( $other['fields'], 'debug' ) );
		}

		// ----- T022: redaction with the real services -----

		/**
		 * The marker site of spec 040 US2 plus the markers of spec 043 US2 scenario 2.
		 */
		private static function seed_marker_site(): void {
			require_once dirname( __DIR__ ) . '/helpers/services-doubles.php';
			require_once dirname( __DIR__ ) . '/helpers/site-health-doubles.php';
			$wpdb = Services_Test::seed_site(
				array(
					'clicutcl_server_side' => array(
						'enabled'      => 1,
						'endpoint_url' => 'https://collect.example.test/path?key=SECRET-MARKER-3',
						'adapter'      => 'generic',
						'timeout'      => 5,
					),
					'clicutcl_tracking_v2' => array(
						'external_forms' => array(
							'providers' => array(
								'calendly' => array(
									'enabled' => 1,
									'secret'  => 'SECRET-MARKER-1',
								),
							),
						),
						'lifecycle'      => array(
							'crm_ingestion' => array(
								'enabled' => 1,
								'token'   => 'SECRET-MARKER-2',
							),
						),
					),
				)
			);
			$GLOBALS['clicktrail_test_transients']['clicutcl_last_error'] = array(
				'code'    => 'http_401',
				'message' => 'HTTP 401 from https://collect.example.test/g/collect?api_secret=SECRET-MARKER-4 for jane@example.test',
				'time'    => Services_Test::NOW - 300,
			);
			$wpdb->touch_rows = array(
				Services_Test::touch_row(
					1,
					array(
						'touch_source'   => 'SOURCE-MARKER',
						'touch_medium'   => 'MEDIUM-MARKER',
						'touch_campaign' => 'CAMPAIGN-MARKER',
						'landing_path'   => '/LANDING-MARKER/',
					)
				),
			);
			$GLOBALS['clicktrail_test_current_user_can'] = true;
		}

		/**
		 * @runInSeparateProcess
		 * @preserveGlobalState disabled
		 */
		public function test_real_services_put_no_secret_identifier_or_attribution_value_in_the_section(): void {
			self::seed_marker_site();

			$section = self::section( new SiteHealth() );
			$json    = (string) wp_json_encode( $section, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );

			$this->assertSame( self::FIELDS, array_keys( $section['fields'] ), 'Every service built.' );
			foreach ( array( 'SECRET-MARKER', 'MARKER', '/path', '/g/collect', '?', '@', 'jane', 'https://', '203.0.113.5', '/home/site' ) as $needle ) {
				$this->assertStringNotContainsString( $needle, $json, $needle );
			}
			$this->assertSame( 2, substr_count( $json, 'collect.example.test' ), 'The host appears only as value and debug of the endpoint host field.' );
			$this->assertSame( 'collect.example.test', $section['fields']['delivery_endpoint_host']['value'] );
			$this->assertTrue( $section['fields']['delivery_endpoint_host']['private'] );
			$this->assertTrue( $section['fields']['delivery_last_error']['private'] );
			foreach ( $section['fields'] as $key => $field ) {
				if ( 'delivery_endpoint_host' !== $key ) {
					$this->assertStringNotContainsString( 'collect.example.test', (string) wp_json_encode( $field ), $key );
				}
			}

			$report = Site_Health_Test::copied_report( $section );
			$this->assertStringNotContainsString( 'collect.example.test', $report );
			$this->assertStringNotContainsString( $section['fields']['delivery_last_error']['value'], $report );
			$this->assertStringNotContainsString( 'HTTP 401', $report );
			$this->assertStringContainsString( 'delivery_last_error_code: http_401', $report );
		}

		// ----- T023: failure and read-only -----

		public function test_a_failing_service_is_replaced_by_one_unavailable_field(): void {
			$fields = self::section( self::health( array( self::DELIVERY => new \RuntimeException( 'queue failed in /home/site/x.php' ) ) ) )['fields'];

			$this->assertSame( array_merge( array_slice( self::FIELDS, 0, 17 ), array( 'delivery_unavailable' ) ), array_keys( $fields ) );
			$this->assertSame( array( 'unavailable', 'unavailable' ), array( $fields['delivery_unavailable']['value'], $fields['delivery_unavailable']['debug'] ) );
			$this->assertStringNotContainsString( 'home', (string) wp_json_encode( $fields ) );

			$fields = self::section(
				self::health(
					array(
						self::STATUS        => new \RuntimeException( 'x' ),
						self::COMPATIBILITY => new \RuntimeException( 'x' ),
					)
				)
			)['fields'];
			$this->assertSame( array_merge( array( 'status_unavailable', 'compatibility_unavailable' ), array_slice( self::FIELDS, 17 ) ), array_keys( $fields ) );
		}

		public function test_section_reads_exactly_the_three_services(): void {
			$health = self::health();

			$fields = self::section( $health )['fields'];

			$this->assertSame( self::FIELDS, array_keys( $fields ), 'No service fell back to unavailable.' );
			$calls = Site_Health_Test::$calls;
			ksort( $calls );
			$this->assertSame(
				array(
					self::COMPATIBILITY => 1,
					self::DELIVERY      => 1,
					self::STATUS        => 1,
				),
				$calls
			);
		}

		/**
		 * @runInSeparateProcess
		 * @preserveGlobalState disabled
		 */
		public function test_real_services_write_only_the_reader_markers_and_send_nothing(): void {
			self::seed_marker_site();
			$GLOBALS['clicktrail_test_options']['clicutcl_queue_table_checked_at'] = 0;
			$before = Services_Test::snapshot();

			self::section( new SiteHealth() );

			$writes = Services_Test::writes( $before );
			$this->assertSame( array(), array_diff( $writes['options'], array( 'clicutcl_queue_table_checked_at', 'clicutcl_queue_table_ready' ) ), 'option writes' );
			$this->assertSame( array(), array_diff( $writes['transients'], array( 'clicutcl_order_attribution_coverage' ) ), 'transient writes' );
			$this->assertSame( array(), $GLOBALS['ct_services_remote_calls'] );
			foreach ( $GLOBALS['wpdb']->log as $entry ) {
				$this->assertContains( $entry[0], array( 'get_results', 'get_var', 'get_col', 'get_row' ), $entry[1] );
			}
		}
	}
}
