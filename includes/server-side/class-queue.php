<?php
/**
 * Retry Queue
 *
 * @package ClickTrail
 */

namespace CLICUTCL\Server_Side;

use CLICUTCL\Consent\Decision_V1;
use CLICUTCL\Consent\Snapshot_V1;
use CLICUTCL\Tracking\Dedup_Store;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Queue
 */
class Queue {
	/**
	 * Cron hook.
	 */
	const CRON_HOOK = 'clicutcl_dispatch_queue';

	/**
	 * Custom schedule key.
	 */
	const CRON_SCHEDULE = 'clicutcl_five_minutes';

	/**
	 * Action Scheduler group.
	 */
	const AS_GROUP = 'clicktrail-delivery';

	/**
	 * Max retry attempts.
	 */
	const MAX_ATTEMPTS = 5;

	/**
	 * Processing lock TTL in seconds. Must comfortably exceed a worst-case run:
	 * a row is only started inside the time budget (at most LOCK_TTL / 2), so a
	 * run ends by budget + one send timeout (15s max) = 75s, inside this TTL.
	 */
	const LOCK_TTL = 120;

	/**
	 * Lock option name (options table is used for an atomic INSERT-based lock;
	 * transients are get-then-set and allow concurrent crons to double-send).
	 */
	private const LOCK_OPTION = 'clicutcl_queue_lock';

	/**
	 * The exact option_value this worker wrote when it acquired the lock, so
	 * release_lock() only deletes a lock it still owns and never a successor's.
	 *
	 * @var string
	 */
	private static $lock_value = '';

	/**
	 * DB readiness option key.
	 */
	private const DB_READY_OPTION = 'clicutcl_queue_table_ready';

	/**
	 * DB readiness checked timestamp option key.
	 */
	private const DB_READY_CHECKED_AT_OPTION = 'clicutcl_queue_table_checked_at';

	/**
	 * In-request memoized table readiness.
	 *
	 * @var bool|null
	 */
	private static $table_exists_mem = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- private static class property, not a global variable.

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function register() {
		add_filter( 'cron_schedules', array( __CLASS__, 'register_schedule' ) ); // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval -- Sub-15-minute interval is required for timely server-side event queue dispatch.
		add_action( self::CRON_HOOK, array( __CLASS__, 'process' ) );
		if ( class_exists( 'CLICUTCL\\Database\\Installer' ) ) {
			\CLICUTCL\Database\Installer::maybe_upgrade();
		}
		self::ensure_schedule();
	}

	/**
	 * Register custom cron schedule.
	 *
	 * @param array $schedules Schedules.
	 * @return array
	 */
	public static function register_schedule( $schedules ) {
		if ( ! isset( $schedules[ self::CRON_SCHEDULE ] ) ) {
			$schedules[ self::CRON_SCHEDULE ] = array(
				'interval' => 300,
				'display'  => __( 'Every 5 Minutes', 'click-trail-handler' ),
			);
		}

		return $schedules;
	}

