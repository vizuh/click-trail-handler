<?php
/**
 * Database Installer
 *
 * @package ClickTrail
 */

namespace CLICUTCL\Database;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Installer
 */
class Installer {

	/**
	 * Schema version. Bump when table definitions change; `maybe_upgrade()`
	 * re-runs dbDelta on existing installs until the stored version matches.
	 *
	 * 7 adds the four interaction / conversion-origin columns to the touch events table.
	 */
	public const DB_VERSION = 7;

	/**
	 * Schema the touch-events write path and the Conversions screen need: every column they name
	 * unconditionally and the `blog_event_key` unique key exist from schema 6. The schema-7
	 * columns are optional for them (see touch_events_provenance_ready()).
	 */
	public const TOUCH_EVENTS_MIN_DB_VERSION = 6;

	/**
	 * Oldest schema the touch-events write path still writes to: the 1.15.0 and 1.16.0 table, with
	 * the `blog_event_key` unique key but without the schema-6 columns. While an upgrade from 1.x is
	 * pending, Touch_Events_Store::record() leaves out the schema-6 and schema-7 columns, so
	 * conversions keep being recorded until a wp-admin screen load, cron run or WP-CLI command
	 * finishes the upgrade.
	 */
	public const TOUCH_EVENTS_LEGACY_DB_VERSION = 5;

	/**
	 * Option key for the installed schema version.
	 */
	public const DB_VERSION_OPTION = 'clicutcl_db_version';

	/**
	 * Events table readiness option key.
	 */
	private const EVENTS_READY_OPTION = 'clicutcl_events_table_ready';

	/**
	 * Events table readiness checked timestamp option key.
	 */
	private const EVENTS_READY_CHECKED_AT_OPTION = 'clicutcl_events_table_checked_at';

	/**
	 * Queue table readiness option key.
	 */
	private const QUEUE_READY_OPTION = 'clicutcl_queue_table_ready';

	/**
	 * Queue table readiness checked timestamp option key.
	 */
	private const QUEUE_READY_CHECKED_AT_OPTION = 'clicutcl_queue_table_checked_at';

	/**
	 * Touch events table readiness option key.
	 */
	private const TOUCH_EVENTS_READY_OPTION = 'clicutcl_touch_events_table_ready';

	/**
	 * Touch events table readiness checked timestamp option key.
	 */
	private const TOUCH_EVENTS_READY_CHECKED_AT_OPTION = 'clicutcl_touch_events_table_checked_at';

	/**
	 * Whether the four schema-7 interaction / conversion-origin columns exist (1 / 0).
	 */
	private const TOUCH_EVENTS_PROVENANCE_READY_OPTION = 'clicutcl_touch_events_provenance_ready';

	/**
	 * WhatsApp reference table readiness option key.
	 */
	private const WHATSAPP_REFS_READY_OPTION = 'clicutcl_whatsapp_refs_table_ready';

	/**
	 * WhatsApp reference table readiness checked timestamp option key.
	 */
	private const WHATSAPP_REFS_READY_CHECKED_AT_OPTION = 'clicutcl_whatsapp_refs_table_checked_at';

