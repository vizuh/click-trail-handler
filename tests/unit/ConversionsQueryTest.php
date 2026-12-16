<?php
/**
 * Conversions_Query: conversion/trust semantics, attribution status, filter
 * normalization, prepared SQL, and CSV safety (formula injection, quoting,
 * Unicode, numeric cells, batching).
 *
 * @package ClickTrail
 */

require_once dirname( __DIR__, 2 ) . '/includes/database/class-installer.php';
require_once dirname( __DIR__, 2 ) . '/includes/admin/class-conversions-query.php';

use CLICUTCL\Admin\Conversions_Query;
use PHPUnit\Framework\TestCase;

if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}

/**
 * $wpdb double: prepare() substitutes placeholders the way core does (quoted
 * strings, ints), get_results() serves rows from an in-memory table honoring
 * the `id < N` keyset bound and LIMIT.
 */
final class ConversionsQueryWpdbDouble {
	/** @var string */
	public $prefix = 'wp_';
	/** @var array<int,array<string,mixed>> */
	public $rows = array();
	/** @var string[] */
	public $queries = array();

	public function prepare( $query, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}
		$i = 0;
		return preg_replace_callback(
			'/%[sdfi]/',
			static function ( $m ) use ( &$i, $args ) {
				$value = $args[ $i++ ] ?? '';
				if ( '%i' === $m[0] ) {
					return '`' . str_replace( '`', '``', (string) $value ) . '`';
				}
				if ( '%d' === $m[0] ) {
					return (string) (int) $value;
				}
				return "'" . addslashes( (string) $value ) . "'";
			},
			$query
		);
	}

	public function esc_like( $text ) {
		return addcslashes( (string) $text, '_%\\' );
	}

	public function get_results( $query, $output = null ) {
		$this->queries[] = $query;
		$rows            = $this->rows;
		usort( $rows, static fn( $a, $b ) => $b['id'] <=> $a['id'] );
		if ( preg_match( '/AND id < (\d+)/', $query, $m ) ) {
			$rows = array_values( array_filter( $rows, static fn( $r ) => $r['id'] < (int) $m[1] ) );
		}
		preg_match( '/LIMIT (\d+)/', $query, $l );
		return array_slice( $rows, 0, (int) ( $l[1] ?? 100 ) );
	}

	public function get_var( $query ) {
		$this->queries[] = $query;
		return null;
	}
}

/**
 * $wpdb double that records, for every prepare() call, how many placeholders the query has and how
 * many values came with it. Reads return no rows.
 */
final class ConversionsQueryPlaceholderCountWpdb {
	/** @var string */
	public $prefix = 'wp_';
	/** @var array<int,array{0:string,1:int,2:int}> Query, placeholders, values. */
	public $prepared = array();

	public function prepare( $query, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}
		$this->prepared[] = array( $query, preg_match_all( '/%[sdfi]/', $query ), count( $args ) );
		return $query;
	}

	public function esc_like( $text ) {
		return addcslashes( (string) $text, '_%\\' );
	}

	public function get_results( $query, $output = null ) {
		return array();
	}

	public function get_col( $query ) {
		return array();
	}

	public function get_var( $query ) {
		return null;
	}
}

/**
 * Class ConversionsQueryTest
 */
final class ConversionsQueryTest extends TestCase {

	private function filters( array $overrides = array() ): array {
		return array_merge( Conversions_Query::normalize_filters( array() ), $overrides );
	}

	// ----- Attribution status -----

	public function test_source_with_medium_or_campaign_is_attributed(): void {
		$this->assertSame( 'attributed', Conversions_Query::status_for( array( 'touch_source' => 'google', 'touch_medium' => 'cpc' ) ) );
		$this->assertSame( 'attributed', Conversions_Query::status_for( array( 'touch_source' => 'newsletter', 'touch_campaign' => 'spring' ) ) );
	}

	public function test_source_alone_or_campaign_alone_is_partial(): void {
		$this->assertSame( 'partial', Conversions_Query::status_for( array( 'touch_source' => 'google' ) ) );
		$this->assertSame( 'partial', Conversions_Query::status_for( array( 'touch_campaign' => 'spring' ) ) );
	}

	public function test_no_values_is_no_campaign_data_not_direct(): void {
		$this->assertSame( 'unattributed', Conversions_Query::status_for( array() ) );
		$this->assertSame( 'unattributed', Conversions_Query::status_for( array( 'touch_source' => null, 'touch_medium' => '  ' ) ) );
	}

