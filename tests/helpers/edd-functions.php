<?php
/**
 * Easy Digital Downloads order API doubles backed by `$GLOBALS['clicktrail_test_edd_meta']`.
 *
 * @package ClickTrail
 */

if ( ! function_exists( 'edd_update_order_meta' ) ) {
	/**
	 * Mirror `update_metadata()`: values are unslashed before they are stored, and the order's
	 * object-cache entry is deleted.
	 */
	function edd_update_order_meta( $order_id, $meta_key, $meta_value ) {
		$GLOBALS['clicktrail_test_edd_meta'][ (int) $order_id ][ (string) $meta_key ] = is_string( $meta_value ) ? stripslashes( $meta_value ) : $meta_value;
		unset( $GLOBALS['clicktrail_test_cache']['edd_order_meta'][ (int) $order_id ] );
		return true;
	}
}

if ( ! function_exists( 'edd_get_order_meta' ) ) {
	/**
	 * Mirror `get_metadata()`: no key returns every key as a list of values.
	 *
	 * `$GLOBALS['clicktrail_test_cache']['edd_order_meta'][ $order_id ]`, when a test sets it, is the
	 * order meta this request already read: `get_metadata()` answers from that object-cache entry
	 * until `wp_cache_delete()` (or a meta write) removes it.
	 */
	function edd_get_order_meta( $order_id, $key = '', $single = false ) {
		$all = $GLOBALS['clicktrail_test_cache']['edd_order_meta'][ (int) $order_id ] ?? $GLOBALS['clicktrail_test_edd_meta'][ (int) $order_id ] ?? array();
		if ( '' === $key ) {
			return array_map(
				static function ( $value ) {
					return array( $value );
				},
				$all
			);
		}
		if ( ! array_key_exists( $key, $all ) ) {
			return $single ? '' : array();
		}
		return $single ? $all[ $key ] : array( $all[ $key ] );
	}
}

if ( ! function_exists( 'edd_delete_order_meta' ) ) {
	/**
	 * Mirror `delete_metadata()` for one order and key.
	 */
	function edd_delete_order_meta( $order_id, $meta_key, $meta_value = '' ) {
		if ( ! empty( $GLOBALS['clicktrail_test_edd_delete_fails'] ) ) {
			return false;
		}
		if ( ! isset( $GLOBALS['clicktrail_test_edd_meta'][ (int) $order_id ][ (string) $meta_key ] ) ) {
			return false;
		}
		unset( $GLOBALS['clicktrail_test_edd_meta'][ (int) $order_id ][ (string) $meta_key ] );
		unset( $GLOBALS['clicktrail_test_cache']['edd_order_meta'][ (int) $order_id ] );
		return true;
	}
}

if ( ! function_exists( 'edd_get_orders' ) ) {
	/**
	 * Order query double over `$GLOBALS['clicktrail_test_edd_orders']` (objects with id, email, date_created).
	 *
	 * Honors `email`, `meta_query` (its key pattern), `date_created_query` (`before`), `groupby`, `number`
	 * and `offset`, and records every call in `clicktrail_test_edd_order_queries`. Two things EDD 3.7.3 does
	 * and a caller must handle: a `meta_query` joins one row per matching meta, so without `groupby` the
	 * limit counts meta rows, not orders; and a repeated query is answered from EDD's cache, which writing
	 * orders clears but deleting order meta does not.
	 */
	function edd_get_orders( $args = array() ) {
		$GLOBALS['clicktrail_test_edd_order_queries'][] = $args;

		$orders    = $GLOBALS['clicktrail_test_edd_orders'] ?? array();
		$cache_key = md5( serialize( array( $args, $orders ) ) );
		if ( isset( $GLOBALS['clicktrail_test_edd_order_cache'][ $cache_key ] ) ) {
			return $GLOBALS['clicktrail_test_edd_order_cache'][ $cache_key ];
		}
		if ( isset( $args['email'] ) ) {
			$orders = array_filter(
				$orders,
				static function ( $order ) use ( $args ): bool {
					return $order->email === $args['email'];
				}
			);
		}
		if ( isset( $args['date_created_query'][0]['before'] ) ) {
			$before = (string) $args['date_created_query'][0]['before'];
			$orders = array_filter(
				$orders,
				static function ( $order ) use ( $before ): bool {
					return $order->date_created < $before;
				}
			);
		}
		if ( isset( $args['meta_query'] ) ) {
			$pattern = '/' . str_replace( '/', '\\/', $args['meta_query'][0]['key'] ) . '/';
			$rows    = array();
			foreach ( $orders as $order ) {
				$matches = preg_grep( $pattern, array_keys( $GLOBALS['clicktrail_test_edd_meta'][ $order->id ] ?? array() ) );
				$copies  = isset( $args['groupby'] ) ? min( 1, count( $matches ) ) : count( $matches );
				for ( $copy = 0; $copy < $copies; ++$copy ) {
					$rows[] = $order;
				}
			}
			$orders = $rows;
		}

		$page  = array_slice( array_values( $orders ), (int) ( $args['offset'] ?? 0 ), (int) ( $args['number'] ?? 30 ) );
		$found = array();
		foreach ( $page as $order ) {
			$found[ $order->id ] = $order;
		}
		$GLOBALS['clicktrail_test_edd_order_cache'][ $cache_key ] = array_values( $found );

		return array_values( $found );
	}
}

if ( ! function_exists( 'edd_get_purchase_session' ) ) {
	/**
	 * Purchase data EDD keeps in the session of the browser that checked out, or null.
	 *
	 * @return array|null
	 */
	function edd_get_purchase_session() {
		return $GLOBALS['clicktrail_test_edd_purchase_session'] ?? null;
	}
}

if ( ! function_exists( 'edd_get_order' ) ) {
	/**
	 * Order lookup double: returns the order a test registered for this ID.
	 *
	 * @param int $order_id Order ID.
	 * @return object|false
	 */
	function edd_get_order( $order_id = 0 ) {
		return $GLOBALS['clicktrail_test_edd_order_by_id'][ (int) $order_id ] ?? false;
	}
}
