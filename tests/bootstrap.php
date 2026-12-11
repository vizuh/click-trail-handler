<?php
/**
 * PHPUnit bootstrap.
 *
 * Loads the project autoloader and stubs the small set of WordPress functions
 * used by classes under test, so unit tests can run without a full WP install.
 *
 * @package ClickTrail
 */

// phpcs:disable WordPress.Files.FileName, WordPress.NamingConventions

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}

if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
	define( 'MINUTE_IN_SECONDS', 60 );
}

if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
	define( 'HOUR_IN_SECONDS', 3600 );
}

if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'DAY_IN_SECONDS', 86400 );
}

if ( ! function_exists( 'apply_filters' ) ) {
	/**
	 * Filter stub for tests: runs `$GLOBALS['clicktrail_test_filters'][ $tag ]`
	 * when a test registered one, otherwise returns the value unchanged.
	 *
	 * @param string $tag     Filter tag.
	 * @param mixed  $value   Value to filter.
	 * @param mixed  ...$args Extra filter arguments.
	 * @return mixed
	 */
	function apply_filters( $tag, $value, ...$args ) {
		$callback = $GLOBALS['clicktrail_test_filters'][ $tag ] ?? null;
		return is_callable( $callback ) ? $callback( $value, ...$args ) : $value;
	}
}

if ( ! function_exists( 'sanitize_text_field' ) ) {
	/**
	 * Trim and strip control chars; mirrors core's basic shape.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	function sanitize_text_field( $value ) {
		$s = (string) $value;
		$s = preg_replace( '/[\x00-\x1F\x7F]/', '', $s );
		if ( ! empty( $GLOBALS['clicktrail_test_strip_octets'] ) ) {
			// Core also strips percent-encoded octets; opt-in so only tests that care pay for it.
			$s = preg_replace( '/%[a-f0-9]{2}/i', '', $s );
		}
		if ( ! empty( $GLOBALS['clicktrail_test_strip_tags'] ) ) {
			// Core strips <...> spans and collapses whitespace runs; opt-in like the octet stripping.
			$s = preg_replace( '/<[^>]*>/', '', $s );
			$s = preg_replace( '/ {2,}/', ' ', $s );
		}
		return trim( $s );
	}
}

if ( ! function_exists( 'sanitize_key' ) ) {
	function sanitize_key( $value ) {
		return strtolower( preg_replace( '/[^a-z0-9_\-]/', '', (string) $value ) );
	}
}

if ( ! function_exists( 'wp_rand' ) ) {
	function wp_rand( $min = 0, $max = 0 ) {
		return random_int( (int) $min, $max > 0 ? (int) $max : PHP_INT_MAX );
	}
}

if ( ! function_exists( 'sanitize_email' ) ) {
	function sanitize_email( $value ) {
		$value = trim( (string) $value );
		return false !== filter_var( $value, FILTER_VALIDATE_EMAIL ) ? $value : '';
	}
}

if ( ! function_exists( 'is_email' ) ) {
	function is_email( $value ) {
		return false !== filter_var( (string) $value, FILTER_VALIDATE_EMAIL ) ? (string) $value : false;
	}
}

if ( ! function_exists( 'absint' ) ) {
	function absint( $value ) {
		return abs( (int) $value );
	}
}

if ( ! function_exists( 'wp_unslash' ) ) {
	function wp_unslash( $value ) {
		if ( ! empty( $GLOBALS['clicktrail_test_real_unslash'] ) ) {
			// Opt-in: mirror core, which strips one level of slashes recursively.
			return is_array( $value ) ? array_map( 'wp_unslash', $value ) : ( is_string( $value ) ? stripslashes( $value ) : $value );
		}
		return $value;
	}
}

if ( ! function_exists( '__' ) ) {
	/**
	 * Translation passthrough stub for tests.
	 *
	 * @param string $text   Text.
	 * @param string $domain Text domain (unused).
	 * @return string
	 */
	function __( $text, $domain = 'default' ) { // phpcs:ignore WordPress.WP.I18n.MissingTranslatorsComment, Universal.NamingConventions.UnderscoreName -- Stubbing WP core i18n function.
		return $text;
	}
}

