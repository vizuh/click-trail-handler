<?php
/**
 * Attribution Provider
 *
 * Checks consent and retrieves attribution data for forms and other integrations.
 *
 * @package ClickTrail
 */

namespace CLICUTCL\Core;

use CLICUTCL\Settings\Attribution_Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Attribution_Provider
 */
class Attribution_Provider {

	/**
	 * Legacy-to-canonical attribution field aliases.
	 *
	 * @var array<string,string>
	 */
	private const FIELD_ALIASES = array(
		'_fbc'                  => 'fbc',
		'_fbp'                  => 'fbp',
		'_ttp'                  => 'ttp',
		'sc_click_id'           => 'sccid',
		'ft_sc_click_id'        => 'ft_sccid',
		'lt_sc_click_id'        => 'lt_sccid',
		'first_touch_timestamp' => 'ft_touch_timestamp',
		'last_touch_timestamp'  => 'lt_touch_timestamp',
		'first_landing_page'    => 'ft_landing_page',
		'last_landing_page'     => 'lt_landing_page',
	);

	/**
	 * Touch-level campaign fields.
	 *
	 * @var string[]
	 */
	private const TOUCH_FIELDS = array(
		'source',
		'medium',
		'campaign',
		'term',
		'content',
		'utm_id',
		'utm_source_platform',
		'utm_creative_format',
		'utm_marketing_tactic',
		'channel',
	);

	/**
	 * Canonical click ID fields.
	 *
	 * @var string[]
	 */
	private const CLICK_ID_FIELDS = array(
		'gclid',
		'fbclid',
		'msclkid',
		'ttclid',
		'wbraid',
		'gbraid',
		'twclid',
		'li_fat_id',
		'sccid',
		'epik',
		'rdt_cid',
		'pin_cid',
		'snap_cid',
		'mc_cid',
		'mc_eid',
		'dclid',
	);

	/**
	 * Paid markers: captured and mapped like click IDs, but never a click ID for adapters or selection.
	 *
	 * @var string[]
	 */
	private const PAID_MARKER_FIELDS = array(
		'gad_source',
		'gad_campaignid',
		'oppref',
	);

	/**
	 * Legacy click ID aliases that we still read and populate.
	 *
	 * @var string[]
	 */
	private const CLICK_ID_FIELD_ALIASES = array(
		'sc_click_id',
	);

	/**
	 * Browser-side platform identifiers kept at the top level.
	 *
	 * @var string[]
	 */
	private const BROWSER_IDENTIFIER_FIELDS = array(
		'fbc',
		'fbp',
		'ttp',
		'li_gc',
		'ga_client_id',
		'ga_session_id',
		'ga_session_number',
	);

	/**
	 * Query parameter names removed from stored landing pages and referrers.
	 *
	 * Matched case-insensitively as the whole name or as an `_<word>` suffix. Mirrored by
	 * DEFAULT_SENSITIVE_QUERY_KEYS in assets/js/clicutcl-attribution.js.
	 *
	 * @var string[]
	 */
	private const SENSITIVE_QUERY_KEYS = array(
		'email',
		'e-mail',
		'mail',
		'phone',
		'tel',
		'mobile',
		'token',
		'access_token',
		'id_token',
		'auth',
		'password',
		'pass',
		'pwd',
		'secret',
		'key',
		'api_key',
		'apikey',
		'code',
		'otp',
		'session',
		'sessionid',
		'sid',
		'signature',
		'sig',
		'nonce',
		'ssn',
		'card',
		'iban',
	);

	/**
	 * Stored values that hold a URL and must not carry sensitive query parameters.
	 *
	 * @var string[]
	 */
	private const URL_VALUE_FIELDS = array(
		'ft_landing_page',
		'lt_landing_page',
		'ft_referrer',
		'lt_referrer',
	);

	/**
	 * Payment and hosted-checkout hosts whose referrals are not a traffic source.
	 *
	 * Matched as the host itself or any subdomain of it, like same-site referrers.
	 *
	 * @var string[]
	 */
	private const IGNORED_REFERRER_HOSTS = array(
		'paypal.com',
		'stripe.com',
		'mollie.com',
		'squareup.com',
		'square.link',
		'klarna.com',
		'adyen.com',
		'checkout.com',
		'mercadopago.com',
		'mercadopago.com.br',
		'pagseguro.uol.com.br',
	);

