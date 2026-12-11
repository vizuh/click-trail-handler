<?php
/**
 * Site Health integration for ClickTrail.
 *
 * @package ClickTrail
 */

namespace CLICUTCL\Admin;

use CLICUTCL\Intelligence\Order_Attribution_Coverage;
use CLICUTCL\Services\Access;
use CLICUTCL\Services\Compatibility_Service;
use CLICUTCL\Services\Consent_Check_Service;
use CLICUTCL\Services\Delivery_Health_Service;
use CLICUTCL\Services\Form_Inspection_Service;
use CLICUTCL\Services\Integrations_Service;
use CLICUTCL\Services\Redactor;
use CLICUTCL\Services\Result;
use CLICUTCL\Services\Status_Service;
use CLICUTCL\Services\Tracking_Health_Service;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers ClickTrail Site Health tests, the Site Health Info section and supporting AJAX handlers.
 *
 * The service-backed tests and the Info section render envelopes of the read-only services (spec 040);
 * they read no option, table, constant or detector themselves (spec 043).
 */
class SiteHealth {
	private const OPTION_STATUS = 'clicutcl_sitehealth_status';

	/**
	 * Most fields in the `clicktrail` Info section.
	 */
	public const MAX_DEBUG_FIELDS = 30;

	/**
	 * Most names listed in one test description; the rest are counted.
	 */
	private const MAX_NAMES = 5;

	/**
	 * Most items in a list shown in the Info section; the rest are counted.
	 */
	private const MAX_DEBUG_ITEMS = 10;

	/**
	 * Most characters of an Info section value.
	 */
	private const MAX_DEBUG_CHARS = 200;

	/**
	 * Host labels of `Setup_Detector::detect_caching()` => the wording this test used before it read
	 * the compatibility service.
	 */
	private const LEGACY_CACHE_LABELS = array(
		'WP Engine'  => 'WP Engine (host caching)',
		'Cloudflare' => 'Cloudflare (possible caching/optimization)',
	);

	/**
	 * Finding codes each service-backed test considers (spec FR-003). Any other code leaves its status alone.
	 */
	private const CAPTURE_CODES     = array( 'tracking.no_attributed_conversion' );
	private const FORM_CODES        = array( 'integrations.detected_capture_off', 'forms.no_attribution_fields', 'forms.attribution_fields_partial', 'forms.more_findings' );
	private const INTEGRATION_CODES = array( 'integrations.detected_capture_off', 'integrations.detected_not_runtime_tested' );
	private const CONSENT_CODES     = array( 'consent.cmp_source_mismatch', 'consent.disabled_with_cmp_detected', 'consent.enabled_without_cmp', 'consent.needs_verification' );
	private const DELIVERY_CODES    = array( 'storage.table_not_ready', 'delivery.pending_past_retry_interval', 'delivery.endpoint_missing', 'delivery.scheduler_missing', 'delivery.failed_rows_present' );

	/**
	 * Builds a service result: `fn( string $service_class ): Result`. Null calls `$service_class::build()`.
	 *
	 * @var callable|null
	 */
	private $resolver;

	/**
	 * Envelope per service class for this instance; null when the service is missing or threw.
	 *
	 * @var array<string,array<string,mixed>|null>
	 */
	private $envelopes = array();

	/**
	 * Constructor.
	 *
	 * @param callable|null $resolver Test seam: returns the `Services\Result` for a service class.
	 */
	public function __construct( ?callable $resolver = null ) {
		$this->resolver = $resolver;
	}

