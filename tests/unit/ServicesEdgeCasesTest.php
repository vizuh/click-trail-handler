<?php
/**
 * Edge cases of the application services that the per-story tests do not reach (spec 040 QA pass):
 * an empty site, corrupt stored values, very large integer input, WP-CLI denial on every operation,
 * multisite, sites without the Abilities API, closed input types, and the data-classification table.
 *
 * @package ClickTrail
 */

declare(strict_types=1);

use CLICUTCL\Services\Access;
use CLICUTCL\Services\Operations;
use PHPUnit\Framework\TestCase;

/**
 * Class ServicesEdgeCasesTest
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class ServicesEdgeCasesTest extends TestCase {

	private const NOW = 1797508800; // 2026-12-17T12:00:00Z.

	private const ROOT = __DIR__ . '/../..';

	/**
	 * Catalog ids (literal: data providers run in the parent process). ServicesReadOnlyContractTest keeps
	 * the same list equal to `Operations::all()`; test_ids_match_the_catalog() repeats that check here.
	 */
	private const IDS = array(
		'get-status',
		'list-integrations',
		'get-tracking-health',
		'get-attribution-summary',
		'list-conversions',
		'get-delivery-health',
		'inspect-form',
		'check-consent',
		'get-compatibility',
		'doctor',
		'plan-repair',
	);

	/**
	 * Operations that read stored conversions.
	 */
	private const CONVERSION_READERS = array( 'list-integrations', 'get-tracking-health', 'get-attribution-summary', 'list-conversions' );

	/**
	 * Options whose stored value the services read; seeded with corrupt values below.
	 */
	private const READ_OPTIONS = array(
		'clicutcl_attribution_settings',
		'clicutcl_consent_mode',
		'clicutcl_gtm',
		'clicutcl_tracking_v2',
		'clicutcl_server_side',
		'clicutcl_sitehealth_status',
		'clicutcl_db_version',
		'clicutcl_events_table_ready',
		'clicutcl_queue_table_ready',
		'clicutcl_touch_events_table_ready',
		'clicutcl_whatsapp_refs_table_ready',
	);

	protected function setUp(): void {
		require_once dirname( __DIR__ ) . '/helpers/services-doubles.php';
		require_once __DIR__ . '/ServicesResultContractTest.php';
	}

	protected function tearDown(): void {
		Operations::reset();
	}

	/**
	 * Every operation id.
	 *
	 * @return array<string,array{0:string}>
	 */
	public function operation_ids(): array {
		$out = array();
		foreach ( self::IDS as $id ) {
			$out[ $id ] = array( $id );
		}
		return $out;
	}

	/**
	 * Run an operation as a capable user and return the validated envelope.
	 *
	 * @param string              $id    Operation id.
	 * @param array<string,mixed> $input Input.
	 * @return array<string,mixed>
	 */
	private function run_as_admin( string $id, array $input = array() ): array {
		$GLOBALS['clicktrail_test_current_user_can'] = true;
		$envelope                                   = Operations::run( $id, $input, Access::for_current_user(), self::NOW );
		$this->assertIsArray( $envelope, $id . ' returned an error' );
		ServicesResultContractTest::assertValidEnvelope( $envelope );
		return $envelope;
	}

	public function test_ids_match_the_catalog(): void {
		$this->assertSame( self::IDS, array_keys( Operations::all() ) );
	}

	// ----- Empty and corrupt data -----

	/**
	 * A fresh site: no option, no transient, no table marker, no conversion, no form plugin, and no
	 * Abilities API (WordPress before 6.9).
	 *
	 * @dataProvider operation_ids
	 */
	public function test_operation_works_on_an_empty_site_without_the_abilities_api( string $id ): void {
		$wpdb = Services_Test::reset();
		$this->assertFalse( function_exists( 'wp_register_ability' ), 'the stubs model WordPress before 6.9' );

		$envelope = $this->run_as_admin( $id );

		foreach ( $wpdb->log as $entry ) {
			$this->assertStringNotContainsString( 'clicutcl_touch_events', $entry[1], 'storage not ready: the conversions table is not queried' );
		}
		if ( in_array( $id, self::CONVERSION_READERS, true ) ) {
			$this->assertContains( 'storage.not_ready', array_column( $envelope['warnings'], 'code' ) );
		}
		if ( in_array( $id, array( 'get-compatibility', 'doctor' ), true ) ) {
			$unavailable = array_values( array_filter( $envelope['findings'], static fn( $f ) => 'compat.abilities_api_unavailable' === $f['code'] ) );
			$this->assertCount( 1, $unavailable );
			$this->assertSame( 'info', $unavailable[0]['severity'], 'reported, never an error' );
		}
		if ( 'get-compatibility' === $id ) {
			$this->assertFalse( $envelope['data']['abilities_api']['available'] );
		}
	}

	/**
	 * Corrupt stored values: each option and transient a service reads holds one of these.
	 *
	 * @return array<string,array{0:string,1:mixed}>
	 */
	public function corrupt_cases(): array {
		$values = array(
			'string'        => 'garbage <script>alert(1)</script>',
			'integer'       => 7,
			'nested arrays' => array( 'x' => array( 'y' => array( 'z' ) ) ),
			'list'          => array( array( 1 ), null, 'a' ),
		);
		$out    = array();
		foreach ( self::IDS as $id ) {
			foreach ( $values as $name => $value ) {
				$out[ "{$id}, {$name}" ] = array( $id, $value );
			}
		}
		return $out;
	}

	/**
	 * @dataProvider corrupt_cases
	 *
	 * @param string $id    Operation.
	 * @param mixed  $value Corrupt stored value.
	 */
	public function test_operation_survives_corrupt_stored_values( string $id, $value ): void {
		$wpdb = Services_Test::seed_site();
		foreach ( self::READ_OPTIONS as $option ) {
			$GLOBALS['clicktrail_test_options'][ $option ] = $value;
		}
		foreach ( array_keys( $GLOBALS['clicktrail_test_transients'] ) as $transient ) {
			$GLOBALS['clicktrail_test_transients'][ $transient ] = $value;
		}
		$wpdb->touch_rows = array(
			Services_Test::touch_row(
				1,
				array(
					'amount'       => 'abc',
					'currency'     => array( 'USD' ),
					'created_at'   => '0000-00-00 00:00:00',
					'touch_source' => array( 'a' ),
					'integration'  => '<script>x</script>',
					'event_name'   => array(),
				)
			),
		);

		$envelope = $this->run_as_admin( $id );

		$this->assertStringNotContainsString( '<script', (string) wp_json_encode( $envelope ) );
	}

	// ----- Large and odd integer input -----

	/**
	 * Whole numbers far outside the bounds, in the forms a surface can pass them (WP-CLI passes strings,
	 * JSON may carry a float). They are clamped, never rejected (FR-021).
	 *
	 * @return array<string,array{0:mixed,1:int}>
	 */
	public function huge_integer_cases(): array {
		return array(
			'ten-digit string'         => array( '99999999999', 100 ),
			'beyond 64-bit string'     => array( '9223372036854775808000', 100 ),
			'negative beyond 64-bit'   => array( '-9223372036854775808000', 1 ),
			'integral float 1e12'      => array( 1e12, 100 ),
			'integral float 1e300'     => array( 1e300, 100 ),
			'PHP_INT_MAX'              => array( PHP_INT_MAX, 100 ),
			'PHP_INT_MIN'              => array( PHP_INT_MIN, 1 ),
			'leading zeros, too long'  => array( '0000000000500', 100 ),
			'plus sign'                => array( '+5000', 100 ),
		);
	}

	/**
	 * @dataProvider huge_integer_cases
	 *
	 * @param mixed $value    Value sent as per_page.
	 * @param int   $expected Value used.
	 */
	public function test_huge_integers_are_clamped_not_rejected( $value, int $expected ): void {
		Services_Test::seed_site();

		$envelope = $this->run_as_admin( 'list-conversions', array( 'per_page' => $value ) );

		$this->assertSame( $expected, $envelope['data']['per_page'] );
		$this->assertSame( array( 'input.clamped' ), array_column( $envelope['warnings'], 'code' ) );
	}

	/**
	 * @return array<string,array{0:mixed,1:int}>
	 */
	public function in_range_integer_forms(): array {
		return array(
			'leading zeros'  => array( '0000000000050', 50 ),
			'spaces'         => array( ' 50 ', 50 ),
			'plus sign'      => array( '+50', 50 ),
			'integral float' => array( 50.0, 50 ),
		);
	}

	/**
	 * @dataProvider in_range_integer_forms
	 *
	 * @param mixed $value    Value sent as per_page.
	 * @param int   $expected Value used.
	 */
	public function test_in_range_integer_forms_are_accepted_without_warning( $value, int $expected ): void {
		Services_Test::seed_site();

		$envelope = $this->run_as_admin( 'list-conversions', array( 'per_page' => $value ) );

		$this->assertSame( $expected, $envelope['data']['per_page'] );
		$this->assertSame( array(), $envelope['warnings'] );
	}

	/**
	 * @return array<string,array{0:mixed}>
	 */
	public function non_integer_cases(): array {
		return array(
			'fraction'     => array( 1.5 ),
			'INF'          => array( INF ),
			'NAN'          => array( NAN ),
			'hex'          => array( '0x10' ),
			'exponent'     => array( '1e3' ),
			'decimal text' => array( '10.0' ),
			'two signs'    => array( '+-5' ),
			'empty'        => array( '' ),
			'array'        => array( array( 5 ) ),
			'boolean'      => array( true ),
		);
	}

	/**
	 * @dataProvider non_integer_cases
	 *
	 * @param mixed $value Value sent as per_page.
	 */
	public function test_non_integers_are_rejected( $value ): void {
		$wpdb                                        = Services_Test::seed_site();
		$GLOBALS['clicktrail_test_current_user_can'] = true;

		$error = Operations::run( 'list-conversions', array( 'per_page' => $value ), Access::for_current_user(), self::NOW );

		$this->assertInstanceOf( WP_Error::class, $error );
		$this->assertSame( 'clicktrail_invalid_input', $error->get_error_code() );
		$this->assertSame( 'per_page', $error->get_error_data()['field'] );
		$this->assertSame( array(), $wpdb->log );
	}

	// ----- Access through Operations::run() on every operation (SEC-001) -----

	/**
	 * @dataProvider operation_ids
	 */
	public function test_cli_with_restricted_user_is_forbidden_on_every_operation( string $id ): void {
		define( 'WP_CLI', true );
		$wpdb                                       = Services_Test::seed_site();
		$GLOBALS['clicktrail_test_current_user_id'] = 7;
		$GLOBALS['ct_services_option_reads']        = array();

		$error = Operations::run( $id, array(), Access::from_runtime(), self::NOW );

		$this->assertInstanceOf( WP_Error::class, $error );
		$this->assertSame( 'clicktrail_forbidden', $error->get_error_code() );
		$this->assertSame( array(), $wpdb->log, 'the service did not run' );
		$this->assertSame( array(), $GLOBALS['ct_services_option_reads'] );
	}

	/**
	 * @dataProvider operation_ids
	 */
	public function test_cli_cron_run_without_user_is_forbidden_on_every_operation( string $id ): void {
		define( 'WP_CLI', true );
		$wpdb                                  = Services_Test::seed_site();
		$GLOBALS['clicktrail_test_doing_cron'] = true;

		$error = Operations::run( $id, array(), Access::from_runtime(), self::NOW );

		$this->assertInstanceOf( WP_Error::class, $error );
		$this->assertSame( 'clicktrail_forbidden', $error->get_error_code() );
		$this->assertSame( array(), $wpdb->log );
	}

	/**
	 * @dataProvider operation_ids
	 */
	public function test_cli_without_user_runs_every_operation_as_operator( string $id ): void {
		define( 'WP_CLI', true );
		Services_Test::seed_site();

		$envelope = Operations::run( $id, array(), Access::from_runtime(), self::NOW );

		ServicesResultContractTest::assertValidEnvelope( $envelope );
	}

	/**
	 * @dataProvider operation_ids
	 */
	public function test_web_request_cannot_ask_for_operator_mode( string $id ): void {
		$wpdb                          = Services_Test::seed_site();
		$_GET['operator']              = '1';
		$_REQUEST['operator']          = '1';
		$_SERVER['HTTP_X_WP_CLI']      = '1';
		$_SERVER['HTTP_X_CLICKTRAIL']  = 'operator';
		$GLOBALS['clicktrail_test_doing_cron'] = false;

		foreach ( array( Access::from_runtime(), Access::for_current_user() ) as $access ) {
			$this->assertFalse( $access->is_operator() );
			$error = Operations::run( $id, array( 'operator' => true ), $access, self::NOW );
			$this->assertInstanceOf( WP_Error::class, $error );
			$this->assertSame( 'clicktrail_forbidden', $error->get_error_code() );
		}
		$this->assertSame( array(), $wpdb->log );
	}

	// ----- Multisite -----

	/**
	 * @dataProvider operation_ids
	 */
	public function test_multisite_reads_only_the_current_site( string $id ): void {
		$wpdb                                      = Services_Test::seed_site();
		$GLOBALS['clicktrail_test_is_multisite']   = true;
		$GLOBALS['clicktrail_test_site_options']   = array( 'clicutcl_server_side' => array( 'endpoint_url' => 'https://NETWORK-MARKER.example.test/' ) );

		$envelope = $this->run_as_admin( $id );

		$this->assertStringNotContainsString( 'NETWORK-MARKER', (string) wp_json_encode( $envelope ) );
		foreach ( $wpdb->log as $entry ) {
			$this->assertDoesNotMatchRegularExpression( '/\bwp_\d+_/', $entry[1], 'no other blog\'s table' );
		}
		if ( 'get-status' === $id ) {
			$this->assertTrue( $envelope['data']['site']['multisite'] );
		}
		if ( 'get-compatibility' === $id ) {
			$this->assertTrue( $envelope['data']['multisite'] );
		}
	}

	public function test_services_never_switch_blog_read_network_data_or_issue_sql(): void {
		$forbidden = '/\b(?:switch_to_blog|restore_current_blog|get_site_option|get_network_option|get_blog_option|get_sites|apply_filters|do_action|add_filter|add_action)\s*\(|\$wpdb\b|\b(?:SELECT|INSERT|UPDATE|DELETE|REPLACE|ALTER|DROP|TRUNCATE)\s+[A-Z*`(]/';
		$files     = glob( self::ROOT . '/includes/Services/*.php' );
		$this->assertNotEmpty( $files );
		foreach ( $files as $file ) {
			$source = (string) preg_replace( '#/\*.*?\*/|//[^\n]*#s', '', (string) file_get_contents( $file ) );
			$this->assertDoesNotMatchRegularExpression( $forbidden, $source, basename( $file ) );
		}
	}

	/**
	 * FR-013: tracking settings are read in their masked form. Every value a service reads from them
	 * (feature flags, capture switches, cookie and consent settings) is present in the masked form.
	 */
	public function test_tracking_settings_are_read_masked(): void {
		foreach ( glob( self::ROOT . '/includes/Services/*.php' ) as $file ) {
			$source = (string) preg_replace( '#/\*.*?\*/|//[^\n]*#s', '', (string) file_get_contents( $file ) );
			$this->assertDoesNotMatchRegularExpression( '/\b(?:Tracking_Settings|Tracking\\\\Settings)::get\s*\(/', $source, basename( $file ) );
		}
	}

	// ----- Closed input types (FR-024, SEC-004) -----

	public function test_every_input_is_an_integer_boolean_enum_date_or_key(): void {
		foreach ( Operations::all() as $id => $operation ) {
			$rules = $operation['input_rules'] ?? array();
			foreach ( $operation['input_schema']['properties'] as $field => $property ) {
				$type = $property['type'] ?? '';
				$this->assertContains( $type, array( 'integer', 'boolean', 'string' ), "{$id}.{$field}" );
				if ( 'string' !== $type ) {
					continue;
				}
				$format = $rules[ $field ]['format'] ?? '';
				$this->assertTrue(
					isset( $property['enum'] ) || in_array( $format, array( 'date', 'key' ), true ),
					"{$id}.{$field} is free text: give it an enum or a date/key rule"
				);
				$this->assertDoesNotMatchRegularExpression( '/sql|query|callback|callable|table|column|option|file|path|search/i', (string) $field, "{$id}.{$field}" );
			}
		}
	}

	public function test_key_input_rejects_path_and_sql_characters(): void {
		$wpdb                                        = Services_Test::seed_site();
		$GLOBALS['clicktrail_test_current_user_can'] = true;

		foreach ( array( '../../wp-config', "woo' OR 1=1 --", 'woo%', 'woo_*', "woo\0" ) as $value ) {
			$error = Operations::run( 'list-conversions', array( 'integration' => $value ), Access::for_current_user(), self::NOW );
			$this->assertInstanceOf( WP_Error::class, $error, $value );
			$this->assertSame( 'integration', $error->get_error_data()['field'] );
		}
		$this->assertSame( array(), $wpdb->log );
	}

	// ----- Malicious and large form data -----

	public function test_thousands_of_hostile_forms_stay_bounded_and_redacted(): void {
		Services_Test::seed_site();
		$forms = array(
			1 => array(
				'id'     => 1,
				'title'  => 'ok',
				'fields' => 'not a list',
			),
			2 => array(
				'id'     => 2,
				'title'  => str_repeat( "\u{202E}A", 5000 ),
				'fields' => array( 'not an object', null, 5 ),
			),
		);
		for ( $i = 10; $i < 2010; $i++ ) {
			$forms[ $i ] = array(
				'id'     => $i,
				'title'  => "Form {$i} for jane@example.test call +1 555 010 9999",
				'fields' => array(),
			);
		}
		Services_Test::declare_gravity( $forms );

		$inspect = $this->run_as_admin( 'inspect-form', array( 'limit' => 100000 ) );
		$doctor  = $this->run_as_admin( 'doctor' );

		$this->assertTrue( $inspect['truncated'] );
		$this->assertLessThanOrEqual( 21, count( $inspect['findings'] ), '20 form findings plus forms.more_findings' );
		$this->assertContains( 'forms.more_findings', array_column( $inspect['findings'], 'code' ) );
		$forms_out = 0;
		foreach ( $inspect['data']['builders'] as $builder ) {
			$forms_out += count( $builder['forms'] );
			foreach ( $builder['forms'] as $form ) {
				$this->assertLessThanOrEqual( 128, mb_strlen( $form['title'] ) );
			}
		}
		$this->assertLessThanOrEqual( 100, $forms_out );
		$this->assertCount( 100, $doctor['findings'] );
		$this->assertTrue( $doctor['truncated'] );
		foreach ( array( $inspect, $doctor ) as $envelope ) {
			$json = (string) wp_json_encode( $envelope, JSON_UNESCAPED_UNICODE );
			$this->assertStringNotContainsString( 'jane@example.test', $json );
			$this->assertStringNotContainsString( '555 010 9999', $json );
			$this->assertStringNotContainsString( "\u{202E}", $json );
		}
	}

	// ----- Documentation (FR-038) -----

	public function test_data_classification_table_covers_every_operation(): void {
		$doc   = (string) file_get_contents( self::ROOT . '/docs/reference/APPLICATION-SERVICES.md' );
		$start = strpos( $doc, '| Operation | Class | Why |' );
		$this->assertNotFalse( $start, 'the data-classification table exists' );

		$classes = array();
		foreach ( array_slice( explode( "\n", substr( $doc, (int) $start ) ), 2 ) as $line ) {
			if ( 0 !== strpos( $line, '|' ) ) {
				break;
			}
			$cells                                 = array_map( 'trim', explode( '|', trim( $line, '| ' ) ) );
			$classes[ trim( $cells[0], '`' ) ] = $cells[1];
		}

		$this->assertSame( array_keys( Operations::all() ), array_keys( $classes ), 'one row per catalog operation, in catalog order' );
		foreach ( $classes as $id => $class ) {
			$expected = in_array( $id, array( 'list-conversions', 'get-attribution-summary' ), true ) ? 'personal-adjacent' : 'operational';
			$this->assertSame( $expected, $class, $id );
		}
		$this->assertStringContainsString( 'leaves the site for the agent host and its model provider', $doc );
		$this->assertStringContainsString( '`include_order_id` should not be used with third-party agents', $doc );
	}
}