	/**
	 * Retrieve the current attribution payload (flattened).
	 *
	 * @return array The attribution data array, empty if none or no consent.
	 */
	public static function get_payload() {
		if ( ! self::should_populate() ) {
			return array();
		}

		// Canonical cookie first, like the browser runtime; `ct_attribution` is the legacy name.
		$keys = array( 'attribution', 'ct_attribution' );
		$data = array();

		foreach ( $keys as $key ) {
			if ( isset( $_COOKIE[ $key ] ) ) {
				// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON string is decoded and then sanitized.
				$cookie_value = wp_unslash( $_COOKIE[ $key ] );
				$decoded      = json_decode( $cookie_value, true );
				if ( is_array( $decoded ) && JSON_ERROR_NONE === json_last_error() ) {
					$data = $decoded;
					break;
				}
			}
		}

		if ( empty( $data ) ) {
			return array();
		}

		$sanitized = self::sanitize( $data );

		// visitor_id and session_id live in separate cookies — merge them into
		// the payload so every form adapter persists them as entry meta.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( ! empty( $_COOKIE['ct_visitor_id'] ) && is_scalar( $_COOKIE['ct_visitor_id'] ) ) {
			$visitor_id = sanitize_text_field( wp_unslash( $_COOKIE['ct_visitor_id'] ) );
			if ( '' !== $visitor_id ) {
				$sanitized['visitor_id'] = $visitor_id;
			}
		}

		$session = self::get_session();
		if ( ! empty( $session['session_id'] ) ) {
			$sanitized['session_id'] = $session['session_id'];
		}

