<?php
/**
 * ClickTrail Admin Settings
 *
 * @package ClickTrail
 */

namespace CLICUTCL\Admin;

use CLICUTCL\Abilities\Registrar;
use CLICUTCL\Core\Cookie_Scope;
use CLICUTCL\Intelligence\Order_Attribution_Coverage;
use CLICUTCL\Modules\Consent_Mode\Consent_Mode_Settings;
use CLICUTCL\Modules\GTM\GTM_Settings;
use CLICUTCL\Server_Side\Dispatcher;
use CLICUTCL\Server_Side\Queue;
use CLICUTCL\Server_Side\Settings;
use CLICUTCL\Settings\Attribution_Settings;
use CLICUTCL\Support\Feature_Registry;
use CLICUTCL\Tracking\Settings as Tracking_Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once CLICUTCL_DIR . 'includes/admin/traits/trait-admin-diagnostics-ajax.php';
require_once CLICUTCL_DIR . 'includes/admin/traits/trait-admin-pages.php';

/**
 * Class Admin
 */
class Admin {
	use Admin_Diagnostics_Ajax_Trait;
	use Admin_Pages_Trait;

	/**
	 * Admin page slug of the UTM link builder.
	 */
	const LINK_BUILDER_SLUG = 'clicutcl-link-builder';

	/**
	 * Context.
	 *
	 * @var \CLICUTCL\Core\Context
	 */
	private $context;

	/**
	 * Constructor.
	 *
	 * @param \CLICUTCL\Core\Context $context Context.
	 */
	public function __construct( $context ) {
		$this->context = $context;
	}

	/**
	 * Initialize hooks.
	 */
	public function init() {
		// Run early so the parent menu exists before CPT submenus attach.
		add_action( 'admin_menu', array( $this, 'admin_menu' ), 1 );
		// Notice_Suppressor clears admin_notices on ClickTrail screens at in_admin_header priority 1.
		add_action( 'in_admin_header', array( $this, 'hook_encryption_notice' ), 20 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );

		// AJAX hooks for Admin/Settings functionality.
		add_action( 'wp_ajax_clicutcl_test_endpoint', array( $this, 'ajax_test_endpoint' ) );
		add_action( 'wp_ajax_clicutcl_toggle_debug', array( $this, 'ajax_toggle_debug' ) );
		add_action( 'wp_ajax_clicutcl_purge_tracking_data', array( $this, 'ajax_purge_tracking_data' ) );
		add_action( 'wp_ajax_clicutcl_requeue_failed_deliveries', array( $this, 'ajax_requeue_failed_deliveries' ) );
		add_action( 'wp_ajax_clicutcl_get_admin_settings', array( $this, 'ajax_get_admin_settings' ) );
		add_action( 'wp_ajax_clicutcl_save_admin_settings', array( $this, 'ajax_save_admin_settings' ) );
		add_action( 'wp_ajax_clicutcl_conflict_scan', array( $this, 'ajax_conflict_scan' ) );
		add_action( 'wp_ajax_clicutcl_sgtm_preview_check', array( $this, 'ajax_sgtm_preview_check' ) );
		add_action( 'wp_ajax_clicutcl_export_settings_backup', array( $this, 'ajax_export_settings_backup' ) );
		add_action( 'wp_ajax_clicutcl_import_settings_backup', array( $this, 'ajax_import_settings_backup' ) );
		add_action( 'wp_ajax_clicutcl_lookup_woo_order_trace', array( $this, 'ajax_lookup_woo_order_trace' ) );
		add_action( 'wp_ajax_clicutcl_lookup_whatsapp_ref', array( $this, 'ajax_lookup_whatsapp_ref' ) );
		add_action( 'wp_ajax_clicutcl_attribution_readiness', array( $this, 'ajax_attribution_readiness' ) );
		add_action( 'wp_ajax_clicutcl_list_form_connections', array( $this, 'ajax_list_form_connections' ) );
		add_action( 'wp_ajax_clicutcl_connect_form_fields', array( $this, 'ajax_connect_form_fields' ) );
		add_action( 'wp_ajax_clicutcl_build_utm_link', array( $this, 'ajax_build_utm_link' ) );

		if ( is_multisite() ) {
			add_action( 'network_admin_menu', array( $this, 'network_admin_menu' ) );
			add_action( 'network_admin_edit_clicutcl_network_settings', array( $this, 'save_network_settings' ) );
		}

		// Site Health.
		require_once CLICUTCL_DIR . 'includes/admin/class-sitehealth.php';
		$site_health = new SiteHealth();
		$site_health->register();

		// Dashboard Widget.
		add_action( 'wp_dashboard_setup', array( $this, 'add_dashboard_widget' ) );
	}

	/**
	 * Register the encryption warning after Notice_Suppressor has run.
	 *
	 * @return void
	 */
	public function hook_encryption_notice() {
		add_action( 'admin_notices', array( $this, 'display_encryption_notice' ) );
	}

	/**
	 * Warn admins when secret-at-rest encryption is enabled in settings but the server
	 * lacks OpenSSL AES-256-GCM, so provider secrets are silently stored in plaintext.
	 */
	public function display_encryption_notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( ! Admin_Screen::is_clicktrail() ) {
			return;
		}

		if ( ! Tracking_Settings::encryption_requested_but_unavailable() ) {
			return;
		}