	// ----- Filters -----

	public function test_invalid_filter_values_are_dropped(): void {
		$f = Conversions_Query::normalize_filters(
			array(
				'from'   => '2026-02-30',
				'to'     => "2026-01-01' OR 1=1",
				'event'  => 'page_view',
				'status' => 'everything',
				'search' => str_repeat( 'a', 300 ),
			)
		);
		$this->assertSame( '', $f['from'] );
		$this->assertSame( '', $f['to'] );
		$this->assertSame( '', $f['event'], 'A non-conversion event is never a filter value' );
		$this->assertSame( '', $f['status'] );
		$this->assertSame( 100, strlen( $f['search'] ) );
	}

	public function test_valid_filter_values_are_kept(): void {
		$f = Conversions_Query::normalize_filters(
			array(
				'from'        => '2026-12-01',
				'to'          => '2026-12-11',
				'event'       => 'purchase',
				'status'      => 'partial',
				'integration' => 'woocommerce',
			)
		);
		$this->assertSame( array( '2026-12-01', '2026-12-11', 'purchase', 'partial', 'woocommerce' ), array( $f['from'], $f['to'], $f['event'], $f['status'], $f['integration'] ) );
	}

	// ----- WHERE clause -----

	public function test_where_always_limits_to_this_site_and_trusted_conversions(): void {
		$sql = Conversions_Query::where_sql( new ConversionsQueryWpdbDouble(), 7, $this->filters() );

		$this->assertStringContainsString( 'blog_id = 7', $sql );
		$this->assertStringContainsString( "event_name IN ( 'form_submission', 'purchase', 'lead', 'book_appointment', 'sign_up' )", $sql );
		$this->assertStringContainsString( "intake IN ( 'server', 'webhook' )", $sql );
		$this->assertStringContainsString( "intake IS NULL AND event_name IN ( 'form_submission', 'purchase' )", $sql );
		$this->assertStringNotContainsString( "'browser'", $sql, 'Browser-route rows are never trusted conversions' );
		$this->assertStringNotContainsString( "'lifecycle'", $sql, 'Lifecycle updates are not new conversions' );
	}

	public function test_filters_add_prepared_clauses(): void {
		$sql = Conversions_Query::where_sql(
			new ConversionsQueryWpdbDouble(),
			1,
			$this->filters(
				array(
					'integration' => 'contact-form-7',
					'event'       => 'form_submission',
					'source'      => "o'brien",
					'search'      => '50%_off',
					'status'      => 'attributed',
				)
			),
			'UTC'
		);
		$this->assertStringContainsString( "integration = 'contact-form-7'", $sql );
		$this->assertStringContainsString( "event_name = 'form_submission'", $sql );
		$this->assertStringContainsString( "ft_source = 'o\\'brien'", $sql );
		$this->assertStringContainsString( '50\\\\%\\\\_off', $sql, 'LIKE wildcards in the search term are escaped (esc_like, then quoted)' );
		$this->assertStringContainsString( "touch_source <> ''", $sql );
	}

	public function test_date_bounds_are_converted_from_site_time_to_utc(): void {
		$sql = Conversions_Query::where_sql( new ConversionsQueryWpdbDouble(), 1, $this->filters( array( 'from' => '2026-07-01', 'to' => '2026-07-01' ) ), 'Europe/Lisbon' );
		$this->assertStringContainsString( "created_at >= '2026-06-30 23:00:00'", $sql );
		$this->assertStringContainsString( "created_at <= '2026-07-01 22:59:59'", $sql );
	}

	/**
	 * Every filter and every status, so each WHERE condition is used at least once.
	 *
	 * @return array<string,array{0:string}>
	 */
	public static function statuses(): array {
		return array(
			'no status'    => array( '' ),
			'attributed'   => array( 'attributed' ),
			'partial'      => array( 'partial' ),
			'unattributed' => array( 'unattributed' ),
		);
	}

