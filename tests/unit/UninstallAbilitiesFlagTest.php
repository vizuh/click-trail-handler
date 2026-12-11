<?php
/**
 * Uninstall and the abilities flag (spec 048 FR-043): an uninstall that preserves data turns
 * `feature_flags.abilities_enabled` off and changes nothing else in `clicutcl_tracking_v2`, writes
 * nothing when the flag is already off or absent, and a full uninstall deletes the option.
 *
 * @package ClickTrail
 */

declare(strict_types=1);

namespace {
	use PHPUnit\Framework\TestCase;

	/**
	 * Options table of the current blog for uninstall.php; table drops and LIKE deletes are no-ops here
	 * (UninstallCompletenessTest covers them).
	 */
	final class Uninstall_Flag_Fake_Wpdb {
		public string $prefix  = 'wp_';
		public string $options = 'wp_options';

		public function esc_like( string $text ): string {
			return addcslashes( $text, '_%\\' );
		}

		public function prepare( string $query, ...$args ): string {
			return $query;
		}

		public function query( $q ) {
			return 0;
		}

		public function get_var( $q ) {
			return null;
		}
	}

	/**
	 * Class UninstallAbilitiesFlagTest
	 *
	 * @runTestsInSeparateProcesses
	 * @preserveGlobalState disabled
	 */
	final class UninstallAbilitiesFlagTest extends TestCase {
		protected function setUp(): void {
			$GLOBALS['wpdb']                               = new Uninstall_Flag_Fake_Wpdb();
			$GLOBALS['clicktrail_test_options']            = array();
			$GLOBALS['clicktrail_test_filters']            = array();
			$GLOBALS['clicktrail_test_update_option_calls'] = array();

			if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
				define( 'WP_UNINSTALL_PLUGIN', 'click-trail-handler/clicutcl.php' );
			}
			if ( ! function_exists( 'wp_clear_scheduled_hook' ) ) {
				function wp_clear_scheduled_hook( $hook ) {
					return 0;
				}
			}
			if ( ! function_exists( 'update_option' ) ) {
				function update_option( $option, $value, $autoload = null ) {
					$GLOBALS['clicktrail_test_update_option_calls'][] = $option;
					$GLOBALS['clicktrail_test_options'][ $option ]    = $value;
					return true;
				}
			}
		}

		/**
		 * A stored tracking option with other flags and settings around the abilities flag.
		 *
		 * @param mixed $flag Flag value; null leaves the key out.
		 * @return array<string,mixed>
		 */
		private static function tracking( $flag ): array {
			$tracking = array(
				'feature_flags' => array(
					'event_v2'          => 1,
					'external_webhooks' => 0,
				),
				'security'      => array( 'token_ttl_seconds' => 900 ),
				'destinations'  => array( 'google' => array( 'enabled' => 1 ) ),
			);
			if ( null !== $flag ) {
				$tracking['feature_flags']['abilities_enabled'] = $flag;
			}
			return $tracking;
		}

		private function run_uninstall( bool $preserve ): void {
			$GLOBALS['clicktrail_test_filters']['clicutcl_preserve_data_on_uninstall'] = static fn() => $preserve;
			require dirname( __DIR__, 2 ) . '/uninstall.php';
		}

		public function test_preserved_data_turns_the_flag_off_and_keeps_everything_else(): void {
			$GLOBALS['clicktrail_test_options']['clicutcl_tracking_v2'] = self::tracking( 1 );
			$GLOBALS['clicktrail_test_options']['clicutcl_gtm']         = array( 'container_id' => 'GTM-XYZ789' );

			$this->run_uninstall( true );

			$this->assertSame( self::tracking( 0 ), $GLOBALS['clicktrail_test_options']['clicutcl_tracking_v2'] );
			$this->assertSame( array( 'container_id' => 'GTM-XYZ789' ), $GLOBALS['clicktrail_test_options']['clicutcl_gtm'] );
			$this->assertSame( array( 'clicutcl_tracking_v2' ), $GLOBALS['clicktrail_test_update_option_calls'] );
		}

		/**
		 * @return array<string,array{0:mixed}>
		 */
		public function flag_off_provider(): array {
			return array(
				'flag absent'         => array( null ),
				'flag 0'              => array( 0 ),
				'option not an array' => array( 'not-an-array' ),
			);
		}

