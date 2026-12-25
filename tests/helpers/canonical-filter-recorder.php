<?php
/**
 * Global add_filter() recorder for CanonicalTrackingParamsTest, which runs in separate processes.
 *
 * @package ClickTrail
 */

if ( ! function_exists( 'add_filter' ) ) {
	function add_filter( $tag, $callback, $priority = 10, $accepted_args = 1 ) {
		$GLOBALS['ct_canonical_filters'][ $tag ] = array( $callback, $priority, $accepted_args );
		return true;
	}
}
