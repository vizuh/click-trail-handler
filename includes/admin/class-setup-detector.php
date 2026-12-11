<?php
/**
 * Setup Detector
 *
 * Detects the active WordPress environment for the Easy Mode setup wizard.
 * Consolidates all environment-probing logic into one place so the wizard,
 * the setup checklist, and future onboarding surfaces share a single source
 * of truth.
 *
 * All checks are synchronous PHP constant / class / option reads — no HTTP
 * requests, no database queries beyond `get_option('active_plugins')`.
 *
 * @package ClickTrail
 */

namespace CLICUTCL\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Setup_Detector
 *
 * Usage:
 *   $env = Setup_Detector::run();
 *   // $env['forms']       — array of all supported form plugins with active flag
 *   // $env['woocommerce'] — bool
 *   // $env['edd']         — bool (Easy Digital Downloads)
 *   // $env['ultimate_member'] — bool
 *   // $env['caching']     — array of detected caching/CDN labels
 *   // $env['cmp']         — array of detected CMP plugins (key, label, cmp_source)
 *   // $env['call_tracking'] — array of detected call-tracking tool labels
 */
class Setup_Detector {

	/**
	 * Run the full environment detection and return a structured result.
	 *
	 * @return array<string,mixed>
	 */
	public static function run(): array {
		$forms         = static::detect_forms();
		$caching       = static::detect_caching();
		$cmp           = static::detect_cmp();
		$call_tracking = static::detect_call_tracking();

		return array(
			'forms'             => $forms,
			'woocommerce'       => static::detect_woocommerce(),
			'edd'               => static::detect_edd(),
			'ultimate_member'   => static::detect_ultimate_member(),
			'caching'           => $caching,
			'cmp'               => $cmp,
			'call_tracking'     => $call_tracking,
			// Convenience booleans for template conditionals.
			'has_active_forms'  => ! empty(
				array_filter( $forms, static fn( $f ) => $f['active'] )
			),
			'has_caching'       => ! empty( $caching ),
			'has_cmp'           => ! empty( $cmp ),
			'has_call_tracking' => ! empty( $call_tracking ),
		);
	}

	// -----------------------------------------------------------------------
	// Form plugins
	// -----------------------------------------------------------------------

	/**
	 * Detect supported form plugins.
	 *
	 * Returns every supported builder with an `active` flag so the wizard can
	 * show a full checklist rather than only the detected ones.
	 *
	 * Detection mirrors each adapter's own `is_active()` method exactly so the
	 * wizard and the runtime are always in sync.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function detect_forms(): array {
		return array(
			array(
				'key'    => 'cf7',
				'label'  => 'Contact Form 7',
				'active' => class_exists( 'WPCF7' ),
			),
			array(
				'key'    => 'gf',
				'label'  => 'Gravity Forms',
				'active' => class_exists( 'GFForms' ),
			),
			array(
				'key'    => 'wpforms',
				'label'  => 'WPForms',
				'active' => class_exists( 'WPForms' ),
			),
			array(
				'key'    => 'elementor',
				'label'  => 'Elementor Forms',
				'active' => defined( 'ELEMENTOR_PRO_VERSION' ) || class_exists( '\ElementorPro\Modules\Forms\Module' ),
			),
			array(
				'key'    => 'everest',
				'label'  => 'Everest Forms',
				'active' => defined( 'EVF_VERSION' ) || class_exists( 'EverestForms' ),
			),
			array(
				'key'    => 'fluent',
				'label'  => 'Fluent Forms',
				'active' => defined( 'FLUENTFORM' ) || class_exists( '\FluentForm\Framework\Foundation\Application' ),
			),
			array(
				'key'    => 'formidable',
				'label'  => 'Formidable Forms',
				'active' => class_exists( 'FrmAppHelper' ),
			),
			array(
				'key'    => 'forminator',
				'label'  => 'Forminator',
				'active' => defined( 'FORMINATOR_VERSION' ) || class_exists( 'Forminator' ),
			),
			array(
				'key'    => 'jetformbuilder',
				'label'  => 'JetFormBuilder',
				'active' => defined( 'JET_FORM_BUILDER_VERSION' ) || function_exists( 'jet_form_builder' ),
			),
			array(
				'key'    => 'kadence_forms',
				'label'  => 'Kadence Blocks Forms',
				'active' => defined( 'KADENCE_BLOCKS_VERSION' ) || class_exists( 'KB_Ajax_Advanced_Form' ),
			),
			array(
				'key'    => 'metform',
				'label'  => 'MetForm',
				'active' => defined( 'METFORM_VERSION' ) || class_exists( '\MetForm\Plugin' ),
			),
			array(
				'key'    => 'ninja',
				'label'  => 'Ninja Forms',
				'active' => class_exists( 'Ninja_Forms' ),
			),
			array(
				'key'    => 'sureforms',
				'label'  => 'SureForms',
				'active' => defined( 'SRFM_VER' ),
			),
		);
	}

	/**
	 * Return only the active form plugin labels — useful for wizard copy.
	 *
	 * @return array<int,string>
	 */
	public static function active_form_labels(): array {
		return array_values(
			array_map(
				static fn( $f ) => $f['label'],
				array_filter(
					static::detect_forms(),
					static fn( $f ) => $f['active']
				)
			)
		);
	}

