<?php
/**
 * Gravity Forms `{clicutcl_click_id}`: prints the click ID of an entry for every ad click ID the
 * adapter stores, and never changes what it prints when one of the first eight keys is there.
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
	require_once dirname( __DIR__, 2 ) . '/includes/Core/Storage/class-option-cache.php';
	require_once dirname( __DIR__, 2 ) . '/includes/settings/class-attribution-settings.php';
	require_once dirname( __DIR__, 2 ) . '/includes/integrations/forms/interface-form-adapter.php';
	require_once dirname( __DIR__, 2 ) . '/includes/tracking/class-claim-lock.php';
	require_once dirname( __DIR__, 2 ) . '/includes/integrations/forms/class-abstract-form-adapter.php';
	require_once dirname( __DIR__, 2 ) . '/includes/integrations/forms/class-gf-channel-resolver.php';
	require_once dirname( __DIR__, 2 ) . '/includes/integrations/forms/class-gf-form-settings-tab.php';
	require_once dirname( __DIR__, 2 ) . '/includes/integrations/forms/class-gf-merge-tags.php';
	require_once dirname( __DIR__, 2 ) . '/includes/integrations/forms/class-gravity-forms-adapter.php';

	use CLICUTCL\Core\Attribution_Provider;
	use CLICUTCL\Integrations\Forms\Gf_Form_Settings_Tab;
	use CLICUTCL\Integrations\Forms\Gf_Merge_Tags;
	use CLICUTCL\Integrations\Forms\Gravity_Forms_Adapter;
	use CLICUTCL\Settings\Attribution_Settings;
	use PHPUnit\Framework\TestCase;

	/**
	 * Real adapter, cookie parsing and meta write; only the events row and dispatch are left out.
	 */
	final class ClickTrailClickIdMergeTagGf extends Gravity_Forms_Adapter {
		protected function log_submission( $platform, $form_id, $attribution, $identity_input = array(), $entry_id = null ) {
			return array(
				'event_id' => 'evt',
				'lead_id'  => 'lead',
			);
		}
	}

	/**
	 * Class GravityFormsClickIdMergeTagTest
	 *
	 * @runTestsInSeparateProcesses
	 * @preserveGlobalState disabled
	 */
	final class GravityFormsClickIdMergeTagTest extends TestCase {
		private const FORM = array(
			'id'                        => 7,
			'clicutcl_tracking_enabled' => '1',
		);

		/** The keys the tag read before the others were added, in their order. */
		private const FIRST_EIGHT = array( 'gclid', 'msclkid', 'ttclid', 'li_fat_id', 'rdt_cid', 'pin_cid', 'snap_cid', 'mc_cid' );

		/** The keys added after them, in their order. */
		private const ADDED = array( 'wbraid', 'gbraid', 'fbclid', 'twclid', 'sccid', 'epik', 'dclid' );

		protected function setUp(): void {
			require_once dirname( __DIR__ ) . '/helpers/consent-mode-settings-stub.php';
			// Declared here, inside the test's own process, so other test files keep their doubles.
			if ( ! function_exists( 'gform_add_meta' ) ) {
				function gform_add_meta( $entry_id, $key, $value ) {
					$GLOBALS['clicktrail_test_gf_meta'][ $entry_id ][ $key ] = $value;
				}
				function gform_get_meta( $entry_id, $key ) {
					return $GLOBALS['clicktrail_test_gf_meta'][ $entry_id ][ $key ] ?? false;
				}
			}
			if ( ! function_exists( 'add_filter' ) ) {
				function add_filter( $tag, $callback, $priority = 10, $accepted_args = 1 ) {
					return true;
				}
			}
			if ( ! function_exists( 'esc_html' ) ) {
				function esc_html( $text ) {
					return htmlspecialchars( (string) $text, ENT_QUOTES );
				}
			}
			$_SERVER['HTTP_HOST']                            = 'example.com';
			$GLOBALS['clicktrail_test_gf_meta']              = array();
			$GLOBALS['clicktrail_test_consent_required']     = false;
			$GLOBALS['clicktrail_test_consent_mode_enabled'] = false;
		}

		/**
		 * Submit a form with this cookie, then resolve the tag for the stored entry.
		 *
		 * @param array $cookie Attribution cookie.
		 * @return string
		 */
		private function printed( array $cookie ): string {
			$_COOKIE                            = array( 'attribution' => json_encode( $cookie ) );
			$GLOBALS['clicktrail_test_gf_meta'] = array();
			( new ClickTrailClickIdMergeTagGf() )->on_submission( array( 'id' => 501 ), self::FORM );

			$tags = new Gf_Merge_Tags( new Gf_Form_Settings_Tab( new Attribution_Settings() ) );

			return $tags->replace( '[{clicutcl_click_id}]', self::FORM, array( 'id' => 501 ), false, false, false, 'html' );
		}

		/**
		 * Cookie with one value per key.
		 *
		 * @param string[] $keys Click ID keys.
		 * @return array<string,string>
		 */
		private static function cookie( array $keys ): array {
			return array_combine( $keys, array_map( static fn( $key ) => 'id-' . $key, $keys ) );
		}

		public function test_every_stored_click_id_is_printed_when_it_is_the_only_one(): void {
			$expected = array();
			$actual   = array();
			foreach ( array_diff( Attribution_Provider::get_click_id_fields(), array( 'mc_eid' ) ) as $key ) {
				$expected[ $key ] = '[id-' . $key . ']';
				$actual[ $key ]   = $this->printed( array( 'lt_' . $key => 'id-' . $key ) );
				$this->assertSame( 'id-' . $key, gform_get_meta( 501, 'ct_' . $key ), 'the adapter stores the key as entry meta' );
			}

			$this->assertSame( $expected, $actual );
		}

		/**
		 * Gravity Forms sends the notifications between `gform_entry_created` and `gform_after_submission`.
		 */
		public function test_the_tags_are_filled_when_the_notification_is_sent(): void {
			$_COOKIE = array(
				'attribution' => json_encode(
					array(
						'gclid'      => 'G1',
						'ft_source'  => 'google',
						'ft_medium'  => 'cpc',
						'ft_channel' => 'Google Ads',
						'event_id'   => 'forged',
						'lead_id'    => 'forged',
					)
				),
			);
			$adapter = new ClickTrailClickIdMergeTagGf();
			$tags    = new Gf_Merge_Tags( new Gf_Form_Settings_Tab( new Attribution_Settings() ) );
			$entry   = array( 'id' => 501 );

			$adapter->on_entry_created( $entry, self::FORM );
			$email = $tags->replace( '{clicutcl_channel}|{clicutcl_utm_source}|{clicutcl_click_id}', self::FORM, $entry, false, false, false, 'html' );
			$this->assertSame( 'Google Ads|google|G1', $email );
			$this->assertFalse( gform_get_meta( 501, 'ct_event_id' ), 'Only log_submission() gives an entry its IDs.' );

			$before = $GLOBALS['clicktrail_test_gf_meta'][501];
			$adapter->on_submission( $entry, self::FORM );
			$added = array_diff_key( $GLOBALS['clicktrail_test_gf_meta'][501], $before );
			ksort( $added );
			$this->assertSame( array( 'ct_event_id' => 'evt', 'ct_lead_id' => 'lead' ), $added );
		}

		public function test_nothing_is_written_at_entry_creation_without_consent_or_with_the_form_off(): void {
			$_COOKIE = array( 'attribution' => json_encode( array( 'gclid' => 'G1' ) ) );
			$GLOBALS['clicktrail_test_consent_mode_enabled'] = true;
			$GLOBALS['clicktrail_test_consent_required']     = true;
			( new ClickTrailClickIdMergeTagGf() )->on_entry_created( array( 'id' => 501 ), self::FORM );
			$this->assertSame( array(), $GLOBALS['clicktrail_test_gf_meta'] );

			$GLOBALS['clicktrail_test_consent_mode_enabled'] = false;
			$GLOBALS['clicktrail_test_consent_required']     = false;
			$adapter = new ClickTrailClickIdMergeTagGf();
			if ( ! function_exists( 'add_action' ) ) {
				function add_action( $tag, $callback, $priority = 10, $accepted_args = 1 ) {
					return true;
				}
			}
			$adapter->register_hooks();
			$adapter->on_entry_created( array( 'id' => 501 ), array( 'id' => 7, 'clicutcl_tracking_enabled' => '0' ) );
			$this->assertSame( array(), $GLOBALS['clicktrail_test_gf_meta'] );
		}

		public function test_the_snapchat_alias_is_printed(): void {
			$this->assertSame( '[S1]', $this->printed( array( 'sc_click_id' => 'S1' ) ) );
		}

		public function test_an_entry_with_one_of_the_first_eight_keys_prints_what_it_did(): void {
			foreach ( self::FIRST_EIGHT as $at => $key ) {
				// Every key that comes after this one, and every added key, is in the entry too.
				$cookie = self::cookie( array_merge( self::ADDED, array( 'mc_eid' ), array_slice( self::FIRST_EIGHT, $at ) ) );
				// The newest click is one of the added keys.
				$cookie['attribution_selected_click_id'] = 'id-fbclid';

				$this->assertSame( '[id-' . $key . ']', $this->printed( $cookie ) );
			}
		}

		public function test_the_added_keys_have_a_fixed_order(): void {
			foreach ( self::ADDED as $at => $key ) {
				$this->assertSame( '[id-' . $key . ']', $this->printed( self::cookie( array_reverse( array_slice( self::ADDED, $at ) ) ) ) );
			}
		}

		public function test_a_mailchimp_subscriber_id_and_paid_markers_are_not_printed(): void {
			$this->assertSame(
				'[]',
				$this->printed(
					array(
						'mc_eid'         => 'E1',
						'gad_source'     => '1',
						'gad_campaignid' => '123',
						'oppref'         => 'O1',
					)
				)
			);
			$this->assertSame( 'E1', gform_get_meta( 501, 'ct_mc_eid' ), 'still stored with the entry' );
		}

		public function test_an_added_click_id_is_escaped(): void {
			$this->assertSame( '[&lt;b&gt;x]', $this->printed( array( 'fbclid' => '<b>x' ) ) );
		}
	}
}
