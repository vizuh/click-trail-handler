<?php
/**
 * UTM link builder and its channel check (#261).
 *
 * @package ClickTrail
 */

declare(strict_types=1);

namespace {
	use CLICUTCL\Admin\Utm_Link_Builder;
	use PHPUnit\Framework\TestCase;

	/**
	 * Class UtmLinkBuilderTest
	 *
	 * @runTestsInSeparateProcesses
	 * @preserveGlobalState disabled
	 */
	final class UtmLinkBuilderTest extends TestCase {
		protected function setUp(): void {
			require_once __DIR__ . '/AdminSettingsSaveStubs.php';
			require_once dirname( __DIR__, 2 ) . '/includes/integrations/forms/class-gf-channel-resolver.php';
			require_once dirname( __DIR__, 2 ) . '/includes/admin/class-utm-link-builder.php';

			$GLOBALS['clicktrail_test_current_user_can']   = true;
			$GLOBALS['clicktrail_test_nonce_ok']           = true;
			$GLOBALS['clicktrail_test_options']            = array();
			$GLOBALS['clicktrail_test_update_option_calls'] = array();
			$GLOBALS['clicktrail_test_transients']         = array();
			$GLOBALS['clicktrail_test_home_url']           = 'https://example.com';
			$_POST                                         = array( 'nonce' => 'n' );
		}

		private static function build( array $input, string $host = 'example.com' ): array {
			return ( new Utm_Link_Builder() )->build( $input, $host );
		}

		public function test_values_are_lower_cased_and_rfc3986_encoded(): void {
			$out = self::build(
				array(
					'url'      => 'https://example.com/offer',
					'source'   => 'Google',
					'medium'   => 'CPC',
					'campaign' => ' Spring Sale ',
				)
			);

			$this->assertSame( array(), $out['errors'] );
			$this->assertSame( 'https://example.com/offer?utm_source=google&utm_medium=cpc&utm_campaign=spring%20sale', $out['url'] );
		}

		public function test_existing_parameters_are_kept_and_existing_utm_values_replaced(): void {
			$out = self::build(
				array(
					'url'     => 'https://example.com/offer?ref=nav&utm_source=old&q=a%2Bb&UTM_MEDIUM=old',
					'source'  => 'newsletter',
					'medium'  => 'email',
					'content' => 'hero',
				)
			);

			$this->assertSame( 'https://example.com/offer?ref=nav&q=a%2Bb&utm_source=newsletter&utm_medium=email&utm_content=hero', $out['url'] );
		}

		public function test_parameters_go_before_the_fragment_and_a_bare_host_gets_a_slash(): void {
			$this->assertSame(
				'https://example.com/p?utm_source=a&utm_medium=b#section',
				self::build( array( 'url' => 'https://example.com/p#section', 'source' => 'a', 'medium' => 'b' ) )['url']
			);
			$this->assertSame(
				'https://example.com/?utm_source=a&utm_medium=b',
				self::build( array( 'url' => 'https://example.com', 'source' => 'a', 'medium' => 'b' ) )['url']
			);
		}

		public function test_empty_source_or_medium_offers_no_link_and_names_the_field(): void {
			$out = self::build( array( 'url' => 'https://example.com/', 'source' => ' ', 'medium' => '' ) );

			$this->assertSame( array( 'source' => 'required', 'medium' => 'required' ), $out['errors'] );
			$this->assertSame( '', $out['url'] );
			$this->assertSame( '', $out['channel'] );
		}

		public function test_unusable_urls_are_rejected(): void {
			$base = array( 'source' => 'a', 'medium' => 'b' );

			$this->assertSame( 'required', self::build( $base )['errors']['url'] );
			$this->assertSame( 'scheme', self::build( $base + array( 'url' => 'ftp://example.com/x' ) )['errors']['url'] );
			$this->assertSame( 'scheme', self::build( $base + array( 'url' => 'javascript://example.com/%0Aalert(1)' ) )['errors']['url'] );
			$this->assertSame( 'credentials', self::build( $base + array( 'url' => 'https://user:pw@example.com/' ) )['errors']['url'] );
			$this->assertSame( 'invalid', self::build( $base + array( 'url' => "https://example.com/\nx" ) )['errors']['url'] );
			$this->assertSame( 'invalid', self::build( $base + array( 'url' => 'example.com/offer' ) )['errors']['url'] );
			$this->assertSame( 'invalid', self::build( array( 'url' => 'https://example.com/', 'source' => "a\x07", 'medium' => 'b' ) )['errors']['source'] );
		}

		public function test_each_value_is_capped_at_255_bytes_without_splitting_a_character(): void {
			$out = self::build( array( 'url' => 'https://example.com/', 'source' => 'a', 'medium' => 'b', 'campaign' => str_repeat( 'é', 200 ) ) );

			preg_match( '/utm_campaign=([^&#]*)/', $out['url'], $m );
			$campaign = rawurldecode( $m[1] );
			$this->assertLessThanOrEqual( 255, strlen( $campaign ) );
			$this->assertSame( 1, preg_match( '//u', $campaign ) );
		}

		public function test_macros_are_kept_literal_with_a_note(): void {
			$out = self::build( array( 'url' => 'https://example.com/', 'source' => 'google', 'medium' => 'email', 'campaign' => '{campaignid}', 'content' => '{{ad.name}}' ) );

			$this->assertStringContainsString( 'utm_campaign={campaignid}', $out['url'] );
			$this->assertStringContainsString( 'utm_content={{ad.name}}', $out['url'] );
			$this->assertSame( array( 'macro' ), $out['notes'] );
		}

