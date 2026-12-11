<?php
/**
 * Disposable WordPress/MariaDB check for migration and atomic event dedup.
 * Run: CLICKTRAIL_DISPOSABLE_DB_TEST=1 wp eval-file tools/qa/touch-events-db.test.php
 * Requires a fresh local WordPress database with no ClickTrail tables.
 *
 * @package ClickTrail
 */

use CLICUTCL\Admin\Conversions_Query;
use CLICUTCL\Database\Installer;
use CLICUTCL\Database\Touch_Events_Store;

if ( '1' !== getenv( 'CLICKTRAIL_DISPOSABLE_DB_TEST' ) || 'local' !== wp_get_environment_type() ) {
	throw new RuntimeException( 'Only run against an explicitly disposable local database.' );
}

require_once dirname( __DIR__, 2 ) . '/includes/database/class-installer.php';
require_once dirname( __DIR__, 2 ) . '/includes/database/class-touch-events-store.php';
require_once dirname( __DIR__, 2 ) . '/includes/admin/class-conversions-query.php';

global $wpdb;
$table = $wpdb->prefix . 'clicutcl_touch_events';
foreach ( array( 'clicutcl_events', 'clicutcl_queue', 'clicutcl_touch_events', 'clicutcl_whatsapp_refs' ) as $suffix ) {
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->prefix . $suffix ) ) ) {
		throw new RuntimeException( 'Refusing to overwrite existing ClickTrail tables.' );
	}
}

$check = static function ( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
};

Installer::run();
$check( Installer::DB_VERSION === (int) get_option( Installer::DB_VERSION_OPTION ), 'Fresh install did not become ready.' );
$check( Installer::touch_events_provenance_ready(), 'Fresh install did not record the provenance marker.' );

// Reconstruct the v3 table, including a historical row with no event identity.
$wpdb->query( "ALTER TABLE {$table} DROP INDEX blog_event_key, DROP COLUMN event_key, DROP COLUMN event_id" );
$wpdb->insert( $table, array( 'event_name' => 'legacy', 'created_at' => '2026-01-01 00:00:00' ) );
update_option( Installer::DB_VERSION_OPTION, 3 );
Installer::run();
$check( Installer::DB_VERSION === (int) get_option( Installer::DB_VERSION_OPTION ), 'Upgrade did not become ready.' );
$check( 1 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE event_id IS NULL AND event_key IS NULL" ), 'Migration lost or re-keyed legacy data.' );

$event = array(
	'event_name' => 'purchase',
	'event_id'   => 'purchase_123',
	'timestamp'  => 1700000000,
	'commerce'   => array( 'value' => 49.99, 'currency' => 'EUR' ),
);
Touch_Events_Store::record( $event, true, 1 );
$replay = array_replace( $event, array( 'commerce' => array( 'value' => 999 ) ) );
Touch_Events_Store::record( $replay, true, 1 );
$check( '' === $wpdb->last_error, 'Replay caused a database error.' );
$check( 1 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE event_id = 'purchase_123'" ), 'Replay inflated the ledger.' );
$check( '49.9900' === $wpdb->get_var( "SELECT amount FROM {$table} WHERE event_id = 'purchase_123'" ), 'Replay overwrote original value.' );

Touch_Events_Store::record( $event, true, 2 );
Touch_Events_Store::record( array_replace( $event, array( 'event_name' => 'refund' ) ), true, 1 );
Touch_Events_Store::record( array_replace( $event, array( 'event_id' => 'PURCHASE_123' ) ), true, 1 );
Touch_Events_Store::record( array_replace( $event, array( 'event_id' => str_repeat( 'x', 512 ) ) ), true, 1 );
$check( 6 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ), 'Distinct event, site or case was collapsed.' );

Touch_Events_Store::record( array_replace( $event, array( 'event_id' => 'denied' ) ), false, 1 );
$check( 6 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ), 'Denied event was persisted.' );
Touch_Events_Store::record( array_replace( $event, array( 'event_id' => '' ) ), true, 1 );
Touch_Events_Store::record( array_replace( $event, array( 'event_id' => '' ) ), true, 1 );
$check( 8 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ), 'Unknown event identities were collapsed.' );

