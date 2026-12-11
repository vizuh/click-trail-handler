<?php
/**
 * `CLICUTCL\Admin` namespace doubles for the Site Health tests of spec 043.
 *
 * Load only from a test that runs in a separate process: a function declared in the `CLICUTCL\Admin`
 * namespace shadows the global one for every admin class for the rest of the process.
 *
 * - `add_filter()` / `add_action()` record `array( kind, hook, callback, priority )` in
 *   `$GLOBALS['clicktrail_test_site_health_hooks']`.
 * - `__()` and `_n()` prefix the text with `$GLOBALS['clicktrail_test_site_health_locale']` when it
 *   is set, standing in for a translated site.
 *
 * @package ClickTrail
 */

namespace CLICUTCL\Admin;

if ( ! function_exists( __NAMESPACE__ . '\\add_filter' ) ) {
	function add_filter( $tag, $callback, $priority = 10, $accepted_args = 1 ) {
		$GLOBALS['clicktrail_test_site_health_hooks'][] = array( 'add_filter', $tag, $callback, $priority );
		return true;
	}
}

if ( ! function_exists( __NAMESPACE__ . '\\add_action' ) ) {
	function add_action( $tag, $callback, $priority = 10, $accepted_args = 1 ) {
		$GLOBALS['clicktrail_test_site_health_hooks'][] = array( 'add_action', $tag, $callback, $priority );
		return true;
	}
}

if ( ! function_exists( __NAMESPACE__ . '\\__' ) ) {
	function __( $text, $domain = 'default' ) {
		$prefix = (string) ( $GLOBALS['clicktrail_test_site_health_locale'] ?? '' );
		return '' === $prefix ? $text : $prefix . $text;
	}
}

if ( ! function_exists( __NAMESPACE__ . '\\_n' ) ) {
	function _n( $single, $plural, $number, $domain = 'default' ) {
		$prefix = (string) ( $GLOBALS['clicktrail_test_site_health_locale'] ?? '' );
		return $prefix . ( 1 === (int) $number ? $single : $plural );
	}
}
