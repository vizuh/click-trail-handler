<?php
/**
 * Plugin Name: ClickTrail: UTM Tracking & Lead Source for Forms and WooCommerce
 * Plugin URI:  https://github.com/vizuh/click-trail-handler
 * Description: See where your leads and orders came from. Saves the UTMs, ad click IDs and referrer a visitor arrived with on form entries and WooCommerce orders. Consent-aware, with optional dataLayer events and server-side delivery.
 * Version:     2.0.0
 * Author:      Vizuh
 * Author URI:  https://vizuh.com
 * License:     GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Source:      https://github.com/vizuh/click-trail-handler
 * Text Domain: click-trail-handler
 * Domain Path: /languages
 * Requires at least: 6.5
 * Requires PHP:      8.1
 *
 * @package ClickTrail
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Define Constants.
define( 'CLICUTCL_VERSION', '2.0.0' );
define( 'CLICUTCL_DIR', plugin_dir_path( __FILE__ ) );
define( 'CLICUTCL_URL', plugin_dir_url( __FILE__ ) );
define( 'CLICUTCL_BASENAME', plugin_basename( __FILE__ ) );
define( 'CLICUTCL_PLUGIN_MAIN_FILE', __FILE__ );
// Unused by the plugin; kept for compatibility because it is a public constant.
define( 'CLICUTCL_PII_NONCE_ACTION', 'clicutcl_pii_nonce' );

add_action(
	'before_woocommerce_init',
	function () {
		if ( ! class_exists( 'Automattic\\WooCommerce\\Utilities\\FeaturesUtil' ) ) {
			return;
		}

		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
	}
);

/**
 * Build script enqueue args for wp_register_script / wp_enqueue_script.
 *
 * @param bool   $in_footer Whether to print the script in footer.
 * @param string $strategy  Optional loading strategy: defer|async.
 * @return array
 */
function clicutcl_script_args( $in_footer = false, $strategy = '' ) {
	$args = array(
		'in_footer' => (bool) $in_footer,
	);

	$strategy = strtolower( (string) $strategy );
	if ( in_array( $strategy, array( 'defer', 'async' ), true ) ) {
		$args['strategy'] = $strategy;
	}

	return $args;
}

/**
 * Bootstrap autoloading safely (Composer if present, then plugin autoloader).
 */
function clicutcl_bootstrap(): void {
	static $context_fallback_file = null;

	// Composer autoloader (if you ship /vendor in releases).
	$composer = CLICUTCL_DIR . 'vendor/autoload.php';
	if ( file_exists( $composer ) ) {
		require_once $composer;
	}

	// Plugin autoloader.
	$autoloader = CLICUTCL_DIR . 'includes/class-autoloader.php';
	if ( file_exists( $autoloader ) ) {
		require_once $autoloader;
		if ( class_exists( 'CLICUTCL\\Autoloader' ) ) {
			CLICUTCL\Autoloader::run();
		}
	}

	// Hard fallback: ensure Context is loadable even if autoloader mapping is wrong.
	// This guards against "missing class" errors in production if the ZIP structure varies.
	if ( ! class_exists( 'CLICUTCL\\Core\\Context' ) ) {
		$cache_group = 'clicutcl_bootstrap';
		$cache_key   = 'context_fallback_file';

		if ( null === $context_fallback_file ) {
			$cache_hit             = false;
			$cached                = wp_cache_get( $cache_key, $cache_group, false, $cache_hit );
			$context_fallback_file = ( $cache_hit && is_string( $cached ) ) ? $cached : '';
		}

		if ( '' !== $context_fallback_file && file_exists( $context_fallback_file ) ) {
			require_once $context_fallback_file;
		} elseif ( '' !== $context_fallback_file ) {
			$context_fallback_file = '';
			wp_cache_delete( $cache_key, $cache_group );
		}

		$candidates = array(
			CLICUTCL_DIR . 'includes/core/class-context.php',
			CLICUTCL_DIR . 'includes/Core/class-context.php',
			CLICUTCL_DIR . 'includes/core/Context.php',
			CLICUTCL_DIR . 'includes/Core/Context.php',
			CLICUTCL_DIR . 'includes/class-context.php',
		);
		if ( ! class_exists( 'CLICUTCL\\Core\\Context', false ) ) {
			foreach ( $candidates as $file ) {
				if ( file_exists( $file ) ) {
					require_once $file;
					if ( class_exists( 'CLICUTCL\\Core\\Context', false ) ) {
						$context_fallback_file = $file;
						wp_cache_set( $cache_key, $context_fallback_file, $cache_group );
						break;
					}
				}
			}
		}
	}
}

clicutcl_bootstrap();

if ( class_exists( 'CLICUTCL\\Core\\Storage\\Option_Cache' ) ) {
	CLICUTCL\Core\Storage\Option_Cache::register_hooks();
}

// Agent and CLI surfaces (spec 040). Registered at plugin load, not in Core::run() (init priority 20),
// because the Abilities API init hooks may fire before that. It registers two surfaces: the Abilities
// registrar (hooks attached only when the Abilities API exists; abilities registered only while an
// administrator has turned on Automation & agent access) and the `wp clicktrail` WP-CLI commands (only
// in a WP-CLI process).
if ( class_exists( 'CLICUTCL\\Services\\Surfaces' ) ) {
	CLICUTCL\Services\Surfaces::boot();
}

