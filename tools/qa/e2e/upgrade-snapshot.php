<?php
/**
 * E2E only (spec 048 FR-040 step 3 and 6): one snapshot of what an upgrade must keep. Run with
 * `wp eval-file upgrade-snapshot.php [ids]`; prints one JSON document:
 * `options` (every `clicutcl_*` option, raw from the options table, unserialized without option
 * filters), `tables` (row count of every table whose name contains `clicutcl_`), `touch_ids` (ids of the
 * touch-event rows), `touch_columns`, `db_version`, `flag` and, when ids are passed (comma-separated),
 * `old_rows`: the four schema-7 columns of those rows where they exist.
 * The output holds fixture settings; the verifier compares it and the EVIDENCE file copies only names.
 *
 * @package ClickTrail
 */

global $wpdb;

$ct_e2e_snapshot = array(
	'options'       => array(),
	'tables'        => array(),
	'touch_ids'     => array(),
	'touch_columns' => array(),
	'old_rows'      => array(),
	'db_version'    => null,
	'flag'          => null,
);

$ct_e2e_rows = $wpdb->get_results( $wpdb->prepare( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_name", $wpdb->esc_like( 'clicutcl_' ) . '%' ), ARRAY_A );
foreach ( (array) $ct_e2e_rows as $ct_e2e_row ) {
	$ct_e2e_snapshot['options'][ $ct_e2e_row['option_name'] ] = maybe_unserialize( $ct_e2e_row['option_value'] );
}
$ct_e2e_snapshot['db_version'] = isset( $ct_e2e_snapshot['options']['clicutcl_db_version'] ) ? (int) $ct_e2e_snapshot['options']['clicutcl_db_version'] : null;
$ct_e2e_tracking               = $ct_e2e_snapshot['options']['clicutcl_tracking_v2'] ?? null;
$ct_e2e_snapshot['flag']       = is_array( $ct_e2e_tracking ) && ! empty( $ct_e2e_tracking['feature_flags']['abilities_enabled'] ) ? 1 : 0;

foreach ( (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', '%' . $wpdb->esc_like( 'clicutcl_' ) . '%' ) ) as $ct_e2e_table ) {
	$ct_e2e_snapshot['tables'][ $ct_e2e_table ] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$ct_e2e_table}`" );
}

$ct_e2e_touch = $wpdb->prefix . 'clicutcl_touch_events';
if ( isset( $ct_e2e_snapshot['tables'][ $ct_e2e_touch ] ) ) {
	$ct_e2e_snapshot['touch_ids']     = array_map( 'intval', (array) $wpdb->get_col( "SELECT id FROM `{$ct_e2e_touch}` ORDER BY id" ) );
	$ct_e2e_snapshot['touch_columns'] = (array) $wpdb->get_col( "SHOW COLUMNS FROM `{$ct_e2e_touch}`" );

	$ct_e2e_ids = array_filter( array_map( 'intval', explode( ',', (string) ( $args[0] ?? '' ) ) ) );
	$ct_e2e_new = array_intersect( array( 'interaction_type', 'interaction_provenance', 'conversion_origin', 'conversion_origin_provenance' ), $ct_e2e_snapshot['touch_columns'] );
	if ( $ct_e2e_ids && $ct_e2e_new ) {
		$ct_e2e_snapshot['old_rows'] = (array) $wpdb->get_results( 'SELECT id, ' . implode( ', ', $ct_e2e_new ) . " FROM `{$ct_e2e_touch}` WHERE id IN (" . implode( ',', $ct_e2e_ids ) . ') ORDER BY id', ARRAY_A );
	}
}

echo wp_json_encode( $ct_e2e_snapshot, JSON_UNESCAPED_SLASHES ) . "\n";
