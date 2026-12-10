<?php
/**
 * WP Consent API cookie disclosure: ClickTrail's storage registered under one service (#245, spec 030).
 *
 * @package ClickTrail
 */

declare(strict_types=1);

require_once dirname( __DIR__, 2 ) . '/includes/Core/Storage/class-option-cache.php';
require_once dirname( __DIR__, 2 ) . '/includes/Core/Storage/class-setting.php';
require_once dirname( __DIR__, 2 ) . '/includes/settings/class-attribution-settings.php';
require_once dirname( __DIR__, 2 ) . '/includes/Modules/consent-mode/class-wp-consent-api-cookies.php';

use CLICUTCL\Modules\Consent_Mode\Wp_Consent_Api_Cookies;
use PHPUnit\Framework\TestCase;

if ( ! function_exists( '_n' ) ) {
	/**
	 * Plural passthrough stub.
	 *
	 * @param string $single Singular.
	 * @param string $plural Plural.
	 * @param int    $number Count.
	 * @param string $domain Text domain.
	 * @return string
	 */
	function _n( $single, $plural, $number, $domain = 'default' ) {
		return 1 === (int) $number ? $single : $plural;
	}
}

/**
 * Class WpConsentApiCookiesTest
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class WpConsentApiCookiesTest extends TestCase {
	/**
	 * Context in which every key can be written (banner cookie under its default name).
	 *
	 * @return array
	 */
	private static function everything_on(): array {
		return array(
			'attribution'     => true,
			'events'          => true,
			'consent_enabled' => true,
			'cmp_source'      => 'plugin',
			'banner_cookie'   => 'ct_consent',
			'whatsapp_append' => true,
			'cookie_reissue'  => true,
			'cookie_days'     => 90,
		);
	}

	/**
	 * Declare a recording `wp_add_cookie_info()` with the WP Consent API 2.1.0 signature
	 * (`inc/api-functions.php`), in this test's process only.
	 */
	private static function with_api(): void {
		$GLOBALS['clicktrail_test_cookie_info'] = array();
		if ( function_exists( 'wp_add_cookie_info' ) ) {
			return;
		}
		/**
		 * Recording double; keyed by name like the vendor's `add_cookie_info()`.
		 */
		function wp_add_cookie_info( string $name, string $plugin_or_service, string $category, string $expires, string $cookie_function, string $collected_personal_data = '', bool $member_cookie = false, bool $administrator_cookie = false, string $type = 'HTTP', string $domain = '' ): void {
			$GLOBALS['clicktrail_test_cookie_info'][ $name ] = compact( 'plugin_or_service', 'category', 'expires', 'cookie_function', 'collected_personal_data', 'member_cookie', 'administrator_cookie', 'type', 'domain' );
		}
	}

	/**
	 * Rows of the storage-inventory table: key => [ media[], category ].
	 *
	 * @return array<string,array{0:string[],1:string}>
	 */
	private static function inventory(): array {
		$doc = (string) file_get_contents( dirname( __DIR__, 2 ) . '/docs/guides/SECURITY-PRIVACY.md' );
		if ( ! preg_match( '/<!-- storage-inventory:start -->(.*?)<!-- storage-inventory:end -->/s', $doc, $match ) ) {
			return array();
		}

		$rows = array();
		foreach ( explode( "\n", $match[1] ) as $line ) {
			$cells = array_map( 'trim', explode( '|', $line ) );
			if ( count( $cells ) < 9 || 0 !== strpos( $cells[1], '`' ) ) {
				continue;
			}
			$media = array();
			foreach ( explode( ',', $cells[2] ) as $medium ) {
				$medium = trim( (string) preg_replace( '/\s*\(.*\)\s*$/', '', $medium ) );
				if ( '' !== $medium ) {
					$media[] = $medium;
				}
			}
			$rows[ str_replace( '`', '', $cells[1] ) ] = array( $media, $cells[7] );
		}

		return $rows;
	}

	public function test_registered_list_matches_the_storage_inventory(): void {
		$inventory = self::inventory();
		$this->assertNotEmpty( $inventory, 'SECURITY-PRIVACY.md must keep the storage-inventory markers.' );

		$entries = array();
		foreach ( Wp_Consent_Api_Cookies::entries( self::everything_on() ) as $entry ) {
			$entries[ $entry['name'] ] = $entry;
		}

		$this->assertEqualsCanonicalizing( array_keys( $inventory ), array_keys( $entries ), 'Every inventory key is registered and nothing else.' );
		foreach ( $inventory as $key => list( $media, $category ) ) {
			$this->assertSame( $category, $entries[ $key ]['category'], $key . ': category differs from the inventory.' );
			$this->assertSame( $media, $entries[ $key ]['media'], $key . ': media differ from the inventory.' );
			$this->assertSame( in_array( 'cookie', $media, true ) ? 'HTTP' : 'LOCALSTORAGE', $entries[ $key ]['type'] );
		}
	}

	public function test_registration_uses_one_service_mapped_categories_and_inventory_text(): void {
		self::with_api();

		Wp_Consent_Api_Cookies::register( self::everything_on() );
		$info = $GLOBALS['clicktrail_test_cookie_info'];

		$this->assertCount( count( self::inventory() ), $info );
		foreach ( $info as $name => $cookie ) {
			$this->assertSame( 'ClickTrail', $cookie['plugin_or_service'], $name );
			$this->assertContains( $cookie['category'], array( 'marketing', 'statistics', 'functional' ), $name );
			$this->assertNotSame( '', $cookie['expires'], $name );
			$this->assertNotSame( '', $cookie['cookie_function'], $name );
			$this->assertFalse( $cookie['member_cookie'] );
			$this->assertFalse( $cookie['administrator_cookie'], 'Administrator cookies are left out of consent_api.services.' );
			$this->assertSame( '', $cookie['domain'], 'Domain stays empty: the vendor passes it through esc_url_raw().' );
			if ( 'functional' === $cookie['category'] ) {
				$this->assertSame( '', $cookie['collected_personal_data'], $name . ': consent and scope keys hold no personal data.' );
			}
		}

		$this->assertSame( 'marketing', $info['attribution']['category'] );
		$this->assertSame( '90 days', $info['attribution']['expires'] );
		$this->assertSame( 'HTTP', $info['attribution']['type'] );
		$this->assertStringContainsString( 'local storage', $info['attribution']['cookie_function'] );
		$this->assertStringContainsString( 'session storage', $info['attribution']['cookie_function'] );
		$this->assertStringContainsString( 'click IDs', $info['attribution']['collected_personal_data'] );
		$this->assertSame( 'statistics', $info['ct_session']['category'] );
		$this->assertSame( 'marketing', $info['ct_visitor_id']['category'] );
		$this->assertStringContainsString( 'visitor ID', $info['ct_visitor_id']['collected_personal_data'] );
		$this->assertSame( 'functional', $info['ct_consent_state']['category'] );
		$this->assertSame( 'LOCALSTORAGE', $info['ct_pending_v1']['type'] );
		$this->assertStringStartsWith( 'Session storage', $info['ct_pending_v1']['cookie_function'] );
		$this->assertStringStartsWith( 'Local storage', $info['ct_consent_v1']['cookie_function'] );
		$this->assertStringContainsString( 'one key per thank-you page path', $info['ct_thankyou_lead_<path>']['cookie_function'] );
	}

	public function test_attribution_lifetime_follows_the_cookie_days_setting(): void {
		self::with_api();

		Wp_Consent_Api_Cookies::register( array( 'cookie_days' => 30 ) + self::everything_on() );

		$this->assertSame( '30 days', $GLOBALS['clicktrail_test_cookie_info']['attribution']['expires'] );
	}

	/**
	 * @return array<string,array{array,string}>
	 */
	public static function settingsOffProvider(): array {
		return array(
			'whatsapp append off'         => array( array( 'whatsapp_append' => false ), 'ct_wa_ref' ),
			'cookie re-issue off'         => array( array( 'cookie_reissue' => false ), 'ct_cookie_reissue' ),
			'cookie re-issue, zero days'  => array( array( 'cookie_days' => 0 ), 'ct_cookie_reissue' ),
			'consent source not a banner' => array( array( 'cmp_source' => 'wp_consent_api' ), 'ct_consent' ),
			'consent mode off'            => array( array( 'consent_enabled' => false ), 'ct_consent' ),
			'events off'                  => array( array( 'events' => false ), 'ct_thankyou_lead_<path>' ),
			'attribution off'             => array( array( 'attribution' => false ), 'ct_pending_v1' ),
		);
	}

	/**
	 * @dataProvider settingsOffProvider
	 */
	public function test_a_key_the_settings_cannot_write_is_not_registered( array $change, string $missing ): void {
		self::with_api();

		Wp_Consent_Api_Cookies::register( $change + self::everything_on() );

		$this->assertArrayNotHasKey( $missing, $GLOBALS['clicktrail_test_cookie_info'] );
		$this->assertArrayHasKey( 'ct_consent_state', $GLOBALS['clicktrail_test_cookie_info'] );
	}

	public function test_attribution_off_keeps_event_keys_and_drops_attribution_only_keys(): void {
		self::with_api();

		Wp_Consent_Api_Cookies::register( array( 'attribution' => false ) + self::everything_on() );
		$names = array_keys( $GLOBALS['clicktrail_test_cookie_info'] );

		foreach ( array( 'attribution', 'ct_session', 'ct_pending_v1', 'ct_wa_ref', 'ct_cookie_reissue' ) as $key ) {
			$this->assertNotContains( $key, $names, $key . ' is written only by the attribution script.' );
		}
		foreach ( array( 'ct_session_id', 'ct_visitor_id', 'ct_thankyou_lead_<path>' ) as $key ) {
			$this->assertContains( $key, $names, $key . ' is also written by the events script.' );
		}
	}

	public function test_auto_source_registers_the_banner_cookie_under_its_configured_name(): void {
		self::with_api();

		Wp_Consent_Api_Cookies::register( array( 'cmp_source' => 'auto', 'banner_cookie' => 'site_consent' ) + self::everything_on() );

		$this->assertArrayHasKey( 'site_consent', $GLOBALS['clicktrail_test_cookie_info'], 'auto loads the built-in banner too.' );
		$this->assertArrayNotHasKey( 'ct_consent', $GLOBALS['clicktrail_test_cookie_info'] );
		$this->assertSame( 'functional', $GLOBALS['clicktrail_test_cookie_info']['site_consent']['category'] );
	}

	public function test_nothing_is_registered_when_nothing_can_write(): void {
		self::with_api();

		Wp_Consent_Api_Cookies::register(
			array(
				'attribution'     => false,
				'events'          => false,
				'consent_enabled' => false,
			) + self::everything_on()
		);

		$this->assertSame( array(), $GLOBALS['clicktrail_test_cookie_info'] );
	}

	public function test_without_the_api_nothing_is_called_and_no_error_is_raised(): void {
		$this->assertFalse( function_exists( 'wp_add_cookie_info' ) );

		Wp_Consent_Api_Cookies::register( self::everything_on() );

		$this->assertArrayNotHasKey( 'clicktrail_test_cookie_info', $GLOBALS );
	}

	public function test_current_context_reads_the_saved_settings(): void {
		require_once dirname( __DIR__, 2 ) . '/includes/Modules/consent-mode/class-regions.php';
		require_once dirname( __DIR__, 2 ) . '/includes/Modules/consent-mode/class-consent-mode-settings.php';
		require_once dirname( __DIR__, 2 ) . '/includes/support/class-feature-registry.php';
		require_once dirname( __DIR__, 2 ) . '/includes/tracking/class-settings.php';

		\CLICUTCL\Core\Storage\Option_Cache::set(
			\CLICUTCL\Settings\Attribution_Settings::OPTION_NAME,
			array(
				'cookie_days'                 => 45,
				'whatsapp_append_attribution' => 1,
				'attribution_cookie_reissue'  => 1,
			)
		);
		\CLICUTCL\Core\Storage\Option_Cache::set(
			\CLICUTCL\Modules\Consent_Mode\Consent_Mode_Settings::OPTION,
			array(
				'enabled'     => true,
				'cmp_source'  => 'not-a-source',
				'cookie_name' => 'site_consent',
			)
		);

		\CLICUTCL\Core\Storage\Option_Cache::set( \CLICUTCL\Tracking\Settings::OPTION, array( 'feature_flags' => array( 'event_v2' => 0 ) ) );

		$context = Wp_Consent_Api_Cookies::current_context();

		$this->assertTrue( $context['attribution'], 'Attribution defaults to on.' );
		$this->assertFalse( $context['events'], 'Browser event collection switched off.' );
		$this->assertTrue( $context['consent_enabled'] );
		$this->assertSame( 'auto', $context['cmp_source'], 'An unknown source falls back to auto, as the bridge config does.' );
		$this->assertSame( 'site_consent', $context['banner_cookie'] );
		$this->assertTrue( $context['whatsapp_append'] );
		$this->assertTrue( $context['cookie_reissue'] );
		$this->assertSame( 45, $context['cookie_days'] );
	}

	public function test_consent_mode_module_registers_next_to_the_compatibility_filter(): void {
		$source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/Modules/consent-mode/class-consent-mode.php' );

		$filter   = strpos( $source, 'wp_consent_api_registered_' );
		$register = strpos( $source, 'Wp_Consent_Api_Cookies::register();' );
		$this->assertNotFalse( $register, 'Consent_Mode::register() (init) must register the cookie info.' );
		$this->assertGreaterThan( $filter, $register );
	}
}