	/**
	 * Every per-site option the plugin writes, deleted by uninstall.php on each site.
	 *
	 * Literal names where the writer's class cannot be loaded during uninstall. Transients
	 * (`_transient_clicutcl_*`) and claim-lock rows (`Claim_Lock::delete_all_rows()`) are removed
	 * by name pattern instead. tests/unit/UninstallCompletenessTest.php fails when a writer adds a
	 * name this list misses.
	 */
	public const UNINSTALL_OPTION_NAMES = array(
		'clicutcl_attribution_settings',
		'clicutcl_consent_mode',
		'clicutcl_gtm',
		'clicutcl_pii_risk_detected',
		'clicutcl_server_side',
		'clicutcl_server_side_network',
		'clicutcl_tracking_v2',
		'clicutcl_last_error',
		'clicutcl_attempts',
		'clicutcl_dispatch_log',
		'clicutcl_sitehealth_status',
		'clicutcl_queue_lock',
		'clicutcl_mode',
		'clicutcl_setup_complete',
		'clicutcl_gtm_offer_dismissed',
		'clicutcl_gtm_offer_subscribed',
		'clicutcl_review_request',
		'clicutcl_activated_at',
		'clicutcl_first_order_tracked_at',
		'clicutcl_db_ready',
		'clicutcl_db_ready_checked_at',
		self::DB_VERSION_OPTION,
		self::EVENTS_READY_OPTION,
		self::EVENTS_READY_CHECKED_AT_OPTION,
		self::QUEUE_READY_OPTION,
		self::QUEUE_READY_CHECKED_AT_OPTION,
		self::TOUCH_EVENTS_READY_OPTION,
		self::TOUCH_EVENTS_READY_CHECKED_AT_OPTION,
		self::TOUCH_EVENTS_PROVENANCE_READY_OPTION,
		self::WHATSAPP_REFS_READY_OPTION,
		self::WHATSAPP_REFS_READY_CHECKED_AT_OPTION,
	);

	/**
	 * Run the installer.
	 */
	public static function run() {
		self::create_tables();
	}

	/**
	 * Touch events table readiness as last recorded by create_tables().
	 *
	 * @return bool|null True/false when recorded, null when never checked.
	 */
	public static function touch_events_table_ready(): ?bool {
		$ready = get_option( self::TOUCH_EVENTS_READY_OPTION, null );
		return null === $ready ? null : (bool) absint( $ready );
	}

	/**
	 * Whether the touch events table has the four interaction / conversion-origin columns, as last
	 * recorded by create_tables(). Writers and readers name those columns only when this is true;
	 * nothing else depends on it.
	 *
	 * @return bool True only for a stored 1.
	 */
	public static function touch_events_provenance_ready(): bool {
		return 1 === absint( get_option( self::TOUCH_EVENTS_PROVENANCE_READY_OPTION, 0 ) );
	}

	/**
	 * Default cookie scope for a brand-new install: `registrable`, or `host` on
	 * subdomain multisite networks where every site shares one registrable domain.
	 *
	 * @return string
	 */
	public static function default_cookie_scope(): string {
		return ( function_exists( 'is_multisite' ) && is_multisite() && function_exists( 'is_subdomain_install' ) && is_subdomain_install() ) ? 'host' : 'registrable';
	}

	/**
	 * Seed `cookie_scope`, `attribution_cookie_reissue`, `purchase_trigger` and `thank_you_lead` on a genuinely
	 * fresh install only: no attribution option and no sign of earlier use. Anything else keeps the schema
	 * defaults (`host`, re-issue off, `thankyou`, `always`), so an upgrade never changes what counts as a purchase.
	 *
	 * Called from the activation hook, never from maybe_upgrade().
	 *
	 * @return void
	 */
	public static function seed_fresh_install_defaults(): void {
		// Any sign of earlier use (reactivation, a deleted settings row) keeps the schema default `host`.
		$earlier_use = array( 'clicutcl_attribution_settings', 'clicutcl_setup_complete', 'clicutcl_mode', 'clicutcl_tracking_v2', self::DB_VERSION_OPTION );
		foreach ( $earlier_use as $option ) {
			if ( false !== get_option( $option, false ) ) {
				return;
			}
		}
		add_option(
			'clicutcl_attribution_settings',
			array(
				'cookie_scope'               => self::default_cookie_scope(),
				'attribution_cookie_reissue' => 1,
				'purchase_trigger'           => 'paid',
				'thank_you_lead'             => 'never',
			),
			'',
			false
		);
	}

