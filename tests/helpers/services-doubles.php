<?php
/**
 * Doubles for the application-services tests (spec 040).
 *
 * Required from inside separate-process tests only: it registers the plugin autoloader, declares
 * recording functions in the `CLICUTCL\Services` namespace and global WordPress stubs that other test
 * files declare differently.
 *
 * Recorders:
 * - `$GLOBALS['ct_services_hooks']`: add_action()/add_filter() calls made from `CLICUTCL\Services`.
 * - `$GLOBALS['ct_services_option_reads']`: get_option() calls made from `CLICUTCL\Services`.
 * - `$GLOBALS['clicktrail_test_update_option_calls']`: update_option() calls from anywhere.
 * - `$GLOBALS['ct_services_remote_calls']`: wp_remote_*() calls from anywhere.
 * - `Services_Test_Wpdb::$log`: every `$wpdb` method call with its SQL.
 * - `Services_Test::snapshot()` / `Services_Test::writes()`: options and transients changed by any path.
 *
 * @package ClickTrail
 */

namespace CLICUTCL\Services {
	function add_action( $tag, $callback, $priority = 10, $accepted_args = 1 ) {
		$GLOBALS['ct_services_hooks'][] = array( 'add_action', $tag );
		return true;
	}

	function add_filter( $tag, $callback, $priority = 10, $accepted_args = 1 ) {
		$GLOBALS['ct_services_hooks'][] = array( 'add_filter', $tag );
		return true;
	}

	function get_option( $option, $default = false ) {
		$GLOBALS['ct_services_option_reads'][] = $option;
		return \get_option( $option, $default );
	}
}

namespace {
	if ( ! defined( 'CLICUTCL_DIR' ) ) {
		define( 'CLICUTCL_DIR', dirname( __DIR__, 2 ) . '/' );
	}
	if ( ! defined( 'CLICUTCL_VERSION' ) ) {
		define( 'CLICUTCL_VERSION', '1.16.0' );
	}
	if ( ! defined( 'ARRAY_A' ) ) {
		define( 'ARRAY_A', 'ARRAY_A' );
	}
	require_once dirname( __DIR__, 2 ) . '/includes/class-autoloader.php';
	if ( empty( $GLOBALS['ct_services_autoloader'] ) ) {
		\CLICUTCL\Autoloader::run();
		$GLOBALS['ct_services_autoloader'] = true;
	}

	if ( ! function_exists( 'current_time' ) ) {
		function current_time( $type, $gmt = 0 ) {
			$now = (int) ( $GLOBALS['clicktrail_test_now'] ?? time() );
			return 'mysql' === $type ? gmdate( 'Y-m-d H:i:s', $now ) : $now;
		}
	}
	if ( ! function_exists( 'update_option' ) ) {
		function update_option( $option, $value, $autoload = null ) {
			$GLOBALS['clicktrail_test_options'][ $option ]    = $value;
			$GLOBALS['clicktrail_test_update_option_calls'][] = $option;
			return true;
		}
	}
	if ( ! function_exists( 'get_site_option' ) ) {
		function get_site_option( $option, $default = false ) {
			return $GLOBALS['clicktrail_test_site_options'][ $option ] ?? $default;
		}
	}
	if ( ! function_exists( 'wp_get_environment_type' ) ) {
		function wp_get_environment_type() {
			return (string) ( $GLOBALS['clicktrail_test_environment'] ?? 'production' );
		}
	}
	if ( ! function_exists( 'esc_url_raw' ) ) {
		function esc_url_raw( $url ) {
			return (string) $url;
		}
	}
	if ( ! function_exists( 'esc_url' ) ) {
		function esc_url( $url ) {
			return (string) $url;
		}
	}
	if ( ! function_exists( 'admin_url' ) ) {
		function admin_url( $path = '' ) {
			return 'https://www.example.com/wp-admin/' . $path;
		}
	}
	if ( ! function_exists( '_n' ) ) {
		function _n( $single, $plural, $number, $domain = 'default' ) {
			return 1 === (int) $number ? $single : $plural;
		}
	}
	if ( ! function_exists( 'wp_timezone_string' ) ) {
		function wp_timezone_string() {
			return 'UTC';
		}
	}
	foreach ( array( 'wp_remote_get', 'wp_remote_post', 'wp_remote_request', 'wp_remote_head', 'wp_safe_remote_get', 'wp_safe_remote_post', 'wp_safe_remote_request' ) as $ct_remote ) {
		if ( ! function_exists( $ct_remote ) ) {
			eval( 'function ' . $ct_remote . '( $url, $args = array() ) { $GLOBALS["ct_services_remote_calls"][] = array( "' . $ct_remote . '", $url ); return array(); }' );
		}
	}

