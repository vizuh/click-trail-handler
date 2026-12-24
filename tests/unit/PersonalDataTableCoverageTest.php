<?php
/**
 * Every table the installer creates is covered by daily retention, the personal data exporter and the
 * personal data eraser, or is listed below with the reason it is not.
 *
 * The three routines name their tables themselves, so a new table could be created and never expired,
 * exported or erased. The table list comes from the installer's CREATE TABLE statements. Coverage is
 * observed: the real routines run against a `$wpdb` double that records which table each SELECT and
 * DELETE reaches. (Uninstall is covered by UninstallCompletenessTest.)
 *
 * @package ClickTrail
 */

declare(strict_types=1);

namespace {
	use PHPUnit\Framework\TestCase;

	/**
	 * `$wpdb` double: every table exists, and the events table holds one row of the subject, because
	 * WhatsApp reference rows are reached only through the visitor IDs in the subject's events.
	 */
	final class Table_Coverage_Wpdb {
		public string $prefix     = 'wp_';
		public string $options    = 'wp_options';
		public string $last_error = '';
		/** @var array{SELECT:array<string,bool>,DELETE:array<string,bool>} */
		public array $reached = array(
			'SELECT' => array(),
			'DELETE' => array(),
		);

		public function esc_like( string $text ): string {
			return addcslashes( $text, '_%\\' );
		}

		public function prepare( string $query, ...$args ): array {
			if ( 1 === count( $args ) && is_array( $args[0] ) ) {
				$args = $args[0];
			}
			if ( false !== strpos( $query, ' FROM %i ' ) ) {
				$query = str_replace( ' FROM %i ', ' FROM ' . array_shift( $args ) . ' ', $query );
			}
			return array(
				'sql'  => $query,
				'args' => $args,
			);
		}

		private function record( array $q ): string {
			if ( 1 !== preg_match( '/^(SELECT|DELETE)\b.*?\bFROM (\S+)/', $q['sql'], $m ) ) {
				throw new RuntimeException( 'Unexpected query: ' . $q['sql'] );
			}
			$this->reached[ $m[1] ][ $m[2] ] = true;
			return $m[2];
		}

		public function get_var( $q ) {
			if ( 0 === strpos( $q['sql'], 'SHOW ' ) ) {
				return $q['args'][0];
			}
			$this->record( $q );
			return null;
		}

		public function get_results( $q, $output = null ): array {
			return 'wp_clicutcl_events' === $this->record( $q )
				? array(
					array(
						'id'         => 1,
						'event_type' => 'form_submission',
						'event_data' => '{"email":"' . PersonalDataTableCoverageTest::EMAIL . '","visitor_id":"vis_1"}',
						'created_at' => '2026-01-01 00:00:00',
					),
				)
				: array();
		}

		public function query( $q ): int {
			$this->record( $q );
			return 0;
		}
	}

	/**
	 * Class PersonalDataTableCoverageTest
	 *
	 * @runTestsInSeparateProcesses
	 * @preserveGlobalState disabled
	 */
	final class PersonalDataTableCoverageTest extends TestCase {
		public const EMAIL = 'subject@example.test';

		/**
		 * Tables a routine does not cover, with the reason. An entry that is no longer needed fails the test.
		 */
		private const EXEMPT = array(
			'retention' => array(),
			'export'    => array(
				'clicutcl_queue' => 'Open privacy question, not a decision: queue rows carry the hashed email and are erased on request, but the exporter leaves them out and no reason is recorded. They live 7 days, dead letters 30 (both filterable).',
			),
			'erase'     => array(),
		);

		private Table_Coverage_Wpdb $db;

		protected function setUp(): void {
			$root = dirname( __DIR__, 2 );
			if ( ! defined( 'CLICUTCL_DIR' ) ) {
				define( 'CLICUTCL_DIR', $root . '/' );
			}
			if ( ! defined( 'ARRAY_A' ) ) {
				define( 'ARRAY_A', 'ARRAY_A' );
			}
			// Declared here, not at file level, so they only exist in this test's own process.
			if ( ! function_exists( 'esc_sql' ) ) {
				function esc_sql( $value ) {
					return $value;
				}
			}
			if ( ! function_exists( 'email_exists' ) ) {
				function email_exists( $email ) {
					return false;
				}
			}
			if ( ! function_exists( 'get_transient' ) ) {
				function get_transient( $name ) {
					return false;
				}
			}
			require_once $root . '/tests/helpers/user-meta-stubs.php';
			require_once $root . '/includes/class-autoloader.php';
			\CLICUTCL\Autoloader::run();

			$this->db                           = new Table_Coverage_Wpdb();
			$GLOBALS['wpdb']                    = $this->db;
			$GLOBALS['clicktrail_test_options'] = array();
			$GLOBALS['clicktrail_test_filters'] = array();
		}

		/**
		 * Table names without the prefix, from the installer's CREATE TABLE statements.
		 *
		 * @return string[]
		 */
		private static function installer_tables(): array {
			$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/database/class-installer.php' );
			preg_match_all( '/CREATE TABLE \$(\w+) \(/', $src, $created );
			self::assertNotEmpty( $created[1] );
			self::assertSame( substr_count( $src, 'CREATE TABLE' ), count( $created[1] ), 'a CREATE TABLE statement this test cannot read' );
			$tables = array();
			foreach ( $created[1] as $variable ) {
				self::assertSame( 1, preg_match( '/\$' . $variable . '\s*=\s*\$wpdb->prefix\s*\.\s*\'(clicutcl_\w+)\'/', $src, $m ), "table name held by \${$variable}" );
				$tables[] = $m[1];
			}
			sort( $tables );
			return $tables;
		}

		/**
		 * The routine reaches every installer table except the exempt ones.
		 *
		 * @param string $routine   Key of EXEMPT.
		 * @param string $statement SELECT or DELETE.
		 */
		private function assert_covers_installer_tables( string $routine, string $statement ): void {
			$not_covered = array_values(
				array_filter(
					self::installer_tables(),
					fn( $table ) => ! isset( $this->db->reached[ $statement ][ $this->db->prefix . $table ] )
				)
			);
			$this->assertSame( array_keys( self::EXEMPT[ $routine ] ), $not_covered, "tables the {$routine} routine does not cover, against the reasoned list in EXEMPT" );
		}

		public function test_daily_retention_deletes_from_every_table(): void {
			( new \CLICUTCL\Utils\Cleanup() )->run_cleanup();
			$this->assert_covers_installer_tables( 'retention', 'DELETE' );
		}

		public function test_personal_data_exporter_reads_every_table(): void {
			( new \CLICUTCL\Privacy\Privacy_Handler() )->export_user_data( self::EMAIL );
			$this->assert_covers_installer_tables( 'export', 'SELECT' );
		}

		public function test_personal_data_eraser_deletes_from_every_table(): void {
			( new \CLICUTCL\Privacy\Privacy_Handler() )->erase_user_data( self::EMAIL );
			$this->assert_covers_installer_tables( 'erase', 'DELETE' );
		}
	}
}