	/**
	 * Upgrade the schema when the stored version is behind DB_VERSION.
	 *
	 * Cheap option read on the happy path; runs dbDelta only when behind.
	 *
	 * @return void
	 */
	public static function maybe_upgrade() {
		$installed = (int) get_option( self::DB_VERSION_OPTION, 0 );
		if ( $installed >= self::DB_VERSION ) {
			return;
		}

		// An existing install keeps recording conversions while an upgrade is pending (from schema 5
		// with the legacy column set, from schema 6 without the optional schema-7 columns), so the
		// ALTER TABLE on a possibly large touch table never runs inside a visitor's request. Only a
		// site that never recorded a version (a fresh install) upgrades in any request.
		if ( $installed > 0 && ! self::is_upgrade_context() ) {
			return;
		}

		// Throttle retries: when an upgrade cannot complete (e.g. dbDelta could not add the
		// queue `status` column), DB_VERSION_OPTION is never recorded, so without this guard
		// create_tables() would re-run its 2x dbDelta + probes + option writes on every request.
		if ( get_transient( 'clicutcl_db_upgrade_attempt' ) ) {
			return;
		}
		set_transient( 'clicutcl_db_upgrade_attempt', 1, HOUR_IN_SECONDS );

		self::create_tables();

		// Clear the throttle once the upgrade has completed, so a later legitimate
		// upgrade is not delayed by a stale attempt marker.
		if ( (int) get_option( self::DB_VERSION_OPTION, 0 ) >= self::DB_VERSION ) {
			delete_transient( 'clicutcl_db_upgrade_attempt' );
		}
	}

	/**
	 * Whether this request may run a schema upgrade on an existing install:
	 * WP-CLI, cron, or a wp-admin request by a logged-in user who can manage options that is neither
	 * admin-ajax.php nor admin-post.php. Visitors call both: front-end forms post to admin-post.php
	 * (`admin_post_nopriv_*`), and is_admin() is true there as it is for admin-ajax.php. The user check
	 * matters because 'init' fires before wp-admin/admin.php calls auth_redirect(), so an anonymous
	 * request for a wp-admin screen also has is_admin() true when this runs.
	 *
	 * @return bool
	 */
	private static function is_upgrade_context(): bool {
		if ( ( defined( 'WP_CLI' ) && WP_CLI ) || wp_doing_cron() ) {
			return true;
		}
		$pagenow = isset( $GLOBALS['pagenow'] ) && is_string( $GLOBALS['pagenow'] ) ? $GLOBALS['pagenow'] : '';
		return is_admin()
			&& ! wp_doing_ajax()
			&& 'admin-post.php' !== $pagenow
			&& is_user_logged_in()
			&& current_user_can( 'manage_options' );
	}

	/**
	 * Create database tables.
	 */
	private static function create_tables() {
		global $wpdb;

		$table_name          = $wpdb->prefix . 'clicutcl_events';
		$queue_table         = $wpdb->prefix . 'clicutcl_queue';
		$touch_events_table  = $wpdb->prefix . 'clicutcl_touch_events';
		$whatsapp_refs_table = $wpdb->prefix . 'clicutcl_whatsapp_refs';
		$charset_collate     = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE $table_name (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			event_type varchar(50) NOT NULL,
			event_data longtext,
			created_at datetime DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY event_type (event_type)
		) $charset_collate;";

		$queue_sql = "CREATE TABLE $queue_table (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			event_name varchar(100) NOT NULL,
			event_id varchar(128) NOT NULL,
			adapter varchar(40) NOT NULL,
			endpoint text,
			payload longtext NOT NULL,
			attempts int unsigned NOT NULL DEFAULT 0,
			next_attempt_at datetime NOT NULL,
			last_error text,
			status varchar(20) NOT NULL DEFAULT 'pending',
			created_at datetime DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			UNIQUE KEY event_name_event_id (event_name, event_id),
			KEY next_attempt_at (next_attempt_at),
			KEY status (status)
		) $charset_collate;";

