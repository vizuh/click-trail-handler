<?php
/**
 * The admin control of the abilities flag (spec 048 FR-020 to FR-024, SEC-001): settings field
 * `delivery.agents.abilities_enabled` reads and writes `clicutcl_tracking_v2.feature_flags.abilities_enabled`
 * through the existing settings save, an unsent field keeps the stored value, a save without the
 * capability or the nonce changes nothing, and the settings app learns whether the Abilities API exists.
 *
 * @package ClickTrail
 */

declare(strict_types=1);

namespace {
	use PHPUnit\Framework\TestCase;

	/**
	 * Separate processes, like AdminSettingsPartialSaveTest: the real Admin and Settings classes are
	 * loaded with the save stubs.
	 *
	 * @runTestsInSeparateProcesses
	 * @preserveGlobalState disabled
	 */
	final class AbilitiesExposureToggleTest extends TestCase {
		protected function setUp(): void {
			require_once __DIR__ . '/AdminSettingsSaveStubs.php';
			if ( ! function_exists( 'wp_create_nonce' ) ) {
				function wp_create_nonce( $action = -1 ) {
					return 'nonce-' . $action;
				}
			}

			$GLOBALS['clicktrail_test_current_user_can']    = true;
			$GLOBALS['clicktrail_test_nonce_ok']            = true;
			$GLOBALS['clicktrail_test_real_unslash']        = true;
			$GLOBALS['clicktrail_test_options']             = array();
			$GLOBALS['clicktrail_test_update_option_calls'] = array();
			$_POST                                          = array();
			$GLOBALS['wpdb']                                = new class() {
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
			$_POST = array();
		}

		private function admin(): \CLICUTCL\Admin\Admin {
			return ( new \ReflectionClass( \CLICUTCL\Admin\Admin::class ) )->newInstanceWithoutConstructor();
		}

		/**
		 * @param string $method Private Admin method.
		 * @return mixed
		 */
		private function call_private( string $method ) {
			$reflection = new \ReflectionMethod( \CLICUTCL\Admin\Admin::class, $method );
			$reflection->setAccessible( true );
			return $reflection->invoke( $this->admin() );
		}

		/**
		 * Store the tracking option with the flag at the given value (null: no key).
		 *
		 * @param mixed $flag Flag value.
		 */
		private function store_flag( $flag ): void {
			$tracking = \CLICUTCL\Tracking\Settings::defaults();
			unset( $tracking['feature_flags']['abilities_enabled'] );
			if ( null !== $flag ) {
				$tracking['feature_flags']['abilities_enabled'] = $flag;
			}
			$GLOBALS['clicktrail_test_options']['clicutcl_tracking_v2'] = $tracking;
		}

		/**
		 * @param array<string,mixed> $payload Settings payload.
		 */
		private function save( array $payload ): \AdminSettingsSaveResponse {
			$_POST['settings'] = addslashes( (string) json_encode( $payload ) );
			$_POST['nonce']    = 'n';
			try {
				$this->admin()->ajax_save_admin_settings();
			} catch ( \AdminSettingsSaveResponse $response ) {
				return $response;
			}
			$this->fail( 'Handler did not respond.' );
		}

		private function stored_flag() {
			return $GLOBALS['clicktrail_test_options']['clicutcl_tracking_v2']['feature_flags']['abilities_enabled'] ?? null;
		}

		public function test_default_reads_off(): void {
			$this->assertSame( 0, \CLICUTCL\Tracking\Settings::defaults()['feature_flags']['abilities_enabled'] );

			$settings = $this->call_private( 'get_unified_admin_settings' );
			$this->assertSame( array( 'abilities_enabled' => 0 ), $settings['delivery']['agents'] );

			$this->store_flag( null );
			$this->assertSame( 0, $this->call_private( 'get_unified_admin_settings' )['delivery']['agents']['abilities_enabled'] );
		}

		public function test_stored_flag_reads_on(): void {
			$this->store_flag( 1 );

			$this->assertSame( 1, $this->call_private( 'get_unified_admin_settings' )['delivery']['agents']['abilities_enabled'] );
		}

		/**
		 * @return array<string,array{0:mixed,1:int}>
		 */
		public function sent_value_provider(): array {
			return array(
				'true'  => array( true, 1 ),
				'1'     => array( 1, 1 ),
				'false' => array( false, 0 ),
				'0'     => array( 0, 0 ),
			);
		}

		/**
		 * @dataProvider sent_value_provider
		 *
		 * @param mixed $sent     Sent value.
		 * @param int   $expected Stored flag.
		 */
		public function test_sent_value_is_stored( $sent, int $expected ): void {
			$this->store_flag( 1 === $expected ? 0 : 1 );

			$response = $this->save( array( 'delivery' => array( 'agents' => array( 'abilities_enabled' => $sent ) ) ) );

			$this->assertTrue( $response->ok );
			$this->assertSame( $expected, $this->stored_flag() );
		}

		/**
		 * @return array<string,array{0:array<string,mixed>}>
		 */
		public function unsent_provider(): array {
			return array(
				'empty payload'         => array( array() ),
				'delivery without it'   => array( array( 'delivery' => array( 'advanced' => array( 'store_event_diagnostics' => 1 ) ) ) ),
				'agents without it'     => array( array( 'delivery' => array( 'agents' => array() ) ) ),
				'agents is not an array' => array( array( 'delivery' => array( 'agents' => 'on' ) ) ),
			);
		}

		/**
		 * @dataProvider unsent_provider
		 *
		 * @param array<string,mixed> $payload Payload without the field.
		 */
		public function test_unsent_field_keeps_the_stored_value( array $payload ): void {
			$this->store_flag( 1 );

			$this->assertTrue( $this->save( $payload )->ok );

			$this->assertSame( 1, $this->stored_flag() );
		}

		public function test_save_without_the_capability_changes_nothing(): void {
			$this->store_flag( 0 );
			$GLOBALS['clicktrail_test_current_user_can'] = false;

			$response = $this->save( array( 'delivery' => array( 'agents' => array( 'abilities_enabled' => true ) ) ) );

			$this->assertFalse( $response->ok );
			$this->assertSame( 0, $this->stored_flag() );
			$this->assertSame( array(), $GLOBALS['clicktrail_test_update_option_calls'] );
		}

		public function test_save_without_the_nonce_changes_nothing(): void {
			$this->store_flag( 0 );
			$GLOBALS['clicktrail_test_nonce_ok'] = false;

			try {
				$this->save( array( 'delivery' => array( 'agents' => array( 'abilities_enabled' => true ) ) ) );
				$this->fail( 'A save without a valid nonce must not respond with success.' );
			} catch ( \RuntimeException $e ) {
				$this->assertSame( 'nonce_failed', $e->getMessage() );
			}

			$this->assertSame( 0, $this->stored_flag() );
			$this->assertSame( array( 'clicutcl_admin_settings' ), $GLOBALS['clicktrail_test_nonce_actions'] );
			$this->assertSame( array(), $GLOBALS['clicktrail_test_update_option_calls'] );
		}

		/**
		 * Import a settings backup whose tracking option is the given array (null: no tracking option).
		 *
		 * @param array<string,mixed>|null $tracking Tracking option in the backup.
		 */
		private function import_backup( ?array $tracking ): \AdminSettingsSaveResponse {
			$options = array( 'clicutcl_attribution_settings' => array() );
			if ( null !== $tracking ) {
				$options['clicutcl_tracking_v2'] = $tracking;
			}
			$_POST['snapshot'] = addslashes(
				(string) json_encode(
					array(
						'meta'    => array( 'format' => 'clicktrail-settings-backup' ),
						'options' => $options,
					)
				)
			);
			$_POST['nonce']    = 'n';
			try {
				$this->admin()->ajax_import_settings_backup();
			} catch ( \AdminSettingsSaveResponse $response ) {
				return $response;
			}
			$this->fail( 'Handler did not respond.' );
		}

		/**
		 * FR-024 / SEC-002: a settings backup is a second writer of the tracking option. A file exported
		 * from a site with the switch on (or edited by hand) must not turn remote access on here.
		 */
		public function test_backup_import_does_not_turn_the_flag_on(): void {
			$this->store_flag( 0 );

			$response = $this->import_backup( array( 'feature_flags' => array( 'abilities_enabled' => 1, 'event_v2' => 0 ) ) );

			$this->assertTrue( $response->ok );
			$this->assertSame( 0, $this->stored_flag() );
			// The rest of the backup is still restored.
			$this->assertSame( 0, $GLOBALS['clicktrail_test_options']['clicutcl_tracking_v2']['feature_flags']['event_v2'] );
		}

		/**
		 * @return array<string,array{0:array<string,mixed>|null}>
		 */
		public function backup_without_the_flag_on_provider(): array {
			return array(
				'flag 0 in the backup'        => array( array( 'feature_flags' => array( 'abilities_enabled' => 0 ) ) ),
				'flag absent in the backup'   => array( array( 'feature_flags' => array( 'event_v2' => 1 ) ) ),
				'no tracking option in it'    => array( null ),
			);
		}

		/**
		 * The switch keeps this site's value on import either way: only the card changes it.
		 *
		 * @dataProvider backup_without_the_flag_on_provider
		 *
		 * @param array<string,mixed>|null $tracking Tracking option in the backup.
		 */
		public function test_backup_import_keeps_the_current_flag( ?array $tracking ): void {
			$this->store_flag( 1 );

			$this->assertTrue( $this->import_backup( $tracking )->ok );

			$this->assertSame( 1, $this->stored_flag() );
		}

		/**
		 * FR-024: no filter, constant, CLI command or ability writes the switch. Every PHP file that names
		 * it is one of the known readers or writers: the default (0), the settings card mapping, the backup
		 * import (keeps the current value), the registrar (reads) and uninstall.php (resets to 0).
		 */
		public function test_only_known_code_names_the_flag(): void {
			$root  = dirname( __DIR__, 2 );
			$files = array( $root . '/clicutcl.php', $root . '/uninstall.php' );
			$iter  = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root . '/includes', \FilesystemIterator::SKIP_DOTS ) );
			foreach ( $iter as $file ) {
				if ( 'php' === $file->getExtension() ) {
					$files[] = $file->getPathname();
				}
			}