		return $sanitized;
	}

	/**
	 * Check if attribution fields should be populated based on consent settings.
	 *
	 * @return bool
	 */
	public static function should_populate() {
		$require_consent = false; // Default: no consent gate unless Consent Mode is explicitly enabled.
		$cookie_name     = 'ct_consent';

		if ( class_exists( 'CLICUTCL\\Modules\\Consent_Mode\\Consent_Mode_Settings' ) ) {
			$consent_settings = new \CLICUTCL\Modules\Consent_Mode\Consent_Mode_Settings();
			if ( $consent_settings->is_consent_mode_enabled() ) {
				$require_consent = $consent_settings->is_consent_required_for_request();
				$cookie_name     = $consent_settings->get_cookie_name();
			}
		}

		if ( ! $require_consent ) {
			return true;
		}

		// Check consent cookie.
		if ( isset( $_COOKIE[ $cookie_name ] ) ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$consent_json = wp_unslash( $_COOKIE[ $cookie_name ] );
			$normalized   = strtolower( trim( (string) $consent_json ) );
			if ( in_array( $normalized, array( 'granted', '1', 'true', 'yes' ), true ) ) {
				return true;
			}
			if ( in_array( $normalized, array( 'denied', '0', 'false', 'no' ), true ) ) {
				return false;
			}
			$consent = json_decode( $consent_json, true );

			return isset( $consent['marketing'] ) && $consent['marketing'];
		}

		return false; // Consent required but not found.
	}

	/**
	 * Sanitize attribution data.
	 *
	 * @param array $data Raw data.
	 * @return array Sanitized data.
	 */
	public static function sanitize( $data ) {
		if ( ! is_array( $data ) ) {
			return array();
		}

		$sanitized = array();

		foreach ( $data as $key => $value ) {
			$meta_key = self::canonicalize_field_key( $key );
			if ( '' === $meta_key ) {
				continue;
			}

			if ( array_key_exists( $meta_key, $sanitized ) && sanitize_key( $key ) !== $meta_key ) {
				continue;
			}

			if ( in_array( $meta_key, array( 'session_count', 'session_number' ), true ) ) {
				$sanitized[ $meta_key ] = absint( $value );
				continue;
			}

			// Handle simple values only; no nested arrays expected in flattened payload.
			if ( is_scalar( $value ) ) {
				// Cookies written by older versions may hold a raw query string; redact before sanitizing strips encoded octets.
				if ( in_array( $meta_key, self::URL_VALUE_FIELDS, true ) ) {
					$value = self::redact_sensitive_query( (string) $value );
				}
				$clean = sanitize_text_field( $value );
				// Reject unsubstituted ad-platform dynamic parameter macros, e.g.
				// Facebook {{campaign.name}}, {{adset.name}}, {{ad.name}}, etc.
				// These appear literally in URLs when not served through the ad platform.
				if ( preg_match( '/^\{\{.+\}\}$/', $clean ) ) {
					continue;
				}
				if ( strlen( $clean ) > 255 ) {
					$clean = substr( $clean, 0, 255 );
				}
				$sanitized[ $meta_key ] = $clean;
			}
		}

		$sanitized = self::normalize_click_ids( $sanitized );

		if ( ! empty( $sanitized['sccid'] ) ) {
			$sanitized['sc_click_id'] = $sanitized['sccid'];
		}
		if ( ! empty( $sanitized['ft_sccid'] ) ) {
			$sanitized['ft_sc_click_id'] = $sanitized['ft_sccid'];
		}
		if ( ! empty( $sanitized['lt_sccid'] ) ) {
			$sanitized['lt_sc_click_id'] = $sanitized['lt_sccid'];
		}

		return $sanitized;
	}

	/**
	 * Get field list for mapping.
	 *
	 * @return array Array of field keys to look for.
	 */
	public static function get_field_mapping() {
		$fields = array();

		foreach ( self::TOUCH_FIELDS as $field ) {
			$fields[] = 'ft_' . $field;
			$fields[] = 'lt_' . $field;
		}

		foreach ( self::CLICK_ID_FIELDS as $field ) {
			$fields[] = 'ft_' . $field;
			$fields[] = 'lt_' . $field;
		}

		foreach ( array_merge( self::PAID_MARKER_FIELDS, self::CLICK_ID_FIELD_ALIASES ) as $field ) {
			$fields[] = 'ft_' . $field;
			$fields[] = 'lt_' . $field;
		}

		return array_merge(
			$fields,
			self::CLICK_ID_FIELDS,
			self::PAID_MARKER_FIELDS,
			self::CLICK_ID_FIELD_ALIASES,
			self::BROWSER_IDENTIFIER_FIELDS,
			array(
				'ft_landing_page',
				'lt_landing_page',
				'ft_touch_timestamp',
				'lt_touch_timestamp',
				'ft_referrer',
				'lt_referrer',
				'session_count',
				'session_number',
				'visitor_id',
				'session_id',
				'trail_id',
				'attribution_selected_click_id',
				'attribution_selected_click_id_reason',
			)
		);
	}

	/**
	 * Retrieve the current session state from the ct_session cookie.
	 *
	 * @return array Session data (session_id, session_number, session_started_at, last_activity_at), empty if unavailable.
	 */
	public static function get_session() {
		if ( ! self::should_populate() ) {
			return array();
		}

		if ( ! isset( $_COOKIE['ct_session'] ) ) {
			return array();
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON decoded and sanitized below.
		$raw     = wp_unslash( $_COOKIE['ct_session'] );
		$decoded = json_decode( $raw, true );

		if ( ! is_array( $decoded ) || JSON_ERROR_NONE !== json_last_error() ) {
			return array();
		}

		$sanitized = array();

		if ( ! empty( $decoded['session_id'] ) && is_scalar( $decoded['session_id'] ) ) {
			$sanitized['session_id'] = sanitize_text_field( (string) $decoded['session_id'] );
		}

		if ( isset( $decoded['session_number'] ) ) {
			$sanitized['session_number'] = absint( $decoded['session_number'] );
			$sanitized['session_count']  = $sanitized['session_number']; // Backward compat.
		}

		if ( isset( $decoded['session_started_at'] ) && is_numeric( $decoded['session_started_at'] ) ) {
			$sanitized['session_started_at'] = absint( $decoded['session_started_at'] );
		}

		if ( isset( $decoded['last_activity_at'] ) && is_numeric( $decoded['last_activity_at'] ) ) {
			$sanitized['last_activity_at'] = absint( $decoded['last_activity_at'] );
		}

		return $sanitized;
	}

	/**
	 * Get touch-level campaign fields without prefixes.
	 *
	 * @return string[]
	 */
	public static function get_touch_fields() {
		return self::TOUCH_FIELDS;
	}

	/**
	 * Get canonical click ID fields without prefixes.
	 *
	 * @return string[]
	 */
	public static function get_click_id_fields() {
		return self::CLICK_ID_FIELDS;
	}

	/**
	 * Get browser identifier fields that stay at the top level.
	 *
	 * @return string[]
	 */
	public static function get_browser_identifier_fields() {
		return self::BROWSER_IDENTIFIER_FIELDS;
	}

	/**
	 * Form-only keys derived at submit time from the cookie, never stored in it (#259).
	 *
	 * Deliberately not part of `get_field_mapping()`: order meta, privacy erasers and the GTM
	 * starter kit keep their key set. Form adapters accept `ct_<key>` for these as ClickTrail fields.
	 *
	 * @return string[]
	 */
	public static function get_derived_form_keys() {
		return array( 'channel', 'source_summary' );
	}

	/**
	 * Get field alias mapping for legacy compatibility.
	 *
	 * @return array<string,string>
	 */
	public static function get_field_alias_mapping() {
		return self::FIELD_ALIASES;
	}

	/**
	 * Get referrer hosts the attribution script must not treat as a touch.
	 *
	 * @return string[] Normalized hostnames (lowercase, no scheme, path, port or leading `www.`).
	 */
	public static function get_ignored_referrer_hosts() {
		/**
		 * Filter the referrer hosts that never update first- or last-touch attribution.
		 *
		 * A referrer on one of these hosts, or on any of their subdomains, is
		 * treated like a same-site referrer. Add issuer 3-D Secure or other
		 * hosted-checkout hostnames your store redirects through.
		 *
		 * @since 1.11.0
		 *
		 * @param string[] $hosts Hostnames, for example `paypal.com`.
		 */
		$hosts = apply_filters( 'clicutcl_ignored_referrer_hosts', self::IGNORED_REFERRER_HOSTS );

		$normalized = array();
		foreach ( (array) $hosts as $host ) {
			if ( ! is_string( $host ) ) {
				continue;
			}

			$host = strtolower( trim( $host ) );
			if ( false !== strpos( $host, '/' ) ) {
				$host = (string) wp_parse_url( false === strpos( $host, '://' ) ? 'https://' . $host : $host, PHP_URL_HOST );
			}

			$host = preg_replace( '/^www\./', '', rtrim( $host, '.' ) );
			if ( preg_match( '/^[a-z0-9-]+(\.[a-z0-9-]+)+$/', $host ) ) {
				$normalized[ $host ] = $host;
			}
		}

		return array_values( $normalized );
	}

	/**
	 * Get the query parameter names removed from stored landing pages and referrers.
	 *
	 * @return string[] Lowercase names; each also matches as an `_<name>` suffix.
	 */
	public static function get_sensitive_query_keys() {
		/**
		 * Filter the query parameter names removed before a landing page or referrer is stored.
		 *
		 * A parameter is removed when its lowercased name equals an entry or ends with
		 * `_<entry>`, so `email` also removes `user_email`. `utm_*` parameters and captured
		 * click IDs are never removed, whatever this list says.
		 *
		 * @since 1.14.0
		 *
		 * @param string[] $keys Parameter names, for example `email`.
		 */
		$keys = apply_filters( 'clicutcl_sensitive_query_keys', self::SENSITIVE_QUERY_KEYS );

		$normalized = array();
		foreach ( (array) $keys as $key ) {
			if ( ! is_string( $key ) ) {
				continue;
			}

			$key = strtolower( trim( $key ) );
			if ( '' !== $key ) {
				$normalized[ $key ] = $key;
			}
		}

		return array_values( $normalized );
	}

	/**
	 * Remove sensitive query parameters and the fragment from a stored URL.
	 *
	 * Kept parameters keep their order and encoding; the `?` is dropped when none remain.
	 *
	 * @param string $url Landing page or referrer URL.
	 * @return string
	 */
	public static function redact_sensitive_query( $url ) {
		$url      = (string) $url;
		$hash_at  = strpos( $url, '#' );
		$url      = false === $hash_at ? $url : substr( $url, 0, $hash_at );
		$query_at = strpos( $url, '?' );
		if ( false === $query_at ) {
			return $url;
		}

		$sensitive = self::get_sensitive_query_keys();
		$kept      = array();
		foreach ( explode( '&', substr( $url, $query_at + 1 ) ) as $pair ) {
			$name = strtolower( trim( rawurldecode( str_replace( '+', ' ', explode( '=', $pair, 2 )[0] ) ) ) );
			if ( ! self::is_protected_query_key( $name ) && self::matches_sensitive_key( $name, $sensitive ) ) {
				continue;
			}
			$kept[] = $pair;
		}

		return substr( $url, 0, $query_at ) . ( $kept ? '?' . implode( '&', $kept ) : '' );
	}

	/**
	 * Redact the landing page and referrer values of an attribution payload, flat or nested under
	 * `first_touch` / `last_touch`. Other fields and the payload shape are left as they are.
	 *
	 * @param array $data Attribution payload.
	 * @return array
	 */
	public static function redact_url_fields( array $data ) {
		foreach ( array_merge( self::URL_VALUE_FIELDS, array( 'first_landing_page', 'landing_page', 'referrer' ) ) as $key ) {
			if ( isset( $data[ $key ] ) && is_scalar( $data[ $key ] ) ) {
				$data[ $key ] = self::redact_sensitive_query( (string) $data[ $key ] );
			}
		}
		foreach ( array( 'first_touch', 'last_touch' ) as $touch ) {
			if ( isset( $data[ $touch ] ) && is_array( $data[ $touch ] ) ) {
				$data[ $touch ] = self::redact_url_fields( $data[ $touch ] );
			}
		}

		return $data;
	}

	/**
	 * Whether a lowercased query parameter name is an attribution parameter that is always kept.
	 *
	 * @param string $name Lowercased parameter name.
	 * @return bool
	 */
	private static function is_protected_query_key( $name ) {
		return 0 === strpos( $name, 'utm_' )
			|| in_array( $name, self::CLICK_ID_FIELDS, true )
			|| in_array( $name, self::PAID_MARKER_FIELDS, true )
			|| in_array( $name, self::CLICK_ID_FIELD_ALIASES, true );
	}

	/**
	 * Whether a lowercased name equals a sensitive key or ends with `_<key>`.
	 *
	 * @param string   $name      Lowercased parameter name.
	 * @param string[] $sensitive Sensitive keys.
	 * @return bool
	 */
	private static function matches_sensitive_key( $name, array $sensitive ) {
		foreach ( $sensitive as $key ) {
			if ( $name === $key || str_ends_with( $name, '_' . $key ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Normalize a raw field key to the canonical attribution schema.
	 *
	 * @param string $key Raw field key.
	 * @return string
	 */
	private static function canonicalize_field_key( $key ) {
		$meta_key = sanitize_key( $key );
		if ( '' === $meta_key ) {
			return '';
		}

		return self::FIELD_ALIASES[ $meta_key ] ?? $meta_key;
	}

	/**
	 * Set canonical top-level click IDs: last touch wins, first touch only fills an empty value.
	 *
	 * @param array $data Sanitized attribution data.
	 * @return array
	 */
	private static function normalize_click_ids( array $data ) {
		foreach ( array_merge( self::CLICK_ID_FIELDS, self::PAID_MARKER_FIELDS ) as $field ) {
			// Last touch wins so a returning visitor's new click replaces the first visit's copy.
			if ( ! empty( $data[ 'lt_' . $field ] ) ) {
				$data[ $field ] = $data[ 'lt_' . $field ];
			} elseif ( empty( $data[ $field ] ) && ! empty( $data[ 'ft_' . $field ] ) ) {
				$data[ $field ] = $data[ 'ft_' . $field ];
			}
		}

		return $data;
	}
}