	/**
	 * Recording `$wpdb` double.
	 *
	 * Serves `clicutcl_touch_events` rows from `$touch_rows` (keyset bound and LIMIT honoured, newest id
	 * first, the status filter of `Conversions_Query::where_sql()` applied) and the statements
	 * `Queue::get_stats()` issues from `$queue`. Every call is logged with its SQL; the write methods
	 * only log.
	 */
	final class Services_Test_Wpdb {
		/** @var string */
		public $prefix = 'wp_';
		/** @var array<int,array<string,mixed>> */
		public $touch_rows = array();
		/** @var array<string,mixed> */
		public $queue = array();
		/** @var array<int,array{0:string,1:string}> */
		public $log = array();

		public function prepare( $query, ...$args ) {
			if ( 1 === count( $args ) && is_array( $args[0] ) ) {
				$args = $args[0];
			}
			$i = 0;
			return preg_replace_callback(
				'/%[sdf]/',
				static function ( $m ) use ( &$i, $args ) {
					$value = $args[ $i++ ] ?? '';
					return '%d' === $m[0] ? (string) (int) $value : "'" . addslashes( (string) $value ) . "'";
				},
				(string) $query
			);
		}

		public function esc_like( $text ) {
			return addcslashes( (string) $text, '_%\\' );
		}

		public function get_results( $query, $output = null ) {
			$this->log[] = array( 'get_results', (string) $query );
			if ( false === strpos( (string) $query, 'clicutcl_touch_events' ) ) {
				return array();
			}
			$rows = $this->matching_rows( (string) $query );
			if ( preg_match( '/AND id < (\d+)/', (string) $query, $m ) ) {
				$rows = array_values( array_filter( $rows, static fn( $r ) => (int) $r['id'] < (int) $m[1] ) );
			}
			preg_match( '/LIMIT (\d+)(?: OFFSET (\d+))?/', (string) $query, $l );
			return array_slice( $rows, (int) ( $l[2] ?? 0 ), (int) ( $l[1] ?? 100 ) );
		}

		public function get_var( $query ) {
			$query       = (string) $query;
			$this->log[] = array( 'get_var', $query );
			if ( 0 === strpos( $query, 'SHOW TABLES LIKE' ) ) {
				return ! empty( $this->queue['exists'] ) ? $this->prefix . 'clicutcl_queue' : null;
			}
			if ( false !== strpos( $query, 'clicutcl_touch_events' ) ) {
				$rows = $this->matching_rows( $query );
				if ( 0 === strpos( $query, 'SELECT COUNT(*)' ) ) {
					return (string) count( $rows );
				}
				return array() === $rows ? null : (string) $rows[0]['id'];
			}
			if ( false !== strpos( $query, 'clicutcl_queue' ) ) {
				if ( false !== strpos( $query, 'MAX(attempts)' ) ) {
					return (string) ( $this->queue['max_attempts'] ?? 0 );
				}
				if ( false !== strpos( $query, 'MIN(next_attempt_at)' ) ) {
					return $this->queue['oldest_next'] ?? null;
				}
				if ( false !== strpos( $query, 'next_attempt_at <=' ) ) {
					return (string) ( $this->queue['due_now'] ?? 0 );
				}
				if ( false !== strpos( $query, "status = 'failed'" ) ) {
					return (string) ( $this->queue['failed'] ?? 0 );
				}
				return (string) ( $this->queue['pending'] ?? 0 );
			}
			return null;
		}

		public function get_col( $query ) {
			$this->log[] = array( 'get_col', (string) $query );
			$keys        = array();
			foreach ( $this->touch_rows as $row ) {
				if ( isset( $row['integration'] ) && '' !== (string) $row['integration'] ) {
					$keys[ (string) $row['integration'] ] = true;
				}
			}
			$keys = array_keys( $keys );
			sort( $keys );
			return $keys;
		}

		public function get_row( $query, $output = null ) {
			$this->log[] = array( 'get_row', (string) $query );
			return null;
		}

		public function query( $query ) {
			$this->log[] = array( 'query', is_array( $query ) ? (string) ( $query['sql'] ?? '' ) : (string) $query );
			return 0;
		}

		public function insert( $table, $data, $format = null ) {
			$this->log[] = array( 'insert', (string) $table );
			return 1;
		}

		public function update( $table, $data, $where, $format = null, $where_format = null ) {
			$this->log[] = array( 'update', (string) $table );
			return 1;
		}

		public function delete( $table, $where, $where_format = null ) {
			$this->log[] = array( 'delete', (string) $table );
			return 1;
		}

		public function replace( $table, $data, $format = null ) {
			$this->log[] = array( 'replace', (string) $table );
			return 1;
		}