		/**
		 * @dataProvider flag_off_provider
		 *
		 * @param mixed $flag Flag value, or a scalar option for 'option not an array'.
		 */
		public function test_preserved_data_without_the_flag_on_is_not_written( $flag ): void {
			$stored = 'not-an-array' === $flag ? 'not-an-array' : self::tracking( $flag );
			$GLOBALS['clicktrail_test_options']['clicutcl_tracking_v2'] = $stored;

			$this->run_uninstall( true );

			$this->assertSame( $stored, $GLOBALS['clicktrail_test_options']['clicutcl_tracking_v2'] );
			$this->assertSame( array(), $GLOBALS['clicktrail_test_update_option_calls'] );
		}

		public function test_full_uninstall_deletes_the_option(): void {
			$GLOBALS['clicktrail_test_options']['clicutcl_tracking_v2'] = self::tracking( 1 );

			$this->run_uninstall( false );

			$this->assertArrayNotHasKey( 'clicutcl_tracking_v2', $GLOBALS['clicktrail_test_options'] );
			$this->assertSame( array(), $GLOBALS['clicktrail_test_update_option_calls'] );
		}

		/**
		 * Multisite (spec 048 edge cases): the flag is per site and the reset runs on every site of the
		 * network, writing only where the flag was on.
		 */
		public function test_preserved_data_resets_the_flag_on_every_site_of_a_network(): void {
			$GLOBALS['clicktrail_test_blogs']      = array(
				1 => array( 'clicutcl_tracking_v2' => self::tracking( 1 ) ),
				2 => array( 'clicutcl_tracking_v2' => self::tracking( 0 ) ),
				3 => array( 'clicutcl_tracking_v2' => self::tracking( 1 ) ),
			);
			$GLOBALS['clicktrail_test_blog_id']    = 1;
			$GLOBALS['clicktrail_test_blog_stack'] = array();
			$GLOBALS['clicktrail_test_options']    = $GLOBALS['clicktrail_test_blogs'][1];
			$GLOBALS['clicktrail_test_is_multisite'] = true;

			if ( ! function_exists( 'get_sites' ) ) {
				function get_sites( $args = array() ) {
					return array_keys( $GLOBALS['clicktrail_test_blogs'] );
				}
			}
			if ( ! function_exists( 'switch_to_blog' ) ) {
				function switch_to_blog( $blog_id ) {
					$GLOBALS['clicktrail_test_blogs'][ $GLOBALS['clicktrail_test_blog_id'] ] = $GLOBALS['clicktrail_test_options'];
					$GLOBALS['clicktrail_test_blog_stack'][]                                  = $GLOBALS['clicktrail_test_blog_id'];
					$GLOBALS['clicktrail_test_blog_id']                                       = (int) $blog_id;
					$GLOBALS['clicktrail_test_options']                                       = $GLOBALS['clicktrail_test_blogs'][ (int) $blog_id ];
					return true;
				}
			}
			if ( ! function_exists( 'restore_current_blog' ) ) {
				function restore_current_blog() {
					$GLOBALS['clicktrail_test_blogs'][ $GLOBALS['clicktrail_test_blog_id'] ] = $GLOBALS['clicktrail_test_options'];
					$GLOBALS['clicktrail_test_blog_id']                                       = (int) array_pop( $GLOBALS['clicktrail_test_blog_stack'] );
					$GLOBALS['clicktrail_test_options']                                       = $GLOBALS['clicktrail_test_blogs'][ $GLOBALS['clicktrail_test_blog_id'] ];
					return true;
				}
			}

			$this->run_uninstall( true );

			foreach ( array( 1, 2, 3 ) as $blog_id ) {
				$this->assertSame( self::tracking( 0 ), $GLOBALS['clicktrail_test_blogs'][ $blog_id ]['clicutcl_tracking_v2'], 'site ' . $blog_id );
			}
			// Sites 1 and 3 had the flag on; site 2 is not written.
			$this->assertSame( array( 'clicutcl_tracking_v2', 'clicutcl_tracking_v2' ), $GLOBALS['clicktrail_test_update_option_calls'] );
		}

		public function test_uninstall_option_names_contain_the_tracking_option(): void {
			require_once dirname( __DIR__, 2 ) . '/includes/database/class-installer.php';

			$this->assertContains( 'clicutcl_tracking_v2', \CLICUTCL\Database\Installer::UNINSTALL_OPTION_NAMES );
		}
	}
}
