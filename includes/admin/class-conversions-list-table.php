<?php
/**
 * Conversions list table.
 *
 * @package ClickTrail
 */

namespace CLICUTCL\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Renders rows from Conversions_Query with core list-table markup (pagination,
 * screen-reader text, responsive "show more details" toggle).
 */
class Conversions_List_Table extends \WP_List_Table {

	/**
	 * Normalized filters.
	 *
	 * @var array
	 */
	private $filters;

	/**
	 * Constructor.
	 *
	 * @param array $filters Normalized filters from Conversions_Query::normalize_filters().
	 */
	public function __construct( array $filters ) {
		$this->filters = $filters;
		parent::__construct(
			array(
				'singular' => 'conversion',
				'plural'   => 'conversions',
				'ajax'     => false,
			)
		);
	}

	/**
	 * Columns.
	 *
	 * @return array<string,string>
	 */
	public function get_columns() {
		return array(
			'created_at'  => __( 'Date', 'click-trail-handler' ),
			'event_name'  => __( 'Conversion', 'click-trail-handler' ),
			'integration' => __( 'Integration', 'click-trail-handler' ),
			'first_touch' => __( 'First touch', 'click-trail-handler' ),
			'last_touch'  => __( 'Last touch', 'click-trail-handler' ),
			'status'      => __( 'Attribution', 'click-trail-handler' ),
		);
	}

	/**
	 * Load the current page.
	 *
	 * @return void
	 */
	public function prepare_items() {
		$per_page = 20;
		$result   = Conversions_Query::page( $this->filters, $this->get_pagenum(), $per_page );

		$this->_column_headers = array( $this->get_columns(), array(), array(), 'created_at' );
		$this->items           = $result['rows'];
		$this->set_pagination_args(
			array(
				'total_items' => $result['total'],
				'per_page'    => $per_page,
				'total_pages' => (int) ceil( $result['total'] / $per_page ),
			)
		);
	}

	/**
	 * Date column: site-local time, UTC kept in the title attribute.
	 *
	 * @param array $item Row.
	 * @return string
	 */
	public function column_created_at( $item ) {
		$utc   = (string) ( $item['created_at'] ?? '' );
		$local = function_exists( 'get_date_from_gmt' ) ? get_date_from_gmt( $utc, 'Y-m-d H:i' ) : $utc;
		return sprintf( '<time datetime="%1$s">%2$s</time>', esc_attr( $utc . 'Z' ), esc_html( $local ) );
	}

	/**
	 * Conversion column: type, plus order value for purchases.
	 *
	 * @param array $item Row.
	 * @return string
	 */
	public function column_event_name( $item ) {
		$labels = Conversions_Query::event_labels();
		$name   = (string) ( $item['event_name'] ?? '' );
		$out    = esc_html( $labels[ $name ] ?? $name );

		$order_id = absint( $item['order_id'] ?? 0 );
		if ( $order_id > 0 ) {
			/* translators: %d: order number. */
			$out .= '<br><span class="description">' . esc_html( sprintf( __( 'Order #%d', 'click-trail-handler' ), $order_id ) ) . '</span>';
		}
		if ( isset( $item['amount'] ) && is_numeric( $item['amount'] ) && (float) $item['amount'] > 0 ) {
			$out .= ' <span class="description">' . esc_html( number_format_i18n( (float) $item['amount'], 2 ) . ' ' . (string) ( $item['currency'] ?? '' ) ) . '</span>';
		}
		return $out;
	}

	/**
	 * Integration column.
	 *
	 * @param array $item Row.
	 * @return string
	 */
	public function column_integration( $item ) {
		return esc_html( Conversions_Query::integration_label( $item['integration'] ?? null ) );
	}

	/**
	 * First touch column.
	 *
	 * @param array $item Row.
	 * @return string
	 */
	public function column_first_touch( $item ) {
		return $this->touch_cell( $item['ft_source'] ?? null, $item['ft_medium'] ?? null, $item['ft_campaign'] ?? null, '' );
	}

	/**
	 * Last touch column, with the landing page path.
	 *
	 * @param array $item Row.
	 * @return string
	 */
	public function column_last_touch( $item ) {
		return $this->touch_cell( $item['touch_source'] ?? null, $item['touch_medium'] ?? null, $item['touch_campaign'] ?? null, (string) ( $item['landing_path'] ?? '' ) );
	}

	/**
	 * Attribution status column.
	 *
	 * @param array $item Row.
	 * @return string
	 */
	public function column_status( $item ) {
		$status = Conversions_Query::status_for( $item );
		$labels = Conversions_Query::status_labels();
		return sprintf( '<span class="clicutcl-conv-status clicutcl-conv-status--%1$s">%2$s</span>', esc_attr( $status ), esc_html( $labels[ $status ] ) );
	}

	/**
	 * Fallback column renderer.
	 *
	 * @param array  $item        Row.
	 * @param string $column_name Column.
	 * @return string
	 */
	public function column_default( $item, $column_name ) {
		return esc_html( (string) ( $item[ $column_name ] ?? '' ) );
	}

	/**
	 * Empty table message; the page renders the guided empty states itself.
	 *
	 * @return void
	 */
	public function no_items() {
		esc_html_e( 'No conversions match these filters.', 'click-trail-handler' );
	}

	/**
	 * Source / medium / campaign as escaped text. An absent value shows as a dash,
	 * never as "direct": a missing value is unknown, not a classification.
	 *
	 * @param mixed  $source   Source.
	 * @param mixed  $medium   Medium.
	 * @param mixed  $campaign Campaign.
	 * @param string $landing  Landing page path.
	 * @return string
	 */
	private function touch_cell( $source, $medium, $campaign, string $landing ): string {
		$value    = static function ( $v ): string {
			return is_scalar( $v ) && '' !== (string) $v ? (string) $v : '';
		};
		$source   = $value( $source );
		$medium   = $value( $medium );
		$campaign = $value( $campaign );

		if ( '' === $source && '' === $medium && '' === $campaign ) {
			return '<span aria-hidden="true">&mdash;</span><span class="screen-reader-text">' . esc_html__( 'Not recorded', 'click-trail-handler' ) . '</span>';
		}

		$out = '<strong>' . esc_html( '' !== $source ? $source : __( '(no source)', 'click-trail-handler' ) ) . '</strong>';
		if ( '' !== $medium ) {
			$out .= ' / ' . esc_html( $medium );
		}
		if ( '' !== $campaign ) {
			$out .= '<br><span class="description">' . esc_html( $campaign ) . '</span>';
		}
		if ( '' !== $landing ) {
			$out .= '<br><code>' . esc_html( $landing ) . '</code>';
		}
		return $out;
	}
}
