<?php
/**
 * WhatsApp reference-code store.
 *
 * @package ClickTrail
 */

namespace CLICUTCL\Database;

use CLICUTCL\Settings\Attribution_Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Maps a short `CT-<code>` reference, sent in a pre-filled WhatsApp message, back to the
 * attribution snapshot of the visitor who clicked (`{prefix}clicutcl_whatsapp_refs`).
 *
 * The builders are pure (no `$wpdb`), so the validation, snapshot shape and TTL are unit-testable;
 * create()/find()/purge_expired()/delete_by_visitor_ids() are the thin `$wpdb` wrappers.
 */
class Whatsapp_Ref_Store {

	/**
	 * Table suffix after `$wpdb->prefix`.
	 */
	public const TABLE_SUFFIX = 'clicutcl_whatsapp_refs';

	/**
	 * Click-ID keys a snapshot may select from (the D3 selection order).
	 *
	 * @var string[]
	 */
	public const SELECTABLE_CLICK_IDS = array( 'gclid', 'wbraid', 'gbraid', 'fbclid', 'ttclid', 'msclkid', 'twclid', 'li_fat_id', 'sccid', 'epik' );

	/**
	 * Default ceiling on rows in the table; a public route writes here, so it must be bounded.
	 */
	private const DEFAULT_MAX_ROWS = 50000;

	/**
	 * Default ceiling on creations per (`visitor_id`, client IP) pair per counter window.
	 */
	private const DEFAULT_MAX_PER_VISITOR = 20;

	/**
	 * Default ceiling on creations per client IP per counter window.
	 */
	private const DEFAULT_MAX_PER_IP = 100;

	/**
	 * Seconds a creation counter lives (opened by the first creation it counts).
	 */
	private const COUNTER_WINDOW = DAY_IN_SECONDS;

	/**
	 * Oldest rows evicted in one statement when the table is full of live rows.
	 */
	private const EVICT_BATCH = 500;

	/**
	 * Transient holding the cached table row count.
	 */
	private const COUNT_TRANSIENT = 'clicutcl_whatsapp_refs_count';

	/**
	 * Seconds the cached row count lives; inserts bump it and purges drop it.
	 */
	private const COUNT_TTL = 300;

	/**
	 * Rows deleted per purge statement.
	 */
	private const PURGE_BATCH = 1000;

	/**
	 * Purge statements per cleanup run.
	 */
	private const PURGE_MAX_BATCHES = 20;

	/**
	 * Table name for the current site.
	 *
	 * @return string
	 */
	public static function table_name(): string {
		global $wpdb;
		return $wpdb->prefix . self::TABLE_SUFFIX;
	}

	/**
	 * Normalise a code typed or pasted by a person: optional `CT-` prefix, any case, exactly 8 base32
	 * characters. Returns '' when it is not a valid code.
	 *
	 * @param string $raw Raw code.
	 * @return string Upper-case code without prefix, or ''.
	 */
	public static function normalize_code( string $raw ): string {
		$code = strtoupper( trim( $raw ) );
		if ( 0 === strpos( $code, 'CT-' ) ) {
			$code = substr( $code, 3 );
		}

		return 1 === preg_match( '/^[A-Z2-7]{8}$/D', $code ) ? $code : '';
	}

	/**
	 * Whether a client-supplied code is already in canonical form (upper case, no prefix).
	 *
	 * @param string $code Code.
	 * @return bool
	 */
	public static function is_canonical_code( string $code ): bool {
		return 1 === preg_match( '/^[A-Z2-7]{8}$/D', $code );
	}

	/**
	 * Retention (days) the rows live: the attribution cookie duration, like the daily cleanup.
	 *
	 * @return int
	 */
	public static function retention_days(): int {
		$days = ( new Attribution_Settings() )->get_cookie_duration();
		return $days < 1 ? 90 : $days;
	}

