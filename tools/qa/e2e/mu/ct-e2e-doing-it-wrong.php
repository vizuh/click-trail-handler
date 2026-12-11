<?php
/**
 * E2E only: record `_doing_it_wrong()` calls while option `ct_e2e_log_doing_it_wrong` is truthy.
 *
 * Appends one JSON line `{ function, message, version }` per call to
 * `wp-content/ct-doing-it-wrong.jsonl`, so the agent-surfaces check (spec 048 FR-015) can fail on a
 * notice about a `clicktrail/` ability or the `clicktrail` category raised during registration, which
 * happens before any probe file runs. Inert while the option is off. Never deploy.
 *
 * @package ClickTrail
 */

add_action(
	'doing_it_wrong_run',
	static function ( $function_name, $message, $version ) {
		if ( ! get_option( 'ct_e2e_log_doing_it_wrong' ) ) {
			return;
		}
		$line = wp_json_encode(
			array(
				'function' => (string) $function_name,
				'message'  => (string) $message,
				'version'  => (string) $version,
			)
		);
		if ( is_string( $line ) ) {
			file_put_contents( WP_CONTENT_DIR . '/ct-doing-it-wrong.jsonl', $line . "\n", FILE_APPEND );
		}
	},
	10,
	3
);
