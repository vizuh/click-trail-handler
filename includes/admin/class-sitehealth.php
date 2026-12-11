<?php
/**
 * Site Health integration for ClickTrail.
 *
 * @package ClickTrail
 */

namespace CLICUTCL\Admin;

use CLICUTCL\Intelligence\Order_Attribution_Coverage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers ClickTrail Site Health tests and supporting AJAX handlers.
 */
class SiteHealth {
	private const OPTION_STATUS = 'clicutcl_sitehealth_status';

	/**
	 * Registers Site Health filters and hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'site_status_tests', array( $this, 'add_tests' ) );
		add_action( 'admin_init', array( $this, 'maybe_schedule_status_update' ) );
		add_action( 'wp_ajax_clicutcl_sitehealth_ping', array( $this, 'ajax_ping' ) );
	}

	/**
	 * Adds ClickTrail tests to the Site Health test list.
	 *
	 * @param array $tests Existing Site Health tests.
	 * @return array Tests array with ClickTrail tests appended.
	 */
	public function add_tests( array $tests ): array {
		$tests['direct']['clicutcl_cache_detect'] = array(
			'label' => __( 'ClickTrail: Caching/conflicts detected', 'click-trail-handler' ),
			'test'  => array( $this, 'test_cache_conflicts' ),
		);

		$tests['direct']['clicutcl_flyingpress_delay'] = array(
			'label' => __( 'ClickTrail: FlyingPress Delay JavaScript', 'click-trail-handler' ),
			'test'  => array( $this, 'test_flyingpress_delay' ),
		);

		$tests['direct']['clicutcl_js_seen'] = array(
			'label' => __( 'ClickTrail: Admin diagnostics script heartbeat', 'click-trail-handler' ),
			'test'  => array( $this, 'test_js_seen' ),
		);

		$tests['direct']['clicutcl_cookie_seen'] = array(
			'label' => __( 'ClickTrail: Attribution cookie readable', 'click-trail-handler' ),
			'test'  => array( $this, 'test_cookie_seen' ),
		);

		$tests['direct']['clicutcl_conversion_semantics'] = array(
			'label' => __( 'ClickTrail: Conversion semantics', 'click-trail-handler' ),
			'test'  => array( $this, 'test_conversion_semantics' ),
		);
		// Only on WooCommerce sites: the check counts orders and has nothing to measure otherwise.
		if ( Order_Attribution_Coverage::is_available() ) {
			$tests['direct']['clicutcl_order_attribution_coverage'] = array(
				'label' => __( 'ClickTrail: WooCommerce order attribution coverage', 'click-trail-handler' ),
				'test'  => array( $this, 'test_order_attribution_coverage' ),
			);
		}

		return $tests;
	}

	/**
	 * Detects caching or conflicting optimization plugins and host caching.
	 *
	 * @return array Site Health result describing detected caching layers.
	 */
	public function test_cache_conflicts(): array {
		$found = array();

		if ( defined( 'WP_ROCKET_VERSION' ) ) {
			$found[] = 'WP Rocket';
		}
		if ( defined( 'LSCWP_V' ) ) {
			$found[] = 'LiteSpeed Cache';
		}
		if ( defined( 'WPCACHEHOME' ) ) {
			$found[] = 'WP Super Cache';
		}
		if ( defined( 'AUTOPTIMIZE_PLUGIN_VERSION' ) ) {
			$found[] = 'Autoptimize';
		}

		// Host-level hints (best-effort).
		$wpe_api_key = filter_input( INPUT_SERVER, 'WPE_APIKEY', FILTER_UNSAFE_RAW );
		if ( defined( 'WPE_APIKEY' ) || ! empty( $wpe_api_key ) ) {
			$found[] = 'WP Engine (host caching)';
		}

		$cf_ray = filter_input( INPUT_SERVER, 'HTTP_CF_RAY', FILTER_UNSAFE_RAW );
		if ( ! empty( $cf_ray ) ) {
			$found[] = 'Cloudflare (possible caching/optimization)';
		}

		if ( empty( $found ) ) {
			return array(
				'status'      => 'good',
				'label'       => __( 'No common caching/conflict plugins detected', 'click-trail-handler' ),
				'description' => __( 'ClickTrail will still work best with JS injection enabled.', 'click-trail-handler' ),
			);
		}

		return array(
			'status'      => 'recommended',
			'label'       => __( 'Caching/optimization detected (client-side capture recommended)', 'click-trail-handler' ),
			'description' => sprintf(
				/* translators: %s: List of detected caching or conflict plugins. */
				__( 'Detected: %s. Full-page caching can make hidden field values stale. Enable ClickTrail\'s client-side capture fallback.', 'click-trail-handler' ),
				esc_html( implode( ', ', $found ) )
			),
		);
	}