	/**
	 * Arrange sanitised flat attribution keys into the stored snapshot shape.
	 *
	 * @param array  $data         Output of the signed-token sanitiser (`ft_*`, `lt_*`, click IDs).
	 * @param string $selected_key Click-ID key the client selected.
	 * @return array{snapshot:array,selected_click_id_key:string,selected_click_id:string}
	 */
	public static function build_snapshot( array $data, string $selected_key ): array {
		$snapshot = array(
			'first_touch' => array(),
			'last_touch'  => array(),
			'click_ids'   => array(),
		);

		foreach ( $data as $key => $value ) {
			$key   = (string) $key;
			$value = (string) $value;
			if ( 0 === strpos( $key, 'ft_' ) ) {
				$snapshot['first_touch'][ substr( $key, 3 ) ] = $value;
			} elseif ( 0 === strpos( $key, 'lt_' ) ) {
				$snapshot['last_touch'][ substr( $key, 3 ) ] = $value;
			} elseif ( in_array( $key, self::SELECTABLE_CLICK_IDS, true ) || in_array( $key, array( 'rdt_cid', 'pin_cid', 'snap_cid', 'mc_cid', 'mc_eid', 'dclid' ), true ) ) {
				$snapshot['click_ids'][ $key ] = $value;
			}
		}

		$selected_key = in_array( $selected_key, self::SELECTABLE_CLICK_IDS, true ) ? $selected_key : '';
		if ( '' !== $selected_key && empty( $snapshot['click_ids'][ $selected_key ] ) ) {
			$selected_key = '';
		}

		return array(
			'snapshot'              => $snapshot,
			'selected_click_id_key' => $selected_key,
			'selected_click_id'     => '' !== $selected_key ? $snapshot['click_ids'][ $selected_key ] : '',
		);
	}

	/**
	 * Build the row to insert, or null when there is nothing worth mapping or the code is invalid.
	 *
	 * @param string $code           Canonical code.
	 * @param array  $data           Sanitised flat attribution keys.
	 * @param string $selected_key   Selected click-ID key.
	 * @param string $visitor_id     `ct_visitor_id` of the browser.
	 * @param int    $blog_id        Current blog ID.
	 * @param int    $retention_days Retention in days (TTL).
	 * @param int    $now            Unix timestamp of creation.
	 * @return array<string,mixed>|null
	 */
	public static function build_row( string $code, array $data, string $selected_key, string $visitor_id, int $blog_id, int $retention_days, int $now ): ?array {
		if ( ! self::is_canonical_code( $code ) || empty( $data ) ) {
			return null;
		}

		$built = self::build_snapshot( $data, $selected_key );
		$json  = wp_json_encode( $built['snapshot'] );
		if ( ! is_string( $json ) ) {
			return null;
		}

		return array(
			'blog_id'               => $blog_id,
			'code'                  => $code,
			'visitor_id'            => substr( sanitize_text_field( $visitor_id ), 0, 64 ),
			'selected_click_id_key' => $built['selected_click_id_key'],
			'selected_click_id'     => substr( $built['selected_click_id'], 0, 128 ),
			'snapshot'              => $json,
			'created_at'            => gmdate( 'Y-m-d H:i:s', $now ),
			'expires_at'            => gmdate( 'Y-m-d H:i:s', $now + max( 1, $retention_days ) * DAY_IN_SECONDS ),
		);
	}

	/**
	 * Keyed hash of a client IP for the creation counters. The IP itself is never stored: not in
	 * the table, and not in a counter key.
	 *
	 * @param string $ip Client IP.
	 * @return string 32 hex characters.
	 */
	public static function hash_client_ip( string $ip ): string {
		return substr( hash_hmac( 'sha256', $ip, wp_salt( 'auth' ) ), 0, 32 );
	}

	/**
	 * Counter key for creations from one client IP.
	 *
	 * @param string $ip_hash Output of hash_client_ip().
	 * @return string
	 */
	public static function ip_counter_key( string $ip_hash ): string {
		return 'clicutcl_wa_ip_' . $ip_hash;
	}

	/**
	 * Counter key for creations by one (`visitor_id`, client IP) pair. The `visitor_id` is chosen by
	 * the client, so it never counts alone; an empty one is simply the hashed IP on its own.
	 *
	 * @param string $visitor_id `visitor_id` as stored on the row (may be '').
	 * @param string $ip_hash    Output of hash_client_ip().
	 * @return string
	 */
	public static function visitor_counter_key( string $visitor_id, string $ip_hash ): string {
		return 'clicutcl_wa_vis_' . substr( hash( 'sha256', $visitor_id . '|' . $ip_hash ), 0, 32 );
	}

