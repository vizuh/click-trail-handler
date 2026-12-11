<?php
/**
 * Site Health tests backed by the application services (spec 043, User Stories 1, 3 and 4).
 *
 * Groups:
 * - `test_pin_*`: legacy outputs (`status`, `label`, `description`) as the base commit returned them.
 *   They pass on the base and after the change with no edit between the two runs (SC-001). For the two
 *   states spec FR-025 changes (cookie absent, heartbeat missing) they compare `description` only.
 *
 * @package ClickTrail
 */

namespace {
	use CLICUTCL\Admin\SiteHealth;
	use CLICUTCL\Core\Storage\Option_Cache;
	use PHPUnit\Framework\TestCase;

	/**
	 * Class SiteHealthServiceTestsTest
	 */
	final class SiteHealthServiceTestsTest extends TestCase {

		private const COOKIE_ABSENT_CONSENT_ON  = 'This may be normal if no UTM visit occurred. Cookie scope: host. Attribution cookie server re-issue: off. Note: Consent Mode is enabled. If you have not granted consent, no cookie will be set.';
		private const COOKIE_ABSENT_CONSENT_OFF = 'This may be normal if no UTM visit occurred. Cookie scope: host. Attribution cookie server re-issue: off. Test by visiting a page with ?utm_source=test.';
		private const HEARTBEAT_MISSING         = 'Open a ClickTrail admin screen (or Site Health) to refresh the diagnostics heartbeat.';
		private const CACHE_RECOMMENDED_LABEL   = 'Caching/optimization detected (client-side capture recommended)';

		protected function setUp(): void {
			require_once dirname( __DIR__ ) . '/helpers/site-health-doubles.php';
			$GLOBALS['clicktrail_test_options']    = array();
			$GLOBALS['clicktrail_test_transients'] = array();
			unset( $GLOBALS['clicktrail_test_home_url'] );
			$_COOKIE = array();
			Option_Cache::set( 'clicutcl_attribution_settings', array() );
		}

		protected function tearDown(): void {
			Option_Cache::delete( 'clicutcl_attribution_settings' );
			$GLOBALS['clicktrail_test_options']    = array();
			$GLOBALS['clicktrail_test_transients'] = array();
			unset( $GLOBALS['clicktrail_test_home_url'] );
			$_COOKIE = array();
		}

		/**
		 * `status`, `label`, `description` of a result.
		 *
		 * @param array<string,mixed> $result Result.
		 * @return array<int,mixed>
		 */
		private static function pinned( array $result ): array {
			return array( $result['status'] ?? null, $result['label'] ?? null, $result['description'] ?? null );
		}

		// ---------------------------------------------------------------------------------------------
		// Legacy pins (T004, T005). Pass on base.
		// ---------------------------------------------------------------------------------------------

		public function test_pin_js_seen_without_heartbeat_option(): void {
			$this->assertSame( self::HEARTBEAT_MISSING, ( new SiteHealth() )->test_js_seen()['description'] );
		}

		public function test_pin_js_seen_with_a_ping_one_hour_old(): void {
			$GLOBALS['clicktrail_test_options']['clicutcl_sitehealth_status'] = array( 'js_last_seen' => time() - HOUR_IN_SECONDS );

			$this->assertSame(
				array( 'good', 'Admin diagnostics script seen in the last 24h', 'A recent wp-admin heartbeat ping was recorded.' ),
				self::pinned( ( new SiteHealth() )->test_js_seen() )
			);
		}

		public function test_pin_js_seen_with_a_ping_two_days_old(): void {
			$GLOBALS['clicktrail_test_options']['clicutcl_sitehealth_status'] = array( 'js_last_seen' => time() - 2 * DAY_IN_SECONDS );

			$this->assertSame( self::HEARTBEAT_MISSING, ( new SiteHealth() )->test_js_seen()['description'] );
		}

		public function test_pin_cookie_present(): void {
			$_COOKIE['attribution'] = 'utm_source=test';

			$this->assertSame(
				array( 'good', 'Attribution cookie present in request', 'Server received the attribution cookie. Cookie scope: host. Attribution cookie server re-issue: off.' ),
				self::pinned( ( new SiteHealth() )->test_cookie_seen() )
			);
		}

		public function test_pin_cookie_absent_with_consent_mode_on(): void {
			$GLOBALS['clicktrail_test_options']['clicutcl_consent_mode'] = array( 'enabled' => 1 );

			$this->assertSame( self::COOKIE_ABSENT_CONSENT_ON, ( new SiteHealth() )->test_cookie_seen()['description'] );
		}

		public function test_pin_cookie_absent_with_consent_mode_off(): void {
			$this->assertSame( self::COOKIE_ABSENT_CONSENT_OFF, ( new SiteHealth() )->test_cookie_seen()['description'] );
		}

