<?php
/**
 * ClickTrail Playground compatibility lab fixture. Lab only. Never deploy.
 *
 * Mounted as an mu-plugin by tools/qa/playground/run.sh into a throwaway WordPress Playground site.
 * Loading this file only defines constants and functions: no hook, route, shortcode, admin page or
 * top-level side effect. `ct_lab_run()` is called only by the blueprint's runPHP entry line and does
 * nothing unless the constant CT_LAB is true and /lab/scenario.json exists.
 *
 * It seeds fixed data through the plugin's own PHP API (Installer::run(), Touch_Events_Store::record(),
 * update_option() on the plugin's option names), calls one read-only operation through
 * CLICUTCL\Services\Operations::run() with a runtime Access, and writes one file, /lab/out/result.json.
 * It issues no SQL of its own and dispatches no event. Spec: specs/047-playground-compatibility-lab/.
 *
 * @package ClickTrail
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** The fixed instant of every lab run: 2027-01-01T00:00:00Z. */
const CT_LAB_NOW = 1798761600;

/** Named fixture sets. tools/qa/playground/lab.js reads this line with a regular expression. */
const CT_LAB_FIXTURES = array( 'empty', 'baseline', 'delivery-no-endpoint', 'delivery-marker-endpoint', 'consent-mode-on', 'schema6-write-path' );

/** Case actors: administrator is user 1, anonymous is user 0. */
const CT_LAB_ACTORS = array( 'administrator', 'anonymous' );

/** Directory mounted by the runner: scenario.json in, out/result.json out. */
const CT_LAB_DIR = '/lab';

/** Option 045 adds to mark the provenance columns ready. Its constant in Installer is private. */
const CT_LAB_PROVENANCE_OPTION = 'clicutcl_touch_events_provenance_ready';

/** Synthetic endpoint with a path and query marker; `.invalid` never resolves (RFC 2606). */
const CT_LAB_MARKER_ENDPOINT = 'https://capture.invalid/collect/ct-lab-marker-path?key=ct-lab-marker-secret';

/**
 * Entry point, called by the blueprint's runPHP step after wp-load.php.
 *
 * @return void
 */
function ct_lab_run(): void {
	if ( ! defined( 'CT_LAB' ) || true !== CT_LAB || ! is_readable( CT_LAB_DIR . '/scenario.json' ) ) {
		return;
	}

	$case = ct_lab_read_case();
	$id   = isset( $case['case'] ) ? $case['case']['id'] : null;
	if ( isset( $case['error'] ) ) {
		ct_lab_write( ct_lab_output( $id, $case['error'], null, null, null ) );
		return;
	}
	$case = $case['case'];

	if ( ! class_exists( 'CLICUTCL\\Database\\Installer' ) ) {
		ct_lab_write( ct_lab_output( $id, 'plugin_missing', null, null, null ) );
		return;
	}
	if ( ! class_exists( 'CLICUTCL\\Services\\Operations' ) || ! class_exists( 'CLICUTCL\\Services\\Access' ) ) {
		ct_lab_write( ct_lab_output( $id, 'services_missing', null, null, null ) );
		return;
	}
	$operation = \CLICUTCL\Services\Operations::get( $case['operation'] );
	if ( null === $operation || true !== ( $operation['readonly'] ?? null ) ) {
		ct_lab_write( ct_lab_output( $id, 'operation_unknown', null, null, null ) );
		return;
	}
	if ( ! ct_lab_fixture_available( $case['fixture'] ) ) {
		ct_lab_write( ct_lab_output( $id, 'fixture_unavailable', null, null, null ) );
		return;
	}

	$seed = ct_lab_seed( $case['fixture'] );
	if ( ! ct_lab_storage_ready( $seed ) ) {
		ct_lab_write( ct_lab_output( $id, 'storage_not_ready', $seed, null, null ) );
		return;
	}

	wp_set_current_user( 'administrator' === $case['actor'] ? 1 : 0 );
	$response = \CLICUTCL\Services\Operations::run( $case['operation'], $case['input'], \CLICUTCL\Services\Access::from_runtime(), CT_LAB_NOW );

	$error  = null;
	$result = null;
	if ( is_wp_error( $response ) ) {
		$data  = $response->get_error_data();
		$error = array(
			'code'   => (string) $response->get_error_code(),
			'status' => is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0,
		);
	} elseif ( is_array( $response ) ) {
		$result = $response;
	}

	ct_lab_write( ct_lab_output( $id, null, $seed, $error, $result ) );
}