	/**
	 * Warns when few recent WooCommerce orders carry attribution while orders keep arriving (#260).
	 *
	 * Looks at the last 7 days, leaves consent-denied orders out of the denominator, and needs a
	 * minimum number of eligible orders before judging. Threshold and minimum are filterable
	 * (`clicutcl_attribution_coverage_threshold`, `clicutcl_attribution_coverage_min_orders`).
	 *
	 * @return array Site Health result.
	 */
	public function test_order_attribution_coverage(): array {
		$coverage   = Order_Attribution_Coverage::get_coverage();
		$assessment = Order_Attribution_Coverage::assess( $coverage[7] ?? array() );

		if ( 'insufficient' === $assessment['status'] ) {
			return $this->coverage_result(
				array(
					'status'      => 'good',
					'label'       => __( 'Not enough recent WooCommerce orders to judge attribution coverage', 'click-trail-handler' ),
					'description' => esc_html(
						sprintf(
							/* translators: 1: eligible orders in the last 7 days, 2: minimum orders needed. */
							__( '%1$d eligible orders in the last 7 days; ClickTrail judges coverage from %2$d. Orders placed without consent are not counted.', 'click-trail-handler' ),
							$assessment['eligible'],
							$assessment['min_orders']
						)
					),
				)
			);
		}

		$summary = sprintf(
			/* translators: 1: orders with attribution, 2: eligible orders, 3: share in percent, 4: threshold in percent. */
			__( '%1$d of %2$d orders in the last 7 days carry attribution (%3$d%%; recommended at least %4$d%%). Orders placed without consent are not counted.', 'click-trail-handler' ),
			$assessment['attributed'],
			$assessment['eligible'],
			(int) floor( (float) $assessment['share'] ),
			$assessment['threshold']
		);

		if ( 'good' === $assessment['status'] ) {
			return $this->coverage_result(
				array(
					'status'      => 'good',
					'label'       => __( 'WooCommerce orders carry attribution', 'click-trail-handler' ),
					'description' => esc_html( $summary ),
				)
			);
		}

		return $this->coverage_result(
			array(
				'status'      => 'recommended',
				'label'       => __( 'Few recent WooCommerce orders carry attribution', 'click-trail-handler' ),
				'description' => esc_html(
					$summary . ' ' . __( 'Page caching, a script optimizer, or a theme or checkout change can stop capture. Buyers who only ever arrived direct and orders not placed at checkout (admin, REST, renewals) also count as without attribution. Run the Conflict Scan in ClickTrail Diagnostics.', 'click-trail-handler' )
				),
			)
		);
	}

	/**
	 * Add the keys WordPress needs to list an order coverage result on the Site Health screen.
	 *
	 * The Site Health script discards a result without a string `test` key.
	 *
	 * @param array $result Result with status, label and description.
	 * @return array Site Health result.
	 */
	private function coverage_result( array $result ): array {
		return array_merge(
			array(
				'test'  => 'clicutcl_order_attribution_coverage',
				'badge' => array(
					'label' => __( 'ClickTrail', 'click-trail-handler' ),
					'color' => 'blue',
				),
			),
			$result
		);
	}

	/**
	 * Warns when FlyingPress is active: its Delay JavaScript needs ClickTrail keywords excluded.
	 *
	 * @return array Site Health result.
	 */
	public function test_flyingpress_delay(): array {
		$warning = Setup_Detector::flyingpress_delay_warning();

		if ( '' === $warning ) {
			return array(
				'status'      => 'good',
				'label'       => __( 'FlyingPress is not active', 'click-trail-handler' ),
				'description' => __( 'No FlyingPress Delay JavaScript exclusion is needed.', 'click-trail-handler' ),
			);
		}

		return array(
			'status'      => 'recommended',
			'label'       => __( 'FlyingPress may delay ClickTrail scripts', 'click-trail-handler' ),
			'description' => esc_html( $warning ),
		);
	}

