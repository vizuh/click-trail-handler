<?php
/**
 * WP-CLI doubles for the `wp clicktrail` command tests (spec 042).
 *
 * Require from inside a test method of a separate-process test only: it may define the constant
 * `WP_CLI` and declare global classes that cannot be undone in the process.
 *
 * Selected by `$GLOBALS['clicktrail_test_wp_cli']`, set before the `require_once`:
 * - `classes` (bool): declare global `WP_CLI`, `WP_CLI\Formatter` and `CLICUTCL_Test_CLI_Exit`.
 * - `constant` (`true` or `false`; absent for none): `define( 'WP_CLI', <value> )`.
 *
 * Recorders:
 * - `$GLOBALS['clicktrail_test_cli_hooks']`: `add_action()` calls made from `CLICUTCL\CLI`.
 * - `$GLOBALS['clicktrail_test_cli']`: `commands` (name, callable, args), `stdout` (lines), `stderr`
 *   (lines), `tables` (fields, items).
 *
 * `WP_CLI::error()` and `WP_CLI::halt()` throw `CLICUTCL_Test_CLI_Exit` carrying the exit code where
 * the real WP-CLI ends the process.
 *
 * @package ClickTrail
 */

namespace CLICUTCL\CLI {
	function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
		$GLOBALS['clicktrail_test_cli_hooks'][] = array(
			'hook'     => $hook,
			'callback' => $callback,
			'priority' => $priority,
		);
		return true;
	}
}

namespace {
	$GLOBALS['clicktrail_test_cli_hooks'] = $GLOBALS['clicktrail_test_cli_hooks'] ?? array();
	$GLOBALS['clicktrail_test_cli']       = array(
		'commands' => array(),
		'stdout'   => array(),
		'stderr'   => array(),
		'tables'   => array(),
	);

	$ct_cli_selector = $GLOBALS['clicktrail_test_wp_cli'] ?? array();

	if ( ! empty( $ct_cli_selector['classes'] ) && ! class_exists( 'WP_CLI', false ) ) {
		/**
		 * Exit of the WP-CLI double: the code WP-CLI would exit with.
		 */
		class CLICUTCL_Test_CLI_Exit extends \RuntimeException {
		}

		/**
		 * Static WP-CLI double.
		 */
		class WP_CLI {
			public static function add_command( $name, $callable, $args = array() ) {
				$GLOBALS['clicktrail_test_cli']['commands'][] = array( $name, $callable, $args );
				return true;
			}

			public static function line( $message = '' ) {
				$GLOBALS['clicktrail_test_cli']['stdout'][] = (string) $message;
			}

			public static function warning( $message ) {
				$GLOBALS['clicktrail_test_cli']['stderr'][] = 'Warning: ' . $message;
			}

			public static function error( $message, $exit = true ) {
				$GLOBALS['clicktrail_test_cli']['stderr'][] = 'Error: ' . $message;
				throw new CLICUTCL_Test_CLI_Exit( (string) $message, 1 );
			}

			public static function halt( $return_code ) {
				throw new CLICUTCL_Test_CLI_Exit( '', (int) $return_code );
			}
		}
	}

	if ( array_key_exists( 'constant', $ct_cli_selector ) && null !== $ct_cli_selector['constant'] && ! defined( 'WP_CLI' ) ) {
		define( 'WP_CLI', (bool) $ct_cli_selector['constant'] );
	}
	unset( $ct_cli_selector );
}

namespace WP_CLI {
	if ( ! empty( $GLOBALS['clicktrail_test_wp_cli']['classes'] ) && ! class_exists( 'WP_CLI\\Formatter', false ) ) {
		/**
		 * Formatter double: records the fields and rows of each table and prints one line per row.
		 */
		class Formatter {
			/** @var array<int,string> */
			private $fields;

			public function __construct( &$assoc_args, $fields = null, $prefix = false ) {
				$this->fields = (array) $fields;
			}

			public function display_items( $items, $ascii_pre_colorized = false ) {
				$items                                      = array_values( (array) $items );
				$GLOBALS['clicktrail_test_cli']['tables'][] = array(
					'fields' => $this->fields,
					'items'  => $items,
				);
				foreach ( $items as $item ) {
					$GLOBALS['clicktrail_test_cli']['stdout'][] = implode( " | ", array_map( 'strval', (array) $item ) );
				}
			}
		}
	}
}