// An incomplete migration must not write rows without the unique index.
update_option( Installer::DB_VERSION_OPTION, 3 );
Touch_Events_Store::record( array_replace( $event, array( 'event_id' => 'upgrade-pending' ) ), true, 1 );
$check( 8 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ), 'Incomplete schema accepted an event.' );
update_option( Installer::DB_VERSION_OPTION, Installer::DB_VERSION );

// Schema 6 -> 7 (spec 045): the four columns are added with 'unknown' on existing rows.
$provenance_columns = array( 'interaction_type', 'interaction_provenance', 'conversion_origin', 'conversion_origin_provenance' );
$drop_provenance    = static function () use ( $wpdb, $table, $provenance_columns ): void {
	$wpdb->query( "ALTER TABLE {$table} DROP COLUMN " . implode( ', DROP COLUMN ', $provenance_columns ) );
};
$provenance_of      = static function ( string $event_id ) use ( $wpdb, $table ): array {
	return (array) $wpdb->get_row( $wpdb->prepare( "SELECT intake, interaction_type, interaction_provenance, conversion_origin, conversion_origin_provenance FROM {$table} WHERE event_id = %s", $event_id ), ARRAY_A );
};
$unknown            = array(
	'interaction_type'             => 'unknown',
	'interaction_provenance'       => 'unknown',
	'conversion_origin'            => 'unknown',
	'conversion_origin_provenance' => 'unknown',
);
$rows_before        = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );

$drop_provenance();
delete_option( 'clicutcl_touch_events_provenance_ready' );
$wpdb->insert(
	$table,
	array(
		'event_name'   => 'form_submission',
		'event_id'     => 'schema6-row',
		'event_key'    => hash( 'sha256', 'schema6-row' ),
		'intake'       => 'server',
		'integration'  => 'wpforms',
		'touch_source' => 'google',
		'created_at'   => '2026-06-01 00:00:00',
	)
);
update_option( Installer::DB_VERSION_OPTION, 6 );
$started = microtime( true );
Installer::run();
$elapsed = microtime( true ) - $started;
$check( 7 === (int) get_option( Installer::DB_VERSION_OPTION ), 'Schema 6 did not reach 7.' );
$check( Installer::touch_events_provenance_ready(), 'Schema 7 did not record the provenance marker.' );
$check( $rows_before + 1 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ), 'Schema 7 upgrade lost rows.' );
$check( 'google' === $wpdb->get_var( "SELECT touch_source FROM {$table} WHERE event_id = 'schema6-row'" ), 'Schema 7 upgrade changed an existing column.' );
$check( array_merge( array( 'intake' => 'server' ), $unknown ) === $provenance_of( 'schema6-row' ), 'Existing rows do not read unknown.' );

