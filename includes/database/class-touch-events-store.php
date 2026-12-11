<?php
/**
 * Structured touch-events write path (Pro-reporting foundation).
 *
 * @package ClickTrail
 */

namespace CLICUTCL\Database;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/../tracking/class-interaction-classifier.php';

use CLICUTCL\Tracking\Interaction_Classifier;

/**
 * Writes one row per touch/conversion event to `{prefix}clicutcl_touch_events`.
 *
 * The build_row() method is pure (no $wpdb access) so it is unit-testable
 * without a DB harness; record()/insert() are the thin impure wrapper around it.
 */
class Touch_Events_Store {

	/**
	 * Server-side intake paths that may write a row. `source_channel` comes from the
	 * event payload, which the public browser route lets a visitor set, so the
	 * Conversions screen trusts only this value, which the caller sets from the
	 * route that received the event.
	 *
	 * @var array<string,true>
	 */
	public const INTAKES = array(
		'server'    => true,
		'webhook'   => true,
		'lifecycle' => true,
		'browser'   => true,
		'unknown'   => true,
	);

	/**
	 * Columns schema 6 added to the touch events table. A site still at
	 * Installer::TOUCH_EVENTS_LEGACY_DB_VERSION (1.15.0, 1.16.0) has none of them.
	 *
	 * @var string[]
	 */
	public const SCHEMA_6_COLUMNS = array( 'intake', 'integration', 'landing_path' );

	/**
	 * Record a normalized Server_Side\Event payload, subject to consent.
	 *
	 * @param array  $event_data      Event::to_array() payload.
	 * @param bool   $consent_allowed Result of Dispatcher::consent_allows() for this event.
	 * @param int    $blog_id         Current blog ID (1 on single-site).
	 * @param string $intake          Route that received the event (see INTAKES).
	 * @param string $integration     Integration key when the caller knows it (e.g. a webhook provider).
	 * @param array  $signals         Server-side request facts for Interaction_Classifier (`listed_automation_ua`).
	 * @return void
	 */
	public static function record( array $event_data, bool $consent_allowed, int $blog_id, string $intake = 'unknown', string $integration = '', array $signals = array() ): void {
		$row = self::build_row( $event_data, $consent_allowed, $blog_id, $intake, $integration, $signals );
		if ( null === $row ) {
			return;
		}

		// The interaction / conversion-origin columns are optional (schema 7): until the installer
		// has confirmed them, write the schema-6 columns only so no conversion goes unrecorded.
		if ( ! Installer::touch_events_provenance_ready() ) {
			$row = array_diff_key( $row, array_flip( Interaction_Classifier::COLUMNS ) );
		}

		// A site upgraded from 1.x stays at schema 5 until the upgrade runs in an admin, cron or
		// WP-CLI request: write the columns its table has. Readers trust these intake-less rows
		// only for the conversion names the browser route rejects, as for every pre-schema-6 row.
		if ( (int) get_option( Installer::DB_VERSION_OPTION, 0 ) < Installer::TOUCH_EVENTS_MIN_DB_VERSION ) {
			$row = array_diff_key( $row, array_flip( array_merge( self::SCHEMA_6_COLUMNS, Interaction_Classifier::COLUMNS ) ) );
		}

		self::insert( $row );
	}