		public function test_pin_cookie_scope_registrable_that_resolves(): void {
			$GLOBALS['clicktrail_test_home_url'] = 'https://www.example.com';
			Option_Cache::set(
				'clicutcl_attribution_settings',
				array(
					'cookie_scope'               => 'registrable',
					'attribution_cookie_reissue' => 1,
				)
			);
			$_COOKIE['attribution'] = 'utm_source=test';

			$this->assertSame(
				array( 'good', 'Attribution cookie present in request', 'Server received the attribution cookie. Cookie scope: registrable (example.com). Attribution cookie server re-issue: on.' ),
				self::pinned( ( new SiteHealth() )->test_cookie_seen() )
			);
		}

		public function test_pin_cookie_scope_custom_that_falls_back(): void {
			$GLOBALS['clicktrail_test_home_url'] = 'https://www.example.com';
			Option_Cache::set(
				'clicutcl_attribution_settings',
				array(
					'cookie_scope'         => 'custom',
					'cookie_custom_domain' => 'other.test',
				)
			);
			$_COOKIE['attribution'] = 'utm_source=test';

			$this->assertSame(
				array( 'good', 'Attribution cookie present in request', 'Server received the attribution cookie. Cookie scope: host (fallback from custom: custom_not_suffix). Attribution cookie server re-issue: off.' ),
				self::pinned( ( new SiteHealth() )->test_cookie_seen() )
			);
		}

		/**
		 * T008 / spec FR-022: a scope value with markup never reaches the description. Passes on base
		 * (the resolver maps an unknown scope to `host` and the fallback reason is an enum), so it
		 * stays a pin and `describe_cookie_scope()` is not changed.
		 */
		public function test_pin_cookie_scope_with_markup_is_not_printed(): void {
			$GLOBALS['clicktrail_test_home_url'] = 'https://www.example.com';
			$_COOKIE['attribution']              = 'utm_source=test';

			Option_Cache::set( 'clicutcl_attribution_settings', array( 'cookie_scope' => '<b>x</b>' ) );
			$unknown = ( new SiteHealth() )->test_cookie_seen()['description'];

			Option_Cache::set(
				'clicutcl_attribution_settings',
				array(
					'cookie_scope'         => 'custom',
					'cookie_custom_domain' => '<b>x</b>.example.com',
				)
			);
			$fallback = ( new SiteHealth() )->test_cookie_seen()['description'];

			foreach ( array( $unknown, $fallback ) as $description ) {
				$this->assertStringNotContainsString( '<b>', $description );
				$this->assertStringNotContainsString( '<', $description );
			}
		}

		/**
		 * @return array<string,array{string,string,string,string}>
		 */
		public static function conversion_semantics_states(): array {
			$paid   = 'Purchase counts when the order is paid.';
			$legacy = 'Purchase counts when the visitor reaches the thank-you page (legacy). See the migration notes in the ClickTrail documentation before switching to the paid order.';
			$leads  = array(
				'always'   => 'always (legacy)',
				'fallback' => 'only when no form submit was seen in the visit',
				'never'    => 'never',
			);
			$rows   = array();
			foreach ( $leads as $mode => $text ) {
				$rows[ 'paid, ' . $mode ]   = array( 'paid', $mode, 'ClickTrail counts purchases when the order is paid', $paid . ' Thank-you page counts as a lead: ' . $text . '.' );
				$rows[ 'legacy, ' . $mode ] = array( 'thankyou', $mode, 'ClickTrail counts purchases at the thank-you page', $legacy . ' Thank-you page counts as a lead: ' . $text . '.' );
			}
			return $rows;
		}

		/**
		 * @dataProvider conversion_semantics_states
		 */
		public function test_pin_conversion_semantics( string $trigger, string $lead, string $label, string $description ): void {
			Option_Cache::set(
				'clicutcl_attribution_settings',
				array(
					'purchase_trigger' => $trigger,
					'thank_you_lead'   => $lead,
				)
			);

			$this->assertSame( array( 'good', $label, $description ), self::pinned( ( new SiteHealth() )->test_conversion_semantics() ) );
		}

		public function test_pin_flyingpress_inactive(): void {
			$this->assertSame(
				array( 'good', 'FlyingPress is not active', 'No FlyingPress Delay JavaScript exclusion is needed.' ),
				self::pinned( ( new SiteHealth() )->test_flyingpress_delay() )
			);
		}

		public function test_pin_flyingpress_active(): void {
			$GLOBALS['clicktrail_test_options']['active_plugins'] = array( 'flying-press/flying-press.php' );

			$this->assertSame(
				array(
					'recommended',
					'FlyingPress may delay ClickTrail scripts',
					'FlyingPress is active. If Delay JavaScript is on, it holds ClickTrail scripts until the first interaction, so the landing touch is recorded late or lost. FlyingPress offers no automatic exclusion for this. Open FlyingPress &gt; Optimization &gt; JavaScript &gt; Delay JavaScript &gt; Exclude keywords and add: clicutcl, clicktrail-consent-mode',
				),
				self::pinned( ( new SiteHealth() )->test_flyingpress_delay() )
			);
		}

