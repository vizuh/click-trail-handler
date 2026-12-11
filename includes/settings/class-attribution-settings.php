<?php
/**
 * Attribution Settings
 *
 * @package ClickTrail
 */

namespace CLICUTCL\Settings;

use CLICUTCL\Core\Storage\Option_Cache;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Attribution_Settings
 */
class Attribution_Settings {

	/**
	 * Option Name
	 *
	 * @var string
	 */
	const OPTION_NAME = 'clicutcl_attribution_settings';

	/**
	 * `purchase_trigger` values: the legacy thank-you trigger (default) and the paid-order trigger.
	 */
	const PURCHASE_TRIGGER_THANKYOU = 'thankyou';
	const PURCHASE_TRIGGER_PAID     = 'paid';

	/**
	 * `thank_you_lead` values: legacy `always` (default), `fallback` and `never`.
	 */
	const THANK_YOU_LEAD_ALWAYS   = 'always';
	const THANK_YOU_LEAD_FALLBACK = 'fallback';
	const THANK_YOU_LEAD_NEVER    = 'never';

	/**
	 * Settings data.
	 *
	 * @var array
	 */
	private $settings;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->settings = self::get_all();
	}

	/**
	 * Get the full attribution settings array.
	 *
	 * @return array
	 */
	public static function get_all() {
		$settings = Option_Cache::get( self::OPTION_NAME, array() );
		return is_array( $settings ) ? $settings : array();
	}

	/**
	 * Parse GA4 measurement IDs from a comma or whitespace separated string.
	 *
	 * Keeps only `G-` plus alphanumerics, uppercased and de-duplicated in the order given. The
	 * attribution script turns each into a `_ga_<ID>` cookie name, so anything else is dropped here.
	 *
	 * @param mixed $value Raw value.
	 * @return string[]
	 */
	public static function parse_ga4_measurement_ids( $value ): array {
		if ( ! is_string( $value ) ) {
			return array();
		}

		$ids = array();
		foreach ( preg_split( '/[\s,]+/', $value, -1, PREG_SPLIT_NO_EMPTY ) as $candidate ) {
			if ( 1 === preg_match( '/^G-[A-Z0-9]+$/i', $candidate ) ) {
				$ids[] = strtoupper( $candidate );
			}
		}

		return array_values( array_unique( $ids ) );
	}

	/**
	 * GA4 measurement IDs the site configured (`ga4_measurement_id`), validated.
	 *
	 * @param array $options Attribution settings.
	 * @return string[]
	 */
	public static function ga4_measurement_ids( array $options ): array {
		return self::parse_ga4_measurement_ids( $options['ga4_measurement_id'] ?? '' );
	}

	/**
	 * Get Cookie Duration (days).
	 *
	 * @return int
	 */
	public function get_cookie_duration() {
		return isset( $this->settings['cookie_days'] ) ? absint( $this->settings['cookie_days'] ) : 90;
	}

	/**
	 * Is Attribution Enabled?
	 *
	 * @return bool
	 */
	public function is_attribution_enabled() {
		return isset( $this->settings['enable_attribution'] ) ? (bool) $this->settings['enable_attribution'] : true;
	}

	/**
	 * Is the server re-issue of the attribution cookie on?
	 *
	 * Off unless stored: existing installs are unchanged, fresh installs are seeded on.
	 *
	 * @return bool
	 */
	public function is_cookie_reissue_enabled() {
		return ! empty( $this->settings['attribution_cookie_reissue'] );
	}

	/**
	 * Is Consent Required?
	 *
	 * Defaults to false to match the dispatcher and Attribution_Provider:
	 * no consent gate unless the legacy `require_consent` option was saved
	 * or Consent Mode is explicitly enabled.
	 *
	 * @return bool
	 */
	public function is_consent_required() {
		return ! empty( $this->settings['require_consent'] );
	}

	/**
	 * Is WhatsApp Tracking Enabled?
	 *
	 * @return bool
	 */
	public function is_whatsapp_enabled() {
		return isset( $this->settings['enable_whatsapp'] ) ? (bool) $this->settings['enable_whatsapp'] : true;
	}

	/**
	 * Append Attribution to WhatsApp?
	 *
	 * @return bool
	 */
	public function append_attribution_to_whatsapp() {
		return isset( $this->settings['whatsapp_append_attribution'] ) ? (bool) $this->settings['whatsapp_append_attribution'] : false;
	}

	/**
	 * Enable cross-domain token?
	 *
	 * @return bool
	 */
	public function is_cross_domain_token_enabled() {
		return isset( $this->settings['enable_cross_domain_token'] ) ? (bool) $this->settings['enable_cross_domain_token'] : false;
	}

	/**
	 * Is attribution tracking enabled by default for new Gravity Forms?
	 *
	 * @return bool
	 */
	public function is_gf_tracking_default_enabled() {
		return isset( $this->settings['gf_tracking_default_enabled'] ) ? (bool) $this->settings['gf_tracking_default_enabled'] : true;
	}

	/**
	 * Valid `purchase_trigger` values.
	 *
	 * @return string[]
	 */
	public static function purchase_triggers(): array {
		return array( self::PURCHASE_TRIGGER_THANKYOU, self::PURCHASE_TRIGGER_PAID );
	}

	/**
	 * Valid `thank_you_lead` values.
	 *
	 * @return string[]
	 */
	public static function thank_you_lead_modes(): array {
		return array( self::THANK_YOU_LEAD_ALWAYS, self::THANK_YOU_LEAD_FALLBACK, self::THANK_YOU_LEAD_NEVER );
	}

	/**
	 * When a commerce `purchase` counts: `thankyou` (legacy) or `paid`.
	 *
	 * A missing or invalid value reads as `thankyou`, so an upgrade changes nothing; only a fresh
	 * install is seeded `paid` (Installer::seed_fresh_install_defaults()).
	 *
	 * @param array|null $options Attribution settings; null reads the stored option.
	 * @return string
	 */
	public static function get_purchase_trigger( ?array $options = null ): string {
		$options = null === $options ? self::get_all() : $options;
		$value   = isset( $options['purchase_trigger'] ) && is_string( $options['purchase_trigger'] ) ? $options['purchase_trigger'] : '';

		return in_array( $value, self::purchase_triggers(), true ) ? $value : self::PURCHASE_TRIGGER_THANKYOU;
	}

	/**
	 * Whether a matched thank-you page also pushes the legacy `lead`: `always` (legacy), `fallback` or `never`.
	 *
	 * A missing or invalid value reads as `always`; only a fresh install is seeded `never`.
	 *
	 * @param array|null $options Attribution settings; null reads the stored option.
	 * @return string
	 */
	public static function get_thank_you_lead( ?array $options = null ): string {
		$options = null === $options ? self::get_all() : $options;
		$value   = isset( $options['thank_you_lead'] ) && is_string( $options['thank_you_lead'] ) ? $options['thank_you_lead'] : '';

		return in_array( $value, self::thank_you_lead_modes(), true ) ? $value : self::THANK_YOU_LEAD_ALWAYS;
	}
}