if ( ! function_exists( 'current_user_can' ) ) {
	/**
	 * Capability check stub; tests flip this via the global override.
	 *
	 * @param string $capability Capability.
	 * @return bool
	 */
	function current_user_can( $capability ) {
		return (bool) ( $GLOBALS['clicktrail_test_current_user_can'] ?? false );
	}
}

if ( ! function_exists( 'wp_verify_nonce' ) ) {
	/**
	 * Nonce verification stub; tests flip this via the global override.
	 *
	 * @param string $nonce  Nonce.
	 * @param string $action Action.
	 * @return bool
	 */
	function wp_verify_nonce( $nonce, $action = -1 ) {
		return (bool) ( $GLOBALS['clicktrail_test_wp_verify_nonce'] ?? false );
	}
}

if ( ! function_exists( 'add_action' ) ) {
	function add_action( $tag, $callback, $priority = 10, $accepted_args = 1 ) {
		return true;
	}
}

if ( ! function_exists( 'do_action' ) ) {
	function do_action( $tag, ...$args ) {
		$GLOBALS['clicktrail_test_actions'][] = array(
			'tag'  => $tag,
			'args' => $args,
		);
	}
}

if ( ! function_exists( 'get_option' ) ) {
	function get_option( $option, $default = false ) { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.defaultFound -- Mirrors WordPress core get_option() signature.
		return $GLOBALS['clicktrail_test_options'][ $option ] ?? $default;
	}
}

if ( ! function_exists( 'add_option' ) ) {
	/**
	 * Option stub honoring core's uniqueness contract: false when the row exists.
	 */
	function add_option( $option, $value = '', $deprecated = '', $autoload = 'yes' ) {
		if ( isset( $GLOBALS['clicktrail_test_options'][ $option ] ) ) {
			return false;
		}
		$GLOBALS['clicktrail_test_options'][ $option ] = $value;
		return true;
	}
}

if ( ! function_exists( 'delete_option' ) ) {
	function delete_option( $option ) {
		if ( ! isset( $GLOBALS['clicktrail_test_options'][ $option ] ) ) {
			return false;
		}
		unset( $GLOBALS['clicktrail_test_options'][ $option ] );
		return true;
	}
}

if ( ! function_exists( 'wp_cache_get' ) ) {
	/**
	 * Reads only values claimed through the `wp_cache_add` stub; `wp_cache_set` stays inert.
	 */
	function wp_cache_get( $key, $group = '', $force = false, &$found = null ) {
		$found = isset( $GLOBALS['clicktrail_test_cache'][ $group ][ $key ] );
		return $found ? $GLOBALS['clicktrail_test_cache'][ $group ][ $key ] : false;
	}
}

if ( ! function_exists( 'wp_generate_uuid4' ) ) {
	function wp_generate_uuid4() {
		return uniqid( 'uuid-', true );
	}
}

if ( ! function_exists( 'wp_cache_set' ) ) {
	function wp_cache_set( $key, $value, $group = '', $expire = 0 ) {
		return true;
	}
}

if ( ! function_exists( 'wp_cache_add' ) ) {
	/**
	 * Atomic-claim stub: false when the key is already held in the group.
	 */
	function wp_cache_add( $key, $data, $group = '', $expire = 0 ) {
		if ( isset( $GLOBALS['clicktrail_test_cache'][ $group ][ $key ] ) ) {
			return false;
		}
		$GLOBALS['clicktrail_test_cache'][ $group ][ $key ] = $data;
		return true;
	}
}

if ( ! function_exists( 'wp_cache_delete' ) ) {
	function wp_cache_delete( $key, $group = '' ) {
		if ( ! isset( $GLOBALS['clicktrail_test_cache'][ $group ][ $key ] ) ) {
			return false;
		}
		unset( $GLOBALS['clicktrail_test_cache'][ $group ][ $key ] );
		return true;
	}
}

if ( ! function_exists( 'get_current_blog_id' ) ) {
	function get_current_blog_id() {
		return (int) ( $GLOBALS['clicktrail_test_blog_id'] ?? 1 );
	}
}