		/**
		 * Coverage needs `wc_get_orders()`, a global function, so the three states run in one process.
		 *
		 * @runInSeparateProcess
		 * @preserveGlobalState disabled
		 */
		public function test_pin_order_attribution_coverage(): void {
			require_once dirname( __DIR__ ) . '/helpers/site-health-doubles.php';
			if ( ! function_exists( 'wc_get_orders' ) ) {
				function wc_get_orders( $args = array() ) {
					return array();
				}
			}
			$health = new SiteHealth();
			$seed   = static function ( int $total, int $attributed ): void {
				$GLOBALS['clicktrail_test_transients']['clicutcl_order_attribution_coverage'] = array(
					7  => array(
						'total'          => $total,
						'attributed'     => $attributed,
						'consent_denied' => 0,
						'unattributed'   => $total - $attributed,
					),
					30 => array(
						'total'          => $total,
						'attributed'     => $attributed,
						'consent_denied' => 0,
						'unattributed'   => $total - $attributed,
					),
				);
			};

			$seed( 4, 0 );
			$this->assertSame(
				array( 'good', 'Not enough recent WooCommerce orders to judge attribution coverage', '4 eligible orders in the last 7 days; ClickTrail judges coverage from 10. Orders placed without consent are not counted.' ),
				self::pinned( $health->test_order_attribution_coverage() )
			);

			$seed( 20, 15 );
			$this->assertSame(
				array( 'good', 'WooCommerce orders carry attribution', '15 of 20 orders in the last 7 days carry attribution (75%; recommended at least 50%). Orders placed without consent are not counted.' ),
				self::pinned( $health->test_order_attribution_coverage() )
			);

			$seed( 20, 3 );
			$this->assertSame(
				array( 'recommended', 'Few recent WooCommerce orders carry attribution', '3 of 20 orders in the last 7 days carry attribution (15%; recommended at least 50%). Orders placed without consent are not counted. Page caching, a script optimizer, or a theme or checkout change can stop capture. Buyers who only ever arrived direct and orders not placed at checkout (admin, REST, renewals) also count as without attribution. Run the Conflict Scan in ClickTrail Diagnostics.' ),
				self::pinned( $health->test_order_attribution_coverage() )
			);
		}

		public function test_pin_cache_without_any_layer(): void {
			$this->assertSame(
				array( 'good', 'No common caching/conflict plugins detected', 'ClickTrail will still work best with JS injection enabled.' ),
				self::pinned( ( new SiteHealth() )->test_cache_conflicts() )
			);
		}

		/**
		 * Constants cannot be undefined, so each combination runs in its own process.
		 *
		 * @return array<string,array{string[],string}>
		 */
		public static function legacy_cache_combinations(): array {
			return array(
				'WP Rocket alone'                 => array( array( 'WP_ROCKET_VERSION' ), 'WP Rocket' ),
				'LiteSpeed Cache and Autoptimize' => array( array( 'LSCWP_V', 'AUTOPTIMIZE_PLUGIN_VERSION' ), 'LiteSpeed Cache, Autoptimize' ),
				'WP Super Cache alone'            => array( array( 'WPCACHEHOME' ), 'WP Super Cache' ),
				'WP Engine constant alone'        => array( array( 'WPE_APIKEY' ), 'WP Engine (host caching)' ),
				'all five constants'              => array( array( 'WPE_APIKEY', 'AUTOPTIMIZE_PLUGIN_VERSION', 'WPCACHEHOME', 'LSCWP_V', 'WP_ROCKET_VERSION' ), 'WP Rocket, LiteSpeed Cache, WP Super Cache, Autoptimize, WP Engine (host caching)' ),
			);
		}

		/**
		 * @dataProvider legacy_cache_combinations
		 * @runInSeparateProcess
		 * @preserveGlobalState disabled
		 *
		 * @param string[] $constants Constants to define.
		 * @param string   $listed    Expected list.
		 */
		public function test_pin_cache_with_legacy_layers( array $constants, string $listed ): void {
			require_once dirname( __DIR__ ) . '/helpers/site-health-doubles.php';
			foreach ( $constants as $constant ) {
				define( $constant, '1' );
			}

			$this->assertSame(
				array(
					'recommended',
					self::CACHE_RECOMMENDED_LABEL,
					'Detected: ' . $listed . ". Full-page caching can make hidden field values stale. Enable ClickTrail's client-side capture fallback.",
				),
				self::pinned( ( new SiteHealth() )->test_cache_conflicts() )
			);
		}
	}
}