			$naming = array();
			foreach ( $files as $file ) {
				$src = (string) file_get_contents( $file );
				if ( 1 === preg_match( '/abilities_enabled|ENABLED_FLAG/', $src ) ) {
					$naming[] = substr( $file, strlen( $root ) + 1 );
				}
			}
			sort( $naming );

			$this->assertSame(
				array(
					'includes/Abilities/class-registrar.php',
					'includes/admin/class-admin.php',
					'includes/admin/traits/trait-admin-diagnostics-ajax.php',
					'includes/tracking/class-settings.php',
					'uninstall.php',
				),
				$naming
			);
		}

		public function test_settings_app_config_reports_the_abilities_api(): void {
			$config = $this->call_private( 'get_settings_app_config' );

			$this->assertArrayHasKey( 'environment', $config );
			$this->assertFalse( function_exists( 'wp_register_ability' ) );
			$this->assertSame( array( 'abilities_api' => false ), $config['environment'] );
			$this->assertSame( 0, $config['settings']['delivery']['agents']['abilities_enabled'] );
		}

		public function test_settings_app_config_reports_the_abilities_api_when_present(): void {
			require_once dirname( __DIR__ ) . '/helpers/abilities-api-doubles.php';
			\CLICUTCL\Abilities\Registrar::register();

			$this->assertTrue( $this->call_private( 'get_settings_app_config' )['environment']['abilities_api'] );
		}

		/**
		 * The API is supplied after plugin load (a provider plugin that loads after ClickTrail): the
		 * registrar attached nothing, so the toggle must not be offered as working.
		 */
		public function test_settings_app_config_reports_an_api_loaded_after_the_registrar_as_unavailable(): void {
			\CLICUTCL\Abilities\Registrar::register();
			require_once dirname( __DIR__ ) . '/helpers/abilities-api-doubles.php';

			$this->assertTrue( function_exists( 'wp_register_ability' ) );
			$this->assertTrue( function_exists( 'wp_register_ability_category' ) );
			$this->assertSame( array(), $GLOBALS['clicktrail_test_ability_hooks'] ?? array() );
			$this->assertFalse( $this->call_private( 'get_settings_app_config' )['environment']['abilities_api'] );
		}

		public function test_settings_app_config_reports_a_partial_abilities_api_as_unavailable(): void {
			eval( 'function wp_register_ability( $name, $args ) { return null; }' );
			\CLICUTCL\Abilities\Registrar::register();

			$this->assertFalse( function_exists( 'wp_register_ability_category' ) );
			$this->assertFalse( $this->call_private( 'get_settings_app_config' )['environment']['abilities_api'] );
		}
	}
}
