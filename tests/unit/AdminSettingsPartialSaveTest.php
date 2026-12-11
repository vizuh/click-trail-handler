<?php
/**
 * Unified admin settings save with a partial payload: a field the client leaves out keeps its stored
 * value in every option the save writes, and a field it sends (false, 0 and '' included) is saved as
 * before. A full payload, which is what the settings screen posts, saves exactly as before.
 *
 * @package ClickTrail
 */

declare(strict_types=1);

namespace {
	use PHPUnit\Framework\TestCase;

	/**
	 * Separate processes, like AdminSettingsSaveTest: the real Dispatcher and Settings classes are
	 * needed, and the multisite doubles declared in setUp() must not reach the shared process.
	 *
	 * @runTestsInSeparateProcesses
	 * @preserveGlobalState disabled
	 */
	final class AdminSettingsPartialSaveTest extends TestCase {
		protected function setUp(): void {
			// Declared before the shared stubs, which would otherwise pin is_multisite() to false.
			if ( ! function_exists( 'is_multisite' ) ) {
				function is_multisite() {
					return ! empty( $GLOBALS['clicktrail_test_is_multisite'] );
				}
			}
			if ( ! function_exists( 'get_site_option' ) ) {
				function get_site_option( $option, $default = false ) {
					return $GLOBALS['clicktrail_test_site_options'][ $option ] ?? $default;
				}
			}
			require_once __DIR__ . '/AdminSettingsSaveStubs.php';

			$GLOBALS['clicktrail_test_current_user_can']    = true;
			$GLOBALS['clicktrail_test_nonce_ok']            = true;
			$GLOBALS['clicktrail_test_real_unslash']        = true;
			$GLOBALS['clicktrail_test_is_multisite']        = false;
			$GLOBALS['clicktrail_test_site_options']        = array();
			$GLOBALS['clicktrail_test_options']             = array();
			$GLOBALS['clicktrail_test_update_option_calls'] = array();
			$_POST                                          = array();
			// The response rebuilds the settings view, which probes the queue table: report it missing.
			$GLOBALS['wpdb'] = new class() {
				public $prefix = 'wp_';

				public function prepare( $query, ...$args ) {
					return $query;
				}

				public function get_var( $query ) {
					return null;
				}
			};
		}

		protected function tearDown(): void {
			unset(
				$GLOBALS['clicktrail_test_current_user_can'],
				$GLOBALS['clicktrail_test_nonce_ok'],
				$GLOBALS['clicktrail_test_real_unslash'],
				$GLOBALS['clicktrail_test_is_multisite'],
				$GLOBALS['clicktrail_test_site_options'],
				$GLOBALS['clicktrail_test_options'],
				$GLOBALS['clicktrail_test_update_option_calls'],
				$GLOBALS['wpdb']
			);
			$_POST = array();
		}

		public function test_a_partial_payload_changes_only_the_fields_it_sends(): void {
			$this->store_settings();
			$this->post_settings(
				array(
					'capture'  => array( 'retention_days' => 30 ),
					'forms'    => array(
						'whatsapp'  => array( 'enabled' => false ),
						'providers' => array( 'hubspot' => array( 'enabled' => 0 ) ),
					),
					'events'   => array(
						'gtm_container_id' => '',
						'destinations'     => array( 'meta' => 0 ),
					),
					'delivery' => array(
						'privacy'  => array( 'mode' => 'relaxed' ),
						'server'   => array( 'timeout' => 9 ),
						'advanced' => array( 'rate_limit_window' => 30 ),
					),
				)
			);

			$this->assertTrue( $this->call_handler()->ok );

			$attribution                    = self::stored_attribution();
			$attribution['cookie_days']     = 30;
			$attribution['enable_whatsapp'] = 0;
			$this->assertSame( $attribution, $this->option( 'clicutcl_attribution_settings' ) );

			$consent         = self::stored_consent();
			$consent['mode'] = 'relaxed';
			$this->assertSame( self::consent_fields( $consent ), $this->option( 'clicutcl_consent_mode' ) );

			$gtm                 = self::stored_gtm();
			$gtm['container_id'] = '';
			$this->assertSame( $gtm, $this->option( 'clicutcl_gtm' ) );

			$server            = self::stored_server();
			$server['timeout'] = 9;
			$this->assertSame( $server, $this->option( 'clicutcl_server_side' ) );

			$tracking = self::stored_tracking();
			$tracking['external_forms']['providers']['hubspot']['enabled'] = 0;
			$tracking['destinations']['meta']['enabled']                   = 0;
			$tracking['security']['rate_limit_window']                     = 30;
			$this->assertSame( $tracking, $this->option( 'clicutcl_tracking_v2' ) );
		}

