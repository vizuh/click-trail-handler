<?php
/**
 * ClickTrail WooCommerce admin enhancements.
 *
 * @package ClickTrail
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use CLICUTCL\Core\Attribution_Provider;
use CLICUTCL\Integrations\Forms\Gf_Channel_Resolver;

/**
 * ClickTrail WooCommerce Admin Enhancements
 *
 * Adds attribution display features to the WooCommerce admin interface.
 */
class CLICUTCL_WooCommerce_Admin {

	/**
	 * Paid markers stored next to the click IDs; they are not in Attribution_Provider::get_click_id_fields().
	 *
	 * @var string[]
	 */
	private const MARKER_FIELDS = array( 'gad_source', 'gad_campaignid', 'oppref' );

	/**
	 * Registers the WooCommerce admin hooks for attribution display.
	 *
	 * @return void
	 */
	public function init() {
		// Add "Source" column to orders list.
		add_filter( 'manage_edit-shop_order_columns', array( $this, 'add_source_column' ), 20 );
		add_action( 'manage_shop_order_posts_custom_column', array( $this, 'render_source_column' ), 10, 2 );
		add_filter( 'manage_woocommerce_page_wc-orders_columns', array( $this, 'add_source_column' ), 20 );
		add_action( 'manage_woocommerce_page_wc-orders_custom_column', array( $this, 'render_source_column' ), 10, 2 );

		// Add attribution meta box to order edit page.
		add_action( 'add_meta_boxes', array( $this, 'add_attribution_meta_box' ) );
	}

	/**
	 * Add "Source" column to orders list table
	 *
	 * @param array $columns Existing columns.
	 * @return array Modified columns.
	 */
	public function add_source_column( $columns ) {
		// Insert "Source" column before "Total".
		$new_columns = array();

		foreach ( $columns as $key => $value ) {
			if ( 'order_total' === $key ) {
				$new_columns['clicutcl_source'] = __( 'Source', 'click-trail-handler' );
			}
			$new_columns[ $key ] = $value;
		}

		return $new_columns;
	}

	/**
	 * Render "Source" column content
	 *
	 * @param string       $column      Column key.
	 * @param int|WC_Order $order_or_id Order ID or HPOS order object.
	 */
	public function render_source_column( $column, $order_or_id ) {
		if ( 'clicutcl_source' !== $column ) {
			return;
		}

		$order = $order_or_id instanceof WC_Order ? $order_or_id : wc_get_order( $order_or_id );
		if ( ! $order ) {
			echo '—';
			return;
		}

		$channel = $this->resolve_order_channel( $order );
		if ( '' !== $channel ) {
			echo esc_html( $channel );
			return;
		}

		$ft_source = (string) $order->get_meta( '_clicutcl_ft_source' );
		$ft_medium = (string) $order->get_meta( '_clicutcl_ft_medium' );

		if ( '' !== $ft_source || '' !== $ft_medium ) {
			echo esc_html( implode( ' / ', array_filter( array( $ft_source, $ft_medium ), static fn( string $part ): bool => '' !== $part ) ) );
		} else {
			echo '<span style="color: #999;">' . esc_html__( 'Direct', 'click-trail-handler' ) . '</span>';
		}
	}

	/**
	 * Resolve the channel label of an order from ONE touch.
	 *
	 * The column is a first-touch column. Every value of the payload (source, medium, referrer, click IDs and
	 * paid markers) comes from the same touch: the first touch (`_clicutcl_ft_*`) when it has any signal;
	 * otherwise, as a whole, the latest touch (`_clicutcl_lt_*`); otherwise the top-level click IDs
	 * (`_clicutcl_<id>`). Keys of different touches are never mixed, so a later or leftover click ID cannot
	 * override the first touch. Uses the same classifier as the Gravity Forms fallback.
	 *
	 * @param WC_Order $order Order.
	 * @return string Channel label, or '' when the order carries no classifiable signal.
	 */
	private function resolve_order_channel( $order ) {
		$payload = array();
		foreach ( array( '_clicutcl_ft_', '_clicutcl_lt_', '_clicutcl_' ) as $prefix ) {
			$payload = $this->read_touch_payload( $order, $prefix, '_clicutcl_' !== $prefix );
			if ( array() !== $payload ) {
				break;
			}
		}

		$referrer = (string) ( $payload['referrer'] ?? '' );
		unset( $payload['referrer'] );
		$current_host = (string) wp_parse_url( home_url(), PHP_URL_HOST );

		$label = ( new Gf_Channel_Resolver() )->resolve( $payload, $referrer, $current_host );

		return 'Unknown' === $label ? '' : $label;
	}

