<?php
/**
 * Discloses ClickTrail's cookies and browser storage through the WP Consent API.
 *
 * @package ClickTrail
 */

namespace CLICUTCL\Modules\Consent_Mode;

use CLICUTCL\Settings\Attribution_Settings;
use CLICUTCL\Tracking\Settings as Tracking_Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Wp_Consent_Api_Cookies
 *
 * One PHP source for the storage inventory in `docs/guides/SECURITY-PRIVACY.md` (between the
 * `storage-inventory` markers; `WpConsentApiCookiesTest` keeps the two in step). When the WP Consent
 * API is active, each key the current settings can write is registered with `wp_add_cookie_info()`
 * under one service, so a banner that lists the API's cookies shows them and `consent_api.services`
 * carries `ClickTrail`. Registering only discloses: consent is still read by the bridge.
 */
class Wp_Consent_Api_Cookies {
	/**
	 * Service name ClickTrail registers its storage under and reads explicit service consent for.
	 */
	public const SERVICE = 'ClickTrail';

	/**
	 * Inventory category to WP Consent API category.
	 */
	private const CATEGORY_MAP = array(
		'Marketing'  => 'marketing',
		'Statistics' => 'statistics',
		'Necessary'  => 'functional',
	);

	/**
	 * Register every writable key, when `wp_add_cookie_info()` exists.
	 *
	 * @param array|null $context Settings context (see `current_context()`); null reads the saved settings.
	 * @return void
	 */
	public static function register( ?array $context = null ): void {
		if ( ! function_exists( 'wp_add_cookie_info' ) ) {
			return;
		}

		foreach ( self::entries( null === $context ? self::current_context() : $context ) as $entry ) {
			wp_add_cookie_info(
				$entry['name'],
				self::SERVICE,
				self::CATEGORY_MAP[ $entry['category'] ],
				$entry['expires'],
				$entry['purpose'],
				$entry['personal_data'],
				false,
				false,
				$entry['type']
			);
		}
	}

	/**
	 * Settings that decide which keys can be written.
	 *
	 * @return array{attribution:bool,events:bool,consent_enabled:bool,cmp_source:string,banner_cookie:string,whatsapp_append:bool,cookie_reissue:bool,cookie_days:int}
	 */
	public static function current_context(): array {
		$options          = Attribution_Settings::get_all();
		$consent_settings = new Consent_Mode_Settings();
		$cmp_source       = (string) $consent_settings->get_cmp_source();
		$cookie_days      = isset( $options['cookie_days'] ) ? absint( $options['cookie_days'] ) : 90;

		return array(
			'attribution'     => isset( $options['enable_attribution'] ) ? (bool) $options['enable_attribution'] : true,
			'events'          => class_exists( Tracking_Settings::class ) && Tracking_Settings::browser_event_collection_enabled(),
			'consent_enabled' => (bool) $consent_settings->is_consent_mode_enabled(),
			'cmp_source'      => isset( Consent_Mode_Settings::ALLOWED_CMP_SOURCES[ $cmp_source ] ) ? $cmp_source : 'auto',
			'banner_cookie'   => (string) $consent_settings->get_cookie_name(),
			'whatsapp_append' => ( isset( $options['enable_whatsapp'] ) ? (bool) $options['enable_whatsapp'] : true ) && ! empty( $options['whatsapp_append_attribution'] ),
			'cookie_reissue'  => ! empty( $options['attribution_cookie_reissue'] ),
			'cookie_days'     => $cookie_days,
		);
	}

