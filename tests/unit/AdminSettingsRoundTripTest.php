<?php
/**
 * Unified admin settings round trip: every field the settings screen loads is saved and loaded back,
 * except an explicit list of fields that are only ever read.
 *
 * A setting is spelled separately in the option schema, the load map and the save map of Admin. A field
 * added to one map and not the other fails here.
 *
 * @package ClickTrail
 */

declare(strict_types=1);

namespace {
	use CLICUTCL\Admin\Admin;
	use CLICUTCL\Core\Storage\Option_Cache;
	use CLICUTCL\Modules\Consent_Mode\Consent_Mode_Settings;
	use CLICUTCL\Tracking\Settings as Tracking_Settings;
	use PHPUnit\Framework\TestCase;

	/**
	 * Separate processes, like AdminSettingsSaveTest. Each process also stands for one request: the
	 * load and the save run in different ones because Server_Side\Settings caches for the request.
	 *
	 * @runTestsInSeparateProcesses
	 * @preserveGlobalState disabled
	 */
	final class AdminSettingsRoundTripTest extends TestCase {
		private const SECRET_MASK = '********';

		/**
		 * Loaded fields the save handler must not take, by path prefix. Everything else must round-trip.
		 */
		private const READ_ONLY = array(
			'status'                               => 'Overview badges, derived from the settings.',
			'setup_checklist'                      => 'Checklist rows, derived from the settings and the site.',
			'urls'                                 => 'Links to other admin screens.',
			'delivery.operations'                  => 'Live queue, last error and dispatch summary.',
			'delivery.server.has_network_defaults' => 'Whether the network saved delivery settings; set in the network admin.',
		);

		/**
		 * Read-only only where the network has no delivery settings to follow, so on every single site.
		 */
		private const READ_ONLY_WITHOUT_NETWORK = array(
			'delivery.server.use_network' => 'There are no network settings to follow; loads as 0.',
		);

		/**
		 * A valid value for each field that is not an on/off switch, in the form the screen loads it.
		 * Each differs from what a fresh install, and the network of the multisite case, loads.
		 */
		private const NEW_VALUES = array(
			'capture.retention_days'                     => 45,
			'capture.cookie_scope'                       => 'custom',
			'capture.cookie_custom_domain'               => 'example.com',
			'capture.purchase_trigger'                   => 'paid',
			'capture.thank_you_lead'                     => 'fallback',
			'capture.ga4_measurement_id'                 => 'G-ABC123',
			'capture.allowed_domains'                    => "shop.example.com\npay.example.com",
			'capture.embed_domains'                      => 'booking.example.com',
			'forms.observer_target'                      => '#checkout',
			'forms.providers.calendly.secret'            => 'calendly-secret',
			'forms.providers.hubspot.secret'             => 'hubspot-secret',
			'forms.providers.typeform.secret'            => 'typeform-secret',
			'events.gtm_container_id'                    => 'GTM-ABC123',
			'events.gtm_mode'                            => 'sgtm',
			'events.gtm_tagging_server_url'              => 'https://sgtm.example.com',
			'events.gtm_custom_loader_url'               => '/gtm-loader.js',
			'events.lifecycle.token'                     => 'lifecycle-token',
			'delivery.server.endpoint_url'               => 'https://collect.example.com/events',
			'delivery.server.adapter'                    => 'meta_capi',
			'delivery.server.timeout'                    => 9,
			'delivery.privacy.mode'                      => 'geo',
			'delivery.privacy.regions'                   => "UK\nUS-CA",
			'delivery.privacy.cmp_source'                => 'cookiebot',
			'delivery.privacy.cmp_timeout_ms'            => 1500,
			'delivery.advanced.token_ttl_seconds'        => 3600,
			'delivery.advanced.token_nonce_limit'        => 50,
			'delivery.advanced.webhook_replay_window'    => 600,
			'delivery.advanced.rate_limit_window'        => 120,
			'delivery.advanced.rate_limit_limit'         => 300,
			'delivery.advanced.trusted_proxies'          => "10.0.0.1\n192.168.0.0/16",
			'delivery.advanced.allowed_token_hosts'      => 'shop.example.com',
			'delivery.advanced.dispatch_buffer_size'     => 50,
			'delivery.advanced.failure_flush_interval'   => 30,
			'delivery.advanced.failure_bucket_retention' => 168,
			'delivery.advanced.dedup_ttl_seconds'        => 259200,
		);

