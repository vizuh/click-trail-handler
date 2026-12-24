<?php
/**
 * Which notices reach ClickTrail's own admin screens: the "secrets are stored in plaintext" warning,
 * past Notice_Suppressor and only when AES-256-GCM is missing, and the review request except in the
 * setup wizard. Notices from other plugins stay removed there.
 *
 * @package ClickTrail
 */

declare(strict_types=1);

// Minimal hook table for the CLICUTCL\Admin classes: the bootstrap's add_action() only returns true.
namespace CLICUTCL\Admin {
	if ( ! function_exists( __NAMESPACE__ . '\\add_action' ) ) {
		/** Record a callback in `$GLOBALS['ct_notice_hooks']`. */
		function add_action( $tag, $callback, $priority = 10, $accepted_args = 1 ) {
			$GLOBALS['ct_notice_hooks'][ $tag ][ $priority ][] = $callback;
			return true;
		}
	}
	if ( ! function_exists( __NAMESPACE__ . '\\add_filter' ) ) {
		function add_filter( $tag, $callback, $priority = 10, $accepted_args = 1 ) {
			return add_action( $tag, $callback, $priority, $accepted_args );
		}
	}
	if ( ! function_exists( __NAMESPACE__ . '\\remove_all_actions' ) ) {
		function remove_all_actions( $tag, $priority = false ) {
			unset( $GLOBALS['ct_notice_hooks'][ $tag ] );
			return true;
		}
	}
}

// Stand in for the server's OpenSSL without touching the extension.
namespace CLICUTCL\Tracking {
	if ( ! function_exists( __NAMESPACE__ . '\\openssl_get_cipher_methods' ) ) {
		function openssl_get_cipher_methods() {
			return $GLOBALS['ct_notice_ciphers'] ?? \openssl_get_cipher_methods();
		}
	}
}

namespace {
	use CLICUTCL\Admin\Admin;
	use CLICUTCL\Admin\Notice_Suppressor;
	use CLICUTCL\Admin\Review_Request;
	use CLICUTCL\Core\Storage\Option_Cache;
	use PHPUnit\Framework\TestCase;

	/**
	 * Separate processes: the namespaced hook and OpenSSL doubles would shadow the real functions for
	 * every admin and tracking class.
	 *
	 * @runTestsInSeparateProcesses
	 * @preserveGlobalState disabled
	 */
	final class AdminScreenNoticesTest extends TestCase {
		private const NOTICE_TEXT = 'provider secrets are stored in plaintext';

		protected function setUp(): void {
			require_once __DIR__ . '/AdminSettingsSaveStubs.php';
			if ( ! class_exists( 'WP_Screen' ) ) {
				eval( 'final class WP_Screen { public $id = ""; }' );
			}
			if ( ! function_exists( 'get_current_screen' ) ) {
				function get_current_screen() {
					return $GLOBALS['ct_notice_screen'];
				}
			}
			if ( ! function_exists( 'esc_html__' ) ) {
				function esc_html__( $text, $domain = 'default' ) {
					return htmlspecialchars( (string) $text, ENT_QUOTES );
				}
			}

			$GLOBALS['ct_notice_hooks']                  = array();
			$GLOBALS['ct_notice_ciphers']                = array( 'aes-128-cbc' );
			$GLOBALS['clicktrail_test_current_user_can'] = true;
			$this->store_encryption_setting( 1 );
		}

		/**
		 * Screen IDs as WordPress 7.2 reports them for the ClickTrail menu (toplevel_page_*,
		 * clicktrail_page_*) and for the hidden setup wizard (admin_page_*).
		 *
		 * @return array<string,array{0:string}>
		 */
		public static function clicktrail_screens(): array {
			return array(
				'conversions'            => array( 'toplevel_page_clicutcl-conversions' ),
				'link builder'           => array( 'clicktrail_page_clicutcl-link-builder' ),
				'settings'               => array( 'clicktrail_page_clicutcl-settings' ),
				'diagnostics'            => array( 'clicktrail_page_clicutcl-diagnostics' ),
				'logs'                   => array( 'clicktrail_page_clicutcl-logs' ),
				'setup wizard'           => array( 'admin_page_clicutcl-setup' ),
				'settings as the parent' => array( 'toplevel_page_clicutcl-settings' ),
			);
		}

