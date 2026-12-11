<?php
/**
 * The Playground compatibility lab's fixture mu-plugin (spec 047): seed data that does not need a
 * database, the deployment guard, the option names it writes, and the links between the scenario
 * files and the plugin code (finding and warning codes, the schema pin).
 *
 * The fixture lives under tools/ and runs only inside WordPress Playground; this test loads it, which
 * defines constants and functions only.
 *
 * @package ClickTrail
 */

declare(strict_types=1);

use CLICUTCL\Admin\Conversions_Query;
use CLICUTCL\Database\Installer;
use CLICUTCL\Database\Touch_Events_Store;
use CLICUTCL\Integrations\Form_Integration_Manager;
use CLICUTCL\Modules\Consent_Mode\Consent_Mode_Settings;
use CLICUTCL\Server_Side\Settings as Server_Side_Settings;
use CLICUTCL\Settings\Attribution_Settings;
use PHPUnit\Framework\TestCase;

/**
 * Class PlaygroundLabFixturesTest
 *
 * Runs in separate processes: it loads the real settings classes, which other test files replace with
 * doubles of the same name.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class PlaygroundLabFixturesTest extends TestCase {

	private const FIXTURE_FILE = 'tools/qa/playground/mu/ct-lab-fixtures.php';

	/**
	 * The expression tools/qa/playground/lab.js uses to read the fixture list (FIXTURES_LINE).
	 */
	private const FIXTURES_LINE = '/const\s+CT_LAB_FIXTURES\s*=\s*array\(([^)]*)\);/';

	/**
	 * Load the plugin classes the fixture names and the fixture itself.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/database/class-installer.php';
		require_once dirname( __DIR__, 2 ) . '/includes/database/class-touch-events-store.php';
		require_once dirname( __DIR__, 2 ) . '/includes/admin/class-conversions-query.php';
		require_once dirname( __DIR__, 2 ) . '/includes/integrations/class-form-integration-manager.php';
		require_once dirname( __DIR__, 2 ) . '/includes/server-side/class-settings.php';
		require_once dirname( __DIR__, 2 ) . '/includes/Core/Storage/class-setting.php';
		require_once dirname( __DIR__, 2 ) . '/includes/Modules/consent-mode/class-consent-mode-settings.php';
		require_once dirname( __DIR__, 2 ) . '/includes/settings/class-attribution-settings.php';
		require_once dirname( __DIR__, 2 ) . '/tools/qa/playground/mu/ct-lab-fixtures.php';
	}

	/**
	 * Repository root.
	 *
	 * @return string
	 */
	private static function root(): string {
		return dirname( __DIR__, 2 );
	}

	/**
	 * Fixture source text.
	 *
	 * @return string
	 */
	private static function source(): string {
		return (string) file_get_contents( self::root() . '/' . self::FIXTURE_FILE );
	}

	/**
	 * Scenario files, keyed by file id.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private static function scenarios(): array {
		$out = array();
		foreach ( glob( self::root() . '/tools/qa/playground/scenarios/*.json' ) as $file ) {
			$out[ basename( $file, '.json' ) ] = json_decode( (string) file_get_contents( $file ), true, 512, JSON_THROW_ON_ERROR );
		}
		return $out;
	}

	/**
	 * Every scalar of a nested value.
	 *
	 * @param mixed $value Value.
	 * @return array<int,mixed>
	 */
	private static function scalars( $value ): array {
		if ( ! is_array( $value ) ) {
			return array( $value );
		}
		$out = array();
		foreach ( $value as $key => $item ) {
			$out[] = $key;
			foreach ( self::scalars( $item ) as $scalar ) {
				$out[] = $scalar;
			}
		}
		return $out;
	}

	public function test_scenario_files_are_committed(): void {
		$this->assertCount( 10, self::scenarios() );
	}

	public function test_run_is_inert_without_the_lab_constant(): void {
		$this->assertFalse( defined( 'CT_LAB' ), 'CT_LAB must never be defined in the unit process' );
		$options_before = $GLOBALS['clicktrail_test_options'] ?? null;

		ob_start();
		ct_lab_run();
		$output = ob_get_clean();

		$this->assertSame( '', $output );
		$this->assertFileDoesNotExist( CT_LAB_DIR . '/out/result.json' );
		$this->assertSame( $options_before, $GLOBALS['clicktrail_test_options'] ?? null );
	}

	public function test_fixture_list_constant_matches_what_the_gate_reads(): void {
		$this->assertSame( 1, preg_match( self::FIXTURES_LINE, self::source(), $match ) );
		$names = array_map(
			static function ( string $name ): string {
				return trim( trim( $name ), "'" );
			},
			array_filter( array_map( 'trim', explode( ',', $match[1] ) ) )
		);
		$this->assertSame( CT_LAB_FIXTURES, array_values( $names ) );
		$this->assertSame( array( 'empty', 'baseline', 'delivery-no-endpoint', 'delivery-marker-endpoint', 'consent-mode-on', 'schema6-write-path' ), CT_LAB_FIXTURES );
		$this->assertSame( array( 'administrator', 'anonymous' ), CT_LAB_ACTORS );
	}

	public function test_lab_js_uses_the_same_fixture_expression(): void {
		$lab = (string) file_get_contents( self::root() . '/tools/qa/playground/lab.js' );
		$this->assertStringContainsString( 'const FIXTURES_LINE = ' . self::FIXTURES_LINE . ';', $lab );
	}

	public function test_fixture_events_are_deterministic_bounded_and_keyed(): void {
		foreach ( CT_LAB_FIXTURES as $fixture ) {
			$events = ct_lab_fixture_events( $fixture );
			$this->assertSame( $events, ct_lab_fixture_events( $fixture ), $fixture );
			$this->assertLessThanOrEqual( 10, count( $events ), $fixture );

			$keys = array();
			foreach ( $events as $index => $entry ) {
				$event = $entry['event'];
				$this->assertLessThan( CT_LAB_NOW, $event['timestamp'], "{$fixture} #{$index}" );
				$this->assertArrayHasKey( $entry['intake'], Touch_Events_Store::INTAKES, "{$fixture} #{$index}" );
				$key = $event['event_name'] . '|' . $event['event_id'];
				if ( null !== $entry['replay_of'] ) {
					$replayed = $events[ $entry['replay_of'] ]['event'];
					$this->assertSame( $replayed['event_name'] . '|' . $replayed['event_id'], $key, "{$fixture} #{$index} replays another key" );
					continue;
				}
				$this->assertArrayNotHasKey( $key, $keys, "{$fixture} #{$index} repeats an event key without declaring a replay" );
				$keys[ $key ] = true;
			}
		}
		$this->assertCount( 8, ct_lab_fixture_events( 'baseline' ) );
		$this->assertSame( ct_lab_fixture_events( 'baseline' ), ct_lab_fixture_events( 'schema6-write-path' ) );
		$this->assertSame( array(), ct_lab_fixture_events( 'empty' ) );
	}

	public function test_baseline_rows_as_the_store_builds_them(): void {
		$expected = array(
			// intake, integration, days ago, status (null: the write is skipped).
			array( 'server', 'woocommerce', 1, Conversions_Query::STATUS_ATTRIBUTED ),
			array( 'server', 'contact-form-7', 2, Conversions_Query::STATUS_ATTRIBUTED ),
			array( 'server', 'contact-form-7', 3, Conversions_Query::STATUS_UNATTRIBUTED ),
			array( 'webhook', 'calendly', 4, Conversions_Query::STATUS_PARTIAL ),
			array( 'browser', null, 5, Conversions_Query::STATUS_ATTRIBUTED ),
			array( 'server', null, 6, Conversions_Query::STATUS_ATTRIBUTED ),
			array( 'server', 'woocommerce', 1, Conversions_Query::STATUS_ATTRIBUTED ),
			null,
		);

		$events = ct_lab_fixture_events( 'baseline' );
		$this->assertCount( count( $expected ), $events );
		$trusted = 0;
		foreach ( $events as $index => $entry ) {
			$row = Touch_Events_Store::build_row( $entry['event'], $entry['consent'], 1, $entry['intake'], $entry['integration'] );
			if ( null === $expected[ $index ] ) {
				$this->assertNull( $row, "#{$index} is the consent-denied entry" );
				$this->assertFalse( $entry['consent'] );
				continue;
			}
			list( $intake, $integration, $days, $status ) = $expected[ $index ];
			$this->assertIsArray( $row, "#{$index}" );
			$this->assertSame( $intake, $row['intake'], "#{$index} intake" );
			$this->assertSame( $integration, $row['integration'], "#{$index} integration" );
			$this->assertSame( gmdate( 'Y-m-d H:i:s', CT_LAB_NOW - $days * 86400 ), $row['created_at'], "#{$index} created_at" );
			$this->assertSame( $status, Conversions_Query::status_for( $row ), "#{$index} status" );
			$this->assertNotNull( $row['event_key'], "#{$index} needs an event key for the replay" );
			if ( null === $entry['replay_of'] && in_array( $row['intake'], Conversions_Query::TRUSTED_INTAKES, true ) && isset( Conversions_Query::CONVERSION_EVENTS[ $row['event_name'] ] ) ) {
				++$trusted;
			}
		}
		$this->assertSame( 5, $trusted, 'the conversions query sees 5 rows: the browser row and the replay are not counted' );

		$first = Touch_Events_Store::build_row( $events[0]['event'], true, 1, 'server', 'woocommerce' );
		$this->assertSame( 'ct-lab-marker-session', $first['session_id'] );
		$this->assertSame( 'ct-lab-marker-hashed-email', $first['visitor_id'] );
		$this->assertSame( 49.99, $first['amount'] );
		$this->assertSame( 'EUR', $first['currency'] );
		$replay = Touch_Events_Store::build_row( $events[6]['event'], true, 1, 'server', 'woocommerce' );
		$this->assertSame( $first['event_key'], $replay['event_key'] );
		$this->assertSame( 999.0, $replay['amount'] );

		$campaign = $events[5]['event']['attribution']['lt_campaign'];
		$this->assertStringStartsWith( '=HYPERLINK(', $campaign );
		$this->assertStringContainsString( '<script>', $campaign );
	}

	public function test_baseline_integration_keys_are_stored_keys(): void {
		$allowed = array_merge( array( '', 'woocommerce', 'calendly' ), array_values( Form_Integration_Manager::PLATFORM_KEYS ) );
		foreach ( ct_lab_fixture_events( 'baseline' ) as $index => $entry ) {
			$this->assertContains( $entry['integration'], $allowed, "#{$index}" );
		}
		$this->assertNotContains( 'cf7', array_column( ct_lab_fixture_events( 'baseline' ), 'integration' ), 'cf7 is the detector key, not the stored key' );
	}

	public function test_marker_hygiene(): void {
		$values = array();
		foreach ( CT_LAB_FIXTURES as $fixture ) {
			foreach ( self::scalars( array( ct_lab_fixture_events( $fixture ), ct_lab_fixture_options( $fixture ) ) ) as $scalar ) {
				$values[] = (string) $scalar;
			}
		}
		$this->assertNotEmpty( $values );
		foreach ( $values as $value ) {
			$this->assertDoesNotMatchRegularExpression( '/[^\s@"]+@[^\s@"]+\.[a-z]{2,}/i', $value, 'no e-mail address' );
			$this->assertDoesNotMatchRegularExpression( '/[A-Fa-f0-9]{24,}|[A-Za-z0-9+\/=]{24,}/', $value, 'no token-like value' );
			if ( 1 === preg_match( '#^https?://#', $value ) ) {
				$host = (string) parse_url( $value, PHP_URL_HOST );
				$this->assertStringEndsWith( '.invalid', $host, $value );
			}
		}
		$this->assertContains( CT_LAB_MARKER_ENDPOINT, $values );
		$this->assertStringContainsString( 'ct-lab-marker-path', CT_LAB_MARKER_ENDPOINT );
		$this->assertStringContainsString( 'ct-lab-marker-secret', CT_LAB_MARKER_ENDPOINT );
	}

	public function test_fixture_options_use_owned_option_names(): void {
		$owned = array(
			Server_Side_Settings::OPTION_SITE,
			Consent_Mode_Settings::OPTION,
			Attribution_Settings::OPTION_NAME,
		);
		foreach ( CT_LAB_FIXTURES as $fixture ) {
			$names = array_keys( ct_lab_fixture_options( $fixture ) );
			if ( 'schema6-write-path' === $fixture ) {
				$this->assertSame( array( Installer::DB_VERSION_OPTION, 'clicutcl_touch_events_provenance_ready' ), $names );
				$this->assertContains( Installer::DB_VERSION_OPTION, Installer::UNINSTALL_OPTION_NAMES );
				if ( method_exists( Installer::class, 'touch_events_provenance_ready' ) ) {
					$this->assertContains( 'clicutcl_touch_events_provenance_ready', Installer::UNINSTALL_OPTION_NAMES, '045 lists its marker for uninstall' );
				}
				continue;
			}
			foreach ( $names as $name ) {
				$this->assertContains( $name, $owned, "{$fixture}: {$name}" );
				$this->assertContains( $name, Installer::UNINSTALL_OPTION_NAMES, "{$fixture}: {$name}" );
			}
		}
		$this->assertSame( array(), ct_lab_fixture_options( 'empty' ) );
		$this->assertSame( array(), ct_lab_fixture_options( 'baseline' ) );

		$delivery = ct_lab_fixture_options( 'delivery-no-endpoint' )[ Server_Side_Settings::OPTION_SITE ];
		$this->assertSame( 1, $delivery['enabled'] );
		$this->assertSame( '', $delivery['endpoint_url'] );
		$consent = ct_lab_fixture_options( 'consent-mode-on' )[ Consent_Mode_Settings::OPTION ];
		$this->assertTrue( $consent['enabled'] );
		$this->assertSame( 'auto', $consent['cmp_source'] );
		$this->assertArrayHasKey( $consent['mode'], Consent_Mode_Settings::ALLOWED_MODES );
	}

	public function test_storage_ready_needs_both_markers_true(): void {
		$this->assertTrue( ct_lab_storage_ready( array( 'touch_events_ready' => true, 'storage_ready' => true ) ) );
		$this->assertFalse( ct_lab_storage_ready( array( 'touch_events_ready' => null, 'storage_ready' => true ) ) );
		$this->assertFalse( ct_lab_storage_ready( array( 'touch_events_ready' => false, 'storage_ready' => true ) ) );
		$this->assertFalse( ct_lab_storage_ready( array( 'touch_events_ready' => true, 'storage_ready' => false ) ) );
		$this->assertFalse( ct_lab_storage_ready( array() ) );
	}

	public function test_fixture_availability_follows_045(): void {
		$this->assertSame( method_exists( Installer::class, 'touch_events_provenance_ready' ), ct_lab_fixture_available( 'schema6-write-path' ) );
		foreach ( array_diff( CT_LAB_FIXTURES, array( 'schema6-write-path' ) ) as $fixture ) {
			$this->assertTrue( ct_lab_fixture_available( $fixture ), $fixture );
		}
		$this->assertFalse( ct_lab_fixture_available( 'no-such-fixture' ) );
	}

	public function test_case_validation_keeps_five_keys_and_rejects_unknown_values(): void {
		$valid = array(
			'id'        => 'status.wp-latest.empty',
			'operation' => 'get-status',
			'input'     => array(),
			'fixture'   => 'empty',
			'actor'     => 'administrator',
			'php'       => '<?php phpinfo();',
		);
		$case  = ct_lab_validate_case( $valid );
		$this->assertSame( array( 'id', 'operation', 'input', 'fixture', 'actor' ), array_keys( $case['case'] ) );

		$this->assertSame( array( 'error' => 'scenario_invalid' ), ct_lab_validate_case( null ) );
		$this->assertSame( array( 'error' => 'scenario_invalid' ), ct_lab_validate_case( array( 'id' => '../etc' ) + $valid ) );
		$this->assertSame( array( 'error' => 'scenario_invalid' ), ct_lab_validate_case( array( 'operation' => 'get status;' ) + $valid ) );
		$this->assertSame( array( 'error' => 'scenario_invalid' ), ct_lab_validate_case( array( 'input' => 'x' ) + $valid ) );
		$this->assertSame( array( 'error' => 'fixture_unknown' ), ct_lab_validate_case( array( 'fixture' => 'sql' ) + $valid ) );
		$this->assertSame( array( 'error' => 'actor_unknown' ), ct_lab_validate_case( array( 'actor' => 'editor' ) + $valid ) );
	}

	public function test_status_cases_pin_the_installer_schema_version(): void {
		$pins = 0;
		foreach ( self::scenarios()['status']['cases'] as $case ) {
			foreach ( $case['expect']['data'] ?? array() as $assertion ) {
				if ( 'db.version' === $assertion['path'] && array_key_exists( 'equals', $assertion ) ) {
					$this->assertSame( Installer::DB_VERSION, $assertion['equals'], $case['id'] );
					++$pins;
				}
			}
		}
		$this->assertSame( 2, $pins );
	}

	public function test_scenario_codes_are_literals_of_the_services(): void {
		$source = '';
		foreach ( glob( self::root() . '/includes/Services/*.php' ) as $file ) {
			$source .= (string) file_get_contents( $file );
		}
		$this->assertNotSame( '', $source, 'includes/Services/ (spec 040) is missing' );

		$codes = array();
		foreach ( self::scenarios() as $scenario ) {
			foreach ( $scenario['cases'] as $case ) {
				$expect = $case['expect'];
				foreach ( array( 'findings', 'warnings' ) as $kind ) {
					$codes = array_merge(
						$codes,
						$expect[ $kind ]['present'] ?? array(),
						$expect[ $kind ]['absent'] ?? array(),
						array_keys( $expect[ $kind ]['count'] ?? array() )
					);
				}
			}
		}
		$codes = array_unique( $codes );
		$this->assertNotEmpty( $codes );
		foreach ( $codes as $code ) {
			$this->assertStringContainsString( "'{$code}'", $source, "{$code} is not a code of includes/Services/" );
		}
	}

	public function test_result_file_follows_contract_1(): void {
		$GLOBALS['clicktrail_test_wp_version'] = '6.5.15';
		$seed                                  = array(
			'fixture'             => 'empty',
			'db_version'          => 6,
			'db_expected_version' => 6,
		);
		$envelope                              = array( 'schema' => 'clicktrail/status.v1' );

		$ok = ct_lab_output( 'status.wp-minimum.empty', null, $seed, null, $envelope );
		$this->assertSame( array( 'contract', 'case', 'lab', 'error', 'result' ), array_keys( $ok ) );
		$this->assertSame( 1, $ok['contract'] );
		$this->assertSame( 'status.wp-minimum.empty', $ok['case'] );
		$this->assertSame( array( 'wp', 'php', 'plugin', 'db_engine', 'wpdb_class', 'abilities_api', 'now', 'error', 'seed' ), array_keys( $ok['lab'] ) );
		$this->assertSame( '6.5.15', $ok['lab']['wp'] );
		$this->assertSame( PHP_VERSION, $ok['lab']['php'] );
		$this->assertSame( '2027-01-01T00:00:00Z', $ok['lab']['now'], 'the fixed instant, not the wall clock' );
		$this->assertSame( function_exists( 'wp_register_ability' ), $ok['lab']['abilities_api'] );
		$this->assertNull( $ok['lab']['error'] );
		$this->assertSame( $seed, $ok['lab']['seed'] );
		$this->assertNull( $ok['error'] );
		$this->assertSame( $envelope, $ok['result'] );

		$denied = ct_lab_output( 'status.wp-latest.anonymous', null, $seed, array( 'code' => 'clicktrail_forbidden', 'status' => 403 ), null );
		$this->assertSame( array( 'code' => 'clicktrail_forbidden', 'status' => 403 ), $denied['error'] );
		$this->assertNull( $denied['result'] );

		// A lab error drops any operation output; the seed report stays for storage_not_ready.
		$not_ready = ct_lab_output( 'status.wp-latest.empty', 'storage_not_ready', $seed, array( 'code' => 'x' ), $envelope );
		$this->assertSame( 'storage_not_ready', $not_ready['lab']['error'] );
		$this->assertSame( $seed, $not_ready['lab']['seed'] );
		$this->assertNull( $not_ready['error'] );
		$this->assertNull( $not_ready['result'] );

		// Raised before seeding: no seed report, and no case id when the scenario itself was invalid.
		$invalid = ct_lab_output( null, 'scenario_invalid', null, null, null );
		$this->assertNull( $invalid['case'] );
		$this->assertArrayNotHasKey( 'seed', $invalid['lab'] );
		$this->assertSame( $invalid, ct_lab_output( null, 'scenario_invalid', null, null, null ), 'deterministic' );
	}

	public function test_integration_item_indexes_in_scenarios_follow_the_service_candidate_order(): void {
		require_once dirname( __DIR__, 2 ) . '/includes/admin/class-setup-detector.php';
		require_once dirname( __DIR__, 2 ) . '/includes/Services/class-integrations-service.php';

		// Integrations_Service::candidates(): mapped form detectors in Setup_Detector order, then WooCommerce.
		$keys = array();
		foreach ( \CLICUTCL\Admin\Setup_Detector::detect_forms() as $form ) {
			$platform = \CLICUTCL\Services\Integrations_Service::DETECTOR_PLATFORMS[ (string) $form['key'] ] ?? '';
			if ( '' !== $platform ) {
				$keys[] = $platform;
			}
		}
		$keys[] = 'woocommerce';

		$checked = 0;
		foreach ( self::scenarios()['integrations']['cases'] as $case ) {
			foreach ( $case['expect']['data'] ?? array() as $assertion ) {
				if ( 1 !== preg_match( '/^items\.(\d+)\.(key|state)$/', $assertion['path'], $match ) ) {
					continue;
				}
				if ( 'key' === $match[2] ) {
					$this->assertSame( $keys[ (int) $match[1] ] ?? null, $assertion['equals'], "{$case['id']}: {$assertion['path']}" );
				} else {
					$this->assertContains( $assertion['equals'], \CLICUTCL\Services\Integrations_Service::STATES, "{$case['id']}: {$assertion['path']}" );
				}
				++$checked;
			}
		}
		$this->assertSame( 8, $checked, 'woocommerce and forms-cf7, empty and baseline: key and state each' );
	}

	public function test_fixture_source_has_no_sql_eval_hook_or_suppression(): void {
		$source = self::source();
		// The suppression tag is split so that this list is not itself counted by the quality ratchet.
		foreach ( array( '$wpdb->query', '->insert(', '->update(', '->delete(', '->replace(', 'eval(', 'add_action(', 'add_filter(', 'register_rest_route(', 'add_shortcode(', 'add_menu_page(', 'Dispatcher::', 'phpcs:', '@phpstan' . '-ignore', 'Access::operator(' ) as $token ) {
			$this->assertStringNotContainsString( $token, $source, $token );
		}
		$this->assertSame( 1, substr_count( $source, 'file_put_contents(' ), 'one file write' );
		$this->assertStringContainsString( 'Lab only. Never deploy.', $source );
		$this->assertStringContainsString( 'Access::from_runtime()', $source );
		$this->assertStringContainsString( 'Operations::run(', $source );
	}
}
