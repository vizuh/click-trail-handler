<?php
/**
 * Cleanup Utilities
 *
 * @package ClickTrail
 */

namespace CLICUTCL\Utils;

use CLICUTCL\Privacy\Edd_Order_Privacy;
use CLICUTCL\Privacy\User_Registration_Privacy;
use CLICUTCL\Privacy\Woo_Order_Privacy;
use CLICUTCL\Settings\Attribution_Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Cleanup
 */
class Cleanup {

	/**
	 * Register hooks.
	 */
	public function register() {
		add_action( 'clicutcl_daily_cleanup', array( $this, 'run_cleanup' ) );
		self::ensure_schedule();
	}

	/**
	 * Schedule the daily cleanup when cron has no event for it.
	 *
	 * Activation schedules it only on the site that ran the activation hook, and a lost cron entry is
	 * never recreated, so retention would silently stop. Checked at most once per request.
	 *
	 * @return void
	 */
	public static function ensure_schedule() {
		static $checked = false;

		if ( $checked ) {
			return;
		}
		$checked = true;

		if ( ! wp_next_scheduled( 'clicutcl_daily_cleanup' ) ) {
			wp_schedule_event( time(), 'daily', 'clicutcl_daily_cleanup' );
		}
	}

	/**
	 * Run the cleanup routine.
	 *
	 * Each step checks only the table it deletes from, so a missing table skips that step and no other.
	 */
	public function run_cleanup() {
		global $wpdb;

		$settings = new Attribution_Settings();
		$days     = $settings->get_cookie_duration(); // Use cookie duration as retention period, or default to 90.

		if ( $days < 1 ) {
			$days = 90;
		}

		// WhatsApp reference codes: TTL is the attribution retention, so they go with it.
		\CLICUTCL\Database\Whatsapp_Ref_Store::purge_expired( $days, time() );

		// Option-backed claim locks (no object cache) that a dead request never released.
		\CLICUTCL\Tracking\Claim_Lock::purge_stale( DAY_IN_SECONDS );

		$table_name         = $wpdb->prefix . 'clicutcl_events';
		$table_name_escaped = esc_sql( $table_name ); // Internal, but still escape.

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Lightweight metadata check on plugin-owned table; no core wrapper available.
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_name ) ) === $table_name ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is plugin-owned and escaped.
			$sql = "DELETE FROM {$table_name_escaped} WHERE created_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL %d DAY) LIMIT 1000";

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Cron cleanup on plugin-owned table.
			$wpdb->query(
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The query string is constructed safely above.
				$wpdb->prepare( $sql, $days )
			);
		}

		// ponytail: LIMIT 1000/day mirrors the clicutcl_events batch style, but this
		// table takes a row per browser event (not just form submissions), so a
		// busy site can out-insert this ceiling and the 90-day retention never
		// fully catches up. Bump the LIMIT or loop the delete if that happens.
		$touch_events_table         = $wpdb->prefix . 'clicutcl_touch_events';
		$touch_events_table_escaped = esc_sql( $touch_events_table ); // Internal, but still escape.

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Lightweight metadata check on plugin-owned table; no core wrapper available.
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $touch_events_table ) ) === $touch_events_table ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is plugin-owned and escaped.
			$touch_events_sql = "DELETE FROM {$touch_events_table_escaped} WHERE created_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL %d DAY) LIMIT 1000";

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Cron cleanup on plugin-owned table.
			$wpdb->query(
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The query string is constructed safely above.
				$wpdb->prepare( $touch_events_sql, $days )
			);
		}

		$woo_result = ( new Woo_Order_Privacy() )->purge_expired_order_metadata( $days );
		if ( ! empty( $woo_result['remaining'] ) && function_exists( 'do_action' ) ) {
			do_action( 'clicutcl_cleanup_batch_incomplete', 'woocommerce_order_meta', $woo_result );
		}

		$edd_result = ( new Edd_Order_Privacy() )->purge_expired_order_metadata( $days );
		if ( ! empty( $edd_result['remaining'] ) && function_exists( 'do_action' ) ) {
			do_action( 'clicutcl_cleanup_batch_incomplete', 'edd_order_meta', $edd_result );
		}

		$user_result = ( new User_Registration_Privacy() )->purge_expired_user_metadata( $days );
		if ( ! empty( $user_result['remaining'] ) && function_exists( 'do_action' ) ) {
			do_action( 'clicutcl_cleanup_batch_incomplete', 'registration_user_meta', $user_result );
		}

		$this->purge_queue_rows();
	}

	/**
	 * Delete expired delivery-queue rows and report the ones that were never delivered.
	 *
	 * @return void
	 */
	private function purge_queue_rows(): void {
		global $wpdb;

		$queue_days = (int) apply_filters( 'clicutcl_queue_retention_days', 7 );
		if ( $queue_days < 1 ) {
			$queue_days = 7;
		}

		$queue_table         = $wpdb->prefix . 'clicutcl_queue';
		$queue_table_escaped = esc_sql( $queue_table );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Lightweight metadata check on plugin-owned table; no core wrapper available.
		$queue_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $queue_table ) ) === $queue_table;
		if ( ! $queue_exists ) {
			return;
		}

		// Dead-letter rows (status = 'failed') are kept longer than ordinary queue rows
		// so they stay replayable via Queue::requeue_failed() instead of being silently
		// purged with the short retention.
		$dead_letter_days = (int) apply_filters( 'clicutcl_queue_dead_letter_retention_days', 30 );
		if ( $dead_letter_days < $queue_days ) {
			$dead_letter_days = $queue_days;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Lightweight metadata check on plugin-owned escaped table.
		$has_status = (bool) $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$queue_table_escaped} LIKE %s", 'status' ) );

		// Rows still pending at retention never reached the collector. Their DELETE runs on its
		// own so its affected-row count is exactly how many were purged undelivered.
		if ( $has_status ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is plugin-owned and escaped.
			$pending_sql = "DELETE FROM {$queue_table_escaped} WHERE status <> 'failed' AND created_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL %d DAY) LIMIT 1000";

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Cron cleanup on plugin-owned table.
			$expired_pending = (int) $wpdb->query(
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The query string is constructed safely above.
				$wpdb->prepare( $pending_sql, $queue_days )
			);

			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is plugin-owned and escaped.
			$failed_sql = "DELETE FROM {$queue_table_escaped} WHERE status = 'failed' AND created_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL %d DAY) LIMIT 1000";

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Cron cleanup on plugin-owned table.
			$wpdb->query(
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The query string is constructed safely above.
				$wpdb->prepare( $failed_sql, $dead_letter_days )
			);
		} else {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is plugin-owned and escaped.
			$queue_sql = "DELETE FROM {$queue_table_escaped} WHERE created_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL %d DAY) LIMIT 1000";

			// Pre-v2 schema has no dead-letter state, so every row it holds is pending.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Cron cleanup on plugin-owned table.
			$expired_pending = (int) $wpdb->query(
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The query string is constructed safely above.
				$wpdb->prepare( $queue_sql, $queue_days )
			);
		}

		if ( $expired_pending > 0 ) {
			// record_failure() counts one per call; the loop keeps telemetry equal to rows lost.
			for ( $i = 0; $i < $expired_pending; $i++ ) {
				\CLICUTCL\Server_Side\Dispatcher::record_failure( 'queue_expired_pending' );
			}
			if ( function_exists( 'do_action' ) ) {
				do_action( 'clicutcl_queue_pending_expired', $expired_pending );
			}
		}
	}
}
