<?php
/**
 * Spec 045: the interaction_type / conversion_origin columns, their marker and the schema-7 upgrade.
 *
 * Row building, the write and read gates, the Conversions_Query select lists, the personal-data
 * export and the WooCommerce `created_via` key run in this process against recording doubles.
 * The installer cases run in a child PHP process (tests/helpers/installer-schema-probe.php), because
 * create_tables() requires ABSPATH . 'wp-admin/includes/upgrade.php' and the unit bootstrap's ABSPATH
 * is the tests directory. The Dispatcher cases load the real Dispatcher through the plugin autoloader
 * (tests/helpers/services-doubles.php), each in its own process. The real dbDelta() upgrade and the
 * ON DUPLICATE KEY replacement on a real server are covered by tools/qa/touch-events-db.test.php.
 *
 * @package ClickTrail
 */

declare(strict_types=1);

require_once dirname( __DIR__ ) . '/helpers/interaction-provenance-doubles.php';
require_once dirname( __DIR__, 2 ) . '/includes/database/class-installer.php';
require_once dirname( __DIR__, 2 ) . '/includes/database/class-touch-events-store.php';
require_once dirname( __DIR__, 2 ) . '/includes/admin/class-conversions-query.php';
require_once dirname( __DIR__, 2 ) . '/includes/privacy/class-privacy-handler.php';
require_once dirname( __DIR__, 2 ) . '/includes/integrations/class-woocommerce.php';

if ( ! function_exists( 'esc_sql' ) ) {
	function esc_sql( $value ) {
		return $value;
	}
}

use CLICUTCL\Admin\Conversions_Query;
use CLICUTCL\Database\Installer;
use CLICUTCL\Database\Touch_Events_Store;
use CLICUTCL\Privacy\Privacy_Handler;
use CLICUTCL\Tracking\Interaction_Classifier;
use PHPUnit\Framework\TestCase;

/**
 * Class TouchEventsProvenanceColumnsTest
 */
final class TouchEventsProvenanceColumnsTest extends TestCase {

	private const ROOT = __DIR__ . '/../..';

	/**
	 * The Conversions_Query select list without the schema-7 columns (table name quoted by %i).
	 */
	private const BASE_SELECT = 'SELECT id, event_name, intake, integration, ft_source, ft_medium, ft_campaign, touch_source, touch_medium, touch_campaign, landing_path, order_id, amount, currency, created_at FROM `wp_clicutcl_touch_events` ';

	/**
	 * The personal-data export select list without the schema-7 columns (table name quoted by %i).
	 */
	private const BASE_EXPORT_SELECT = 'SELECT id, event_name, funnel_stage, source_channel, touch_source, touch_medium, touch_campaign, ft_source, ft_medium, ft_campaign, landing_path, integration, order_id, amount, currency, created_at FROM `wp_clicutcl_touch_events` WHERE';

	private const UNKNOWN = array(
		'interaction_type'             => 'unknown',
		'interaction_provenance'       => 'unknown',
		'conversion_origin'            => 'unknown',
		'conversion_origin_provenance' => 'unknown',
	);