		/**
		 * Every on/off switch the screen loads and saves, so that one missing from the load map fails.
		 */
		private const SWITCHES = array(
			'capture.cookie_reissue',
			'capture.decorate_links',
			'capture.enabled',
			'capture.pass_token',
			'capture.skip_signed_urls',
			'delivery.advanced.encrypt_saved_secrets',
			'delivery.advanced.store_event_diagnostics',
			'delivery.advanced.use_native_adapters',
			'delivery.agents.abilities_enabled',
			'delivery.privacy.enabled',
			'delivery.server.enabled',
			'delivery.server.remote_failure_telemetry',
			'delivery.server.use_network',
			'events.browser_pipeline',
			'events.destinations.google',
			'events.destinations.linkedin',
			'events.destinations.meta',
			'events.destinations.pinterest',
			'events.destinations.reddit',
			'events.destinations.tiktok',
			'events.gtm_custom_loader_enabled',
			'events.gtm_first_party_script',
			'events.lifecycle.accept_updates',
			'events.lifecycle.endpoint_enabled',
			'events.woo_enhanced_datalayer',
			'events.woo_include_user_data',
			'events.woocommerce_storefront_events',
			'forms.client_fallback',
			'forms.providers.calendly.enabled',
			'forms.providers.hubspot.enabled',
			'forms.providers.typeform.enabled',
			'forms.replace_existing_values',
			'forms.watch_dynamic_content',
			'forms.webhook_sources_enabled',
			'forms.whatsapp.append_attribution',
			'forms.whatsapp.enabled',
		);

