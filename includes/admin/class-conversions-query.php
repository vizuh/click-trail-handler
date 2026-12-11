<?php
/**
 * Read model for the Conversions screen and its CSV export.
 *
 * @package ClickTrail
 */

namespace CLICUTCL\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads conversions from `{prefix}clicutcl_touch_events`. It writes nothing: every
 * row is one the Dispatcher already recorded (consent-gated, deduplicated by
 * `blog_event_key`, retained and erased with that table).
 *
 * A row counts as a conversion only when its event name is a conversion AND it
 * came in through a server-side route. The public browser route accepts `lead`,
 * `sign_up` and `book_appointment` from any visitor, and its payload can set
 * `source_channel`, so `intake` (set by the receiving route) is what decides.
 * Rows written before `intake` existed (DB v5) are listed only for the event
 * names the browser route has always rejected.
 */
class Conversions_Query {

	/**
	 * Event names that are conversions, with their admin labels.
	 */
	public const CONVERSION_EVENTS = array(
		'form_submission'  => 'Form submission',
		'purchase'         => 'Purchase',
		'lead'             => 'Lead',
		'book_appointment' => 'Booking',
		'sign_up'          => 'Sign-up',
	);

	/**
	 * Intakes whose conversion rows are trusted (never the public browser route).
	 */
	public const TRUSTED_INTAKES = array( 'server', 'webhook' );

	/**
	 * Conversion names the browser route rejects, trusted on pre-`intake` rows.
	 */
	public const LEGACY_TRUSTED_EVENTS = array( 'form_submission', 'purchase' );

	public const STATUS_ATTRIBUTED   = 'attributed';
	public const STATUS_PARTIAL      = 'partial';
	public const STATUS_UNATTRIBUTED = 'unattributed';

	/**
	 * Largest page the screen asks for.
	 */
	public const MAX_PER_PAGE = 100;

	/**
	 * Largest CSV export, in rows. Bounded so one request cannot exhaust PHP time or memory.
	 */
	public const MAX_EXPORT_ROWS = 50000;

	/**
	 * Columns read for the screen and the export. No visitor or session identifier.
	 */
	private const COLUMNS = 'id, event_name, intake, integration, ft_source, ft_medium, ft_campaign, touch_source, touch_medium, touch_campaign, landing_path, order_id, amount, currency, created_at';

	/**
	 * Schema-7 interaction / conversion-origin columns, read only once the installer has confirmed them.
	 */
	private const PROVENANCE_COLUMNS = ', interaction_type, interaction_provenance, conversion_origin, conversion_origin_provenance';

	/**
	 * Attribution status labels.
	 *
	 * @return array<string,string>
	 */
	public static function status_labels(): array {
		return array(
			self::STATUS_ATTRIBUTED   => __( 'Attributed', 'click-trail-handler' ),
			self::STATUS_PARTIAL      => __( 'Partially attributed', 'click-trail-handler' ),
			self::STATUS_UNATTRIBUTED => __( 'No campaign data', 'click-trail-handler' ),
		);
	}

	/**
	 * Translated conversion type labels.
	 *
	 * @return array<string,string>
	 */
	public static function event_labels(): array {
		return array(
			'form_submission'  => __( 'Form submission', 'click-trail-handler' ),
			'purchase'         => __( 'Purchase', 'click-trail-handler' ),
			'lead'             => __( 'Lead', 'click-trail-handler' ),
			'book_appointment' => __( 'Booking', 'click-trail-handler' ),
			'sign_up'          => __( 'Sign-up', 'click-trail-handler' ),
		);
	}

	/**
	 * Attribution status of one row. `touch_*` already falls back to first touch, so
	 * the row has campaign data when any of them is set.
	 *
	 * Attributed: a source plus a medium or campaign. Partially attributed: some
	 * but not that pair. No campaign data: nothing recorded, which is normal for
	 * direct and some organic visits and is not by itself a tracking failure.
	 *
	 * @param array<string,mixed> $row Row with touch_source, touch_medium, touch_campaign.
	 * @return string
	 */
	public static function status_for( array $row ): string {
		$source   = self::present( $row['touch_source'] ?? null );
		$medium   = self::present( $row['touch_medium'] ?? null );
		$campaign = self::present( $row['touch_campaign'] ?? null );

		if ( $source && ( $medium || $campaign ) ) {
			return self::STATUS_ATTRIBUTED;
		}
		if ( ! $source && ! $medium && ! $campaign ) {
			return self::STATUS_UNATTRIBUTED;
		}
		return self::STATUS_PARTIAL;
	}