	/**
	 * Insert a row; the unique `(blog_id, code)` key makes a duplicate code a no-op.
	 *
	 * Three ceilings come first, so a public route cannot fill the table:
	 *
	 * - creations per client IP (`clicutcl_whatsapp_ref_max_per_ip`, default 100);
	 * - creations per (`visitor_id`, client IP) pair (`clicutcl_whatsapp_ref_max_per_visitor`,
	 *   default 20); an empty `visitor_id` is keyed on the IP alone;
	 * - rows in the table (`clicutcl_whatsapp_ref_max_rows`, default 50 000; counted from a cached
	 *   figure that inserts bump and purges drop). At the ceiling, expired rows are purged first, the
	 *   rows are re-counted and, if the table is still full, only the oldest rows needed are evicted
	 *   (one batch of at most 500 per request) so a flood
	 *   cannot keep the feature down for the retention period.
	 *
	 * The two per-client ceilings are counters over a 24-hour window opened by the first creation
	 * they count (transient, so the object cache when there is one), keyed on a hash of the IP. The
	 * read-modify-write is not atomic: concurrent requests can overshoot a little, which is
	 * acceptable for an abuse bound.
	 *
	 * @param array<string,mixed> $row     Row built by build_row().
	 * @param string              $ip_hash Output of hash_client_ip() for the requesting client.
	 * @return string `created`, `collision`, `ip_limit`, `visitor_limit`, `capacity` or `unavailable`.
	 */
	public static function create( array $row, string $ip_hash ): string {
		global $wpdb;

		$table = self::table_name();
		if ( ! self::table_exists( $table ) ) {
			return 'unavailable';
		}

		$max_per_ip = max( 1, (int) apply_filters( 'clicutcl_whatsapp_ref_max_per_ip', self::DEFAULT_MAX_PER_IP ) );
		$ip_key     = self::ip_counter_key( $ip_hash );
		if ( self::counter_get( $ip_key ) >= $max_per_ip ) {
			return 'ip_limit';
		}

		$max_per_visitor = max( 1, (int) apply_filters( 'clicutcl_whatsapp_ref_max_per_visitor', self::DEFAULT_MAX_PER_VISITOR ) );
		$visitor_key     = self::visitor_counter_key( (string) $row['visitor_id'], $ip_hash );
		if ( self::counter_get( $visitor_key ) >= $max_per_visitor ) {
			return 'visitor_limit';
		}

		$max_rows = max( 1, (int) apply_filters( 'clicutcl_whatsapp_ref_max_rows', self::DEFAULT_MAX_ROWS ) );
		if ( self::row_count( $table ) >= $max_rows && ! self::make_room( $table, $max_rows ) ) {
			return 'capacity';
		}

		$columns      = implode( ', ', array_keys( $row ) );
		$placeholders = implode( ', ', array_fill( 0, count( $row ), '%s' ) );
		// ON DUPLICATE KEY UPDATE id = id affects 0 rows for an existing code, 1 for a new one.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table and columns are plugin-owned; every value is prepared.
		$affected = $wpdb->query( $wpdb->prepare( "INSERT INTO {$table} ({$columns}) VALUES ({$placeholders}) ON DUPLICATE KEY UPDATE id = id", array_values( $row ) ) );

		if ( false === $affected ) {
			return 'unavailable';
		}
		if ( 1 !== (int) $affected ) {
			return 'collision';
		}

		self::counter_bump( $ip_key );
		self::counter_bump( $visitor_key );

		$cached = get_transient( self::COUNT_TRANSIENT );
		if ( false !== $cached ) {
			set_transient( self::COUNT_TRANSIENT, (int) $cached + 1, self::COUNT_TTL );
		}

		return 'created';
	}

	/**
	 * Free room in a table the cached count says is full: purge expired rows, re-count (the cached
	 * figure can be stale-high after purges and must not cause live rows to be evicted), and, if the
	 * table really is full, evict only the oldest rows needed (lowest `id`, the creation order),
	 * at most one bounded batch per request.
	 *
	 * @param string $table    Table name.
	 * @param int    $max_rows Row ceiling.
	 * @return bool Whether there is room for one more row.
	 */
	private static function make_room( string $table, int $max_rows ): bool {
		global $wpdb;

		self::purge_expired( self::retention_days(), time() );
		$count = self::fresh_row_count( $table );
		if ( $count < $max_rows ) {
			return true;
		}

		$batch = min( self::EVICT_BATCH, $count - $max_rows + 1 );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin-owned table name; bounded eviction of the oldest rows.
		$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} ORDER BY id ASC LIMIT %d", $batch ) );
		if ( false === $deleted || (int) $deleted < 1 ) {
			return false;
		}

		$count -= (int) $deleted;
		set_transient( self::COUNT_TRANSIENT, max( 0, $count ), self::COUNT_TTL );

