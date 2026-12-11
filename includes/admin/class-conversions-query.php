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
	 * Row has a source (`touch_*` already falls back to first touch).
	 */
	private const HAS_SOURCE = "( touch_source IS NOT NULL AND touch_source <> '' )";

	/**
	 * Row has a medium or a campaign.
	 */
	private const HAS_MEDIUM_OR_CAMPAIGN = "( ( touch_medium IS NOT NULL AND touch_medium <> '' ) OR ( touch_campaign IS NOT NULL AND touch_campaign <> '' ) )";

	/**
	 * Conditions of a conversions read, in WHERE order, keyed as where_values() returns them. The
	 * first three always apply, so no filter combination widens the set. Each placeholder count
	 * matches the values where_values() gives the key; a condition with none is used as written.
	 */
	private const WHERE_CLAUSES = array(
		'blog'                    => 'blog_id = %d',
		'events'                  => 'event_name IN ( %s, %s, %s, %s, %s )',
		'trusted'                 => '( intake IN ( %s, %s ) OR ( intake IS NULL AND event_name IN ( %s, %s ) ) )',
		'from'                    => 'created_at >= %s',
		'to'                      => 'created_at <= %s',
		'integration'             => 'integration = %s',
		'event'                   => 'event_name = %s',
		'source'                  => '( ft_source = %s OR touch_source = %s )',
		'search'                  => '( ft_campaign LIKE %s OR touch_campaign LIKE %s OR ft_source LIKE %s OR touch_source LIKE %s OR ft_medium LIKE %s OR touch_medium LIKE %s OR landing_path LIKE %s )',
		self::STATUS_ATTRIBUTED   => '( ' . self::HAS_SOURCE . ' AND ' . self::HAS_MEDIUM_OR_CAMPAIGN . ' )',
		self::STATUS_UNATTRIBUTED => '( NOT ' . self::HAS_SOURCE . ' AND NOT ' . self::HAS_MEDIUM_OR_CAMPAIGN . ' )',
		self::STATUS_PARTIAL      => '( ( ' . self::HAS_SOURCE . ' AND NOT ' . self::HAS_MEDIUM_OR_CAMPAIGN . ' ) OR ( NOT ' . self::HAS_SOURCE . ' AND ' . self::HAS_MEDIUM_OR_CAMPAIGN . ' ) )',
	);

	/**
	 * Reads run by read(): what it selects and which $wpdb method returns it.
	 */
	private const READ_COUNT        = 'count';
	private const READ_PAGE         = 'page';
	private const READ_BATCH        = 'batch';
	private const READ_INTEGRATIONS = 'integrations';
	private const READ_ANY          = 'any';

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

	/**
	 * WHERE clause for the filters, fully prepared: the conditions read() applies, as one string.
	 *
	 * @param object $db      $wpdb (or a double with prepare() and esc_like()).
	 * @param int    $blog_id Current blog ID.
	 * @param array  $filters Output of normalize_filters().
	 * @param string $tz      Site timezone string or offset ("+01:00"), for the date bounds.
	 * @return string
	 */
	public static function where_sql( $db, int $blog_id, array $filters, string $tz = 'UTC' ): string {
		$values  = self::where_values( $db, $blog_id, $filters, $tz );
		$clauses = array();
		foreach ( self::WHERE_CLAUSES as $key => $clause ) {
			if ( isset( $values[ $key ] ) ) {
				$clauses[] = array() === $values[ $key ] ? $clause : $db->prepare( $clause, ...$values[ $key ] );
			}
		}

		return 'WHERE ' . implode( ' AND ', $clauses );
	}

	/**
	 * Values of every WHERE_CLAUSES condition that applies to the filters, keyed as WHERE_CLAUSES.
	 * A condition without placeholders that applies gets an empty list.
	 *
	 * @param object $db      $wpdb (or a double with esc_like()).
	 * @param int    $blog_id Current blog ID.
	 * @param array  $filters Output of normalize_filters().
	 * @param string $tz      Site timezone string or offset, for the date bounds.
	 * @return array<string,array<int,int|string>>
	 */
	private static function where_values( $db, int $blog_id, array $filters, string $tz ): array {
		$values = array(
			'blog'    => array( $blog_id ),
			'events'  => array_keys( self::CONVERSION_EVENTS ),
			'trusted' => array_merge( self::TRUSTED_INTAKES, self::LEGACY_TRUSTED_EVENTS ),
		);

		if ( '' !== $filters['from'] ) {
			$values['from'] = array( self::to_utc( $filters['from'] . ' 00:00:00', $tz ) );
		}
		if ( '' !== $filters['to'] ) {
			$values['to'] = array( self::to_utc( $filters['to'] . ' 23:59:59', $tz ) );
		}
		if ( '' !== $filters['integration'] ) {
			$values['integration'] = array( $filters['integration'] );
		}
		if ( '' !== $filters['event'] ) {
			$values['event'] = array( $filters['event'] );
		}
		if ( '' !== $filters['source'] ) {
			$values['source'] = array( $filters['source'], $filters['source'] );
		}
		if ( '' !== $filters['search'] ) {
			$values['search'] = array_fill( 0, 7, '%' . $db->esc_like( $filters['search'] ) . '%' );
		}
		if ( in_array( $filters['status'], array( self::STATUS_ATTRIBUTED, self::STATUS_UNATTRIBUTED, self::STATUS_PARTIAL ), true ) ) {
			$values[ $filters['status'] ] = array();
		}

		return $values;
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
	 * Whether page() and each() also select the four schema-7 columns (the installer confirmed them).
	 *
	 * @return bool
	 */
	private static function provenance_ready(): bool {
		return class_exists( '\\CLICUTCL\\Database\\Installer' ) && \CLICUTCL\Database\Installer::touch_events_provenance_ready();
	}

	// Reads of the plugin-owned touch-events table: no core API covers it. read() assembles the SQL
	// text from class constants and cast integers only; every other value is a prepare() placeholder.
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared

	/**
	 * Run one read of the touch events table over the trusted conversions that match the filters.
	 *
	 * The table goes through %i, the conditions are the WHERE_CLAUSES that apply, the select lists
	 * are constants, and LIMIT, OFFSET and the id bound are cast integers. Every filter value is a
	 * placeholder of the single $wpdb->prepare() call.
	 *
	 * @param string $read    One of the READ_* constants.
	 * @param array  $filters Normalized filters.
	 * @param string $tz      Site timezone, for the date bounds.
	 * @param int    $limit   Rows to read (READ_PAGE, READ_BATCH).
	 * @param int    $offset  READ_PAGE: rows to skip. READ_BATCH: read only ids below this one (0: no bound).
	 * @return mixed What the $wpdb method returns.
	 */
	private static function read( string $read, array $filters, string $tz, int $limit = 0, int $offset = 0 ) {
		global $wpdb;

		$where_values = self::where_values( $wpdb, self::blog_id(), $filters, $tz );
		$conditions   = array();
		$values       = array( $wpdb->prefix . 'clicutcl_touch_events' );
		foreach ( self::WHERE_CLAUSES as $key => $clause ) {
			if ( isset( $where_values[ $key ] ) ) {
				$conditions[] = $clause;
				$values       = array_merge( $values, $where_values[ $key ] );
			}
		}
		$where = implode( ' AND ', $conditions );

		switch ( $read ) {
			case self::READ_COUNT:
				return $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE ' . $where, ...$values ) );
			case self::READ_PAGE:
				return $wpdb->get_results( $wpdb->prepare( 'SELECT ' . self::COLUMNS . ( self::provenance_ready() ? self::PROVENANCE_COLUMNS : '' ) . ' FROM %i WHERE ' . $where . ' ORDER BY created_at DESC, id DESC LIMIT ' . (int) $limit . ' OFFSET ' . (int) $offset, ...$values ), ARRAY_A );
			case self::READ_BATCH:
				return $wpdb->get_results( $wpdb->prepare( 'SELECT ' . self::COLUMNS . ( self::provenance_ready() ? self::PROVENANCE_COLUMNS : '' ) . ' FROM %i WHERE ' . $where . ( $offset > 0 ? ' AND id < ' . (int) $offset : '' ) . ' ORDER BY id DESC LIMIT ' . (int) $limit, ...$values ), ARRAY_A );
			case self::READ_INTEGRATIONS:
				return $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT integration FROM %i WHERE ' . $where . ' AND integration IS NOT NULL ORDER BY integration ASC LIMIT 50', ...$values ) );
			default:
				return $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE ' . $where . ' LIMIT 1', ...$values ) );
		}
	}
	// phpcs:enable

	/**
	 * One page of conversions, newest first. Deterministic order (created_at, id).
	 *
	 * @param array $filters  Normalized filters.
	 * @param int   $page     1-based page.
	 * @param int   $per_page Rows per page (capped at MAX_PER_PAGE).
	 * @return array{rows:array<int,array<string,mixed>>,total:int}
	 */
	public static function page( array $filters, int $page, int $per_page ): array {
		$per_page = max( 1, min( self::MAX_PER_PAGE, $per_page ) );
		$offset   = ( max( 1, $page ) - 1 ) * $per_page;
		$tz       = self::site_timezone();

		$total = (int) self::read( self::READ_COUNT, $filters, $tz );
		$rows  = self::read( self::READ_PAGE, $filters, $tz, $per_page, $offset );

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
		$limit   = max( 0, min( self::MAX_EXPORT_ROWS, $limit ) );
		$tz      = self::site_timezone();
		$last_id = 0;
		$visited = 0;

		while ( $visited < $limit ) {
			$take = min( $batch, $limit - $visited );
			$rows = self::read( self::READ_BATCH, $filters, $tz, $take, $last_id );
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
		$keys = self::read( self::READ_INTEGRATIONS, self::normalize_filters( array() ), 'UTC' );
		return is_array( $keys ) ? array_values( array_filter( array_map( 'sanitize_key', $keys ) ) ) : array();
	}

	/**
	 * Whether this site has at least one trusted conversion, attributed or not. A single LIMIT 1 read.
	 *
	 * @return bool
	 */
	public static function has_conversion(): bool {
		if ( ! self::storage_ready() ) {
			return false;
		}
		return null !== self::read( self::READ_ANY, self::normalize_filters( array() ), 'UTC' );
	}

	/**
	 * Whether this site has at least one trusted conversion with full attribution.
	 * Used by the review request; a single indexed LIMIT 1 read.
	 *
	 * @return bool
	 */
	public static function has_attributed_conversion(): bool {
		if ( ! self::storage_ready() ) {
			return false;
		}
		$filters           = self::normalize_filters( array() );
		$filters['status'] = self::STATUS_ATTRIBUTED;
		return null !== self::read( self::READ_ANY, $filters, 'UTC' );
	}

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