		public function test_an_empty_payload_keeps_every_stored_setting(): void {
			$this->store_settings();
			$this->post_settings( array() );

			$this->assertTrue( $this->call_handler()->ok );

			$this->assertSame( self::stored_attribution(), $this->option( 'clicutcl_attribution_settings' ) );
			$this->assertSame( self::consent_fields( self::stored_consent() ), $this->option( 'clicutcl_consent_mode' ) );
			$this->assertSame( self::stored_gtm(), $this->option( 'clicutcl_gtm' ) );
			$this->assertSame( self::stored_server(), $this->option( 'clicutcl_server_side' ) );
			$this->assertSame( self::stored_tracking(), $this->option( 'clicutcl_tracking_v2' ) );
		}

		public function test_a_full_payload_saves_every_field_as_before(): void {
			$this->store_settings();
			$this->post_settings( self::full_payload() );

			$this->assertTrue( $this->call_handler()->ok );

			$attribution = array_merge(
				self::stored_attribution(),
				array(
					'enable_attribution'          => 0,
					'cookie_days'                 => 120,
					'cookie_scope'                => 'host',
					'cookie_custom_domain'        => '',
					'attribution_cookie_reissue'  => 0,
					'purchase_trigger'            => 'thankyou',
					'thank_you_lead'              => 'fallback',
					'ga4_measurement_id'          => '',
					'enable_js_injection'         => 0,
					'inject_overwrite'            => 0,
					'inject_mutation_observer'    => 0,
					'inject_observer_target'      => 'body',
					'enable_link_decoration'      => 0,
					'link_allowed_domains'        => 'a.example.com,b.example.com',
					'embed_allowed_domains'       => '',
					'link_skip_signed'            => 0,
					'enable_cross_domain_token'   => 0,
					'enable_whatsapp'             => 0,
					'whatsapp_append_attribution' => 0,
				)
			);
			$this->assertSame( $attribution, $this->option( 'clicutcl_attribution_settings' ) );

			// The harness's sanitize_option() returns its input: this is what the consent sanitiser receives.
			$this->assertSame(
				array(
					'enabled'        => 0,
					'mode'           => 'strict',
					'regions'        => "EEA\nUS-CA",
					'cmp_source'     => 'auto',
					'cmp_timeout_ms' => 1500,
				),
				$this->option( 'clicutcl_consent_mode' )
			);

			$this->assertSame(
				array(
					'container_id'           => 'GTM-XYZ789',
					'mode'                   => 'standard',
					'tagging_server_url'     => '',
					'first_party_script'     => 0,
					'custom_loader_enabled'  => 0,
					'custom_loader_url'      => '',
					'woo_enhanced_datalayer' => 0,
					'woo_include_user_data'  => 0,
				),
				$this->option( 'clicutcl_gtm' )
			);

			$this->assertSame(
				array(
					'enabled'                  => 0,
					'endpoint_url'             => '',
					'adapter'                  => 'generic',
					'timeout'                  => 3,
					'use_network'              => 0,
					'remote_failure_telemetry' => 0,
				),
				$this->option( 'clicutcl_server_side' )
			);

			$tracking = self::stored_tracking();
			foreach ( array_keys( $tracking['feature_flags'] ) as $flag ) {
				$tracking['feature_flags'][ $flag ] = 0;
			}
			// No admin field sends abilities_enabled yet (spec 041; the toggle ships in 048): the stored value stays.
			$tracking['feature_flags']['abilities_enabled'] = 1;
			foreach ( array_keys( $tracking['destinations'] ) as $destination ) {
				$tracking['destinations'][ $destination ]['enabled'] = 'google' === $destination ? 1 : 0;
			}
			// A masked or empty secret keeps the stored one; a new value replaces it.
			$tracking['external_forms']['providers']['calendly']['enabled'] = 0;
			$tracking['external_forms']['providers']['hubspot']             = array(
				'enabled' => 1,
				'secret'  => 'new-hub-secret',
			);
			$tracking['external_forms']['providers']['typeform']['enabled'] = 0;
			$tracking['lifecycle']['crm_ingestion']['enabled']             = 0;
			// Zero is a sent value: the sanitiser clamps it to each minimum.
			$tracking['security']    = array(
				'token_ttl_seconds'       => 60,
				'token_nonce_limit'       => 0,
				'webhook_replay_window'   => 60,
				'rate_limit_window'       => 5,
				'rate_limit_limit'        => 1,
				'trusted_proxies'         => array(),
				'allowed_token_hosts'     => array(),
				'encrypt_secrets_at_rest' => 0,
			);
			$tracking['diagnostics'] = array(
				'dispatch_buffer_size'     => 1,
				'failure_flush_interval'   => 0,
				'failure_bucket_retention' => 1,
			);
			$tracking['dedup']       = array( 'ttl_seconds' => DAY_IN_SECONDS );
			$this->assertSame( $tracking, $this->option( 'clicutcl_tracking_v2' ) );
		}

