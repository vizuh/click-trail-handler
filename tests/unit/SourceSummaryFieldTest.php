<?php
/**
 * Derived `ct_channel` / `ct_source_summary` form fields (#259): the shared submit-time rule.
 *
 * @package ClickTrail
 */

declare(strict_types=1);

namespace {
	require_once dirname( __DIR__, 2 ) . '/includes/Consent/class-decision-v1.php';
	require_once dirname( __DIR__, 2 ) . '/includes/Consent/class-resolver-v1.php';
	require_once dirname( __DIR__, 2 ) . '/includes/Consent/class-snapshot-v1.php';
	require_once dirname( __DIR__, 2 ) . '/includes/server-side/class-consent.php';
	require_once dirname( __DIR__, 2 ) . '/includes/Core/class-attribution-provider.php';
	require_once dirname( __DIR__, 2 ) . '/includes/integrations/forms/interface-form-adapter.php';
	require_once dirname( __DIR__, 2 ) . '/includes/tracking/class-claim-lock.php';
	require_once dirname( __DIR__, 2 ) . '/includes/integrations/forms/class-gf-channel-resolver.php';
	require_once dirname( __DIR__, 2 ) . '/includes/integrations/forms/class-abstract-form-adapter.php';

	use CLICUTCL\Integrations\Forms\Abstract_Form_Adapter;
	use PHPUnit\Framework\TestCase;

	/**
	 * Exposes the protected shared rule.
	 */
	final class ClickTrailSourceSummaryAdapter extends Abstract_Form_Adapter {
		public function is_active() {
			return true;
		}

		public function get_platform_name() {
			return 'Source Summary Test';
		}

		public function register_hooks() {}

		public function on_submission( $arg1, $arg2 ) {}

		public function populate_fields( $form_or_context ) {
			return $form_or_context;
		}

		public function resolve( array $posted, $marker ) {
			return $this->resolve_submitted_attribution( $posted, $marker );
		}

		public function key( $name ) {
			return $this->mapped_key( $name );
		}

		public function render() {
			return $this->get_render_payload();
		}

		public function cookie_value( $name ) {
			return $this->cookie_value_for( $name, $this->get_attribution_payload() );
		}

		public function meta( array $attribution ) {
			return $this->entry_meta_to_write(
				array(
					'event_id'  => 'form_1',
					'lead_id'   => 'lead_form_1',
					'duplicate' => false,
				),
				$attribution,
				static fn() => false
			);
		}
	}

	/**
	 * Class SourceSummaryFieldTest
	 *
	 * @runTestsInSeparateProcesses
	 * @preserveGlobalState disabled
	 */
	final class SourceSummaryFieldTest extends TestCase {
		private const BOTH = array(
			'channel'        => 'posted-by-visitor',
			'source_summary' => 'posted-by-visitor',
		);

		protected function setUp(): void {
			require_once dirname( __DIR__ ) . '/helpers/consent-mode-settings-stub.php';
			$GLOBALS['clicktrail_test_consent_required']     = false;
			$GLOBALS['clicktrail_test_consent_mode_enabled'] = false;
			$GLOBALS['clicktrail_test_filters']              = array();
			$_SERVER['HTTP_HOST']                            = 'example.com';
		}

		private static function cookie( array $data ): void {
			$_COOKIE = array( 'attribution' => json_encode( $data ) );
		}

		private static function resolve( array $posted = self::BOTH, $marker = false ): array {
			return ( new ClickTrailSourceSummaryAdapter() )->resolve( $posted, $marker );
		}

		public function test_paid_last_touch_summary(): void {
			self::cookie(
				array(
					'lt_channel'      => 'Google Ads',
					'lt_campaign'     => 'spring-sale',
					'lt_landing_page' => 'https://example.com/landing?gclid=x',
				)
			);
			$out = self::resolve();

			$this->assertSame( 'Google Ads', $out['channel'] );
			$this->assertSame( 'Google Ads / spring-sale / /landing', $out['source_summary'] );
		}

		public function test_missing_campaign_is_not_set(): void {
			self::cookie(
				array(
					'lt_channel'      => 'Google Organic',
					'lt_landing_page' => 'https://example.com/blog/post/',
				)
			);

			$this->assertSame( 'Google Organic / (not set) / /blog/post/', self::resolve()['source_summary'] );
		}

		public function test_missing_landing_page_is_not_set_and_a_bare_host_is_root(): void {
			self::cookie( array( 'lt_channel' => 'ChatGPT Ads' ) );
			$this->assertSame( 'ChatGPT Ads / (not set) / (not set)', self::resolve()['source_summary'] );

			self::cookie(
				array(
					'lt_channel'      => 'Unknown',
					'lt_landing_page' => 'https://example.com',
				)
			);
			$this->assertSame( 'Unknown / (not set) / /', self::resolve()['source_summary'] );
		}

		public function test_unparsable_landing_page_is_not_set_and_a_slash_campaign_is_kept(): void {
			self::cookie(
				array(
					'lt_channel'      => 'Bing Organic',
					'lt_campaign'     => 'a / b',
					'lt_landing_page' => 'not a url',
				)
			);

			$this->assertSame( 'Bing Organic / a / b / (not set)', self::resolve()['source_summary'] );
		}