	/** @var string|null */
	private static $probe_dir = null;

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'], $_SERVER['HTTP_USER_AGENT'], $GLOBALS['clicktrail_test_filters'] );
		foreach ( array( 'clicutcl_db_version', 'clicutcl_touch_events_table_ready', 'clicutcl_touch_events_provenance_ready' ) as $option ) {
			unset( $GLOBALS['clicktrail_test_options'][ $option ] );
		}
	}

	public static function tearDownAfterClass(): void {
		if ( null !== self::$probe_dir ) {
			$file = self::$probe_dir . '/wp-admin/includes/upgrade.php';
			if ( is_file( $file ) ) {
				unlink( $file );
			}
			foreach ( array( '/wp-admin/includes', '/wp-admin', '' ) as $dir ) {
				if ( is_dir( self::$probe_dir . $dir ) ) {
					rmdir( self::$probe_dir . $dir );
				}
			}
			self::$probe_dir = null;
		}
	}

	/**
	 * Event::to_array()-shaped payload.
	 *
	 * @param array $overrides Keys to override.
	 * @return array
	 */
	private function event( array $overrides = array() ): array {
		return array_merge(
			array(
				'event_name'  => 'form_submission',
				'event_id'    => 'form_submission_1',
				'timestamp'   => 1_700_000_000,
				'source'      => 'server',
				'form'        => array(),
				'commerce'    => array(),
				'attribution' => array(),
				'identity'    => array(),
				'meta'        => array(),
			),
			$overrides
		);
	}

	/**
	 * The four classification keys of a row.
	 *
	 * @param array<string,mixed> $row Built row.
	 * @return array<string,mixed>
	 */
	private function four( array $row ): array {
		return array_intersect_key( $row, array_flip( Interaction_Classifier::COLUMNS ) );
	}

	/**
	 * Expected classification.
	 *
	 * @param string $type       Interaction type.
	 * @param string $type_prov  Its provenance.
	 * @param string $origin     Conversion origin.
	 * @param string $origin_prv Its provenance.
	 * @return array<string,string>
	 */
	private function expect( string $type, string $type_prov, string $origin, string $origin_prv ): array {
		return array(
			'interaction_type'             => $type,
			'interaction_provenance'       => $type_prov,
			'conversion_origin'            => $origin,
			'conversion_origin_provenance' => $origin_prv,
		);
	}

	/**
	 * Install the recording $wpdb and the schema options.
	 *
	 * @param int      $version Stored schema version.
	 * @param int|null $marker  Provenance marker, null = never written.
	 * @return Interaction_Provenance_Wpdb
	 */
	private function site( int $version, ?int $marker ): Interaction_Provenance_Wpdb {
		$GLOBALS['clicktrail_test_options']['clicutcl_db_version']               = $version;
		$GLOBALS['clicktrail_test_options']['clicutcl_touch_events_table_ready'] = 1;
		unset( $GLOBALS['clicktrail_test_options']['clicutcl_touch_events_provenance_ready'] );
		if ( null !== $marker ) {
			$GLOBALS['clicktrail_test_options']['clicutcl_touch_events_provenance_ready'] = $marker;
		}
		$GLOBALS['wpdb'] = new Interaction_Provenance_Wpdb();
		return $GLOBALS['wpdb'];
	}

	// ----- Row building (US2 scenarios 1, 2, 6; FR-019, FR-020) -----

	public function test_build_row_with_five_arguments_returns_the_four_keys_all_unknown_without_a_signal(): void {
		$GLOBALS['clicktrail_test_options']['clicutcl_touch_events_provenance_ready'] = 0;
		$row = Touch_Events_Store::build_row( $this->event( array( 'event_name' => 'page_view' ) ), true, 1, 'unknown', '' );

		$this->assertSame( self::UNKNOWN, $this->four( $row ), 'build_row() is pure: the marker does not remove the keys.' );
	}

	public function test_build_row_defaults_to_unknown_with_three_arguments(): void {
		$row = Touch_Events_Store::build_row( $this->event(), true, 1 );

		$this->assertSame( self::UNKNOWN, $this->four( $row ) );
	}

	/**
	 * @return array<string,array{array,string,string,array,array<string,string>}>
	 */
	public static function rowProvider(): array {
		$e = array(
			'event_name' => 'form_submission',
			'event_id'   => 'x_1',
			'meta'       => array(),
		);
		return array(
			'lifecycle'                                 => array( array_merge( $e, array( 'event_name' => 'qualified_lead' ) ), 'lifecycle', '', array(), array( 'api_client', 'verified', 'rest_api', 'verified' ) ),
			'server gravityforms form hook'             => array( array_merge( $e, array( 'form' => array( 'platform' => 'gravityforms' ) ) ), 'server', '', array(), array( 'unknown', 'unknown', 'web_form', 'verified' ) ),
			'server woo purchase with created_via'      => array( array_merge( $e, array( 'event_name' => 'purchase', 'meta' => array( 'platform' => 'woocommerce', 'created_via' => 'store-api' ) ) ), 'server', '', array(), array( 'unknown', 'unknown', 'checkout', 'verified' ) ),
			'server woo purchase without created_via'   => array( array_merge( $e, array( 'event_name' => 'purchase', 'meta' => array( 'platform' => 'woocommerce' ) ) ), 'server', '', array(), array( 'unknown', 'unknown', 'checkout', 'observed' ) ),
			'server edd purchase'                       => array( array_merge( $e, array( 'event_name' => 'purchase', 'meta' => array( 'platform' => 'edd' ) ) ), 'server', '', array(), array( 'unknown', 'unknown', 'checkout', 'observed' ) ),
			'browser declared values'                   => array( array_merge( $e, array( 'event_name' => 'lead', 'meta' => array( 'interaction_type' => 'human_browser', 'conversion_origin' => 'commerce_protocol' ) ) ), 'browser', '', array(), array( 'human_browser', 'declared', 'commerce_protocol', 'declared' ) ),
			'browser listed automation user agent'      => array( array_merge( $e, array( 'event_name' => 'lead', 'meta' => array( 'interaction_type' => 'human_browser' ) ) ), 'browser', '', array( 'listed_automation_ua' => true ), array( 'browser_agent', 'observed', 'unknown', 'unknown' ) ),
			'browser payload platform is not a server hook' => array( array_merge( $e, array( 'form' => array( 'platform' => 'gravityforms' ) ) ), 'browser', '', array(), array( 'unknown', 'unknown', 'unknown', 'unknown' ) ),
			'webhook calendly from the caller'          => array( array_merge( $e, array( 'event_name' => 'book_appointment' ) ), 'webhook', 'calendly', array(), array( 'unknown', 'unknown', 'booking_system', 'verified' ) ),
			'unlisted intake is clamped to unknown'     => array( $e, 'lifecycle-ish', '', array( 'listed_automation_ua' => true ), array( 'unknown', 'unknown', 'unknown', 'unknown' ) ),
			'out-of-enum declared values'               => array( array_merge( $e, array( 'event_name' => 'lead', 'meta' => array( 'interaction_type' => 'robot', 'conversion_origin' => 'crawler' ) ) ), 'browser', '', array(), array( 'unknown', 'unknown', 'unknown', 'unknown' ) ),
		);
	}

	/**
	 * @dataProvider rowProvider
	 *
	 * @param array  $event       Event payload.
	 * @param string $intake      Intake.
	 * @param string $integration Caller integration.
	 * @param array  $signals     Request signals.
	 * @param array  $expected    Expected four values, in column order.
	 */
	public function test_build_row_classifies( array $event, string $intake, string $integration, array $signals, array $expected ): void {
		$row = Touch_Events_Store::build_row( $event, true, 1, $intake, $integration, $signals );

		$this->assertSame( array_combine( Interaction_Classifier::COLUMNS, $expected ), $this->four( $row ) );
	}

	public function test_classification_changes_no_acquisition_intake_or_integration_value(): void {
		$attribution = array(
			'ft_source'   => 'newsletter',
			'ft_medium'   => 'email',
			'ft_campaign' => 'launch',
			'lt_source'   => 'google',
			'lt_medium'   => 'cpc',
			'lt_campaign' => 'brand',
			'ft_referrer' => 'https://chatgpt.com/',
		);
		$expected    = array(
			'source_channel' => 'server',
			'touch_source'   => 'google',
			'touch_medium'   => 'cpc',
			'touch_campaign' => 'brand',
			'ft_source'      => 'newsletter',
			'ft_medium'      => 'email',
			'ft_campaign'    => 'launch',
			'intake'         => 'server',
			'integration'    => 'gravityforms',
		);
		foreach ( array( array(), array( 'listed_automation_ua' => true ) ) as $signals ) {
			foreach ( array( array(), array( 'interaction_type' => 'api_client', 'conversion_origin' => 'checkout' ) ) as $meta ) {
				$row = Touch_Events_Store::build_row(
					$this->event(
						array(
							'attribution' => $attribution,
							'form'        => array( 'platform' => 'gravityforms' ),
							'meta'        => $meta,
						)
					),
					true,
					1,
					'server',
					'',
					$signals
				);
				$this->assertSame( $expected, array_intersect_key( $row, $expected ) );
				$this->assertSame( 'web_form', $row['conversion_origin'] );
			}
		}
	}

	public function test_the_four_keys_sit_between_landing_path_and_created_at(): void {
		$keys = array_keys( Touch_Events_Store::build_row( $this->event(), true, 1, 'server' ) );

		$this->assertSame(
			array( 'landing_path', 'interaction_type', 'interaction_provenance', 'conversion_origin', 'conversion_origin_provenance', 'created_at' ),
			array_slice( $keys, -6 )
		);
		$this->assertSame( 'blog_id', $keys[0] );
		$this->assertCount( 25, $keys );
	}

	public function test_replay_rule_replaces_the_four_columns_as_a_group_and_assigns_intake_last(): void {
		$clause = Touch_Events_Store::on_duplicate_clause( array_keys( Touch_Events_Store::build_row( $this->event(), true, 1, 'server' ) ) );
		$guard  = "intake = 'browser' AND VALUES(intake) IN ('server','webhook')";

		foreach ( Interaction_Classifier::COLUMNS as $column ) {
			$this->assertStringContainsString( "{$column} = IF({$guard}, VALUES({$column}), {$column})", $clause );
		}
		$this->assertStringEndsWith( "intake = IF({$guard}, VALUES(intake), intake)", $clause );
	}

	// ----- Schema source (FR-016, FR-017, FR-029, FR-031, BC-006) -----

	public function test_schema_constants(): void {
		$this->assertSame( 5, Installer::TOUCH_EVENTS_LEGACY_DB_VERSION );
		$this->assertSame( array( 'intake', 'integration', 'landing_path' ), Touch_Events_Store::SCHEMA_6_COLUMNS );
		$this->assertSame( 7, Installer::DB_VERSION );
		$this->assertSame( 6, Installer::TOUCH_EVENTS_MIN_DB_VERSION );
		$this->assertContains( 'clicutcl_touch_events_provenance_ready', Installer::UNINSTALL_OPTION_NAMES );
	}

	public function test_ddl_and_readiness_source(): void {
		$source = (string) file_get_contents( self::ROOT . '/includes/database/class-installer.php' );

		foreach ( array( 'interaction_type varchar(20)', 'interaction_provenance varchar(10)', 'conversion_origin varchar(20)', 'conversion_origin_provenance varchar(10)' ) as $line ) {
			$this->assertStringContainsString( "\t\t\t{$line} NOT NULL DEFAULT 'unknown',\n", $source );
		}
		$this->assertMatchesRegularExpression( "/landing_path varchar\(255\) DEFAULT NULL,\n\t+interaction_type /", $source );

		$this->assertSame( 1, preg_match( '/\$touch_events_ready\s+=\s+(.*?);/s', $source, $ready ) );
		foreach ( Interaction_Classifier::COLUMNS as $column ) {
			$this->assertStringNotContainsString( "'{$column}'", $ready[1], 'Touch-events readiness keeps the schema-6 column set.' );
		}
		$this->assertSame( 1, preg_match( '/\$provenance_ready = (.*?);/s', $source, $provenance ) );
		$this->assertStringStartsWith( '$touch_events_ready', $provenance[1] );
		foreach ( Interaction_Classifier::COLUMNS as $column ) {
			$this->assertStringContainsString( "self::column_exists( \$touch_events_table, '{$column}' )", $provenance[1] );
		}
	}

	public function test_maybe_upgrade_source_tests_the_context_before_create_tables(): void {
		$source = (string) file_get_contents( self::ROOT . '/includes/database/class-installer.php' );
		$this->assertSame( 1, preg_match( '/function maybe_upgrade\(\) \{(.*?)\n\t\}/s', $source, $method ) );
		$body = $method[1];

		$context = strpos( $body, '$installed > 0 && ! self::is_upgrade_context()' );
		$this->assertNotFalse( $context );
		$this->assertLessThan( strpos( $body, 'self::create_tables()' ), $context );
		$this->assertLessThan( strpos( $body, "set_transient( 'clicutcl_db_upgrade_attempt'" ), $context );

		$this->assertSame( 1, preg_match( '/function is_upgrade_context\(\): bool \{(.*?)\n\t\}/s', $source, $ctx ) );
		foreach ( array( 'WP_CLI', 'wp_doing_cron()', 'is_admin()', '! wp_doing_ajax()', 'is_user_logged_in()', "current_user_can( 'manage_options' )" ) as $needle ) {
			$this->assertStringContainsString( $needle, $ctx[1] );
		}
	}

	public function test_touch_events_provenance_ready_is_true_only_for_a_stored_one(): void {
		foreach ( array( null, 0, '0', '', 2, 'yes' ) as $value ) {
			if ( null === $value ) {
				unset( $GLOBALS['clicktrail_test_options']['clicutcl_touch_events_provenance_ready'] );
			} else {
				$GLOBALS['clicktrail_test_options']['clicutcl_touch_events_provenance_ready'] = $value;
			}
			$this->assertFalse( Installer::touch_events_provenance_ready(), var_export( $value, true ) );
		}
		foreach ( array( 1, '1' ) as $value ) {
			$GLOBALS['clicktrail_test_options']['clicutcl_touch_events_provenance_ready'] = $value;
			$this->assertTrue( Installer::touch_events_provenance_ready() );
		}
	}

	// ----- Installer behaviour, in a child process (US2 scenarios 3, 4, 9, 10; FR-029, FR-031) -----

	/**
	 * Run the installer probe.
	 *
	 * @param string   $call    `run` or `maybe_upgrade`.
	 * @param array    $options Stored options.
	 * @param string[] $columns Touch events columns present after dbDelta.
	 * @param array    $context Request context flags.
	 * @return array{options:array,transients:array,dbdelta:int}
	 */
	private function probe( string $call, array $options, array $columns, array $context = array() ): array {
		if ( null === self::$probe_dir ) {
			self::$probe_dir = sys_get_temp_dir() . '/clicktrail-045-' . bin2hex( random_bytes( 6 ) );
			mkdir( self::$probe_dir . '/wp-admin/includes', 0700, true );
			file_put_contents( self::$probe_dir . '/wp-admin/includes/upgrade.php', "<?php\nfunction dbDelta( \$sql ) {\n\t++\$GLOBALS['probe_dbdelta'];\n\treturn array();\n}\n" );
		}

		$process = proc_open(
			array( PHP_BINARY, dirname( __DIR__ ) . '/helpers/installer-schema-probe.php' ),
			array(
				0 => array( 'pipe', 'r' ),
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$pipes
		);
		$this->assertIsResource( $process );
		fwrite(
			$pipes[0],
			(string) json_encode(
				array(
					'abspath' => self::$probe_dir,
					'call'    => $call,
					'options' => (object) $options,
					'columns' => $columns,
					'context' => (object) $context,
				)
			)
		);
		fclose( $pipes[0] );
		$out = stream_get_contents( $pipes[1] );
		$err = stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		$code = proc_close( $process );

		$this->assertSame( 0, $code, (string) $out . (string) $err );
		$this->assertSame( '', (string) $err );
		$result = json_decode( (string) $out, true );
		$this->assertIsArray( $result, (string) $out );
		return $result;
	}

	/**
	 * Touch events columns of a schema-6 table.
	 *
	 * @return string[]
	 */
	private static function schema6_columns(): array {
		return array( 'event_id', 'event_key', 'intake', 'integration', 'landing_path' );
	}

	public function test_upgrade_from_schema_6_records_7_and_the_marker_when_the_columns_exist(): void {
		$result = $this->probe( 'run', array( 'clicutcl_db_version' => 6 ), array_merge( self::schema6_columns(), Interaction_Classifier::COLUMNS ) );

		$this->assertSame( 4, $result['dbdelta'] );
		$this->assertSame( 7, $result['options']['clicutcl_db_version'] );
		$this->assertSame( 1, $result['options']['clicutcl_touch_events_provenance_ready'] );
		$this->assertSame( 1, $result['options']['clicutcl_touch_events_table_ready'] );
	}

	public function test_missing_columns_keep_schema_6_readiness_and_the_version_at_6(): void {
		$result = $this->probe( 'run', array( 'clicutcl_db_version' => 6 ), array_merge( self::schema6_columns(), array( 'interaction_type', 'interaction_provenance', 'conversion_origin' ) ) );

		$this->assertSame( 6, $result['options']['clicutcl_db_version'] );
		$this->assertSame( 0, $result['options']['clicutcl_touch_events_provenance_ready'] );
		$this->assertSame( 1, $result['options']['clicutcl_touch_events_table_ready'] );
		$this->assertSame( 1, $result['options']['clicutcl_db_ready'] );
	}

	public function test_a_lower_version_without_the_columns_reaches_6_so_writes_proceed(): void {
		foreach ( array( array(), array( 'clicutcl_db_version' => 3 ), array( 'clicutcl_db_version' => 5 ) ) as $options ) {
			$result = $this->probe( 'run', $options, self::schema6_columns() );
			$this->assertSame( 6, $result['options']['clicutcl_db_version'] );
			$this->assertSame( 0, $result['options']['clicutcl_touch_events_provenance_ready'] );
		}
	}

	public function test_a_fresh_install_with_every_column_reaches_7(): void {
		$result = $this->probe( 'run', array(), array_merge( self::schema6_columns(), Interaction_Classifier::COLUMNS ) );

		$this->assertSame( 7, $result['options']['clicutcl_db_version'] );
		$this->assertSame( 1, $result['options']['clicutcl_touch_events_provenance_ready'] );
	}

	public function test_the_stored_version_is_never_lowered(): void {
		$missing = $this->probe( 'run', array( 'clicutcl_db_version' => 7 ), self::schema6_columns() );
		$newer   = $this->probe( 'run', array( 'clicutcl_db_version' => 9 ), array_merge( self::schema6_columns(), Interaction_Classifier::COLUMNS ) );

		$this->assertSame( 7, $missing['options']['clicutcl_db_version'] );
		$this->assertSame( 0, $missing['options']['clicutcl_touch_events_provenance_ready'] );
		$this->assertSame( 9, $newer['options']['clicutcl_db_version'] );
	}

	public function test_a_table_below_schema_6_records_no_version_and_no_marker(): void {
		$result = $this->probe( 'run', array( 'clicutcl_db_version' => 5 ), array_merge( array( 'event_id', 'event_key', 'intake', 'integration' ), Interaction_Classifier::COLUMNS ) );

		$this->assertSame( 5, $result['options']['clicutcl_db_version'] );
		$this->assertSame( 0, $result['options']['clicutcl_touch_events_table_ready'] );
		$this->assertSame( 0, $result['options']['clicutcl_touch_events_provenance_ready'] );
	}

	/**
	 * @return array<string,array{int,array<string,bool|string>,bool}>
	 */
	public static function upgradeContextProvider(): array {
		return array(
			'schema 6, front end'                     => array( 6, array(), false ),
			'schema 6, REST (front end context)'      => array( 6, array(), false ),
			'schema 6, admin-ajax.php'                => array( 6, array( 'admin' => true, 'ajax' => true ), false ),
			'schema 6, front-end ajax flag'           => array( 6, array( 'ajax' => true ), false ),
			'schema 6, admin-post.php (visitor form)' => array( 6, array( 'admin' => true, 'pagenow' => 'admin-post.php' ), false ),
			'schema 6, admin-post.php (manager)'      => array( 6, array( 'admin' => true, 'pagenow' => 'admin-post.php', 'user' => 'manager' ), false ),
			'schema 6, wp-admin screen'               => array( 6, array( 'admin' => true, 'user' => 'manager' ), true ),
			'schema 6, wp-admin screen (pagenow)'     => array( 6, array( 'admin' => true, 'pagenow' => 'index.php', 'user' => 'manager' ), true ),
			'schema 6, wp-admin screen, anonymous'    => array( 6, array( 'admin' => true ), false ),
			'schema 6, wp-admin index.php, anonymous' => array( 6, array( 'admin' => true, 'pagenow' => 'index.php' ), false ),
			'schema 6, wp-admin screen, subscriber'   => array( 6, array( 'admin' => true, 'pagenow' => 'profile.php', 'user' => 'subscriber' ), false ),
			'schema 5, admin-post.php'                => array( 5, array( 'admin' => true, 'pagenow' => 'admin-post.php' ), false ),
			'schema 6, cron'                          => array( 6, array( 'cron' => true ), true ),
			'schema 6, WP-CLI'                        => array( 6, array( 'cli' => true ), true ),
			'schema 5 (1.x), front end'               => array( 5, array(), false ),
			'schema 5 (1.x), REST or admin-ajax.php'  => array( 5, array( 'admin' => true, 'ajax' => true ), false ),
			'schema 5, wp-admin screen, anonymous'    => array( 5, array( 'admin' => true ), false ),
			'schema 5, wp-admin screen'               => array( 5, array( 'admin' => true, 'user' => 'manager' ), true ),
			'schema 5, cron'                          => array( 5, array( 'cron' => true ), true ),
			'schema 5, WP-CLI'                        => array( 5, array( 'cli' => true ), true ),
			'schema 3, front end'                     => array( 3, array(), false ),
			'never installed, front end'              => array( 0, array(), true ),
			'schema 7, wp-admin screen'               => array( 7, array( 'admin' => true, 'user' => 'manager' ), false ),
		);
	}

	/**
	 * @dataProvider upgradeContextProvider
	 *
	 * @param int                       $version Stored version.
	 * @param array<string,bool|string> $context Request context.
	 * @param bool                      $runs    Whether create_tables() runs.
	 */
	public function test_maybe_upgrade_runs_on_an_existing_install_only_in_admin_cron_or_cli( int $version, array $context, bool $runs ): void {
		$options = $version > 0 ? array( 'clicutcl_db_version' => $version ) : array();
		$result  = $this->probe( 'maybe_upgrade', $options, array_merge( self::schema6_columns(), Interaction_Classifier::COLUMNS ), $context );

		if ( $runs ) {
			$this->assertSame( 4, $result['dbdelta'] );
			$this->assertSame( 7, $result['options']['clicutcl_db_version'] );
			$this->assertSame( array(), $result['transients'], 'A completed upgrade clears the throttle.' );
		} else {
			$this->assertSame( 0, $result['dbdelta'] );
			$this->assertSame( $options, $result['options'], 'No option is written.' );
			$this->assertSame( array(), $result['transients'], 'No throttle is set.' );
		}
	}

	public function test_a_failed_upgrade_in_admin_keeps_writes_going_and_is_throttled(): void {
		$result = $this->probe( 'maybe_upgrade', array( 'clicutcl_db_version' => 6 ), self::schema6_columns(), array( 'admin' => true, 'user' => 'manager' ) );

		$this->assertSame( 4, $result['dbdelta'] );
		$this->assertSame( 6, $result['options']['clicutcl_db_version'] );
		$this->assertSame( 0, $result['options']['clicutcl_touch_events_provenance_ready'] );
		$this->assertSame( array( 'clicutcl_db_upgrade_attempt' => 1 ), $result['transients'] );
	}

	// ----- Marker and version gate on the write path (US2 scenarios 7, 8, 11; FR-028, FR-030) -----

	public function test_marker_on_the_insert_names_the_four_columns(): void {
		$wpdb = $this->site( 7, 1 );

		Touch_Events_Store::record( $this->event( array( 'form' => array( 'platform' => 'wpforms' ) ) ), true, 1, 'server' );

		$inserts = $wpdb->matching( 'INSERT INTO wp_clicutcl_touch_events' );
		$this->assertCount( 1, $inserts );
		$this->assertStringContainsString( 'landing_path, interaction_type, interaction_provenance, conversion_origin, conversion_origin_provenance, created_at)', $inserts[0] );
		$this->assertStringContainsString( "'unknown', 'unknown', 'web_form', 'verified'", $inserts[0] );
	}

	/**
	 * @return array<string,array{int|null}>
	 */
	public static function markerOffProvider(): array {
		return array(
			'marker 0'      => array( 0 ),
			'marker absent' => array( null ),
		);
	}

	/**
	 * @dataProvider markerOffProvider
	 *
	 * @param int|null $marker Marker option.
	 */
	public function test_schema_6_without_the_marker_writes_the_schema_6_columns( ?int $marker ): void {
		$wpdb = $this->site( 6, $marker );

		Touch_Events_Store::record( $this->event( array( 'form' => array( 'platform' => 'wpforms' ) ) ), true, 1, 'server', '', array( 'listed_automation_ua' => true ) );

		$inserts = $wpdb->matching( 'INSERT INTO wp_clicutcl_touch_events' );
		$this->assertCount( 1, $inserts );
		$this->assertStringContainsString( '(blog_id, visitor_id, session_id, event_name, event_id, event_key, funnel_stage, source_channel, touch_source, touch_medium, touch_campaign, ft_source, ft_medium, ft_campaign, order_id, amount, currency, intake, integration, landing_path, created_at)', $inserts[0] );
		foreach ( Interaction_Classifier::COLUMNS as $column ) {
			$this->assertStringNotContainsString( $column, $inserts[0] );
		}
	}

	public function test_schema_5_from_1x_writes_the_legacy_columns_while_the_upgrade_is_pending(): void {
		$wpdb = $this->site( 5, 1 );

		Touch_Events_Store::record( $this->event( array( 'form' => array( 'platform' => 'wpforms' ) ) ), true, 1, 'server' );

		$inserts = $wpdb->matching( 'INSERT INTO wp_clicutcl_touch_events' );
		$this->assertCount( 1, $inserts );
		$this->assertStringContainsString( '(blog_id, visitor_id, session_id, event_name, event_id, event_key, funnel_stage, source_channel, touch_source, touch_medium, touch_campaign, ft_source, ft_medium, ft_campaign, order_id, amount, currency, created_at)', $inserts[0] );
		foreach ( array_merge( Touch_Events_Store::SCHEMA_6_COLUMNS, Interaction_Classifier::COLUMNS ) as $column ) {
			$this->assertStringNotContainsString( $column, $inserts[0] );
		}
		$this->assertStringContainsString( 'ON DUPLICATE KEY UPDATE id = id', $inserts[0] );
	}

	public function test_below_schema_5_nothing_is_written(): void {
		$wpdb = $this->site( 4, 1 );

		Touch_Events_Store::record( $this->event(), true, 1, 'server' );

		$this->assertSame( array(), $wpdb->queries );
	}

	public function test_conversions_storage_is_ready_from_schema_6(): void {
		$this->site( 6, null );
		$this->assertTrue( Conversions_Query::storage_ready() );

		$this->site( 5, 1 );
		$this->assertFalse( Conversions_Query::storage_ready() );

		$this->site( 7, 0 );
		$this->assertTrue( Conversions_Query::storage_ready() );
	}

	// ----- Conversions_Query select lists (US3; FR-024, FR-026) -----

	/**
	 * SELECT statements page() and each() issue.
	 *
	 * @return string[]
	 */
	private function selects(): array {
		$GLOBALS['wpdb']->rows = array( array( 'id' => '5' ) );
		Conversions_Query::page( Conversions_Query::normalize_filters( array() ), 1, 20 );
		$GLOBALS['wpdb']->rows = array( array( 'id' => '5' ) );
		Conversions_Query::each(
			Conversions_Query::normalize_filters( array() ),
			static function () {
				return true;
			}
		);
		$selects = $GLOBALS['wpdb']->matching( 'SELECT id,' );
		$this->assertCount( 2, $selects );
		return $selects;
	}

	public function test_with_the_marker_page_and_each_select_the_four_columns(): void {
		$this->site( 7, 1 );

		foreach ( $this->selects() as $sql ) {
			$this->assertStringStartsWith( 'SELECT id, event_name, intake, integration, ft_source, ft_medium, ft_campaign, touch_source, touch_medium, touch_campaign, landing_path, order_id, amount, currency, created_at, interaction_type, interaction_provenance, conversion_origin, conversion_origin_provenance FROM `wp_clicutcl_touch_events` ', $sql );
			foreach ( array( 'visitor_id', 'session_id', 'event_id' ) as $hidden ) {
				$this->assertStringNotContainsString( $hidden, $sql );
			}
		}
	}

	/**
	 * @dataProvider markerOffProvider
	 *
	 * @param int|null $marker Marker option.
	 */
	public function test_without_the_marker_page_and_each_issue_the_base_select( ?int $marker ): void {
		$this->site( 6, $marker );

		foreach ( $this->selects() as $sql ) {
			$this->assertStringStartsWith( self::BASE_SELECT, $sql );
			foreach ( array( 'visitor_id', 'session_id', 'event_id', 'interaction_type', 'conversion_origin' ) as $absent ) {
				$this->assertStringNotContainsString( $absent, $sql );
			}
		}
	}

	public function test_the_csv_is_unchanged(): void {
		$header = Conversions_Query::csv_header();
		$row    = array_merge(
			array(
				'id'           => '1',
				'event_name'   => 'lead',
				'intake'       => 'server',
				'integration'  => 'wpforms',
				'touch_source' => 'google',
				'created_at'   => '2026-12-01 10:00:00',
			),
			$this->expect( 'browser_agent', 'observed', 'web_form', 'verified' )
		);

		$this->assertCount( 15, $header );
		$this->assertSame( array(), array_intersect( Interaction_Classifier::COLUMNS, $header ) );
		$this->assertCount( 15, Conversions_Query::csv_row( $row ) );
		$this->assertNotContains( 'browser_agent', Conversions_Query::csv_row( $row ) );
	}

	// ----- Personal-data export (US4; FR-033) -----

	/**
	 * Run the touch-events part of the export for one seeded row.
	 *
	 * @param array<string,mixed> $row Seeded row.
	 * @return array{select:string,data:array<string,mixed>}
	 */
	private function export_row( array $row ): array {
		$GLOBALS['wpdb']->rows = array( $row );
		$method                = new ReflectionMethod( Privacy_Handler::class, 'export_touch_events_items' );
		$method->setAccessible( true );
		$result = $method->invoke( new Privacy_Handler(), 'Subject@Example.test', 1 );

		$this->assertCount( 1, $result['items'] );
		$data = array();
		foreach ( $result['items'][0]['data'] as $entry ) {
			$data[ $entry['name'] ] = $entry['value'];
		}
		$selects = $GLOBALS['wpdb']->matching( 'SELECT id, event_name, funnel_stage' );
		$this->assertCount( 1, $selects );
		return array(
			'select' => $selects[0],
			'data'   => $data,
		);
	}

	/**
	 * A seeded touch row of the data subject.
	 *
	 * @param array<string,mixed> $classification Stored four values.
	 * @return array<string,mixed>
	 */
	private function subject_row( array $classification ): array {
		return array_merge(
			array(
				'id'          => '42',
				'event_name'  => 'form_submission',
				'integration' => 'wpforms',
				'created_at'  => '2026-12-01 10:00:00',
			),
			$classification
		);
	}

	public function test_export_with_the_marker_selects_and_exports_the_four_values(): void {
		$this->site( 7, 1 );

		$export = $this->export_row( $this->subject_row( $this->expect( 'browser_agent', 'observed', 'web_form', 'verified' ) ) );

		$this->assertStringStartsWith( 'SELECT id, event_name, funnel_stage, source_channel, touch_source, touch_medium, touch_campaign, ft_source, ft_medium, ft_campaign, landing_path, integration, order_id, amount, currency, created_at, interaction_type, interaction_provenance, conversion_origin, conversion_origin_provenance FROM `wp_clicutcl_touch_events` WHERE', $export['select'] );
		$this->assertSame( 'browser_agent', $export['data']['Interaction Type'] );
		$this->assertSame( 'observed', $export['data']['Interaction Type Provenance'] );
		$this->assertSame( 'web_form', $export['data']['Conversion Origin'] );
		$this->assertSame( 'verified', $export['data']['Conversion Origin Provenance'] );
		$names = array_keys( $export['data'] );
		$at    = array_search( 'Integration', $names, true );
		$this->assertSame( array( 'Interaction Type', 'Interaction Type Provenance', 'Conversion Origin', 'Conversion Origin Provenance' ), array_slice( $names, (int) $at + 1, 4 ) );
	}

	public function test_export_of_a_pre_upgrade_row_reads_unknown(): void {
		$this->site( 7, 1 );

		$export = $this->export_row( $this->subject_row( self::UNKNOWN ) );

		foreach ( array( 'Interaction Type', 'Interaction Type Provenance', 'Conversion Origin', 'Conversion Origin Provenance' ) as $label ) {
			$this->assertSame( 'unknown', $export['data'][ $label ] );
		}
	}

	/**
	 * @dataProvider markerOffProvider
	 *
	 * @param int|null $marker Marker option.
	 */
	public function test_export_without_the_marker_issues_the_base_select_and_reads_unknown( ?int $marker ): void {
		$this->site( 6, $marker );

		$export = $this->export_row( $this->subject_row( array() ) );

		$this->assertStringStartsWith( self::BASE_EXPORT_SELECT, $export['select'] );
		foreach ( array( 'Interaction Type', 'Interaction Type Provenance', 'Conversion Origin', 'Conversion Origin Provenance' ) as $label ) {
			$this->assertSame( 'unknown', $export['data'][ $label ] );
		}
	}

	public function test_export_clamps_a_stored_value_outside_the_enum(): void {
		$this->site( 7, 1 );

		$export = $this->export_row( $this->subject_row( $this->expect( '<b>robot</b>', 'verified', 'web_form', 'authenticated' ) ) );

		$this->assertSame( 'unknown', $export['data']['Interaction Type'] );
		$this->assertSame( 'unknown', $export['data']['Interaction Type Provenance'] );
		$this->assertSame( 'unknown', $export['data']['Conversion Origin'] );
		$this->assertSame( 'unknown', $export['data']['Conversion Origin Provenance'] );
	}

	// ----- WooCommerce created_via (US1 scenarios 10 and 12; FR-032) -----

	/**
	 * WooCommerce::build_purchase_meta() for an order double.
	 *
	 * @param object $order Order double.
	 * @return array<string,mixed>
	 */
	private function purchase_meta( $order ): array {
		$integration = ( new ReflectionClass( \CLICUTCL\Integrations\WooCommerce::class ) )->newInstanceWithoutConstructor();
		$method      = new ReflectionMethod( \CLICUTCL\Integrations\WooCommerce::class, 'build_purchase_meta' );
		$method->setAccessible( true );
		return $method->invoke( $integration, $order );
	}

	/**
	 * @return array<string,array{string,string,array<string,string>}>
	 */
	public static function createdViaProvider(): array {
		return array(
			'checkout'  => array( 'checkout', 'checkout', array( 'checkout', 'verified' ) ),
			'store-api' => array( 'store-api', 'store-api', array( 'checkout', 'verified' ) ),
			'rest-api'  => array( 'rest-api', 'rest-api', array( 'rest_api', 'verified' ) ),
			'admin'     => array( 'admin', 'admin', array( 'unknown', 'unknown' ) ),
			'empty'     => array( '', '', array( 'checkout', 'observed' ) ),
		);
	}

	/**
	 * @dataProvider createdViaProvider
	 *
	 * @param string   $created_via Order value.
	 * @param string   $meta_value  Expected meta value.
	 * @param string[] $origin      Expected origin and provenance on server intake.
	 */
	public function test_woocommerce_purchase_meta_carries_created_via_and_sets_the_origin( string $created_via, string $meta_value, array $origin ): void {
		$meta = $this->purchase_meta( new Interaction_Provenance_Order( $created_via ) );

		$this->assertSame( $meta_value, $meta['created_via'] );
		$this->assertSame( 'woocommerce', $meta['platform'] );

		$row = Touch_Events_Store::build_row(
			$this->event(
				array(
					'event_name' => 'purchase',
					'event_id'   => 'purchase_7',
					'meta'       => $meta,
				)
			),
			true,
			1,
			'server'
		);
		$this->assertSame( 'woocommerce', $row['integration'] );
		$this->assertSame( $origin, array( $row['conversion_origin'], $row['conversion_origin_provenance'] ) );
	}

	public function test_an_order_without_get_created_via_gives_an_empty_value(): void {
		$meta = $this->purchase_meta( new Interaction_Provenance_Order_Without_Created_Via() );

		$this->assertSame( '', $meta['created_via'] );
	}

	public function test_edd_purchase_meta_is_unchanged(): void {
		$source = (string) file_get_contents( self::ROOT . '/includes/integrations/class-edd.php' );

		$this->assertStringNotContainsString( 'created_via', $source );
	}

	// ----- Dispatcher wiring and the bot filter (US1 scenario 13; FR-021, FR-034, SEC-007) -----

	/**
	 * Load the real Dispatcher through the plugin autoloader (separate process only) and dispatch
	 * one browser-route event with the given user agent.
	 *
	 * @param string $user_agent User agent.
	 * @param string $intake     Intake.
	 * @return string The touch-events INSERT.
	 */
	private function dispatch_with( string $user_agent, string $intake = 'browser' ): string {
		require_once dirname( __DIR__ ) . '/helpers/services-doubles.php';
		$wpdb                       = $this->site( 7, 1 );
		$_SERVER['HTTP_USER_AGENT'] = $user_agent;

		\CLICUTCL\Server_Side\Dispatcher::dispatch_from_v2(
			array(
				'event_name' => 'lead',
				'event_id'   => 'lead_' . $intake,
				'meta'       => array(),
			),
			$intake,
			'webhook' === $intake ? 'calendly' : ''
		);

		$inserts = $wpdb->matching( 'INSERT INTO wp_clicutcl_touch_events' );
		$this->assertCount( 1, $inserts );
		return $inserts[0];
	}

	private const GOOGLEBOT = 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)';

	private const CHROME = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_listed_crawler_on_the_browser_route_is_stored_as_browser_agent_observed(): void {
		$insert = $this->dispatch_with( self::GOOGLEBOT );

		$this->assertStringContainsString( "'browser', NULL, NULL, 'browser_agent', 'observed', 'unknown', 'unknown'", $insert );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_listed_crawler_on_a_webhook_request_has_no_effect(): void {
		$insert = $this->dispatch_with( self::GOOGLEBOT, 'webhook' );

		$this->assertStringNotContainsString( 'browser_agent', $insert );
		$this->assertStringContainsString( "'webhook', 'calendly', NULL, 'unknown', 'unknown', 'booking_system', 'verified'", $insert );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_desktop_browser_is_not_evidence_of_a_person(): void {
		$insert = $this->dispatch_with( self::CHROME );

		$this->assertStringContainsString( "'browser', NULL, NULL, 'unknown', 'unknown', 'unknown', 'unknown'", $insert );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_the_thank_you_bot_filter_cannot_add_a_token_to_the_classification(): void {
		$GLOBALS['clicktrail_test_filters']['clicutcl_thank_you_bot_user_agents'] = static function () {
			return array( 'chrome' );
		};

		$insert = $this->dispatch_with( self::CHROME );

		$this->assertStringContainsString( "'browser', NULL, NULL, 'unknown', 'unknown', 'unknown', 'unknown'", $insert );
		$this->assertSame( 'chrome', \CLICUTCL\Tracking\Bot_Request::matched_token(), 'The thank-you gate still honours the filter.' );
		$this->assertSame( '', \CLICUTCL\Tracking\Bot_Request::matched_default_token() );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_the_thank_you_bot_filter_cannot_remove_a_built_in_token_from_the_classification(): void {
		$GLOBALS['clicktrail_test_filters']['clicutcl_thank_you_bot_user_agents'] = static function () {
			return array();
		};

		$insert = $this->dispatch_with( self::GOOGLEBOT );

		$this->assertStringContainsString( "'browser', NULL, NULL, 'browser_agent', 'observed'", $insert );
		$this->assertSame( '', \CLICUTCL\Tracking\Bot_Request::matched_token() );
		$this->assertSame( 'googlebot', \CLICUTCL\Tracking\Bot_Request::matched_default_token() );
	}

	public function test_the_dispatcher_reads_only_the_unfiltered_token_and_stores_no_user_agent(): void {
		$source = (string) file_get_contents( self::ROOT . '/includes/server-side/class-dispatcher.php' );

		$this->assertStringContainsString( 'Bot_Request::matched_default_token()', $source );
		$this->assertStringNotContainsString( 'matched_token(', $source );
		$this->assertStringNotContainsString( 'HTTP_USER_AGENT', $source );
		$this->assertSame( 1, preg_match( "/in_array\( \\\$intake, array\( 'browser', 'server' \), true \)\s*\?\s*array\( 'listed_automation_ua' => '' !== Bot_Request::matched_default_token\(\) \)\s*:\s*array\(\)/", $source ) );

		$bot = (string) file_get_contents( self::ROOT . '/includes/tracking/class-bot-request.php' );
		$this->assertSame( 1, preg_match( '/function matched_default_token\(\): string \{(.*?)\n\t\}/s', $bot, $method ) );
		$this->assertStringContainsString( 'self::DEFAULT_TOKENS', $method[1] );
		$this->assertStringNotContainsString( 'tokens()', $method[1] );
		$this->assertStringContainsString( 'The filter does not affect the', $bot );
	}
}