		return $count < $max_rows;
	}

	/**
	 * Creations counted under a key within its window.
	 *
	 * @param string $key Counter key.
	 * @return int
	 */
	private static function counter_get( string $key ): int {
		$state = get_transient( $key );
		if ( ! is_array( $state ) || ! isset( $state['n'], $state['exp'] ) || (int) $state['exp'] <= time() ) {
			return 0;
		}

		return (int) $state['n'];
	}

	/**
	 * Count one creation under a key; the first one in a window opens it.
	 *
	 * @param string $key Counter key.
	 * @return void
	 */
	private static function counter_bump( string $key ): void {
		$now   = time();
		$state = get_transient( $key );
		if ( ! is_array( $state ) || ! isset( $state['n'], $state['exp'] ) || (int) $state['exp'] <= $now ) {
			$state = array(
				'n'   => 0,
				'exp' => $now + self::COUNTER_WINDOW,
			);
		}

		$state['n'] = (int) $state['n'] + 1;
		set_transient( $key, $state, max( 1, (int) $state['exp'] - $now ) );
	}

	/**
	 * Rows in the table, from a short-lived cached count.
	 *
	 * @param string $table Table name.
	 * @return int
	 */
	private static function row_count( string $table ): int {
		$cached = get_transient( self::COUNT_TRANSIENT );
		if ( false !== $cached ) {
			return (int) $cached;
		}

		return self::fresh_row_count( $table );
	}

	/**
	 * Count the rows now and refresh the cached figure.
	 *
	 * @param string $table Table name.
	 * @return int
	 */
	private static function fresh_row_count( string $table ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin-owned table name; no user input.
		$count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
		set_transient( self::COUNT_TRANSIENT, $count, self::COUNT_TTL );

		return $count;
	}

	/**
	 * Look a code up. Unknown, malformed and expired codes all give null.
	 *
	 * @param string $raw_code Code as typed (optional `CT-` prefix, any case).
	 * @param int    $blog_id  Blog ID.
	 * @param int    $now      Unix timestamp used for the expiry check.
	 * @return array<string,mixed>|null
	 */
	public static function find( string $raw_code, int $blog_id, int $now ): ?array {
		global $wpdb;

		$code  = self::normalize_code( $raw_code );
		$table = self::table_name();
		if ( '' === $code || ! self::table_exists( $table ) ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin-owned table name.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin-owned table name.
				"SELECT code, visitor_id, selected_click_id_key, selected_click_id, snapshot, created_at, expires_at FROM {$table} WHERE blog_id = %d AND code = %s AND expires_at > %s LIMIT 1",
				$blog_id,
				$code,
				gmdate( 'Y-m-d H:i:s', $now )
			),
			ARRAY_A
		);
		if ( ! is_array( $row ) ) {
			return null;
		}

		return self::format_row( $row );
	}

	/**
	 * Rows held for the given visitor IDs, newest first (privacy export).
	 *
	 * @param string[] $visitor_ids Visitor IDs.
	 * @param int      $blog_id     Blog ID.
	 * @param int      $limit       Maximum rows.
	 * @return array<int,array<string,mixed>> Rows shaped like find().
	 */
	public static function find_by_visitor_ids( array $visitor_ids, int $blog_id, int $limit = 500 ): array {
		global $wpdb;

		$visitor_ids = array_values( array_unique( array_filter( array_map( 'strval', $visitor_ids ) ) ) );
		$table       = self::table_name();
		if ( empty( $visitor_ids ) || ! self::table_exists( $table ) ) {
			return array();
		}

		$placeholders = implode( ', ', array_fill( 0, count( $visitor_ids ), '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Required for privacy export; plugin-owned table, placeholders generated above.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT code, visitor_id, selected_click_id_key, selected_click_id, snapshot, created_at, expires_at FROM {$table} WHERE blog_id = %d AND visitor_id IN ({$placeholders}) ORDER BY created_at DESC LIMIT %d", array_merge( array( $blog_id ), $visitor_ids, array( max( 1, $limit ) ) ) ), ARRAY_A );

		return array_map( array( self::class, 'format_row' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Shape a table row for lookup and export.
	 *
	 * @param array<string,mixed> $row Table row.
	 * @return array<string,mixed>
	 */
	private static function format_row( array $row ): array {
		$snapshot = json_decode( (string) $row['snapshot'], true );
		$snapshot = is_array( $snapshot ) ? $snapshot : array();
		$key      = (string) $row['selected_click_id_key'];
		$selected = $snapshot['click_ids'][ $key ] ?? null;

		return array(
			'code'              => 'CT-' . $row['code'],
			'created_at'        => $row['created_at'],
			'expires_at'        => $row['expires_at'],
			'visitor_id'        => $row['visitor_id'],
			'selected_click_id' => array(
				'key'   => $row['selected_click_id_key'],
				// The column holds 128 characters; the snapshot holds the whole ID.
				'value' => is_string( $selected ) && '' !== $selected ? $selected : $row['selected_click_id'],
			),
			'attribution'       => array(
				'first_touch' => isset( $snapshot['first_touch'] ) && is_array( $snapshot['first_touch'] ) ? $snapshot['first_touch'] : array(),
				'last_touch'  => isset( $snapshot['last_touch'] ) && is_array( $snapshot['last_touch'] ) ? $snapshot['last_touch'] : array(),
				'click_ids'   => isset( $snapshot['click_ids'] ) && is_array( $snapshot['click_ids'] ) ? $snapshot['click_ids'] : array(),
			),
		);
	}

	/**
	 * Delete expired rows, and rows older than the current retention, in bounded batches.
	 *
	 * @param int $retention_days Current retention in days.
	 * @param int $now            Unix timestamp.
	 * @return int Rows deleted.
	 */
	public static function purge_expired( int $retention_days, int $now ): int {
		global $wpdb;

		$table = self::table_name();
		if ( ! self::table_exists( $table ) ) {
			return 0;
		}

		$total  = 0;
		$now_at = gmdate( 'Y-m-d H:i:s', $now );
		$cutoff = gmdate( 'Y-m-d H:i:s', $now - max( 1, $retention_days ) * DAY_IN_SECONDS );
		for ( $i = 0; $i < self::PURGE_MAX_BATCHES; $i++ ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Cron cleanup on a plugin-owned table.
			$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE expires_at < %s OR created_at < %s LIMIT %d", $now_at, $cutoff, self::PURGE_BATCH ) );
			if ( ! $deleted ) {
				break;
			}
			$total += (int) $deleted;
			if ( $deleted < self::PURGE_BATCH ) {
				break;
			}
		}

		if ( $total > 0 ) {
			delete_transient( self::COUNT_TRANSIENT );
		}

		return $total;
	}

	/**
	 * Delete the rows of the given visitor IDs (privacy eraser).
	 *
	 * @param string[] $visitor_ids Visitor IDs.
	 * @return int|false Rows deleted, false on a database error.
	 */
	public static function delete_by_visitor_ids( array $visitor_ids ) {
		global $wpdb;

		$visitor_ids = array_values( array_unique( array_filter( array_map( 'strval', $visitor_ids ) ) ) );
		$table       = self::table_name();
		if ( empty( $visitor_ids ) ) {
			return 0;
		}
		if ( ! self::table_exists( $table ) ) {
			return empty( $wpdb->last_error ) ? 0 : false; // A failed check does not mean that there is no table.
		}

		$placeholders = implode( ', ', array_fill( 0, count( $visitor_ids ), '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Required for privacy erasure; plugin-owned table, placeholders generated above.
		$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE visitor_id IN ({$placeholders})", $visitor_ids ) );
		delete_transient( self::COUNT_TRANSIENT );

		return $deleted;
	}

	/**
	 * Collect the browser visitor IDs recorded in logged event rows (`clicutcl_events.event_data`).
	 *
	 * @param array<int,array<string,mixed>> $rows Rows with an `event_data` JSON column.
	 * @return string[]
	 */
	public static function visitor_ids_from_event_rows( array $rows ): array {
		$ids = array();
		foreach ( $rows as $row ) {
			$decoded = isset( $row['event_data'] ) ? json_decode( (string) $row['event_data'], true ) : null;
			if ( is_array( $decoded ) ) {
				self::collect_visitor_ids( $decoded, $ids );
			}
		}

		return array_values( array_unique( $ids ) );
	}

	/**
	 * Depth-first search for `visitor_id` string values.
	 *
	 * @param array    $node Decoded JSON node.
	 * @param string[] $ids  Collected IDs (by reference).
	 * @return void
	 */
	private static function collect_visitor_ids( array $node, array &$ids ): void {
		foreach ( $node as $key => $value ) {
			if ( is_array( $value ) ) {
				self::collect_visitor_ids( $value, $ids );
			} elseif ( 'visitor_id' === $key && is_string( $value ) && '' !== $value && strlen( $value ) <= 64 ) {
				$ids[] = $value;
			}
		}
	}

	/**
	 * Whether the plugin-owned table exists.
	 *
	 * @param string $table Table name.
	 * @return bool
	 */
	private static function table_exists( string $table ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Lightweight metadata check on a plugin-owned table.
		return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table;
	}
}
