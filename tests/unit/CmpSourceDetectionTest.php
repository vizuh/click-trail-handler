<?php
/**
 * CookieYes and WP Consent API as consent sources (#245).
 *
 * CookieYes used to be suggested as the native banner (`plugin`), which made the
 * consent bridge skip every CMP listener.
 *
 * @package ClickTrail
 */

// phpcs:disable WordPress.Files.FileName, WordPress.NamingConventions, Squiz.Commenting

declare(strict_types=1);

namespace {
	use CLICUTCL\Admin\Setup_Detector;
	use CLICUTCL\Modules\Consent_Mode\Consent_Mode_Settings;
	use PHPUnit\Framework\TestCase;

	/**
	 * Class CmpSourceDetectionTest
	 *
	 * @runTestsInSeparateProcesses
	 * @preserveGlobalState disabled
	 */
	final class CmpSourceDetectionTest extends TestCase {
		protected function setUp(): void {
			if ( ! defined( 'CLICUTCL_DIR' ) ) {
				define( 'CLICUTCL_DIR', dirname( __DIR__, 2 ) . '/' );
			}
			require_once dirname( __DIR__, 2 ) . '/includes/class-autoloader.php';
			\CLICUTCL\Autoloader::run();
			require_once dirname( __DIR__, 2 ) . '/includes/admin/class-setup-detector.php';
			$GLOBALS['clicktrail_test_options'] = array();
		}

		private function activate( array $plugins ): void {
			$GLOBALS['clicktrail_test_options']['active_plugins'] = $plugins;
		}

		private function define_wp_consent_api(): void {
			if ( ! function_exists( 'wp_has_consent' ) ) {
				function wp_has_consent( $category ) {
					return true;
				}
			}
		}

		public function test_new_sources_pass_settings_validation(): void {
			$this->assertArrayHasKey( 'cookieyes', Consent_Mode_Settings::ALLOWED_CMP_SOURCES );
			$this->assertArrayHasKey( 'wp_consent_api', Consent_Mode_Settings::ALLOWED_CMP_SOURCES );
			$this->assertArrayHasKey( 'plugin', Consent_Mode_Settings::ALLOWED_CMP_SOURCES );
		}

		public function test_cookieyes_is_detected_as_its_own_source(): void {
			$this->activate( array( 'cookie-law-info/cookie-law-info.php' ) );

			$detected = Setup_Detector::detect_cmp();

			$this->assertSame( 'cookieyes', $detected[0]['key'] );
			$this->assertSame( 'cookieyes', $detected[0]['cmp_source'], 'CookieYes must not map to the native banner' );
			$this->assertSame( 'cookieyes', Setup_Detector::suggested_cmp_source() );
		}

		public function test_new_cookieyes_slug_is_detected_too(): void {
			$this->activate( array( 'cookieyes-gdpr-cookie-consent/cookieyes.php' ) );

			$this->assertSame( 'cookieyes', Setup_Detector::suggested_cmp_source() );
		}

		public function test_wp_consent_api_alone_is_suggested(): void {
			$this->define_wp_consent_api();

			$detected = Setup_Detector::detect_cmp();

			$this->assertSame( array( 'wp_consent_api' ), array_column( $detected, 'cmp_source' ) );
			$this->assertSame( 'wp_consent_api', Setup_Detector::suggested_cmp_source() );
		}

		public function test_specific_cmp_is_listed_before_wp_consent_api(): void {
			$this->define_wp_consent_api();
			$this->activate( array( 'cookie-law-info/cookie-law-info.php' ) );

			$detected = Setup_Detector::detect_cmp();

			$this->assertSame( array( 'cookieyes', 'wp_consent_api' ), array_column( $detected, 'cmp_source' ) );
			$this->assertSame( 'auto', Setup_Detector::suggested_cmp_source(), 'two sources fall back to auto, which follows CookieYes first' );
		}

		public function test_no_cmp_suggests_auto(): void {
			$this->assertSame( array(), Setup_Detector::detect_cmp() );
			$this->assertSame( 'auto', Setup_Detector::suggested_cmp_source() );
		}
	}
}