		public function test_on_multisite_a_payload_without_use_network_keeps_the_site_on_the_network_settings(): void {
			$this->use_network_defaults();
			// No use_network key: the site follows the network settings (Server_Side\Settings::get()).
			$GLOBALS['clicktrail_test_options']['clicutcl_server_side'] = array(
				'enabled'                  => 0,
				'endpoint_url'             => 'https://site.example.com/collect',
				'adapter'                  => 'meta_capi',
				'timeout'                  => 7,
				'remote_failure_telemetry' => 1,
			);
			$this->post_settings( array( 'delivery' => array( 'server' => array( 'enabled' => 1 ) ) ) );

			$this->assertTrue( $this->call_handler()->ok );

			$this->assertSame(
				array(
					'enabled'                  => 0,
					'endpoint_url'             => 'https://site.example.com/collect',
					'adapter'                  => 'meta_capi',
					'timeout'                  => 7,
					'use_network'              => 1,
					'remote_failure_telemetry' => 1,
				),
				$this->option( 'clicutcl_server_side' )
			);
		}

		public function test_on_multisite_a_payload_without_use_network_keeps_a_detached_site_on_its_own_settings(): void {
			$this->use_network_defaults();
			$GLOBALS['clicktrail_test_options']['clicutcl_server_side'] = self::stored_server();
			$this->post_settings( array( 'delivery' => array( 'server' => array( 'timeout' => 9 ) ) ) );

			$this->assertTrue( $this->call_handler()->ok );

			$server            = self::stored_server();
			$server['timeout'] = 9;
			$this->assertSame( $server, $this->option( 'clicutcl_server_side' ) );
		}

		private function use_network_defaults(): void {
			$GLOBALS['clicktrail_test_is_multisite'] = true;
			$GLOBALS['clicktrail_test_site_options'] = array(
				'clicutcl_server_side_network' => array(
					'enabled'      => 1,
					'endpoint_url' => 'https://network.example.com/collect',
					'adapter'      => 'generic',
					'timeout'      => 5,
				),
			);
		}

		private function admin(): \CLICUTCL\Admin\Admin {
			return ( new \ReflectionClass( \CLICUTCL\Admin\Admin::class ) )->newInstanceWithoutConstructor();
		}

		/**
		 * Post a payload the way WordPress delivers it: slashed once by wp_magic_quotes.
		 *
		 * @param array<string,mixed> $payload Settings payload.
		 */
		private function post_settings( array $payload ): void {
			$_POST['settings'] = addslashes( (string) json_encode( $payload ) );
			$_POST['nonce']    = 'n';
		}

		private function call_handler(): \AdminSettingsSaveResponse {
			try {
				$this->admin()->ajax_save_admin_settings();
			} catch ( \AdminSettingsSaveResponse $response ) {
				return $response;
			}
			$this->fail( 'Handler did not respond.' );
		}

		/**
		 * @return array<string,mixed>
		 */
		private function option( string $name ): array {
			$value = $GLOBALS['clicktrail_test_options'][ $name ] ?? null;
			$this->assertIsArray( $value, $name . ' was not saved.' );
			return $value;
		}

