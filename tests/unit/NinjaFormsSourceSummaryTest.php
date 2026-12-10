<?php
/**
 * Ninja Forms: derived channel and source summary in the stored extra (#259).
 *
 * Ninja Forms fields are not filled by ClickTrail (hook_storage), so the two derived values ride
 * with the submission extra and show in the submission detail.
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
	require_once dirname( __DIR__, 2 ) . '/includes/integrations/forms/class-ninja-forms-submission-extra-handler.php';
	require_once dirname( __DIR__, 2 ) . '/includes/integrations/forms/class-ninja-forms-adapter.php';

	use CLICUTCL\Integrations\Forms\Ninja_Forms_Adapter;
	use CLICUTCL\Integrations\Forms\Ninja_Forms_Submission_Extra_Handler;
	use PHPUnit\Framework\TestCase;

	/**
	 * Class NinjaFormsSourceSummaryTest
	 *
	 * @runTestsInSeparateProcesses
	 * @preserveGlobalState disabled
	 */
	final class NinjaFormsSourceSummaryTest extends TestCase {
		protected function setUp(): void {
			require_once dirname( __DIR__ ) . '/helpers/consent-mode-settings-stub.php';
			$_COOKIE = array(
				'attribution' => json_encode(
					array(
						'gclid'           => 'g1',
						'lt_channel'      => 'Google Ads',
						'lt_campaign'     => 'spring-sale',
						'lt_landing_page' => 'https://example.com/landing?gclid=x',
					)
				),
			);
			$GLOBALS['clicktrail_test_consent_required']     = false;
			$GLOBALS['clicktrail_test_consent_mode_enabled'] = false;
			$GLOBALS['clicktrail_test_filters']              = array();
		}

		public function test_the_extra_carries_channel_and_source_summary(): void {
			$out   = ( new Ninja_Forms_Adapter() )->inject_attribution( array( 'form_id' => 3 ) );
			$extra = $out['extra'][ Ninja_Forms_Submission_Extra_Handler::EXTRA_VALUE_KEY ];

			$this->assertSame( 'g1', $extra['gclid'] );
			$this->assertSame( 'Google Ads', $extra['channel'] );
			$this->assertSame( 'Google Ads / spring-sale / /landing', $extra['source_summary'] );

			$rows = ( new \ReflectionMethod( Ninja_Forms_Submission_Extra_Handler::class, 'build_rows' ) );
			$rows->setAccessible( true );
			$labels = array_column( $rows->invoke( new Ninja_Forms_Submission_Extra_Handler(), $extra ), 'value', 'label' );
			$this->assertSame( 'Google Ads / spring-sale / /landing', $labels['Source summary'] ?? null, 'Shown in the submission detail.' );
			$this->assertSame( 'Google Ads', $labels['Channel'] ?? null );
		}

		public function test_denied_consent_stores_neither(): void {
			$GLOBALS['clicktrail_test_consent_required']     = true;
			$GLOBALS['clicktrail_test_consent_mode_enabled'] = true;
			$_COOKIE['production_consent']                   = 'denied';

			$out = ( new Ninja_Forms_Adapter() )->inject_attribution(
				array(
					'form_id' => 3,
					'extra'   => array( Ninja_Forms_Submission_Extra_Handler::EXTRA_VALUE_KEY => array( 'source_summary' => 'stale' ) ),
				)
			);

			$this->assertArrayNotHasKey( 'extra', $out );
		}
	}
}