		/**
		 * @dataProvider clicktrail_screens
		 */
		public function test_the_warning_shows_on_clicktrail_screens_when_the_cipher_is_missing( string $screen_id ): void {
			$html = $this->notices_on( $screen_id );

			$this->assertSame( 1, substr_count( $html, self::NOTICE_TEXT ), 'The plaintext warning must show exactly once.' );
			// The suppressor's stylesheet hides every notice without this class.
			$this->assertStringContainsString( 'clicutcl-notice', $html );
			$this->assertStringNotContainsString( 'foreign notice', $html );
		}

		public function test_the_warning_names_the_setting_by_its_label(): void {
			$label = 'Encrypt saved secrets';
			$this->assertStringContainsString(
				"__('" . $label . "'",
				(string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/js/admin-settings-app.js' )
			);
			$this->assertStringContainsString( $label, $this->notices_on( 'clicktrail_page_clicutcl-settings' ) );
		}

		public function test_other_admin_screens_keep_their_notices_and_never_show_the_warning(): void {
			$html = $this->notices_on( 'dashboard' );

			$this->assertStringNotContainsString( self::NOTICE_TEXT, $html );
			$this->assertStringContainsString( 'foreign notice', $html );
		}

		public function test_nothing_shows_when_the_server_has_the_cipher(): void {
			$GLOBALS['ct_notice_ciphers'] = array( 'aes-128-cbc', 'aes-256-gcm' );

			$this->assertSame( '', $this->notices_on( 'clicktrail_page_clicutcl-settings' ) );
		}

		public function test_nothing_shows_when_encryption_is_not_requested(): void {
			$this->store_encryption_setting( 0 );

			$this->assertSame( '', $this->notices_on( 'clicktrail_page_clicutcl-settings' ) );
		}

		public function test_nothing_shows_without_the_manage_capability(): void {
			$GLOBALS['clicktrail_test_current_user_can'] = false;

			$this->assertSame( '', $this->notices_on( 'clicktrail_page_clicutcl-settings' ) );
		}

		/**
		 * @dataProvider clicktrail_screens
		 */
		public function test_the_review_request_skips_only_the_setup_wizard( string $screen_id ): void {
			$GLOBALS['clicktrail_test_options'][ Review_Request::OPTION ] = array( 'eligible_at' => 1 );
			$this->set_screen( $screen_id );

			Review_Request::hook_notice();

			$this->assertSame(
				'admin_page_clicutcl-setup' !== $screen_id,
				isset( $GLOBALS['ct_notice_hooks']['admin_notices'] )
			);
		}

		/**
		 * Boot the admin and fire core's hooks in the order wp-admin does, with one notice from another plugin.
		 */
		private function notices_on( string $screen_id ): string {
			$this->set_screen( $screen_id );
			Notice_Suppressor::init();
			( new \ReflectionClass( Admin::class ) )->newInstanceWithoutConstructor()->init();
			\CLICUTCL\Admin\add_action(
				'admin_notices',
				static function () {
					echo '<div class="notice">foreign notice</div>';
				}
			);

			ob_start();
			foreach ( array( 'current_screen', 'in_admin_header', 'admin_notices' ) as $tag ) {
				$this->fire( $tag );
			}
			return (string) ob_get_clean();
		}

		private function set_screen( string $screen_id ): void {
			$screen                      = new \WP_Screen();
			$screen->id                  = $screen_id;
			$GLOBALS['ct_notice_screen'] = $screen;
		}

		private function fire( string $tag ): void {
			$priorities = $GLOBALS['ct_notice_hooks'][ $tag ] ?? array();
			ksort( $priorities );
			foreach ( $priorities as $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$callback();
				}
			}
		}

		private function store_encryption_setting( int $enabled ): void {
			$settings = \CLICUTCL\Tracking\Settings::defaults();
			$settings['security']['encrypt_secrets_at_rest'] = $enabled;
			$GLOBALS['clicktrail_test_options'][ \CLICUTCL\Tracking\Settings::OPTION ] = $settings;
			Option_Cache::delete( \CLICUTCL\Tracking\Settings::OPTION );
		}
	}
}