		private function store_settings(): void {
			$GLOBALS['clicktrail_test_options'] = array(
				'clicutcl_attribution_settings' => self::stored_attribution(),
				'clicutcl_consent_mode'         => self::stored_consent(),
				'clicutcl_gtm'                  => self::stored_gtm(),
				'clicutcl_server_side'          => self::stored_server(),
				'clicutcl_tracking_v2'          => self::stored_tracking(),
			);
		}

		/**
		 * Stored attribution settings in schema order, every toggle on.
		 *
		 * @return array<string,mixed>
		 */
		private static function stored_attribution(): array {
			return array(
				'enable_attribution'          => 1,
				'cookie_days'                 => 45,
				'cookie_scope'                => 'registrable',
				'cookie_custom_domain'        => '',
				'attribution_cookie_reissue'  => 1,
				'purchase_trigger'            => 'paid',
				'thank_you_lead'              => 'never',
				'ga4_measurement_id'          => 'G-ABC123',
				'enable_js_injection'         => 1,
				'inject_overwrite'            => 1,
				'inject_mutation_observer'    => 1,
				'inject_observer_target'      => '#checkout',
				'enable_link_decoration'      => 1,
				'link_allowed_domains'        => 'shop.example.com,pay.example.com',
				'embed_allowed_domains'       => 'booking.example.com',
				'link_skip_signed'            => 1,
				'enable_cross_domain_token'   => 1,
				'enable_whatsapp'             => 1,
				'whatsapp_append_attribution' => 1,
				'enable_consent_banner'       => 0,
				'require_consent'             => 1,
				'consent_mode_region'         => '',
			);
		}

		/**
		 * @return array<string,mixed>
		 */
		private static function stored_consent(): array {
			return array(
				'enabled'           => true,
				'mode'              => 'geo',
				'regions'           => array( 'EEA', 'UK' ),
				'cmp_source'        => 'cookiebot',
				'cmp_timeout_ms'    => 5000,
				'cookie_name'       => 'ct_consent',
				'gcm_analytics_key' => 'analytics_storage',
			);
		}

		/**
		 * The consent fields the settings payload maps to. The harness's sanitize_option() returns its
		 * input, so the saved option holds exactly what the consent sanitiser is given.
		 *
		 * @param array<string,mixed> $consent Consent settings.
		 * @return array<string,mixed>
		 */
		private static function consent_fields( array $consent ): array {
			return array_intersect_key( $consent, array_flip( array( 'enabled', 'mode', 'regions', 'cmp_source', 'cmp_timeout_ms' ) ) );
		}

		/**
		 * @return array<string,mixed>
		 */
		private static function stored_gtm(): array {
			return array(
				'container_id'           => 'GTM-ABC123',
				'mode'                   => 'sgtm',
				'tagging_server_url'     => 'https://sgtm.example.com',
				'first_party_script'     => 1,
				'custom_loader_enabled'  => 1,
				'custom_loader_url'      => '/gtm-loader.js',
				'woo_enhanced_datalayer' => 1,
				'woo_include_user_data'  => 1,
			);
		}

		/**
		 * @return array<string,mixed>
		 */
		private static function stored_server(): array {
			return array(
				'enabled'                  => 1,
				'endpoint_url'             => 'https://collect.example.com/events',
				'adapter'                  => 'meta_capi',
				'timeout'                  => 8,
				'use_network'              => 0,
				'remote_failure_telemetry' => 1,
			);
		}

		/**
		 * Stored tracking settings: every switch on, secrets set, security limits off their defaults.
		 *
		 * @return array<string,mixed>
		 */
		private static function stored_tracking(): array {
			$tracking = \CLICUTCL\Tracking\Settings::defaults();
			foreach ( array_keys( $tracking['feature_flags'] ) as $flag ) {
				$tracking['feature_flags'][ $flag ] = 1;
			}
			foreach ( array_keys( $tracking['destinations'] ) as $destination ) {
				$tracking['destinations'][ $destination ]['enabled'] = 1;
			}
			foreach ( array_keys( $tracking['external_forms']['providers'] ) as $provider ) {
				$tracking['external_forms']['providers'][ $provider ] = array(
					'enabled' => 1,
					'secret'  => $provider . '-secret',
				);
			}
			$tracking['lifecycle']['crm_ingestion'] = array(
				'enabled' => 1,
				'token'   => 'crm-token',
			);
			$tracking['security']                   = array(
				'token_ttl_seconds'       => 3600,
				'token_nonce_limit'       => 50,
				'webhook_replay_window'   => 600,
				'rate_limit_window'       => 120,
				'rate_limit_limit'        => 300,
				'trusted_proxies'         => array( '10.0.0.1' ),
				'allowed_token_hosts'     => array( 'shop.example.com' ),
				'encrypt_secrets_at_rest' => 0,
			);
			$tracking['diagnostics']                = array(
				'dispatch_buffer_size'     => 50,
				'failure_flush_interval'   => 30,
				'failure_bucket_retention' => 168,
			);
			$tracking['dedup']                      = array( 'ttl_seconds' => 3 * DAY_IN_SECONDS );

			return $tracking;
		}