/**
 * Read and validate /lab/scenario.json.
 *
 * @return array{case?:array{id:string,operation:string,input:array,fixture:string,actor:string},error?:string}
 */
function ct_lab_read_case(): array {
	$text = file_get_contents( CT_LAB_DIR . '/scenario.json' );
	return ct_lab_validate_case( is_string( $text ) ? json_decode( $text, true ) : null );
}

/**
 * Keep only id, operation, input, fixture and actor of a decoded scenario and check each. Pure.
 *
 * @param mixed $raw Decoded scenario.json.
 * @return array{case?:array{id:string,operation:string,input:array,fixture:string,actor:string},error?:string}
 */
function ct_lab_validate_case( $raw ): array {
	if ( ! is_array( $raw ) ) {
		return array( 'error' => 'scenario_invalid' );
	}
	$id        = $raw['id'] ?? null;
	$operation = $raw['operation'] ?? null;
	$input     = $raw['input'] ?? null;
	if ( ! is_string( $id ) || 1 !== preg_match( '/^[a-z0-9][a-z0-9.-]{0,79}$/', $id ) ) {
		return array( 'error' => 'scenario_invalid' );
	}
	if ( ! is_string( $operation ) || 1 !== preg_match( '/^[a-z0-9][a-z0-9-]{0,63}$/', $operation ) || ! is_array( $input ) ) {
		return array( 'error' => 'scenario_invalid' );
	}
	$fixture = $raw['fixture'] ?? null;
	if ( ! is_string( $fixture ) || ! in_array( $fixture, CT_LAB_FIXTURES, true ) ) {
		return array( 'error' => 'fixture_unknown' );
	}
	$actor = $raw['actor'] ?? null;
	if ( ! is_string( $actor ) || ! in_array( $actor, CT_LAB_ACTORS, true ) ) {
		return array( 'error' => 'actor_unknown' );
	}
	return array(
		'case' => array(
			'id'        => $id,
			'operation' => $operation,
			'input'     => $input,
			'fixture'   => $fixture,
			'actor'     => $actor,
		),
	);
}

/**
 * Whether a fixture can run on this base. Only `schema6-write-path` needs a slice (045) that may be
 * absent; there the provenance marker it sets would mean nothing.
 *
 * @param string $fixture Fixture name.
 * @return bool
 */
function ct_lab_fixture_available( string $fixture ): bool {
	if ( 'schema6-write-path' === $fixture ) {
		return method_exists( 'CLICUTCL\\Database\\Installer', 'touch_events_provenance_ready' );
	}
	return in_array( $fixture, CT_LAB_FIXTURES, true );
}

/**
 * Options a fixture writes, option name => value. Pure. Names come from the owning classes' public
 * constants, except the 045 provenance marker, whose constant is private.
 *
 * @param string $fixture Fixture name.
 * @return array<string,mixed>
 */
function ct_lab_fixture_options( string $fixture ): array {
	switch ( $fixture ) {
		case 'delivery-no-endpoint':
			return array(
				\CLICUTCL\Server_Side\Settings::OPTION_SITE => array(
					'enabled'      => 1,
					'endpoint_url' => '',
					'adapter'      => 'generic',
				),
			);
		case 'delivery-marker-endpoint':
			return array(
				\CLICUTCL\Server_Side\Settings::OPTION_SITE => array(
					'enabled'      => 1,
					'endpoint_url' => CT_LAB_MARKER_ENDPOINT,
					'adapter'      => 'generic',
				),
			);
		case 'consent-mode-on':
			return array(
				\CLICUTCL\Modules\Consent_Mode\Consent_Mode_Settings::OPTION => array(
					'enabled'           => true,
					'mode'              => 'strict',
					'regions'           => array(),
					'cmp_source'        => 'auto',
					'cmp_timeout_ms'    => 3000,
					'cookie_name'       => 'ct_consent',
					'gcm_analytics_key' => 'analytics_storage',
				),
			);
		case 'schema6-write-path':
			$min = 'CLICUTCL\\Database\\Installer::TOUCH_EVENTS_MIN_DB_VERSION';
			return array(
				\CLICUTCL\Database\Installer::DB_VERSION_OPTION => defined( $min ) ? (int) constant( $min ) : 6,
				CT_LAB_PROVENANCE_OPTION                        => 0,
			);
	}
	return array();
}