	/**
	 * Reports whether the admin diagnostics script has pinged recently.
	 *
	 * @return array Site Health result describing the heartbeat status.
	 */
	public function test_js_seen(): array {
		$status    = get_option( self::OPTION_STATUS, array() );
		$last_seen = isset( $status['js_last_seen'] ) ? absint( $status['js_last_seen'] ) : 0;

		if ( $last_seen && ( time() - $last_seen ) < DAY_IN_SECONDS ) {
			return array(
				'status'      => 'good',
				'label'       => __( 'Admin diagnostics script seen in the last 24h', 'click-trail-handler' ),
				'description' => __( 'A recent wp-admin heartbeat ping was recorded.', 'click-trail-handler' ),
			);
		}

		return array(
			'status'      => 'recommended',
			'label'       => __( 'Admin diagnostics script not seen recently', 'click-trail-handler' ),
			'description' => __( 'Open a ClickTrail admin screen (or Site Health) to refresh the diagnostics heartbeat.', 'click-trail-handler' ),
		);
	}

	/**
	 * Reports whether the attribution cookie was received in the request.
	 *
	 * @return array Site Health result describing the cookie status.
	 */
	public function test_cookie_seen(): array {
		// Server-side can only check if the cookie arrives in requests (best-effort).
		$cookie_name  = sanitize_key( (string) apply_filters( 'clicutcl_cookie_name', 'attribution' ) );
		$cookie_value = isset( $_COOKIE[ $cookie_name ] ) ? sanitize_text_field( wp_unslash( (string) $_COOKIE[ $cookie_name ] ) ) : '';
		$has_cookie   = '' !== $cookie_value;

		$options         = get_option( 'clicutcl_consent_mode', array() );
		$consent_enabled = ! empty( $options['enabled'] );

		$scope_line = $this->describe_cookie_scope() . ' ' . $this->describe_cookie_reissue();

		if ( $has_cookie ) {
			return array(
				'status'      => 'good',
				'label'       => __( 'Attribution cookie present in request', 'click-trail-handler' ),
				'description' => __( 'Server received the attribution cookie.', 'click-trail-handler' ) . ' ' . $scope_line,
			);
		}

		$description = __( 'This may be normal if no UTM visit occurred.', 'click-trail-handler' ) . ' ' . $scope_line;
		if ( $consent_enabled ) {
			$description .= ' ' . __( 'Note: Consent Mode is enabled. If you have not granted consent, no cookie will be set.', 'click-trail-handler' );
		} else {
			$description .= ' ' . __( 'Test by visiting a page with ?utm_source=test.', 'click-trail-handler' );
		}

		return array(
			'status'      => 'recommended',
			'label'       => __( 'Attribution cookie not present in request', 'click-trail-handler' ),
			'description' => $description,
		);
	}

	/**
	 * Reports when a purchase counts and whether a thank-you page counts as a lead (informational in both modes).
	 *
	 * @return array Site Health result.
	 */
	public function test_conversion_semantics(): array {
		$options = \CLICUTCL\Settings\Attribution_Settings::get_all();
		$paid    = \CLICUTCL\Settings\Attribution_Settings::PURCHASE_TRIGGER_PAID === \CLICUTCL\Settings\Attribution_Settings::get_purchase_trigger( $options );
		$labels  = array(
			'always'   => __( 'always (legacy)', 'click-trail-handler' ),
			'fallback' => __( 'only when no form submit was seen in the visit', 'click-trail-handler' ),
			'never'    => __( 'never', 'click-trail-handler' ),
		);
		$lead    = $labels[ \CLICUTCL\Settings\Attribution_Settings::get_thank_you_lead( $options ) ];

		$description = $paid
			? __( 'Purchase counts when the order is paid.', 'click-trail-handler' )
			: __( 'Purchase counts when the visitor reaches the thank-you page (legacy). See the migration notes in the ClickTrail documentation before switching to the paid order.', 'click-trail-handler' );
		/* translators: %s: thank-you lead mode. */
		$description .= ' ' . sprintf( __( 'Thank-you page counts as a lead: %s.', 'click-trail-handler' ), $lead );

		$hint = $this->describe_order_confirmation_template();
		if ( '' !== $hint ) {
			$description .= ' ' . $hint;
		}

		return array(
			'status'      => 'good',
			'label'       => $paid
				? __( 'ClickTrail counts purchases when the order is paid', 'click-trail-handler' )
				: __( 'ClickTrail counts purchases at the thank-you page', 'click-trail-handler' ),
			'description' => $description,
		);
	}