		echo '<div class="notice notice-warning clicutcl-notice"><p>';
		echo esc_html__( 'ClickTrail: "Encrypt saved secrets" is enabled, but this server is missing OpenSSL AES-256-GCM support, so provider secrets are stored in plaintext. Enable the OpenSSL extension on your host, or treat the stored secrets as unencrypted.', 'click-trail-handler' );
		echo '</p></div>';
	}

	/**
	 * Add Dashboard Widget.
	 */
	public function add_dashboard_widget() {
		wp_add_dashboard_widget(
			'clicutcl_dashboard_status',
			__( 'ClickTrail Status', 'click-trail-handler' ),
			array( $this, 'display_dashboard_widget' )
		);
	}

	/**
	 * Display Dashboard Widget content.
	 */
	public function display_dashboard_widget() {
		$options      = get_option( 'clicutcl_attribution_settings', array() );
		$js_enabled   = isset( $options['enable_js_injection'] ) ? $options['enable_js_injection'] : 1;
		$link_decor   = isset( $options['enable_link_decoration'] ) ? $options['enable_link_decoration'] : 0;
		$domains      = isset( $options['link_allowed_domains'] ) ? $options['link_allowed_domains'] : '';
		$domain_count = $domains ? count( array_filter( explode( ',', $domains ) ) ) : 0;

		// Cookie check (server-side only).
		$cookie_name   = 'attribution'; // Default.
		$cookie_status = isset( $_COOKIE[ $cookie_name ] ) ? '✅ Detected' : '❌ Not Detected (Visit site with UTMs)';

		// Caching check.
		$caching = 'None Detected';
		if ( defined( 'WP_ROCKET_VERSION' ) || defined( 'LSCWP_V' ) || defined( 'WPCACHEHOME' ) || defined( 'AUTOPTIMIZE_PLUGIN_VERSION' ) ) {
			$caching = '⚠️ Caching Plugin Detected';
		}

		echo '<div class="clicutcl-widget-content">';
		echo '<table class="widefat" style="border:0;box-shadow:none;">';
		echo '<tr><td><strong>' . esc_html__( 'Attribution Cookie', 'click-trail-handler' ) . '</strong></td><td>' . esc_html( $cookie_status ) . '</td></tr>';
		echo '<tr><td><strong>' . esc_html__( 'Caching Status', 'click-trail-handler' ) . '</strong></td><td>' . esc_html( $caching ) . '</td></tr>';
		echo '<tr><td><strong>' . esc_html__( 'Form Capture Fallback', 'click-trail-handler' ) . '</strong></td><td>' . ( $js_enabled ? '✅ On' : '❌ Off' ) . '</td></tr>';
		echo '<tr><td><strong>' . esc_html__( 'Cross-domain Links', 'click-trail-handler' ) . '</strong></td><td>' . ( $link_decor ? '✅ On (' . intval( $domain_count ) . ' domains)' : '❌ Off' ) . '</td></tr>';

		// WooCommerce order attribution coverage (#260); store order counts are for shop managers only.
		// Nothing is shown without WooCommerce or recent orders.
		if ( current_user_can( 'manage_woocommerce' ) ) {
			foreach ( Order_Attribution_Coverage::summary_lines() as $coverage_line ) {
				echo '<tr><td><strong>' . esc_html__( 'Order Attribution', 'click-trail-handler' ) . '</strong></td><td>' . esc_html( $coverage_line ) . '</td></tr>';
			}
		}
		echo '</table>';
		echo '<p style="text-align:right;margin-top:10px;"><a href="' . esc_url( admin_url( 'site-health.php?tab=status' ) ) . '">' . esc_html__( 'Run Full Diagnostics', 'click-trail-handler' ) . ' &rarr;</a></p>';
		echo '</div>';
	}

	/**
	 * Add admin menu.
	 */
	public function admin_menu() {
		$has_conversions = class_exists( '\\CLICUTCL\\Admin\\Conversions_Page' );
		$parent          = self::menu_parent_slug();

		// ClickTrail opens on Conversions: what ClickTrail recorded comes first, then the
		// link tool, then configuration and troubleshooting.
		add_menu_page(
			__( 'ClickTrail', 'click-trail-handler' ),
			__( 'ClickTrail', 'click-trail-handler' ),
			'manage_options',
			$parent,
			$has_conversions ? array( Conversions_Page::class, 'render' ) : array( $this, 'render_settings_app_page' ),
			'data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9IjAgMCAyMCAyMCI+PHBhdGggZD0iTTIuNSAxNkw3IDEwLjVMMTAuNSAxMi41TDE3IDQuNSIgc3Ryb2tlPSIjMDAwIiBzdHJva2Utd2lkdGg9IjEuNiIgZmlsbD0ibm9uZSIgc3Ryb2tlLWxpbmVjYXA9InJvdW5kIiBzdHJva2UtbGluZWpvaW49InJvdW5kIi8+PGNpcmNsZSBjeD0iMi41IiBjeT0iMTYiIHI9IjEuOCIgZmlsbD0iIzAwMCIvPjxjaXJjbGUgY3g9IjciIGN5PSIxMC41IiByPSIxLjgiIGZpbGw9IiMwMDAiLz48Y2lyY2xlIGN4PSIxMC41IiBjeT0iMTIuNSIgcj0iMS44IiBmaWxsPSIjMDAwIi8+PGNpcmNsZSBjeD0iMTciIGN5PSI0LjUiIHI9IjEuOCIgZmlsbD0iIzAwMCIvPjwvc3ZnPg==', // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- base64 SVG data URI for admin menu icon
			56 // Analytics plugin zone (after Plugins, near Yoast/MonsterInsights).
		);

		if ( $has_conversions ) {
			add_submenu_page(
				$parent,
				__( 'Conversions', 'click-trail-handler' ),
				__( 'Conversions', 'click-trail-handler' ),
				Conversions_Page::CAPABILITY,
				Conversions_Page::PAGE_SLUG,
				array( Conversions_Page::class, 'render' )
			);
		}

		add_submenu_page(
			$parent,
			__( 'Link Builder', 'click-trail-handler' ),
			__( 'Link Builder', 'click-trail-handler' ),
			'manage_options',
			self::LINK_BUILDER_SLUG,
			array( $this, 'render_link_builder_page' )
		);

		add_submenu_page(
			$parent,
			__( 'Settings', 'click-trail-handler' ),
			__( 'Settings', 'click-trail-handler' ),
			'manage_options',
			'clicutcl-settings',
			array( $this, 'render_settings_app_page' )
		);

		add_submenu_page(
			$parent,
			__( 'Diagnostics', 'click-trail-handler' ),
			__( 'Diagnostics', 'click-trail-handler' ),
			'manage_options',
			'clicutcl-diagnostics',
			array( $this, 'diagnostics_page' )
		);

		add_submenu_page(
			$parent,
			__( 'Logs', 'click-trail-handler' ),
			__( 'Logs', 'click-trail-handler' ),
			'manage_options',
			'clicutcl-logs',
			array( $this, 'logs_page' )
		);
	}

	/**
	 * Slug of the top-level ClickTrail menu: Conversions, or Settings when the
	 * Conversions screen is not loaded.
	 *
	 * @return string
	 */
	public static function menu_parent_slug() {
		return class_exists( '\\CLICUTCL\\Admin\\Conversions_Page' ) ? Conversions_Page::PAGE_SLUG : 'clicutcl-settings';
	}

	/**
	 * Enqueue admin assets (conditional loading).
	 *
	 * @param string $hook Current admin page hook.
	 */
	public function enqueue_admin_assets( $hook ) {
		$is_plugin_screen      = strpos( (string) $hook, 'clicutcl' ) !== false;
		$is_site_health_screen = ( 'site-health.php' === $hook );
		$debug_until           = get_transient( 'clicutcl_debug_until' );
		$debug_active          = $debug_until && (int) $debug_until > time();

		// SiteHealth ping script should only run on plugin screens and Site Health.
		if ( ( $is_plugin_screen || $is_site_health_screen ) && current_user_can( 'manage_options' ) ) {
			wp_register_script(
				'clicutcl-admin-sitehealth',
				CLICUTCL_URL . 'assets/js/admin-sitehealth.js',
				array(),
				CLICUTCL_VERSION,
				\clicutcl_script_args( true, 'defer' )
			);
			wp_enqueue_script( 'clicutcl-admin-sitehealth' );
			wp_localize_script(
				'clicutcl-admin-sitehealth',
				'clicutclSiteHealth',
				array(
					'ajaxUrl' => admin_url( 'admin-ajax.php' ),
					'nonce'   => wp_create_nonce( 'clicutcl_sitehealth' ),
					'debug'   => (bool) $debug_active,
				)
			);
		}

		// Only load plugin admin CSS/diagnostics on plugin screens.
		if ( ! $is_plugin_screen ) {
			return;
		}

		wp_enqueue_style(
			'clicutcl-admin',
			CLICUTCL_URL . 'assets/css/admin.css',
			array(),
			CLICUTCL_VERSION
		);

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only routing context.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';

		// Dashboard visual layer (built from tools/admin-css); the setup wizard keeps admin.css only.
		if ( in_array( $page, array( 'clicutcl-settings', 'clicutcl-logs', 'clicutcl-diagnostics', 'clicutcl-conversions', self::LINK_BUILDER_SLUG ), true ) ) {
			wp_enqueue_style(
				'clicutcl-admin-refresh',
				CLICUTCL_URL . 'assets/css/admin-refresh.css',
				array( 'clicutcl-admin' ),
				CLICUTCL_VERSION
			);
		}

		if ( strpos( $hook, 'clicutcl-diagnostics' ) !== false ) {
			wp_register_script(
				'clicutcl-admin-diagnostics',
				CLICUTCL_URL . 'assets/js/admin-diagnostics.js',
				array(),
				CLICUTCL_VERSION,
				\clicutcl_script_args( true, 'defer' )
			);
			wp_enqueue_script( 'clicutcl-admin-diagnostics' );
			wp_localize_script(
				'clicutcl-admin-diagnostics',
				'clicutclDiagnostics',
				array(
					'ajaxUrl' => admin_url( 'admin-ajax.php' ),
					'nonce'   => wp_create_nonce( 'clicutcl_diag' ),
					'strings' => array(
						'testing'               => __( 'Testing...', 'click-trail-handler' ),
						'test_failed'           => __( 'Test failed', 'click-trail-handler' ),
						'clipboard_unavailable' => __( 'Clipboard unavailable', 'click-trail-handler' ),
						'copied'                => __( 'Copied', 'click-trail-handler' ),
						'copy_failed'           => __( 'Copy failed', 'click-trail-handler' ),
						'saving'                => __( 'Saving...', 'click-trail-handler' ),
						'failed'                => __( 'Failed', 'click-trail-handler' ),
						'disable_debug'         => __( 'Disable Debug', 'click-trail-handler' ),
						'enable_debug_window'   => __( 'Enable 15 Minutes', 'click-trail-handler' ),
						'confirm_purge'         => __( 'Purge local tracking data now? This cannot be undone.', 'click-trail-handler' ),
						'purging'               => __( 'Purging...', 'click-trail-handler' ),
						'purged'                => __( 'Purged', 'click-trail-handler' ),
						'purge_failed'          => __( 'Purge failed', 'click-trail-handler' ),
						'requeueing'            => __( 'Requeueing...', 'click-trail-handler' ),
						'requeued'              => __( 'Requeued', 'click-trail-handler' ),
						'requeue_failed'        => __( 'Retry failed', 'click-trail-handler' ),
						'running_scan'          => __( 'Scanning...', 'click-trail-handler' ),
						'scan_failed'           => __( 'Conflict scan failed.', 'click-trail-handler' ),
						/* translators: %s: HTTP status code. */
						'scan_nonce'            => __( 'HTTP %s: the security check failed (expired page or logged out). Reload this page and run the scan again.', 'click-trail-handler' ),
						/* translators: %s: HTTP status code. */
						'scan_no_action'        => __( 'HTTP %s: WordPress did not run the scan (response 0). Log in again and reload this page.', 'click-trail-handler' ),
						/* translators: %s: HTTP status code. */
						'scan_unexpected'       => __( 'HTTP %s: the server sent an unexpected response, often a PHP error page or a security plugin block.', 'click-trail-handler' ),
						/* translators: %s: number of seconds. */
						'scan_timeout'          => __( 'No response after %s seconds. The server may still be running the scan, or a proxy dropped the request.', 'click-trail-handler' ),
						'scan_network'          => __( 'admin-ajax.php could not be reached. A firewall, security plugin or browser extension may be blocking it.', 'click-trail-handler' ),
						'exporting'             => __( 'Preparing backup...', 'click-trail-handler' ),
						'export_failed'         => __( 'Backup export failed.', 'click-trail-handler' ),
						'importing'             => __( 'Importing backup...', 'click-trail-handler' ),
						'import_failed'         => __( 'Backup import failed.', 'click-trail-handler' ),
						'choose_backup'         => __( 'Choose a ClickTrail backup file first.', 'click-trail-handler' ),
						'confirm_import'        => __( 'Restore this ClickTrail backup now? Current settings will be replaced.', 'click-trail-handler' ),
						'looking_up'            => __( 'Looking up order...', 'click-trail-handler' ),
						'lookup_failed'         => __( 'Order lookup failed.', 'click-trail-handler' ),
						'wa_ref_looking_up'     => __( 'Looking up reference code...', 'click-trail-handler' ),
						'wa_ref_failed'         => __( 'Reference lookup failed.', 'click-trail-handler' ),
						'checking_readiness'    => __( 'Analyzing test payload...', 'click-trail-handler' ),
						'readiness_failed'      => __( 'Attribution readiness check failed.', 'click-trail-handler' ),
						'test_url_copied'       => __( 'Test URL copied.', 'click-trail-handler' ),
						'test_url_copy_failed'  => __( 'Test URL could not be copied.', 'click-trail-handler' ),
					),
				)
			);
		}

		// Unified settings app.
		if ( 'clicutcl-settings' === $page && current_user_can( 'manage_options' ) ) {
			wp_register_script(
				'clicutcl-admin-settings-app',
				CLICUTCL_URL . 'assets/js/admin-settings-app.js',
				array( 'wp-element', 'wp-components', 'wp-i18n' ),
				CLICUTCL_VERSION,
				\clicutcl_script_args( true, 'defer' )
			);
			wp_enqueue_script( 'clicutcl-admin-settings-app' );
			wp_set_script_translations(
				'clicutcl-admin-settings-app',
				'click-trail-handler',
				CLICUTCL_DIR . 'languages'
			);

			wp_localize_script(
				'clicutcl-admin-settings-app',
				'clicutclAdminSettingsConfig',
				$this->get_settings_app_config()
			);
		}

		// The link builder reuses the settings app script (same translations) with a minimal config:
		// it only needs the AJAX URL and the settings nonce for clicutcl_build_utm_link.
		if ( self::LINK_BUILDER_SLUG === $page && current_user_can( 'manage_options' ) ) {
			wp_register_script(
				'clicutcl-admin-settings-app',
				CLICUTCL_URL . 'assets/js/admin-settings-app.js',
				array( 'wp-element', 'wp-components', 'wp-i18n' ),
				CLICUTCL_VERSION,
				\clicutcl_script_args( true, 'defer' )
			);
			wp_enqueue_script( 'clicutcl-admin-settings-app' );
			wp_set_script_translations(
				'clicutcl-admin-settings-app',
				'click-trail-handler',
				CLICUTCL_DIR . 'languages'
			);
			wp_localize_script(
				'clicutcl-admin-settings-app',
				'clicutclAdminSettingsConfig',
				array(
					'view'      => 'link-builder',
					'ajaxUrl'   => admin_url( 'admin-ajax.php' ),
					'nonce'     => wp_create_nonce( 'clicutcl_admin_settings' ),
					'pageTitle' => __( 'ClickTrail', 'click-trail-handler' ),
				)
			);
		}
	}

	/**
	 * Render the unified settings app shell.
	 *
	 * @return void
	 */
	public function render_settings_app_page() {
		?>
		<div class="wrap clicktrail-settings-wrap">
			<div id="clicutcl-admin-settings-root"></div>
			<noscript>
				<div class="notice notice-warning">
					<p><?php esc_html_e( 'ClickTrail settings require JavaScript in wp-admin.', 'click-trail-handler' ); ?></p>
				</div>
			</noscript>
		</div>
		<?php
	}

	/**
	 * Render the UTM link builder shell. The settings app script mounts the builder.
	 *
	 * @return void
	 */
	public function render_link_builder_page() {
		?>
		<div class="wrap clicktrail-settings-wrap clicktrail-link-builder-wrap">
			<div id="clicutcl-link-builder-root"></div>
			<noscript>
				<div class="notice notice-warning">
					<p><?php esc_html_e( 'The ClickTrail link builder requires JavaScript in wp-admin.', 'click-trail-handler' ); ?></p>
				</div>
			</noscript>
		</div>
		<?php
	}

	/**
	 * Return tab definitions for the unified settings app.
	 *
	 * @return array<string, array<string, string>>
	 */
	private function get_settings_app_tabs() {
		return array(
			'capture'  => array(
				'label'       => __( 'Capture', 'click-trail-handler' ),
				'title'       => __( 'Capture', 'click-trail-handler' ),
				'description' => __( 'What ClickTrail keeps from each visit (campaign tags, ad click IDs, referrer), for how long, and across which of your domains.', 'click-trail-handler' ),
				'icon'        => 'dashicons-chart-area',
			),
			'forms'    => array(
				'label'       => __( 'Forms', 'click-trail-handler' ),
				'title'       => __( 'Forms', 'click-trail-handler' ),
				'description' => __( 'How campaign data reaches your form entries, plus WhatsApp links and signed webhooks from Calendly, HubSpot and Typeform.', 'click-trail-handler' ),
				'icon'        => 'dashicons-feedback',
			),
			'events'   => array(
				'label'       => __( 'Events', 'click-trail-handler' ),
				'title'       => __( 'Events', 'click-trail-handler' ),
				'description' => __( 'Browser events for Google Tag Manager, WooCommerce events, when a purchase or lead counts, and CRM lifecycle updates.', 'click-trail-handler' ),
				'icon'        => 'dashicons-share',
			),
			'privacy'  => array(
				'label'       => __( 'Privacy', 'click-trail-handler' ),
				'title'       => __( 'Privacy', 'click-trail-handler' ),
				'description' => __( 'Whether ClickTrail waits for consent before it stores campaign data, and which consent banner it listens to.', 'click-trail-handler' ),
				'icon'        => 'dashicons-shield',
			),
			'delivery' => array(
				'label'       => __( 'Delivery', 'click-trail-handler' ),
				'title'       => __( 'Delivery', 'click-trail-handler' ),
				'description' => __( 'Server-side sending to your own collector, delivery health, read-only access for scripts and agents, and advanced limits.', 'click-trail-handler' ),
				'icon'        => 'dashicons-cloud',
			),
		);
	}

	/**
	 * Resolve the active tab while preserving legacy URLs.
	 *
	 * @return array<string, mixed>
	 */
	private function resolve_settings_app_tab() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Admin page navigation does not require nonce.
		$raw_tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'capture';
		$aliases = array(
			'general'      => 'capture',
			'attribution'  => 'capture',
			'whatsapp'     => 'forms',
			'channels'     => 'forms',
			'gtm'          => 'events',
			'integrations' => 'events',
			'tracking'     => 'events',
			'trackingv2'   => 'events',
			'advanced'     => 'events',
			'server'       => 'delivery',
			'server-side'  => 'delivery',
			'consent'      => 'privacy',
			'destinations' => 'delivery',
		);
		$tabs    = $this->get_settings_app_tabs();
		$active  = isset( $aliases[ $raw_tab ] ) ? $aliases[ $raw_tab ] : $raw_tab;

		if ( ! isset( $tabs[ $active ] ) ) {
			$active = 'capture';
		}

		return array(
			'raw_tab'      => $raw_tab,
			'active_tab'   => $active,
			'used_legacy'  => isset( $aliases[ $raw_tab ] ),
			'migration_ui' => 'trackingv2' === $raw_tab,
		);
	}

	/**
	 * Build the localized config for the unified settings app.
	 *
	 * @return array<string, mixed>
	 */
	private function get_settings_app_config() {
		$resolved = $this->resolve_settings_app_tab();

		return array(
			'ajaxUrl'         => admin_url( 'admin-ajax.php' ),
			'nonce'           => wp_create_nonce( 'clicutcl_admin_settings' ),
			'pageTitle'       => __( 'ClickTrail', 'click-trail-handler' ),
			'activeTab'       => $resolved['active_tab'],
			'legacyTab'       => $resolved['raw_tab'],
			'migrationNotice' => $resolved['migration_ui']
				? __( 'These settings are now organized by capability. Browser events and destinations live under Events, consent under Privacy, and server-side transport under Delivery.', 'click-trail-handler' )
				: '',
			'tabs'            => $this->get_settings_app_tabs(),
			'registry'        => array(
				'adapters'     => $this->get_localized_adapter_choice_list(),
				'destinations' => $this->get_localized_destination_toggle_list(),
			),
			'settings'        => $this->get_unified_admin_settings(),
			'environment'     => array(
				'abilities_api' => Registrar::available(),
			),
		);
	}

	/**
	 * Return localized adapter options keyed by adapter value.
	 *
	 * @return array<string,string>
	 */
	protected function get_localized_adapter_options(): array {
		$options = array();
		foreach ( Feature_Registry::delivery_adapters() as $key => $adapter ) {
			$options[ sanitize_key( (string) $key ) ] = $this->translate_adapter_label( (string) $key, (string) ( $adapter['label'] ?? $key ) );
		}

		return $options;
	}

	/**
	 * Return localized adapter choices for JS clients.
	 *
	 * @return array<int,array<string,string>>
	 */
	protected function get_localized_adapter_choice_list(): array {
		$choices = array();
		foreach ( $this->get_localized_adapter_options() as $value => $label ) {
			$choices[] = array(
				'value' => $value,
				'label' => $label,
			);
		}

		return $choices;
	}

	/**
	 * Return localized destination toggles for JS clients.
	 *
	 * @return array<int,array<string,string>>
	 */
	protected function get_localized_destination_toggle_list(): array {
		$list = array();
		foreach ( Feature_Registry::destinations() as $key => $destination ) {
			$list[] = array(
				'key'           => sanitize_key( (string) $key ),
				'label'         => $this->translate_destination_label( (string) $key, (string) ( $destination['label'] ?? $key ) ),
				'support_level' => sanitize_key( (string) ( $destination['support_level'] ?? 'unknown' ) ),
			);
		}

		return $list;
	}

	/**
	 * Translate an adapter label by key.
	 *
	 * @param string $key Adapter key.
	 * @param string $fallback Fallback label.
	 * @return string
	 */
	protected function translate_adapter_label( string $key, string $fallback ): string {
		switch ( sanitize_key( $key ) ) {
			case 'generic':
				return __( 'Generic Collector', 'click-trail-handler' );
			case 'sgtm':
				return __( 'sGTM (Server GTM)', 'click-trail-handler' );
			case 'meta_capi':
				return __( 'Meta CAPI', 'click-trail-handler' );
			case 'google_ads':
				return __( 'Google Ads / GA4', 'click-trail-handler' );
			case 'linkedin_capi':
				return __( 'LinkedIn CAPI', 'click-trail-handler' );
			case 'pinterest_capi':
				return __( 'Pinterest Conversions API', 'click-trail-handler' );
			case 'tiktok_events_api':
				return __( 'TikTok Events API', 'click-trail-handler' );
			default:
				return sanitize_text_field( $fallback );
		}
	}

	/**
	 * Translate a destination label by key.
	 *
	 * @param string $key Destination key.
	 * @param string $fallback Fallback label.
	 * @return string
	 */
	protected function translate_destination_label( string $key, string $fallback ): string {
		switch ( sanitize_key( $key ) ) {
			case 'meta':
				return __( 'Meta', 'click-trail-handler' );
			case 'google':
				return __( 'Google', 'click-trail-handler' );
			case 'linkedin':
				return __( 'LinkedIn', 'click-trail-handler' );
			case 'reddit':
				return __( 'Reddit', 'click-trail-handler' );
			case 'pinterest':
				return __( 'Pinterest', 'click-trail-handler' );
			case 'tiktok':
				return __( 'TikTok', 'click-trail-handler' );
			default:
				return sanitize_text_field( $fallback );
		}
	}

	/**
	 * Return grouped settings data for the unified admin app.
	 *
	 * @return array<string, mixed>
	 */
	private function get_unified_admin_settings() {
		$attr_defaults     = $this->get_attribution_settings_defaults();
		$attr_options      = get_option( 'clicutcl_attribution_settings', array() );
		$attr_options      = is_array( $attr_options ) ? array_merge( $attr_defaults, $attr_options ) : $attr_defaults;
		$consent_settings  = ( new Consent_Mode_Settings() )->get();
		$gtm_settings      = ( new GTM_Settings() )->get();
		$tracking_settings = class_exists( 'CLICUTCL\\Tracking\\Settings' ) ? Tracking_Settings::get_for_admin() : Tracking_Settings::defaults();
		$server_effective  = Settings::get();
		$server_site       = get_option( Settings::OPTION_SITE, array() );
		$server_site       = is_array( $server_site ) ? $server_site : array();
		$server_network    = Settings::get_network();
		$has_network       = is_multisite() && ! empty( $server_network );
		$use_network       = $has_network ? ( ! isset( $server_site['use_network'] ) || 1 === (int) $server_site['use_network'] ) : false;
		$feature_flags     = isset( $tracking_settings['feature_flags'] ) && is_array( $tracking_settings['feature_flags'] ) ? $tracking_settings['feature_flags'] : array();
		$destinations      = isset( $tracking_settings['destinations'] ) && is_array( $tracking_settings['destinations'] ) ? $tracking_settings['destinations'] : array();
		$providers         = isset( $tracking_settings['external_forms']['providers'] ) && is_array( $tracking_settings['external_forms']['providers'] ) ? $tracking_settings['external_forms']['providers'] : array();
		$lifecycle         = isset( $tracking_settings['lifecycle']['crm_ingestion'] ) && is_array( $tracking_settings['lifecycle']['crm_ingestion'] ) ? $tracking_settings['lifecycle']['crm_ingestion'] : array();
		$security          = isset( $tracking_settings['security'] ) && is_array( $tracking_settings['security'] ) ? $tracking_settings['security'] : array();
		$diagnostics       = isset( $tracking_settings['diagnostics'] ) && is_array( $tracking_settings['diagnostics'] ) ? $tracking_settings['diagnostics'] : array();
		$dedup             = isset( $tracking_settings['dedup'] ) && is_array( $tracking_settings['dedup'] ) ? $tracking_settings['dedup'] : array();
		$cross_domain_on   = ! empty( $attr_options['enable_link_decoration'] ) || ! empty( $attr_options['enable_cross_domain_token'] );
		$providers_active  = false;

		foreach ( $providers as $provider_row ) {
			if ( ! empty( $provider_row['enabled'] ) ) {
				$providers_active = true;
				break;
			}
		}

		$forms_active      = ! empty( $attr_options['enable_js_injection'] ) || ! empty( $attr_options['enable_whatsapp'] ) || $providers_active;
		$events_active     = ! empty( $feature_flags['event_v2'] );
		$destination_state = array();

		foreach ( Feature_Registry::destinations() as $destination_key => $destination_row ) {
			$destination_key                       = sanitize_key( (string) $destination_key );
			$destination_state[ $destination_key ] = ! empty( $destinations[ $destination_key ]['enabled'] ) ? 1 : 0;
		}

		return array(
			'capture'         => array(
				'enabled'              => ! empty( $attr_options['enable_attribution'] ) ? 1 : 0,
				'retention_days'       => absint( $attr_options['cookie_days'] ?? 90 ),
				'cookie_scope'         => in_array( $attr_options['cookie_scope'] ?? 'host', Cookie_Scope::scopes(), true ) ? $attr_options['cookie_scope'] : 'host',
				'cookie_custom_domain' => (string) ( $attr_options['cookie_custom_domain'] ?? '' ),
				'cookie_reissue'       => ! empty( $attr_options['attribution_cookie_reissue'] ) ? 1 : 0,
				'purchase_trigger'     => Attribution_Settings::get_purchase_trigger( $attr_options ),
				'thank_you_lead'       => Attribution_Settings::get_thank_you_lead( $attr_options ),
				'ga4_measurement_id'   => (string) ( $attr_options['ga4_measurement_id'] ?? '' ),
				'decorate_links'       => ! empty( $attr_options['enable_link_decoration'] ) ? 1 : 0,
				'allowed_domains'      => $this->format_multiline_setting( $attr_options['link_allowed_domains'] ?? '' ),
				'embed_domains'        => $this->format_multiline_setting( $attr_options['embed_allowed_domains'] ?? '' ),
				'skip_signed_urls'     => ! empty( $attr_options['link_skip_signed'] ) ? 1 : 0,
				'pass_token'           => ! empty( $attr_options['enable_cross_domain_token'] ) ? 1 : 0,
			),
			'forms'           => array(
				'client_fallback'         => ! empty( $attr_options['enable_js_injection'] ) ? 1 : 0,
				'watch_dynamic_content'   => ! empty( $attr_options['inject_mutation_observer'] ) ? 1 : 0,
				'replace_existing_values' => ! empty( $attr_options['inject_overwrite'] ) ? 1 : 0,
				'observer_target'         => (string) ( $attr_options['inject_observer_target'] ?? 'body' ),
				'webhook_sources_enabled' => ! empty( $feature_flags['external_webhooks'] ) ? 1 : 0,
				'whatsapp'                => array(
					'enabled'            => ! empty( $attr_options['enable_whatsapp'] ) ? 1 : 0,
					'append_attribution' => ! empty( $attr_options['whatsapp_append_attribution'] ) ? 1 : 0,
				),
				'providers'               => array(
					'calendly' => array(
						'enabled' => ! empty( $providers['calendly']['enabled'] ) ? 1 : 0,
						'secret'  => isset( $providers['calendly']['secret'] ) ? (string) $providers['calendly']['secret'] : '',
					),
					'hubspot'  => array(
						'enabled' => ! empty( $providers['hubspot']['enabled'] ) ? 1 : 0,
						'secret'  => isset( $providers['hubspot']['secret'] ) ? (string) $providers['hubspot']['secret'] : '',
					),
					'typeform' => array(
						'enabled' => ! empty( $providers['typeform']['enabled'] ) ? 1 : 0,
						'secret'  => isset( $providers['typeform']['secret'] ) ? (string) $providers['typeform']['secret'] : '',
					),
				),
			),
			'events'          => array(
				'browser_pipeline'              => ! empty( $feature_flags['event_v2'] ) ? 1 : 0,
				'woocommerce_storefront_events' => ! empty( $feature_flags['woocommerce_storefront_events'] ) ? 1 : 0,
				'gtm_container_id'              => isset( $gtm_settings['container_id'] ) ? (string) $gtm_settings['container_id'] : '',
				'gtm_mode'                      => isset( $gtm_settings['mode'] ) ? (string) $gtm_settings['mode'] : 'standard',
				'gtm_tagging_server_url'        => isset( $gtm_settings['tagging_server_url'] ) ? (string) $gtm_settings['tagging_server_url'] : '',
				'gtm_first_party_script'        => ! empty( $gtm_settings['first_party_script'] ) ? 1 : 0,
				'gtm_custom_loader_enabled'     => ! empty( $gtm_settings['custom_loader_enabled'] ) ? 1 : 0,
				'gtm_custom_loader_url'         => isset( $gtm_settings['custom_loader_url'] ) ? (string) $gtm_settings['custom_loader_url'] : '',
				'woo_enhanced_datalayer'        => ! empty( $gtm_settings['woo_enhanced_datalayer'] ) ? 1 : 0,
				'woo_include_user_data'         => ! empty( $gtm_settings['woo_include_user_data'] ) ? 1 : 0,
				'destinations'                  => $destination_state,
				'lifecycle'                     => array(
					'accept_updates'   => ! empty( $feature_flags['lifecycle_ingestion'] ) ? 1 : 0,
					'endpoint_enabled' => ! empty( $lifecycle['enabled'] ) ? 1 : 0,
					'token'            => isset( $lifecycle['token'] ) ? (string) $lifecycle['token'] : '',
				),
			),
			'delivery'        => array(
				'server'     => array(
					'enabled'                  => ! empty( $server_effective['enabled'] ) ? 1 : 0,
					'endpoint_url'             => isset( $server_effective['endpoint_url'] ) ? (string) $server_effective['endpoint_url'] : '',
					'adapter'                  => isset( $server_effective['adapter'] ) ? (string) $server_effective['adapter'] : 'generic',
					'timeout'                  => absint( $server_effective['timeout'] ?? 5 ),
					'remote_failure_telemetry' => ! empty( $server_effective['remote_failure_telemetry'] ) ? 1 : 0,
					'use_network'              => $use_network ? 1 : 0,
					'has_network_defaults'     => $has_network ? 1 : 0,
				),
				'privacy'    => array(
					'enabled'        => ! empty( $consent_settings['enabled'] ) ? 1 : 0,
					'mode'           => isset( $consent_settings['mode'] ) ? (string) $consent_settings['mode'] : 'strict',
					'regions'        => $this->format_multiline_setting( $consent_settings['regions'] ?? array() ),
					'cmp_source'     => isset( $consent_settings['cmp_source'] ) ? (string) $consent_settings['cmp_source'] : 'auto',
					'cmp_timeout_ms' => absint( $consent_settings['cmp_timeout_ms'] ?? 3000 ),
				),
				'advanced'   => array(
					'use_native_adapters'      => ! empty( $feature_flags['connector_native'] ) ? 1 : 0,
					'store_event_diagnostics'  => ! empty( $feature_flags['diagnostics_v2'] ) ? 1 : 0,
					'encrypt_saved_secrets'    => ! empty( $security['encrypt_secrets_at_rest'] ) ? 1 : 0,
					'token_ttl_seconds'        => absint( $security['token_ttl_seconds'] ?? 0 ),
					'token_nonce_limit'        => absint( $security['token_nonce_limit'] ?? 0 ),
					'webhook_replay_window'    => absint( $security['webhook_replay_window'] ?? 0 ),
					'rate_limit_window'        => absint( $security['rate_limit_window'] ?? 0 ),
					'rate_limit_limit'         => absint( $security['rate_limit_limit'] ?? 0 ),
					'trusted_proxies'          => $this->format_multiline_setting( $security['trusted_proxies'] ?? array() ),
					'allowed_token_hosts'      => $this->format_multiline_setting( $security['allowed_token_hosts'] ?? array() ),
					'dispatch_buffer_size'     => absint( $diagnostics['dispatch_buffer_size'] ?? 20 ),
					'failure_flush_interval'   => absint( $diagnostics['failure_flush_interval'] ?? 10 ),
					'failure_bucket_retention' => absint( $diagnostics['failure_bucket_retention'] ?? 72 ),
					'dedup_ttl_seconds'        => absint( $dedup['ttl_seconds'] ?? 0 ),
				),
				'agents'     => array(
					'abilities_enabled' => ! empty( $feature_flags['abilities_enabled'] ) ? 1 : 0,
				),
				'operations' => $this->get_delivery_operations_summary(),
			),
			'status'          => array(
				array(
					'key'   => 'capture',
					'label' => __( 'Capture', 'click-trail-handler' ),
					'value' => ! empty( $attr_options['enable_attribution'] ) ? __( 'On', 'click-trail-handler' ) : __( 'Off', 'click-trail-handler' ),
					'tone'  => ! empty( $attr_options['enable_attribution'] ) ? 'success' : 'neutral',
				),
				array(
					'key'   => 'forms',
					'label' => __( 'Forms', 'click-trail-handler' ),
					'value' => $forms_active ? __( 'On', 'click-trail-handler' ) : __( 'Off', 'click-trail-handler' ),
					'tone'  => $forms_active ? 'success' : 'neutral',
				),
				array(
					'key'   => 'events',
					'label' => __( 'Events', 'click-trail-handler' ),
					'value' => $events_active ? __( 'On', 'click-trail-handler' ) : __( 'Off', 'click-trail-handler' ),
					'tone'  => $events_active ? 'success' : 'neutral',
				),
				array(
					'key'   => 'cross_domain',
					'label' => __( 'Cross-domain', 'click-trail-handler' ),
					'value' => $cross_domain_on ? __( 'On', 'click-trail-handler' ) : __( 'Off', 'click-trail-handler' ),
					'tone'  => $cross_domain_on ? 'info' : 'neutral',
				),
				array(
					'key'   => 'delivery',
					'label' => __( 'Delivery', 'click-trail-handler' ),
					'value' => ! empty( $server_effective['enabled'] ) ? __( 'On', 'click-trail-handler' ) : __( 'Off', 'click-trail-handler' ),
					'tone'  => ! empty( $server_effective['enabled'] ) ? 'success' : 'neutral',
				),
				array(
					'key'   => 'consent',
					'label' => __( 'Consent', 'click-trail-handler' ),
					'value' => ! empty( $consent_settings['enabled'] ) ? __( 'On', 'click-trail-handler' ) : __( 'Off', 'click-trail-handler' ),
					'tone'  => ! empty( $consent_settings['enabled'] ) ? 'success' : 'neutral',
				),
			),
			'setup_checklist' => $this->get_setup_checklist(
				$attr_options,
				$feature_flags,
				$consent_settings,
				$gtm_settings,
				$server_effective,
				$destination_state,
				$providers_active
			),
			'urls'            => array(
				'logs'        => admin_url( 'admin.php?page=clicutcl-logs' ),
				'diagnostics' => admin_url( 'admin.php?page=clicutcl-diagnostics' ),
				'settings'    => admin_url( 'admin.php?page=clicutcl-settings' ),
			),
		);
	}

	/**
	 * Build the read-only setup checklist shown above the unified settings app.
	 *
	 * @param array $attr_options Attribution settings.
	 * @param array $feature_flags Tracking feature flags.
	 * @param array $consent_settings Consent settings.
	 * @param array $gtm_settings GTM settings.
	 * @param array $server_effective Effective delivery settings.
	 * @param array $destination_state Destination toggle state.
	 * @param bool  $providers_active Whether any webhook provider is enabled.
	 * @return array<int,array<string,string>>
	 */
	private function get_setup_checklist(
		array $attr_options,
		array $feature_flags,
		array $consent_settings,
		array $gtm_settings,
		array $server_effective,
		array $destination_state,
		bool $providers_active
	): array {
		$link_decor_on = ! empty( $attr_options['enable_link_decoration'] );

		$capture_ready   = ! empty( $attr_options['enable_attribution'] );
		$forms_ready     = ! empty( $attr_options['enable_js_injection'] ) || ! empty( $attr_options['enable_whatsapp'] ) || $providers_active;
		$events_ready    = ! empty( $feature_flags['event_v2'] );
		$delivery_ready  = ! empty( $server_effective['enabled'] ) && ! empty( $server_effective['endpoint_url'] );
		$consent_enabled = ! empty( $consent_settings['enabled'] );
		$woo_installed   = class_exists( 'WooCommerce' );
		$woo_ready       = $woo_installed && ! empty( $feature_flags['woocommerce_storefront_events'] );

		// Detect WooCommerce checkout on a different host (subdomain or external domain).
		$wc_checkout_host = '';
		if ( $woo_installed && function_exists( 'wc_get_checkout_url' ) ) {
			$checkout_url    = wc_get_checkout_url();
			$parsed_checkout = wp_parse_url( $checkout_url, PHP_URL_HOST );
			$parsed_site     = wp_parse_url( home_url(), PHP_URL_HOST );
			if ( $parsed_checkout && $parsed_site && $parsed_checkout !== $parsed_site ) {
				$wc_checkout_host = (string) $parsed_checkout;
			}
		}
		$destination_count = count( array_filter( $destination_state ) );
		$sgtm_mode         = isset( $gtm_settings['mode'] ) ? sanitize_key( (string) $gtm_settings['mode'] ) : 'standard';
		$sgtm_ready        = 'sgtm' === $sgtm_mode
			&& ! empty( $gtm_settings['container_id'] )
			&& (
				! empty( $gtm_settings['tagging_server_url'] )
				|| ! empty( $gtm_settings['custom_loader_url'] )
			);

		return array(
			array(
				'key'            => 'capture',
				'label'          => __( 'Capture', 'click-trail-handler' ),
				'status'         => $capture_ready ? 'ready' : 'attention',
				'detail'         => $capture_ready
					? __( 'Attribution capture is enabled.', 'click-trail-handler' )
					: __( 'Turn on attribution capture before testing source continuity.', 'click-trail-handler' ),
				'target_tab'     => 'capture',
				'target_section' => 'capture-core',
			),
			array(
				'key'            => 'consent',
				'label'          => __( 'Consent Guidance', 'click-trail-handler' ),
				'status'         => $consent_enabled ? 'ready' : 'neutral',
				'detail'         => $consent_enabled
					? __( 'Consent mode is configured. Verify the selected CMP source before rollout.', 'click-trail-handler' )
					: __( 'Consent mode is off. Confirm this matches your regional rollout requirements.', 'click-trail-handler' ),
				'target_tab'     => 'privacy',
				'target_section' => 'delivery-privacy',
			),
			array(
				'key'            => 'forms',
				'label'          => __( 'Forms', 'click-trail-handler' ),
				'status'         => $forms_ready ? 'ready' : 'neutral',
				'detail'         => $forms_ready
					? __( 'Form capture helpers or providers are active.', 'click-trail-handler' )
					: __( 'Enable client fallback, WhatsApp, or provider hooks if forms are part of your attribution path.', 'click-trail-handler' ),
				'target_tab'     => 'forms',
				'target_section' => 'forms-onsite',
			),
			array(
				'key'            => 'events',
				'label'          => __( 'Events', 'click-trail-handler' ),
				'status'         => $events_ready ? 'ready' : 'attention',
				'detail'         => $events_ready
					? sprintf(
						/* translators: %d: enabled destination count. */
						__( 'Browser events are active. Enabled destinations: %d.', 'click-trail-handler' ),
						$destination_count
					)
					: __( 'Enable the browser event pipeline before relying on dataLayer and canonical intake.', 'click-trail-handler' ),
				'target_tab'     => 'events',
				'target_section' => 'events-core',
			),
			array(
				'key'            => 'delivery',
				'label'          => __( 'Delivery', 'click-trail-handler' ),
				'status'         => $delivery_ready ? 'ready' : ( ! empty( $server_effective['enabled'] ) ? 'attention' : 'neutral' ),
				'detail'         => $delivery_ready
					? __( 'Server-side delivery has an endpoint and is ready for endpoint tests.', 'click-trail-handler' )
					: ( ! empty( $server_effective['enabled'] )
						? __( 'Server-side delivery is on, but the collector URL still needs review.', 'click-trail-handler' )
						: __( 'Server-side delivery is off. Logs and Diagnostics still work for local checks.', 'click-trail-handler' ) ),
				'target_tab'     => 'delivery',
				'target_section' => 'delivery-server',
			),
			array(
				'key'            => 'sgtm',
				'label'          => __( 'sGTM', 'click-trail-handler' ),
				'status'         => $sgtm_ready ? 'ready' : ( 'sgtm' === $sgtm_mode ? 'attention' : 'neutral' ),
				'detail'         => $sgtm_ready
					? __( 'sGTM mode has a web container plus a tagging server or custom loader path configured.', 'click-trail-handler' )
					: ( 'sgtm' === $sgtm_mode
						? __( 'sGTM mode is on. Add the tagging server URL or a custom loader path before preview testing.', 'click-trail-handler' )
						: __( 'Standard GTM loading is active. Enable sGTM mode when you want first-party script delivery or custom loader support.', 'click-trail-handler' ) ),
				'target_tab'     => 'events',
				'target_section' => 'events-sgtm-wizard',
			),
			array(
				'key'            => 'woo',
				'label'          => __( 'Woo', 'click-trail-handler' ),
				'status'         => $woo_ready ? 'ready' : ( $woo_installed ? 'neutral' : 'disabled' ),
				'detail'         => $woo_ready
					? __( 'WooCommerce storefront events and order delivery helpers are ready.', 'click-trail-handler' )
					: ( $woo_installed
						? __( 'WooCommerce is active. Enable storefront events when you want list, product, cart, and checkout signals.', 'click-trail-handler' )
						: __( 'WooCommerce is not active on this site.', 'click-trail-handler' ) ),
				'target_tab'     => 'events',
				'target_section' => 'events-woocommerce',
			),
			array(
				'key'            => 'cross_domain_decoration',
				'label'          => __( 'Cross-domain', 'click-trail-handler' ),
				'status'         => $link_decor_on ? 'ready' : ( '' !== $wc_checkout_host ? 'attention' : 'neutral' ),
				'detail'         => $link_decor_on
					? __( 'Link decoration is active. Attribution carries across subdomains automatically. Add destination domains in the allowed list only if your checkout is on a fully separate domain. Note: external payment providers (Stripe, PayPal, Mollie) cannot be decorated. WooCommerce orders keep their attribution because it is saved on the order before the payment redirect, and returns from payment domains do not overwrite the last touch. Add the same payment domains to unwanted referrals in GA4.', 'click-trail-handler' )
					: ( '' !== $wc_checkout_host
						/* translators: %s: WooCommerce checkout hostname detected on a different subdomain. */
						? sprintf( __( 'Your WooCommerce checkout is on %s. Turn on Decorate outgoing links under Settings > Capture > Cross-domain attribution to carry attribution through the subdomain hop.', 'click-trail-handler' ), esc_html( $wc_checkout_host ) )
						: __( 'Cross-domain link decoration is off. Turn on Decorate outgoing links under Settings > Capture > Cross-domain attribution if your funnel spans multiple domains or subdomains.', 'click-trail-handler' ) ),
				'target_tab'     => 'capture',
				'target_section' => 'capture-cross-domain',
			),
		);
	}

	/**
	 * Return a lightweight delivery operations snapshot for the Delivery tab.
	 *
	 * @return array<string, mixed>
	 */
	private function get_delivery_operations_summary() {
		$last_error = get_transient( 'clicutcl_last_error' );
		if ( ! is_array( $last_error ) ) {
			$last_error = get_option( 'clicutcl_last_error', array() );
		}

		$dispatches = get_transient( 'clicutcl_dispatch_buffer' );
		if ( ! is_array( $dispatches ) ) {
			$dispatches = get_option( 'clicutcl_dispatch_log', array() );
		}
		$dispatches = is_array( $dispatches ) ? array_values( $dispatches ) : array();

		if ( ! empty( $dispatches ) ) {
			usort(
				$dispatches,
				static function ( $left, $right ) {
					return (int) ( $right['time'] ?? 0 ) <=> (int) ( $left['time'] ?? 0 );
				}
			);
		}

		$latest_dispatch = ! empty( $dispatches ) ? $dispatches[0] : array();
		$latest_time     = isset( $latest_dispatch['time'] ) ? absint( $latest_dispatch['time'] ) : 0;
		$latest_http     = isset( $latest_dispatch['http_status'] ) ? absint( $latest_dispatch['http_status'] ) : 0;
		$queue_stats     = class_exists( 'CLICUTCL\\Server_Side\\Queue' ) ? Queue::get_stats() : array();
		$failure_buckets = Dispatcher::get_failure_telemetry();
		$failure_total   = 0;
		$debug_until     = get_transient( 'clicutcl_debug_until' );
		$debug_active    = $debug_until && (int) $debug_until > time();

		foreach ( $failure_buckets as $bucket ) {
			$failure_total += absint( $bucket['total'] ?? 0 );
		}

		return array(
			'queue_pending'        => absint( $queue_stats['pending'] ?? 0 ),
			'queue_due_now'        => absint( $queue_stats['due_now'] ?? 0 ),
			'last_error_code'      => isset( $last_error['code'] ) ? sanitize_key( (string) $last_error['code'] ) : '',
			'last_error_message'   => isset( $last_error['message'] ) ? sanitize_text_field( (string) $last_error['message'] ) : '',
			'last_error_time'      => isset( $last_error['time'] ) ? date_i18n( 'Y-m-d H:i:s', (int) $last_error['time'] ) : '',
			'latest_dispatch'      => $latest_http ? sprintf( 'HTTP %d', $latest_http ) : ( $latest_dispatch['status'] ?? __( 'No attempts yet', 'click-trail-handler' ) ),
			'latest_dispatch_time' => $latest_time
				? sprintf(
					/* translators: %s: relative time. */
					__( '%s ago', 'click-trail-handler' ),
					human_time_diff( $latest_time, time() )
				)
				: __( 'No delivery attempts recorded.', 'click-trail-handler' ),
			'failure_total'        => $failure_total,
			'debug_active'         => $debug_active ? 1 : 0,
			'debug_until'          => $debug_active ? date_i18n( 'Y-m-d H:i:s', (int) $debug_until ) : '',
		);
	}

	/**
	 * Normalize list-style settings into newline separated strings.
	 *
	 * @param mixed $value Raw list value.
	 * @return string
	 */
	private function format_multiline_setting( $value ) {
		if ( is_array( $value ) ) {
			$value = implode( "\n", array_filter( array_map( 'trim', array_map( 'strval', $value ) ) ) );
		}

		$value = str_replace( ',', "\n", (string) $value );
		$lines = preg_split( '/[\r\n]+/', $value );
		$lines = is_array( $lines ) ? array_filter( array_map( 'trim', $lines ) ) : array();

		return implode( "\n", $lines );
	}

	/**
	 * Save the grouped admin settings payload back into the existing option stores.
	 *
	 * A field the payload leaves out keeps its stored value, so a client may send only the fields it
	 * changes. A field it sends is saved even when it is false, 0 or ''.
	 *
	 * @param array $payload Settings payload.
	 * @return array<string, mixed>
	 */
	private function save_unified_admin_settings( $payload ) {
		$payload             = is_array( $payload ) ? $payload : array();
		$capture             = isset( $payload['capture'] ) && is_array( $payload['capture'] ) ? $payload['capture'] : array();
		$forms               = isset( $payload['forms'] ) && is_array( $payload['forms'] ) ? $payload['forms'] : array();
		$events              = isset( $payload['events'] ) && is_array( $payload['events'] ) ? $payload['events'] : array();
		$delivery            = isset( $payload['delivery'] ) && is_array( $payload['delivery'] ) ? $payload['delivery'] : array();
		$delivery_server     = isset( $delivery['server'] ) && is_array( $delivery['server'] ) ? $delivery['server'] : array();
		$delivery_privacy    = isset( $delivery['privacy'] ) && is_array( $delivery['privacy'] ) ? $delivery['privacy'] : array();
		$delivery_advanced   = isset( $delivery['advanced'] ) && is_array( $delivery['advanced'] ) ? $delivery['advanced'] : array();
		$delivery_agents     = isset( $delivery['agents'] ) && is_array( $delivery['agents'] ) ? $delivery['agents'] : array();
		$forms_whatsapp      = isset( $forms['whatsapp'] ) && is_array( $forms['whatsapp'] ) ? $forms['whatsapp'] : array();
		$forms_providers     = isset( $forms['providers'] ) && is_array( $forms['providers'] ) ? $forms['providers'] : array();
		$events_destinations = isset( $events['destinations'] ) && is_array( $events['destinations'] ) ? $events['destinations'] : array();
		$events_lifecycle    = isset( $events['lifecycle'] ) && is_array( $events['lifecycle'] ) ? $events['lifecycle'] : array();
		$gtm_current         = ( new GTM_Settings() )->get();

		$tracking_destinations = array();
		foreach ( Feature_Registry::destinations() as $destination_key => $destination_row ) {
			$destination_key = sanitize_key( (string) $destination_key );
			if ( ! array_key_exists( $destination_key, $events_destinations ) ) {
				continue;
			}
			$tracking_destinations[ $destination_key ] = array(
				'enabled' => ! empty( $events_destinations[ $destination_key ] ) ? 1 : 0,
			);
		}

		$tracking_providers = array();
		foreach ( array( 'calendly', 'hubspot', 'typeform' ) as $provider ) {
			$provider_row                    = isset( $forms_providers[ $provider ] ) && is_array( $forms_providers[ $provider ] ) ? $forms_providers[ $provider ] : array();
			$tracking_providers[ $provider ] = $this->sent_fields(
				array(
					'enabled' => array( $provider_row, 'enabled', ! empty( $provider_row['enabled'] ) ? 1 : 0 ),
					'secret'  => array( $provider_row, 'secret', isset( $provider_row['secret'] ) ? (string) $provider_row['secret'] : '' ),
				)
			);
		}

		$attr_input = $this->sent_fields(
			array(
				'enable_attribution'          => array( $capture, 'enabled', ! empty( $capture['enabled'] ) ? 1 : 0 ),
				'cookie_days'                 => array( $capture, 'retention_days', $capture['retention_days'] ?? 90 ),
				'cookie_scope'                => array( $capture, 'cookie_scope', $capture['cookie_scope'] ?? 'host' ),
				'cookie_custom_domain'        => array( $capture, 'cookie_custom_domain', $capture['cookie_custom_domain'] ?? '' ),
				'attribution_cookie_reissue'  => array( $capture, 'cookie_reissue', ! empty( $capture['cookie_reissue'] ) ? 1 : 0 ),
				'enable_link_decoration'      => array( $capture, 'decorate_links', ! empty( $capture['decorate_links'] ) ? 1 : 0 ),
				'link_allowed_domains'        => array( $capture, 'allowed_domains', $capture['allowed_domains'] ?? '' ),
				'embed_allowed_domains'       => array( $capture, 'embed_domains', $capture['embed_domains'] ?? '' ),
				'link_skip_signed'            => array( $capture, 'skip_signed_urls', ! empty( $capture['skip_signed_urls'] ) ? 1 : 0 ),
				'enable_cross_domain_token'   => array( $capture, 'pass_token', ! empty( $capture['pass_token'] ) ? 1 : 0 ),
				'enable_js_injection'         => array( $forms, 'client_fallback', ! empty( $forms['client_fallback'] ) ? 1 : 0 ),
				'inject_mutation_observer'    => array( $forms, 'watch_dynamic_content', ! empty( $forms['watch_dynamic_content'] ) ? 1 : 0 ),
				'inject_overwrite'            => array( $forms, 'replace_existing_values', ! empty( $forms['replace_existing_values'] ) ? 1 : 0 ),
				'inject_observer_target'      => array( $forms, 'observer_target', $forms['observer_target'] ?? 'body' ),
				'enable_whatsapp'             => array( $forms_whatsapp, 'enabled', ! empty( $forms_whatsapp['enabled'] ) ? 1 : 0 ),
				'whatsapp_append_attribution' => array( $forms_whatsapp, 'append_attribution', ! empty( $forms_whatsapp['append_attribution'] ) ? 1 : 0 ),
				'purchase_trigger'            => array( $capture, 'purchase_trigger', $capture['purchase_trigger'] ?? null ),
				'thank_you_lead'              => array( $capture, 'thank_you_lead', $capture['thank_you_lead'] ?? null ),
				'ga4_measurement_id'          => array( $capture, 'ga4_measurement_id', $capture['ga4_measurement_id'] ?? null ),
			)
		);
		update_option( 'clicutcl_attribution_settings', $this->sanitize_settings( $attr_input ), false );

		$consent_fields = array(
			'enabled'        => array( $delivery_privacy, 'enabled', ! empty( $delivery_privacy['enabled'] ) ? 1 : 0 ),
			'mode'           => array( $delivery_privacy, 'mode', $delivery_privacy['mode'] ?? 'strict' ),
			'regions'        => array( $delivery_privacy, 'regions', $delivery_privacy['regions'] ?? '' ),
			'cmp_source'     => array( $delivery_privacy, 'cmp_source', $delivery_privacy['cmp_source'] ?? 'auto' ),
			'cmp_timeout_ms' => array( $delivery_privacy, 'cmp_timeout_ms', $delivery_privacy['cmp_timeout_ms'] ?? 3000 ),
		);
		// The consent sanitiser resets most fields missing from its input, so an unsent field is passed its stored value.
		$consent_current = ( new Consent_Mode_Settings() )->get();
		$consent_input   = array_merge(
			array_intersect_key( is_array( $consent_current ) ? $consent_current : array(), $consent_fields ),
			$this->sent_fields( $consent_fields )
		);
		update_option( Consent_Mode_Settings::OPTION, sanitize_option( Consent_Mode_Settings::OPTION, $consent_input ), false );

		$gtm_input = $this->sent_fields(
			array(
				'container_id'           => array( $events, 'gtm_container_id', isset( $events['gtm_container_id'] ) ? (string) $events['gtm_container_id'] : '' ),
				'mode'                   => array( $events, 'gtm_mode', isset( $events['gtm_mode'] ) ? (string) $events['gtm_mode'] : 'standard' ),
				'tagging_server_url'     => array( $events, 'gtm_tagging_server_url', isset( $events['gtm_tagging_server_url'] ) ? (string) $events['gtm_tagging_server_url'] : '' ),
				'first_party_script'     => array( $events, 'gtm_first_party_script', ! empty( $events['gtm_first_party_script'] ) ? 1 : 0 ),
				'custom_loader_enabled'  => array( $events, 'gtm_custom_loader_enabled', ! empty( $events['gtm_custom_loader_enabled'] ) ? 1 : 0 ),
				'custom_loader_url'      => array( $events, 'gtm_custom_loader_url', isset( $events['gtm_custom_loader_url'] ) ? (string) $events['gtm_custom_loader_url'] : '' ),
				'woo_enhanced_datalayer' => array( $events, 'woo_enhanced_datalayer', ! empty( $events['woo_enhanced_datalayer'] ) ? 1 : 0 ),
				'woo_include_user_data'  => array( $events, 'woo_include_user_data', ! empty( $events['woo_include_user_data'] ) ? 1 : 0 ),
			)
		);
		update_option( GTM_Settings::OPTION, GTM_Settings::sanitize( $gtm_input, is_array( $gtm_current ) ? $gtm_current : array() ), false );

		$server_current = get_option( Settings::OPTION_SITE, array() );
		$server_current = is_array( $server_current ) ? $server_current : array();
		$server_network = Settings::get_network();
		// An unsent use_network keeps the stored choice: a site option without the key follows the network, as in Settings::get().
		$follow_network = array_key_exists( 'use_network', $delivery_server )
			? ! empty( $delivery_server['use_network'] )
			: ( ! isset( $server_current['use_network'] ) || 1 === (int) $server_current['use_network'] );
		$use_network    = is_multisite() && ! empty( $server_network ) && $follow_network;
		if ( $use_network ) {
			$server_input                = $server_current;
			$server_input['use_network'] = 1;
		} else {
			// The server-side sanitiser reads a missing enabled or telemetry flag as off (unchecked boxes of the
			// network settings form), so an unsent flag is passed its stored value.
			$server_input = array_merge(
				array_intersect_key( $server_current, array_flip( array( 'enabled', 'remote_failure_telemetry' ) ) ),
				$this->sent_fields(
					array(
						'enabled'                  => array( $delivery_server, 'enabled', ! empty( $delivery_server['enabled'] ) ? 1 : 0 ),
						'endpoint_url'             => array( $delivery_server, 'endpoint_url', isset( $delivery_server['endpoint_url'] ) ? (string) $delivery_server['endpoint_url'] : '' ),
						'adapter'                  => array( $delivery_server, 'adapter', isset( $delivery_server['adapter'] ) ? (string) $delivery_server['adapter'] : 'generic' ),
						'timeout'                  => array( $delivery_server, 'timeout', $delivery_server['timeout'] ?? 5 ),
						'remote_failure_telemetry' => array( $delivery_server, 'remote_failure_telemetry', ! empty( $delivery_server['remote_failure_telemetry'] ) ? 1 : 0 ),
						'use_network'              => array( $delivery_server, 'use_network', ! empty( $delivery_server['use_network'] ) ? 1 : 0 ),
					)
				)
			);
		}
		update_option( Settings::OPTION_SITE, $this->sanitize_server_side_settings( $server_input ), false );

		$tracking_input = array(
			'feature_flags'  => $this->sent_fields(
				array(
					'event_v2'                      => array( $events, 'browser_pipeline', ! empty( $events['browser_pipeline'] ) ? 1 : 0 ),
					'woocommerce_storefront_events' => array( $events, 'woocommerce_storefront_events', ! empty( $events['woocommerce_storefront_events'] ) ? 1 : 0 ),
					'external_webhooks'             => array( $forms, 'webhook_sources_enabled', ! empty( $forms['webhook_sources_enabled'] ) ? 1 : 0 ),
					'connector_native'              => array( $delivery_advanced, 'use_native_adapters', ! empty( $delivery_advanced['use_native_adapters'] ) ? 1 : 0 ),
					'diagnostics_v2'                => array( $delivery_advanced, 'store_event_diagnostics', ! empty( $delivery_advanced['store_event_diagnostics'] ) ? 1 : 0 ),
					'lifecycle_ingestion'           => array( $events_lifecycle, 'accept_updates', ! empty( $events_lifecycle['accept_updates'] ) ? 1 : 0 ),
					'abilities_enabled'             => array( $delivery_agents, 'abilities_enabled', ! empty( $delivery_agents['abilities_enabled'] ) ? 1 : 0 ),
				)
			),
			'destinations'   => array(
				...$tracking_destinations,
			),
			'external_forms' => array(
				'providers' => $tracking_providers,
			),
			'lifecycle'      => array(
				'crm_ingestion' => $this->sent_fields(
					array(
						'enabled' => array( $events_lifecycle, 'endpoint_enabled', ! empty( $events_lifecycle['endpoint_enabled'] ) ? 1 : 0 ),
						'token'   => array( $events_lifecycle, 'token', isset( $events_lifecycle['token'] ) ? (string) $events_lifecycle['token'] : '' ),
					)
				),
			),
			'security'       => $this->sent_fields(
				array(
					'token_ttl_seconds'       => array( $delivery_advanced, 'token_ttl_seconds', $delivery_advanced['token_ttl_seconds'] ?? 0 ),
					'token_nonce_limit'       => array( $delivery_advanced, 'token_nonce_limit', $delivery_advanced['token_nonce_limit'] ?? 0 ),
					'webhook_replay_window'   => array( $delivery_advanced, 'webhook_replay_window', $delivery_advanced['webhook_replay_window'] ?? 0 ),
					'rate_limit_window'       => array( $delivery_advanced, 'rate_limit_window', $delivery_advanced['rate_limit_window'] ?? 0 ),
					'rate_limit_limit'        => array( $delivery_advanced, 'rate_limit_limit', $delivery_advanced['rate_limit_limit'] ?? 0 ),
					'trusted_proxies'         => array( $delivery_advanced, 'trusted_proxies', $delivery_advanced['trusted_proxies'] ?? '' ),
					'allowed_token_hosts'     => array( $delivery_advanced, 'allowed_token_hosts', $delivery_advanced['allowed_token_hosts'] ?? '' ),
					'encrypt_secrets_at_rest' => array( $delivery_advanced, 'encrypt_saved_secrets', ! empty( $delivery_advanced['encrypt_saved_secrets'] ) ? 1 : 0 ),
				)
			),
			'diagnostics'    => $this->sent_fields(
				array(
					'dispatch_buffer_size'     => array( $delivery_advanced, 'dispatch_buffer_size', $delivery_advanced['dispatch_buffer_size'] ?? 20 ),
					'failure_flush_interval'   => array( $delivery_advanced, 'failure_flush_interval', $delivery_advanced['failure_flush_interval'] ?? 10 ),
					'failure_bucket_retention' => array( $delivery_advanced, 'failure_bucket_retention', $delivery_advanced['failure_bucket_retention'] ?? 72 ),
				)
			),
			'dedup'          => $this->sent_fields(
				array(
					'ttl_seconds' => array( $delivery_advanced, 'dedup_ttl_seconds', $delivery_advanced['dedup_ttl_seconds'] ?? ( 7 * DAY_IN_SECONDS ) ),
				)
			),
		);
		update_option( Tracking_Settings::OPTION, Tracking_Settings::sanitize( $tracking_input ), false );

		return $this->get_unified_admin_settings();
	}

	/**
	 * Keep the option fields whose payload key the client sent.
	 *
	 * An unsent field is left out, so the option sanitiser keeps its stored value. A sent field is kept
	 * whatever its value.
	 *
	 * @param array<string, array{0: array<mixed>, 1: string, 2: mixed}> $fields Option key => array( payload group, payload key, value to save when sent ).
	 * @return array<string, mixed>
	 */
	private function sent_fields( array $fields ): array {
		$sent = array();
		foreach ( $fields as $option_key => $field ) {
			if ( array_key_exists( $field[1], $field[0] ) ) {
				$sent[ $option_key ] = $field[2];
			}
		}

		return $sent;
	}

	/**
	 * Sanitizes the attribution settings against the canonical schema.
	 *
	 * @param array $input Raw settings input submitted by the user.
	 * @return array Sanitized settings merged with defaults and current values.
	 */
	public function sanitize_settings( $input ) {
		$current  = get_option( 'clicutcl_attribution_settings', array() );
		$defaults = $this->get_attribution_settings_defaults();
		if ( ! current_user_can( 'manage_options' ) ) {
			return is_array( $current ) ? array_merge( $defaults, $current ) : $defaults;
		}

		$input   = $this->normalize_settings_input( $input );
		$schema  = $this->get_attribution_settings_schema();
		$current = is_array( $current ) ? $current : array();
		$merged  = array_merge( $defaults, $current );

		foreach ( $schema as $key => $rule ) {
			if ( ! array_key_exists( $key, $input ) ) {
				continue;
			}

			$sanitizer = isset( $rule['sanitize'] ) ? $rule['sanitize'] : null;
			if ( is_callable( $sanitizer ) ) {
				$merged[ $key ] = call_user_func( $sanitizer, $input[ $key ] );
			}
		}

		// A custom cookie domain must be a usable suffix of this site's host, else fall back to host-only.
		if ( Cookie_Scope::SCOPE_CUSTOM === $merged['cookie_scope'] ) {
			$resolved = Cookie_Scope::resolve( Cookie_Scope::SCOPE_CUSTOM, (string) $merged['cookie_custom_domain'], (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
			if ( 'ok' !== $resolved['reason'] ) {
				$merged['cookie_scope'] = Cookie_Scope::SCOPE_HOST;
				if ( function_exists( 'add_settings_error' ) ) {
					add_settings_error(
						'clicutcl_attribution_settings',
						'clicutcl_cookie_custom_domain_invalid',
						__( 'The custom cookie domain must be a parent domain of this site and not a public suffix. Cookies stay host-only.', 'click-trail-handler' ),
						'error'
					);
				}
			}
		}

		return $merged;
	}

	/**
	 * Canonical schema for clicutcl_attribution_settings.
	 *
	 * @return array
	 */
	private function get_attribution_settings_schema() {
		return array(
			'enable_attribution'          => array(
				'default'  => 1,
				'sanitize' => array( $this, 'sanitize_toggle' ),
			),
			'cookie_days'                 => array(
				'default'  => 90,
				'sanitize' => array( $this, 'sanitize_cookie_days' ),
			),
			'cookie_scope'                => array(
				'default'  => 'host',
				'sanitize' => array( $this, 'sanitize_cookie_scope' ),
			),
			'cookie_custom_domain'        => array(
				'default'  => '',
				'sanitize' => array( $this, 'sanitize_cookie_custom_domain' ),
			),
			'attribution_cookie_reissue'  => array(
				'default'  => 0,
				'sanitize' => array( $this, 'sanitize_toggle' ),
			),
			// Legacy defaults: an existing install keeps today's behaviour; only a fresh install is seeded `paid` / `never`.
			'purchase_trigger'            => array(
				'default'  => Attribution_Settings::PURCHASE_TRIGGER_THANKYOU,
				'sanitize' => array( $this, 'sanitize_purchase_trigger' ),
			),
			'thank_you_lead'              => array(
				'default'  => Attribution_Settings::THANK_YOU_LEAD_ALWAYS,
				'sanitize' => array( $this, 'sanitize_thank_you_lead' ),
			),
			'ga4_measurement_id'          => array(
				'default'  => '',
				'sanitize' => array( $this, 'sanitize_ga4_measurement_ids' ),
			),
			'enable_js_injection'         => array(
				'default'  => 1,
				'sanitize' => array( $this, 'sanitize_toggle' ),
			),
			'inject_overwrite'            => array(
				'default'  => 0,
				'sanitize' => array( $this, 'sanitize_toggle' ),
			),
			'inject_mutation_observer'    => array(
				'default'  => 1,
				'sanitize' => array( $this, 'sanitize_toggle' ),
			),
			'inject_observer_target'      => array(
				'default'  => 'body',
				'sanitize' => array( $this, 'sanitize_observer_target' ),
			),
			'enable_link_decoration'      => array(
				'default'  => 0,
				'sanitize' => array( $this, 'sanitize_toggle' ),
			),
			'link_allowed_domains'        => array(
				'default'  => '',
				'sanitize' => array( $this, 'sanitize_domains_csv' ),
			),
			'embed_allowed_domains'       => array(
				'default'  => '',
				'sanitize' => array( $this, 'sanitize_domains_csv' ),
			),
			'link_skip_signed'            => array(
				'default'  => 1,
				'sanitize' => array( $this, 'sanitize_toggle' ),
			),
			'enable_cross_domain_token'   => array(
				'default'  => 0,
				'sanitize' => array( $this, 'sanitize_toggle' ),
			),
			'enable_whatsapp'             => array(
				'default'  => 1,
				'sanitize' => array( $this, 'sanitize_toggle' ),
			),
			'whatsapp_append_attribution' => array(
				'default'  => 0,
				'sanitize' => array( $this, 'sanitize_toggle' ),
			),
			// Backward compatibility for legacy keys still read in some installs.
			'enable_consent_banner'       => array(
				'default'  => 0,
				'sanitize' => array( $this, 'sanitize_toggle' ),
			),
			'require_consent'             => array(
				'default'  => 1,
				'sanitize' => array( $this, 'sanitize_toggle' ),
			),
			'consent_mode_region'         => array(
				'default'  => '',
				'sanitize' => 'sanitize_text_field',
			),
		);
	}

	/**
	 * Return the canonical defaults for clicutcl_attribution_settings.
	 *
	 * @return array<string, mixed>
	 */
	private function get_attribution_settings_defaults() {
		$defaults = array();
		$schema   = $this->get_attribution_settings_schema();

		foreach ( $schema as $key => $rule ) {
			$defaults[ $key ] = isset( $rule['default'] ) ? $rule['default'] : '';
		}

		return $defaults;
	}

	/**
	 * Normalize posted settings payload into scalar values the schema expects.
	 *
	 * @param mixed $input Raw input.
	 * @return array<string, mixed>
	 */
	private function normalize_settings_input( $input ) {
		if ( ! is_array( $input ) ) {
			return array();
		}

		$normalized = array();

		foreach ( $input as $key => $value ) {
			if ( is_array( $value ) ) {
				$candidate = end( $value );
				$value     = false !== $candidate ? $candidate : '';
			}

			$normalized[ $key ] = $value;
		}

		return $normalized;
	}

	/**
	 * Sanitize checkbox/toggle values to 0|1.
	 *
	 * @param mixed $value Raw input.
	 * @return int
	 */
	private function sanitize_toggle( $value ) {
		if ( is_array( $value ) || is_object( $value ) ) {
			return 0;
		}

		$parsed = filter_var( $value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE );

		return true === $parsed ? 1 : 0;
	}

	/**
	 * Sanitize cookie retention days.
	 *
	 * @param mixed $value Raw input.
	 * @return int
	 */
	private function sanitize_cookie_days( $value ) {
		$days = absint( $value );
		if ( $days < 1 ) {
			$days = 90;
		}

		return min( 3650, $days );
	}

	/**
	 * Sanitize the cookie scope selector.
	 *
	 * @param mixed $value Raw input.
	 * @return string
	 */
	private function sanitize_cookie_scope( $value ) {
		$value = is_scalar( $value ) ? strtolower( trim( (string) $value ) ) : '';

		return in_array( $value, Cookie_Scope::scopes(), true ) ? $value : Cookie_Scope::SCOPE_HOST;
	}

	/**
	 * Sanitize `purchase_trigger`; anything unknown falls back to the legacy `thankyou`.
	 *
	 * @param mixed $value Raw input.
	 * @return string
	 */
	private function sanitize_purchase_trigger( $value ) {
		$value = is_scalar( $value ) ? strtolower( trim( (string) $value ) ) : '';

		return Attribution_Settings::get_purchase_trigger( array( 'purchase_trigger' => $value ) );
	}

	/**
	 * Sanitize `thank_you_lead`; anything unknown falls back to the legacy `always`.
	 *
	 * @param mixed $value Raw input.
	 * @return string
	 */
	private function sanitize_thank_you_lead( $value ) {
		$value = is_scalar( $value ) ? strtolower( trim( (string) $value ) ) : '';

		return Attribution_Settings::get_thank_you_lead( array( 'thank_you_lead' => $value ) );
	}

	/**
	 * Sanitize the custom cookie domain: lowercase, no scheme, port or leading dot.
	 *
	 * @param mixed $value Raw input.
	 * @return string
	 */
	private function sanitize_cookie_custom_domain( $value ) {
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		$domain = Cookie_Scope::normalize_host( sanitize_text_field( (string) $value ) );
		$domain = ltrim( $domain, '.' );

		return preg_match( '/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/', $domain ) ? $domain : '';
	}

	/**
	 * Sanitize the GA4 measurement ID list: `G-` IDs only, uppercased, comma separated.
	 *
	 * @param mixed $value Raw input.
	 * @return string
	 */
	private function sanitize_ga4_measurement_ids( $value ) {
		return implode( ',', Attribution_Settings::parse_ga4_measurement_ids( $value ) );
	}

	/**
	 * Sanitize CSS selector for injection observer target.
	 *
	 * @param mixed $value Raw input.
	 * @return string
	 */
	private function sanitize_observer_target( $value ) {
		$selector = trim( sanitize_text_field( (string) $value ) );
		if ( '' === $selector ) {
			return 'body';
		}

		if ( strlen( $selector ) > 120 ) {
			$selector = substr( $selector, 0, 120 );
		}

		return $selector;
	}

	/**
	 * Normalize domains list into a comma-separated canonical string.
	 *
	 * @param mixed $value Raw domains value.
	 * @return string
	 */
	private function sanitize_domains_csv( $value ) {
		$raw = is_array( $value ) ? $value : preg_split( '/[\r\n,\s]+/', (string) $value );
		$raw = is_array( $raw ) ? $raw : array();
		$out = array();

		foreach ( $raw as $item ) {
			$item = trim( (string) $item );
			if ( '' === $item ) {
				continue;
			}

			$item = preg_replace( '#^https?://#i', '', $item );
			$item = preg_replace( '#/.*$#', '', $item );
			$item = strtolower( trim( $item ) );

			if ( preg_match( '/^[a-z0-9.-]+\.[a-z]{2,}$/', $item ) ) {
				$out[] = $item;
			}
		}

		$out = array_values( array_unique( $out ) );
		return implode( ',', $out );
	}

	/**
	 * Sanitize the server-side settings submitted from the admin form.
	 *
	 * Merges the submitted values over the current stored settings and
	 * normalizes each field (enabled flag, endpoint URL, adapter, timeout,
	 * network usage and remote failure telemetry).
	 *
	 * @param mixed $input Raw settings input, expected to be an array.
	 * @return array The sanitized settings array.
	 */
	public function sanitize_server_side_settings( $input ) {
		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- local variables inside a class method, not globals.
		$current = is_network_admin() ? Settings::get_network() : get_option( 'clicutcl_server_side', array() );
		$current = is_array( $current ) ? $current : array();
		$input   = is_array( $input ) ? $input : array();

		$new_input = array_merge(
			array(
				'enabled'                  => 0,
				'endpoint_url'             => '',
				'adapter'                  => 'generic',
				'timeout'                  => 5,
				'use_network'              => 0,
				'remote_failure_telemetry' => 0,
			),
			$current
		);

		$new_input['enabled'] = isset( $input['enabled'] ) ? absint( $input['enabled'] ) : 0;

		if ( isset( $input['endpoint_url'] ) ) {
			$candidate = esc_url_raw( trim( (string) $input['endpoint_url'] ), array( 'http', 'https' ) );

			if ( '' === $candidate ) {
				$new_input['endpoint_url'] = '';
			} elseif ( false !== wp_http_validate_url( $candidate ) ) {
				// SSRF guard: wp_http_validate_url() rejects loopback/link-local/private
				// IP ranges, disallowed ports, and userinfo — keep only validated URLs.
				$new_input['endpoint_url'] = $candidate;
			} else {
				// Unsafe/internal target: preserve the prior value rather than store an SSRF endpoint.
				$new_input['endpoint_url'] = isset( $current['endpoint_url'] ) ? (string) $current['endpoint_url'] : '';
				add_settings_error(
					'clicutcl_server_side',
					'clicutcl_endpoint_url_unsafe',
					__( 'The server-side endpoint URL was rejected because it resolves to a disallowed or internal address. The previous value was kept.', 'click-trail-handler' ),
					'error'
				);
			}
		}

		if ( isset( $input['adapter'] ) ) {
			$adapter              = sanitize_key( $input['adapter'] );
			$allowed              = \CLICUTCL\Server_Side\Dispatcher::allowed_adapters();
			$new_input['adapter'] = isset( $allowed[ $adapter ] ) ? $adapter : 'generic';
		}

		if ( isset( $input['timeout'] ) ) {
			$timeout              = absint( $input['timeout'] );
			$new_input['timeout'] = $timeout > 0 ? min( 15, $timeout ) : 5;
		}

		if ( isset( $input['use_network'] ) ) {
			$new_input['use_network'] = absint( $input['use_network'] );
		}

		$new_input['remote_failure_telemetry'] = isset( $input['remote_failure_telemetry'] ) ? absint( $input['remote_failure_telemetry'] ) : 0;

		// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
		return $new_input;
	}
}
