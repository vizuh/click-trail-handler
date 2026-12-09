<?php
/**
 * Per-platform form capture switch and form_submission_identity = none.
 *
 * @package ClickTrail
 */

declare(strict_types=1);

namespace {
	require_once dirname( __DIR__, 2 ) . '/includes/Consent/class-decision-v1.php';
	require_once dirname( __DIR__, 2 ) . '/includes/Consent/class-resolver-v1.php';
	require_once dirname( __DIR__, 2 ) . '/includes/Consent/class-snapshot-v1.php';
	require_once dirname( __DIR__, 2 ) . '/includes/server-side/class-consent.php';
	require_once dirname( __DIR__, 2 ) . '/includes/Core/Storage/class-option-cache.php';
	require_once dirname( __DIR__, 2 ) . '/includes/settings/class-attribution-settings.php';
	require_once dirname( __DIR__, 2 ) . '/includes/support/class-feature-registry.php';
	require_once dirname( __DIR__, 2 ) . '/includes/tracking/class-settings.php';
	require_once dirname( __DIR__, 2 ) . '/includes/tracking/class-dedup-store.php';
	require_once dirname( __DIR__, 2 ) . '/includes/Core/class-attribution-provider.php';
	require_once dirname( __DIR__, 2 ) . '/includes/integrations/class-form-integration-manager.php';
	require_once dirname( __DIR__, 2 ) . '/includes/integrations/forms/interface-form-adapter.php';
	require_once dirname( __DIR__, 2 ) . '/includes/tracking/class-claim-lock.php';
	require_once dirname( __DIR__, 2 ) . '/includes/integrations/forms/class-abstract-form-adapter.php';
	require_once dirname( __DIR__, 2 ) . '/includes/integrations/forms/class-gravity-forms-adapter.php';

	use CLICUTCL\Core\Storage\Option_Cache;
	use CLICUTCL\Integrations\Form_Integration_Manager;
	use CLICUTCL\Integrations\Forms\Abstract_Form_Adapter;
	use CLICUTCL\Integrations\Forms\Gravity_Forms_Adapter;
	use PHPUnit\Framework\TestCase;

	/**
	 * Covers the form_capture platform map and the identity none policy.
	 *
	 * @preserveGlobalState disabled
	 */
	final class FormCaptureIdentityPolicyTest extends TestCase {
		protected function setUp(): void {
			Option_Cache::set( 'clicutcl_tracking_v2', array() );
			$GLOBALS['clicktrail_test_filters'] = array();
		}

		protected function tearDown(): void {
			Option_Cache::set( 'clicutcl_tracking_v2', array() );
			$GLOBALS['clicktrail_test_filters'] = array();
		}

		public function test_platform_with_capture_switched_off_is_not_captured(): void {
			Option_Cache::set( 'clicutcl_tracking_v2', array( 'form_capture' => array( 'gravityforms' => 0 ) ) );

			$this->assertFalse( Form_Integration_Manager::capture_enabled( 'gravityforms' ) );
			$this->assertTrue( Form_Integration_Manager::capture_enabled( 'fluentform' ) );
		}

		public function test_capture_filter_can_override_the_platform_switch(): void {
			Option_Cache::set( 'clicutcl_tracking_v2', array( 'form_capture' => array( 'gravityforms' => 0 ) ) );
			$GLOBALS['clicktrail_test_filters']['clicutcl_form_capture_enabled'] = static function ( $enabled, $platform ) {
				return 'gravityforms' === $platform ? true : $enabled;
			};

			$this->assertTrue( Form_Integration_Manager::capture_enabled( 'gravityforms' ) );
		}

		public function test_identity_none_policy_resolves_no_identity_payload(): void {
			Option_Cache::set( 'clicutcl_tracking_v2', array( 'identity_policy' => array( 'form_submission_identity' => 'none' ) ) );

			$adapter = ( new \ReflectionClass( Gravity_Forms_Adapter::class ) )->newInstanceWithoutConstructor();
			$method  = new \ReflectionMethod( Abstract_Form_Adapter::class, 'resolve_identity_payload' );
			$method->setAccessible( true );

			$payload = $method->invoke( $adapter, array( 'email' => 'lead@example.com', 'phone' => '+351912345678' ) );

			$this->assertSame( array(), $payload );
		}
	}
}