	/**
	 * @dataProvider statuses
	 */
	public function test_each_where_condition_gets_one_value_per_placeholder( string $status ): void {
		$db  = new ConversionsQueryPlaceholderCountWpdb();
		$all = $this->filters(
			array(
				'from'        => '2026-07-01',
				'to'          => '2026-07-31',
				'integration' => 'wpforms',
				'event'       => 'lead',
				'source'      => 'google',
				'search'      => 'spring',
				'status'      => $status,
			)
		);

		Conversions_Query::where_sql( $db, 1, $all );
		$this->assertCount( 9, $db->prepared, 'One prepare() per condition with placeholders' );
		foreach ( $db->prepared as $call ) {
			$this->assertSame( $call[1], $call[2], $call[0] );
		}

		$db->prepared    = array();
		$GLOBALS['wpdb'] = $db;
		Conversions_Query::page( $all, 2, 20 );
		Conversions_Query::each( $all, static fn() => true, 10, 5 );
		Conversions_Query::integrations();
		$this->assertCount( 4, $db->prepared, 'One prepare() per read' );
		foreach ( $db->prepared as $call ) {
			$this->assertSame( $call[1], $call[2], $call[0] );
		}
	}

	public function test_bad_timezone_falls_back_to_utc(): void {
		$this->assertSame( '2026-01-01 00:00:00', Conversions_Query::to_utc( '2026-01-01 00:00:00', 'Not/AZone' ) );
	}

	// ----- CSV -----

	/**
	 * @return array<string,array{0:string}>
	 */
	public static function formula_values(): array {
		return array(
			'equals'          => array( '=HYPERLINK("http://x","y")' ),
			'plus'            => array( '+1+1' ),
			'minus'           => array( '-2+3' ),
			'at'              => array( '@SUM(A1)' ),
			'tab'             => array( "\t=1" ),
			'carriage return' => array( "\r=1" ),
			'leading space'   => array( '  =1' ),
			'fullwidth equal' => array( "\u{FF1D}1+1" ),
		);
	}

	/**
	 * @dataProvider formula_values
	 */
	public function test_formula_like_values_are_neutralized( string $value ): void {
		$this->assertSame( "'" . $value, Conversions_Query::csv_cell( $value ) );
	}

	public function test_plain_and_unicode_values_pass_unchanged(): void {
		$this->assertSame( 'Promoção de verão – 東京', Conversions_Query::csv_cell( 'Promoção de verão – 東京' ) );
		$this->assertSame( 'google', Conversions_Query::csv_cell( 'google' ) );
		$this->assertSame( '', Conversions_Query::csv_cell( null ) );
		$this->assertSame( '', Conversions_Query::csv_cell( array( 'x' ) ) );
	}

	public function test_numeric_cells_are_not_prefixed_and_non_numbers_are_blanked(): void {
		$row = Conversions_Query::csv_row(
			array(
				'id'         => 9,
				'amount'     => '-12.5000',
				'order_id'   => '=1',
				'event_name' => 'purchase',
			)
		);
		$this->assertSame( '9', $row[0] );
		$this->assertSame( '-12.5000', $row[13], 'A refund value is a number, not a formula' );
		$this->assertSame( '', $row[12], 'A non-numeric order id never reaches the file' );
		$this->assertCount( count( Conversions_Query::csv_header() ), $row );
	}

	public function test_header_excludes_identifiers_and_click_ids(): void {
		$header = implode( ',', Conversions_Query::csv_header() );
		foreach ( array( 'visitor', 'session', 'email', 'gclid', 'fbclid', 'click_id', 'hashed' ) as $sensitive ) {
			$this->assertStringNotContainsString( $sensitive, $header );
		}
	}

	public function test_export_round_trips_commas_quotes_newlines_and_unicode(): void {
		$this->install_rows(
			array(
				$this->row( 1, array( 'touch_campaign' => "a,b \"quoted\"\nnext line" ) ),
				$this->row( 2, array( 'ft_source' => 'café', 'ft_campaign' => '=cmd|calc' ) ),
			)
		);
		require_once dirname( __DIR__, 2 ) . '/includes/admin/class-conversions-page.php';

		$stream = new \SplTempFileObject();
		$count  = \CLICUTCL\Admin\Conversions_Page::write_csv( $stream, $this->filters() );
		$stream->rewind();
		$raw   = '';
		while ( ! $stream->eof() ) {
			$raw .= $stream->fgets();
		}
		$fh = fopen( 'php://memory', 'w+' );
		fwrite( $fh, $raw );
		rewind( $fh );
		$lines = array();
		while ( false !== ( $line = fgetcsv( $fh, 0, ',', '"', '' ) ) ) {
			$lines[] = $line;
		}
		fclose( $fh );

		$this->assertSame( 2, $count );
		$this->assertSame( Conversions_Query::csv_header(), $lines[0] );
		$this->assertSame( '2', $lines[1][0], 'Newest (highest id) first' );
		$this->assertSame( 'café', $lines[1][5] );
		$this->assertSame( "'=cmd|calc", $lines[1][7] );
		$this->assertSame( "a,b \"quoted\"\nnext line", $lines[2][10] );
	}

