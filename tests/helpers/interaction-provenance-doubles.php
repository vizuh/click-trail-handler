<?php
/**
 * Doubles for the spec 045 tests (interaction type and conversion origin columns).
 *
 * Safe to require from a shared PHPUnit process: it declares only classes with a test-specific name,
 * each guarded. Tests that drive the real Dispatcher require tests/helpers/services-doubles.php
 * themselves, from inside a separate process.
 *
 * @package ClickTrail
 */

if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}

if ( ! class_exists( 'Interaction_Provenance_Wpdb', false ) ) {
	/**
	 * `$wpdb` that records every statement with its values substituted and answers from fixed data:
	 * the touch events table exists, get_results() returns `$rows`.
	 */
	final class Interaction_Provenance_Wpdb {
		/** @var string */
		public $prefix = 'wp_';

		/** @var string */
		public $last_error = '';

		/** @var string[] */
		public $queries = array();

		/** @var array<int,array<string,mixed>> */
		public $rows = array();

		/**
		 * Substitute the placeholders, so the recorded SQL carries the values.
		 *
		 * @param string $query   SQL with %s / %d / %f / %i placeholders.
		 * @param mixed  ...$args Values, or one array of values.
		 * @return string
		 */
		public function prepare( $query, ...$args ) {
			if ( 1 === count( $args ) && is_array( $args[0] ) ) {
				$args = $args[0];
			}
			$i = 0;
			return (string) preg_replace_callback(
				'/%[sdfi]/',
				static function ( $m ) use ( &$i, $args ) {
					$value = $args[ $i++ ] ?? '';
					if ( '%i' === $m[0] ) {
						return '`' . str_replace( '`', '``', (string) $value ) . '`';
					}
					return '%s' === $m[0] ? "'" . addslashes( (string) $value ) . "'" : (string) $value;
				},
				(string) $query
			);
		}

		public function esc_like( $text ) {
			return addcslashes( (string) $text, '_%\\' );
		}

		public function query( $query ) {
			$this->queries[] = (string) $query;
			return 1;
		}

		public function get_var( $query ) {
			$this->queries[] = (string) $query;
			if ( preg_match( "/^SHOW TABLES LIKE '([^']*)'/", (string) $query, $m ) ) {
				return $m[1];
			}
			if ( 0 === strpos( (string) $query, 'SELECT COUNT(*)' ) ) {
				return (string) count( $this->rows );
			}
			return null;
		}

		public function get_results( $query, $output = null ) {
			$this->queries[] = (string) $query;
			$rows            = $this->rows;
			$this->rows      = array();
			return $rows;
		}

		public function hide_errors() {
			return true;
		}

		public function show_errors( $show = true ) {
			return true;
		}

		/**
		 * Statements whose SQL starts with the prefix.
		 *
		 * @param string $prefix SQL prefix.
		 * @return string[]
		 */
		public function matching( string $prefix ): array {
			return array_values( array_filter( $this->queries, static fn( $q ) => 0 === strpos( $q, $prefix ) ) );
		}
	}
}

if ( ! class_exists( 'Interaction_Provenance_Order', false ) ) {
	/**
	 * WooCommerce order double for build_purchase_meta(): no customer, a fixed creation path.
	 */
	final class Interaction_Provenance_Order {
		/** @var string */
		private $created_via;

		public function __construct( string $created_via ) {
			$this->created_via = $created_via;
		}

		public function get_created_via() {
			return $this->created_via;
		}
	}
}

if ( ! class_exists( 'Interaction_Provenance_Order_Without_Created_Via', false ) ) {
	/**
	 * An order object from a WooCommerce version (or other code) without get_created_via().
	 */
	final class Interaction_Provenance_Order_Without_Created_Via {
	}
}
