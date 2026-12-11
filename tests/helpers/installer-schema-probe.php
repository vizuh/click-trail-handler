<?php
/**
 * Child-process probe for Installer::run() and Installer::maybe_upgrade() (spec 045).
 *
 * The installer requires ABSPATH . 'wp-admin/includes/upgrade.php', which the unit bootstrap cannot
 * provide (its ABSPATH is the tests directory), so TouchEventsProvenanceColumnsTest runs this file in
 * a fresh PHP process with ABSPATH pointing at a temporary directory that holds a recording dbDelta().
 *
 * Input (JSON on STDIN):
 * - abspath   string    Directory holding wp-admin/includes/upgrade.php.
 * - call      string    `run` or `maybe_upgrade`.
 * - options   object    Stored options before the call.
 * - columns   string[]  Columns SHOW COLUMNS reports for the touch events table.
 * - context   object    `admin`, `ajax`, `cron`, `cli` booleans; `pagenow` string (WordPress's $pagenow);
 *                       `user` string: absent for an anonymous request, `manager` for a logged-in user
 *                       with manage_options, any other value for a logged-in user without it.
 *
 * Output (JSON on STDOUT): `options`, `transients`, `dbdelta` (number of calls).
 *
 * @package ClickTrail
 */

$clicktrail_probe = json_decode( (string) stream_get_contents( STDIN ), true );
if ( ! is_array( $clicktrail_probe ) ) {
	fwrite( STDERR, 'invalid probe input' );
	exit( 2 );
}

define( 'ABSPATH', rtrim( (string) $clicktrail_probe['abspath'], '/' ) . '/' );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'ARRAY_A', 'ARRAY_A' );
if ( ! empty( $clicktrail_probe['context']['cli'] ) ) {
	define( 'WP_CLI', true );
}

$GLOBALS['probe_options']    = (array) $clicktrail_probe['options'];
$GLOBALS['probe_transients'] = array();
$GLOBALS['probe_context']    = (array) $clicktrail_probe['context'];
$GLOBALS['probe_dbdelta']    = 0;
if ( isset( $clicktrail_probe['context']['pagenow'] ) ) {
	$GLOBALS['pagenow'] = (string) $clicktrail_probe['context']['pagenow'];
}

function get_option( $option, $default = false ) {
	return array_key_exists( $option, $GLOBALS['probe_options'] ) ? $GLOBALS['probe_options'][ $option ] : $default;
}

function update_option( $option, $value, $autoload = null ) {
	$GLOBALS['probe_options'][ $option ] = $value;
	return true;
}

function get_transient( $key ) {
	return $GLOBALS['probe_transients'][ $key ] ?? false;
}

function set_transient( $key, $value, $expiration = 0 ) {
	$GLOBALS['probe_transients'][ $key ] = $value;
	return true;
}

function delete_transient( $key ) {
	unset( $GLOBALS['probe_transients'][ $key ] );
	return true;
}

function absint( $value ) {
	return abs( (int) $value );
}

function esc_sql( $value ) {
	return $value;
}

function is_admin() {
	return ! empty( $GLOBALS['probe_context']['admin'] );
}

function wp_doing_ajax() {
	return ! empty( $GLOBALS['probe_context']['ajax'] );
}

function wp_doing_cron() {
	return ! empty( $GLOBALS['probe_context']['cron'] );
}

function is_user_logged_in() {
	return isset( $GLOBALS['probe_context']['user'] );
}

function current_user_can( $capability ) {
	return 'manage_options' === $capability && 'manager' === ( $GLOBALS['probe_context']['user'] ?? '' );
}

/**
 * `$wpdb` answering the installer's probes: every table exists, the touch events table has the
 * listed columns and the complete `blog_event_key`, the queue has `status`.
 */
final class Installer_Probe_Wpdb {
	public $prefix = 'wp_';

	/** @var string[] */
	private $columns;

	public function __construct( array $columns ) {
		$this->columns = $columns;
	}

	public function get_charset_collate() {
		return '';
	}

	public function prepare( $query, ...$args ) {
		return array(
			'sql'  => $query,
			'args' => $args,
		);
	}

	public function get_var( $query ) {
		$sql = $query['sql'];
		$arg = $query['args'][0] ?? '';
		if ( 0 === strpos( $sql, 'SHOW TABLES LIKE' ) ) {
			return $arg;
		}
		if ( false !== strpos( $sql, 'SHOW COLUMNS FROM wp_clicutcl_touch_events' ) ) {
			return in_array( $arg, $this->columns, true ) ? $arg : null;
		}
		if ( false !== strpos( $sql, 'SHOW COLUMNS FROM wp_clicutcl_queue' ) ) {
			return 'status' === $arg ? $arg : null;
		}
		return null;
	}

	public function get_results( $query, $output = null ) {
		return array(
			array(
				'Column_name' => 'blog_id',
				'Non_unique'  => '0',
				'Sub_part'    => null,
			),
			array(
				'Column_name' => 'event_key',
				'Non_unique'  => '0',
				'Sub_part'    => null,
			),
		);
	}
}

$GLOBALS['wpdb'] = new Installer_Probe_Wpdb( (array) $clicktrail_probe['columns'] );

require dirname( __DIR__, 2 ) . '/includes/database/class-installer.php';

if ( 'run' === $clicktrail_probe['call'] ) {
	\CLICUTCL\Database\Installer::run();
} else {
	\CLICUTCL\Database\Installer::maybe_upgrade();
}

echo json_encode(
	array(
		'options'    => $GLOBALS['probe_options'],
		'transients' => $GLOBALS['probe_transients'],
		'dbdelta'    => $GLOBALS['probe_dbdelta'],
	)
);
