<?php
/**
 * Conversion semantics settings: `purchase_trigger` and `thank_you_lead` (spec 014).
 *
 * @package ClickTrail
 */

declare(strict_types=1);

namespace {
	if ( ! defined( 'CLICUTCL_DIR' ) ) {
		define( 'CLICUTCL_DIR', dirname( __DIR__, 2 ) . '/' );
	}
	require_once dirname( __DIR__, 2 ) . '/includes/Core/class-cookie-scope.php';
	require_once dirname( __DIR__, 2 ) . '/includes/Core/Storage/class-option-cache.php';
	require_once dirname( __DIR__, 2 ) . '/includes/settings/class-attribution-settings.php';
	require_once dirname( __DIR__, 2 ) . '/includes/database/class-installer.php';
	require_once dirname( __DIR__, 2 ) . '/includes/admin/class-admin.php';
	require_once dirname( __DIR__, 2 ) . '/includes/admin/class-sitehealth.php';

	use CLICUTCL\Admin\Admin;
	use CLICUTCL\Admin\SiteHealth;
	use CLICUTCL\Core\Storage\Option_Cache;
	use CLICUTCL\Database\Installer;
	use CLICUTCL\Settings\Attribution_Settings;
	use PHPUnit\Framework\TestCase;

	/**
	 * Class PurchaseTriggerSettingsTest
	 */
	final class PurchaseTriggerSettingsTest extends TestCase {
		protected function setUp(): void {
			$GLOBALS['clicktrail_test_current_user_can'] = true;
			$GLOBALS['clicktrail_test_home_url']         = 'https://www.example.com';
		}

		protected function tearDown(): void {
			Option_Cache::delete( 'clicutcl_attribution_settings' );
			unset(
				$GLOBALS['clicktrail_test_options'],
				$GLOBALS['clicktrail_test_home_url'],
				$GLOBALS['clicktrail_test_current_user_can']
			);
		}

		private function admin(): Admin {
			return ( new \ReflectionClass( Admin::class ) )->newInstanceWithoutConstructor();
		}

		public function test_missing_keys_read_the_legacy_values(): void {
			$this->assertSame( 'thankyou', Attribution_Settings::get_purchase_trigger( array() ) );
			$this->assertSame( 'always', Attribution_Settings::get_thank_you_lead( array() ) );
			$this->assertSame( 'thankyou', Attribution_Settings::get_purchase_trigger( array( 'cookie_days' => 30 ) ) );
		}

		/**
		 * @return array<string,array{mixed}>
		 */
		public static function invalidValues(): array {
			return array(
				'unknown'  => array( 'on-payment' ),
				'upper'    => array( 'PAID' ),
				'empty'    => array( '' ),
				'array'    => array( array( 'paid' ) ),
				'integer'  => array( 1 ),
			);
		}

		/**
		 * @dataProvider invalidValues
		 *
		 * @param mixed $value Stored value.
		 */
		public function test_invalid_stored_values_fall_back( $value ): void {
			$this->assertSame( 'thankyou', Attribution_Settings::get_purchase_trigger( array( 'purchase_trigger' => $value ) ) );
			$this->assertSame( 'always', Attribution_Settings::get_thank_you_lead( array( 'thank_you_lead' => $value ) ) );
		}

		public function test_valid_values_are_read(): void {
			$this->assertSame( 'paid', Attribution_Settings::get_purchase_trigger( array( 'purchase_trigger' => 'paid' ) ) );
			foreach ( array( 'always', 'fallback', 'never' ) as $mode ) {
				$this->assertSame( $mode, Attribution_Settings::get_thank_you_lead( array( 'thank_you_lead' => $mode ) ) );
			}
		}

		public function test_saving_an_existing_install_keeps_the_legacy_defaults(): void {
			$GLOBALS['clicktrail_test_options']['clicutcl_attribution_settings'] = array( 'cookie_days' => 30 );

			$settings = $this->admin()->sanitize_settings( array( 'cookie_days' => 45 ) );

			$this->assertSame( 'thankyou', $settings['purchase_trigger'] );
			$this->assertSame( 'always', $settings['thank_you_lead'] );
		}

		public function test_save_sanitises_both_settings(): void {
			$settings = $this->admin()->sanitize_settings(
				array(
					'purchase_trigger' => ' Paid ',
					'thank_you_lead'   => 'fallback',
				)
			);
			$this->assertSame( 'paid', $settings['purchase_trigger'] );
			$this->assertSame( 'fallback', $settings['thank_you_lead'] );

			$settings = $this->admin()->sanitize_settings(
				array(
					'purchase_trigger' => 'whenever',
					'thank_you_lead'   => 'sometimes',
				)
			);
			$this->assertSame( 'thankyou', $settings['purchase_trigger'] );
			$this->assertSame( 'always', $settings['thank_you_lead'] );
		}

		public function test_fresh_install_is_seeded_paid_and_never(): void {
			Installer::seed_fresh_install_defaults();

			$stored = $GLOBALS['clicktrail_test_options']['clicutcl_attribution_settings'];
			$this->assertSame( 'paid', $stored['purchase_trigger'] );
			$this->assertSame( 'never', $stored['thank_you_lead'] );
		}