		/**
		 * Every field the settings screen posts, each with a value that differs from the stored one.
		 *
		 * @return array<string,mixed>
		 */
		private static function full_payload(): array {
			return array(
				'capture'  => array(
					'enabled'              => false,
					'retention_days'       => 120,
					'cookie_scope'         => 'host',
					'cookie_custom_domain' => '',
					'cookie_reissue'       => 0,
					'purchase_trigger'     => 'thankyou',
					'thank_you_lead'       => 'fallback',
					'ga4_measurement_id'   => '',
					'decorate_links'       => 0,
					'allowed_domains'      => "a.example.com\nb.example.com",
					'embed_domains'        => '',
					'skip_signed_urls'     => false,
					'pass_token'           => 0,
				),
				'forms'    => array(
					'client_fallback'         => 0,
					'watch_dynamic_content'   => 0,
					'replace_existing_values' => 0,
					'observer_target'         => '',
					'webhook_sources_enabled' => 0,
					'whatsapp'                => array(
						'enabled'            => 0,
						'append_attribution' => 0,
					),
					'providers'               => array(
						'calendly' => array(
							'enabled' => 0,
							'secret'  => '********',
						),
						'hubspot'  => array(
							'enabled' => 1,
							'secret'  => 'new-hub-secret',
						),
						'typeform' => array(
							'enabled' => 0,
							'secret'  => '',
						),
					),
				),
				'events'   => array(
					'browser_pipeline'              => 0,
					'woocommerce_storefront_events' => 0,
					'gtm_container_id'              => 'GTM-XYZ789',
					'gtm_mode'                      => 'standard',
					'gtm_tagging_server_url'        => '',
					'gtm_first_party_script'        => 0,
					'gtm_custom_loader_enabled'     => 0,
					'gtm_custom_loader_url'         => '',
					'woo_enhanced_datalayer'        => 0,
					'woo_include_user_data'         => 0,
					'destinations'                  => array(
						'meta'      => 0,
						'google'    => 1,
						'linkedin'  => 0,
						'reddit'    => 0,
						'pinterest' => 0,
						'tiktok'    => 0,
					),
					'lifecycle'                     => array(
						'accept_updates'   => 0,
						'endpoint_enabled' => 0,
						'token'            => '********',
					),
				),
				'delivery' => array(
					'server'   => array(
						'enabled'                  => 0,
						'endpoint_url'             => '',
						'adapter'                  => 'generic',
						'timeout'                  => 3,
						'remote_failure_telemetry' => 0,
						'use_network'              => 0,
						'has_network_defaults'     => 0,
					),
					'privacy'  => array(
						'enabled'        => 0,
						'mode'           => 'strict',
						'regions'        => "EEA\nUS-CA",
						'cmp_source'     => 'auto',
						'cmp_timeout_ms' => 1500,
					),
					'advanced' => array(
						'use_native_adapters'      => 0,
						'store_event_diagnostics'  => 0,
						'encrypt_saved_secrets'    => 0,
						'token_ttl_seconds'        => 0,
						'token_nonce_limit'        => 0,
						'webhook_replay_window'    => 0,
						'rate_limit_window'        => 0,
						'rate_limit_limit'         => 0,
						'trusted_proxies'          => '',
						'allowed_token_hosts'      => '',
						'dispatch_buffer_size'     => 0,
						'failure_flush_interval'   => 0,
						'failure_bucket_retention' => 0,
						'dedup_ttl_seconds'        => 0,
					),
				),
			);
		}
	}
}