		protected function setUp(): void {
			// Declared before the shared stubs, which hold simpler versions behind function_exists().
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
			if ( ! function_exists( 'untrailingslashit' ) ) {
				function untrailingslashit( $value ) {
					return rtrim( (string) $value, '/\\' );
				}
			}
			if ( ! function_exists( 'update_option' ) ) {
				// Core fires updated_option, which is how Option_Cache learns the new value.
				function update_option( $option, $value, $autoload = null ) {
					$old = get_option( $option );
					$GLOBALS['clicktrail_test_options'][ $option ] = $value;
					Option_Cache::handle_updated_option( $option, $old, $value );
					return true;
				}
			}
			if ( ! function_exists( 'sanitize_option' ) ) {
				// Core runs the callback Consent_Mode_Settings::register() registers.
				function sanitize_option( $option, $value ) {
					if ( Consent_Mode_Settings::OPTION !== $option ) {
						return $value;
					}
					$callback = ( new \ReflectionMethod( Consent_Mode_Settings::class, 'get_sanitize_callback' ) )->invoke( new Consent_Mode_Settings() );
					return $callback( $value );
				}
			}
			require_once __DIR__ . '/AdminSettingsSaveStubs.php';

			$GLOBALS['clicktrail_test_current_user_can'] = true;
			$GLOBALS['clicktrail_test_nonce_ok']         = true;
			$GLOBALS['clicktrail_test_real_unslash']     = true;
			$GLOBALS['clicktrail_test_home_url']         = 'https://www.example.com';
			// The view reads queue stats: report the table missing.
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

		/**
		 * First request on a single site: what the settings screen loads on a fresh install.
		 *
		 * @return array<string,mixed>
		 */
		public function test_a_single_site_loads_its_settings(): array {
			return $this->load( false );
		}

		/**
		 * Second request: the changed settings are saved, and the response loads them again.
		 *
		 * @depends test_a_single_site_loads_its_settings
		 *
		 * @param array<string,mixed> $loaded Loaded settings.
		 */
		public function test_every_field_a_single_site_loads_is_saved_or_listed_as_read_only( array $loaded ): void {
			$this->assert_round_trip( $loaded, false, self::READ_ONLY + self::READ_ONLY_WITHOUT_NETWORK );
		}

		/**
		 * First request on a site that follows the network's delivery settings.
		 *
		 * @return array<string,mixed>
		 */
		public function test_a_site_following_the_network_loads_its_settings(): array {
			$loaded = $this->load( true );
			$this->assertSame( 1, $loaded['delivery']['server']['use_network'] );
			return $loaded;
		}

		/**
		 * Second request: the site leaves the network settings and saves its own.
		 *
		 * @depends test_a_site_following_the_network_loads_its_settings
		 *
		 * @param array<string,mixed> $loaded Loaded settings.
		 */
		public function test_every_field_a_network_site_loads_is_saved_or_listed_as_read_only( array $loaded ): void {
			$this->assert_round_trip( $loaded, true, self::READ_ONLY );
		}

		/**
		 * @return array<string,mixed>
		 */
		private function load( bool $with_network ): array {
			$this->start_request( $with_network );
			$loaded = ( new \ReflectionMethod( Admin::class, 'get_unified_admin_settings' ) )->invoke( $this->admin() );
			$this->assertIsArray( $loaded );
			return $loaded;
		}

		/**
		 * Change every writable field, save through the AJAX handler and compare what loads afterwards.
		 *
		 * @param array<string,mixed>  $loaded       Loaded settings.
		 * @param bool                 $with_network Whether the network has delivery settings.
		 * @param array<string,string> $read_only    Read-only path prefixes, with the reason for each.
		 */
		private function assert_round_trip( array $loaded, bool $with_network, array $read_only ): void {
			$before   = self::leaves( $loaded );
			$writable = $before;
			foreach ( array_keys( $read_only ) as $prefix ) {
				$group = self::under( $before, $prefix );
				$this->assertNotSame( array(), $group, $prefix . ' is listed as read-only but is not loaded: remove it from the list.' );
				$writable = array_diff_key( $writable, $group );
			}

			$switches = array_diff_key( $writable, self::NEW_VALUES );
			$listed   = array_diff( self::SWITCHES, array_keys( $read_only ) );
			$this->assertSame( array(), array_values( array_diff( $listed, array_keys( $switches ) ) ), 'A switch is no longer loaded: the screen would show it off and save it off. Load it in get_unified_admin_settings().' );
			$this->assertSame( array(), array_values( array_diff( array_keys( $switches ), $listed ) ), 'A new field is loaded: add it to SWITCHES, or to NEW_VALUES with a valid value.' );

			$payload  = $loaded;
			$expected = array();
			foreach ( $writable as $path => $value ) {
				$new = $this->different_value( $path, $value );
				self::set( $payload, $path, $new );
				$expected[ $path ] = self::is_secret( $path ) ? self::SECRET_MASK : $new;
			}
			$this->assertSame( array(), array_diff_key( self::NEW_VALUES, $writable ), 'NEW_VALUES names a field that is not loaded as writable.' );

			$this->start_request( $with_network );
			$_POST['settings'] = addslashes( (string) json_encode( $payload ) );
			$_POST['nonce']    = 'n';
			try {
				$this->admin()->ajax_save_admin_settings();
				$this->fail( 'Handler did not respond.' );
			} catch ( \AdminSettingsSaveResponse $response ) {
				$this->assertTrue( $response->ok );
			}

			$after = self::leaves( $response->data['settings'] );
			$this->assertSame( $expected, array_intersect_key( $after, $writable ), 'A loaded field was not saved. Map it in save_unified_admin_settings(), or list it as read-only with the reason.' );

			// The screen only sees the mask, so check that the stored secrets are the ones sent.
			foreach ( array( 'calendly', 'hubspot', 'typeform' ) as $provider ) {
				$this->assertSame( $provider . '-secret', Tracking_Settings::get_provider_secret( $provider ) );
			}
			$this->assertSame( 'lifecycle-token', Tracking_Settings::get_lifecycle_token() );
		}

		/**
		 * @param mixed $value Loaded value.
		 * @return mixed A valid value that differs from it.
		 */
		private function different_value( string $path, $value ) {
			if ( array_key_exists( $path, self::NEW_VALUES ) ) {
				$this->assertNotSame( $value, self::NEW_VALUES[ $path ], $path . ' needs a new value that differs from the loaded one.' );
				return self::NEW_VALUES[ $path ];
			}
			$this->assertContains( $value, array( 0, 1 ), $path . ' is not an on/off switch: give it a valid value in NEW_VALUES.' );
			return 1 - $value;
		}

		private static function is_secret( string $path ): bool {
			return 'events.lifecycle.token' === $path || str_ends_with( $path, '.secret' );
		}

		/**
		 * Fields by dotted path. An empty group keeps its own path, so it cannot go unnoticed.
		 *
		 * @param array<mixed> $values Settings.
		 * @return array<string,mixed>
		 */
		private static function leaves( array $values, string $prefix = '' ): array {
			$leaves = array();
			foreach ( $values as $key => $value ) {
				$path = $prefix . $key;
				if ( is_array( $value ) && array() !== $value ) {
					$leaves += self::leaves( $value, $path . '.' );
				} else {
					$leaves[ $path ] = $value;
				}
			}
			return $leaves;
		}

		/**
		 * @param array<string,mixed> $leaves Fields by path.
		 * @return array<string,mixed> The field at this path and every field below it.
		 */
		private static function under( array $leaves, string $prefix ): array {
			return array_filter(
				$leaves,
				static function ( string $path ) use ( $prefix ): bool {
					return $path === $prefix || str_starts_with( $path, $prefix . '.' );
				},
				ARRAY_FILTER_USE_KEY
			);
		}

		/**
		 * @param array<string,mixed> $settings Settings, changed in place.
		 * @param mixed               $value    New value.
		 */
		private static function set( array &$settings, string $path, $value ): void {
			$target = &$settings;
			foreach ( explode( '.', $path ) as $key ) {
				$target = &$target[ $key ];
			}
			$target = $value;
		}

		private function start_request( bool $with_network ): void {
			$GLOBALS['clicktrail_test_options']      = array();
			$GLOBALS['clicktrail_test_is_multisite'] = $with_network;
			$GLOBALS['clicktrail_test_site_options'] = array();
			if ( $with_network ) {
				$GLOBALS['clicktrail_test_options']['clicutcl_server_side']                  = array( 'use_network' => 1 );
				$GLOBALS['clicktrail_test_site_options']['clicutcl_server_side_network'] = array(
					'enabled'      => 1,
					'endpoint_url' => 'https://network.example.com/collect',
					'adapter'      => 'generic',
					'timeout'      => 5,
				);
			}
		}

		private function admin(): Admin {
			return ( new \ReflectionClass( Admin::class ) )->newInstanceWithoutConstructor();
		}
	}
}
