<?php
/**
 * The `clicutcl_pii_risk_detected` flag has no browser writer and no nonce, so a stored flag is stale:
 * it changes no admin notice, and uninstall still deletes it.
 *
 * @package ClickTrail
 */

declare(strict_types=1);

namespace {
	use PHPUnit\Framework\TestCase;

	/**
	 * Class PiiRiskFlagTest
	 *
	 * @runTestsInSeparateProcesses
	 * @preserveGlobalState disabled
	 */
	final class PiiRiskFlagTest extends TestCase {
		private const FLAG = 'clicutcl_pii_risk_detected';

		protected function setUp(): void {
			require_once __DIR__ . '/AdminSettingsSaveStubs.php';

			if ( ! function_exists( 'get_current_screen' ) ) {
				function get_current_screen() {
					return (object) array( 'id' => 'dashboard' );
				}
			}
			if ( ! function_exists( 'esc_html_e' ) ) {
				function esc_html_e( $text, $domain = 'default' ) {
					echo htmlspecialchars( (string) $text, ENT_QUOTES );
				}
			}
			if ( ! function_exists( 'esc_url' ) ) {
				function esc_url( $url ) {
					return (string) $url;
				}
			}
		}

		/**
		 * What the `admin_notices` callbacks Admin::init() registers on itself print with these options.
		 *
		 * @param array<string,mixed> $options Stored options.
		 */
		private function notices( array $options ): string {
			$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/admin/class-admin.php' );
			preg_match_all( "/add_action\(\s*'admin_notices',\s*array\(\s*\\\$this,\s*'(\w+)'\s*\)/", $src, $m );
			$this->assertNotEmpty( $m[1], 'Admin registers at least one admin_notices callback' );

			$GLOBALS['clicktrail_test_options'] = $options;
			$admin                              = ( new \ReflectionClass( \CLICUTCL\Admin\Admin::class ) )->newInstanceWithoutConstructor();
			ob_start();
			try {
				foreach ( $m[1] as $method ) {
					$admin->$method();
				}
			} finally {
				$output = (string) ob_get_clean();
			}
			return $output;
		}

		/**
		 * @return array<string,array{bool}>
		 */
		public static function users(): array {
			return array(
				'user without manage_options' => array( false ),
				'administrator'               => array( true ),
			);
		}

		/**
		 * @dataProvider users
		 */
		public function test_a_stale_pii_flag_changes_no_admin_notice( bool $can_manage_options ): void {
			$GLOBALS['clicktrail_test_current_user_can'] = $can_manage_options;

			$this->assertSame( $this->notices( array() ), $this->notices( array( self::FLAG => true ) ) );
		}

		public function test_uninstall_still_deletes_the_stale_pii_flag(): void {
			require_once dirname( __DIR__, 2 ) . '/includes/database/class-installer.php';

			$this->assertContains(
				self::FLAG,
				\CLICUTCL\Database\Installer::UNINSTALL_OPTION_NAMES,
				'Nothing writes this option now, so UninstallCompletenessTest no longer seeds it, but sites may still store it.'
			);
		}
	}
}