// Include Core Class.
require_once CLICUTCL_DIR . 'includes/class-clicutcl-core.php';
// require_once CLICUTCL_DIR . 'includes/clicutcl-attribution-functions.php'; // Moved to CLICUTCL\Utils\Attribution.
require_once CLICUTCL_DIR . 'includes/clicutcl-canonical.php';

// Translations are loaded automatically by WordPress 4.6+ for plugins hosted on WordPress.org.
// See: https://developer.wordpress.org/plugins/internationalization/how-to-internationalize-your-plugin/#loading-text-domain .

// Activation Hook.
register_activation_hook(
	__FILE__,
	function () {
		// Autoloader is already loaded globally.
		require_once CLICUTCL_DIR . 'includes/database/class-installer.php';
		CLICUTCL\Database\Installer::seed_fresh_install_defaults();
		CLICUTCL\Database\Installer::run();

		CLICUTCL\Utils\Cleanup::ensure_schedule();

		if ( class_exists( 'CLICUTCL\\Server_Side\\Queue' ) ) {
			CLICUTCL\Server_Side\Queue::ensure_schedule();
		}

		// Trigger the setup wizard on the next admin page load (new installs only).
		// The wizard checks clicutcl_setup_complete and skips the redirect if already done.
		set_transient( 'clicutcl_activation_redirect', true, 30 );
	}
);

register_deactivation_hook(
	__FILE__,
	function () {
		wp_clear_scheduled_hook( 'clicutcl_daily_cleanup' );
		if ( class_exists( 'CLICUTCL\\Server_Side\\Queue' ) ) {
			CLICUTCL\Server_Side\Queue::clear_schedule();
		}
	}
);

/**
 * Initialize the plugin
 */
function clicutcl_init() {
	// Ensure bootstrap has run (in case another file called init directly).
	if ( ! class_exists( 'CLICUTCL\\Core\\Context' ) ) {
		clicutcl_bootstrap();
	}

	// Register the setup wizard early -- before the preflight -- so the
	// activation redirect fires even when a required class fails to load.
	if ( class_exists( 'CLICUTCL\\Admin\\Setup_Wizard' ) ) {
		\CLICUTCL\Admin\Setup_Wizard::init();
	}

	// Strip third-party admin notices on every ClickTrail admin screen so
	// competitor plugins cannot inject promotional banners into our wizard
	// or settings UI.
	if ( is_admin() && class_exists( 'CLICUTCL\\Admin\\Notice_Suppressor' ) ) {
		\CLICUTCL\Admin\Notice_Suppressor::init();
	}

	// Free operational view of attributed conversions, and the one-time review
	// request that depends on it.
	if ( is_admin() && class_exists( 'CLICUTCL\\Admin\\Conversions_Page' ) ) {
		\CLICUTCL\Admin\Conversions_Page::init();
		\CLICUTCL\Admin\Review_Request::init();
	}

	// Preflight: never fatal the site if a required class is missing.
	if ( ! class_exists( 'CLICUTCL\\Core\\Context' )
		|| ! class_exists( 'CLICUTCL\\Modules\\Consent_Mode\\Consent_Mode' )
		|| ! class_exists( 'CLICUTCL\\Modules\\GTM\\Web_Tag' )
		|| ! class_exists( 'CLICUTCL\\Plugin' )
	) {
		add_action(
			'admin_notices',
			function () {
				if ( ! current_user_can( 'activate_plugins' ) ) {
					return;
				}
				echo '<div class="notice notice-error"><p>';
				echo esc_html__(
					'ClickTrail could not start because a required class is missing. This usually means the release ZIP is missing files or the autoloader mapping is incorrect.',
					'click-trail-handler'
				);
				echo '</p></div>';
			}
		);
		return;
	}

	$plugin = new CLICUTCL\Plugin();
	$plugin->run();
}
add_action( 'init', 'clicutcl_init', 20 );

/**
 * Print ClickTrail's consent bridge and attribution scripts on a standalone page.
 *
 * For HTML documents that skip wp_head()/wp_footer(), such as a plugin-rendered landing page.
 * Call it where the scripts belong, after ClickTrail has booted on `init`.
 *
 * @return void
 */
function clicutcl_print_standalone_scripts() {
	if ( class_exists( 'CLICUTCL\\Plugin' ) ) {
		CLICUTCL\Plugin::print_standalone_scripts();
	}
}

/**
 * Print ClickTrail's scripts on a frontend page that does not run wp_head()/wp_footer().
 *
 * Alias of clicutcl_print_standalone_scripts(), for theme and page-builder templates.
 *
 * @return void
 */
function clicutcl_print_frontend_scripts(): void {
	clicutcl_print_standalone_scripts();
}

/**
 * Register the Easy Digital Downloads integration.
 *
 * EDD builds the order while handling the checkout POST on `init` priority 10
 * (`edd_post_actions`), long before `clicutcl_init` runs at priority 20, so the
 * `edd_built_order` hook has to exist by `plugins_loaded`.
 */
function clicutcl_init_edd() {
	if ( class_exists( 'Easy_Digital_Downloads' ) && class_exists( 'CLICUTCL\\Integrations\\Edd' ) ) {
		( new CLICUTCL\Integrations\Edd() )->init();
	}
}
add_action( 'plugins_loaded', 'clicutcl_init_edd' );
