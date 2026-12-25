<?php
/**
 * Gravity Forms channel fallback: without `lt_channel` in the cookie, the last-touch label comes from
 * the last touch and the first-touch label from the first touch.
 *
 * The browser script writes `lt_channel` on every visit it can classify, also on a decorated cross-domain
 * link. It is missing in cookies from before the label, and after a token arrival whose URL lost its
 * parameters and has no referrer: that cookie has `ft_*` / `lt_*` source and medium and the unprefixed
 * click IDs, but no channel and no `lt_<click id>`.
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
	require_once dirname( __DIR__, 2 ) . '/includes/integrations/forms/class-abstract-form-adapter.php';
	require_once dirname( __DIR__, 2 ) . '/includes/integrations/forms/class-gf-channel-resolver.php';
	require_once dirname( __DIR__, 2 ) . '/includes/integrations/forms/class-gravity-forms-adapter.php';

	use CLICUTCL\Integrations\Forms\Gravity_Forms_Adapter;
	use PHPUnit\Framework\TestCase;

	if ( ! function_exists( 'wp_slash' ) ) {
		function wp_slash( $value ) {
			return is_string( $value ) ? addslashes( $value ) : $value;
		}
	}

	if ( ! function_exists( 'gform_add_meta' ) ) {
		function gform_add_meta( $entry_id, $key, $value ) {
			$GLOBALS['clicktrail_test_gf_meta'][] = array( $entry_id, $key, $value );
		}
	}

	/**
	 * Real adapter and real cookie parsing; only the events row and dispatch are left out.
	 */
	final class ClickTrailLastTouchChannelGf extends Gravity_Forms_Adapter {
		protected function log_submission( $platform, $form_id, $attribution, $identity_input = array(), $entry_id = null ) {
			return array(
				'event_id' => 'evt',
				'lead_id'  => 'lead',
			);
		}
	}

	/**
	 * Class GravityFormsLastTouchChannelTest
	 *
	 * @runTestsInSeparateProcesses
	 * @preserveGlobalState disabled
	 */
	final class GravityFormsLastTouchChannelTest extends TestCase {
		private const FT_GOOGLE_CPC = array(
			'ft_source' => 'google',
			'ft_medium' => 'cpc',
		);

		protected function setUp(): void {
			require_once dirname( __DIR__ ) . '/helpers/consent-mode-settings-stub.php';
			$_SERVER['HTTP_HOST']                            = 'example.com';
			$_POST                                           = array();
			$GLOBALS['clicktrail_test_gf_meta']              = array();
			$GLOBALS['clicktrail_test_consent_required']     = false;
			$GLOBALS['clicktrail_test_consent_mode_enabled'] = false;
		}

		/**
		 * Entry meta on_submission() stores for a cookie.
		 *
		 * @param array $cookie Attribution cookie.
		 * @return array<string,mixed>
		 */
		private function stored_meta( array $cookie ): array {
			$_COOKIE = array( 'attribution' => json_encode( $cookie ) );
			$GLOBALS['clicktrail_test_gf_meta'] = array();
			( new ClickTrailLastTouchChannelGf() )->on_submission( array( 'id' => 501 ), array( 'id' => 7 ) );

			return array_column( $GLOBALS['clicktrail_test_gf_meta'], 2, 1 );
		}

		/**
		 * Value the `ct_channel` input gets for a cookie.
		 *
		 * @param array $cookie Attribution cookie.
		 * @return string
		 */
		private function derived_channel( array $cookie ): string {
			$_COOKIE = array( 'attribution' => json_encode( $cookie ) );
			$_POST   = array( 'input_10' => 'posted' );
			$field   = (object) array(
				'id'                => 10,
				'type'              => 'hidden',
				'allowsPrepopulate' => true,
				'inputName'         => 'ct_channel',
			);
			( new ClickTrailLastTouchChannelGf() )->refresh_submitted_fields(
				array(
					'id'     => 7,
					'fields' => array( $field ),
				)
			);

			return $_POST['input_10'];
		}

		/**
		 * Cookie without lt_channel => stored last-touch label.
		 *
		 * @return array<string, array{0: array<string,string>, 1: string}>
		 */
		public function last_touch_cases(): array {
			$google_ads_first = self::FT_GOOGLE_CPC;

			return array(
				'newsletter after a paid first touch'        => array(
					$google_ads_first + array(
						'lt_source' => 'newsletter',
						'lt_medium' => 'email',
					),
					'Unknown',
				),
				'paid social after a paid search first touch' => array(
					$google_ads_first + array(
						'lt_source' => 'facebook',
						'lt_medium' => 'paid_social',
					),
					'Facebook Ads',
				),
				'last-touch click ID'                        => array(
					$google_ads_first + array( 'lt_msclkid' => 'm1' ),
					'Microsoft Ads',
				),
				'last-touch referrer'                        => array(
					$google_ads_first + array(
						'lt_source'   => 'google',
						'lt_medium'   => 'organic',
						'lt_referrer' => 'https://www.google.com/',
					),
					'Google Organic',
				),
				'first-touch click ID mirrored at the top level' => array(
					$google_ads_first + array(
						'ft_gclid'  => 'G1',
						'gclid'     => 'G1',
						'lt_source' => 'newsletter',
						'lt_medium' => 'email',
					),
					'Unknown',
				),
				'token arrival, ad click then newsletter'    => array(
					$google_ads_first + array(
						'gclid'              => 'G1',
						'lt_source'          => 'newsletter',
						'lt_medium'          => 'email',
						'lt_touch_timestamp' => '2026-12-01T00:00:00.000Z',
					),
					'Unknown',
				),
				'older cookie, ad click then Mailchimp'      => array(
					$google_ads_first + array(
						'gclid'     => 'G1',
						'mc_cid'    => 'M1',
						'lt_source' => 'newsletter',
						'lt_medium' => 'email',
					),
					'Mailchimp',
				),
				'token arrival, one auto-tagged ad click'    => array(
					array(
						'ft_medium'          => 'cpc',
						'lt_medium'          => 'cpc',
						'gclid'              => 'G1',
						'lt_touch_timestamp' => '2026-12-01T00:00:00.000Z',
					),
					'Google Ads',
				),
				'token arrival, organic then ad click'       => array(
					array(
						'ft_source' => 'google',
						'ft_medium' => 'organic',
						'lt_medium' => 'cpc',
						'gclid'     => 'G1',
					),
					'Google Ads',
				),
				'token arrival, social click with fbclid'    => array(
					array(
						'ft_source' => 'fb-page',
						'ft_medium' => 'social',
						'lt_source' => 'fb-page',
						'lt_medium' => 'social',
						'fbclid'    => 'F1',
					),
					'Facebook Organic',
				),
				'token arrival, fbclid only'                 => array(
					array(
						'fbclid'             => 'F1',
						'lt_touch_timestamp' => '2026-12-01T00:00:00.000Z',
						'lt_landing_page'    => 'https://example.com/',
					),
					'Facebook Organic',
				),
				'token arrival, display ad'                  => array(
					$google_ads_first + array(
						'gclid'     => 'G2',
						'lt_source' => 'google',
						'lt_medium' => 'display',
					),
					'Google Ads',
				),
				'token arrival, paid medium with a hyphen'   => array(
					$google_ads_first + array(
						'ttclid'    => 'T1',
						'lt_source' => 'tiktok',
						'lt_medium' => 'paid-social',
					),
					'TikTok Ads',
				),
				'email, ad click, email: the ad click was in the middle' => array(
					array(
						'ft_source' => 'newsletter',
						'ft_medium' => 'email',
						'gclid'     => 'G1',
						'lt_source' => 'newsletter',
						'lt_medium' => 'email',
					),
					'Unknown',
				),
				'a cookie that knows the click IDs of its touches ignores the unprefixed copy' => array(
					$google_ads_first + array(
						'ft_gclid'  => 'G1',
						'gclid'     => 'G1',
						'lt_source' => 'partner',
						'lt_medium' => 'banner',
					),
					'Unknown',
				),
				'no last touch: the only recorded touch'     => array( $google_ads_first, 'Google Ads' ),
				'no last touch: unprefixed UTMs only'        => array(
					array(
						'utm_source' => 'google',
						'utm_medium' => 'cpc',
					),
					'Google Ads',
				),
				'no last touch: unprefixed click ID only'    => array( array( 'msclkid' => 'm1' ), 'Microsoft Ads' ),
				'last touch without a source, unprefixed UTMs' => array(
					array(
						'utm_source'         => 'google',
						'utm_medium'         => 'cpc',
						'lt_touch_timestamp' => '2026-12-01T00:00:00.000Z',
					),
					'Google Ads',
				),
			);
		}

		/**
		 * The entry meta and the ct_channel input agree on the last-touch label.
		 *
		 * @dataProvider last_touch_cases
		 *
		 * @param array  $cookie   Attribution cookie without lt_channel.
		 * @param string $expected Label.
		 */
		public function test_last_touch_label( array $cookie, string $expected ): void {
			$this->assertSame( $expected, $this->stored_meta( $cookie )['ct_lt_channel'], 'entry meta' );
			$this->assertSame( $expected, $this->derived_channel( $cookie ), 'ct_channel input' );
		}

		public function test_first_touch_label_still_comes_from_the_first_touch(): void {
			$meta = $this->stored_meta(
				self::FT_GOOGLE_CPC + array(
					'lt_source' => 'newsletter',
					'lt_medium' => 'email',
				)
			);

			$this->assertSame( 'Google Ads', $meta['ct_ft_channel'] );
		}

		public function test_a_cookie_lt_channel_still_wins(): void {
			$cookie = self::FT_GOOGLE_CPC + array(
				'lt_channel' => 'Bing Organic',
				'lt_gclid'   => 'G2',
			);

			$this->assertSame( 'Bing Organic', $this->stored_meta( $cookie )['ct_lt_channel'] );
			$this->assertSame( 'Bing Organic', $this->derived_channel( $cookie ) );
		}

		public function test_channel_filter_gets_the_same_arguments(): void {
			$calls = array();
			$GLOBALS['clicktrail_test_filters']['clicutcl_gf_channel_label'] = static function ( ...$args ) use ( &$calls ) {
				$calls[] = $args;
				return $args[0];
			};
			$cookie = self::FT_GOOGLE_CPC + array(
				'lt_source' => 'newsletter',
				'lt_medium' => 'email',
			);

			$this->stored_meta( $cookie );

			$this->assertSame( array( 'Google Ads', 'Unknown' ), array_column( $calls, 0 ) );
			foreach ( $calls as $call ) {
				$this->assertCount( 4, $call );
				$this->assertSame( 'google', $call[1]['ft_source'], 'the whole payload, first touch included' );
				$this->assertSame( 'newsletter', $call[1]['lt_source'] );
				$this->assertSame( array( 'id' => 501 ), $call[2] );
				$this->assertSame( array( 'id' => 7 ), $call[3] );
			}
		}

		public function test_public_fallback_method_is_unchanged_for_outside_callers(): void {
			$this->assertSame(
				'Google Ads',
				( new Gravity_Forms_Adapter() )->resolve_channel_fallback( self::FT_GOOGLE_CPC + array( 'lt_source' => 'newsletter' ) )
			);
		}
	}
}