		/**
		 * Seeded touch rows, newest id first, narrowed by the attribution-status clause when present.
		 *
		 * @param string $query SQL.
		 * @return array<int,array<string,mixed>>
		 */
		private function matching_rows( string $query ): array {
			$rows = $this->touch_rows;
			usort( $rows, static fn( $a, $b ) => (int) $b['id'] <=> (int) $a['id'] );
			$has    = "( touch_source IS NOT NULL AND touch_source <> '' )";
			$med    = "( ( touch_medium IS NOT NULL AND touch_medium <> '' ) OR ( touch_campaign IS NOT NULL AND touch_campaign <> '' ) )";
			$status = '';
			if ( false !== strpos( $query, "( ( {$has} AND NOT {$med} ) OR ( NOT {$has} AND {$med} ) )" ) ) {
				$status = 'partial';
			} elseif ( false !== strpos( $query, "( {$has} AND {$med} )" ) ) {
				$status = 'attributed';
			} elseif ( false !== strpos( $query, "( NOT {$has} AND NOT {$med} )" ) ) {
				$status = 'unattributed';
			}
			if ( '' === $status ) {
				return $rows;
			}
			return array_values(
				array_filter(
					$rows,
					static fn( $r ) => \CLICUTCL\Admin\Conversions_Query::status_for( $r ) === $status
				)
			);
		}
	}

	/**
	 * Setup and recorder helpers.
	 */
	final class Services_Test {
		/**
		 * Fresh globals and a recording `$wpdb`.
		 *
		 * @return Services_Test_Wpdb
		 */
		public static function reset(): Services_Test_Wpdb {
			$GLOBALS['clicktrail_test_options']             = array();
			$GLOBALS['clicktrail_test_transients']          = array();
			$GLOBALS['clicktrail_test_update_option_calls'] = array();
			$GLOBALS['ct_services_hooks']                   = array();
			$GLOBALS['ct_services_option_reads']            = array();
			$GLOBALS['ct_services_remote_calls']            = array();
			$GLOBALS['clicktrail_test_current_user_can']    = false;
			$GLOBALS['clicktrail_test_current_user_id']     = 0;
			$GLOBALS['clicktrail_test_doing_cron']          = false;
			$GLOBALS['wpdb']                                = new Services_Test_Wpdb();
			return $GLOBALS['wpdb'];
		}

		/**
		 * Options and transients as they are now.
		 *
		 * @return array{options:array,transients:array}
		 */
		public static function snapshot(): array {
			return array(
				'options'    => $GLOBALS['clicktrail_test_options'] ?? array(),
				'transients' => $GLOBALS['clicktrail_test_transients'] ?? array(),
			);
		}

		/**
		 * Option and transient names whose value changed, appeared or disappeared since `$before`, plus
		 * every update_option() call.
		 *
		 * @param array{options:array,transients:array} $before Snapshot.
		 * @return array{options:string[],transients:string[]}
		 */
		public static function writes( array $before ): array {
			$after = self::snapshot();
			$out   = array();
			foreach ( array( 'options', 'transients' ) as $store ) {
				$names = array();
				foreach ( array_unique( array_merge( array_keys( $before[ $store ] ), array_keys( $after[ $store ] ) ) ) as $name ) {
					if ( ! array_key_exists( $name, $before[ $store ] ) || ! array_key_exists( $name, $after[ $store ] ) || $before[ $store ][ $name ] !== $after[ $store ][ $name ] ) {
						$names[] = (string) $name;
					}
				}
				$out[ $store ] = $names;
			}
			$out['options'] = array_values( array_unique( array_merge( $out['options'], $GLOBALS['clicktrail_test_update_option_calls'] ?? array() ) ) );
			sort( $out['options'] );
			sort( $out['transients'] );
			return $out;
		}

		/**
		 * Declare surface doubles under the production names `Surfaces::SURFACES` lists. Each records its
		 * register() calls in `$GLOBALS['ct_services_registered']`; a name in `$throwing` throws instead.
		 *
		 * @param string[] $throwing Class names whose register() throws a message with a path and an IP.
		 * @return void
		 */
		public static function declare_surface_doubles( array $throwing = array() ): void {
			$GLOBALS['ct_services_registered'] = array();
			$GLOBALS['ct_services_throwing']   = $throwing;
			$body                              = 'public static function register(): void { $GLOBALS["ct_services_registered"][] = static::class; if ( in_array( static::class, $GLOBALS["ct_services_throwing"], true ) ) { throw new \\RuntimeException( "boot failed in /home/site/public_html/wp-content/x.php from 203.0.113.5" ); } }';
			eval( 'namespace CLICUTCL\\Abilities; class Registrar { ' . $body . ' }' );
			eval( 'namespace CLICUTCL\\CLI; class Commands { ' . $body . ' }' );
		}
	}
}