	/**
	 * Hint when a block theme's WooCommerce order-confirmation template has no "Additional information" block.
	 *
	 * The browser `purchase` and the `ct_thank_you_view` step print from `woocommerce_thankyou`, which the block
	 * order-confirmation template runs only inside that block; the server `purchase` does not depend on it.
	 *
	 * @return string Empty when not applicable or the block is present.
	 */
	private function describe_order_confirmation_template(): string {
		if ( ! class_exists( 'WooCommerce' ) || ! function_exists( 'wp_is_block_theme' ) || ! wp_is_block_theme() || ! function_exists( 'get_block_template' ) || ! function_exists( 'get_stylesheet' ) ) {
			return '';
		}

		$template = get_block_template( get_stylesheet() . '//order-confirmation', 'wp_template' );
		$content  = is_object( $template ) && isset( $template->content ) ? (string) $template->content : '';
		if ( false !== strpos( $content, 'wp:woocommerce/order-confirmation-additional-information' ) ) {
			return '';
		}

		return __( 'The WooCommerce order confirmation template does not appear to contain the "Additional information" block, so the thank-you page may not print the browser purchase or the ct_thank_you_view event. The server-side purchase is not affected.', 'click-trail-handler' );
	}

	/**
	 * One-line cookie scope summary, including the fallback reason when `registrable` or `custom` could not be applied.
	 *
	 * @return string
	 */
	private function describe_cookie_scope(): string {
		$options   = \CLICUTCL\Settings\Attribution_Settings::get_all();
		$requested = isset( $options['cookie_scope'] ) ? (string) $options['cookie_scope'] : 'host';
		$resolved  = \CLICUTCL\Core\Cookie_Scope::resolve_for_site( $options );

		if ( '' !== $resolved['domain'] ) {
			/* translators: 1: requested scope, 2: cookie domain. */
			return sprintf( __( 'Cookie scope: %1$s (%2$s).', 'click-trail-handler' ), $requested, $resolved['domain'] );
		}
		if ( 'host_scope' === $resolved['reason'] ) {
			return __( 'Cookie scope: host.', 'click-trail-handler' );
		}

		/* translators: 1: requested scope, 2: fallback reason code. */
		return sprintf( __( 'Cookie scope: host (fallback from %1$s: %2$s).', 'click-trail-handler' ), $requested, $resolved['reason'] );
	}

	/**
	 * One-line summary of the server re-issue of the attribution cookie (Safari ITP, #141).
	 *
	 * @return string
	 */
	private function describe_cookie_reissue(): string {
		$options = \CLICUTCL\Settings\Attribution_Settings::get_all();

		return ! empty( $options['attribution_cookie_reissue'] )
			? __( 'Attribution cookie server re-issue: on.', 'click-trail-handler' )
			: __( 'Attribution cookie server re-issue: off.', 'click-trail-handler' );
	}

	/**
	 * Placeholder for scheduling status updates; pings are stored from admin JS.
	 *
	 * @return void
	 */
	public function maybe_schedule_status_update(): void {
		// No cron needed; we store pings from admin JS.
	}

	/**
	 * Handles the admin AJAX heartbeat ping and records the last-seen time.
	 *
	 * @return void
	 */
	public function ajax_ping(): void {
		check_ajax_referer( 'clicutcl_sitehealth', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error(
				array(
					'message' => __( 'Forbidden', 'click-trail-handler' ),
				),
				403
			);
		}

		$status                 = get_option( self::OPTION_STATUS, array() );
		$status['js_last_seen'] = time();
		update_option( self::OPTION_STATUS, $status, false );

		wp_send_json_success( array( 'ok' => true ) );
	}
}
