<?php
/**
 * Tracking parameters stay out of the canonical URLs handed to the canonical filters.
 *
 * @package ClickTrail
 */

declare(strict_types=1);

use CLICUTCL\Core\Attribution_Provider;
use PHPUnit\Framework\TestCase;

/**
 * Class CanonicalTrackingParamsTest
 *
 * Separate processes: the file under test registers its filters when it is loaded.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class CanonicalTrackingParamsTest extends TestCase {

	private const BASE = 'https://shop.example.test/pricing/';

	/** URL parameters stripped next to the captured click IDs. */
	private const OTHER_STRIPPED_KEYS = array(
		'utm_source',
		'utm_medium',
		'utm_campaign',
		'utm_term',
		'utm_content',
		'utm_id',
		'utm_source_platform',
		'utm_creative_format',
		'utm_marketing_tactic',
		'ScCid',
		'sc_click_id',
		'campaign_id',
		'adgroup_id',
		'ad_id',
		'target_id',
	);

	/** Captured by the browser script like click IDs (specs/016-paid-markers-gad-oppref). */
	private const PAID_MARKERS = array( 'gad_source', 'gad_campaignid', 'oppref' );

	protected function setUp(): void {
		require_once dirname( __DIR__ ) . '/helpers/canonical-filter-recorder.php';
		require_once dirname( __DIR__, 2 ) . '/includes/Core/class-attribution-provider.php';
		require_once dirname( __DIR__, 2 ) . '/includes/clicutcl-canonical.php';
	}

	/**
	 * Every captured click ID and paid marker, plus the URL-only names.
	 *
	 * @return string[]
	 */
	private static function tracking_keys(): array {
		return array_merge( Attribution_Provider::get_click_id_fields(), self::PAID_MARKERS, self::OTHER_STRIPPED_KEYS );
	}

	public function test_every_captured_tracking_parameter_is_stripped(): void {
		$kept = array();
		foreach ( self::tracking_keys() as $key ) {
			if ( self::BASE . '?color=blue' !== clicutcl_strip_tracking_params_from_url( self::BASE . '?' . $key . '=x1&color=blue' ) ) {
				$kept[] = $key;
			}
		}

		$this->assertSame( array(), $kept, 'Tracking parameters left in the canonical URL' );
	}

	public function test_array_form_of_a_tracking_parameter_is_stripped(): void {
		foreach ( array( 'gclid', 'rdt_cid', 'mc_eid', 'gad_source' ) as $key ) {
			$this->assertSame( self::BASE, clicutcl_strip_tracking_params_from_url( self::BASE . '?' . $key . '[]=1&' . $key . '[]=2' ), $key );
		}
	}

	public function test_url_with_only_tracking_parameters_has_no_question_mark(): void {
		$query = implode( '=x1&', self::tracking_keys() ) . '=x1';

		$this->assertSame( self::BASE, clicutcl_strip_tracking_params_from_url( self::BASE . '?' . $query ) );
	}

	public function test_unrelated_parameters_keep_their_order_and_values(): void {
		// Names that contain, extend or shorten a stripped name are unrelated.
		$query = 'zeta=1&mc=2&my_mc_cid=3&dclid2=4&gad=5&name=Jos%C3%A9+Silva%26Co&alpha=6&tags%5B0%5D=a&tags%5B1%5D=b&f%5Bx%5D=7';

		$this->assertSame( self::BASE . '?' . $query, clicutcl_strip_tracking_params_from_url( self::BASE . '?' . $query ) );
		$this->assertSame(
			self::BASE . '?' . $query,
			clicutcl_strip_tracking_params_from_url( self::BASE . '?dclid=x&' . str_replace( '&gad=5', '&mc_cid=y&gad=5&oppref=1', $query ) . '&snap_cid=z' )
		);
	}

	public function test_url_shape_around_the_query_is_as_before(): void {
		$this->assertSame( 'https://shop.example.test:8443/a/b', clicutcl_strip_tracking_params_from_url( 'https://shop.example.test:8443/a/b?gclid=1' ) );
		$this->assertSame( '/pricing/?p=2', clicutcl_strip_tracking_params_from_url( '/pricing/?p=2&gclid=1' ) );
		// A canonical URL has no fragment.
		$this->assertSame( self::BASE . '?p=2', clicutcl_strip_tracking_params_from_url( self::BASE . '?p=2#section' ) );
		$this->assertSame( '', clicutcl_strip_tracking_params_from_url( '' ) );
		$this->assertFalse( clicutcl_strip_tracking_params_from_url( false ) );
	}

	public function test_both_canonical_filters_strip_the_parameters(): void {
		$this->assertSame(
			array(
				'wpseo_canonical'   => array( 'clicutcl_clean_yoast_canonical', 20, 1 ),
				'get_canonical_url' => array( 'clicutcl_clean_core_canonical', 20, 2 ),
			),
			$GLOBALS['ct_canonical_filters']
		);

		$url = self::BASE . '?mc_eid=abc123&p=2';
		$this->assertSame( self::BASE . '?p=2', clicutcl_clean_yoast_canonical( $url ) );
		$this->assertSame( self::BASE . '?p=2', clicutcl_clean_core_canonical( $url, 1 ) );
	}
}
