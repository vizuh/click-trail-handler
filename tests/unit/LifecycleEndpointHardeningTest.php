<?php
/**
 * `POST /clicutcl/v2/lifecycle/update` hardening: the admin setting "Enable lifecycle endpoint"
 * (`lifecycle.crm_ingestion.enabled`) is enforced for token callers, token callers are rate
 * limited, and a derived `event_id` never depends on the body `token` or on key order.
 *
 * Every test runs in its own process because it loads a recording Dispatcher double that other
 * test files declare differently.
 *
 * @package ClickTrail
 */

declare(strict_types=1);

use CLICUTCL\Api\Tracking_Controller;
use CLICUTCL\Core\Storage\Option_Cache;
use PHPUnit\Framework\TestCase;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class LifecycleEndpointHardeningTest extends TestCase {

	private const TOKEN = 'correct-crm-token';

	private function controller( bool $endpoint_enabled = true ): Tracking_Controller {
		if ( ! defined( 'CLICUTCL_DIR' ) ) {
			define( 'CLICUTCL_DIR', dirname( __DIR__, 2 ) . '/' );
		}
		require_once dirname( __DIR__ ) . '/helpers/lifecycle-dispatcher-double.php';
		foreach ( array(
			'Consent/class-decision-v1.php',
			'Consent/class-resolver-v1.php',
			'Consent/class-snapshot-v1.php',
			'server-side/class-consent.php',
			'Core/Storage/class-option-cache.php',
			'support/class-feature-registry.php',
			'tracking/class-settings.php',
			'tracking/class-auth.php',
			'tracking/class-webhook-auth.php',
			'tracking/class-canonicaleventinterfacev2.php',
			'tracking/class-eventv2.php',
			'tracking/class-event-translator-v1-to-v2.php',
			'api/class-tracking-controller.php',
		) as $file ) {
			require_once CLICUTCL_DIR . 'includes/' . $file;
		}

		$GLOBALS['clicktrail_test_transients']       = array();
		$GLOBALS['clicktrail_test_current_user_can'] = false;
		$GLOBALS['ct_lifecycle_dispatches']          = array();
		$GLOBALS['ct_lifecycle_failures']            = array();
		$GLOBALS['ct_lifecycle_intakes']             = array();
		$_SERVER['REMOTE_ADDR']                      = '203.0.113.40';

		Option_Cache::set(
			'clicutcl_tracking_v2',
			array(
				'lifecycle' => array(
					'crm_ingestion' => array(
						'enabled' => $endpoint_enabled ? 1 : 0,
						'token'   => self::TOKEN,
					),
				),
			)
		);

		return new Tracking_Controller();
	}

	private function token_request( array $body = array() ): \WP_REST_Request {
		return new \WP_REST_Request(
			array( 'X-Clicutcl-Crm-Token' => self::TOKEN ),
			(string) wp_json_encode( $body ),
			'/clicutcl/v2/lifecycle/update'
		);
	}

	private function body_request( array $body ): \WP_REST_Request {
		return new \WP_REST_Request( array(), (string) wp_json_encode( $body ), '/clicutcl/v2/lifecycle/update' );
	}

	// ------------------------------------------------------------------
	// lifecycle.crm_ingestion.enabled
	// ------------------------------------------------------------------

	public function test_valid_header_token_is_refused_when_the_endpoint_setting_is_off(): void {
		$controller = $this->controller( false );

		$result = $controller->lifecycle_permissions_check( $this->token_request() );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'lifecycle_disabled', $result->get_error_code() );
		$this->assertSame( 403, $result->get_error_data()['status'] );
	}

	public function test_valid_body_token_is_refused_when_the_endpoint_setting_is_off(): void {
		$controller = $this->controller( false );

		$result = $controller->lifecycle_permissions_check(
			$this->body_request( array( 'token' => self::TOKEN, 'stage' => 'lead' ) )
		);

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'lifecycle_disabled', $result->get_error_code() );
	}

	public function test_setting_absent_from_stored_options_counts_as_off(): void {
		$controller = $this->controller();
		Option_Cache::set(
			'clicutcl_tracking_v2',
			array( 'lifecycle' => array( 'crm_ingestion' => array( 'token' => self::TOKEN ) ) )
		);

		$result = $controller->lifecycle_permissions_check( $this->token_request() );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'lifecycle_disabled', $result->get_error_code() );
	}

	public function test_valid_token_is_accepted_when_the_endpoint_setting_is_on(): void {
		$controller = $this->controller( true );

		$this->assertTrue( $controller->lifecycle_permissions_check( $this->token_request() ) );
	}

	public function test_wrong_token_is_still_refused_when_the_endpoint_setting_is_on(): void {
		$controller = $this->controller( true );
		$request    = new \WP_REST_Request(
			array( 'X-Clicutcl-Crm-Token' => 'wrong-crm-token' ),
			'{}',
			'/clicutcl/v2/lifecycle/update'
		);

		$result = $controller->lifecycle_permissions_check( $request );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'crm_unauthorized', $result->get_error_code() );
	}

	public function test_administrator_is_not_gated_by_the_endpoint_setting(): void {
		$controller                                  = $this->controller( false );
		$GLOBALS['clicktrail_test_current_user_can'] = true;

		$this->assertTrue(
			$controller->lifecycle_permissions_check( new \WP_REST_Request( array(), '{}', '/clicutcl/v2/lifecycle/update' ) )
		);
	}

	// ------------------------------------------------------------------
	// Rate limit
	// ------------------------------------------------------------------

	public function test_token_callers_are_rate_limited_under_the_lifecycle_scope(): void {
		$controller = $this->controller( true );
		$scopes     = array();
		$GLOBALS['clicktrail_test_filters']['clicutcl_v2_rate_limit'] = static function ( $limit, $scope ) use ( &$scopes ) {
			$scopes[] = $scope;
			return 2;
		};

		$this->assertTrue( $controller->lifecycle_permissions_check( $this->token_request() ) );
		$this->assertTrue( $controller->lifecycle_permissions_check( $this->token_request() ) );
		$third = $controller->lifecycle_permissions_check( $this->token_request() );

		$this->assertInstanceOf( \WP_Error::class, $third );
		$this->assertSame( 'rate_limited', $third->get_error_code() );
		$this->assertSame( 429, $third->get_error_data()['status'] );
		$this->assertSame( array( 'lifecycle', 'lifecycle', 'lifecycle' ), $scopes );
		$this->assertSame( array( 'rate_limited' ), $GLOBALS['ct_lifecycle_failures'] );
	}

	public function test_wrong_token_guesses_count_toward_the_rate_limit(): void {
		$controller = $this->controller( true );
		$GLOBALS['clicktrail_test_filters']['clicutcl_v2_rate_limit'] = static fn() => 1;
		$wrong = new \WP_REST_Request(
			array( 'X-Clicutcl-Crm-Token' => 'guess-1' ),
			'{}',
			'/clicutcl/v2/lifecycle/update'
		);

		$this->assertSame( 'crm_unauthorized', $controller->lifecycle_permissions_check( $wrong )->get_error_code() );
		$this->assertSame( 'rate_limited', $controller->lifecycle_permissions_check( $this->token_request() )->get_error_code() );
	}

	public function test_administrator_is_not_rate_limited(): void {
		$controller                                  = $this->controller( true );
		$GLOBALS['clicktrail_test_current_user_can'] = true;
		$GLOBALS['clicktrail_test_filters']['clicutcl_v2_rate_limit'] = static fn() => 1;
		$request = new \WP_REST_Request( array(), '{}', '/clicutcl/v2/lifecycle/update' );

		$this->assertTrue( $controller->lifecycle_permissions_check( $request ) );
		$this->assertTrue( $controller->lifecycle_permissions_check( $request ) );
	}

	// ------------------------------------------------------------------
	// Derived event_id
	// ------------------------------------------------------------------

	public function test_derived_event_id_does_not_depend_on_the_body_token(): void {
		$controller = $this->controller();

		$with_token    = $controller->lifecycle_update(
			$this->body_request( array( 'stage' => 'client_won', 'lead_id' => 'L-1', 'token' => self::TOKEN ) )
		);
		$without_token = $controller->lifecycle_update(
			$this->body_request( array( 'stage' => 'client_won', 'lead_id' => 'L-1' ) )
		);

		$this->assertIsArray( $with_token );
		$this->assertStringStartsWith( 'lifecycle_', $with_token['event_id'] );
		$this->assertSame( $without_token['event_id'], $with_token['event_id'] );
	}

	public function test_derived_event_id_is_not_a_hash_of_the_body_including_the_token(): void {
		$controller = $this->controller();
		$body       = array( 'stage' => 'client_won', 'lead_id' => 'L-1', 'token' => self::TOKEN );

		$response = $controller->lifecycle_update( $this->body_request( $body ) );

		$this->assertNotSame(
			'lifecycle_' . md5( 'client_won|L-1|' . wp_json_encode( $body ) ),
			$response['event_id']
		);
		$this->assertStringNotContainsString( self::TOKEN, (string) wp_json_encode( $GLOBALS['ct_lifecycle_dispatches'] ) );
	}

	public function test_derived_event_id_ignores_key_order_and_unforwarded_keys(): void {
		$controller = $this->controller();

		$a = $controller->lifecycle_update(
			$this->body_request( array( 'stage' => 'qualified_lead', 'lead_id' => 'L-2', 'provider' => 'hubspot' ) )
		);
		$b = $controller->lifecycle_update(
			$this->body_request( array( 'provider' => 'hubspot', 'note' => 'call back', 'lead_id' => 'L-2', 'stage' => 'qualified_lead' ) )
		);

		$this->assertSame( $a['event_id'], $b['event_id'] );
	}

	public function test_derived_event_id_still_separates_stage_lead_and_provider(): void {
		$controller = $this->controller();
		$ids        = array();
		foreach ( array(
			array( 'stage' => 'qualified_lead', 'lead_id' => 'L-3' ),
			array( 'stage' => 'client_won', 'lead_id' => 'L-3' ),
			array( 'stage' => 'client_won', 'lead_id' => 'L-4' ),
			array( 'stage' => 'client_won', 'lead_id' => 'L-4', 'provider' => 'hubspot' ),
		) as $body ) {
			$ids[] = $controller->lifecycle_update( $this->body_request( $body ) )['event_id'];
		}

		$this->assertCount( 4, array_unique( $ids ) );
	}

	public function test_default_provider_and_explicit_crm_provider_share_an_event_id(): void {
		$controller = $this->controller();

		$implicit = $controller->lifecycle_update( $this->body_request( array( 'stage' => 'lead', 'lead_id' => 'L-5' ) ) );
		$explicit = $controller->lifecycle_update(
			$this->body_request( array( 'stage' => 'lead', 'lead_id' => 'L-5', 'provider' => 'crm' ) )
		);

		$this->assertSame( $implicit['event_id'], $explicit['event_id'] );
	}

	public function test_caller_event_id_is_used_unchanged(): void {
		$controller = $this->controller();

		$response = $controller->lifecycle_update(
			$this->body_request( array( 'stage' => 'lead', 'lead_id' => 'L-6', 'event_id' => 'crm-evt-77', 'token' => self::TOKEN ) )
		);

		$this->assertSame( 'crm-evt-77', $response['event_id'] );
		$this->assertSame( 'crm-evt-77', $GLOBALS['ct_lifecycle_dispatches'][0]['event_id'] );
		$this->assertSame( array( 'lifecycle' ), $GLOBALS['ct_lifecycle_intakes'] );
	}
}