// Classification and the replay rule on a real server.
Touch_Events_Store::record( array_replace( $event, array( 'event_name' => 'qualified_lead', 'event_id' => 'lifecycle-1' ) ), true, 1, 'lifecycle' );
$check(
	array(
		'intake'                       => 'lifecycle',
		'interaction_type'             => 'api_client',
		'interaction_provenance'       => 'verified',
		'conversion_origin'            => 'rest_api',
		'conversion_origin_provenance' => 'verified',
	) === $provenance_of( 'lifecycle-1' ),
	'Lifecycle row was not classified.'
);
$form_event = array(
	'event_name' => 'form_submission',
	'event_id'   => 'form-replay-1',
	'timestamp'  => 1700000000,
	'form'       => array( 'platform' => 'gravityforms' ),
	'meta'       => array( 'interaction_type' => 'human_browser' ),
);
Touch_Events_Store::record( $form_event, true, 1, 'browser' );
$check( array( 'intake' => 'browser', 'interaction_type' => 'human_browser', 'interaction_provenance' => 'declared', 'conversion_origin' => 'unknown', 'conversion_origin_provenance' => 'unknown' ) === $provenance_of( 'form-replay-1' ), 'Browser row was not stored as declared.' );
Touch_Events_Store::record( array_replace( $form_event, array( 'meta' => array() ) ), true, 1, 'server' );
$check( array( 'intake' => 'server', 'interaction_type' => 'unknown', 'interaction_provenance' => 'unknown', 'conversion_origin' => 'web_form', 'conversion_origin_provenance' => 'verified' ) === $provenance_of( 'form-replay-1' ), 'Server write did not replace the browser row as a group.' );
$server_first = array_replace( $form_event, array( 'event_id' => 'form-replay-2', 'meta' => array() ) );
Touch_Events_Store::record( $server_first, true, 1, 'server' );
Touch_Events_Store::record( array_replace( $server_first, array( 'meta' => array( 'conversion_origin' => 'checkout' ) ) ), true, 1, 'browser' );
$check( array( 'intake' => 'server', 'interaction_type' => 'unknown', 'interaction_provenance' => 'unknown', 'conversion_origin' => 'web_form', 'conversion_origin_provenance' => 'verified' ) === $provenance_of( 'form-replay-2' ), 'Browser replay overwrote the server row.' );
$check( '' === $wpdb->last_error, 'Classification writes caused a database error.' );

// Columns missing (dbDelta could not add them): writes and the Conversions screen keep working.
$drop_provenance();
update_option( Installer::DB_VERSION_OPTION, 6 );
update_option( 'clicutcl_touch_events_provenance_ready', 0 );
Touch_Events_Store::record(
	array(
		'event_name'  => 'form_submission',
		'event_id'    => 'columns-missing-1',
		'timestamp'   => 1700000000,
		'form'        => array( 'platform' => 'fluentform' ),
		'attribution' => array( 'ft_source' => 'google', 'ft_medium' => 'cpc' ),
	),
	true,
	1,
	'server'
);
$check( '' === $wpdb->last_error, 'A schema-6 write caused a database error.' );
$check( 1 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE event_id = 'columns-missing-1'" ), 'A schema-6 site stopped recording conversions.' );
$check( Conversions_Query::storage_ready(), 'The Conversions screen stopped reading a schema-6 site.' );
$listed = Conversions_Query::page( Conversions_Query::normalize_filters( array() ), 1, 100 );
$check( '' === $wpdb->last_error, 'The Conversions query failed without the schema-7 columns.' );
$check( in_array( 'fluentform', array_column( $listed['rows'], 'integration' ), true ), 'The schema-6 row is not listed.' );
Installer::run();
$check( 7 === (int) get_option( Installer::DB_VERSION_OPTION ), 'The retried upgrade did not reach 7.' );
$check( Installer::touch_events_provenance_ready(), 'The retried upgrade did not record the marker.' );
$check( array_merge( array( 'intake' => 'server' ), $unknown ) === $provenance_of( 'columns-missing-1' ), 'A row written without the columns does not read unknown.' );
$listed = Conversions_Query::page( Conversions_Query::normalize_filters( array() ), 1, 100 );
$check( '' === $wpdb->last_error && array_key_exists( 'conversion_origin', $listed['rows'][0] ?? array() ), 'The Conversions query does not select the schema-7 columns.' );

printf( "Schema 6 -> 7 ALTER on %d rows took %.3f s (one observation on a small table).\n", $rows_before + 1, $elapsed );
printf( "Database: %s\n", $wpdb->get_var( 'SELECT VERSION()' ) );
echo "PASS: fresh install, v3 migration, replay, isolation, consent, incomplete-schema, schema-7 upgrade, classification replay and columns-missing checks.\n";
