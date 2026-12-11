<?php
/**
 * Write-only secrets: the admin view masks every stored secret, a masked value sent back keeps the
 * stored secret, and an explicitly new value replaces it.
 *
 * Covers every field Settings::mask_secret_fields_for_admin() masks: external form provider secrets,
 * the CRM ingestion token and secret-named destination credentials (including nested ones).
 *
 * @package ClickTrail
 */

declare(strict_types=1);

namespace {
	use PHPUnit\Framework\TestCase;
	use CLICUTCL\Support\Feature_Registry;
	use CLICUTCL\Core\Storage\Option_Cache;
	use CLICUTCL\Tracking\Settings;

	/**
	 * Runs in separate processes: the real Admin and Settings classes are needed while other unit
	 * tests declare namespace-level doubles in the shared process.
	 *
	 * @runTestsInSeparateProcesses
	 * @preserveGlobalState disabled
	 */
	final class SettingsSecretMaskTest extends TestCase {
		private const MASK = '********';

		protected function setUp(): void {
			// Declared here, not at file level, so it only exists in this test's own process. It stores the
			// value and drops the Option_Cache entry, as the `updated_option` hook does in WordPress.
			if ( ! function_exists( 'update_option' ) ) {
				function update_option( $option, $value, $autoload = null ) {
					$GLOBALS['clicktrail_test_options'][ $option ] = $value;
					Option_Cache::delete( (string) $option );
					return true;
				}
			}
			require_once __DIR__ . '/AdminSettingsSaveStubs.php';

			$GLOBALS['clicktrail_test_current_user_can']    = true;
			$GLOBALS['clicktrail_test_nonce_ok']            = true;
			$GLOBALS['clicktrail_test_real_unslash']        = true;
			$GLOBALS['clicktrail_test_options']             = array();
			$GLOBALS['clicktrail_test_update_option_calls'] = array();
			$_POST                                          = array();
			// The save response rebuilds the settings view, which probes the queue table: report it missing.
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
				$GLOBALS['clicktrail_test_options'],
				$GLOBALS['clicktrail_test_update_option_calls'],
				$GLOBALS['wpdb']
			);
			$_POST = array();
		}

		private function destination(): string {
			$keys = array_keys( Feature_Registry::destination_defaults() );
			$this->assertNotEmpty( $keys, 'the feature registry lists at least one destination' );
			return (string) $keys[0];
		}

		/**
		 * Plaintext secrets for every field the mask function handles, plus non-secret neighbours.
		 *
		 * @return array<string,mixed>
		 */
		private function plaintext_input( string $destination ): array {
			return array(
				'external_forms' => array(
					'providers' => array(
						'calendly' => array( 'secret' => 'calendly-secret-1' ),
						'hubspot'  => array( 'secret' => 'hubspot-secret-1' ),
						'typeform' => array( 'secret' => 'typeform-secret-1' ),
					),
				),
				'lifecycle'      => array(
					'crm_ingestion' => array( 'token' => 'crm-token-1' ),
				),
				'destinations'   => array(
					$destination => array(
						'credentials' => array(
							'api_secret'   => 'api-secret-1',
							'access_token' => 'access-token-1',
							'pixel_id'     => 'px-12345',
							'oauth'        => array( 'refresh_token' => 'refresh-token-1' ),
						),
					),
				),
			);
		}

		/**
		 * Secret values as stored, keyed by a readable path.
		 *
		 * @return array<string,string>
		 */
		private function secrets_of( array $settings, string $destination ): array {
			$credentials = $settings['destinations'][ $destination ]['credentials'];
			return array(
				'calendly'      => $settings['external_forms']['providers']['calendly']['secret'],
				'hubspot'       => $settings['external_forms']['providers']['hubspot']['secret'],
				'typeform'      => $settings['external_forms']['providers']['typeform']['secret'],
				'crm_token'     => $settings['lifecycle']['crm_ingestion']['token'],
				'api_secret'    => $credentials['api_secret'],
				'access_token'  => $credentials['access_token'],
				'refresh_token' => $credentials['oauth']['refresh_token'],
			);
		}

		private function store_plaintext( string $destination ): void {
			update_option( Settings::OPTION, Settings::sanitize( $this->plaintext_input( $destination ) ) );
		}