/**
 * The `record()` calls of a fixture. Pure: fixed ids, timestamps and amounts, no wall clock.
 *
 * Each entry: `event` (a Server_Side\Event::to_array() payload), `consent`, `intake`, `integration`,
 * and `replay_of` (index of the entry it replays, or null).
 *
 * @param string $fixture Fixture name.
 * @return array<int,array{event:array,consent:bool,intake:string,integration:string,replay_of:?int}>
 */
function ct_lab_fixture_events( string $fixture ): array {
	if ( 'baseline' !== $fixture && 'schema6-write-path' !== $fixture ) {
		return array();
	}

	$paid     = array(
		'lt_source'   => 'google',
		'lt_medium'   => 'cpc',
		'lt_campaign' => 'brand',
	);
	$purchase = static function ( string $event_id, float $value, array $meta ) use ( $paid ): array {
		return ct_lab_event(
			'purchase',
			$event_id,
			1,
			$paid,
			array(
				'value'    => $value,
				'currency' => 'EUR',
			),
			$meta
		);
	};
	$order    = array(
		'order_id'   => 1001,
		'platform'   => 'woocommerce',
		'session_id' => 'ct-lab-marker-session',
	);

	$row1                             = $purchase( 'ct-lab-0001', 49.99, $order );
	$row1['identity']['hashed_email'] = 'ct-lab-marker-hashed-email';

	return array(
		ct_lab_entry( $row1, true, 'server', 'woocommerce', null ),
		ct_lab_entry(
			ct_lab_event(
				'form_submission',
				'ct-lab-0002',
				2,
				array(
					'lt_source' => 'newsletter',
					'lt_medium' => 'email',
				)
			),
			true,
			'server',
			'contact-form-7',
			null
		),
		ct_lab_entry( ct_lab_event( 'form_submission', 'ct-lab-0003', 3, array() ), true, 'server', 'contact-form-7', null ),
		ct_lab_entry( ct_lab_event( 'lead', 'ct-lab-0004', 4, array( 'lt_source' => 'partner' ) ), true, 'webhook', 'calendly', null ),
		ct_lab_entry(
			ct_lab_event(
				'sign_up',
				'ct-lab-0005',
				5,
				array(
					'lt_source' => 'google',
					'lt_medium' => 'organic',
				)
			),
			true,
			'browser',
			'',
			null
		),
		ct_lab_entry(
			ct_lab_event(
				'lead',
				'ct-lab-0006',
				6,
				array(
					'lt_source'   => 'google',
					'lt_medium'   => 'cpc',
					'lt_campaign' => '=HYPERLINK("http://capture.invalid")<script>ct-lab</script>',
				)
			),
			true,
			'server',
			'',
			null
		),
		ct_lab_entry( $purchase( 'ct-lab-0001', 999.0, $order ), true, 'server', 'woocommerce', 0 ),
		ct_lab_entry( $purchase( 'ct-lab-0008', 49.99, array( 'platform' => 'woocommerce' ) ), false, 'server', 'woocommerce', null ),
	);
}

/**
 * One event payload in the shape of Server_Side\Event::to_array(). Pure.
 *
 * @param string $name        Event name.
 * @param string $event_id    Event id.
 * @param int    $days_ago    Days before CT_LAB_NOW.
 * @param array  $attribution Flat attribution keys.
 * @param array  $commerce    Commerce block.
 * @param array  $meta        Meta block.
 * @return array<string,mixed>
 */
function ct_lab_event( string $name, string $event_id, int $days_ago, array $attribution, array $commerce = array(), array $meta = array() ): array {
	return array(
		'event_name'  => $name,
		'event_id'    => $event_id,
		'timestamp'   => CT_LAB_NOW - ( $days_ago * 86400 ),
		'source'      => 'server',
		'page'        => array(),
		'wa'          => array(),
		'form'        => array(),
		'commerce'    => $commerce,
		'attribution' => $attribution,
		'identity'    => array(),
		'consent'     => array(),
		'meta'        => $meta,
	);
}

/**
 * One record() call. Pure.
 *
 * @param array    $event       Event payload.
 * @param bool     $consent     Consent allowed.
 * @param string   $intake      Intake.
 * @param string   $integration Integration key.
 * @param int|null $replay_of   Index of the replayed entry.
 * @return array{event:array,consent:bool,intake:string,integration:string,replay_of:?int}
 */
function ct_lab_entry( array $event, bool $consent, string $intake, string $integration, ?int $replay_of ): array {
	return array(
		'event'       => $event,
		'consent'     => $consent,
		'intake'      => $intake,
		'integration' => $integration,
		'replay_of'   => $replay_of,
	);
}