	/**
	 * Build the row to insert, or null to skip the write entirely.
	 *
	 * Consent gate mirrors Dispatcher::consent_allows(): when consent is
	 * required and not granted, the write is skipped outright rather than
	 * persisting a partial/anonymous row -- simplest option of the two the
	 * roadmap allows, and it keeps this table free of an ungated hit ledger.
	 *
	 * @param array  $event_data      Event::to_array() payload.
	 * @param bool   $consent_allowed Whether consent allows this write.
	 * @param int    $blog_id         Current blog ID.
	 * @param string $intake          Route that received the event (see INTAKES).
	 * @param string $integration     Integration key supplied by the caller, if any.
	 * @param array  $signals         Server-side request facts for Interaction_Classifier (`listed_automation_ua`).
	 * @return array<string,mixed>|null
	 */
	public static function build_row( array $event_data, bool $consent_allowed, int $blog_id, string $intake = 'unknown', string $integration = '', array $signals = array() ): ?array {
		if ( ! $consent_allowed ) {
			return null;
		}

		$event_name = isset( $event_data['event_name'] ) ? sanitize_key( (string) $event_data['event_name'] ) : '';
		if ( '' === $event_name ) {
			return null;
		}

		$meta        = isset( $event_data['meta'] ) && is_array( $event_data['meta'] ) ? $event_data['meta'] : array();
		$commerce    = isset( $event_data['commerce'] ) && is_array( $event_data['commerce'] ) ? $event_data['commerce'] : array();
		$identity    = isset( $event_data['identity'] ) && is_array( $event_data['identity'] ) ? $event_data['identity'] : array();
		$attribution = isset( $event_data['attribution'] ) && is_array( $event_data['attribution'] ) ? $event_data['attribution'] : array();
		$touch       = self::extract_touch_fields( $attribution );

		$session_id   = isset( $meta['session_id'] ) ? sanitize_text_field( (string) $meta['session_id'] ) : '';
		$hashed_email = isset( $identity['hashed_email'] ) ? sanitize_text_field( (string) $identity['hashed_email'] ) : '';
		// Pseudonymous visitor key only -- never a raw email or IP. Prefer the
		// hashed identity (stable across sessions) and fall back to the session
		// cookie ID when no identity has been resolved for this event.
		$visitor_id = '' !== $hashed_email ? $hashed_email : $session_id;

		$order_id = 0;
		if ( isset( $meta['order_id'] ) ) {
			$order_id = absint( $meta['order_id'] );
		} elseif ( isset( $commerce['order_id'] ) ) {
			$order_id = absint( $commerce['order_id'] );
		}

		$timestamp = isset( $event_data['timestamp'] ) ? absint( $event_data['timestamp'] ) : time();
		$event_id  = isset( $event_data['event_id'] ) ? sanitize_text_field( (string) $event_data['event_id'] ) : '';

		$row_intake      = isset( self::INTAKES[ $intake ] ) ? $intake : 'unknown';
		$integration_key = self::integration_key( $event_data, $meta, $integration );
		// Clamped again here, at the point of writing; the classifier reads no acquisition field.
		$classification = Interaction_Classifier::from_row(
			Interaction_Classifier::classify( $event_data, $row_intake, (string) $integration_key, $signals )
		);

		return array(
			'blog_id'                      => $blog_id,
			'visitor_id'                   => $visitor_id,
			'session_id'                   => $session_id,
			'event_name'                   => $event_name,
			'event_id'                     => '' !== $event_id ? $event_id : null,
			'event_key'                    => '' !== $event_id ? hash( 'sha256', wp_json_encode( array( $event_name, $event_id ) ) ) : null,
			'funnel_stage'                 => isset( $meta['funnel_stage'] ) && '' !== $meta['funnel_stage'] ? sanitize_key( (string) $meta['funnel_stage'] ) : 'unknown',
			'source_channel'               => isset( $event_data['source'] ) && '' !== $event_data['source'] ? sanitize_key( (string) $event_data['source'] ) : 'web',
			'touch_source'                 => $touch['touch_source'],
			'touch_medium'                 => $touch['touch_medium'],
			'touch_campaign'               => $touch['touch_campaign'],
			'ft_source'                    => $touch['ft_source'],
			'ft_medium'                    => $touch['ft_medium'],
			'ft_campaign'                  => $touch['ft_campaign'],
			'order_id'                     => $order_id > 0 ? $order_id : null,
			'amount'                       => isset( $commerce['value'] ) && is_numeric( $commerce['value'] ) ? (float) $commerce['value'] : null,
			'currency'                     => isset( $commerce['currency'] ) && '' !== $commerce['currency'] ? sanitize_text_field( (string) $commerce['currency'] ) : null,
			'intake'                       => $row_intake,
			'integration'                  => $integration_key,
			'landing_path'                 => self::landing_path( $attribution ),
			'interaction_type'             => $classification['interaction_type'],
			'interaction_provenance'       => $classification['interaction_provenance'],
			'conversion_origin'            => $classification['conversion_origin'],
			'conversion_origin_provenance' => $classification['conversion_origin_provenance'],
			'created_at'                   => gmdate( 'Y-m-d H:i:s', $timestamp ),
		);
	}