	// -----------------------------------------------------------------------
	// WooCommerce
	// -----------------------------------------------------------------------

	/**
	 * Whether WooCommerce is active.
	 *
	 * @return bool
	 */
	public static function detect_woocommerce(): bool {
		return class_exists( 'WooCommerce' );
	}

	/**
	 * Whether Easy Digital Downloads is active.
	 *
	 * Mirrors the runtime guard in `CLICUTCL\Integrations\Edd::init()`.
	 *
	 * @return bool
	 */
	public static function detect_edd(): bool {
		return class_exists( 'Easy_Digital_Downloads' );
	}

	// -----------------------------------------------------------------------
	// Ultimate Member
	// -----------------------------------------------------------------------

	/**
	 * Whether Ultimate Member is active.
	 *
	 * Mirrors `Ultimate_Member::is_active()` so the wizard and the runtime agree.
	 *
	 * @return bool
	 */
	public static function detect_ultimate_member(): bool {
		return defined( 'UM_VERSION' ) && function_exists( 'UM' );
	}

	// -----------------------------------------------------------------------
	// Caching and CDN
	// -----------------------------------------------------------------------

	/**
	 * Detect active caching, optimisation, and CDN layers.
	 *
	 * Returns an array of label strings for detected tools. This is the one list: the diagnostics
	 * trait's `detect_cache_conflict_labels()` delegates here, so the wizard and the Conflict Scan agree.
	 *
	 * @return array<int,string>
	 */
	public static function detect_caching(): array {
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
		if ( defined( 'NITROPACK_VERSION' ) ) {
			$found[] = 'NitroPack';
		}
		if ( defined( 'SiteGround_Optimizer\VERSION' ) || defined( 'SITEGROUND_OPTIMIZER_VERSION' ) ) {
			$found[] = 'SiteGround Optimizer';
		}
		if ( defined( 'W3TC_VERSION' ) ) {
			$found[] = 'W3 Total Cache';
		}

		$wpe_api_key = filter_input( INPUT_SERVER, 'WPE_APIKEY', FILTER_UNSAFE_RAW );
		if ( defined( 'WPE_APIKEY' ) || ! empty( $wpe_api_key ) ) {
			$found[] = 'WP Engine';
		}

		$cf_ray = filter_input( INPUT_SERVER, 'HTTP_CF_RAY', FILTER_UNSAFE_RAW );
		if ( ! empty( $cf_ray ) ) {
			$found[] = 'Cloudflare';
		}

		return array_values( array_unique( $found ) );
	}

