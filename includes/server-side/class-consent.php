<?php
/**
 * Consent Helper
 *
 * @package ClickTrail
 */

namespace CLICUTCL\Server_Side;

use CLICUTCL\Consent\Snapshot_V1;
use CLICUTCL\Settings\Attribution_Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Consent
 */
class Consent {
	/**
	 * Sources the bridge writes for a state nobody chose. Must match DEFAULT_SOURCES in
	 * assets/js/clicutcl-consent-bridge.js.
	 *
	 * @var string[]
	 */
	private const DEFAULT_SOURCES = array( 'mode-default-granted', 'timeout-fallback-granted', 'timeout-fallback-denied', 'gcm-default-denied' );

	/**
	 * Sources whose grants can be defaults too, because older versions did not tell them apart. Must match
	 * UNVERIFIED_SOURCES in assets/js/clicutcl-consent-bridge.js.
	 *
	 * @var string[]
	 */
	private const UNVERIFIED_SOURCES = array( '', 'server-cookie', 'gcm-datalayer' );

	/**
	 * Get consent state from cookie.
	 *
	 * The banner cookie comes first, then the cookie the consent bridge writes for every other source. A
	 * refusal the bridge recorded wins over a grant left in the banner cookie, as it does in the browser.
	 *
	 * @return array
	 */
	public static function get_state() {
		$cookie_name = 'ct_consent';
		if ( class_exists( 'CLICUTCL\\Modules\\Consent_Mode\\Consent_Mode_Settings' ) ) {
			$settings    = new \CLICUTCL\Modules\Consent_Mode\Consent_Mode_Settings();
			$cookie_name = $settings->get_cookie_name();
		}

		$banner  = 'ct_consent_state' === $cookie_name ? null : self::read_cookie( $cookie_name );
		$bridge  = self::read_cookie( 'ct_consent_state' );
		$decided = null !== $bridge && self::is_decision( $bridge );

		// A grant nobody chose is no answer once consent is required.
		if ( ! $decided && ! empty( $bridge['marketing'] ) && self::is_required() ) {
			$bridge = null;
		}

		$data = $banner ?? $bridge;
		if ( $decided && empty( $bridge['marketing'] ) ) {
			$data = $bridge;
		}
		if ( null === $data ) {
			return array();
		}
		if ( $decided && empty( $bridge['analytics'] ) ) {
			$data['analytics'] = false;
		}

		return array(
			'marketing' => ! empty( $data['marketing'] ),
			'analytics' => ! empty( $data['analytics'] ),
		);
	}

	/**
	 * Read a consent cookie as an array, or null when it holds no readable state.
	 *
	 * @param string $name Cookie name.
	 * @return array|null
	 */
	private static function read_cookie( string $name ): ?array {
		if ( ! self::has_cookie( $name ) ) {
			return null;
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON decode below.
		$raw  = wp_unslash( $_COOKIE[ $name ] );
		$data = json_decode( $raw, true );
		if ( is_array( $data ) ) {
			return $data;
		}

		$token = strtolower( trim( $raw ) );
		if ( in_array( $token, array( 'granted', '1', 'true', 'yes' ), true ) ) {
			return array(
				'marketing' => true,
				'analytics' => true,
			);
		}
		if ( in_array( $token, array( 'denied', '0', 'false', 'no' ), true ) ) {
			return array(
				'marketing' => false,
				'analytics' => false,
			);
		}

		return null;
	}

	/**
	 * Whether `ct_consent_state` holds a decision by the visitor or the site's CMP, not a default.
	 *
	 * @param array $data Decoded cookie.
	 * @return bool
	 */
	private static function is_decision( array $data ): bool {
		$source = $data['source'] ?? '';
		// The bridge once stored another tab's state as `storage:<source>`, repeating the prefix.
		$source = is_string( $source ) ? (string) preg_replace( '/^(?:storage:)+/', '', $source ) : '';

		if ( in_array( $source, self::DEFAULT_SOURCES, true ) ) {
			return false;
		}

		return empty( $data['marketing'] ) || ! in_array( $source, self::UNVERIFIED_SOURCES, true );
	}

	/**
	 * Whether a consent cookie holds a value. `empty()` would read the denied token `0` as absent, and
	 * `ct_consent[x]=1` arrives as an array.
	 *
	 * @param string $name Cookie name.
	 * @return bool
	 */
	private static function has_cookie( string $name ): bool {
		return isset( $_COOKIE[ $name ] ) && is_string( $_COOKIE[ $name ] ) && '' !== $_COOKIE[ $name ];
	}

	/**
	 * Check if marketing consent is granted.
	 *
	 * @return bool
	 */
	public static function marketing_allowed() {
		return ! empty( self::snapshot()['marketing'] );
	}

	/**
	 * Whether a consent state was observed in the current request.
	 *
	 * An empty state means no live cookie was available. This distinction lets
	 * server-side order/webhook contexts use their stored checkout snapshot while
	 * queue workers fail closed when they cannot verify current consent.
	 *
	 * @return bool
	 */
	public static function has_state(): bool {
		return ! empty( self::get_state() );
	}

	/**
	 * Return the current policy requirement.
	 *
	 * A `clicutcl_request_country_code` filter may itself read consent. That inner question is answered with
	 * "required" instead of running the filter again without end.
	 *
	 * @return bool
	 */
	public static function is_required(): bool {
		static $asking = false;

		if ( $asking ) {
			return true;
		}

		if ( class_exists( 'CLICUTCL\\Modules\\Consent_Mode\\Consent_Mode_Settings' ) ) {
			$settings = new \CLICUTCL\Modules\Consent_Mode\Consent_Mode_Settings();
			if ( method_exists( $settings, 'is_consent_mode_enabled' ) ) {
				$asking = true;
				try {
					return $settings->is_consent_mode_enabled() && $settings->is_consent_required_for_request();
				} finally {
					$asking = false;
				}
			}
		}

		$options = class_exists( Attribution_Settings::class ) ? Attribution_Settings::get_all() : array();
		return ! empty( $options['require_consent'] );
	}

	/**
	 * Queue workers have no visitor geography: geo mode must fail closed.
	 *
	 * @return bool
	 */
	public static function is_required_for_queue(): bool {
		if ( class_exists( 'CLICUTCL\\Modules\\Consent_Mode\\Consent_Mode_Settings' ) ) {
			$settings = new \CLICUTCL\Modules\Consent_Mode\Consent_Mode_Settings();
			return $settings->is_consent_mode_enabled() && 'relaxed' !== $settings->get_mode();
		}

		$options = class_exists( Attribution_Settings::class ) ? Attribution_Settings::get_all() : array();
		return ! empty( $options['require_consent'] );
	}

	/**
	 * Return the current versioned consent snapshot.
	 *
	 * @return array
	 */
	public static function snapshot(): array {
		return Snapshot_V1::capture( self::get_state(), self::is_required() );
	}
}