	/**
	 * Integration that produced the event: the caller's value, else the form platform,
	 * else the commerce platform recorded in meta. Null when none is known.
	 *
	 * @param array  $event_data Event payload.
	 * @param array  $meta       Event meta.
	 * @param string $supplied   Caller-supplied integration key.
	 * @return string|null
	 */
	private static function integration_key( array $event_data, array $meta, string $supplied ): ?string {
		$form = isset( $event_data['form'] ) && is_array( $event_data['form'] ) ? $event_data['form'] : array();
		$key  = self::first_present( $supplied, $form['platform'] ?? null );
		if ( null === $key ) {
			$key = self::first_present( $meta['platform'] ?? null, null );
		}
		if ( null === $key ) {
			return null;
		}
		$key = substr( sanitize_key( $key ), 0, 40 );
		return '' !== $key ? $key : null;
	}

	/**
	 * Path of the landing page (last touch, else first touch): no scheme, host,
	 * query or fragment, so tokens or emails carried in a landing URL's query
	 * string are never stored here.
	 *
	 * @param array $attribution Raw attribution payload.
	 * @return string|null
	 */
	public static function landing_path( array $attribution ): ?string {
		$ft  = isset( $attribution['first_touch'] ) && is_array( $attribution['first_touch'] ) ? $attribution['first_touch'] : array();
		$lt  = isset( $attribution['last_touch'] ) && is_array( $attribution['last_touch'] ) ? $attribution['last_touch'] : array();
		$url = self::first_present( $lt['landing_page'] ?? null, $attribution['lt_landing_page'] ?? null );
		if ( null === $url ) {
			$url = self::first_present( $ft['landing_page'] ?? null, $attribution['ft_landing_page'] ?? null );
		}
		if ( null === $url ) {
			return null;
		}
		$path = wp_parse_url( $url, PHP_URL_PATH );
		if ( ! is_string( $path ) || '' === $path || '/' !== $path[0] ) {
			return null;
		}
		$path = sanitize_text_field( $path );
		return '' !== $path ? substr( $path, 0, 255 ) : null;
	}

	/**
	 * Derive first/last-touch source/medium/campaign from either attribution
	 * shape in use across the codebase: nested {first_touch:{source,...},
	 * last_touch:{...}} (WooCommerce order meta) or flat ft_ / lt_ prefixed keys
	 * (browser events, forms). "Current touch" is last-touch when present,
	 * else first-touch.
	 *
	 * @param array $attribution Raw attribution payload.
	 * @return array{ft_source:?string,ft_medium:?string,ft_campaign:?string,touch_source:?string,touch_medium:?string,touch_campaign:?string}
	 */
	private static function extract_touch_fields( array $attribution ): array {
		$ft = isset( $attribution['first_touch'] ) && is_array( $attribution['first_touch'] ) ? $attribution['first_touch'] : array();
		$lt = isset( $attribution['last_touch'] ) && is_array( $attribution['last_touch'] ) ? $attribution['last_touch'] : array();

		$ft_source   = self::first_present( $ft['source'] ?? null, $attribution['ft_source'] ?? null );
		$ft_medium   = self::first_present( $ft['medium'] ?? null, $attribution['ft_medium'] ?? null );
		$ft_campaign = self::first_present( $ft['campaign'] ?? null, $attribution['ft_campaign'] ?? null );
		$lt_source   = self::first_present( $lt['source'] ?? null, $attribution['lt_source'] ?? null );
		$lt_medium   = self::first_present( $lt['medium'] ?? null, $attribution['lt_medium'] ?? null );
		$lt_campaign = self::first_present( $lt['campaign'] ?? null, $attribution['lt_campaign'] ?? null );

		return array(
			'ft_source'      => null !== $ft_source ? sanitize_text_field( $ft_source ) : null,
			'ft_medium'      => null !== $ft_medium ? sanitize_text_field( $ft_medium ) : null,
			'ft_campaign'    => null !== $ft_campaign ? sanitize_text_field( $ft_campaign ) : null,
			'touch_source'   => null !== $lt_source ? sanitize_text_field( $lt_source ) : ( null !== $ft_source ? sanitize_text_field( $ft_source ) : null ),
			'touch_medium'   => null !== $lt_medium ? sanitize_text_field( $lt_medium ) : ( null !== $ft_medium ? sanitize_text_field( $ft_medium ) : null ),
			'touch_campaign' => null !== $lt_campaign ? sanitize_text_field( $lt_campaign ) : ( null !== $ft_campaign ? sanitize_text_field( $ft_campaign ) : null ),
		);
	}