if ( ! function_exists( 'home_url' ) ) {
	function home_url( $path = '' ) {
		$base = (string) ( $GLOBALS['clicktrail_test_home_url'] ?? 'https://example.test' );
		return $base . $path;
	}
}

if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $url, $component = -1 ) {
		return parse_url( $url, $component ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Stubbing WP core wrapper for tests.
	}
}

if ( ! function_exists( 'wp_json_encode' ) ) {
	function wp_json_encode( $data, $options = 0, $depth = 512 ) {
		return json_encode( $data, $options, $depth ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Stubbing WP core wrapper for tests.
	}
}

if ( ! function_exists( 'wp_salt' ) ) {
	function wp_salt( $scheme = 'auth' ) {
		return $GLOBALS['clicktrail_test_wp_salt'] ?? 'test-salt-' . $scheme;
	}
}

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		private string $code;
		private $data;

		public function __construct( string $code, string $message = '', $data = '' ) {
			$this->code = $code;
			$this->data = $data;
		}

		public function get_error_data() {
			return $this->data;
		}

		public function get_error_code(): string {
			return $this->code;
		}
	}
}

if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( $value ) {
		return $value instanceof WP_Error;
	}
}

if ( ! class_exists( 'WP_REST_Controller' ) ) {
	class WP_REST_Controller {
		protected $namespace;
		protected $rest_base;
	}
}

if ( ! class_exists( 'WP_REST_Request' ) ) {
	class WP_REST_Request implements \ArrayAccess {
		private array $headers;
		private string $body;
		private string $route;
		private array $params;

		public function __construct( array $headers, string $body, string $route = '/clicutcl/v2/webhooks/test', array $params = array() ) {
			$this->headers = array_change_key_case( $headers, CASE_LOWER );
			$this->body    = $body;
			$this->route   = $route;
			$this->params  = $params;
		}

		public function get_header( string $name ): string {
			return (string) ( $this->headers[ strtolower( $name ) ] ?? '' );
		}

		public function get_body(): string {
			return $this->body;
		}

		public function get_route(): string {
			return $this->route;
		}

		public function get_method(): string {
			return 'POST';
		}

		public function get_json_params() {
			$decoded = json_decode( $this->body, true );
			return is_array( $decoded ) ? $decoded : null;
		}

		public function get_param( string $key ) {
			if ( array_key_exists( $key, $this->params ) ) {
				return $this->params[ $key ];
			}
			$body = $this->get_json_params();
			return is_array( $body ) && array_key_exists( $key, $body ) ? $body[ $key ] : '';
		}

		public function offsetExists( $offset ): bool {
			return isset( $this->params[ $offset ] );
		}

		public function offsetGet( $offset ): mixed {
			return $this->params[ $offset ] ?? '';
		}

		public function offsetSet( $offset, $value ): void {
			if ( null === $offset ) {
				$this->params[] = $value;
			} else {
				$this->params[ $offset ] = $value;
			}
		}

		public function offsetUnset( $offset ): void {
			unset( $this->params[ $offset ] );
		}
	}
}

if ( ! function_exists( 'wp_using_ext_object_cache' ) ) {
	function wp_using_ext_object_cache() {
		return (bool) ( $GLOBALS['clicktrail_test_ext_object_cache'] ?? false );
	}
}

if ( ! function_exists( 'get_transient' ) ) {
	function get_transient( $key ) {
		return $GLOBALS['clicktrail_test_transients'][ $key ] ?? false;
	}
}

if ( ! function_exists( 'set_transient' ) ) {
	function set_transient( $key, $value ) {
		$GLOBALS['clicktrail_test_transients'][ $key ] = $value;
		return true;
	}
}

if ( ! function_exists( 'delete_transient' ) ) {
	function delete_transient( $key ) {
		$existed = isset( $GLOBALS['clicktrail_test_transients'][ $key ] );
		unset( $GLOBALS['clicktrail_test_transients'][ $key ] );
		return $existed;
	}
}

// Core functions the application services (includes/Services/) call. Each is guarded and driven by a
// `$GLOBALS['clicktrail_test_*']` value; the global names match the ones existing tests already use.

