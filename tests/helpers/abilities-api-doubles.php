<?php
/**
 * Abilities API doubles for the abilities surface tests (spec 041).
 *
 * Load from inside a test method of a separate-process test, never from setUp() or file scope: once
 * loaded, `wp_register_ability()` exists for the rest of the process, and the "API absent" tests need a
 * process where it never did.
 *
 * Recorders:
 * - `$GLOBALS['clicktrail_test_ability_categories']`: `wp_register_ability_category()` calls, `array( slug, args )`.
 * - `$GLOBALS['clicktrail_test_abilities']`: `wp_register_ability()` calls, `array( name, args )`.
 * - `$GLOBALS['clicktrail_test_ability_hooks']`: `add_action()` calls made from `CLICUTCL\Abilities`,
 *   `array( hook, callback, priority )`. The `add_action()` of `tests/bootstrap.php` records nothing.
 *
 * @package ClickTrail
 */

namespace CLICUTCL\Abilities {
	if ( ! function_exists( 'CLICUTCL\\Abilities\\add_action' ) ) {
		function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
			$GLOBALS['clicktrail_test_ability_hooks'][] = array( $hook, $callback, $priority );
			return true;
		}
	}
}

namespace {
	if ( ! function_exists( 'wp_register_ability_category' ) ) {
		function wp_register_ability_category( $slug, $args ) {
			$GLOBALS['clicktrail_test_ability_categories'][] = array( $slug, $args );
			return null;
		}
	}

	if ( ! function_exists( 'wp_register_ability' ) ) {
		function wp_register_ability( $name, $args ) {
			$GLOBALS['clicktrail_test_abilities'][] = array( $name, $args );
			return null;
		}
	}
}