	/**
	 * Normalize raw request filters. Unknown values are dropped, never passed to SQL.
	 *
	 * @param array<string,mixed> $raw Raw filters (already unslashed).
	 * @return array{from:string,to:string,integration:string,event:string,status:string,source:string,search:string}
	 */
	public static function normalize_filters( array $raw ): array {
		$date = static function ( $value ): string {
			$value = is_scalar( $value ) ? trim( (string) $value ) : '';
			if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ) {
				return '';
			}
			$parts = array_map( 'intval', explode( '-', $value ) );
			return checkdate( $parts[1], $parts[2], $parts[0] ) ? $value : '';
		};
		$text = static function ( $value, int $max ): string {
			$value = is_scalar( $value ) ? sanitize_text_field( (string) $value ) : '';
			return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $max ) : substr( $value, 0, $max );
		};

		$event  = is_scalar( $raw['event'] ?? null ) ? sanitize_key( (string) $raw['event'] ) : '';
		$status = is_scalar( $raw['status'] ?? null ) ? sanitize_key( (string) $raw['status'] ) : '';

		return array(
			'from'        => $date( $raw['from'] ?? '' ),
			'to'          => $date( $raw['to'] ?? '' ),
			'integration' => is_scalar( $raw['integration'] ?? null ) ? substr( sanitize_key( (string) $raw['integration'] ), 0, 40 ) : '',
			'event'       => isset( self::CONVERSION_EVENTS[ $event ] ) ? $event : '',
			'status'      => isset( self::status_labels()[ $status ] ) ? $status : '',
			'source'      => $text( $raw['source'] ?? '', 128 ),
			'search'      => $text( $raw['search'] ?? '', 100 ),
		);
	}

	// Reads of the plugin-owned touch-events table: no core API covers it, and WHERE
	// clauses are assembled only from $wpdb->prepare() fragments in where_sql().
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared

	/**
	 * WHERE clause for the filters, fully prepared. The conversion and trust
	 * conditions are always present, so no filter combination widens the set.
	 *
	 * @param object $db      $wpdb (or a double with prepare() and esc_like()).
	 * @param int    $blog_id Current blog ID.
	 * @param array  $filters Output of normalize_filters().
	 * @param string $tz      Site timezone string or offset ("+01:00"), for the date bounds.
	 * @return string
	 */
	public static function where_sql( $db, int $blog_id, array $filters, string $tz = 'UTC' ): string {
		$events     = array_keys( self::CONVERSION_EVENTS );
		$event_in   = implode( ', ', array_fill( 0, count( $events ), '%s' ) );
		$trusted_in = implode( ', ', array_fill( 0, count( self::TRUSTED_INTAKES ), '%s' ) );
		$legacy_in  = implode( ', ', array_fill( 0, count( self::LEGACY_TRUSTED_EVENTS ), '%s' ) );
		$clauses    = array();
		$clauses[]  = $db->prepare( 'blog_id = %d', $blog_id );
		$clauses[]  = $db->prepare( "event_name IN ( {$event_in} )", ...$events );
		$clauses[]  = $db->prepare( "( intake IN ( {$trusted_in} ) OR ( intake IS NULL AND event_name IN ( {$legacy_in} ) ) )", ...array_merge( self::TRUSTED_INTAKES, self::LEGACY_TRUSTED_EVENTS ) );

		if ( '' !== $filters['from'] ) {
			$clauses[] = $db->prepare( 'created_at >= %s', self::to_utc( $filters['from'] . ' 00:00:00', $tz ) );
		}
		if ( '' !== $filters['to'] ) {
			$clauses[] = $db->prepare( 'created_at <= %s', self::to_utc( $filters['to'] . ' 23:59:59', $tz ) );
		}
		if ( '' !== $filters['integration'] ) {
			$clauses[] = $db->prepare( 'integration = %s', $filters['integration'] );
		}
		if ( '' !== $filters['event'] ) {
			$clauses[] = $db->prepare( 'event_name = %s', $filters['event'] );
		}
		if ( '' !== $filters['source'] ) {
			$clauses[] = $db->prepare( '( ft_source = %s OR touch_source = %s )', $filters['source'], $filters['source'] );
		}
		if ( '' !== $filters['search'] ) {
			$like      = '%' . $db->esc_like( $filters['search'] ) . '%';
			$clauses[] = $db->prepare(
				'( ft_campaign LIKE %s OR touch_campaign LIKE %s OR ft_source LIKE %s OR touch_source LIKE %s OR ft_medium LIKE %s OR touch_medium LIKE %s OR landing_path LIKE %s )',
				$like,
				$like,
				$like,
				$like,
				$like,
				$like,
				$like
			);
		}

		$has = '( touch_source IS NOT NULL AND touch_source <> \'\' )';
		$med = '( ( touch_medium IS NOT NULL AND touch_medium <> \'\' ) OR ( touch_campaign IS NOT NULL AND touch_campaign <> \'\' ) )';
		if ( self::STATUS_ATTRIBUTED === $filters['status'] ) {
			$clauses[] = "( {$has} AND {$med} )";
		} elseif ( self::STATUS_UNATTRIBUTED === $filters['status'] ) {
			$clauses[] = "( NOT {$has} AND NOT {$med} )";
		} elseif ( self::STATUS_PARTIAL === $filters['status'] ) {
			$clauses[] = "( ( {$has} AND NOT {$med} ) OR ( NOT {$has} AND {$med} ) )";
		}

		return 'WHERE ' . implode( ' AND ', $clauses );
	}

	/**
	 * Convert a site-local datetime string to the UTC string stored in created_at.
	 *
	 * @param string $local Local "Y-m-d H:i:s".
	 * @param string $tz    Timezone identifier or "+HH:MM" offset.
	 * @return string
	 */
	public static function to_utc( string $local, string $tz ): string {
		try {
			$zone = new \DateTimeZone( '' !== $tz ? $tz : 'UTC' );
		} catch ( \Exception $e ) {
			$zone = new \DateTimeZone( 'UTC' );
		}
		$date = \DateTime::createFromFormat( 'Y-m-d H:i:s', $local, $zone );
		if ( ! $date ) {
			return $local;
		}
		$date->setTimezone( new \DateTimeZone( 'UTC' ) );
		return $date->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Whether the touch events table can be read with the columns this screen needs.
	 *
	 * @return bool
	 */
	public static function storage_ready(): bool {
		if ( ! class_exists( '\\CLICUTCL\\Database\\Installer' ) ) {
			return false;
		}
		if ( (int) get_option( \CLICUTCL\Database\Installer::DB_VERSION_OPTION, 0 ) < \CLICUTCL\Database\Installer::TOUCH_EVENTS_MIN_DB_VERSION ) {
			return false;
		}
		return false !== \CLICUTCL\Database\Installer::touch_events_table_ready();
	}

	/**
	 * Select list for page() and each(): the base columns, plus the four schema-7 columns when they exist.
	 *
	 * @return string
	 */
	private static function columns(): string {
		$provenance = class_exists( '\\CLICUTCL\\Database\\Installer' ) && \CLICUTCL\Database\Installer::touch_events_provenance_ready();
		return self::COLUMNS . ( $provenance ? self::PROVENANCE_COLUMNS : '' );
	}

	/**
	 * One page of conversions, newest first. Deterministic order (created_at, id).
	 *
	 * @param array $filters  Normalized filters.
	 * @param int   $page     1-based page.
	 * @param int   $per_page Rows per page (capped at MAX_PER_PAGE).
	 * @return array{rows:array<int,array<string,mixed>>,total:int}
	 */
	public static function page( array $filters, int $page, int $per_page ): array {
		global $wpdb;

		$per_page = max( 1, min( self::MAX_PER_PAGE, $per_page ) );
		$offset   = ( max( 1, $page ) - 1 ) * $per_page;
		$table    = $wpdb->prefix . 'clicutcl_touch_events';
		$where    = self::where_sql( $wpdb, self::blog_id(), $filters, self::site_timezone() );

		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} {$where}" );
		$rows  = $wpdb->get_results(
			$wpdb->prepare( 'SELECT ' . self::columns() . " FROM {$table} {$where} ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d", $per_page, $offset ),
			ARRAY_A
		);

		return array(
			'rows'  => is_array( $rows ) ? $rows : array(),
			'total' => $total,
		);
	}

	/**
	 * Walk every matching row in id-descending batches (keyset pagination, so each
	 * batch is an indexed range read rather than a growing OFFSET scan).
	 *
	 * @param array    $filters  Normalized filters.
	 * @param callable $callback Called with each row; return false to stop.
	 * @param int      $limit    Maximum rows (capped at MAX_EXPORT_ROWS).
	 * @param int      $batch    Rows per query.
	 * @return int Rows visited.
	 */
	public static function each( array $filters, callable $callback, int $limit = self::MAX_EXPORT_ROWS, int $batch = 500 ): int {
		global $wpdb;

		$limit   = max( 0, min( self::MAX_EXPORT_ROWS, $limit ) );
		$table   = $wpdb->prefix . 'clicutcl_touch_events';
		$where   = self::where_sql( $wpdb, self::blog_id(), $filters, self::site_timezone() );
		$last_id = 0;
		$visited = 0;

		while ( $visited < $limit ) {
			$take  = min( $batch, $limit - $visited );
			$bound = $last_id > 0 ? $wpdb->prepare( ' AND id < %d', $last_id ) : '';
			$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT ' . self::columns() . " FROM {$table} {$where}{$bound} ORDER BY id DESC LIMIT %d", $take ), ARRAY_A );
			if ( ! is_array( $rows ) || array() === $rows ) {
				break;
			}
			foreach ( $rows as $row ) {
				++$visited;
				$last_id = (int) $row['id'];
				if ( false === $callback( $row ) ) {
					return $visited;
				}
			}
			if ( count( $rows ) < $take ) {
				break;
			}
		}

		return $visited;
	}

	/**
	 * Integration keys present among conversions, for the filter dropdown.
	 *
	 * @return string[]
	 */
	public static function integrations(): array {
		global $wpdb;

		$table = $wpdb->prefix . 'clicutcl_touch_events';
		$where = self::where_sql( $wpdb, self::blog_id(), self::normalize_filters( array() ) );
		$keys  = $wpdb->get_col( "SELECT DISTINCT integration FROM {$table} {$where} AND integration IS NOT NULL ORDER BY integration ASC LIMIT 50" );
		return is_array( $keys ) ? array_values( array_filter( array_map( 'sanitize_key', $keys ) ) ) : array();
	}

	/**
	 * Whether this site has at least one trusted conversion, attributed or not. A single LIMIT 1 read.
	 *
	 * @return bool
	 */
	public static function has_conversion(): bool {
		global $wpdb;

		if ( ! self::storage_ready() ) {
			return false;
		}
		$table = $wpdb->prefix . 'clicutcl_touch_events';
		$where = self::where_sql( $wpdb, self::blog_id(), self::normalize_filters( array() ) );
		return null !== $wpdb->get_var( "SELECT id FROM {$table} {$where} LIMIT 1" );
	}

	/**
	 * Whether this site has at least one trusted conversion with full attribution.
	 * Used by the review request; a single indexed LIMIT 1 read.
	 *
	 * @return bool
	 */
	public static function has_attributed_conversion(): bool {
		global $wpdb;

		if ( ! self::storage_ready() ) {
			return false;
		}
		$filters           = self::normalize_filters( array() );
		$filters['status'] = self::STATUS_ATTRIBUTED;
		$table             = $wpdb->prefix . 'clicutcl_touch_events';
		$where             = self::where_sql( $wpdb, self::blog_id(), $filters );
		return null !== $wpdb->get_var( "SELECT id FROM {$table} {$where} LIMIT 1" );
	}
	// phpcs:enable

	/**
	 * Human label for an integration key.
	 *
	 * @param string|null $key Integration key.
	 * @return string
	 */
	public static function integration_label( $key ): string {
		// Keys as stored: the platform string each adapter passes to
		// log_submission(), the WooCommerce/EDD meta platform, or the webhook
		// provider key.
		$labels = array(
			'contact-form-7'  => 'Contact Form 7',
			'elementor_forms' => 'Elementor Forms',
			'everestforms'    => 'Everest Forms',
			'fluentform'      => 'Fluent Forms',
			'formidable'      => 'Formidable Forms',
			'forminator'      => 'Forminator',
			'gravityforms'    => 'Gravity Forms',
			'jetformbuilder'  => 'JetFormBuilder',
			'kadence_forms'   => 'Kadence Blocks Forms',
			'metform'         => 'MetForm',
			'ninjaforms'      => 'Ninja Forms',
			'sureforms'       => 'SureForms',
			'wpforms'         => 'WPForms',
			'woocommerce'     => 'WooCommerce',
			'edd'             => 'Easy Digital Downloads',
			'ultimate-member' => 'Ultimate Member',
			'calendly'        => 'Calendly',
			'hubspot'         => 'HubSpot',
			'typeform'        => 'Typeform',
		);
		$key    = is_string( $key ) ? sanitize_key( $key ) : '';
		if ( '' === $key ) {
			return __( 'Not recorded', 'click-trail-handler' );
		}
		return $labels[ $key ] ?? $key;
	}

	/**
	 * Make a value safe for a spreadsheet cell. A value a spreadsheet would read as a
	 * formula (=, +, -, @, tab, carriage return, line feed, or a full-width variant)
	 * gets a leading apostrophe; quoting by fputcsv() alone does not stop evaluation.
	 *
	 * @param mixed $value Cell value.
	 * @return string
	 */
	public static function csv_cell( $value ): string {
		$value = is_scalar( $value ) ? (string) $value : '';
		if ( '' === $value ) {
			return '';
		}
		$trimmed = ltrim( $value, " \x0B\0" );
		$first   = '' !== $trimmed ? $trimmed : $value;
		if ( preg_match( '/^[=+\-@\t\r\n]/u', $first ) || preg_match( '/^[\x{FF1D}\x{FF0B}\x{FF0D}\x{FF20}]/u', $first ) ) {
			return "'" . $value;
		}
		return $value;
	}

	/**
	 * CSV header row (stable column names).
	 *
	 * @return string[]
	 */
	public static function csv_header(): array {
		return array( 'conversion_id', 'created_at_utc', 'conversion_type', 'integration', 'attribution_status', 'ft_source', 'ft_medium', 'ft_campaign', 'lt_source', 'lt_medium', 'lt_campaign', 'landing_path', 'order_id', 'value', 'currency' );
	}

	/**
	 * One CSV row for a stored row, every cell passed through csv_cell().
	 *
	 * @param array<string,mixed> $row Row from page() or each().
	 * @return string[]
	 */
	public static function csv_row( array $row ): array {
		$number = static function ( $value ): string {
			return is_numeric( $value ) ? (string) $value : '';
		};
		$text   = array(
			$row['created_at'] ?? '',
			$row['event_name'] ?? '',
			$row['integration'] ?? '',
			self::status_for( $row ),
			$row['ft_source'] ?? '',
			$row['ft_medium'] ?? '',
			$row['ft_campaign'] ?? '',
			$row['touch_source'] ?? '',
			$row['touch_medium'] ?? '',
			$row['touch_campaign'] ?? '',
			$row['landing_path'] ?? '',
		);
		$text   = array_map( array( self::class, 'csv_cell' ), $text );

		return array_merge(
			array( $number( $row['id'] ?? '' ) ),
			$text,
			array( $number( $row['order_id'] ?? '' ), $number( $row['amount'] ?? '' ), self::csv_cell( $row['currency'] ?? '' ) )
		);
	}

	/**
	 * Current blog ID.
	 *
	 * @return int
	 */
	private static function blog_id(): int {
		return function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1;
	}

	/**
	 * Site timezone for date filters.
	 *
	 * @return string
	 */
	private static function site_timezone(): string {
		if ( function_exists( 'wp_timezone_string' ) ) {
			return (string) wp_timezone_string();
		}
		return 'UTC';
	}

	/**
	 * Whether a stored value is a non-empty string.
	 *
	 * @param mixed $value Value.
	 * @return bool
	 */
	private static function present( $value ): bool {
		return is_scalar( $value ) && '' !== trim( (string) $value );
	}
}