		/**
		 * @return array<string,array{string}>
		 */
		public static function earlierUseSignals(): array {
			return array(
				'attribution settings'   => array( 'clicutcl_attribution_settings' ),
				'setup wizard completed' => array( 'clicutcl_setup_complete' ),
				'tracking settings'      => array( 'clicutcl_tracking_v2' ),
				'db version'             => array( 'clicutcl_db_version' ),
				'wizard mode'            => array( 'clicutcl_mode' ),
			);
		}

		/**
		 * @dataProvider earlierUseSignals
		 */
		public function test_an_install_with_earlier_use_is_never_seeded( string $option ): void {
			$GLOBALS['clicktrail_test_options'][ $option ] = array( 'cookie_days' => 30 );

			Installer::seed_fresh_install_defaults();

			$stored = $GLOBALS['clicktrail_test_options']['clicutcl_attribution_settings'] ?? array();
			$this->assertSame( 'thankyou', Attribution_Settings::get_purchase_trigger( is_array( $stored ) ? $stored : array() ) );
			$this->assertSame( 'always', Attribution_Settings::get_thank_you_lead( is_array( $stored ) ? $stored : array() ) );
		}

		public function test_upgrade_and_wizard_never_write_the_keys(): void {
			$root = dirname( __DIR__, 2 );

			$wizard = (string) file_get_contents( $root . '/includes/admin/class-setup-wizard.php' );
			$save   = substr( $wizard, (int) strpos( $wizard, 'function handle_save' ), (int) strpos( $wizard, 'function enqueue_assets' ) - (int) strpos( $wizard, 'function handle_save' ) );
			$this->assertStringContainsString( "update_option( 'clicutcl_attribution_settings'", $save, 'Located the wizard save.' );
			$this->assertStringNotContainsString( 'purchase_trigger', $save );
			$this->assertStringNotContainsString( 'thank_you_lead', $save );

			$installer = (string) file_get_contents( $root . '/includes/database/class-installer.php' );
			$upgrade   = substr( $installer, (int) strpos( $installer, 'function maybe_upgrade' ), 2000 );
			$this->assertStringNotContainsString( 'purchase_trigger', $upgrade );
			$this->assertSame( 1, substr_count( $installer, "'purchase_trigger'" ), 'Only the fresh-install seed writes it.' );
		}

		public function test_site_health_reports_the_legacy_mode_with_the_migration_pointer(): void {
			Option_Cache::set( 'clicutcl_attribution_settings', array() );

			$result = ( new SiteHealth() )->test_conversion_semantics();

			$this->assertSame( 'good', $result['status'] );
			$this->assertStringContainsString( 'thank-you page (legacy)', $result['description'] );
			$this->assertStringContainsString( 'migration notes', $result['description'] );
			$this->assertStringContainsString( 'Thank-you page counts as a lead: always (legacy).', $result['description'] );
		}

		public function test_site_health_reports_the_paid_mode(): void {
			Option_Cache::set(
				'clicutcl_attribution_settings',
				array(
					'purchase_trigger' => 'paid',
					'thank_you_lead'   => 'never',
				)
			);

			$result = ( new SiteHealth() )->test_conversion_semantics();

			$this->assertSame( 'good', $result['status'] );
			$this->assertStringContainsString( 'Purchase counts when the order is paid.', $result['description'] );
			$this->assertStringContainsString( 'Thank-you page counts as a lead: never.', $result['description'] );
		}

		/**
		 * @runInSeparateProcess
		 * @preserveGlobalState disabled
		 */
		public function test_site_health_hints_when_the_block_template_lacks_additional_information(): void {
			if ( ! class_exists( 'WooCommerce', false ) ) {
				eval( 'class WooCommerce {}' ); // class_alias() of an internal class needs PHP 8.3.
			}
			if ( ! function_exists( 'wp_is_block_theme' ) ) {
				function wp_is_block_theme() {
					return true;
				}
			}
			if ( ! function_exists( 'get_stylesheet' ) ) {
				function get_stylesheet() {
					return 'twentytwentyfive';
				}
			}
			if ( ! function_exists( 'get_block_template' ) ) {
				function get_block_template( $id, $type = 'wp_template' ) {
					return (object) array( 'content' => $GLOBALS['clicktrail_test_template_content'] );
				}
			}

			$GLOBALS['clicktrail_test_template_content'] = '<!-- wp:woocommerce/order-confirmation-status /--><!-- wp:woocommerce/order-confirmation-additional-information /-->';
			$this->assertStringNotContainsString( 'Additional information', ( new SiteHealth() )->test_conversion_semantics()['description'] );

			$GLOBALS['clicktrail_test_template_content'] = '<!-- wp:woocommerce/order-confirmation-status /-->';
			$this->assertStringContainsString( 'Additional information', ( new SiteHealth() )->test_conversion_semantics()['description'] );
		}
	}
}