		public function test_without_lt_channel_the_resolver_classifies_the_last_touch_with_its_referrer(): void {
			self::cookie(
				array(
					'ft_gclid'        => 'first-touch-click',
					'lt_source'       => 'google',
					'lt_referrer'     => 'https://www.google.com/',
					'lt_landing_page' => 'https://example.com/pricing',
				)
			);
			$out = self::resolve();

			$this->assertSame( 'Google Organic', $out['channel'], 'last touch, not the first-touch gclid' );
			$this->assertSame( 'Google Organic / (not set) / /pricing', $out['source_summary'] );
		}

		public function test_without_lt_channel_a_last_touch_click_id_wins(): void {
			self::cookie(
				array(
					'lt_msclkid'  => 'm1',
					'lt_campaign' => 'brand',
				)
			);

			$this->assertSame( 'Microsoft Ads', self::resolve()['channel'] );
		}

		public function test_an_internal_referrer_is_unknown(): void {
			self::cookie(
				array(
					'lt_source'   => 'site',
					'lt_referrer' => 'https://example.com/other',
				)
			);

			$this->assertSame( 'Unknown', self::resolve()['channel'] );
		}

		public function test_a_300_byte_campaign_is_capped_at_255_bytes_without_splitting_a_character(): void {
			self::cookie(
				array(
					'lt_channel'      => 'Google Ads',
					'lt_landing_page' => 'https://example.com/x',
				)
			);
			// The cookie path caps values at 255; build the payload directly to hit the summary cap.
			$adapter = new class() extends ClickTrailSourceSummaryAdapterBase {};
			$adapter->payload = array(
				'lt_channel'      => 'Google Ads',
				'lt_campaign'     => str_repeat( 'é', 150 ),
				'lt_landing_page' => 'https://example.com/x',
			);
			$out = $adapter->resolve( self::BOTH, false );

			$this->assertLessThanOrEqual( 255, strlen( $out['source_summary'] ) );
			$this->assertSame( 1, preg_match( '//u', $out['source_summary'] ) );
			$this->assertStringStartsWith( 'Google Ads / éé', $out['source_summary'] );
		}

		public function test_consent_denied_blanks_both(): void {
			self::cookie( array( 'lt_channel' => 'Google Ads' ) );
			$GLOBALS['clicktrail_test_consent_required']     = true;
			$GLOBALS['clicktrail_test_consent_mode_enabled'] = true;
			$_COOKIE['production_consent']                   = 'denied';
			$out = self::resolve( self::BOTH, true );

			$this->assertSame( '', $out['channel'] );
			$this->assertSame( '', $out['source_summary'] );
		}

		public function test_no_cookie_blanks_both_even_with_posted_values_and_the_marker(): void {
			$_COOKIE = array();
			$out     = self::resolve( self::BOTH + array( 'gclid' => 'A1' ), true );

			$this->assertSame( '', $out['channel'] );
			$this->assertSame( '', $out['source_summary'] );
			$this->assertSame( 'A1', $out['gclid'], 'marked mapped keys still keep their posted value' );
		}

		public function test_fields_are_clicktrail_fields_but_not_attribution(): void {
			$adapter = new ClickTrailSourceSummaryAdapter();
			$this->assertSame( 'channel', $adapter->key( 'ct_channel' ) );
			$this->assertSame( 'source_summary', $adapter->key( 'ct_source_summary' ) );
			$this->assertNull( $adapter->key( 'ct_company' ) );
			$this->assertNotContains( 'channel', \CLICUTCL\Core\Attribution_Provider::get_field_mapping() );
			$this->assertNotContains( 'source_summary', \CLICUTCL\Core\Attribution_Provider::get_field_mapping() );

			$meta = $adapter->meta( array( 'gclid' => 'g', 'channel' => 'Google Ads', 'source_summary' => 'x' ) );
			$this->assertSame( array( 'gclid', 'event_id', 'lead_id' ), array_keys( $meta ), 'entry meta and the log keep the cookie attribution only' );
		}

		public function test_rendered_values_stay_empty_even_when_the_render_filter_opts_in(): void {
			self::cookie( array( 'lt_channel' => 'Google Ads', 'channel' => 'Google Ads', 'gclid' => 'B1' ) );
			$GLOBALS['clicktrail_test_filters']['clicutcl_render_server_attribution_values'] = static fn() => true;
			$adapter = new ClickTrailSourceSummaryAdapter();

			$this->assertArrayNotHasKey( 'channel', $adapter->render() );
			$this->assertArrayNotHasKey( 'source_summary', $adapter->render() );
			$this->assertSame( 'B1', $adapter->render()['gclid'] );
			$this->assertNull( $adapter->cookie_value( 'ct_channel' ) );
		}

		public function test_forms_without_derived_fields_do_not_compute_them(): void {
			self::cookie( array( 'lt_channel' => 'Google Ads', 'gclid' => 'B1' ) );
			$out = self::resolve( array( 'gclid' => '' ) );

			$this->assertSame( '', $out['channel'] );
			$this->assertSame( 'B1', $out['gclid'] );
		}
	}

	/**
	 * Adapter with an injected payload, to reach values the cookie path would already cap.
	 */
	abstract class ClickTrailSourceSummaryAdapterBase extends Abstract_Form_Adapter {
		public $payload = array();

		public function is_active() {
			return true;
		}

		public function get_platform_name() {
			return 'Source Summary Test';
		}

		public function register_hooks() {}

		public function on_submission( $arg1, $arg2 ) {}

		public function populate_fields( $form_or_context ) {
			return $form_or_context;
		}

		protected function get_attribution_payload() {
			return $this->payload;
		}

		public function resolve( array $posted, $marker ) {
			return $this->resolve_submitted_attribution( $posted, $marker );
		}
	}
}