	/**
	 * Return the first non-empty scalar of the two candidates, as a string.
	 *
	 * @param mixed $primary   Preferred value.
	 * @param mixed $secondary Fallback value.
	 * @return string|null
	 */
	private static function first_present( $primary, $secondary ): ?string {
		if ( is_scalar( $primary ) && '' !== (string) $primary ) {
			return (string) $primary;
		}
		if ( is_scalar( $secondary ) && '' !== (string) $secondary ) {
			return (string) $secondary;
		}
		return null;
	}

	/**
	 * Insert the row into the touch events table.
	 *
	 * @param array<string,mixed> $row Row built by build_row().
	 * @return void
	 */
	private static function insert( array $row ): void {
		global $wpdb;

		// Do not write an unkeyed row while a schema upgrade is incomplete. Schema 5 (1.15.0,
		// 1.16.0) has the unique key and the columns record() keeps for it; later columns are
		// left out by record() until the installer records the schema that adds them.
		if ( (int) get_option( Installer::DB_VERSION_OPTION, 0 ) < Installer::TOUCH_EVENTS_LEGACY_DB_VERSION ) {
			return;
		}

		$table = $wpdb->prefix . 'clicutcl_touch_events';

		// This fires on every dispatched event, including public REST intake, so a
		// missing table (e.g. dbDelta failed on activation) must fail silently
		// rather than surface a $wpdb error into a WP_DEBUG response. Trust the
		// readiness the Installer recorded; probe only when it never recorded one.
		$ready = Installer::touch_events_table_ready();
		if ( false === $ready ) {
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Lightweight metadata check on plugin-owned table; no core wrapper available.
		if ( null === $ready && $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
			return;
		}

		// The unique key makes concurrent replays atomic. Preserve the first row;
		// unlike INSERT IGNORE, other database errors are not converted to warnings.
		$columns      = implode( ', ', array_keys( $row ) );
		$placeholders = implode( ', ', array_map( static fn( $value ) => null === $value ? 'NULL' : '%s', $row ) );
		$values       = array_values( array_filter( $row, static fn( $value ) => null !== $value ) );
		$on_duplicate = self::on_duplicate_clause( array_keys( $row ) );
		// A table dropped after readiness was recorded must not print into the response;
		// hide_errors() still lets $wpdb log the failure.
		$shown = $wpdb->hide_errors();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table and columns are plugin-owned; placeholders are generated above and every value is prepared.
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$table} ({$columns}) VALUES ({$placeholders}) ON DUPLICATE KEY UPDATE {$on_duplicate}", $values ) );
		$wpdb->show_errors( $shown );
	}

	/**
	 * ON DUPLICATE KEY UPDATE clause for insert().
	 *
	 * A replay keeps the first row, except that a server-side or webhook write replaces a
	 * row the public browser route wrote first under the same event key. Without this a
	 * visitor could post a browser event with a predictable trusted event_id (for example
	 * um_registration_<user_id>) and hide the real conversion, because readers trust rows by
	 * intake. MySQL and MariaDB apply the assignments left to right, so intake is assigned
	 * last and every earlier condition still sees the stored intake.
	 *
	 * @param string[] $columns Inserted column names (plugin-owned constants).
	 * @return string
	 */
	public static function on_duplicate_clause( array $columns ): string {
		if ( ! in_array( 'intake', $columns, true ) ) {
			return 'id = id';
		}
		$upgrade     = "intake = 'browser' AND VALUES(intake) IN ('server','webhook')";
		$assignments = array();
		foreach ( $columns as $column ) {
			if ( in_array( $column, array( 'id', 'blog_id', 'event_key', 'intake' ), true ) ) {
				continue;
			}
			$assignments[] = "{$column} = IF({$upgrade}, VALUES({$column}), {$column})";
		}
		$assignments[] = "intake = IF({$upgrade}, VALUES(intake), intake)";
		return implode( ', ', $assignments );
	}
}