	/**
	 * Read the non-empty attribution values of one touch from the order meta.
	 *
	 * @param WC_Order $order        Order.
	 * @param string   $prefix       Meta key prefix of the touch.
	 * @param bool     $with_context Whether the touch also stores source, medium and referrer.
	 * @return array<string,string> Resolver payload keys with their values; empty when the touch has no signal.
	 */
	private function read_touch_payload( $order, $prefix, $with_context ) {
		$keys = array();
		if ( $with_context ) {
			$keys['utm_source'] = 'source';
			$keys['utm_medium'] = 'medium';
			$keys['referrer']   = 'referrer';
		}
		foreach ( array_merge( Attribution_Provider::get_click_id_fields(), self::MARKER_FIELDS ) as $field ) {
			$keys[ $field ] = $field;
		}

		$payload = array();
		foreach ( $keys as $key => $suffix ) {
			$value = $order->get_meta( $prefix . $suffix );
			if ( is_scalar( $value ) && '' !== (string) $value ) {
				$payload[ $key ] = (string) $value;
			}
		}

		return $payload;
	}

	/**
	 * Add attribution meta box to order edit page
	 */
	public function add_attribution_meta_box() {
		$screens = array( 'shop_order' );
		if ( function_exists( 'wc_get_page_screen_id' ) ) {
			$screens[] = wc_get_page_screen_id( 'shop-order' );
		}

		foreach ( array_unique( $screens ) as $screen ) {
			add_meta_box(
				'clicutcl_attribution',
				__( 'Marketing Attribution', 'click-trail-handler' ),
				array( $this, 'render_attribution_meta_box' ),
				$screen,
				'side',
				'default'
			);
		}
	}

	/**
	 * Render attribution meta box content
	 *
	 * @param WP_Post|WC_Order $post_or_order Order post or HPOS order object.
	 */
	public function render_attribution_meta_box( $post_or_order ) {
		$order = $post_or_order instanceof WC_Order ? $post_or_order : wc_get_order( $post_or_order->ID );
		if ( ! $order ) {
			echo '<p>' . esc_html__( 'No attribution data available.', 'click-trail-handler' ) . '</p>';
			return;
		}

		// Get all attribution metadata.
		$attribution_fields = array(
			'ft_source'   => __( 'Source', 'click-trail-handler' ),
			'ft_medium'   => __( 'Medium', 'click-trail-handler' ),
			'ft_campaign' => __( 'Campaign', 'click-trail-handler' ),
			'ft_term'     => __( 'Term', 'click-trail-handler' ),
			'ft_content'  => __( 'Content', 'click-trail-handler' ),
		);

		$click_id_labels = array(
			'gclid'     => __( 'Google Click ID', 'click-trail-handler' ),
			'fbclid'    => __( 'Facebook Click ID', 'click-trail-handler' ),
			'li_fat_id' => __( 'LinkedIn Click ID', 'click-trail-handler' ),
		);
		foreach ( Attribution_Provider::get_click_id_fields() as $click_id ) {
			$attribution_fields[ 'ft_' . $click_id ] = $click_id_labels[ $click_id ] ?? $click_id;
		}
		foreach ( self::MARKER_FIELDS as $marker ) {
			$attribution_fields[ 'ft_' . $marker ] = $marker;
		}

		$attribution_fields['ft_landing_page'] = __( 'Landing Page', 'click-trail-handler' );

		echo '<div style="margin-bottom: 15px;">';
		echo '<h4 style="margin: 0 0 10px 0;">' . esc_html__( 'First Touch', 'click-trail-handler' ) . '</h4>';

		$has_data = false;
		foreach ( $attribution_fields as $key => $label ) {
			$value = $order->get_meta( '_clicutcl_' . $key );
			if ( $value ) {
				$has_data = true;
				echo '<p style="margin: 5px 0; font-size: 12px;">';
				echo '<strong>' . esc_html( $label ) . ':</strong> ';

				if ( 'ft_landing_page' === $key ) {
					echo '<a href="' . esc_url( $value ) . '" target="_blank" style="word-break: break-all;">' . esc_html( $value ) . '</a>';
				} else {
					echo esc_html( $value );
				}

				echo '</p>';
			}
		}

		if ( ! $has_data ) {
			echo '<p style="color: #999; font-size: 12px;">' . esc_html__( 'No first-touch data available', 'click-trail-handler' ) . '</p>';
		}

		echo '</div>';

		// Last Touch.
		$lt_source = $order->get_meta( '_clicutcl_lt_source' );
		$lt_medium = $order->get_meta( '_clicutcl_lt_medium' );

		if ( $lt_source || $lt_medium ) {
			echo '<div>';
			echo '<h4 style="margin: 0 0 10px 0;">' . esc_html__( 'Last Touch', 'click-trail-handler' ) . '</h4>';

			if ( $lt_source ) {
				echo '<p style="margin: 5px 0; font-size: 12px;"><strong>' . esc_html__( 'Source', 'click-trail-handler' ) . ':</strong> ' . esc_html( $lt_source ) . '</p>';
			}
			if ( $lt_medium ) {
				echo '<p style="margin: 5px 0; font-size: 12px;"><strong>' . esc_html__( 'Medium', 'click-trail-handler' ) . ':</strong> ' . esc_html( $lt_medium ) . '</p>';
			}

			echo '</div>';
		}
	}
}