if ( ! function_exists( 'get_bloginfo' ) ) {
	function get_bloginfo( $show = '', $filter = 'raw' ) {
		return 'version' === $show ? (string) ( $GLOBALS['clicktrail_test_wp_version'] ?? '6.8' ) : '';
	}
}

if ( ! function_exists( 'is_multisite' ) ) {
	function is_multisite() {
		return ! empty( $GLOBALS['clicktrail_test_is_multisite'] );
	}
}

if ( ! function_exists( 'wp_next_scheduled' ) ) {
	function wp_next_scheduled( $hook, $args = array() ) {
		return $GLOBALS['clicktrail_test_cron'][ $hook ] ?? false;
	}
}

if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	/**
	 * Mirrors core: drops script/style elements with their content, then every tag.
	 */
	function wp_strip_all_tags( $text, $remove_breaks = false ) {
		$text = preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', (string) $text );
		$text = strip_tags( (string) $text );
		if ( $remove_breaks ) {
			$text = preg_replace( '/[\r\n\t ]+/', ' ', $text );
		}
		return trim( $text );
	}
}

if ( ! function_exists( 'wp_check_invalid_utf8' ) ) {
	/**
	 * Mirrors core: valid UTF-8 is returned unchanged; invalid input is '' unless `$strip`, which
	 * drops the invalid sequences.
	 */
	function wp_check_invalid_utf8( $text, $strip = false ) {
		$text = (string) $text;
		if ( '' === $text || 1 === preg_match( '//u', $text ) ) {
			return $text;
		}
		if ( ! $strip ) {
			return '';
		}
		preg_match_all( '/[\x00-\x7F]|[\xC2-\xDF][\x80-\xBF]|\xE0[\xA0-\xBF][\x80-\xBF]|[\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}|\xED[\x80-\x9F][\x80-\xBF]|\xF0[\x90-\xBF][\x80-\xBF]{2}|[\xF1-\xF3][\x80-\xBF]{3}|\xF4[\x80-\x8F][\x80-\xBF]{2}/', $text, $valid );
		return implode( '', $valid[0] );
	}
}

if ( ! function_exists( 'wp_date' ) ) {
	function wp_date( $format, $timestamp = null, $timezone = null ) {
		return gmdate( (string) $format, null === $timestamp ? time() : (int) $timestamp );
	}
}

if ( ! function_exists( 'get_current_user_id' ) ) {
	function get_current_user_id() {
		return (int) ( $GLOBALS['clicktrail_test_current_user_id'] ?? 0 );
	}
}

if ( ! function_exists( 'wp_doing_cron' ) ) {
	function wp_doing_cron() {
		return (bool) ( $GLOBALS['clicktrail_test_doing_cron'] ?? false );
	}
}

// Each test file is responsible for `require_once`-ing its target classes.

if ( ! trait_exists( 'Claim_Options_Wpdb' ) ) {
	/**
	 * `$wpdb` surface Claim_Lock uses, backed by `$GLOBALS['clicktrail_test_options']`.
	 *
	 * `INSERT IGNORE` is first-writer-wins: an existing name reports 0 affected rows.
	 */
	trait Claim_Options_Wpdb {
		public function prepare( $query, ...$args ) {
			if ( 1 === count( $args ) && is_array( $args[0] ) ) {
				$args = $args[0];
			}
			return array(
				'sql'  => $query,
				'args' => $args,
			);
		}

		public function query( $q ) {
			if ( is_array( $q ) && 0 === strpos( $q['sql'], 'INSERT IGNORE' ) ) {
				if ( isset( $GLOBALS['clicktrail_test_options'][ $q['args'][0] ] ) ) {
					return 0;
				}
				$GLOBALS['clicktrail_test_options'][ $q['args'][0] ] = $q['args'][1];
				return 1;
			}
			return 0;
		}

		public function get_var( $q ) {
			if ( is_array( $q ) && 0 === strpos( $q['sql'], 'SELECT option_value' ) ) {
				return $GLOBALS['clicktrail_test_options'][ $q['args'][0] ] ?? null;
			}
			return null;
		}
	}
}
