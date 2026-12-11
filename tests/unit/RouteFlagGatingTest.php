<?php
/**
 * Events batch and webhook routes exist only while their feature flags are on.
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
	require_once dirname( __DIR__, 2 ) . '/includes/tracking/class-auth.php';
	require_once dirname( __DIR__, 2 ) . '/includes/tracking/class-webhook-auth.php';
	require_once dirname( __DIR__, 2 ) . '/includes/Core/class-cookie-scope.php';
	require_once dirname( __DIR__, 2 ) . '/includes/Core/class-attribution-cookie-reissue.php';
	require_once dirname( __DIR__, 2 ) . '/includes/Core/class-attribution-provider.php';
	require_once dirname( __DIR__, 2 ) . '/includes/database/class-whatsapp-ref-store.php';
	require_once dirname( __DIR__, 2 ) . '/includes/api/class-tracking-controller.php';

	if ( ! class_exists( 'WP_REST_Server' ) ) {
		class WP_REST_Server {
			const CREATABLE = 'POST';
		}
	}

	if ( ! function_exists( 'register_rest_route' ) ) {
		function register_rest_route( $namespace, $route, $args = array() ) {
			$GLOBALS['clicktrail_test_routes'][ $route ] = $args;
			return true;
		}
	}

	use CLICUTCL\Api\Tracking_Controller;
	use CLICUTCL\Core\Storage\Option_Cache;
	use PHPUnit\Framework\TestCase;

	/**
	 * @preserveGlobalState disabled
	 */
	final class RouteFlagGatingTest extends TestCase {
		private const BATCH   = '/events/batch';
		private const WEBHOOK = '/webhooks/(?P<provider>[a-z0-9_-]+)';

		protected function setUp(): void {
			Option_Cache::set( 'clicutcl_tracking_v2', array() );
		}

		protected function tearDown(): void {
			Option_Cache::set( 'clicutcl_tracking_v2', array() );
		}

		/**
		 * @param array<string,int> $feature_flags Flag overrides.
		 * @return string[] Registered route paths.
		 */
		private function registered_routes( array $feature_flags ): array {
			Option_Cache::set( 'clicutcl_tracking_v2', array( 'feature_flags' => $feature_flags ) );
			$GLOBALS['clicktrail_test_routes'] = array();
			( new Tracking_Controller() )->register_routes();

			return array_keys( $GLOBALS['clicktrail_test_routes'] );
		}

		public function test_batch_and_webhook_routes_are_registered_by_default(): void {
			$routes = $this->registered_routes( array() );

			$this->assertContains( self::BATCH, $routes );
			$this->assertContains( self::WEBHOOK, $routes );
		}

		public function test_batch_route_is_not_registered_when_event_v2_is_off(): void {
			$routes = $this->registered_routes( array( 'event_v2' => 0 ) );

			$this->assertNotContains( self::BATCH, $routes );
			$this->assertContains( self::WEBHOOK, $routes );
		}

		public function test_webhook_route_is_not_registered_when_external_webhooks_is_off(): void {
			$routes = $this->registered_routes( array( 'external_webhooks' => 0 ) );

			$this->assertNotContains( self::WEBHOOK, $routes );
			$this->assertContains( self::BATCH, $routes );
		}

		public function test_unrelated_routes_stay_registered_when_both_flags_are_off(): void {
			$routes = $this->registered_routes( array( 'event_v2' => 0, 'external_webhooks' => 0 ) );

			$this->assertNotContains( self::BATCH, $routes );
			$this->assertNotContains( self::WEBHOOK, $routes );
			$this->assertContains( '/cookie-refresh', $routes );
		}
	}
}