	/**
	 * Registers Site Health filters and hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'site_status_tests', array( $this, 'add_tests' ) );
		add_filter( 'debug_information', array( $this, 'add_debug_information' ) );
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

		// Service-backed tests (spec 043): each only when its service exists, so a partial deploy keeps the legacy tests.
		$services = array(
			'clicutcl_capture_evidence'     => array( Tracking_Health_Service::class, __( 'ClickTrail: Attribution capture evidence', 'click-trail-handler' ), 'test_capture_evidence' ),
			'clicutcl_form_mapping'         => array( Form_Inspection_Service::class, __( 'ClickTrail: Form attribution fields', 'click-trail-handler' ), 'test_form_mapping' ),
			'clicutcl_integration_evidence' => array( Integrations_Service::class, __( 'ClickTrail: Integrations runtime evidence', 'click-trail-handler' ), 'test_integration_evidence' ),
			'clicutcl_consent_verification' => array( Consent_Check_Service::class, __( 'ClickTrail: Consent Mode verification', 'click-trail-handler' ), 'test_consent_verification' ),
			'clicutcl_delivery_backlog'     => array( Delivery_Health_Service::class, __( 'ClickTrail: Server-side delivery queue', 'click-trail-handler' ), 'test_delivery_backlog' ),
		);
		foreach ( $services as $key => $service ) {
			if ( ! class_exists( Result::class ) || ! class_exists( $service[0] ) ) {
				continue;
			}
			$tests['direct'][ $key ] = array(
				'label' => $service[1],
				'test'  => array( $this, $service[2] ),
			);
		}
		// Not in the weekly background check: form inspection reads every form of each builder, and
		// integration evidence reads the distinct integration keys of every stored conversion (no index
		// covers `integration`, so its cost grows with the touch events table).
		foreach ( array( 'clicutcl_form_mapping', 'clicutcl_integration_evidence' ) as $heavy ) {
			if ( isset( $tests['direct'][ $heavy ] ) ) {
				$tests['direct'][ $heavy ]['skip_cron'] = true;
			}
		}

		return $tests;
	}

	/**
	 * Detects caching or conflicting optimization plugins and host caching.
	 *
	 * @return array Site Health result describing detected caching layers.
	 */
	public function test_cache_conflicts(): array {
		$envelope = $this->envelope( Compatibility_Service::class );
		$labels   = null !== $envelope && isset( $envelope['data']['caching'] ) && is_array( $envelope['data']['caching'] )
			? $envelope['data']['caching']
			: Setup_Detector::detect_caching();

		$found = array();
		foreach ( $labels as $label ) {
			$label   = (string) $label;
			$found[] = self::LEGACY_CACHE_LABELS[ $label ] ?? $label;
		}

		if ( empty( $found ) ) {
			return $this->result(
				'clicutcl_cache_detect',
				'good',
				__( 'No common caching/conflict plugins detected', 'click-trail-handler' ),
				__( 'ClickTrail will still work best with JS injection enabled.', 'click-trail-handler' )
			);
		}

		return $this->result(
			'clicutcl_cache_detect',
			'recommended',
			__( 'Caching/optimization detected (client-side capture recommended)', 'click-trail-handler' ),
			sprintf(
				/* translators: %s: List of detected caching or conflict plugins. */
				__( 'Detected: %s. Full-page caching can make hidden field values stale. Enable ClickTrail\'s client-side capture fallback.', 'click-trail-handler' ),
				esc_html( implode( ', ', $found ) )
			)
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
			return $this->result(
				'clicutcl_order_attribution_coverage',
				'good',
				__( 'Not enough recent WooCommerce orders to judge attribution coverage', 'click-trail-handler' ),
				esc_html(
					sprintf(
						/* translators: 1: eligible orders in the last 7 days, 2: minimum orders needed. */
						__( '%1$d eligible orders in the last 7 days; ClickTrail judges coverage from %2$d. Orders placed without consent are not counted.', 'click-trail-handler' ),
						$assessment['eligible'],
						$assessment['min_orders']
					)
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
			return $this->result(
				'clicutcl_order_attribution_coverage',
				'good',
				__( 'WooCommerce orders carry attribution', 'click-trail-handler' ),
				esc_html( $summary )
			);
		}

		return $this->result(
			'clicutcl_order_attribution_coverage',
			'recommended',
			__( 'Few recent WooCommerce orders carry attribution', 'click-trail-handler' ),
			esc_html(
				$summary . ' ' . __( 'Page caching, a script optimizer, or a theme or checkout change can stop capture. Buyers who only ever arrived direct and orders not placed at checkout (admin, REST, renewals) also count as without attribution. Run the Conflict Scan in ClickTrail Diagnostics.', 'click-trail-handler' )
			)
		);
	}

	/**
	 * A Site Health result with the keys WordPress needs to list it.
	 *
	 * The Site Health script discards a result without a string `test` key (`validateIssueData()` in
	 * `wp-admin/js/site-health.js`), so every ClickTrail test returns through here.
	 *
	 * @param string $test        Registration key.
	 * @param string $status      `good`, `recommended` or `critical`.
	 * @param string $label       Plain-text label.
	 * @param string $description HTML description; every dynamic value already escaped.
	 * @return array{test:string,badge:array{label:string,color:string},status:string,label:string,description:string}
	 */
	private function result( string $test, string $status, string $label, string $description ): array {
		return array(
			'test'        => $test,
			'badge'       => array(
				'label' => __( 'ClickTrail', 'click-trail-handler' ),
				'color' => 'blue',
			),
			'status'      => $status,
			'label'       => $label,
			'description' => $description,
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
			return $this->result(
				'clicutcl_flyingpress_delay',
				'good',
				__( 'FlyingPress is not active', 'click-trail-handler' ),
				__( 'No FlyingPress Delay JavaScript exclusion is needed.', 'click-trail-handler' )
			);
		}

		return $this->result(
			'clicutcl_flyingpress_delay',
			'recommended',
			__( 'FlyingPress may delay ClickTrail scripts', 'click-trail-handler' ),
			esc_html( $warning )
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
			return $this->result(
				'clicutcl_js_seen',
				'good',
				__( 'Admin diagnostics script seen in the last 24h', 'click-trail-handler' ),
				__( 'A recent wp-admin heartbeat ping was recorded.', 'click-trail-handler' )
			);
		}

		// Informational (spec 043 FR-025): the heartbeat only records that a ClickTrail admin screen was opened.
		return $this->result(
			'clicutcl_js_seen',
			'good',
			__( 'Admin diagnostics heartbeat not recorded in the last 24 hours (expected until a ClickTrail admin screen is opened)', 'click-trail-handler' ),
			__( 'Open a ClickTrail admin screen (or Site Health) to refresh the diagnostics heartbeat.', 'click-trail-handler' )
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
			return $this->result(
				'clicutcl_cookie_seen',
				'good',
				__( 'Attribution cookie present in request', 'click-trail-handler' ),
				__( 'Server received the attribution cookie.', 'click-trail-handler' ) . ' ' . $scope_line
			);
		}

		$description = __( 'This may be normal if no UTM visit occurred.', 'click-trail-handler' ) . ' ' . $scope_line;
		if ( $consent_enabled ) {
			$description .= ' ' . __( 'Note: Consent Mode is enabled. If you have not granted consent, no cookie will be set.', 'click-trail-handler' );
		} else {
			$description .= ' ' . __( 'Test by visiting a page with ?utm_source=test.', 'click-trail-handler' );
		}

		// Informational (spec 043 FR-025): cron and most admin requests carry no attribution cookie.
		return $this->result(
			'clicutcl_cookie_seen',
			'good',
			__( 'Attribution cookie not in this admin request (expected unless you arrived from a tagged link)', 'click-trail-handler' ),
			$description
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

		return $this->result(
			'clicutcl_conversion_semantics',
			'good',
			$paid
				? __( 'ClickTrail counts purchases when the order is paid', 'click-trail-handler' )
				: __( 'ClickTrail counts purchases at the thank-you page', 'click-trail-handler' ),
			$description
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
	 * The domain comes from the home URL host, so every interpolated value is escaped (spec 043 FR-022).
	 *
	 * @return string
	 */
	private function describe_cookie_scope(): string {
		$options   = \CLICUTCL\Settings\Attribution_Settings::get_all();
		$requested = isset( $options['cookie_scope'] ) ? (string) $options['cookie_scope'] : 'host';
		$resolved  = \CLICUTCL\Core\Cookie_Scope::resolve_for_site( $options );

		if ( '' !== $resolved['domain'] ) {
			/* translators: 1: requested scope, 2: cookie domain. */
			return sprintf( __( 'Cookie scope: %1$s (%2$s).', 'click-trail-handler' ), esc_html( $requested ), esc_html( $resolved['domain'] ) );
		}
		if ( 'host_scope' === $resolved['reason'] ) {
			return __( 'Cookie scope: host.', 'click-trail-handler' );
		}

		/* translators: 1: requested scope, 2: fallback reason code. */
		return sprintf( __( 'Cookie scope: host (fallback from %1$s: %2$s).', 'click-trail-handler' ), esc_html( $requested ), esc_html( $resolved['reason'] ) );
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
	 * Whether a stored conversion or a WooCommerce order shows that attribution capture works.
	 *
	 * Reads `Tracking_Health_Service` only. The runtime sentence is used only when a stored conversion
	 * or an order window carries campaign data (spec 043 FR-006).
	 *
	 * @return array Site Health result.
	 */
	public function test_capture_evidence(): array {
		$test     = 'clicutcl_capture_evidence';
		$envelope = $this->envelope( Tracking_Health_Service::class );
		if ( null === $envelope ) {
			return $this->unavailable_result( $test );
		}
		$data       = $envelope['data'];
		$findings   = $envelope['findings'];
		$sentences  = array( __( 'Campaign data means a source with a medium or campaign (from UTMs or an ad click).', 'click-trail-handler' ) );
		$coverage   = isset( $data['order_coverage'] ) && is_array( $data['order_coverage'] ) ? $data['order_coverage'] : array();
		$windows    = ! empty( $coverage['available'] ) && isset( $coverage['windows'] ) && is_array( $coverage['windows'] ) ? $coverage['windows'] : array();
		$order_seen = false;
		$week       = null;
		foreach ( $windows as $window ) {
			if ( ! is_array( $window ) ) {
				continue;
			}
			if ( absint( $window['attributed'] ?? 0 ) > 0 ) {
				$order_seen = true;
			}
			if ( 7 === (int) ( $window['days'] ?? 0 ) ) {
				$week = $window;
			}
		}

		if ( empty( $data['storage_ready'] ) ) {
			$sentences[] = __( 'The ClickTrail conversions table is not ready, so no stored conversion was read.', 'click-trail-handler' );
			return $this->result(
				$test,
				'recommended',
				__( 'Conversion storage is not ready, so capture cannot be observed', 'click-trail-handler' ),
				$this->describe( $sentences, 'configuration' )
			);
		}

		if ( null !== $week ) {
			$sentences[] = sprintf(
				/* translators: 1: orders with a first-touch source or click ID, 2: eligible orders. */
				__( '%1$s of %2$s eligible WooCommerce orders in the last 7 days carry a first-touch source or a click ID.', 'click-trail-handler' ),
				number_format_i18n( absint( $week['attributed'] ?? 0 ) ),
				number_format_i18n( absint( $week['eligible'] ?? 0 ) )
			);
		}

		if ( ! empty( $data['attributed_conversion_seen'] ) ) {
			return $this->result( $test, 'good', __( 'A stored conversion carries campaign data', 'click-trail-handler' ), $this->describe( $sentences, 'runtime' ) );
		}
		if ( $order_seen ) {
			return $this->result( $test, 'good', __( 'Recent WooCommerce orders carry campaign data', 'click-trail-handler' ), $this->describe( $sentences, 'runtime' ) );
		}
		// Matched before the rule: a site with no conversion at all has nothing to fix (spec 043 FR-026).
		if ( array_key_exists( 'conversions_seen', $data ) && false === $data['conversions_seen'] ) {
			return $this->result( $test, 'good', __( 'No conversions recorded yet', 'click-trail-handler' ), $this->describe( $sentences, 'configuration' ) );
		}
		// Without `conversions_seen` a site with no conversion cannot be told apart from one whose
		// conversions all lack campaign data, so nothing is recommended (spec 043 FR-026).
		if ( ! isset( $data['conversions_seen'] ) || true !== $data['conversions_seen'] ) {
			$sentences[] = __( 'ClickTrail cannot tell yet whether any conversion is stored, so this is not reported as a problem.', 'click-trail-handler' );
			return $this->result( $test, 'good', __( 'No stored conversion carries campaign data yet', 'click-trail-handler' ), $this->describe( $sentences, 'configuration' ) );
		}

		return $this->result(
			$test,
			$this->worst_status( $findings, self::CAPTURE_CODES ),
			__( 'No stored conversion carries campaign data yet', 'click-trail-handler' ),
			$this->describe( $sentences, 'configuration' )
		);
	}

	/**
	 * Whether the forms of the supported builders carry the ClickTrail attribution fields.
	 *
	 * Reads `Form_Inspection_Service` only. A field in a form definition is configuration, not a
	 * captured submission. No form title or id is printed.
	 *
	 * @return array Site Health result.
	 */
	public function test_form_mapping(): array {
		$test     = 'clicutcl_form_mapping';
		$envelope = $this->envelope( Form_Inspection_Service::class );
		if ( null === $envelope ) {
			return $this->unavailable_result( $test );
		}
		$data     = $envelope['data'];
		$findings = $envelope['findings'];
		$builders = isset( $data['builders'] ) && is_array( $data['builders'] ) ? $data['builders'] : array();

		if ( array() === $builders ) {
			return $this->result(
				$test,
				'good',
				__( 'No supported form builder is active', 'click-trail-handler' ),
				$this->describe( array( __( 'Field checks cover Gravity Forms, WPForms, Formidable Forms and Forminator.', 'click-trail-handler' ) ), 'configuration' )
			);
		}

		$states      = array(
			'connected' => 0,
			'partial'   => 0,
			'none'      => 0,
		);
		$capture_off = 0;
		foreach ( $builders as $builder ) {
			if ( ! is_array( $builder ) ) {
				continue;
			}
			if ( isset( $builder['capture_enabled'] ) && false === $builder['capture_enabled'] ) {
				++$capture_off;
			}
			foreach ( isset( $builder['forms'] ) && is_array( $builder['forms'] ) ? $builder['forms'] : array() as $form ) {
				$state = is_array( $form ) && isset( $form['state'] ) ? (string) $form['state'] : 'none';
				if ( isset( $states[ $state ] ) ) {
					++$states[ $state ];
				}
			}
		}

		$sentences = array(
			sprintf(
				/* translators: 1: forms found, 2: forms with all fields, 3: forms with some fields, 4: forms with no fields. */
				__( 'Forms found: %1$s. Of the forms inspected, %2$s have all attribution fields, %3$s have some and %4$s have none.', 'click-trail-handler' ),
				number_format_i18n( absint( $data['total_forms'] ?? 0 ) ),
				number_format_i18n( $states['connected'] ),
				number_format_i18n( $states['partial'] ),
				number_format_i18n( $states['none'] )
			),
		);
		if ( $capture_off > 0 ) {
			$sentences[] = sprintf(
				/* translators: %s: number of form builders. */
				__( 'Form builders with ClickTrail capture switched off: %s.', 'click-trail-handler' ),
				number_format_i18n( $capture_off )
			);
		}
		$more = $this->finding_context_int( $findings, 'forms.more_findings', 'count' );
		if ( $more > 0 ) {
			$sentences[] = sprintf(
				/* translators: %s: number of further form issues. */
				__( 'Further form issues not itemised: %s.', 'click-trail-handler' ),
				number_format_i18n( $more )
			);
		}
		if ( ! empty( $envelope['truncated'] ) ) {
			$sentences[] = __( 'Only the first forms were inspected.', 'click-trail-handler' );
		}

		// The service keeps only its first findings, in form order, so a medium problem listed after
		// many low ones can be cut off. The data of every builder and inspected form is read as well.
		$status = $this->worst_status( $findings, self::FORM_CODES );
		if ( $capture_off > 0 || $this->count_findings( $findings, 'integrations.detected_capture_off' ) > 0 ) {
			$label  = __( 'A form builder is active with ClickTrail capture off', 'click-trail-handler' );
			$status = 'good' === $status ? 'recommended' : $status;
		} elseif ( $states['none'] > 0 || $this->count_findings( $findings, 'forms.no_attribution_fields' ) > 0 ) {
			$label  = __( 'Some forms have no attribution fields', 'click-trail-handler' );
			$status = 'good' === $status ? 'recommended' : $status;
		} elseif ( $states['partial'] > 0 || $this->count_findings( $findings, 'forms.attribution_fields_partial' ) > 0 ) {
			$label = __( 'Some forms have only part of the attribution fields', 'click-trail-handler' );
		} else {
			$label = __( 'Forms carry the attribution fields', 'click-trail-handler' );
		}

		return $this->result( $test, $status, $label, $this->describe( $sentences, 'configuration' ) );
	}

	/**
	 * Which detected integrations have a stored conversion, and which are only detected.
	 *
	 * Reads `Integrations_Service` only. Labels come from plugin constants; integration keys found only
	 * in storage are counted, never printed.
	 *
	 * @return array Site Health result.
	 */
	public function test_integration_evidence(): array {
		$test     = 'clicutcl_integration_evidence';
		$envelope = $this->envelope( Integrations_Service::class );
		if ( null === $envelope ) {
			return $this->unavailable_result( $test );
		}
		$data     = $envelope['data'];
		$findings = $envelope['findings'];
		$by_state = array(
			'detected_capture_off'        => array(),
			'detected_not_runtime_tested' => array(),
			'runtime_observed'            => array(),
		);
		foreach ( isset( $data['items'] ) && is_array( $data['items'] ) ? $data['items'] : array() as $item ) {
			$state = is_array( $item ) && isset( $item['state'] ) ? (string) $item['state'] : '';
			if ( isset( $by_state[ $state ] ) ) {
				$by_state[ $state ][] = (string) ( $item['label'] ?? '' );
			}
		}

		$sentences = array();
		if ( array() !== $by_state['detected_capture_off'] ) {
			/* translators: %s: integration names. */
			$sentences[] = sprintf( __( 'Detected with capture switched off: %s.', 'click-trail-handler' ), $this->names( $by_state['detected_capture_off'] ) );
		}
		if ( array() !== $by_state['detected_not_runtime_tested'] ) {
			/* translators: %s: integration names. */
			$sentences[] = sprintf( __( 'Detected, no stored conversion yet: %s.', 'click-trail-handler' ), $this->names( $by_state['detected_not_runtime_tested'] ) );
			$sentences[] = __( 'Detected and switched on is not proof of capture: submit a test conversion and check ClickTrail > Conversions.', 'click-trail-handler' );
		}
		if ( array() !== $by_state['runtime_observed'] ) {
			/* translators: %s: integration names. */
			$sentences[] = sprintf( __( 'Stored conversions seen from: %s.', 'click-trail-handler' ), $this->names( $by_state['runtime_observed'] ) );
		}
		$unmatched = isset( $data['runtime_keys_unmatched'] ) && is_array( $data['runtime_keys_unmatched'] ) ? count( $data['runtime_keys_unmatched'] ) : 0;
		if ( $unmatched > 0 ) {
			$sentences[] = sprintf(
				/* translators: %s: number of stored integration keys. */
				__( 'Stored conversions from integrations ClickTrail does not list: %s.', 'click-trail-handler' ),
				number_format_i18n( $unmatched )
			);
		}
		if ( empty( $data['storage_ready'] ) ) {
			$sentences[] = __( 'Conversion storage is not ready, so no integration can be confirmed.', 'click-trail-handler' );
		}

		$basis = 'configuration';
		if ( array() !== $by_state['detected_capture_off'] ) {
			$label = __( 'An integration is detected with capture switched off', 'click-trail-handler' );
		} elseif ( array() !== $by_state['detected_not_runtime_tested'] ) {
			$label = __( 'Integrations detected, not runtime-tested', 'click-trail-handler' );
		} elseif ( array() !== $by_state['runtime_observed'] ) {
			$label = __( 'Detected integrations have stored conversions', 'click-trail-handler' );
			$basis = 'runtime';
		} else {
			$label       = __( 'No supported integration detected', 'click-trail-handler' );
			$sentences[] = __( 'No supported form, commerce or membership plugin is active.', 'click-trail-handler' );
		}

		return $this->result( $test, $this->worst_status( $findings, self::INTEGRATION_CODES ), $label, $this->describe( $sentences, $basis ) );
	}

	/**
	 * Whether the Consent Mode configuration matches the detected consent plugins.
	 *
	 * Reads `Consent_Check_Service` only. wp-admin cannot observe a visitor's consent decision, so the
	 * basis is always configuration.
	 *
	 * @return array Site Health result.
	 */
	public function test_consent_verification(): array {
		$test     = 'clicutcl_consent_verification';
		$envelope = $this->envelope( Consent_Check_Service::class );
		if ( null === $envelope ) {
			return $this->unavailable_result( $test );
		}
		$data     = $envelope['data'];
		$findings = $envelope['findings'];
		$mode     = isset( $data['consent_mode'] ) && is_array( $data['consent_mode'] ) ? $data['consent_mode'] : array();
		$enabled  = ! empty( $mode['enabled'] );
		$cmps     = array();
		foreach ( isset( $data['detected_cmps'] ) && is_array( $data['detected_cmps'] ) ? $data['detected_cmps'] : array() as $cmp ) {
			if ( is_array( $cmp ) ) {
				$cmps[] = (string) ( $cmp['label'] ?? '' );
			}
		}

		$sentences = array(
			$enabled
				? sprintf(
					/* translators: 1: consent mode, 2: consent source. */
					__( 'Consent Mode is on (mode: %1$s, consent source: %2$s).', 'click-trail-handler' ),
					(string) ( $mode['mode'] ?? '' ),
					(string) ( $mode['cmp_source'] ?? '' )
				)
				: __( 'Consent Mode is off.', 'click-trail-handler' ),
			array() === $cmps
				? __( 'No consent plugin detected.', 'click-trail-handler' )
				/* translators: %s: consent plugin names. */
				: sprintf( __( 'Consent plugins detected: %s.', 'click-trail-handler' ), $this->names( $cmps ) ),
		);
		if ( $enabled ) {
			$sentences[] = __( 'ClickTrail cannot observe a visitor\'s consent decision from wp-admin. Verify in a browser with consent denied and granted.', 'click-trail-handler' );
		}

		if ( $this->count_findings( $findings, 'consent.cmp_source_mismatch' ) > 0 ) {
			$label = __( 'The consent source does not match the detected consent plugin', 'click-trail-handler' );
		} elseif ( $this->count_findings( $findings, 'consent.disabled_with_cmp_detected' ) > 0 ) {
			$label = __( 'A consent plugin is detected but Consent Mode is off', 'click-trail-handler' );
		} elseif ( $this->count_findings( $findings, 'consent.enabled_without_cmp' ) > 0 ) {
			$label = __( 'Consent Mode is on and no consent plugin was detected', 'click-trail-handler' );
		} elseif ( $this->count_findings( $findings, 'consent.needs_verification' ) > 0 ) {
			$label = __( 'Consent Mode is configured; its behaviour needs verification', 'click-trail-handler' );
		} else {
			$label = __( 'Consent Mode is off', 'click-trail-handler' );
		}

		return $this->result( $test, $this->worst_status( $findings, self::CONSENT_CODES ), $label, $this->describe( $sentences, 'configuration' ) );
	}

	/**
	 * Whether the server-side delivery queue is moving.
	 *
	 * Reads `Delivery_Health_Service` only, and only its counts: never the endpoint, the adapter or the
	 * last error. Performs no request, requeue or queue run.
	 *
	 * @return array Site Health result.
	 */
	public function test_delivery_backlog(): array {
		$test     = 'clicutcl_delivery_backlog';
		$envelope = $this->envelope( Delivery_Health_Service::class );
		if ( null === $envelope ) {
			return $this->unavailable_result( $test );
		}
		$data     = $envelope['data'];
		$findings = $envelope['findings'];

		if ( empty( $data['enabled'] ) ) {
			return $this->result(
				$test,
				'good',
				__( 'Server-side delivery is off', 'click-trail-handler' ),
				$this->describe( array( __( 'ClickTrail sends no conversion from the server while delivery is off.', 'click-trail-handler' ) ), 'configuration' )
			);
		}

		$queue     = isset( $data['queue'] ) && is_array( $data['queue'] ) ? $data['queue'] : array();
		$sentences = array(
			sprintf(
				/* translators: 1: pending deliveries, 2: deliveries due now, 3: failed deliveries. */
				__( 'Queue: %1$s pending, %2$s due now, %3$s failed.', 'click-trail-handler' ),
				number_format_i18n( absint( $queue['pending'] ?? 0 ) ),
				number_format_i18n( absint( $queue['due_now'] ?? 0 ) ),
				number_format_i18n( absint( $queue['failed'] ?? 0 ) )
			),
		);
		if ( isset( $queue['overdue_seconds'] ) && is_int( $queue['overdue_seconds'] ) ) {
			$sentences[] = sprintf(
				/* translators: %s: seconds. */
				__( 'The oldest due delivery has waited %s seconds.', 'click-trail-handler' ),
				number_format_i18n( max( 0, $queue['overdue_seconds'] ) )
			);
		}

		$basis = 'runtime';
		if ( $this->count_findings( $findings, 'storage.table_not_ready' ) > 0 ) {
			$label = __( 'The delivery queue table is not ready', 'click-trail-handler' );
		} elseif ( $this->count_findings( $findings, 'delivery.pending_past_retry_interval' ) > 0 ) {
			$label       = __( 'Pending deliveries are past the retry interval', 'click-trail-handler' );
			$sentences[] = __( 'The queue runs every 5 minutes; rows wait this long when WP-Cron is not running.', 'click-trail-handler' );
		} elseif ( $this->count_findings( $findings, 'delivery.endpoint_missing' ) > 0 ) {
			$label = __( 'Server-side delivery is on without an endpoint', 'click-trail-handler' );
			$basis = 'configuration';
		} elseif ( $this->count_findings( $findings, 'delivery.scheduler_missing' ) > 0 ) {
			$label = __( 'No scheduler is set to run the delivery queue', 'click-trail-handler' );
		} elseif ( $this->count_findings( $findings, 'delivery.failed_rows_present' ) > 0 ) {
			$label = __( 'Some deliveries failed after all retries', 'click-trail-handler' );
		} else {
			$label = __( 'The delivery queue is within its retry interval', 'click-trail-handler' );
		}

		return $this->result( $test, $this->worst_status( $findings, self::DELIVERY_CODES ), $label, $this->describe( $sentences, $basis ) );
	}

	/**
	 * Adds the `clicktrail` section to Tools > Site Health > Info.
	 *
	 * Built from an allow-list of `Status_Service`, `Compatibility_Service` and `Delivery_Health_Service`
	 * fields; only the endpoint host and the last delivery error are marked private, so the copied report
	 * leaves them out. Added only for a caller that passes `Services\Access`.
	 *
	 * @param mixed $info Site Health Info sections.
	 * @return mixed The sections, with `clicktrail` added when allowed.
	 */
	public function add_debug_information( $info ) {
		if ( ! is_array( $info ) || ! class_exists( Access::class ) || ! class_exists( Result::class ) || true !== Access::from_runtime()->check() ) {
			return $info;
		}

		$fields = array();
		$this->add_status_fields( $fields );
		$this->add_compatibility_fields( $fields );
		$this->add_delivery_fields( $fields );

		$info['clicktrail'] = array(
			'label'       => __( 'ClickTrail', 'click-trail-handler' ),
			'description' => __( 'State of the ClickTrail plugin. Fields marked private are not included when you copy the report.', 'click-trail-handler' ),
			'show_count'  => false,
			'private'     => false,
			'fields'      => $fields,
		);

		return $info;
	}

	/**
	 * Info fields from the status envelope.
	 *
	 * @param array<string,array<string,mixed>> $fields Fields, appended to.
	 * @return void
	 */
	private function add_status_fields( array &$fields ): void {
		$envelope = $this->envelope( Status_Service::class );
		if ( null === $envelope ) {
			$this->add_field( $fields, 'status_unavailable', $this->unavailable_field( __( 'Plugin status', 'click-trail-handler' ) ) );
			return;
		}
		$data    = $envelope['data'];
		$db      = isset( $data['db'] ) && is_array( $data['db'] ) ? $data['db'] : array();
		$modules = isset( $data['modules'] ) && is_array( $data['modules'] ) ? $data['modules'] : array();
		$version = (string) ( $data['plugin_version'] ?? '' );

		$this->add_field( $fields, 'plugin_version', $this->debug_field( __( 'Version', 'click-trail-handler' ), $version, $version ) );

		$current  = absint( $db['version'] ?? 0 );
		$expected = absint( $db['expected_version'] ?? 0 );
		$this->add_field(
			$fields,
			'db_version',
			$this->debug_field(
				__( 'Database schema', 'click-trail-handler' ),
				/* translators: 1: stored schema version, 2: schema version this plugin expects. */
				sprintf( __( '%1$d (expected %2$d)', 'click-trail-handler' ), $current, $expected ),
				$current . ' (expected ' . $expected . ')'
			)
		);

		$tables = array();
		$debug  = array();
		foreach ( array( 'events', 'queue', 'touch_events', 'whatsapp_refs' ) as $table ) {
			$ready = isset( $db['tables'] ) && is_array( $db['tables'] ) && array_key_exists( $table, $db['tables'] ) ? $db['tables'][ $table ] : null;
			if ( true === $ready ) {
				$tables[ $table ] = __( 'ready', 'click-trail-handler' );
				$debug[]          = $table . '=ready';
			} elseif ( false === $ready ) {
				$tables[ $table ] = __( 'not ready', 'click-trail-handler' );
				$debug[]          = $table . '=not_ready';
			} else {
				$tables[ $table ] = __( 'not checked', 'click-trail-handler' );
				$debug[]          = $table . '=not_checked';
			}
		}
		$this->add_field( $fields, 'tables', $this->debug_field( __( 'Tables', 'click-trail-handler' ), $tables, implode( ', ', $debug ) ) );

		$flags = array();
		foreach ( isset( $data['feature_flags'] ) && is_array( $data['feature_flags'] ) ? $data['feature_flags'] : array() as $flag => $on ) {
			if ( true === $on ) {
				$flags[] = Redactor::key( $flag );
			}
		}
		$this->add_field( $fields, 'feature_flags', $this->list_field( __( 'Feature flags on', 'click-trail-handler' ), $flags ) );

		$this->add_field( $fields, 'module_client_fallback', $this->bool_field( __( 'Client-side capture fallback', 'click-trail-handler' ), ! empty( $modules['client_fallback'] ) ) );
		$this->add_field( $fields, 'module_consent_mode', $this->bool_field( __( 'Consent Mode', 'click-trail-handler' ), ! empty( $modules['consent_mode'] ) ) );
		$this->add_field( $fields, 'module_cross_domain', $this->bool_field( __( 'Cross-domain links', 'click-trail-handler' ), ! empty( $modules['cross_domain'] ) ) );
		$this->add_field( $fields, 'module_whatsapp', $this->bool_field( __( 'WhatsApp attribution', 'click-trail-handler' ), ! empty( $modules['whatsapp'] ) ) );
		$gtm_mode = Redactor::key( $modules['gtm_mode'] ?? '' );
		$this->add_field( $fields, 'module_gtm_mode', $this->debug_field( __( 'GTM mode', 'click-trail-handler' ), $gtm_mode, $gtm_mode ) );

		$failed = isset( $data['surfaces']['failed'] ) && is_array( $data['surfaces']['failed'] ) ? count( $data['surfaces']['failed'] ) : 0;
		$this->add_field( $fields, 'surfaces_failed', $this->debug_field( __( 'Agent and CLI surfaces that failed to register', 'click-trail-handler' ), $failed, (string) $failed ) );
	}

	/**
	 * Info fields from the compatibility envelope.
	 *
	 * @param array<string,array<string,mixed>> $fields Fields, appended to.
	 * @return void
	 */
	private function add_compatibility_fields( array &$fields ): void {
		$envelope = $this->envelope( Compatibility_Service::class );
		if ( null === $envelope ) {
			$this->add_field( $fields, 'compatibility_unavailable', $this->unavailable_field( __( 'Compatibility', 'click-trail-handler' ) ) );
			return;
		}
		$data = $envelope['data'];

		$abilities = ! empty( $data['abilities_api']['available'] );
		$this->add_field(
			$fields,
			'abilities_api',
			$this->debug_field(
				__( 'Abilities API', 'click-trail-handler' ),
				$abilities ? __( 'available', 'click-trail-handler' ) : __( 'not available', 'click-trail-handler' ),
				$abilities ? 'true' : 'false'
			)
		);
		$this->add_field( $fields, 'caching', $this->list_field( __( 'Caching and optimization', 'click-trail-handler' ), isset( $data['caching'] ) && is_array( $data['caching'] ) ? $data['caching'] : array() ) );
		$this->add_field( $fields, 'flyingpress', $this->bool_field( __( 'FlyingPress', 'click-trail-handler' ), ! empty( $data['optimizer']['flyingpress'] ) ) );
		$this->add_field( $fields, 'call_tracking', $this->list_field( __( 'Call tracking', 'click-trail-handler' ), isset( $data['call_tracking'] ) && is_array( $data['call_tracking'] ) ? $data['call_tracking'] : array() ) );

		$woo  = isset( $data['woocommerce'] ) && is_array( $data['woocommerce'] ) ? $data['woocommerce'] : array();
		$hpos = $woo['hpos'] ?? null;
		if ( empty( $woo['active'] ) ) {
			$value = __( 'inactive', 'click-trail-handler' );
			$debug = 'inactive';
		} elseif ( true === $hpos ) {
			$value = __( 'active, HPOS on', 'click-trail-handler' );
			$debug = 'active, hpos=on';
		} elseif ( false === $hpos ) {
			$value = __( 'active, HPOS off', 'click-trail-handler' );
			$debug = 'active, hpos=off';
		} else {
			$value = __( 'active, HPOS unknown', 'click-trail-handler' );
			$debug = 'active, hpos=unknown';
		}
		$this->add_field( $fields, 'woocommerce', $this->debug_field( __( 'WooCommerce', 'click-trail-handler' ), $value, $debug ) );
		$this->add_field( $fields, 'action_scheduler', $this->bool_field( __( 'Action Scheduler', 'click-trail-handler' ), ! empty( $data['action_scheduler'] ) ) );
		$this->add_field( $fields, 'object_cache', $this->bool_field( __( 'Persistent object cache', 'click-trail-handler' ), ! empty( $data['object_cache'] ) ) );
	}

	/**
	 * Info fields from the delivery-health envelope.
	 *
	 * @param array<string,array<string,mixed>> $fields Fields, appended to.
	 * @return void
	 */
	private function add_delivery_fields( array &$fields ): void {
		$envelope = $this->envelope( Delivery_Health_Service::class );
		if ( null === $envelope ) {
			$this->add_field( $fields, 'delivery_unavailable', $this->unavailable_field( __( 'Server-side delivery', 'click-trail-handler' ) ) );
			return;
		}
		$data      = $envelope['data'];
		$queue     = isset( $data['queue'] ) && is_array( $data['queue'] ) ? $data['queue'] : array();
		$scheduler = isset( $data['scheduler'] ) && is_array( $data['scheduler'] ) ? $data['scheduler'] : array();
		$error     = isset( $data['last_error'] ) && is_array( $data['last_error'] ) ? $data['last_error'] : array();
		$adapter   = Redactor::key( $data['adapter'] ?? '' );
		$host      = (string) ( $data['endpoint_host'] ?? '' );

		$this->add_field( $fields, 'delivery_enabled', $this->bool_field( __( 'Server-side delivery', 'click-trail-handler' ), ! empty( $data['enabled'] ) ) );
		$this->add_field( $fields, 'delivery_adapter', $this->debug_field( __( 'Delivery adapter', 'click-trail-handler' ), $adapter, $adapter ) );
		$this->add_field( $fields, 'delivery_endpoint_host', $this->debug_field( __( 'Delivery endpoint host', 'click-trail-handler' ), $host, $host, true ) );

		$counts = array();
		foreach ( array( 'pending', 'due_now', 'failed' ) as $key ) {
			$counts[ $key ] = absint( $queue[ $key ] ?? 0 );
		}
		$ready = ! empty( $queue['ready'] );
		$this->add_field(
			$fields,
			'delivery_queue',
			$this->debug_field(
				__( 'Delivery queue', 'click-trail-handler' ),
				array(
					'ready'   => $this->yes_no( $ready ),
					'pending' => (string) $counts['pending'],
					'due_now' => (string) $counts['due_now'],
					'failed'  => (string) $counts['failed'],
				),
				'ready=' . ( $ready ? 'true' : 'false' ) . ', pending=' . $counts['pending'] . ', due_now=' . $counts['due_now'] . ', failed=' . $counts['failed']
			)
		);

		$overdue = isset( $queue['overdue_seconds'] ) && is_int( $queue['overdue_seconds'] ) ? max( 0, $queue['overdue_seconds'] ) : null;
		$this->add_field(
			$fields,
			'delivery_overdue_seconds',
			null === $overdue
				? $this->debug_field( __( 'Oldest due delivery waiting (seconds)', 'click-trail-handler' ), '', '' )
				: $this->debug_field( __( 'Oldest due delivery waiting (seconds)', 'click-trail-handler' ), $overdue, (string) $overdue )
		);

		$runners = array();
		$debug   = array();
		if ( ! empty( $scheduler['cron_scheduled'] ) ) {
			$runners[] = __( 'cron', 'click-trail-handler' );
			$debug[]   = 'cron';
		}
		if ( ! empty( $scheduler['action_scheduler'] ) ) {
			$runners[] = __( 'action scheduler', 'click-trail-handler' );
			$debug[]   = 'action_scheduler';
		}
		$this->add_field( $fields, 'delivery_scheduler', $this->debug_field( __( 'Delivery scheduler', 'click-trail-handler' ), implode( ', ', $runners ), implode( ', ', $debug ) ) );

		$code = Redactor::key( $error['code'] ?? '' );
		$at   = isset( $error['at'] ) && is_string( $error['at'] ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $error['at'] ) ? $error['at'] : '';
		$this->add_field( $fields, 'delivery_last_error_code', $this->debug_field( __( 'Last delivery error code', 'click-trail-handler' ), $code, $code ) );
		$this->add_field( $fields, 'delivery_last_error_at', $this->debug_field( __( 'Last delivery error time (UTC)', 'click-trail-handler' ), $at, $at ) );
		$message = Redactor::error_text( $error['message'] ?? '', self::MAX_DEBUG_CHARS );
		$this->add_field( $fields, 'delivery_last_error', $this->debug_field( __( 'Last delivery error', 'click-trail-handler' ), $message, $message, true ) );
	}

	/**
	 * Append a field unless the section already holds `MAX_DEBUG_FIELDS`.
	 *
	 * @param array<string,array<string,mixed>> $fields Fields, appended to.
	 * @param string                            $key    Field key.
	 * @param array<string,mixed>               $field  Field.
	 * @return void
	 */
	private function add_field( array &$fields, string $key, array $field ): void {
		if ( count( $fields ) >= self::MAX_DEBUG_FIELDS ) {
			return;
		}
		$fields[ $key ] = $field;
	}

	/**
	 * One Info field. Strings are bounded and redacted again; an empty value reads "none".
	 *
	 * @param string                          $label     Translated label.
	 * @param string|int|array<string,string> $value     Value: string, integer or one-level array of strings.
	 * @param string                          $debug     Locale-independent form of the value for the copied report.
	 * @param bool                            $is_private Whether the copied report leaves the field out.
	 * @return array{label:string,value:string|int|array<string,string>,debug:string,private:bool}
	 */
	private function debug_field( string $label, $value, string $debug, bool $is_private = false ): array {
		if ( is_array( $value ) ) {
			$bounded = array();
			foreach ( array_slice( $value, 0, self::MAX_DEBUG_ITEMS, true ) as $key => $item ) {
				$bounded[ (string) $key ] = Redactor::text( (string) $item, self::MAX_DEBUG_CHARS );
			}
			$value = $bounded;
		} elseif ( ! is_int( $value ) ) {
			$value = Redactor::text( (string) $value, self::MAX_DEBUG_CHARS );
			if ( '' === $value ) {
				$value = __( 'none', 'click-trail-handler' );
			}
		}
		$debug = Redactor::text( $debug, self::MAX_DEBUG_CHARS );

		return array(
			'label'   => $label,
			'value'   => $value,
			'debug'   => '' === $debug ? 'none' : $debug,
			'private' => $is_private,
		);
	}

	/**
	 * A Yes / No field (`debug`: `true` / `false`).
	 *
	 * @param string $label Translated label.
	 * @param bool   $value Value.
	 * @return array<string,mixed>
	 */
	private function bool_field( string $label, bool $value ): array {
		return $this->debug_field( $label, $this->yes_no( $value ), $value ? 'true' : 'false' );
	}

	/**
	 * A field listing at most `MAX_DEBUG_ITEMS` names and a count of the rest.
	 *
	 * @param string       $label Translated label.
	 * @param array<mixed> $items Names (constants or keys, not stored text).
	 * @return array<string,mixed>
	 */
	private function list_field( string $label, array $items ): array {
		$names = array();
		foreach ( $items as $item ) {
			if ( is_scalar( $item ) && '' !== (string) $item ) {
				$names[] = Redactor::text( (string) $item, 64 );
			}
		}
		$shown = implode( ', ', array_slice( $names, 0, self::MAX_DEBUG_ITEMS ) );
		$rest  = count( $names ) - self::MAX_DEBUG_ITEMS;
		$debug = $shown . ( $rest > 0 ? ' (+' . $rest . ' more)' : '' );
		/* translators: 1: listed names, 2: number of further names. */
		$value = $rest > 0 ? sprintf( __( '%1$s and %2$d more', 'click-trail-handler' ), $shown, $rest ) : $shown;

		return $this->debug_field( $label, $value, $debug );
	}

	/**
	 * The field that replaces a service's fields when that service is missing or threw.
	 *
	 * @param string $label Translated label.
	 * @return array<string,mixed>
	 */
	private function unavailable_field( string $label ): array {
		return $this->debug_field( $label, __( 'unavailable', 'click-trail-handler' ), 'unavailable' );
	}

	/**
	 * Translated Yes / No.
	 *
	 * @param bool $value Value.
	 * @return string
	 */
	private function yes_no( bool $value ): string {
		return $value ? __( 'Yes', 'click-trail-handler' ) : __( 'No', 'click-trail-handler' );
	}

	/**
	 * A service envelope, built at most once per instance (spec 043 FR-010).
	 *
	 * Calls the unguarded `build()` because direct tests also run from the weekly cron check, which has
	 * no current user; the Info section applies its own access check.
	 *
	 * @param string $service_class Service class name.
	 * @return array<string,mixed>|null Envelope with array `data` and `findings`; null when the class is
	 *                                  missing or the build threw.
	 */
	private function envelope( string $service_class ): ?array {
		if ( array_key_exists( $service_class, $this->envelopes ) ) {
			return $this->envelopes[ $service_class ];
		}

		$envelope = null;
		if ( class_exists( Result::class ) && class_exists( $service_class ) ) {
			try {
				$result = null === $this->resolver
					? call_user_func( array( $service_class, 'build' ) )
					: call_user_func( $this->resolver, $service_class );
				if ( $result instanceof Result ) {
					$envelope = $result->to_array();
				}
			} catch ( \Throwable $e ) {
				$envelope = null;
			}
		}
		if ( null !== $envelope ) {
			$envelope['data']     = is_array( $envelope['data'] ?? null ) ? $envelope['data'] : array();
			$envelope['findings'] = is_array( $envelope['findings'] ?? null ) ? $envelope['findings'] : array();
		}

		$this->envelopes[ $service_class ] = $envelope;
		return $envelope;
	}

	/**
	 * Status from the considered findings (spec 043 FR-003): `critical` if any is critical, else
	 * `recommended` if any is high or medium, else `good`.
	 *
	 * @param array<int,mixed> $findings Envelope findings.
	 * @param string[]         $codes    Codes the test considers.
	 * @return string
	 */
	private function worst_status( array $findings, array $codes ): string {
		$status = 'good';
		foreach ( $findings as $finding ) {
			if ( ! is_array( $finding ) || ! in_array( $finding['code'] ?? '', $codes, true ) ) {
				continue;
			}
			$severity = (string) ( $finding['severity'] ?? '' );
			if ( 'critical' === $severity ) {
				return 'critical';
			}
			if ( 'high' === $severity || 'medium' === $severity ) {
				$status = 'recommended';
			}
		}
		return $status;
	}

	/**
	 * Number of findings with a code.
	 *
	 * @param array<int,mixed> $findings Envelope findings.
	 * @param string           $code     Code.
	 * @return int
	 */
	private function count_findings( array $findings, string $code ): int {
		$count = 0;
		foreach ( $findings as $finding ) {
			if ( is_array( $finding ) && ( $finding['code'] ?? '' ) === $code ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * An integer from the context of the first finding with a code; 0 when absent.
	 *
	 * @param array<int,mixed> $findings Envelope findings.
	 * @param string           $code     Code.
	 * @param string           $key      Context key.
	 * @return int
	 */
	private function finding_context_int( array $findings, string $code, string $key ): int {
		foreach ( $findings as $finding ) {
			if ( is_array( $finding ) && ( $finding['code'] ?? '' ) === $code && isset( $finding['context'][ $key ] ) && is_numeric( $finding['context'][ $key ] ) ) {
				return absint( $finding['context'][ $key ] );
			}
		}
		return 0;
	}

	/**
	 * The fixed sentence that ends every service-backed description (spec 043 FR-005).
	 *
	 * @param string $basis `runtime`; anything else (`configuration`, `inference`) is configuration.
	 * @return string
	 */
	private function basis_sentence( string $basis ): string {
		return 'runtime' === $basis
			? __( 'Seen on this site.', 'click-trail-handler' )
			: __( 'Based on settings and installed plugins; not yet seen on this site.', 'click-trail-handler' );
	}

	/**
	 * One escaped paragraph: the sentences, then the basis sentence.
	 *
	 * @param string[] $sentences Plain-text sentences.
	 * @param string   $basis     Basis of the statement.
	 * @return string
	 */
	private function describe( array $sentences, string $basis ): string {
		$sentences[] = $this->basis_sentence( $basis );
		return '<p>' . implode( ' ', array_map( 'esc_html', $sentences ) ) . '</p>';
	}

	/**
	 * At most `MAX_NAMES` names, then a count of the rest.
	 *
	 * @param string[] $names Names.
	 * @return string Plain text; `describe()` escapes it.
	 */
	private function names( array $names ): string {
		$names = array_values(
			array_filter(
				array_map( 'strval', $names ),
				static function ( string $name ): bool {
					return '' !== $name;
				}
			)
		);
		$shown = implode( ', ', array_slice( $names, 0, self::MAX_NAMES ) );
		$rest  = count( $names ) - self::MAX_NAMES;
		if ( $rest <= 0 ) {
			return $shown;
		}
		/* translators: 1: listed names, 2: number of further names. */
		return sprintf( __( '%1$s and %2$s more', 'click-trail-handler' ), $shown, number_format_i18n( $rest ) );
	}

	/**
	 * Result of a service-backed test whose service is missing or threw (spec 043 FR-009). No exception
	 * text is shown.
	 *
	 * @param string $test Registration key.
	 * @return array Site Health result.
	 */
	private function unavailable_result( string $test ): array {
		return $this->result(
			$test,
			'recommended',
			__( 'ClickTrail check could not run', 'click-trail-handler' ),
			'<p>' . esc_html__( 'The check failed to run. Open ClickTrail > Diagnostics for details.', 'click-trail-handler' ) . '</p>'
		);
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