		public function test_admin_view_masks_every_secret_and_keeps_other_fields(): void {
			$destination = $this->destination();
			$this->store_plaintext( $destination );

			$admin = Settings::get_for_admin();

			$masked = array_fill_keys( array( 'calendly', 'hubspot', 'typeform', 'crm_token', 'api_secret', 'access_token', 'refresh_token' ), self::MASK );
			$this->assertSame( $masked, $this->secrets_of( $admin, $destination ) );
			$this->assertSame( 'px-12345', $admin['destinations'][ $destination ]['credentials']['pixel_id'] );
			$this->assertSame( 'hubspot-secret-1', Settings::get_provider_secret( 'hubspot' ), 'the stored secret is not masked for server code' );
		}

		public function test_empty_secrets_are_not_masked(): void {
			$admin = Settings::get_for_admin();

			$this->assertSame( '', $admin['external_forms']['providers']['hubspot']['secret'] );
			$this->assertSame( '', $admin['lifecycle']['crm_ingestion']['token'] );
		}

		public function test_masked_settings_sent_back_keep_every_stored_secret(): void {
			$destination = $this->destination();
			$this->store_plaintext( $destination );
			$before = $this->secrets_of( Settings::get(), $destination );

			update_option( Settings::OPTION, Settings::sanitize( Settings::get_for_admin() ) );

			$this->assertSame( $before, $this->secrets_of( Settings::get(), $destination ) );
			$this->assertSame( 'crm-token-1', $before['crm_token'] );
		}

		public function test_new_secret_replaces_only_that_secret(): void {
			$destination = $this->destination();
			$this->store_plaintext( $destination );
			$before = $this->secrets_of( Settings::get(), $destination );

			$input                                                         = Settings::get_for_admin();
			$input['external_forms']['providers']['hubspot']['secret']     = 'hubspot-secret-2';
			$input['destinations'][ $destination ]['credentials']['api_secret'] = 'api-secret-2';
			update_option( Settings::OPTION, Settings::sanitize( $input ) );

			$expected                = $before;
			$expected['hubspot']     = 'hubspot-secret-2';
			$expected['api_secret']  = 'api-secret-2';
			$this->assertSame( $expected, $this->secrets_of( Settings::get(), $destination ) );
		}

		public function test_admin_save_round_trip_keeps_secrets_when_the_masked_view_is_posted_back(): void {
			$admin = ( new \ReflectionClass( \CLICUTCL\Admin\Admin::class ) )->newInstanceWithoutConstructor();

			$save = function ( array $payload ) use ( $admin ): array {
				$_POST['settings'] = addslashes( (string) json_encode( $payload ) );
				$_POST['nonce']    = 'n';
				try {
					$admin->ajax_save_admin_settings();
				} catch ( \AdminSettingsSaveResponse $response ) {
					$this->assertTrue( $response->ok );
					return $response->data['settings'];
				}
				$this->fail( 'Handler did not respond.' );
			};

			$first = $save(
				array(
					'forms'  => array(
						'providers' => array(
							'hubspot'  => array( 'secret' => 'hubspot-secret-1' ),
							'typeform' => array( 'secret' => 'typeform-secret-1' ),
						),
					),
					'events' => array( 'lifecycle' => array( 'token' => 'crm-token-1' ) ),
				)
			);

			$this->assertSame( self::MASK, $first['forms']['providers']['hubspot']['secret'] );
			$this->assertSame( self::MASK, $first['forms']['providers']['typeform']['secret'] );
			$this->assertSame( self::MASK, $first['events']['lifecycle']['token'] );
			$stored = Settings::get();
			$this->assertSame( 'hubspot-secret-1', $stored['external_forms']['providers']['hubspot']['secret'] );

			// The client posts the settings it received back unchanged, then changes one secret.
			$save( $first );
			$stored = Settings::get();
			$this->assertSame( 'hubspot-secret-1', $stored['external_forms']['providers']['hubspot']['secret'] );
			$this->assertSame( 'typeform-secret-1', $stored['external_forms']['providers']['typeform']['secret'] );
			$this->assertSame( 'crm-token-1', $stored['lifecycle']['crm_ingestion']['token'] );

			$first['forms']['providers']['hubspot']['secret'] = 'hubspot-secret-2';
			$save( $first );
			$stored = Settings::get();
			$this->assertSame( 'hubspot-secret-2', $stored['external_forms']['providers']['hubspot']['secret'] );
			$this->assertSame( 'typeform-secret-1', $stored['external_forms']['providers']['typeform']['secret'] );
			$this->assertSame( 'crm-token-1', $stored['lifecycle']['crm_ingestion']['token'] );
		}
	}
}