		// Structured, queryable touch-event log -- the Pro-reporting foundation.
		// Separate from clicutcl_events (the JSON-blob debug/admin log): both
		// tables coexist permanently, this one is written on every touch event
		// and conversion regardless of server-side delivery configuration.
		$touch_events_sql = "CREATE TABLE $touch_events_table (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			blog_id bigint(20) unsigned NOT NULL DEFAULT 1,
			visitor_id varchar(64) NOT NULL DEFAULT '',
			session_id varchar(64) NOT NULL DEFAULT '',
			event_name varchar(64) NOT NULL,
			event_id text DEFAULT NULL,
			event_key char(64) DEFAULT NULL,
			funnel_stage varchar(20) NOT NULL DEFAULT 'unknown',
			source_channel varchar(20) NOT NULL DEFAULT 'web',
			touch_source varchar(128) DEFAULT NULL,
			touch_medium varchar(128) DEFAULT NULL,
			touch_campaign varchar(255) DEFAULT NULL,
			ft_source varchar(128) DEFAULT NULL,
			ft_medium varchar(128) DEFAULT NULL,
			ft_campaign varchar(255) DEFAULT NULL,
			order_id bigint(20) unsigned DEFAULT NULL,
			amount decimal(12,4) DEFAULT NULL,
			currency varchar(8) DEFAULT NULL,
			intake varchar(16) DEFAULT NULL,
			integration varchar(40) DEFAULT NULL,
			landing_path varchar(255) DEFAULT NULL,
			interaction_type varchar(20) NOT NULL DEFAULT 'unknown',
			interaction_provenance varchar(10) NOT NULL DEFAULT 'unknown',
			conversion_origin varchar(20) NOT NULL DEFAULT 'unknown',
			conversion_origin_provenance varchar(10) NOT NULL DEFAULT 'unknown',
			created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			UNIQUE KEY blog_event_key (blog_id, event_key),
			KEY visitor_id (visitor_id),
			KEY order_id (order_id),
			KEY blog_id (blog_id),
			KEY created_at (created_at),
			KEY blog_event_created (blog_id, event_name, created_at)
		) $charset_collate;";

		// Short WhatsApp reference codes -> attribution snapshot (spec 008). `UNIQUE (blog_id, code)`
		// is the collision primitive; `expires_at` carries the per-row TTL (attribution retention).
		$whatsapp_refs_sql = "CREATE TABLE $whatsapp_refs_table (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			blog_id bigint(20) unsigned NOT NULL DEFAULT 1,
			code varchar(16) NOT NULL,
			visitor_id varchar(64) NOT NULL DEFAULT '',
			selected_click_id_key varchar(16) NOT NULL DEFAULT '',
			selected_click_id varchar(128) NOT NULL DEFAULT '',
			snapshot text NOT NULL,
			created_at datetime NOT NULL,
			expires_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY blog_code (blog_id, code),
			KEY visitor_id (visitor_id),
			KEY expires_at (expires_at)
		) $charset_collate;";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
		dbDelta( $queue_sql );
		dbDelta( $touch_events_sql );
		dbDelta( $whatsapp_refs_sql );

		$events_ready        = self::table_exists( $table_name );
		$queue_ready         = self::table_exists( $queue_table );
		$touch_events_ready  = self::table_exists( $touch_events_table )
			&& self::column_exists( $touch_events_table, 'event_id' )
			&& self::column_exists( $touch_events_table, 'event_key' )
			&& self::column_exists( $touch_events_table, 'intake' )
			&& self::column_exists( $touch_events_table, 'integration' )
			&& self::column_exists( $touch_events_table, 'landing_path' )
			&& self::has_touch_event_unique_key( $touch_events_table );
		$whatsapp_refs_ready = self::table_exists( $whatsapp_refs_table );
		$checked_at          = time();
		// Schema 7: optional columns, never part of touch-events readiness.
		$provenance_ready = $touch_events_ready
			&& self::column_exists( $touch_events_table, 'interaction_type' )
			&& self::column_exists( $touch_events_table, 'interaction_provenance' )
			&& self::column_exists( $touch_events_table, 'conversion_origin' )
			&& self::column_exists( $touch_events_table, 'conversion_origin_provenance' );

		update_option( self::EVENTS_READY_OPTION, $events_ready ? 1 : 0, false );
		update_option( self::EVENTS_READY_CHECKED_AT_OPTION, $checked_at, false );
		update_option( self::QUEUE_READY_OPTION, $queue_ready ? 1 : 0, false );
		update_option( self::QUEUE_READY_CHECKED_AT_OPTION, $checked_at, false );
		update_option( self::TOUCH_EVENTS_READY_OPTION, $touch_events_ready ? 1 : 0, false );
		update_option( self::TOUCH_EVENTS_READY_CHECKED_AT_OPTION, $checked_at, false );
		update_option( self::TOUCH_EVENTS_PROVENANCE_READY_OPTION, $provenance_ready ? 1 : 0, false );
		update_option( self::WHATSAPP_REFS_READY_OPTION, $whatsapp_refs_ready ? 1 : 0, false );
		update_option( self::WHATSAPP_REFS_READY_CHECKED_AT_OPTION, $checked_at, false );

		// Backward-compatible aggregate readiness flags.
		update_option( 'clicutcl_db_ready', ( $events_ready && $queue_ready && $touch_events_ready ) ? 1 : 0, false );
		update_option( 'clicutcl_db_ready_checked_at', $checked_at, false );

		// Record schema version only when the queue status column verifiably
		// exists and the touch events table is up, so maybe_upgrade() retries
		// on the next request if dbDelta failed to fully apply. Without the
		// schema-7 columns the site is at schema 6: touch writes proceed, and
		// the upgrade is retried. A stored version is never lowered.
		if ( $queue_ready && self::column_exists( $queue_table, 'status' ) && $touch_events_ready && $whatsapp_refs_ready ) {
			$reached = $provenance_ready ? self::DB_VERSION : self::TOUCH_EVENTS_MIN_DB_VERSION;
			if ( $reached > (int) get_option( self::DB_VERSION_OPTION, 0 ) ) {
				update_option( self::DB_VERSION_OPTION, $reached, false );
			}
		}

		// Seed tracking v2 option surfaces once (feature flags, destinations, lifecycle, external providers).
		if ( class_exists( 'CLICUTCL\\Tracking\\Settings' ) ) {
			$option_name = \CLICUTCL\Tracking\Settings::OPTION;
			$existing    = get_option( $option_name, null );
			if ( null === $existing ) {
				update_option( $option_name, \CLICUTCL\Tracking\Settings::defaults(), false );
			}
		}
	}

	/**
	 * Fast table existence check.
	 *
	 * @param string $table_name Table name.
	 * @return bool
	 */
	private static function table_exists( $table_name ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_name ) );
		return is_string( $found ) && $found === $table_name;
	}

	/**
	 * Column existence check.
	 *
	 * @param string $table_name Table name.
	 * @param string $column Column name.
	 * @return bool
	 */
	private static function column_exists( $table_name, $column ) {
		global $wpdb;

		$table_name = esc_sql( $table_name );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin-owned table name, escaped above.
		$found = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table_name} LIKE %s", $column ) );
		return is_string( $found ) && $found === $column;
	}

	/**
	 * Verify the complete unique key before declaring the migration ready.
	 *
	 * @param string $table_name Plugin-owned touch table.
	 * @return bool
	 */
	private static function has_touch_event_unique_key( string $table_name ): bool {
		global $wpdb;
		$table_name = esc_sql( $table_name );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin-owned table name, escaped above.
		$index = $wpdb->get_results( "SHOW INDEX FROM {$table_name} WHERE Key_name = 'blog_event_key'", ARRAY_A );
		return is_array( $index ) && count( $index ) === 2
			&& array_column( $index, 'Column_name' ) === array( 'blog_id', 'event_key' )
			&& array_sum( array_column( $index, 'Non_unique' ) ) === 0
			&& ! array_filter( array_column( $index, 'Sub_part' ) );
	}
}