	/**
	 * Registration entries for a settings context, mirroring the scripts' own write conditions.
	 *
	 * @param array $context Settings context (see `current_context()`).
	 * @return array<int,array{name:string,category:string,expires:string,purpose:string,personal_data:string,type:string,media:string[]}>
	 */
	public static function entries( array $context ): array {
		$attribution  = ! empty( $context['attribution'] );
		$events       = ! empty( $context['events'] );
		$cookie_days  = isset( $context['cookie_days'] ) ? absint( $context['cookie_days'] ) : 90;
		$cmp_source   = isset( $context['cmp_source'] ) ? (string) $context['cmp_source'] : 'auto';
		$banner       = ! empty( $context['consent_enabled'] ) && in_array( $cmp_source, array( 'auto', 'plugin' ), true );
		$banner_name  = isset( $context['banner_cookie'] ) && '' !== (string) $context['banner_cookie'] ? (string) $context['banner_cookie'] : 'ct_consent';
		$bridge       = ! empty( $context['consent_enabled'] ) || $attribution || $events;
		$click_data   = __( 'Ad click IDs, UTM campaign values, landing page and referrer', 'click-trail-handler' );
		$entries      = array();
		$writable_for = array(
			'attribution'          => $attribution,
			'attribution_or_event' => $attribution || $events,
			'events'               => $events,
			'whatsapp_append'      => $attribution && ! empty( $context['whatsapp_append'] ),
			'cookie_reissue'       => $attribution && ! empty( $context['cookie_reissue'] ) && $cookie_days > 0,
			'banner'               => $banner,
			'bridge'               => $bridge,
		);

		$inventory = array(
			array( 'attribution', 'attribution', array( 'cookie', 'local', 'session' ), 'Marketing', sprintf( /* translators: %d: number of days. */ _n( '%d day', '%d days', $cookie_days, 'click-trail-handler' ), $cookie_days ), __( 'First- and last-touch UTMs, click IDs, landing page and referrer, kept in a cookie (also re-issued by the server when that setting is on), local storage and, when the cookie is too large, session storage', 'click-trail-handler' ), $click_data ),
			array( 'ct_session', 'attribution', array( 'cookie', 'local' ), 'Statistics', __( '1 day', 'click-trail-handler' ), __( 'Session number and timing (cookie and local storage)', 'click-trail-handler' ), __( 'Session number and timestamps', 'click-trail-handler' ) ),
			array( 'ct_session_id', 'attribution_or_event', array( 'cookie', 'session' ), 'Statistics', __( '1 day (cookie) / browser tab (session storage)', 'click-trail-handler' ), __( 'Pseudonymous session ID (cookie and session storage)', 'click-trail-handler' ), __( 'Pseudonymous session ID', 'click-trail-handler' ) ),
			array( 'ct_visitor_id', 'attribution_or_event', array( 'cookie', 'local' ), 'Marketing', __( '365 days', 'click-trail-handler' ), __( 'Pseudonymous visitor ID (cookie and local storage)', 'click-trail-handler' ), __( 'Pseudonymous visitor ID', 'click-trail-handler' ) ),
			array( 'ct_pending_v1', 'attribution', array( 'session' ), 'Marketing', __( 'Browser tab', 'click-trail-handler' ), __( 'Session storage: landing-page campaign signals promoted on the next page', 'click-trail-handler' ), $click_data ),
			array( 'ct_thankyou_lead_<path>', 'events', array( 'session' ), 'Statistics', __( 'Browser tab', 'click-trail-handler' ), __( 'Session storage, one key per thank-you page path (ct_thankyou_lead_ followed by the path): stops a thank-you-page lead from being counted twice', 'click-trail-handler' ), __( 'Thank-you page path', 'click-trail-handler' ) ),
			array( 'ct_thankyou_view_<path or order>', 'attribution_or_event', array( 'session' ), 'Statistics', __( 'Browser tab', 'click-trail-handler' ), __( 'Session storage, one key per thank-you page path or order (value 1): pushes the ct_thank_you_view funnel step once per tab', 'click-trail-handler' ), __( 'Thank-you page path or order ID', 'click-trail-handler' ) ),
			array( 'ct_lead_seen', 'attribution_or_event', array( 'session' ), 'Statistics', __( 'Browser tab', 'click-trail-handler' ), __( 'Session storage (value 1): a form lead was pushed in this tab, so the thank-you page does not count it again', 'click-trail-handler' ), '' ),
			array( 'ct_form_submit_seen', 'events', array( 'session' ), 'Statistics', __( 'Browser tab', 'click-trail-handler' ), __( 'Session storage (value 1): a form was submitted in this tab, so the thank-you page does not count it again', 'click-trail-handler' ), '' ),
			array( 'ct_wa_ref', 'whatsapp_append', array( 'session' ), 'Marketing', __( 'Browser tab', 'click-trail-handler' ), __( 'Session storage: WhatsApp reference code and a hash of the attribution it maps to', 'click-trail-handler' ), __( 'WhatsApp reference code', 'click-trail-handler' ) ),
			array( 'ct_consent_state', 'bridge', array( 'cookie' ), 'Necessary', __( '365 days', 'click-trail-handler' ), __( 'Consent decision read by the server', 'click-trail-handler' ), '' ),
			array( 'ct_consent_v1', 'bridge', array( 'local' ), 'Necessary', __( 'Until changed', 'click-trail-handler' ), __( 'Local storage: consent decision shared across tabs', 'click-trail-handler' ), '' ),
			array( $banner_name, 'banner', array( 'cookie' ), 'Necessary', __( '365 days', 'click-trail-handler' ), __( 'Decision made in the ClickTrail consent banner', 'click-trail-handler' ), '' ),
			array( 'ct_cookie_reissue', 'cookie_reissue', array( 'local' ), 'Marketing', __( 'Until the server answers or consent is withdrawn', 'click-trail-handler' ), __( 'Local storage: marker that the attribution cookie waits for its server re-issue (times only, no attribution data)', 'click-trail-handler' ), '' ),
			array( 'ct_cookie_scope', 'bridge', array( 'local' ), 'Necessary', __( 'Until changed', 'click-trail-handler' ), __( 'Local storage: last cookie domain ClickTrail applied, so a scope change can expire the previous cookies', 'click-trail-handler' ), '' ),
			array( 'ct_scope_probe', 'bridge', array( 'cookie' ), 'Necessary', __( 'Removed in the same call', 'click-trail-handler' ), __( 'Test cookie (value 1) written and removed at once to check that the browser accepts the cookie domain', 'click-trail-handler' ), '' ),
		);

		foreach ( $inventory as $row ) {
			list( $name, $condition, $media, $category, $expires, $purpose, $personal_data ) = $row;
			if ( empty( $writable_for[ $condition ] ) ) {
				continue;
			}

			$entries[] = array(
				'name'          => $name,
				'category'      => $category,
				'expires'       => $expires,
				'purpose'       => $purpose,
				'personal_data' => $personal_data,
				'type'          => in_array( 'cookie', $media, true ) ? 'HTTP' : 'LOCALSTORAGE',
				'media'         => $media,
			);
		}

		return $entries;
	}
}
