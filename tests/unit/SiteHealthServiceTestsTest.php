<?php
/**
 * Site Health tests backed by the application services (spec 043, User Stories 1, 3 and 4).
 *
 * Groups:
 * - `test_pin_*`: legacy outputs (`status`, `label`, `description`) as the base commit returned them.
 *   They pass on the base and after the change with no edit between the two runs (SC-001). For the two
 *   states spec FR-025 changes (cookie absent, heartbeat missing) they compare `description` only.
 * - Every other test fails on the base (SC-002): legacy results without `test` / `badge` (T007), the
 *   cookie and heartbeat states that were `recommended` (T037), the five service-backed tests (T011 to
 *   T015) and the cache test that ignored the compatibility service (T026).
 *
 * Service results are seeded through `Site_Health_Test` (`tests/helpers/site-health-doubles.php`)
 * and passed through the `SiteHealth` resolver seam; the resolver throws for any class a case does
 * not expect, so a case also proves which service a callback reads.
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

		// ---------------------------------------------------------------------------------------------
		// Seeds.
		// ---------------------------------------------------------------------------------------------

		private const RUNTIME_SENTENCE = 'Seen on this site.';
		private const CONFIG_SENTENCE  = 'Based on settings and installed plugins; not yet seen on this site.';
		private const DEFINITION       = 'Campaign data means a source with a medium or campaign (from UTMs or an ad click).';

		/**
		 * Service class and schema of each service-backed test.
		 */
		private const SERVICES = array(
			'test_capture_evidence'     => array( 'CLICUTCL\\Services\\Tracking_Health_Service', 'clicktrail/tracking-health.v1', 'clicutcl_capture_evidence' ),
			'test_form_mapping'         => array( 'CLICUTCL\\Services\\Form_Inspection_Service', 'clicktrail/form-inspection.v1', 'clicutcl_form_mapping' ),
			'test_integration_evidence' => array( 'CLICUTCL\\Services\\Integrations_Service', 'clicktrail/integrations.v1', 'clicutcl_integration_evidence' ),
			'test_consent_verification' => array( 'CLICUTCL\\Services\\Consent_Check_Service', 'clicktrail/consent-check.v1', 'clicutcl_consent_verification' ),
			'test_delivery_backlog'     => array( 'CLICUTCL\\Services\\Delivery_Health_Service', 'clicktrail/delivery-health.v1', 'clicutcl_delivery_backlog' ),
		);

		private const LEGACY_KEYS = array(
			'clicutcl_cache_detect'               => 'ClickTrail: Caching/conflicts detected',
			'clicutcl_flyingpress_delay'          => 'ClickTrail: FlyingPress Delay JavaScript',
			'clicutcl_js_seen'                    => 'ClickTrail: Admin diagnostics script heartbeat',
			'clicutcl_cookie_seen'                => 'ClickTrail: Attribution cookie readable',
			'clicutcl_conversion_semantics'       => 'ClickTrail: Conversion semantics',
			'clicutcl_order_attribution_coverage' => 'ClickTrail: WooCommerce order attribution coverage',
		);

		private static function tracking_data( array $overrides = array() ): array {
			return array_merge(
				array(
					'heartbeat'                  => array(
						'last_seen'   => null,
						'age_seconds' => null,
					),
					'cookie_scope'               => array(
						'scope'  => 'host',
						'domain' => '',
						'reason' => 'host_scope',
					),
					'order_coverage'             => array(
						'available' => false,
						'windows'   => array(),
					),
					'attributed_conversion_seen' => false,
					'conversions_seen'           => true,
					'storage_ready'              => true,
				),
				$overrides
			);
		}

		private static function form( string $state, string $title = 'Contact' ): array {
			return array(
				'id'      => 7,
				'title'   => $title,
				'state'   => $state,
				'present' => array(),
				'missing' => array(),
			);
		}

		private static function builder( array $forms, bool $capture = true ): array {
			return array(
				'builder'         => 'gravity',
				'label'           => 'Gravity Forms',
				'platform'        => 'gravityforms',
				'capture_enabled' => $capture,
				'can_connect'     => true,
				'forms'           => $forms,
			);
		}

		/**
		 * Data of a site with 21 partial Gravity Forms forms, then a second builder: with capture off
		 * (`off`) or with a form that has no fields (`none`).
		 *
		 * @param string $second `off` or `none`.
		 * @return array<string,mixed>
		 */
		private static function capped_forms_data( string $second ): array {
			$partial          = array_fill( 0, 21, self::form( 'partial' ) );
			$other            = self::builder( array( self::form( 'off' === $second ? 'connected' : 'none' ) ), 'off' !== $second );
			$other['builder'] = 'wpforms';
			$other['label']   = 'WPForms';
			$other['platform'] = 'wpforms';
			return array(
				'builders'    => array( self::builder( $partial ), $other ),
				'total_forms' => 22,
			);
		}

		/**
		 * Findings as `Form_Inspection_Service` emits them for `capped_forms_data()`: the first 20 problems
		 * (all partial, in form order) and `forms.more_findings`; the medium problem is cut off.
		 *
		 * @return array<int,array>
		 */
		private static function capped_form_findings(): array {
			$findings   = array_fill( 0, 20, array( 'forms.attribution_fields_partial', 'low', 'configuration', array( 'builder' => 'gravity', 'form_id' => 7 ) ) );
			$findings[] = array( 'forms.more_findings', 'info', 'configuration', array( 'count' => 2 ) );
			return $findings;
		}

		private static function item( string $label, string $state ): array {
			return array(
				'key'             => strtolower( (string) preg_replace( '/\W+/', '', $label ) ),
				'label'           => $label,
				'kind'            => 'form',
				'detected'        => 'not_detected' !== $state,
				'capture_enabled' => 'detected_capture_off' !== $state,
				'runtime_seen'    => 'runtime_observed' === $state,
				'state'           => $state,
			);
		}

		private static function consent_data( bool $enabled, array $cmps = array() ): array {
			return array(
				'consent_mode'         => array(
					'enabled'           => $enabled,
					'mode'              => 'strict',
					'cmp_source'        => 'cookiebot',
					'cmp_timeout_ms'    => 500,
					'regions_count'     => 0,
					'gcm_analytics_key' => 'analytics_storage',
				),
				'detected_cmps'        => $cmps,
				'suggested_cmp_source' => 'auto',
				'wp_consent_api'       => false,
			);
		}

		private static function delivery_data( bool $enabled, array $queue = array() ): array {
			return array(
				'enabled'       => $enabled,
				'adapter'       => 'generic',
				'endpoint_host' => 'collect.example.test',
				'queue'         => array_merge(
					array(
						'ready'                => true,
						'pending'              => 0,
						'failed'               => 0,
						'due_now'              => 0,
						'max_attempts_seen'    => 0,
						'max_attempts_allowed' => 5,
						'oldest_next_attempt'  => null,
						'overdue_seconds'      => null,
					),
					$queue
				),
				'scheduler'     => array(
					'cron_scheduled'   => true,
					'action_scheduler' => false,
				),
				'last_error'    => array(
					'code'    => 'http_401',
					'message' => 'ERR-MARKER',
					'at'      => '2026-12-17T11:55:00Z',
				),
				'recent'        => array(
					'dispatches'      => 0,
					'failure_buckets' => 0,
				),
			);
		}

		/**
		 * One row per state of the plan's tables: method, data, findings, truncated, status, label, basis.
		 *
		 * @return array<string,array{string,array,array,bool,string,string,string}>
		 */
		public static function service_states(): array {
			$week = array(
				'available' => true,
				'windows'   => array(
					array(
						'days'           => 7,
						'total'          => 12,
						'attributed'     => 3,
						'consent_denied' => 0,
						'eligible'       => 12,
						'share'          => 25.0,
						'status'         => 'recommended',
					),
				),
			);
			$no_attr = array( 'tracking.no_attributed_conversion', 'medium', 'runtime' );
			$verify  = array( 'consent.needs_verification', 'info', 'configuration' );
			$cmp     = array(
				array(
					'key'   => 'cookiebot',
					'label' => 'Cookiebot',
				),
			);

			return array(
				'capture: storage not ready'                    => array( 'test_capture_evidence', self::tracking_data( array( 'storage_ready' => false ) ), array(), false, 'recommended', 'Conversion storage is not ready, so capture cannot be observed', 'configuration' ),
				'capture: attributed conversion seen'           => array( 'test_capture_evidence', self::tracking_data( array( 'attributed_conversion_seen' => true ) ), array(), false, 'good', 'A stored conversion carries campaign data', 'runtime' ),
				'capture: order window, no conversion'          => array( 'test_capture_evidence', self::tracking_data( array( 'conversions_seen' => false, 'order_coverage' => $week ) ), array( $no_attr ), false, 'good', 'Recent WooCommerce orders carry campaign data', 'runtime' ),
				'capture: no conversions, finding absent'       => array( 'test_capture_evidence', self::tracking_data( array( 'conversions_seen' => false ) ), array(), false, 'good', 'No conversions recorded yet', 'configuration' ),
				'capture: no conversions, finding present'      => array( 'test_capture_evidence', self::tracking_data( array( 'conversions_seen' => false ) ), array( $no_attr ), false, 'good', 'No conversions recorded yet', 'configuration' ),
				'capture: conversions, none attributed'         => array( 'test_capture_evidence', self::tracking_data(), array( $no_attr ), false, 'recommended', 'No stored conversion carries campaign data yet', 'configuration' ),
				'capture: conversions, finding absent'          => array( 'test_capture_evidence', self::tracking_data(), array(), false, 'good', 'No stored conversion carries campaign data yet', 'configuration' ),
				'capture: 040 envelope without conversions_seen' => array( 'test_capture_evidence', array_diff_key( self::tracking_data(), array( 'conversions_seen' => true ) ), array( $no_attr ), false, 'good', 'No stored conversion carries campaign data yet', 'configuration' ),
				'capture: conversions_seen not a bool'          => array( 'test_capture_evidence', self::tracking_data( array( 'conversions_seen' => null ) ), array( $no_attr ), false, 'good', 'No stored conversion carries campaign data yet', 'configuration' ),

				'forms: no builder'                             => array( 'test_form_mapping', array( 'builders' => array(), 'total_forms' => 0 ), array(), false, 'good', 'No supported form builder is active', 'configuration' ),
				'forms: capture disabled'                       => array( 'test_form_mapping', array( 'builders' => array( self::builder( array( self::form( 'connected' ) ), false ) ), 'total_forms' => 1 ), array( array( 'integrations.detected_capture_off', 'medium', 'configuration', array( 'key' => 'gravityforms' ) ) ), false, 'recommended', 'A form builder is active with ClickTrail capture off', 'configuration' ),
				'forms: fields missing'                         => array( 'test_form_mapping', array( 'builders' => array( self::builder( array( self::form( 'none' ), self::form( 'connected' ) ) ) ), 'total_forms' => 2 ), array( array( 'forms.no_attribution_fields', 'medium', 'configuration', array( 'builder' => 'gravity', 'form_id' => 7 ) ) ), false, 'recommended', 'Some forms have no attribution fields', 'configuration' ),
				'forms: partial only'                           => array( 'test_form_mapping', array( 'builders' => array( self::builder( array( self::form( 'partial' ) ) ) ), 'total_forms' => 1 ), array( array( 'forms.attribution_fields_partial', 'low', 'configuration', array( 'builder' => 'gravity', 'form_id' => 7 ) ) ), false, 'good', 'Some forms have only part of the attribution fields', 'configuration' ),
				'forms: all connected'                          => array( 'test_form_mapping', array( 'builders' => array( self::builder( array( self::form( 'connected' ) ) ) ), 'total_forms' => 1 ), array(), false, 'good', 'Forms carry the attribution fields', 'configuration' ),
				'forms: capture off past the finding cap'       => array( 'test_form_mapping', self::capped_forms_data( 'off' ), self::capped_form_findings(), false, 'recommended', 'A form builder is active with ClickTrail capture off', 'configuration' ),
				'forms: no fields past the finding cap'         => array( 'test_form_mapping', self::capped_forms_data( 'none' ), self::capped_form_findings(), false, 'recommended', 'Some forms have no attribution fields', 'configuration' ),
				'forms: truncated'                              => array( 'test_form_mapping', array( 'builders' => array( self::builder( array( self::form( 'connected' ) ) ) ), 'total_forms' => 120 ), array(), true, 'good', 'Forms carry the attribution fields', 'configuration' ),

				'integrations: capture off'                     => array( 'test_integration_evidence', array( 'items' => array( self::item( 'WPForms', 'detected_capture_off' ), self::item( 'Contact Form 7', 'detected_not_runtime_tested' ) ), 'runtime_keys_unmatched' => array(), 'storage_ready' => true ), array( array( 'integrations.detected_capture_off', 'medium', 'configuration', array( 'key' => 'wpforms' ) ), array( 'integrations.detected_not_runtime_tested', 'info', 'inference', array( 'key' => 'contact-form-7' ) ) ), false, 'recommended', 'An integration is detected with capture switched off', 'configuration' ),
				'integrations: not runtime-tested'              => array( 'test_integration_evidence', array( 'items' => array( self::item( 'Contact Form 7', 'detected_not_runtime_tested' ), self::item( 'Ninja Forms', 'not_detected' ) ), 'runtime_keys_unmatched' => array(), 'storage_ready' => true ), array( array( 'integrations.detected_not_runtime_tested', 'info', 'inference', array( 'key' => 'contact-form-7' ) ) ), false, 'good', 'Integrations detected, not runtime-tested', 'configuration' ),
				'integrations: runtime observed'                => array( 'test_integration_evidence', array( 'items' => array( self::item( 'Contact Form 7', 'runtime_observed' ) ), 'runtime_keys_unmatched' => array(), 'storage_ready' => true ), array(), false, 'good', 'Detected integrations have stored conversions', 'runtime' ),
				'integrations: none detected'                   => array( 'test_integration_evidence', array( 'items' => array( self::item( 'Contact Form 7', 'not_detected' ) ), 'runtime_keys_unmatched' => array(), 'storage_ready' => true ), array(), false, 'good', 'No supported integration detected', 'configuration' ),
				'integrations: storage not ready'               => array( 'test_integration_evidence', array( 'items' => array( self::item( 'Contact Form 7', 'detected_not_runtime_tested' ) ), 'runtime_keys_unmatched' => array(), 'storage_ready' => false ), array( array( 'integrations.detected_not_runtime_tested', 'info', 'inference', array( 'key' => 'contact-form-7' ) ) ), false, 'good', 'Integrations detected, not runtime-tested', 'configuration' ),

				'consent: source mismatch'                      => array( 'test_consent_verification', self::consent_data( true, $cmp ), array( $verify, array( 'consent.cmp_source_mismatch', 'medium', 'configuration', array( 'cmp_source' => 'complianz', 'suggested' => 'cookiebot' ) ) ), false, 'recommended', 'The consent source does not match the detected consent plugin', 'configuration' ),
				'consent: disabled with CMP'                    => array( 'test_consent_verification', self::consent_data( false, $cmp ), array( array( 'consent.disabled_with_cmp_detected', 'medium', 'inference' ) ), false, 'recommended', 'A consent plugin is detected but Consent Mode is off', 'configuration' ),
				'consent: enabled without CMP'                  => array( 'test_consent_verification', self::consent_data( true ), array( $verify, array( 'consent.enabled_without_cmp', 'low', 'inference' ) ), false, 'good', 'Consent Mode is on and no consent plugin was detected', 'configuration' ),
				'consent: needs verification'                   => array( 'test_consent_verification', self::consent_data( true, $cmp ), array( $verify ), false, 'good', 'Consent Mode is configured; its behaviour needs verification', 'configuration' ),
				'consent: off'                                  => array( 'test_consent_verification', self::consent_data( false ), array(), false, 'good', 'Consent Mode is off', 'configuration' ),

				'delivery: off, findings ignored'               => array( 'test_delivery_backlog', self::delivery_data( false, array( 'due_now' => 4, 'overdue_seconds' => 900 ) ), array( array( 'delivery.endpoint_missing', 'high', 'configuration' ), array( 'delivery.pending_past_retry_interval', 'high', 'runtime', array( 'due_now' => 4 ) ) ), false, 'good', 'Server-side delivery is off', 'configuration' ),
				'delivery: queue table not ready (as built)'    => array( 'test_delivery_backlog', self::delivery_data( true, array( 'ready' => false ) ), array( array( 'storage.table_not_ready', 'high', 'configuration', array( 'table' => 'queue' ) ) ), false, 'recommended', 'The delivery queue table is not ready', 'runtime' ),
				'delivery: queue table not ready at critical'   => array( 'test_delivery_backlog', self::delivery_data( true, array( 'ready' => false ) ), array( array( 'storage.table_not_ready', 'critical', 'configuration', array( 'table' => 'queue' ) ) ), false, 'critical', 'The delivery queue table is not ready', 'runtime' ),
				'delivery: backlog'                             => array( 'test_delivery_backlog', self::delivery_data( true, array( 'pending' => 6, 'due_now' => 4, 'overdue_seconds' => 900 ) ), array( array( 'delivery.pending_past_retry_interval', 'high', 'runtime', array( 'due_now' => 4 ) ) ), false, 'recommended', 'Pending deliveries are past the retry interval', 'runtime' ),
				'delivery: endpoint missing'                    => array( 'test_delivery_backlog', self::delivery_data( true ), array( array( 'delivery.endpoint_missing', 'high', 'configuration' ) ), false, 'recommended', 'Server-side delivery is on without an endpoint', 'configuration' ),
				'delivery: scheduler missing'                   => array( 'test_delivery_backlog', self::delivery_data( true ), array( array( 'delivery.scheduler_missing', 'medium', 'runtime' ) ), false, 'recommended', 'No scheduler is set to run the delivery queue', 'runtime' ),
				'delivery: failed rows'                         => array( 'test_delivery_backlog', self::delivery_data( true, array( 'failed' => 2 ) ), array( array( 'delivery.failed_rows_present', 'medium', 'runtime', array( 'failed' => 2 ) ) ), false, 'recommended', 'Some deliveries failed after all retries', 'runtime' ),
				'delivery: clean'                               => array( 'test_delivery_backlog', self::delivery_data( true, array( 'pending' => 1 ) ), array(), false, 'good', 'The delivery queue is within its retry interval', 'runtime' ),
			);
		}

		/**
		 * Run a service-backed test with a seeded envelope; the resolver throws for any other class.
		 *
		 * @param string $method    Test method.
		 * @param array  $data      Envelope data.
		 * @param array  $findings  Findings.
		 * @param bool   $truncated Whether the envelope is truncated.
		 * @return array<string,mixed>
		 */
		private static function run_test( string $method, array $data, array $findings = array(), bool $truncated = false ): array {
			list( $class, $schema ) = self::SERVICES[ $method ];
			$result                 = Site_Health_Test::seed_result( $schema, $data, $findings );
			if ( $truncated ) {
				$result->mark_truncated();
			}
			return ( new SiteHealth( Site_Health_Test::resolver( array( $class => $result ) ) ) )->{$method}();
		}

		/**
		 * Port of core's `validateIssueData()` (`wp-admin/js/site-health.js`, 6.5-branch and trunk) plus the
		 * status and badge checks of spec FR-004.
		 *
		 * @param string $key    Registration key.
		 * @param mixed  $result Result.
		 */
		private function assertSiteHealthResult( string $key, $result ): void {
			$this->assertTrue( Site_Health_Test::validate_issue_data( $result ), $key . ': WordPress would drop this result (string test, label and description required).' );
			$this->assertSame( $key, $result['test'], $key . ': test key' );
			$this->assertContains( $result['status'] ?? null, array( 'good', 'recommended', 'critical' ), $key . ': status' );
			$this->assertIsArray( $result['badge'] ?? null, $key . ': badge' );
			$this->assertIsString( $result['badge']['label'] ?? null, $key . ': badge label' );
			$this->assertIsString( $result['badge']['color'] ?? null, $key . ': badge color' );
		}

		/**
		 * Spec FR-005: exactly one of the two basis sentences, at the end.
		 *
		 * @param string $description Description.
		 * @param string $basis       Expected basis.
		 */
		private function assertEndsWithBasis( string $description, string $basis ): void {
			$expected = 'runtime' === $basis ? self::RUNTIME_SENTENCE : self::CONFIG_SENTENCE;
			$this->assertStringEndsWith( $expected . '</p>', $description );
			$this->assertSame( 1, substr_count( $description, self::RUNTIME_SENTENCE ) + substr_count( $description, self::CONFIG_SENTENCE ), 'Exactly one basis sentence.' );
			if ( 'runtime' !== $basis ) {
				$this->assertStringNotContainsString( self::RUNTIME_SENTENCE, $description, 'A configuration statement never uses the runtime sentence.' );
			}
		}

		/**
		 * Spec SEC-006: one paragraph written by the class, no other markup.
		 *
		 * @param string $description Description.
		 */
		private function assertOneParagraph( string $description ): void {
			$this->assertMatchesRegularExpression( '#^<p>.*</p>$#s', $description );
			$this->assertStringNotContainsString( '<', substr( $description, 3, -4 ) );
		}

		// ---------------------------------------------------------------------------------------------
		// User Story 4: shape and the two informational states (T006, T007, T037).
		// ---------------------------------------------------------------------------------------------

		/**
		 * T007: fails on base for the five legacy tests without `test`.
		 *
		 * @runInSeparateProcess
		 * @preserveGlobalState disabled
		 */
		public function test_every_legacy_result_carries_test_and_badge(): void {
			require_once dirname( __DIR__ ) . '/helpers/site-health-doubles.php';
			if ( ! function_exists( 'wc_get_orders' ) ) {
				function wc_get_orders( $args = array() ) {
					return array();
				}
			}
			$tests = ( new SiteHealth( Site_Health_Test::resolver( array() ) ) )->add_tests( array() )['direct'];
			$this->assertSame( array_keys( self::LEGACY_KEYS ), array_slice( array_keys( $tests ), 0, 6 ) );

			$states = array(
				'clicutcl_cache_detect'               => array( static function (): void {} ),
				'clicutcl_flyingpress_delay'          => array(
					static function (): void {},
					static function (): void {
						$GLOBALS['clicktrail_test_options']['active_plugins'] = array( 'flying-press/flying-press.php' );
					},
				),
				'clicutcl_js_seen'                    => array(
					static function (): void {},
					static function (): void {
						$GLOBALS['clicktrail_test_options']['clicutcl_sitehealth_status'] = array( 'js_last_seen' => time() );
					},
				),
				'clicutcl_cookie_seen'                => array(
					static function (): void {},
					static function (): void {
						$_COOKIE['attribution'] = 'utm_source=test';
					},
				),
				'clicutcl_conversion_semantics'       => array(
					static function (): void {},
					static function (): void {
						Option_Cache::set( 'clicutcl_attribution_settings', array( 'purchase_trigger' => 'paid' ) );
					},
				),
				'clicutcl_order_attribution_coverage' => array(
					static function (): void {
						$GLOBALS['clicktrail_test_transients']['clicutcl_order_attribution_coverage'] = array( 7 => array( 'total' => 2 ) );
					},
					static function (): void {
						$GLOBALS['clicktrail_test_transients']['clicutcl_order_attribution_coverage'] = array(
							7 => array(
								'total'      => 20,
								'attributed' => 2,
							),
						);
					},
				),
			);
			foreach ( $states as $key => $seeds ) {
				foreach ( $seeds as $seed ) {
					$seed();
					$this->assertSiteHealthResult( $key, call_user_func( $tests[ $key ]['test'] ) );
				}
			}
		}

		/**
		 * @return array<string,array{bool}>
		 */
		public static function consent_modes(): array {
			return array(
				'Consent Mode on'  => array( true ),
				'Consent Mode off' => array( false ),
			);
		}

		/**
		 * T037 / spec FR-025. Fails on base: `recommended` with the old label.
		 *
		 * @dataProvider consent_modes
		 */
		public function test_cookie_absent_is_good_and_says_it_is_expected( bool $consent ): void {
			$GLOBALS['clicktrail_test_options']['clicutcl_consent_mode'] = array( 'enabled' => $consent ? 1 : 0 );

			$result = ( new SiteHealth() )->test_cookie_seen();

			$this->assertSame( 'good', $result['status'] );
			$this->assertSame( 'Attribution cookie not in this admin request (expected unless you arrived from a tagged link)', $result['label'] );
			$this->assertSame( $consent ? self::COOKIE_ABSENT_CONSENT_ON : self::COOKIE_ABSENT_CONSENT_OFF, $result['description'] );
		}

		/**
		 * @return array<string,array{int|null}>
		 */
		public static function missing_heartbeats(): array {
			return array(
				'no option'       => array( null ),
				'ping 2 days old' => array( 2 * DAY_IN_SECONDS ),
			);
		}

		/**
		 * T037 / spec FR-025. Fails on base: `recommended` with the old label.
		 *
		 * @dataProvider missing_heartbeats
		 */
		public function test_missing_heartbeat_is_good_and_says_it_is_expected( ?int $age ): void {
			if ( null !== $age ) {
				$GLOBALS['clicktrail_test_options']['clicutcl_sitehealth_status'] = array( 'js_last_seen' => time() - $age );
			}

			$result = ( new SiteHealth() )->test_js_seen();

			$this->assertSame( 'good', $result['status'] );
			$this->assertSame( 'Admin diagnostics heartbeat not recorded in the last 24 hours (expected until a ClickTrail admin screen is opened)', $result['label'] );
			$this->assertSame( self::HEARTBEAT_MISSING, $result['description'] );
		}

		public function test_cookie_present_and_recent_heartbeat_keep_their_status_and_label(): void {
			$_COOKIE['attribution']                                           = 'utm_source=test';
			$GLOBALS['clicktrail_test_options']['clicutcl_sitehealth_status'] = array( 'js_last_seen' => time() - HOUR_IN_SECONDS );
			$health = new SiteHealth();

			$this->assertSame( array( 'good', 'Attribution cookie present in request' ), array( $health->test_cookie_seen()['status'], $health->test_cookie_seen()['label'] ) );
			$this->assertSame( array( 'good', 'Admin diagnostics script seen in the last 24h' ), array( $health->test_js_seen()['status'], $health->test_js_seen()['label'] ) );
		}

		/**
		 * T037: what the weekly cron check sees (no cookie, no heartbeat, no current user).
		 */
		public function test_cron_shaped_run_counts_neither_cookie_nor_heartbeat_as_recommended(): void {
			// Another test file declares wc_get_orders() in this process, so the coverage test is registered; serve it from its cache.
			$GLOBALS['clicktrail_test_transients']['clicutcl_order_attribution_coverage'] = array( 7 => array( 'total' => 0 ) );
			$health   = new SiteHealth( Site_Health_Test::resolver( array() ) );
			$statuses = array();
			foreach ( $health->add_tests( array() )['direct'] as $key => $test ) {
				if ( ! empty( $test['skip_cron'] ) ) {
					continue;
				}
				$statuses[ $key ] = call_user_func( $test['test'] )['status'];
			}

			$this->assertSame( 'good', $statuses['clicutcl_cookie_seen'] );
			$this->assertSame( 'good', $statuses['clicutcl_js_seen'] );
		}

		// ---------------------------------------------------------------------------------------------
		// User Story 1: service-backed tests (T011 to T015). Fail on base.
		// ---------------------------------------------------------------------------------------------

		public function test_registers_the_five_service_backed_tests(): void {
			$health = new SiteHealth();
			$tests  = $health->add_tests(
				array(
					'direct' => array(),
					'async'  => array( 'core_async' => array( 'label' => 'x' ) ),
				)
			);

			$this->assertSame( array( 'core_async' => array( 'label' => 'x' ) ), $tests['async'] );
			foreach ( self::LEGACY_KEYS as $key => $label ) {
				if ( 'clicutcl_order_attribution_coverage' === $key ) {
					continue;
				}
				$this->assertSame( $label, $tests['direct'][ $key ]['label'] );
			}
			foreach ( self::SERVICES as $method => $service ) {
				$entry = $tests['direct'][ $service[2] ] ?? null;
				$this->assertIsArray( $entry, $service[2] );
				$this->assertIsString( $entry['label'] );
				$this->assertSame( array( $health, $method ), $entry['test'] );
				$this->assertTrue( is_callable( $entry['test'] ) );
				$this->assertSame( in_array( $service[2], array( 'clicutcl_form_mapping', 'clicutcl_integration_evidence' ), true ), ! empty( $entry['skip_cron'] ), $service[2] . ': skip_cron' );
			}
			$this->assertArrayNotHasKey( 'async', ( new SiteHealth() )->add_tests( array() ) );
		}

		/**
		 * T012, T013, T015 (shape on every row).
		 *
		 * @dataProvider service_states
		 */
		public function test_service_backed_status_label_and_basis( string $method, array $data, array $findings, bool $truncated, string $status, string $label, string $basis ): void {
			$result = self::run_test( $method, $data, $findings, $truncated );

			$this->assertSiteHealthResult( self::SERVICES[ $method ][2], $result );
			$this->assertSame( array( $status, $label ), array( $result['status'], $result['label'] ) );
			$this->assertEndsWithBasis( $result['description'], $basis );
			$this->assertOneParagraph( $result['description'] );
			if ( 'test_capture_evidence' === $method ) {
				$this->assertStringContainsString( self::DEFINITION, $result['description'] );
				$this->assertStringNotContainsString( 'click ID was captured', $result['description'] );
				$this->assertStringNotContainsString( 'does not store', $result['description'] );
			}
		}

		/**
		 * T013: a finding the test does not list never changes its status.
		 *
		 * @dataProvider service_states
		 */
		public function test_unlisted_critical_finding_leaves_the_status_alone( string $method, array $data, array $findings, bool $truncated, string $status ): void {
			$findings[] = array( 'unrelated.condition', 'critical', 'runtime' );
			$findings[] = array( 'tracking.heartbeat_missing', 'critical', 'runtime' );
			$findings[] = array( 'compat.caching_detected', 'critical', 'inference' );

			$this->assertSame( $status, self::run_test( $method, $data, $findings, $truncated )['status'] );
		}

		/**
		 * Spec FR-026: without `data.conversions_seen` the test cannot tell a site with no conversion from
		 * one whose conversions lack campaign data, so it says so and recommends nothing.
		 */
		public function test_capture_evidence_without_conversions_seen_says_it_cannot_tell(): void {
			$result = self::run_test( 'test_capture_evidence', array_diff_key( self::tracking_data(), array( 'conversions_seen' => true ) ), array( array( 'tracking.no_attributed_conversion', 'medium', 'runtime' ) ) );

			$this->assertSame( 'good', $result['status'] );
			$this->assertStringContainsString( 'cannot tell yet whether any conversion is stored', $result['description'] );
		}

		/**
		 * The form test keeps capture off and no-field forms that the service's 20-finding cap dropped, and
		 * its label agrees with the description.
		 */
		public function test_form_mapping_reads_capture_off_past_the_finding_cap(): void {
			$result = self::run_test( 'test_form_mapping', self::capped_forms_data( 'off' ), self::capped_form_findings() );

			$this->assertSame( 'recommended', $result['status'] );
			$this->assertStringContainsString( 'Form builders with ClickTrail capture switched off: 1.', $result['description'] );
		}

		public function test_capture_evidence_states_the_order_counts_and_the_definition(): void {
			$week   = array(
				'available' => true,
				'windows'   => array(
					array(
						'days'           => 7,
						'total'          => 14,
						'attributed'     => 9,
						'consent_denied' => 2,
						'eligible'       => 12,
						'share'          => 75.0,
						'status'         => 'good',
					),
					array(
						'days'           => 30,
						'total'          => 40,
						'attributed'     => 20,
						'consent_denied' => 0,
						'eligible'       => 40,
						'share'          => 50.0,
						'status'         => 'good',
					),
				),
			);
			$result = self::run_test( 'test_capture_evidence', self::tracking_data( array( 'order_coverage' => $week ) ) );

			$this->assertStringContainsString( '9 of 12 eligible WooCommerce orders in the last 7 days carry a first-touch source or a click ID.', $result['description'] );
			$this->assertStringContainsString( self::DEFINITION, $result['description'] );

			$plain = self::run_test( 'test_capture_evidence', self::tracking_data() );
			$this->assertStringNotContainsString( 'WooCommerce', $plain['description'], 'No order line without WooCommerce.' );
		}

		public function test_form_mapping_counts_affected_forms_without_titles(): void {
			$result = self::run_test(
				'test_form_mapping',
				array(
					'builders'    => array( self::builder( array( self::form( 'none', '<script>TITLE-MARKER</script>' ), self::form( 'none', 'Quote' ), self::form( 'partial' ), self::form( 'connected' ) ) ) ),
					'total_forms' => 4,
				),
				array(
					array( 'forms.no_attribution_fields', 'medium', 'configuration', array( 'builder' => 'gravity', 'form_id' => 7 ) ),
					array( 'forms.more_findings', 'info', 'configuration', array( 'count' => 3 ) ),
				)
			);

			$this->assertStringContainsString( 'Forms found: 4. Of the forms inspected, 1 have all attribution fields, 1 have some and 2 have none.', $result['description'] );
			$this->assertStringContainsString( 'Further form issues not itemised: 3.', $result['description'] );
			$this->assertStringNotContainsString( 'TITLE-MARKER', $result['description'] );
			$this->assertStringNotContainsString( 'Quote', $result['description'] );
			$this->assertStringNotContainsString( 'Contact', $result['description'] );
		}

		public function test_truncated_form_inspection_says_so(): void {
			$result = self::run_test( 'test_form_mapping', array( 'builders' => array( self::builder( array( self::form( 'connected' ) ) ) ), 'total_forms' => 120 ), array(), true );

			$this->assertStringContainsString( 'Only the first forms were inspected.', $result['description'] );
		}

		public function test_integration_evidence_lists_five_escaped_names_and_counts_the_rest(): void {
			$items = array( self::item( '<b>Label</b>', 'detected_not_runtime_tested' ) );
			foreach ( array( 'B', 'C', 'D', 'E', 'F', 'G' ) as $name ) {
				$items[] = self::item( 'Plugin ' . $name, 'detected_not_runtime_tested' );
			}
			$result = self::run_test(
				'test_integration_evidence',
				array(
					'items'                  => $items,
					'runtime_keys_unmatched' => array( 'KEY-MARKER', 'other' ),
					'storage_ready'          => true,
				)
			);

			$this->assertStringContainsString( '&lt;b&gt;Label&lt;/b&gt;, Plugin B, Plugin C, Plugin D, Plugin E and 2 more.', $result['description'] );
			$this->assertStringNotContainsString( 'Plugin F', $result['description'] );
			$this->assertStringContainsString( 'Detected and switched on is not proof of capture: submit a test conversion and check ClickTrail &gt; Conversions.', $result['description'] );
			$this->assertStringContainsString( 'Stored conversions from integrations ClickTrail does not list: 2.', $result['description'] );
			$this->assertStringNotContainsString( 'KEY-MARKER', $result['description'] );
			$this->assertOneParagraph( $result['description'] );
		}

		public function test_consent_verification_names_mode_source_and_plugins(): void {
			$result = self::run_test(
				'test_consent_verification',
				self::consent_data(
					true,
					array(
						array(
							'key'   => 'cookiebot',
							'label' => '<i>Cookiebot</i>',
						),
					)
				),
				array( array( 'consent.needs_verification', 'info', 'configuration' ) )
			);

			$this->assertStringContainsString( 'Consent Mode is on (mode: strict, consent source: cookiebot).', $result['description'] );
			$this->assertStringContainsString( 'Consent plugins detected: &lt;i&gt;Cookiebot&lt;/i&gt;.', $result['description'] );
			$this->assertStringContainsString( 'Verify in a browser with consent denied and granted.', $result['description'] );
			$this->assertOneParagraph( $result['description'] );
		}

		public function test_delivery_backlog_shows_numbers_and_never_the_endpoint_or_error(): void {
			$result = self::run_test(
				'test_delivery_backlog',
				self::delivery_data(
					true,
					array(
						'pending'         => 6,
						'due_now'         => 4,
						'overdue_seconds' => 900,
					)
				),
				array( array( 'delivery.pending_past_retry_interval', 'high', 'runtime', array( 'due_now' => 4 ) ) )
			);

			$this->assertStringContainsString( 'Queue: 6 pending, 4 due now, 0 failed.', $result['description'] );
			$this->assertStringContainsString( 'The oldest due delivery has waited 900 seconds.', $result['description'] );
			$this->assertStringContainsString( 'The queue runs every 5 minutes; rows wait this long when WP-Cron is not running.', $result['description'] );
			$this->assertStringEndsWith( self::RUNTIME_SENTENCE . '</p>', $result['description'] );
		}

		/**
		 * T014: no marker, host or stored value in any of the five descriptions.
		 */
		public function test_no_stored_value_reaches_a_description(): void {
			$results = array(
				self::run_test( 'test_capture_evidence', self::tracking_data( array( 'cookie_scope' => array( 'scope' => 'custom', 'domain' => 'SCOPE-MARKER.example.test', 'reason' => 'ok' ) ) ) ),
				self::run_test( 'test_form_mapping', array( 'builders' => array( self::builder( array( self::form( 'none', '<script>TITLE-MARKER</script>' ) ) ) ), 'total_forms' => 1 ) ),
				self::run_test( 'test_integration_evidence', array( 'items' => array( self::item( 'Contact Form 7', 'runtime_observed' ) ), 'runtime_keys_unmatched' => array( 'KEY-MARKER' ), 'storage_ready' => true ) ),
				self::run_test( 'test_consent_verification', self::consent_data( true ) ),
				self::run_test( 'test_delivery_backlog', self::delivery_data( true ), array( array( 'delivery.failed_rows_present', 'medium', 'runtime' ) ) ),
			);

			foreach ( $results as $result ) {
				foreach ( array( 'TITLE-MARKER', 'KEY-MARKER', 'SCOPE-MARKER', 'ERR-MARKER', 'collect.example.test', 'http_401', 'Seeded finding.', 'Seeded evidence.' ) as $marker ) {
					$this->assertStringNotContainsString( $marker, $result['description'] );
					$this->assertStringNotContainsString( $marker, $result['label'] );
				}
				$this->assertOneParagraph( $result['description'] );
			}
		}

		/**
		 * T015 / spec FR-009.
		 */
		public function test_a_service_that_throws_gives_could_not_run_and_the_others_still_work(): void {
			$seeds   = array(
				'CLICUTCL\\Services\\Tracking_Health_Service' => new \RuntimeException( 'SQL failed in /home/site/wp-content/x.php from 203.0.113.5' ),
				'CLICUTCL\\Services\\Form_Inspection_Service' => Site_Health_Test::seed_result( 'clicktrail/form-inspection.v1', array( 'builders' => array(), 'total_forms' => 0 ) ),
				'CLICUTCL\\Services\\Integrations_Service'    => Site_Health_Test::seed_result( 'clicktrail/integrations.v1', array( 'items' => array(), 'runtime_keys_unmatched' => array(), 'storage_ready' => true ) ),
				'CLICUTCL\\Services\\Consent_Check_Service'   => Site_Health_Test::seed_result( 'clicktrail/consent-check.v1', self::consent_data( false ) ),
				'CLICUTCL\\Services\\Delivery_Health_Service' => Site_Health_Test::seed_result( 'clicktrail/delivery-health.v1', self::delivery_data( false ) ),
			);
			$health  = new SiteHealth( Site_Health_Test::resolver( $seeds ) );
			$failed  = $health->test_capture_evidence();

			$this->assertSiteHealthResult( 'clicutcl_capture_evidence', $failed );
			$this->assertSame( array( 'recommended', 'ClickTrail check could not run' ), array( $failed['status'], $failed['label'] ) );
			$this->assertSame( '<p>The check failed to run. Open ClickTrail &gt; Diagnostics for details.</p>', $failed['description'] );
			$this->assertStringNotContainsString( 'SQL', $failed['description'] );

			foreach ( array( 'test_form_mapping', 'test_integration_evidence', 'test_consent_verification', 'test_delivery_backlog' ) as $method ) {
				$result = $health->{$method}();
				$this->assertSame( 'good', $result['status'], $method );
				$this->assertNotSame( 'ClickTrail check could not run', $result['label'], $method );
			}
		}

		/**
		 * T015: a resolver that returns something other than a Result is treated as a failure.
		 */
		public function test_a_resolver_without_a_result_gives_could_not_run(): void {
			$health = new SiteHealth(
				static function () {
					return array( 'status' => 'ok' );
				}
			);

			$this->assertSame( 'ClickTrail check could not run', $health->test_delivery_backlog()['label'] );
		}

		/**
		 * T015 / spec FR-010.
		 */
		public function test_each_service_is_built_once_per_instance(): void {
			$GLOBALS['clicktrail_test_current_user_can'] = true;
			$seeds  = array(
				'CLICUTCL\\Services\\Compatibility_Service'   => Site_Health_Test::seed_result( 'clicktrail/compatibility.v1', array( 'caching' => array( 'WP Rocket' ) ) ),
				'CLICUTCL\\Services\\Tracking_Health_Service' => Site_Health_Test::seed_result( 'clicktrail/tracking-health.v1', self::tracking_data() ),
				'CLICUTCL\\Services\\Delivery_Health_Service' => Site_Health_Test::seed_result( 'clicktrail/delivery-health.v1', self::delivery_data( true ) ),
				'CLICUTCL\\Services\\Status_Service'          => Site_Health_Test::seed_result( 'clicktrail/status.v1', array( 'plugin_version' => '2.0.0' ) ),
				'CLICUTCL\\Services\\Consent_Check_Service'   => new \RuntimeException( 'boom' ),
			);
			$health = new SiteHealth( Site_Health_Test::resolver( $seeds ) );

			try {
				$health->test_cache_conflicts();
				$health->test_cache_conflicts();
				$health->test_capture_evidence();
				$health->test_capture_evidence();
				$health->test_delivery_backlog();
				$health->test_consent_verification();
				$health->test_consent_verification();
				$health->add_debug_information( array() );
			} finally {
				$GLOBALS['clicktrail_test_current_user_can'] = false;
			}

			$calls = Site_Health_Test::$calls;
			ksort( $calls );
			$expected = array_fill_keys( array_keys( $seeds ), 1 );
			ksort( $expected );
			$this->assertSame( $expected, $calls );
		}

		/**
		 * T015: each callback asks only for its own service (the resolver throws for any other class).
		 */
		public function test_each_callback_reads_only_its_own_service(): void {
			foreach ( self::service_states() as $name => $row ) {
				$result = self::run_test( $row[0], $row[1], $row[2], $row[3] );
				$this->assertNotSame( 'ClickTrail check could not run', $result['label'], $name );
				$this->assertSame( array( self::SERVICES[ $row[0] ][0] ), array_keys( Site_Health_Test::$calls ), $name );
			}
		}

		/**
		 * Spec FR-002 and SEC-007: the class reads no option, table or detector for the new tests and writes nothing.
		 */
		public function test_source_adds_no_query_write_or_request(): void {
			$source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/admin/class-sitehealth.php' );

			$this->assertStringNotContainsString( '$wpdb', $source );
			$this->assertStringNotContainsString( 'wp_remote_', $source );
			$this->assertStringNotContainsString( 'set_transient', $source );
			$this->assertSame( 1, substr_count( $source, 'update_option(' ), 'Only ajax_ping() writes.' );
			$this->assertSame( 3, substr_count( $source, 'get_option(' ), 'Only the heartbeat test, the cookie test and ajax_ping() read options, as on the base.' );
		}

		// ---------------------------------------------------------------------------------------------
		// User Story 3: the cache test reads the compatibility service (T026). Fails on base.
		// ---------------------------------------------------------------------------------------------

		private static function cache_result( array $caching ): array {
			return ( new SiteHealth( Site_Health_Test::resolver( array( 'CLICUTCL\\Services\\Compatibility_Service' => Site_Health_Test::seed_result( 'clicktrail/compatibility.v1', array( 'caching' => $caching ) ) ) ) ) )->test_cache_conflicts();
		}

		public function test_cache_without_layers_keeps_the_good_strings(): void {
			$result = self::cache_result( array() );

			$this->assertSiteHealthResult( 'clicutcl_cache_detect', $result );
			$this->assertSame( array( 'good', 'No common caching/conflict plugins detected', 'ClickTrail will still work best with JS injection enabled.' ), self::pinned( $result ) );
		}

		public function test_cache_maps_the_host_labels_back_to_the_legacy_wording(): void {
			$result = self::cache_result( array( 'WP Rocket', 'WP Engine', 'Cloudflare' ) );

			$this->assertSame(
				array( 'recommended', self::CACHE_RECOMMENDED_LABEL, "Detected: WP Rocket, WP Engine (host caching), Cloudflare (possible caching/optimization). Full-page caching can make hidden field values stale. Enable ClickTrail's client-side capture fallback." ),
				self::pinned( $result )
			);
		}

		/**
		 * @return array<string,array{string}>
		 */
		public static function new_cache_layers(): array {
			return array(
				'NitroPack'            => array( 'NitroPack' ),
				'SiteGround Optimizer' => array( 'SiteGround Optimizer' ),
				'W3 Total Cache'       => array( 'W3 Total Cache' ),
			);
		}

		/**
		 * Spec FR-020: the one intended output change of User Story 3.
		 *
		 * @dataProvider new_cache_layers
		 */
		public function test_cache_reports_the_layers_the_conflict_scan_knows( string $layer ): void {
			$result = self::cache_result( array( $layer ) );

			$this->assertSame( 'recommended', $result['status'] );
			$this->assertStringContainsString( 'Detected: ' . $layer . '.', $result['description'] );
		}

		public function test_cache_label_with_markup_is_escaped(): void {
			$this->assertStringContainsString( 'Detected: &lt;b&gt;X&lt;/b&gt;.', self::cache_result( array( '<b>X</b>' ) )['description'] );
		}

		/**
		 * Without the compatibility service the test reads the same detector directly.
		 *
		 * @runInSeparateProcess
		 * @preserveGlobalState disabled
		 */
		public function test_cache_falls_back_to_the_detector_when_the_service_fails(): void {
			require_once dirname( __DIR__ ) . '/helpers/site-health-doubles.php';
			define( 'W3TC_VERSION', '2.8' );
			define( 'WPE_APIKEY', 'x' );
			$health = new SiteHealth( Site_Health_Test::resolver( array( 'CLICUTCL\\Services\\Compatibility_Service' => new \RuntimeException( 'boom' ) ) ) );

			$this->assertSame(
				array( 'recommended', self::CACHE_RECOMMENDED_LABEL, "Detected: W3 Total Cache, WP Engine (host caching). Full-page caching can make hidden field values stale. Enable ClickTrail's client-side capture fallback." ),
				self::pinned( $health->test_cache_conflicts() )
			);
			$this->assertSame( 1, Site_Health_Test::$calls['CLICUTCL\\Services\\Compatibility_Service'] );
		}

		public function test_cache_source_holds_no_detection_of_its_own(): void {
			$source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/admin/class-sitehealth.php' );

			foreach ( array( 'WP_ROCKET_VERSION', 'LSCWP_V', 'WPCACHEHOME', 'AUTOPTIMIZE_PLUGIN_VERSION', 'HTTP_CF_RAY', 'WPE_APIKEY' ) as $needle ) {
				$this->assertStringNotContainsString( $needle, $source );
			}
		}
	}
}