		public function test_another_host_is_allowed_with_a_note_and_subdomains_are_the_same_site(): void {
			$this->assertContains( 'other_host', self::build( array( 'url' => 'https://shop.other.test/', 'source' => 'a', 'medium' => 'b' ) )['notes'] );
			$this->assertNotContains( 'other_host', self::build( array( 'url' => 'https://www.example.com/', 'source' => 'a', 'medium' => 'b' ) )['notes'] );
			$this->assertNotContains( 'other_host', self::build( array( 'url' => 'https://shop.example.com/', 'source' => 'a', 'medium' => 'b' ) )['notes'] );
		}

		public function test_no_referrer_unknown_is_warned(): void {
			$out = self::build( array( 'url' => 'https://example.com/', 'source' => 'newsletter', 'medium' => 'email' ) );

			$this->assertSame( 'Unknown', $out['channel'] );
			$this->assertSame( array( 'unknown' ), $out['warnings'] );
		}

		public function test_a_medium_that_looks_paid_but_is_not_gets_the_softer_note_too(): void {
			$out = self::build( array( 'url' => 'https://example.com/', 'source' => 'linkedin', 'medium' => 'paid-social' ) );

			$this->assertSame( 'Unknown', $out['channel'] );
			$this->assertSame( array( 'unknown', 'medium_not_paid' ), $out['warnings'] );
		}

		public function test_an_ai_source_or_a_click_id_gets_its_label_and_no_warning(): void {
			$ai = self::build( array( 'url' => 'https://example.com/', 'source' => 'ChatGPT.com', 'medium' => 'referral' ) );
			$this->assertSame( 'ChatGPT', $ai['channel'] );
			$this->assertSame( array(), $ai['warnings'] );

			$ads = self::build( array( 'url' => 'https://example.com/?gclid=abc', 'source' => 'google', 'medium' => 'cpc' ) );
			$this->assertSame( 'Google Ads', $ads['channel'] );
			$this->assertSame( array(), $ads['warnings'] );
		}

		/**
		 * The same fixture the JS classifier and the PHP parity test run (SC-001).
		 */
		public function test_channel_matches_the_shared_medium_fixture(): void {
			$fixture = json_decode( (string) file_get_contents( dirname( __DIR__ ) . '/fixtures/channel-medium/cases.json' ), true, 512, JSON_THROW_ON_ERROR );
			$checked = 0;
			foreach ( $fixture['cases'] as $case ) {
				$params = $case['params'];
				if ( '' !== $case['referrer'] || empty( $params['utm_source'] ) || empty( $params['utm_medium'] ) ) {
					continue; // The builder requires both and checks the no-referrer case only.
				}
				$extra = array_diff_key( $params, array_flip( array( 'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content' ) ) );
				$out   = self::build(
					array(
						'url'      => 'https://example.com/landing/' . ( $extra ? '?' . http_build_query( $extra ) : '' ),
						'source'   => $params['utm_source'],
						'medium'   => $params['utm_medium'],
						'campaign' => $params['utm_campaign'] ?? '',
					)
				);
				$this->assertSame( $case['expected'], $out['channel'], $case['id'] );
				++$checked;
			}
			$this->assertGreaterThanOrEqual( 8, $checked );
		}

		private function call(): \AdminSettingsSaveResponse {
			$admin = new class() extends \CLICUTCL\Admin\Admin {
				public function __construct() {}
			};
			try {
				$admin->ajax_build_utm_link();
			} catch ( \AdminSettingsSaveResponse $response ) {
				return $response;
			}
			$this->fail( 'Handler did not respond.' );
		}

		public function test_ajax_returns_the_link_and_channel_and_writes_nothing(): void {
			$_POST += array(
				'url'      => 'https://example.com/offer?ref=nav',
				'source'   => 'newsletter',
				'medium'   => 'email',
				'campaign' => 'Spring Sale',
			);

			$response = $this->call();

			$this->assertTrue( $response->ok );
			$this->assertSame( 'https://example.com/offer?ref=nav&utm_source=newsletter&utm_medium=email&utm_campaign=spring%20sale', $response->data['url'] );
			$this->assertSame( 'Unknown', $response->data['channel'] );
			$this->assertSame( array( 'unknown' ), $response->data['warnings'] );
			$this->assertSame( array(), $GLOBALS['clicktrail_test_options'], 'No option written.' );
			$this->assertSame( array(), $GLOBALS['clicktrail_test_update_option_calls'] );
			$this->assertSame( array(), $GLOBALS['clicktrail_test_transients'], 'No transient or log entry written.' );
			$this->assertArrayNotHasKey( 'wpdb', $GLOBALS, 'No database access.' );
		}

		public function test_ajax_invalid_input_is_a_400_naming_the_fields(): void {
			$_POST += array( 'url' => 'https://example.com/' );

			$response = $this->call();

			$this->assertFalse( $response->ok );
			$this->assertSame( 400, $response->status );
			$this->assertSame( array( 'source' => 'required', 'medium' => 'required' ), $response->data['errors'] );
		}

		public function test_ajax_requires_manage_options_and_the_settings_nonce(): void {
			$GLOBALS['clicktrail_test_current_user_can'] = false;
			$response                                    = $this->call();
			$this->assertSame( 403, $response->status );
			$this->assertSame( 'forbidden', $response->data['code'] );

			$GLOBALS['clicktrail_test_current_user_can'] = true;
			$GLOBALS['clicktrail_test_nonce_ok']         = false;
			$this->expectExceptionMessage( 'nonce_failed' );
			( new class() extends \CLICUTCL\Admin\Admin {
				public function __construct() {}
			} )->ajax_build_utm_link();
		}
	}
}
