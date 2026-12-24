<?php
/**
 * Detection of ClickTrail's own admin screens.
 *
 * @package ClickTrail
 */

namespace CLICUTCL\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Answers whether the current admin screen belongs to ClickTrail.
 *
 * Every ClickTrail page slug starts with `clicutcl-`, and WordPress builds the screen ID from the
 * slug: `toplevel_page_clicutcl-conversions`, `clicktrail_page_clicutcl-*` and, for the hidden setup
 * wizard, `admin_page_clicutcl-setup`.
 */
class Admin_Screen {

	/**
	 * ID of the current screen when it is one of ClickTrail's, otherwise an empty string.
	 *
	 * @return string
	 */
	public static function current_clicktrail_id(): string {
		if ( ! function_exists( 'get_current_screen' ) ) {
			return '';
		}
		$screen = get_current_screen();
		if ( ! $screen instanceof \WP_Screen ) {
			return '';
		}
		$id = (string) $screen->id;
		return false !== strpos( $id, 'clicutcl' ) ? $id : '';
	}

	/**
	 * Whether the current screen is one of ClickTrail's admin pages, the setup wizard included.
	 *
	 * @return bool
	 */
	public static function is_clicktrail(): bool {
		return '' !== self::current_clicktrail_id();
	}
}