	/**
	 * Whether FlyingPress is an active plugin.
	 *
	 * Read from `active_plugins` (not a constant) so the answer tracks the site state.
	 * ponytail: single-site list only; network-activated FlyingPress on multisite is not seen.
	 *
	 * @return bool
	 */
	public static function detect_flyingpress(): bool {
		foreach ( (array) get_option( 'active_plugins', array() ) as $plugin_path ) {
			if ( 'flying-press' === strtolower( (string) explode( '/', (string) $plugin_path )[0] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Warning text when FlyingPress is active, empty string otherwise.
	 *
	 * FlyingPress publishes no filter and no readable option for Delay JavaScript
	 * (specs/006-optimizer-exclusions/research.md R3), so the settings cannot be
	 * checked: the text asks the site owner to confirm the exclusion keywords.
	 * Shared by the Site Health test and the Diagnostics conflict scan.
	 *
	 * @return string
	 */
	public static function flyingpress_delay_warning(): string {
		if ( ! static::detect_flyingpress() ) {
			return '';
		}

		return sprintf(
			/* translators: %s: comma-separated keywords to paste into FlyingPress. */
			__( 'FlyingPress is active. If Delay JavaScript is on, it holds ClickTrail scripts until the first interaction, so the landing touch is recorded late or lost. FlyingPress offers no automatic exclusion for this. Open FlyingPress > Optimization > JavaScript > Delay JavaScript > Exclude keywords and add: %s', 'click-trail-handler' ),
			implode( ', ', \CLICUTCL\Integrations\Optimizer_Compat::FLYINGPRESS_DELAY_KEYWORDS )
		);
	}

	// -----------------------------------------------------------------------
	// Consent Management Platforms
	// -----------------------------------------------------------------------

	/**
	 * Detect active CMP plugins.
	 *
	 * Returns an array of CMP descriptors. Each entry includes:
	 *  - key        — the internal ClickTrail cmp_source key
	 *  - label      — human-readable plugin name
	 *  - cmp_source — the value to write to Consent_Mode_Settings cmp_source
	 *
	 * At most one entry will typically be present; multiple entries are
	 * possible on misconfigured sites.
	 *
	 * @return array<int,array<string,string>>
	 */
	public static function detect_cmp(): array {
		$found          = array();
		$active_plugins = (array) get_option( 'active_plugins', array() );

		// CookieYes / Cookie Law Info (two successive plugin slugs, same vendor).
		$cookieyes_slugs = array( 'cookieyes-gdpr-cookie-consent', 'cookie-law-info' );
		foreach ( $active_plugins as $plugin_path ) {
			$plugin_dir = strtolower( (string) explode( '/', (string) $plugin_path )[0] );
			if ( in_array( $plugin_dir, $cookieyes_slugs, true ) ) {
				$found[] = array(
					'key'        => 'cookieyes',
					'label'      => 'CookieYes',
					'cmp_source' => 'cookieyes',
				);
				break;
			}
		}

		// Cookiebot (Usercentrics).
		if ( defined( 'COOKIEBOT_VERSION' ) || class_exists( 'Cookiebot_WP' ) ) {
			$found[] = array(
				'key'        => 'cookiebot',
				'label'      => 'Cookiebot',
				'cmp_source' => 'cookiebot',
			);
		}

		// OneTrust — no PHP constant; detect by active plugin slug.
		foreach ( $active_plugins as $plugin_path ) {
			$plugin_dir = strtolower( (string) explode( '/', (string) $plugin_path )[0] );
			if ( str_contains( $plugin_dir, 'onetrust' ) ) {
				$found[] = array(
					'key'        => 'onetrust',
					'label'      => 'OneTrust',
					'cmp_source' => 'onetrust',
				);
				break;
			}
		}

		// Complianz.
		if ( defined( 'CMPLZ_VERSION' ) || class_exists( 'CMPLZ_GDPR' ) ) {
			$found[] = array(
				'key'        => 'complianz',
				'label'      => 'Complianz',
				'cmp_source' => 'complianz',
			);
		}

		// WP Consent API: a banner that writes consent through it (and is not detected above) can
		// still be read. Listed last, so the setup wizard, which shows only the first detected label,
		// names a specific CMP when one is also detected. The order does not pick the suggestion:
		// suggested_cmp_source() returns `auto` whenever more than one source is found.
		if ( function_exists( 'wp_has_consent' ) ) {
			$found[] = array(
				'key'        => 'wp_consent_api',
				'label'      => 'WP Consent API',
				'cmp_source' => 'wp_consent_api',
			);
		}

		// Deduplicate by cmp_source key in case a plugin matches on multiple paths.
		$seen   = array();
		$unique = array();
		foreach ( $found as $entry ) {
			if ( ! isset( $seen[ $entry['cmp_source'] ] ) ) {
				$seen[ $entry['cmp_source'] ] = true;
				$unique[]                     = $entry;
			}
		}

		return $unique;
	}

	/**
	 * Return the best cmp_source value to pre-fill in Consent_Mode_Settings.
	 *
	 * When exactly one CMP is detected, return its source key so the wizard can
	 * auto-select it. Falls back to 'auto' when zero or multiple CMPs are found.
	 *
	 * @return string
	 */
	public static function suggested_cmp_source(): string {
		$detected = static::detect_cmp();
		if ( 1 === count( $detected ) ) {
			return $detected[0]['cmp_source'];
		}
		return 'auto';
	}

	// -----------------------------------------------------------------------
	// Call tracking tools
	// -----------------------------------------------------------------------

	/**
	 * Detect active call-tracking tools.
	 *
	 * Returns an array of label strings — same logic as
	 * `detect_call_tracking_labels()` in the diagnostics trait.
	 *
	 * @return array<int,string>
	 */
	public static function detect_call_tracking(): array {
		$found          = array();
		$active_plugins = (array) get_option( 'active_plugins', array() );

		$known_slugs = array(
			'callrail'               => 'CallRail',
			'call-tracking-metrics'  => 'CallTrackingMetrics',
			'whatconverts'           => 'WhatConverts',
			'retreaver'              => 'Retreaver',
			'infinity-call-tracking' => 'Infinity',
		);

		foreach ( $active_plugins as $plugin_path ) {
			$plugin_path_lower = strtolower( (string) $plugin_path );
			foreach ( $known_slugs as $slug => $label ) {
				if ( str_contains( $plugin_path_lower, $slug ) ) {
					$found[] = $label;
				}
			}
		}

		if ( defined( 'CALLRAIL_PLUGIN_VERSION' ) ) {
			$found[] = 'CallRail';
		}
		if ( defined( 'CTM_PLUGIN_VERSION' ) ) {
			$found[] = 'CallTrackingMetrics';
		}

		return array_values( array_unique( $found ) );
	}
}