	public function test_empty_export_writes_only_the_header(): void {
		$this->install_rows( array() );
		require_once dirname( __DIR__, 2 ) . '/includes/admin/class-conversions-page.php';
		$stream = new \SplTempFileObject();
		$count  = \CLICUTCL\Admin\Conversions_Page::write_csv( $stream, $this->filters() );
		$stream->rewind();
		$this->assertSame( 0, $count );
		$raw = '';
		while ( ! $stream->eof() ) {
			$raw .= $stream->fgets();
		}
		$this->assertSame( implode( ',', Conversions_Query::csv_header() ) . "\n", $raw );
	}

	public function test_each_walks_every_row_in_bounded_batches_and_respects_the_limit(): void {
		$rows = array();
		for ( $i = 1; $i <= 1203; $i++ ) {
			$rows[] = $this->row( $i );
		}
		$db   = $this->install_rows( $rows );
		$seen = array();

		$visited = Conversions_Query::each(
			$this->filters(),
			static function ( $row ) use ( &$seen ) {
				$seen[] = (int) $row['id'];
				return true;
			},
			1203,
			500
		);

		$this->assertSame( 1203, $visited );
		$this->assertSame( range( 1203, 1, -1 ), $seen, 'Every row once, newest first, no duplicates across batches' );
		$this->assertCount( 3, $db->queries, 'Three keyset batches, no OFFSET scan' );
		foreach ( $db->queries as $query ) {
			$this->assertStringNotContainsString( 'OFFSET', $query );
			$this->assertStringContainsString( 'blog_id = 1', $query );
		}

		$db->queries = array();
		$this->assertSame( 10, Conversions_Query::each( $this->filters(), static fn() => true, 10, 500 ) );
	}

	public function test_export_never_exceeds_the_row_cap(): void {
		$db = $this->install_rows( array( $this->row( 1 ) ) );
		Conversions_Query::each( $this->filters(), static fn() => true, Conversions_Query::MAX_EXPORT_ROWS + 1000, 500 );
		$this->assertStringContainsString( 'LIMIT 500', $db->queries[0] );
	}

	// ----- Labels -----

	public function test_integration_labels_match_stored_keys(): void {
		$this->assertSame( 'Contact Form 7', Conversions_Query::integration_label( 'contact-form-7' ) );
		$this->assertSame( 'Kadence Blocks Forms', Conversions_Query::integration_label( 'kadence_forms' ) );
		$this->assertSame( 'WooCommerce', Conversions_Query::integration_label( 'woocommerce' ) );
		$this->assertSame( 'Not recorded', Conversions_Query::integration_label( null ) );
		$this->assertSame( 'somethingnew', Conversions_Query::integration_label( 'somethingnew' ) );
	}

	// ----- Helpers -----

	private function row( int $id, array $overrides = array() ): array {
		return array_merge(
			array(
				'id'             => $id,
				'event_name'     => 'form_submission',
				'intake'         => 'server',
				'integration'    => 'contact-form-7',
				'ft_source'      => 'google',
				'ft_medium'      => 'cpc',
				'ft_campaign'    => 'brand',
				'touch_source'   => 'google',
				'touch_medium'   => 'cpc',
				'touch_campaign' => 'brand',
				'landing_path'   => '/pricing',
				'order_id'       => null,
				'amount'         => null,
				'currency'       => null,
				'created_at'     => '2026-12-10 10:00:00',
			),
			$overrides
		);
	}

	/** @var mixed */
	private $previous_wpdb;

	protected function setUp(): void {
		$this->previous_wpdb = $GLOBALS['wpdb'] ?? null;
	}

	private function install_rows( array $rows ): ConversionsQueryWpdbDouble {
		$db               = new ConversionsQueryWpdbDouble();
		$db->rows         = $rows;
		$GLOBALS['wpdb']  = $db;
		return $db;
	}

	protected function tearDown(): void {
		if ( null === $this->previous_wpdb ) {
			unset( $GLOBALS['wpdb'] );
		} else {
			$GLOBALS['wpdb'] = $this->previous_wpdb;
		}
	}
}