/**
 * Whether the seed report says the touch write path can record. Pure.
 *
 * @param array $seed Seed report.
 * @return bool
 */
function ct_lab_storage_ready( array $seed ): bool {
	return true === ( $seed['touch_events_ready'] ?? null ) && true === ( $seed['storage_ready'] ?? null );
}

/**
 * Seed a fixture and return the seed report. Stops before any record() call when storage is not ready.
 *
 * @param string $fixture Fixture name.
 * @return array<string,mixed>
 */
function ct_lab_seed( string $fixture ): array {
	global $wpdb;

	\CLICUTCL\Database\Installer::run();

	$written = 0;
	foreach ( ct_lab_fixture_options( $fixture ) as $name => $value ) {
		update_option( $name, $value );
		++$written;
	}

	$installer = 'CLICUTCL\\Database\\Installer';
	$seed      = array(
		'fixture'             => $fixture,
		'db_version'          => (int) get_option( \CLICUTCL\Database\Installer::DB_VERSION_OPTION, 0 ),
		'db_expected_version' => (int) \CLICUTCL\Database\Installer::DB_VERSION,
		'touch_events_ready'  => \CLICUTCL\Database\Installer::touch_events_table_ready(),
		'storage_ready'       => (bool) \CLICUTCL\Admin\Conversions_Query::storage_ready(),
		'provenance_ready'    => method_exists( $installer, 'touch_events_provenance_ready' ) ? (bool) call_user_func( array( $installer, 'touch_events_provenance_ready' ) ) : null,
		'options_written'     => $written,
		'record_calls'        => 0,
		'rows_visible'        => 0,
		'db_error'            => '',
	);
	if ( ! ct_lab_storage_ready( $seed ) ) {
		return $seed;
	}

	$blog_id = get_current_blog_id();
	foreach ( ct_lab_fixture_events( $fixture ) as $entry ) {
		\CLICUTCL\Database\Touch_Events_Store::record( $entry['event'], $entry['consent'], $blog_id, $entry['intake'], $entry['integration'] );
		++$seed['record_calls'];
	}

	$page                 = \CLICUTCL\Admin\Conversions_Query::page( \CLICUTCL\Admin\Conversions_Query::normalize_filters( array() ), 1, 100 );
	$seed['rows_visible'] = (int) $page['total'];
	$seed['db_error']     = substr( (string) $wpdb->last_error, 0, 200 );
	return $seed;
}

/**
 * The result file contract (plan.md, contract 1). Pure apart from the version reads.
 *
 * @param string|null $id        Case id, null when the scenario was invalid.
 * @param string|null $lab_error Lab error code.
 * @param array|null  $seed      Seed report.
 * @param array|null  $error     Operation error.
 * @param array|null  $result    Envelope.
 * @return array<string,mixed>
 */
function ct_lab_output( ?string $id, ?string $lab_error, ?array $seed, ?array $error, ?array $result ): array {
	global $wpdb;

	$lab = array(
		'wp'            => (string) get_bloginfo( 'version' ),
		'php'           => PHP_VERSION,
		'plugin'        => defined( 'CLICUTCL_VERSION' ) ? (string) CLICUTCL_VERSION : '',
		'db_engine'     => defined( 'DB_ENGINE' ) ? (string) DB_ENGINE : 'mysql',
		'wpdb_class'    => is_object( $wpdb ) ? get_class( $wpdb ) : '',
		'abilities_api' => function_exists( 'wp_register_ability' ),
		'now'           => gmdate( 'Y-m-d\TH:i:s\Z', CT_LAB_NOW ),
		'error'         => $lab_error,
	);
	if ( null !== $seed ) {
		$lab['seed'] = $seed;
	}

	return array(
		'contract' => 1,
		'case'     => $id,
		'lab'      => $lab,
		'error'    => null === $lab_error ? $error : null,
		'result'   => null === $lab_error ? $result : null,
	);
}

/**
 * Write /lab/out/result.json. The only file this fixture writes.
 *
 * @param array $out Result.
 * @return void
 */
function ct_lab_write( array $out ): void {
	$json = wp_json_encode( $out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION );
	if ( ! is_string( $json ) ) {
		$json = '{ "contract": 1, "lab": { "error": "encode_failed" } }';
	}
	file_put_contents( CT_LAB_DIR . '/out/result.json', $json . "\n" );
}