	/**
	 * Ensure cron is scheduled.
	 *
	 * Uses Action Scheduler when available (WooCommerce / AS library present),
	 * otherwise falls back to WP-cron. Both fire the same CRON_HOOK action so
	 * the rest of the class requires no further changes.
	 *
	 * @return void
	 */
	public static function ensure_schedule() {
		if ( function_exists( 'as_schedule_recurring_action' ) ) {
			if ( ! as_next_scheduled_action( self::CRON_HOOK, array(), self::AS_GROUP ) ) {
				as_schedule_recurring_action( time() + 300, 300, self::CRON_HOOK, array(), self::AS_GROUP );
			}

			// Clear any WP-cron event scheduled before Action Scheduler became
			// available; otherwise both schedulers fire the hook every 5 minutes.
			if ( wp_next_scheduled( self::CRON_HOOK ) ) {
				wp_clear_scheduled_hook( self::CRON_HOOK );
			}
			return;
		}

		// WP-cron fallback.
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			$schedules = wp_get_schedules();
			$interval  = isset( $schedules[ self::CRON_SCHEDULE ] ) ? self::CRON_SCHEDULE : 'hourly';
			wp_schedule_event( time() + 300, $interval, self::CRON_HOOK );
		}
	}

	/**
	 * Clear scheduled cron.
	 *
	 * Cancels the Action Scheduler recurring action when AS is available, and
	 * always clears the WP-cron hook so no orphaned entries remain after a
	 * scheduler switch.
	 *
	 * @return void
	 */
	public static function clear_schedule() {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::CRON_HOOK, array(), self::AS_GROUP );
		}
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	/**
	 * Enqueue a failed event for retry.
	 *
	 * @param Event  $event Event.
	 * @param string $adapter_key Adapter key.
	 * @param string $endpoint Endpoint URL.
	 * @param string $error_message Error message.
	 * @return bool True when the event is already queued or has been persisted for retry.
	 */
	public static function enqueue( Event $event, $adapter_key, $endpoint, $error_message = '' ) {
		global $wpdb;

		$data       = self::redact_retry_payload( $event->to_array() );
		$event_name = isset( $data['event_name'] ) ? sanitize_text_field( (string) $data['event_name'] ) : '';
		$event_id   = isset( $data['event_id'] ) ? sanitize_text_field( (string) $data['event_id'] ) : '';

		if ( ! $event_name || ! $event_id ) {
			return false;
		}

		if ( ! self::table_exists() ) {
			self::ensure_table();
		}

		if ( ! self::table_exists() ) {
			return false;
		}

		$table_name = self::get_table_name();

		// Avoid duplicates. A dead-letter row for the same event is revived for
		// a fresh round of attempts instead of silently blocking the retry.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$existing = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$table_name} WHERE event_name = %s AND event_id = %s LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is plugin-owned.
				$event_name,
				$event_id
			),
			ARRAY_A
		);
		if ( is_array( $existing ) ) {
			if ( self::db_supports_status() && isset( $existing['status'] ) && 'failed' === $existing['status'] ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin-owned table; queue mutation.
				$wpdb->update(
					$table_name,
					array(
						'status'          => 'pending',
						'attempts'        => 0,
						'next_attempt_at' => gmdate( 'Y-m-d H:i:s', time() + self::get_backoff_seconds( 0 ) ),
						'last_error'      => sanitize_text_field( (string) $error_message ),
					),
					array( 'id' => (int) $existing['id'] ),
					array( '%s', '%d', '%s', '%s' ),
					array( '%d' )
				);
			}
			return true;
		}

		$next_attempt = gmdate( 'Y-m-d H:i:s', time() + self::get_backoff_seconds( 0 ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$inserted = $wpdb->insert(
			$table_name,
			array(
				'event_name'      => $event_name,
				'event_id'        => $event_id,
				'adapter'         => sanitize_key( (string) $adapter_key ),
				'endpoint'        => esc_url_raw( (string) $endpoint ),
				'payload'         => wp_json_encode( $data ),
				'attempts'        => 0,
				'next_attempt_at' => $next_attempt,
				'last_error'      => sanitize_text_field( (string) $error_message ),
				'created_at'      => current_time( 'mysql', true ),
			),
			array( '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s' )
		);

		return false !== $inserted;
	}

	/**
	 * Remove transport-only identity before persisting a retry payload.
	 *
	 * @param array $data Event payload.
	 * @return array
	 */
	public static function redact_retry_payload( array $data ): array {
		foreach ( array( 'ip_address', 'user_agent' ) as $field ) {
			unset( $data['identity'][ $field ], $data['meta']['identity'][ $field ] );
		}

		return $data;
	}

	/**
	 * Decide whether a queued event may be delivered under a consent snapshot.
	 *
	 * Required-consent delivery accepts only a valid, explicit grant. An empty
	 * or malformed snapshot therefore fails closed. Sites that do not require
	 * consent preserve the existing behavior and may deliver without a snapshot.
	 *
	 * @param mixed $snapshot Current consent snapshot.
	 * @param bool  $required Whether the current policy requires consent.
	 * @return bool
	 */
	public static function consent_allows_retry( $snapshot, bool $required ): bool {
		if ( ! $required ) {
			return true;
		}

		$normalized = Snapshot_V1::normalize( $snapshot );
		return ! empty( $normalized )
			&& Decision_V1::DECISION_GRANTED === ( $normalized['decision'] ?? '' )
			&& ! empty( $normalized['marketing'] )
			&& ( ! isset( $normalized['expires_at'] ) || (int) $normalized['expires_at'] > time() );
	}

	/**
	 * Resolve current consent for this queued subject, never the worker cookie.
	 *
	 * @param Event $event Queued event identifying the subject.
	 * @return bool|null Null means authority unavailable, invalid, or expired.
	 */
	private static function current_consent_allows_retry( Event $event ): ?bool {
		if ( ! Consent::is_required_for_queue() ) {
			return true;
		}

		/**
		 * Resolve an authoritative current snapshot using the event's subject.
		 *
		 * No built-in subject consent registry exists. Integrations must resolve
		 * their own durable grant/withdrawal record; historical event consent and
		 * request cookies are not current authority. Null defers without sending.
		 *
		 * @param array|null $snapshot Current subject snapshot, or null if unknown.
		 * @param array      $payload  Queued event, including subject identifiers.
		 */
		$snapshot = Snapshot_V1::normalize( apply_filters( 'clicutcl_queue_consent_snapshot', null, $event->to_array() ) );
		if ( empty( $snapshot ) || ( isset( $snapshot['expires_at'] ) && (int) $snapshot['expires_at'] <= time() ) ) {
			return null;
		}
		if ( Decision_V1::DECISION_DENIED === ( $snapshot['decision'] ?? '' ) ) {
			return false;
		}

		return self::consent_allows_retry( $snapshot, true ) ? true : null;
	}

	/**
	 * Wall-clock seconds one run may spend starting rows.
	 *
	 * Clamped to [1, LOCK_TTL / 2] so the lock always outlives the run (see LOCK_TTL).
	 *
	 * @return int
	 */
	public static function get_time_budget(): int {
		$budget = (int) apply_filters( 'clicutcl_queue_time_budget', 45 );
		return max( 1, min( intdiv( self::LOCK_TTL, 2 ), $budget ) );
	}

	/**
	 * Process queued events.
	 *
	 * Fetches due rows 10 at a time and keeps going until no due rows remain or
	 * the time budget is spent. Each row is attempted at most once per run.
	 *
	 * @return void
	 */
	public static function process() {
		global $wpdb;

		if ( ! Dispatcher::is_enabled() ) {
			return;
		}

		if ( ! self::acquire_lock() ) {
			return;
		}

		// try/finally so an exception inside process_row() (adapter, JSON, DB) cannot leave
		// the lock held until LOCK_TTL, which would block all queue processing in between.
		try {
			$table_name = self::get_table_name();
			if ( ! self::table_exists() ) {
				return;
			}

			$now        = current_time( 'mysql', true );
			$deadline   = microtime( true ) + self::get_time_budget();
			$due_filter = self::db_supports_status() ? "status = 'pending' AND " : '';
			$seen       = array();
			$stalled    = false;

			do {
				// Rows already handled this run are excluded: one whose UPDATE failed, or that
				// process_row() left untouched, would otherwise be re-fetched until the budget.
				// ponytail: the NOT IN list grows with rows handled per run (hundreds at most
				// inside the budget); switch to an id cursor if runs ever get much longer.
				$exclude = $seen ? ' AND id NOT IN (' . implode( ', ', array_fill( 0, count( $seen ), '%d' ) ) . ')' : '';
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- One %d per excluded id, built above.
				$query = $wpdb->prepare(
					"SELECT * FROM {$table_name} WHERE {$due_filter}next_attempt_at <= %s{$exclude} ORDER BY next_attempt_at ASC LIMIT 10", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name plugin-owned; filter and placeholders are fixed literals.
					array_merge( array( $now ), $seen )
				);

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Query is prepared above; variable passed for readability.
				$rows = $wpdb->get_results( $query, ARRAY_A );
				$rows = is_array( $rows ) ? $rows : array();

				foreach ( $rows as $row ) {
					if ( microtime( true ) >= $deadline ) {
						break 2;
					}
					$seen[] = (int) $row['id'];
					if ( 'consent_unresolved' === self::process_row( $row ) ) {
						$stalled = true;
					}
				}
			} while ( ! empty( $rows ) );

			if ( $stalled ) {
				// Visible in failure telemetry once per run, without consuming attempts.
				Dispatcher::record_failure( 'queue_consent_unresolved' );
			}
		} finally {
			self::release_lock();
		}
	}

	/**
	 * Process single queue row.
	 *
	 * @param array $row Row data.
	 * @return string|null 'consent_unresolved' when the row was deferred for missing consent authority.
	 */
	private static function process_row( $row ) {
		global $wpdb;

		if ( ! Dispatcher::environment_allows_dispatch() ) {
			return;
		}

		$payload = isset( $row['payload'] ) ? json_decode( (string) $row['payload'], true ) : null;
		if ( ! is_array( $payload ) ) {
			self::delete_row( (int) $row['id'] );
			return;
		}

		$event = new Event( $payload );

		$endpoint = isset( $row['endpoint'] ) ? esc_url_raw( (string) $row['endpoint'] ) : '';
		if ( ! $endpoint ) {
			$endpoint = Dispatcher::get_endpoint();
		}
		if ( ! $endpoint ) {
			// Count as a failed attempt; a bare return would retry this row on
			// every run without ever exhausting it.
			self::update_row_failure( $row, 'missing_endpoint' );
			return;
		}

		$adapter_key = isset( $row['adapter'] ) ? sanitize_key( (string) $row['adapter'] ) : '';
		$timeout     = Dispatcher::get_timeout();
		$adapter     = Dispatcher::build_adapter( $adapter_key, $endpoint, $timeout );

		if ( ! $adapter ) {
			self::update_row_failure( $row, 'missing_adapter' );
			return;
		}

		$event_payload = $event->to_array();
		$event_name    = isset( $event_payload['event_name'] ) ? sanitize_key( (string) $event_payload['event_name'] ) : '';
		$event_id      = isset( $event_payload['event_id'] ) ? sanitize_text_field( (string) $event_payload['event_id'] ) : '';
		$destination   = method_exists( $adapter, 'get_name' ) ? sanitize_key( (string) $adapter->get_name() ) : $adapter_key;

		if ( $event_name && $event_id && Dedup_Store::is_duplicate( $destination, $event_name, $event_id ) ) {
			self::delete_row( (int) $row['id'] );
			return;
		}

		$consent = self::current_consent_allows_retry( $event );
		if ( null === $consent ) {
			// Unknown authority is not a withdrawal or a transport failure. Keep
			// the row pending, bounded by existing queue retention, without
			// consuming delivery attempts while the integration is unavailable.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned queue mutation.
			$wpdb->update(
				self::get_table_name(),
				array(
					'next_attempt_at' => gmdate( 'Y-m-d H:i:s', time() + 300 ),
					'last_error'      => 'consent_unresolved',
				),
				array( 'id' => (int) $row['id'] ),
				array( '%s', '%s' ),
				array( '%d' )
			);
			Dispatcher::record_last_error( 'queue_consent_unresolved', 'consent_unresolved' );
			return 'consent_unresolved';
		}
		if ( false === $consent ) {
			$result            = Adapter_Result::error( 0, 'consent_denied' );
			$result->retryable = false;
			self::update_row_failure( $row, $result->message, false );
			Dispatcher::record_last_error( 'queue_consent_denied', $result->message );
			Dispatcher::record_failure( 'queue_consent_denied' );
			Dispatcher::log_dispatch( $event, $adapter, $result );
			return;
		}

		$result = $adapter->send( $event );
		Dispatcher::log_dispatch( $event, $adapter, $result );

		if ( $result->success ) {
			if ( $event_name && $event_id ) {
				Dedup_Store::mark( $destination, $event_name, $event_id );
			}
			self::delete_row( (int) $row['id'] );
			return;
		}

		self::update_row_failure( $row, $result->message, (bool) $result->retryable );
	}

	/**
	 * Update row after failed attempt.
	 *
	 * Exhausted or terminally rejected rows are kept with status `failed`
	 * (dead-letter) instead of deleted, so an outage longer than the backoff
	 * window no longer destroys conversions unrecoverably. Failed rows are
	 * visible in diagnostics, replayable via `requeue_failed()`, and bounded
	 * by the existing created_at cleanup cron.
	 *
	 * @param array  $row Row data.
	 * @param string $message Error message.
	 * @param bool   $retryable Whether the failure may succeed on retry.
	 * @return void
	 */
	private static function update_row_failure( $row, $message, $retryable = true ) {
		global $wpdb;

		$attempts = isset( $row['attempts'] ) ? absint( $row['attempts'] ) + 1 : 1;
		Dispatcher::record_failure( 'queue_retry_failed' );

		if ( ! $retryable || $attempts >= self::MAX_ATTEMPTS ) {
			self::mark_row_failed( $row, $attempts, $message );
			Dispatcher::record_last_error( 'queue_failed', $message );
			Dispatcher::record_failure( $retryable ? 'queue_dropped' : 'queue_rejected' );
			return;
		}

		$next_attempt = gmdate( 'Y-m-d H:i:s', time() + self::get_backoff_seconds( $attempts ) );
		$table_name   = self::get_table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin-owned table; no cache for queue mutation.
		$wpdb->update(
			$table_name,
			array(
				'attempts'        => $attempts,
				'next_attempt_at' => $next_attempt,
				'last_error'      => sanitize_text_field( (string) $message ),
			),
			array( 'id' => (int) $row['id'] ),
			array( '%d', '%s', '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Move a row to the dead-letter state (or delete on pre-v2 schemas).
	 *
	 * @param array  $row Row data.
	 * @param int    $attempts Attempt count to record.
	 * @param string $message Error message.
	 * @return void
	 */
	private static function mark_row_failed( $row, $attempts, $message ) {
		global $wpdb;

		if ( ! self::db_supports_status() ) {
			self::delete_row( (int) $row['id'] );
			return;
		}

		$table_name = self::get_table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin-owned table; no cache for queue mutation.
		$wpdb->update(
			$table_name,
			array(
				'status'     => 'failed',
				'attempts'   => absint( $attempts ),
				'last_error' => sanitize_text_field( (string) $message ),
			),
			array( 'id' => (int) $row['id'] ),
			array( '%s', '%d', '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Requeue dead-letter rows for another round of attempts.
	 *
	 * A manual replay follows a settings fix, so rows queued for the adapter configured now
	 * take the endpoint configured now. Rows of another adapter, and every row while no
	 * endpoint is configured, keep the endpoint they were stored with.
	 *
	 * @param int $limit Max rows to requeue.
	 * @return int Number of rows requeued.
	 */
	public static function requeue_failed( $limit = 50 ) {
		global $wpdb;

		if ( ! self::db_supports_status() || ! self::table_exists() ) {
			return 0;
		}

		$limit      = max( 1, min( 500, absint( $limit ) ) );
		$table_name = self::get_table_name();
		$now        = current_time( 'mysql', true );
		$endpoint   = Dispatcher::get_endpoint();

		// Rows store the adapter's own name, not the settings key ('generic' is stored as
		// 'generic_collector'). No endpoint means no adapter, and '' matches no row.
		$adapter      = Dispatcher::build_adapter( Dispatcher::get_adapter_key(), $endpoint, Dispatcher::get_timeout() );
		$adapter_name = $adapter ? sanitize_key( (string) $adapter->get_name() ) : '';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin-owned table ($wpdb->prefix + fixed name); queue mutation.
		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table_name} SET status = 'pending', attempts = 0, next_attempt_at = %s, endpoint = CASE WHEN adapter = %s THEN %s ELSE endpoint END WHERE status = 'failed' ORDER BY id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is plugin-owned.
				$now,
				$adapter_name,
				$endpoint,
				$limit
			)
		);

		return (int) $updated;
	}

	/**
	 * Whether the queue table has the v2 `status` column.
	 *
	 * @return bool
	 */
	private static function db_supports_status() {
		if ( ! class_exists( 'CLICUTCL\\Database\\Installer' ) ) {
			return false;
		}

		return (int) get_option( \CLICUTCL\Database\Installer::DB_VERSION_OPTION, 0 ) >= 2;
	}

	/**
	 * Delete queue row.
	 *
	 * @param int $id Row ID.
	 * @return void
	 */
	private static function delete_row( $id ) {
		global $wpdb;

		$table_name = self::get_table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin-owned table; no cache for queue mutation.
		$wpdb->delete( $table_name, array( 'id' => absint( $id ) ), array( '%d' ) );
	}

	/**
	 * Check if queue table exists.
	 *
	 * @return bool
	 */
	private static function table_exists() {
		if ( null !== self::$table_exists_mem ) {
			return self::$table_exists_mem;
		}

		$stored = get_option( self::DB_READY_OPTION, null );
		if ( null === $stored ) {
			$stored = get_option( 'clicutcl_db_ready', null );
		}
		$now = time();

		if ( null === $stored ) {
			$ready = self::table_exists_fast();
			self::persist_db_ready( $ready, $now );
			self::$table_exists_mem = $ready;
			return $ready;
		}

		$ready      = 1 === (int) $stored;
		$checked_at = (int) get_option( self::DB_READY_CHECKED_AT_OPTION, 0 );
		if ( ! $checked_at ) {
			$checked_at = (int) get_option( 'clicutcl_db_ready_checked_at', 0 );
		}
		if ( ( $now - $checked_at ) > DAY_IN_SECONDS ) {
			$ready = self::table_exists_fast();
			self::persist_db_ready( $ready, $now );
		}

		self::$table_exists_mem = $ready;
		return $ready;
	}

	/**
	 * Fast queue table existence check.
	 *
	 * @return bool
	 */
	private static function table_exists_fast() {
		global $wpdb;

		$table_name = self::get_table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_name ) ) === $table_name;
	}

	/**
	 * Persist DB readiness flags.
	 *
	 * @param bool $ready DB readiness.
	 * @param int  $checked_at Checked timestamp.
	 * @return void
	 */
	private static function persist_db_ready( $ready, $checked_at ) {
		update_option( self::DB_READY_OPTION, $ready ? 1 : 0, false );
		update_option( self::DB_READY_CHECKED_AT_OPTION, absint( $checked_at ), false );
	}

	/**
	 * Ensure queue table exists.
	 *
	 * @return void
	 */
	private static function ensure_table() {
		if ( ! class_exists( 'CLICUTCL\\Database\\Installer' ) ) {
			return;
		}

		\CLICUTCL\Database\Installer::run();
		self::$table_exists_mem = null;
	}

	/**
	 * Get queue table name.
	 *
	 * @return string
	 */
	private static function get_table_name() {
		global $wpdb;
		return $wpdb->prefix . 'clicutcl_queue';
	}

	/**
	 * Acquire a short-lived lock to prevent concurrent runs.
	 *
	 * Uses an atomic INSERT into the options table (unique key on
	 * option_name): exactly one of two concurrent crons can win. The previous
	 * transient get-then-set allowed both to pass and double-send events.
	 *
	 * @return bool
	 */
	private static function acquire_lock() {
		global $wpdb;

		$token = (string) time();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomicity requires a direct INSERT; option APIs are get-then-set.
		$acquired = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
				self::LOCK_OPTION,
				$token
			)
		);

		if ( $acquired ) {
			self::$lock_value = $token;
			return true;
		}

		// Lock row exists: recover it when stale (holder crashed mid-run).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Direct read paired with the atomic lock insert above.
		$held_at = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
				self::LOCK_OPTION
			)
		);

		if ( $held_at && ( time() - $held_at ) > self::LOCK_TTL ) {
			// Atomic compare-and-swap takeover of a stale lock: the UPDATE only succeeds if
			// the row still holds the exact stale timestamp we observed. This avoids the
			// destructive DELETE-then-INSERT, which let a second worker delete another
			// worker's freshly-acquired lock and double-process the queue.
			$token = (string) time();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic CAS; option APIs are get-then-set.
			$taken = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
					$token,
					self::LOCK_OPTION,
					(string) $held_at
				)
			);
			wp_cache_delete( self::LOCK_OPTION, 'options' );
			if ( $taken ) {
				self::$lock_value = $token;
				return true;
			}
			return false;
		}

		return false;
	}

	/**
	 * Release the processing lock.
	 *
	 * @return void
	 */
	private static function release_lock() {
		global $wpdb;

		// Only delete the lock if it still holds the exact value this worker wrote. A
		// worker that overran LOCK_TTL must not delete a lock a successor has taken over,
		// which would let two crons process the queue concurrently.
		if ( '' === self::$lock_value ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Paired with the atomic lock insert; bypasses the options cache deliberately.
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s",
				self::LOCK_OPTION,
				self::$lock_value
			)
		);
		self::$lock_value = '';
		wp_cache_delete( self::LOCK_OPTION, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	/**
	 * Calculate retry backoff in seconds.
	 *
	 * @param int $attempt Attempt count.
	 * @return int
	 */
	private static function get_backoff_seconds( $attempt ) {
		$attempt = max( 0, absint( $attempt ) );
		$delay   = (int) min( 3600, 60 * pow( 2, $attempt ) );
		return max( 60, $delay );
	}

	/**
	 * Return queue diagnostics stats.
	 *
	 * @return array
	 */
	public static function get_stats() {
		global $wpdb;

		$stats = array(
			'ready'        => false,
			'pending'      => 0,
			'failed'       => 0,
			'due_now'      => 0,
			'max_attempts' => 0,
			'oldest_next'  => '',
		);

		if ( ! self::table_exists() ) {
			return $stats;
		}

		$table_name = self::get_table_name();
		$now        = current_time( 'mysql', true );

		if ( self::db_supports_status() ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name is plugin-owned; live stats query.
			$pending = (int) $wpdb->get_var( "SELECT COUNT(id) FROM {$table_name} WHERE status = 'pending'" );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name is plugin-owned; live stats query.
			$stats['failed'] = max( 0, (int) $wpdb->get_var( "SELECT COUNT(id) FROM {$table_name} WHERE status = 'failed'" ) );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name is plugin-owned; live stats query.
			$pending = (int) $wpdb->get_var( "SELECT COUNT(id) FROM {$table_name}" );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name is plugin-owned; live stats query.
		$max_attempts = (int) $wpdb->get_var( "SELECT MAX(attempts) FROM {$table_name}" );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name is plugin-owned; live stats query.
		$oldest_next = (string) $wpdb->get_var( "SELECT MIN(next_attempt_at) FROM {$table_name}" );

		$due_filter = self::db_supports_status() ? "status = 'pending' AND " : '';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Live stats query.
		$due_now = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(id) FROM {$table_name} WHERE {$due_filter}next_attempt_at <= %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name plugin-owned; filter is a fixed literal.
				$now
			)
		);

		$stats['ready']        = true;
		$stats['pending']      = max( 0, $pending );
		$stats['due_now']      = max( 0, $due_now );
		$stats['max_attempts'] = max( 0, $max_attempts );
		$stats['oldest_next']  = sanitize_text_field( $oldest_next );

		return $stats;
	}

	/**
	 * Return a queued row for a specific event, if present.
	 *
	 * @param string $event_name Event name.
	 * @param string $event_id Event ID.
	 * @return array<string,mixed>
	 */
	public static function find_event_row( string $event_name, string $event_id ): array {
		global $wpdb;

		$event_name = sanitize_key( $event_name );
		$event_id   = sanitize_text_field( $event_id );
		if ( '' === $event_name || '' === $event_id || ! self::table_exists() ) {
			return array();
		}

		$table_name = esc_sql( self::get_table_name() );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live queue lookup for diagnostics.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT event_name, event_id, adapter, attempts, next_attempt_at, last_error FROM {$table_name} WHERE event_name = %s AND event_id = %s LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin-owned table.
				$event_name,
				$event_id
			),
			ARRAY_A
		);

		return is_array( $row ) ? $row : array();
	}
}
