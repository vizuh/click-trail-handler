<?php
/**
 * REST API Tracking Controller v2
 *
 * @package ClickTrail
 */

namespace CLICUTCL\Api;

use CLICUTCL\Core\Attribution_Cookie_Reissue;
use CLICUTCL\Database\Whatsapp_Ref_Store;
use CLICUTCL\Server_Side\Dispatcher;
use CLICUTCL\Server_Side\Consent;
use CLICUTCL\Settings\Attribution_Settings;
use CLICUTCL\Tracking\Auth;
use CLICUTCL\Tracking\Dedup_Store;
use CLICUTCL\Tracking\Event_Translator_V1_To_V2;
use CLICUTCL\Tracking\EventV2;
use CLICUTCL\Tracking\Identity_Resolver;
use CLICUTCL\Tracking\Settings as Tracking_Settings;
use CLICUTCL\Tracking\Webhook_Auth;
use CLICUTCL\Tracking\WebhookProviderAdapterInterface;
use CLICUTCL\Tracking\Webhooks\CalendlyWebhookAdapter;
use CLICUTCL\Tracking\Webhooks\HubSpotWebhookAdapter;
use CLICUTCL\Tracking\Webhooks\TypeformWebhookAdapter;
use WP_Error;
use WP_REST_Controller;
use WP_REST_Request;
use WP_REST_Server;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once CLICUTCL_DIR . 'includes/api/traits/trait-tracking-controller-attribution-token.php';
require_once CLICUTCL_DIR . 'includes/api/traits/trait-tracking-controller-security.php';
require_once CLICUTCL_DIR . 'includes/api/traits/trait-tracking-controller-debug.php';

/**
 * Class Tracking_Controller
 */
class Tracking_Controller extends WP_REST_Controller {
	use Tracking_Controller_Attribution_Token_Trait;
	use Tracking_Controller_Security_Trait;
	use Tracking_Controller_Debug_Trait;

	/**
	 * Transient key for v2 debug intake ring buffer.
	 */
	private const INTAKE_DEBUG_TRANSIENT = 'clicutcl_v2_events_buffer';

	/**
	 * Default ring buffer size.
	 */
	private const INTAKE_DEBUG_MAX = 50;

	/**
	 * Maximum JSON request body size in bytes.
	 */
	private const MAX_BODY_BYTES = 131072;

	/**
	 * Maximum JSON body size, in bytes, of a WhatsApp reference registration.
	 */
	private const MAX_WHATSAPP_REF_BODY_BYTES = 16384;

	/**
	 * Maximum JSON body size, in bytes, of an attribution cookie re-issue request (the body only carries the token).
	 */
	private const MAX_COOKIE_REFRESH_BODY_BYTES = 2048;

	/**
	 * Maximum events accepted per batch.
	 */
	private const MAX_BATCH_EVENTS = 50;

	/**
	 * Default rate limit (requests per window).
	 */
	private const RATE_LIMIT_DEFAULT = 60;

	/**
	 * Rate limit window in seconds.
	 */
	private const RATE_WINDOW_DEFAULT = 60;

	/**
	 * Valid lifecycle stage values for the /lifecycle-update endpoint.
	 * Keyed by value for O(1) isset() validation.
	 *
	 * @var array<string,true>
	 */
	private const ALLOWED_LIFECYCLE_STAGES = array(
		'lead'             => true,
		'book_appointment' => true,
		'qualified_lead'   => true,
		'client_won'       => true,
	);

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->namespace = 'clicutcl/v2';
		$this->rest_base = 'events';
	}

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register_routes() {
		if ( Tracking_Settings::browser_event_collection_enabled() ) {
			register_rest_route(
				$this->namespace,
				'/events/batch',
				array(
					array(
						'methods'             => WP_REST_Server::CREATABLE,
						'callback'            => array( $this, 'batch_events' ),
						'permission_callback' => array( $this, 'batch_events_permissions_check' ),
					),
				)
			);
		}

		register_rest_route(
			$this->namespace,
			'/attribution-token/sign',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_attribution_token' ),
					'permission_callback' => array( $this, 'attribution_token_sign_permissions_check' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/attribution-token/verify',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'verify_attribution_token' ),
					'permission_callback' => array( $this, 'attribution_token_verify_permissions_check' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/cookie-refresh',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'refresh_attribution_cookie' ),
					'permission_callback' => array( $this, 'cookie_refresh_permissions_check' ),
				),
			)
		);

		if ( Tracking_Settings::feature_enabled( 'external_webhooks' ) ) {
			register_rest_route(
				$this->namespace,
				'/webhooks/(?P<provider>[a-z0-9_-]+)',
				array(
					array(
						'methods'             => WP_REST_Server::CREATABLE,
						'callback'            => array( $this, 'ingest_webhook' ),
						'permission_callback' => array( $this, 'webhook_permissions_check' ),
					),
				)
			);
		}

		register_rest_route(
			$this->namespace,
			'/lifecycle/update',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'lifecycle_update' ),
					'permission_callback' => array( $this, 'lifecycle_permissions_check' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/diagnostics/delivery',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'diagnostics_delivery' ),
					'permission_callback' => array( $this, 'diagnostics_permissions_check' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/whatsapp-ref',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_whatsapp_ref' ),
					'permission_callback' => array( $this, 'whatsapp_ref_create_permissions_check' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/whatsapp-ref/(?P<code>[A-Za-z0-9-]{1,16})',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'lookup_whatsapp_ref' ),
					'permission_callback' => array( $this, 'diagnostics_permissions_check' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/diagnostics/dedup',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'diagnostics_dedup' ),
					'permission_callback' => array( $this, 'diagnostics_permissions_check' ),
				),
			)
		);
	}

	/**
	 * Batch events permission check.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function batch_events_permissions_check( WP_REST_Request $request ) {
		if ( ! Tracking_Settings::browser_event_collection_enabled() ) {
			$this->record_gate_debug( 'rejected', 'event_v2_disabled', array() );
			return new WP_Error( 'event_v2_disabled', 'Event v2 intake is disabled', array( 'status' => 403 ) );
		}

		$body_size = strlen( (string) $request->get_body() );
		if ( $body_size > self::MAX_BODY_BYTES ) {
			$this->record_gate_debug(
				'rejected',
				'payload_too_large',
				array(
					'body_bytes' => $body_size,
				)
			);
			return new WP_Error( 'payload_too_large', 'Payload too large', array( 'status' => 413 ) );
		}

		$rate = $this->check_rate_limit( 'events_batch' );
		if ( is_wp_error( $rate ) ) {
			$this->record_gate_debug( 'rejected', $rate->get_error_code(), array() );
			$this->record_gate_rejection( $rate );
			return $rate;
		}

		// Allow logged-in admin/debug flows only for administrators.
		if ( $this->verify_rest_nonce( $request ) && current_user_can( 'manage_options' ) ) {
			return true;
		}

		$body  = $request->get_json_params();
		$token = $request->get_header( 'x-clicutcl-token' );
		if ( ! $token && is_array( $body ) && ! empty( $body['token'] ) ) {
			$token = sanitize_text_field( (string) $body['token'] );
		}

		$verified = Auth::verify_client_token( (string) $token );
		if ( is_wp_error( $verified ) ) {
			$this->record_gate_debug( 'rejected', $verified->get_error_code(), array() );
			$this->record_gate_rejection( $verified );
			return $verified;
		}

		$nonce_limit = $this->check_token_nonce_limit( $verified, 120, $request, 'events_batch' );
		if ( is_wp_error( $nonce_limit ) ) {
			$this->record_gate_debug( 'rejected', $nonce_limit->get_error_code(), array() );
			$this->record_gate_rejection( $nonce_limit );
			return $nonce_limit;
		}

		$this->record_gate_debug( 'accepted', 'ok', array() );
		return true;
	}

	/**
	 * Receive and dispatch canonical batch events.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array
	 */
	public function batch_events( WP_REST_Request $request ) {
		$payload = $request->get_json_params();
		$payload = is_array( $payload ) ? $payload : array();

		$events = array();
		if ( isset( $payload['events'] ) && is_array( $payload['events'] ) ) {
			$events = array_slice( $payload['events'], 0, self::MAX_BATCH_EVENTS );
		} else {
			$events = array( $payload );
		}

		$accepted   = 0;
		$duplicates = 0;
		$skipped    = 0;
		$errors     = array();

		foreach ( $events as $index => $raw_event ) {
			$result = $this->process_single_event( $raw_event, $index );
			switch ( $result['status'] ) {
				case 'accepted':
					++$accepted;
					break;
				case 'duplicate':
					++$duplicates;
					break;
				case 'skipped':
					++$skipped;
					break;
				case 'error':
					$errors[] = $result['error'];
					break;
			}
		}

		return array(
			'success'    => empty( $errors ),
			'accepted'   => $accepted,
			'duplicates' => $duplicates,
			'skipped'    => $skipped,
			'errors'     => $errors,
		);
	}

	/**
	 * Validate, deduplicate, resolve identity, and dispatch a single event.
	 *
	 * @param mixed $raw_event Raw event data.
	 * @param int   $index     Event index in the batch.
	 * @return array{status: string, error?: array} Result with 'status' key (accepted|duplicate|skipped|error).
	 */
	private function process_single_event( $raw_event, int $index ): array {
		if ( ! is_array( $raw_event ) ) {
			$this->record_intake_debug(
				array(
					'event_name' => '',
					'event_id'   => '',
					'consent'    => array(),
				),
				'error',
				'invalid_event'
			);
			return array(
				'status' => 'error',
				'error'  => array(
					'index'  => $index,
					'code'   => 'invalid_event',
					'detail' => 'Event must be an object',
				),
			);
		}

		$canonical = EventV2::normalize( $raw_event );
		if ( ! EventV2::validate( $canonical ) ) {
			$this->record_intake_debug( $canonical, 'error', 'invalid_schema' );
			return array(
				'status' => 'error',
				'error'  => array(
					'index'  => $index,
					'code'   => 'invalid_schema',
					'detail' => 'Event does not satisfy canonical schema',
				),
			);
		}

		if ( ! EventV2::is_browser_event_allowed( (string) $canonical['event_name'] ) ) {
			$this->record_intake_debug( $canonical, 'error', 'event_not_allowed' );
			return array(
				'status' => 'error',
				'error'  => array(
					'index'  => $index,
					'code'   => 'event_not_allowed',
					'detail' => 'Event is not accepted from the browser route',
				),
			);
		}

		if ( Dedup_Store::is_duplicate( 'ingest', (string) $canonical['event_name'], (string) $canonical['event_id'] ) ) {
			$this->record_intake_debug( $canonical, 'duplicate', 'duplicate_ingest' );
			return array( 'status' => 'duplicate' );
		}

		// Consent on a client-posted event is attacker-controllable (the beacon supplies
		// it), so derive it from this request's server-side ct_consent cookie instead of
		// trusting the payload. Without this, a modified beacon could self-assert
		// marketing=true and bypass the server-side consent gate in Dispatcher.
		$server_consent       = \CLICUTCL\Server_Side\Consent::get_state();
		$canonical['consent'] = array(
			'marketing' => ! empty( $server_consent['marketing'] ),
			'analytics' => ! empty( $server_consent['analytics'] ),
		);

		$resolver              = new Identity_Resolver();
		$canonical['identity'] = $resolver->resolve(
			$raw_event['identity'] ?? array(),
			array(
				'marketing_allowed' => ! empty( $canonical['consent']['marketing'] ),
			)
		);

		$dispatch = Dispatcher::dispatch_from_v2( $canonical, 'browser' );
		if ( $dispatch->skipped ) {
			$this->record_intake_debug( $canonical, 'skipped', sanitize_key( (string) $dispatch->message ) );
			return array( 'status' => 'skipped' );
		}
		if ( ! $dispatch->success ) {
			$this->record_intake_debug( $canonical, 'error', 'dispatch_failed' );
			return array(
				'status' => 'error',
				'error'  => array(
					'index'  => $index,
					'code'   => 'dispatch_failed',
					'detail' => sanitize_text_field( (string) $dispatch->message ),
				),
			);
		}

		Dedup_Store::mark( 'ingest', (string) $canonical['event_name'], (string) $canonical['event_id'] );
		$this->record_intake_debug( $canonical, 'accepted', 'ok' );
		return array( 'status' => 'accepted' );
	}

	/**
	 * Attribution token signing permission check.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function attribution_token_sign_permissions_check( WP_REST_Request $request ) {
		$body_size = strlen( (string) $request->get_body() );
		if ( $body_size > self::MAX_BODY_BYTES ) {
			return new WP_Error( 'payload_too_large', 'Payload too large', array( 'status' => 413 ) );
		}

		$rate = $this->check_rate_limit( 'attribution_token_sign' );
		if ( is_wp_error( $rate ) ) {
			$this->record_gate_rejection( $rate );
			return $rate;
		}

		$token    = $this->extract_token_from_request( $request );
		$verified = Auth::verify_client_token( $token );
		if ( is_wp_error( $verified ) ) {
			$this->record_gate_rejection( $verified );
			return $verified;
		}

		// The sign endpoint is reachable by any visitor holding the
		// page-embedded client token, so enforce a per-(token nonce, IP,
		// session) replay limit (legit flows re-sign only when attribution
		// changes); 0 in settings means the built-in default, not "off".
		$nonce_limit = $this->check_token_nonce_limit( $verified, 30, $request, 'attribution_token_sign' );
		if ( is_wp_error( $nonce_limit ) ) {
			$this->record_gate_rejection( $nonce_limit );
			return $nonce_limit;
		}

		return true;
	}

	/**
	 * Attribution token verification permission check.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function attribution_token_verify_permissions_check( WP_REST_Request $request ) {
		$body_size = strlen( (string) $request->get_body() );
		if ( $body_size > self::MAX_BODY_BYTES ) {
			return new WP_Error( 'payload_too_large', 'Payload too large', array( 'status' => 413 ) );
		}

		$rate = $this->check_rate_limit( 'attribution_token_verify' );
		if ( is_wp_error( $rate ) ) {
			return $rate;
		}

		// Require the same page-embedded client token that the sign route enforces.
		// Verify is only meaningful on the install that signed the token (the HMAC key
		// derives from this site's salts), and that install's frontend always holds a
		// client token — so this closes the unauthenticated-flood gap without breaking
		// the same-site / cross-subdomain attribution handoff.
		$token    = $this->extract_token_from_request( $request );
		$verified = Auth::verify_client_token( $token );
		if ( is_wp_error( $verified ) ) {
			return $verified;
		}

		return true;
	}

	/**
	 * Create server-signed attribution token.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array|WP_Error
	 */
	public function create_attribution_token( WP_REST_Request $request ) {
		$payload = $request->get_json_params();
		$payload = is_array( $payload ) ? $payload : array();
		$data    = isset( $payload['data'] ) && is_array( $payload['data'] ) ? $payload['data'] : array();
		$data    = $this->sanitize_attribution_token_data( $data );

		if ( empty( $data ) ) {
			return new WP_Error( 'invalid_attribution_data', 'No allowed attribution fields to sign', array( 'status' => 400 ) );
		}

		$token = $this->mint_signed_attribution_token( $data );
		if ( '' === $token ) {
			return new WP_Error( 'token_generation_failed', 'Unable to sign attribution token', array( 'status' => 500 ) );
		}

		return array(
			'success' => true,
			'token'   => $token,
		);
	}

	/**
	 * Verify server-signed attribution token.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array|WP_Error
	 */
	public function verify_attribution_token( WP_REST_Request $request ) {
		$payload = $request->get_json_params();
		$payload = is_array( $payload ) ? $payload : array();
		$token   = isset( $payload['token'] ) ? sanitize_text_field( (string) $payload['token'] ) : '';
		if ( '' === $token ) {
			$token = sanitize_text_field( (string) $request->get_header( 'x-clicutcl-attribution-token' ) );
		}
		if ( '' === $token ) {
			return new WP_Error( 'invalid_token', 'Missing attribution token', array( 'status' => 400 ) );
		}

		$verified = $this->verify_signed_attribution_token( $token );
		if ( is_wp_error( $verified ) ) {
			return $verified;
		}

		return array(
			'success' => true,
			'data'    => isset( $verified['data'] ) ? $verified['data'] : array(),
		);
	}

	/**
	 * Attribution cookie re-issue permission check.
	 *
	 * Setting first, then the same transport gates as the sibling routes, then consent from this request's cookie
	 * (never from the body). No token-nonce replay limit: the route stores nothing, and a page-cached token shared by
	 * visitors behind one IP would starve legitimate calls.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function cookie_refresh_permissions_check( WP_REST_Request $request ) {
		$settings = new Attribution_Settings();
		if ( ! $settings->is_attribution_enabled() || ! $settings->is_cookie_reissue_enabled() ) {
			return new WP_Error( 'cookie_reissue_disabled', 'Attribution cookie re-issue is disabled', array( 'status' => 403 ) );
		}

		if ( strlen( (string) $request->get_body() ) > self::MAX_COOKIE_REFRESH_BODY_BYTES ) {
			return new WP_Error( 'payload_too_large', 'Payload too large', array( 'status' => 413 ) );
		}

		$rate = $this->check_rate_limit( 'cookie_reissue' );
		if ( is_wp_error( $rate ) ) {
			return $rate;
		}

		$verified = Auth::verify_client_token( $this->extract_token_from_request( $request ) );
		if ( is_wp_error( $verified ) ) {
			return $verified;
		}

		if ( Consent::is_required() && ! Consent::marketing_allowed() ) {
			return new WP_Error( 'consent_required', 'Marketing consent is required', array( 'status' => 403 ) );
		}

		return true;
	}

	/**
	 * Re-issue the visitor's own attribution cookie as an HTTP-set cookie (Safari ITP does not cap those).
	 *
	 * The only place `Set-Cookie` for the attribution cookie is emitted, and only on this REST POST. Body: `token`, `domain_applied`
	 * (the domain the script wrote the cookie with, `''` for host-only) and optionally `expires_in` (seconds left on a restored cookie).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array
	 */
	public function refresh_attribution_cookie( WP_REST_Request $request ): array {
		$payload = $request->get_json_params();
		$payload = is_array( $payload ) ? $payload : array();
		$result  = Attribution_Cookie_Reissue::issue(
			(string) $request->get_header( 'host' ),
			$payload['domain_applied'] ?? null,
			$payload['expires_in'] ?? null
		);
		if ( $result['issued'] ) {
			return array(
				'success'  => true,
				'reissued' => true,
			);
		}

		return array(
			'success'  => true,
			'reissued' => false,
			'reason'   => $result['reason'],
		);
	}

	/**
	 * WhatsApp reference registration permission check.
	 *
	 * Same gates as attribution-token/sign, plus the feature switch first and the server-side
	 * consent gate: consent is read from this request's cookie, never from the body.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function whatsapp_ref_create_permissions_check( WP_REST_Request $request ) {
		$settings = new Attribution_Settings();
		if ( ! $settings->is_whatsapp_enabled() || ! $settings->append_attribution_to_whatsapp() ) {
			return new WP_Error( 'whatsapp_ref_disabled', 'WhatsApp reference codes are disabled', array( 'status' => 403 ) );
		}

		$body_size = strlen( (string) $request->get_body() );
		if ( $body_size > self::MAX_WHATSAPP_REF_BODY_BYTES ) {
			return new WP_Error( 'payload_too_large', 'Payload too large', array( 'status' => 413 ) );
		}

		$rate = $this->check_rate_limit( 'whatsapp_ref' );
		if ( is_wp_error( $rate ) ) {
			$this->record_gate_rejection( $rate );
			return $rate;
		}

		$verified = Auth::verify_client_token( $this->extract_token_from_request( $request ) );
		if ( is_wp_error( $verified ) ) {
			$this->record_gate_rejection( $verified );
			return $verified;
		}

		if ( Consent::is_required() && ! Consent::marketing_allowed() ) {
			return new WP_Error( 'consent_required', 'Marketing consent is required', array( 'status' => 403 ) );
		}

		$nonce_limit = $this->check_token_nonce_limit( $verified, 30, $request, 'whatsapp_ref' );
		if ( is_wp_error( $nonce_limit ) ) {
			$this->record_gate_rejection( $nonce_limit );
			return $nonce_limit;
		}

		return true;
	}

	/**
	 * Store a client-generated WhatsApp reference code with the visitor's attribution snapshot.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array|WP_Error
	 */
	public function create_whatsapp_ref( WP_REST_Request $request ) {
		$payload = $request->get_json_params();
		$payload = is_array( $payload ) ? $payload : array();

		$code = isset( $payload['code'] ) && is_string( $payload['code'] ) ? $payload['code'] : '';
		if ( ! Whatsapp_Ref_Store::is_canonical_code( $code ) ) {
			return new WP_Error( 'invalid_code', 'Invalid reference code', array( 'status' => 400 ) );
		}

		$data = isset( $payload['data'] ) && is_array( $payload['data'] ) ? $this->sanitize_attribution_token_data( $payload['data'] ) : array();
		if ( empty( $data ) ) {
			return new WP_Error( 'invalid_attribution_data', 'No allowed attribution fields to store', array( 'status' => 400 ) );
		}

		$selected   = isset( $payload['selected_click_id_key'] ) && is_string( $payload['selected_click_id_key'] ) ? sanitize_key( $payload['selected_click_id_key'] ) : '';
		$visitor_id = isset( $payload['visitor_id'] ) && is_string( $payload['visitor_id'] ) ? $payload['visitor_id'] : '';
		$row        = Whatsapp_Ref_Store::build_row(
			$code,
			$data,
			$selected,
			$visitor_id,
			function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1,
			Whatsapp_Ref_Store::retention_days(),
			time()
		);
		if ( null === $row ) {
			return new WP_Error( 'invalid_code', 'Invalid reference code', array( 'status' => 400 ) );
		}

		switch ( Whatsapp_Ref_Store::create( $row, Whatsapp_Ref_Store::hash_client_ip( $this->get_client_ip() ) ) ) {
			case 'created':
				return array(
					'success'    => true,
					'code'       => 'CT-' . $code,
					'expires_at' => $row['expires_at'],
				);
			case 'collision':
				return new WP_Error( 'whatsapp_ref_collision', 'Reference code already exists', array( 'status' => 409 ) );
			case 'ip_limit':
				return new WP_Error( 'whatsapp_ref_ip_limit', 'Too many reference codes from this address', array( 'status' => 429 ) );
			case 'visitor_limit':
				return new WP_Error( 'whatsapp_ref_visitor_limit', 'Too many reference codes for this visitor', array( 'status' => 429 ) );
			case 'capacity':
				return new WP_Error( 'whatsapp_ref_capacity', 'Reference storage is full', array( 'status' => 503 ) );
			default:
				return new WP_Error( 'whatsapp_ref_unavailable', 'Reference storage is not available', array( 'status' => 503 ) );
		}
	}

	/**
	 * Resolve a reference code to its attribution snapshot (administrators only).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array|WP_Error
	 */
	public function lookup_whatsapp_ref( WP_REST_Request $request ) {
		$row = Whatsapp_Ref_Store::find(
			(string) $request->get_param( 'code' ),
			function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1,
			time()
		);
		if ( null === $row ) {
			return new WP_Error( 'whatsapp_ref_not_found', 'Reference code not found or expired', array( 'status' => 404 ) );
		}

		return array(
			'success' => true,
			'data'    => $row,
		);
	}

	/**
	 * Webhook permission check.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function webhook_permissions_check( WP_REST_Request $request ) {
		// Guard: reject oversized payloads before any processing.
		$body_size = strlen( (string) $request->get_body() );
		if ( $body_size > self::MAX_BODY_BYTES ) {
			return new WP_Error(
				'payload_too_large',
				__( 'Payload too large.', 'click-trail-handler' ),
				array( 'status' => 413 )
			);
		}

		if ( ! Tracking_Settings::feature_enabled( 'external_webhooks' ) ) {
			return new WP_Error( 'external_webhooks_disabled', 'External webhooks are disabled', array( 'status' => 403 ) );
		}

		$provider = sanitize_key( (string) $request['provider'] );
		if ( ! Tracking_Settings::is_provider_enabled( $provider ) ) {
			return new WP_Error( 'provider_disabled', 'Provider is disabled', array( 'status' => 403 ) );
		}

		$secret = Tracking_Settings::get_provider_secret( $provider );
		$valid  = Webhook_Auth::verify_request( $request, $secret, $provider );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}

		return true;
	}

	/**
	 * Ingest external provider webhook.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array|WP_Error
	 */
	public function ingest_webhook( WP_REST_Request $request ) {
		$provider = sanitize_key( (string) $request['provider'] );
		$adapter  = $this->provider_adapter( $provider );
		if ( ! $adapter ) {
			return new WP_Error( 'provider_not_supported', 'Provider not supported', array( 'status' => 400 ) );
		}

		$payload  = $request->get_json_params();
		$payload  = is_array( $payload ) ? $payload : array();
		$payloads = 'hubspot' === $provider && array_is_list( $payload )
			? array_slice( $payload, 0, self::MAX_BATCH_EVENTS )
			: array( $payload );
		$results  = array();
		if ( empty( $payloads ) ) {
			return new WP_Error( 'invalid_provider_payload', 'Provider payload is empty', array( 'status' => 400 ) );
		}

		foreach ( $payloads as $provider_payload ) {
			$result = $this->ingest_webhook_payload( $provider, $adapter, is_array( $provider_payload ) ? $provider_payload : array() );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			$results[] = $result;
		}

		if ( 1 === count( $results ) ) {
			return $results[0];
		}

		return array(
			'success' => ! array_filter( $results, static fn( $result ) => empty( $result['success'] ) ),
			'events'  => $results,
		);
	}

	/**
	 * Validate and dispatch one provider webhook payload.
	 *
	 * @param string                          $provider Provider key.
	 * @param WebhookProviderAdapterInterface $adapter Provider adapter.
	 * @param array                           $payload Provider payload.
	 * @return array|WP_Error
	 */
	private function ingest_webhook_payload( string $provider, WebhookProviderAdapterInterface $adapter, array $payload ) {
		// Valid provider events that are not conversions (e.g. a Calendly cancellation or a HubSpot
		// contact deletion) are acknowledged with 2xx so the provider does not retry or disable the subscription.
		if ( method_exists( $adapter, 'is_ignored_event' ) && $adapter->is_ignored_event( $payload ) ) {
			return array(
				'success' => true,
				'ignored' => true,
			);
		}

		if ( ! $adapter->supports( $payload ) ) {
			return new WP_Error( 'invalid_provider_payload', 'Payload not supported by provider adapter', array( 'status' => 400 ) );
		}

		$canonical = $adapter->map_to_canonical( $payload );
		if ( ! EventV2::validate( $canonical ) ) {
			return new WP_Error( 'invalid_schema', 'Mapped payload is invalid', array( 'status' => 400 ) );
		}

		if ( Dedup_Store::is_duplicate( 'webhook_' . $provider, (string) $canonical['event_name'], (string) $canonical['event_id'] ) ) {
			return array(
				'success'    => true,
				'duplicate'  => true,
				'event_id'   => $canonical['event_id'],
				'event_name' => $canonical['event_name'],
			);
		}

		$dispatch = Dispatcher::dispatch_from_v2( $canonical, 'webhook', $provider );
		if ( ! $dispatch->success && ! $dispatch->skipped ) {
			// Persisted for retry: acknowledge, so the provider does not resend an event the queue
			// already holds. Only an event that was neither delivered nor queued is a 500.
			if ( empty( $dispatch->meta['queued'] ) ) {
				return new WP_Error( 'dispatch_failed', sanitize_text_field( (string) $dispatch->message ), array( 'status' => 500 ) );
			}

			return array(
				'success'    => true,
				'queued'     => true,
				'skipped'    => false,
				'detail'     => sanitize_key( (string) $dispatch->message ),
				'duplicate'  => false,
				'event_id'   => $canonical['event_id'],
				'event_name' => $canonical['event_name'],
			);
		}

		if ( $dispatch->success ) {
			Dedup_Store::mark( 'webhook_' . $provider, (string) $canonical['event_name'], (string) $canonical['event_id'] );
		}

		return array(
			'success'    => (bool) $dispatch->success && ! $dispatch->skipped,
			'skipped'    => (bool) $dispatch->skipped,
			'detail'     => sanitize_key( (string) $dispatch->message ),
			'duplicate'  => false,
			'event_id'   => $canonical['event_id'],
			'event_name' => $canonical['event_name'],
		);
	}

	/**
	 * Lifecycle update permissions.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function lifecycle_permissions_check( WP_REST_Request $request ) {
		// Guard: reject oversized payloads before any processing.
		$body_size = strlen( (string) $request->get_body() );
		if ( $body_size > self::MAX_BODY_BYTES ) {
			return new WP_Error(
				'payload_too_large',
				__( 'Payload too large.', 'click-trail-handler' ),
				array( 'status' => 413 )
			);
		}

		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}

		// Token callers are counted before the token is compared, so guessing the token is rate limited too.
		$rate = $this->check_rate_limit( 'lifecycle' );
		if ( is_wp_error( $rate ) ) {
			$this->record_gate_rejection( $rate );
			return $rate;
		}

		if ( ! Tracking_Settings::feature_enabled( 'lifecycle_ingestion' ) || ! Tracking_Settings::lifecycle_endpoint_enabled() ) {
			return new WP_Error( 'lifecycle_disabled', 'Lifecycle ingestion is disabled', array( 'status' => 403 ) );
		}

		$token = $request->get_header( 'x-clicutcl-crm-token' );
		if ( ! $token ) {
			$body  = $request->get_json_params();
			$token = is_array( $body ) && ! empty( $body['token'] ) ? sanitize_text_field( (string) $body['token'] ) : '';
		}

		$expected = Tracking_Settings::get_lifecycle_token();
		if ( '' === $expected || ! hash_equals( $expected, (string) $token ) ) {
			return new WP_Error( 'crm_unauthorized', 'Invalid lifecycle token', array( 'status' => 401 ) );
		}

		return true;
	}

	/**
	 * Ingest lifecycle stage updates (qualified lead/client won/etc).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array|WP_Error
	 */
	public function lifecycle_update( WP_REST_Request $request ) {
		$payload = $request->get_json_params();
		$payload = is_array( $payload ) ? $payload : array();

		$stage = isset( $payload['stage'] ) ? sanitize_key( (string) $payload['stage'] ) : '';
		if ( ! isset( self::ALLOWED_LIFECYCLE_STAGES[ $stage ] ) ) {
			return new WP_Error( 'invalid_stage', 'Invalid lifecycle stage', array( 'status' => 400 ) );
		}

		$lead_id  = isset( $payload['lead_id'] ) ? sanitize_text_field( (string) $payload['lead_id'] ) : '';
		$provider = sanitize_text_field( (string) ( $payload['provider'] ?? 'crm' ) );
		$event_id = isset( $payload['event_id'] ) ? sanitize_text_field( (string) $payload['event_id'] ) : '';
		if ( '' === $event_id ) {
			$event_id = self::derive_lifecycle_event_id( $stage, $lead_id, $provider );
		}

		$canonical = Event_Translator_V1_To_V2::translate(
			array(
				'event_name'   => $stage,
				'event_id'     => $event_id,
				'source'       => 'crm',
				'lead_context' => array(
					'lead_id'       => $lead_id,
					'provider'      => $provider,
					'submit_status' => 'success',
				),
				'meta'         => array(
					'lifecycle' => true,
				),
			)
		);

		$dispatch = Dispatcher::dispatch_from_v2( $canonical, 'lifecycle' );
		if ( ! $dispatch->success && ! $dispatch->skipped ) {
			// Queued for retry is accepted; only neither delivered nor queued is a 500.
			if ( empty( $dispatch->meta['queued'] ) ) {
				return new WP_Error( 'dispatch_failed', sanitize_text_field( (string) $dispatch->message ), array( 'status' => 500 ) );
			}

			return array(
				'success'    => true,
				'queued'     => true,
				'skipped'    => false,
				'detail'     => sanitize_key( (string) $dispatch->message ),
				'event_id'   => $canonical['event_id'],
				'event_name' => $canonical['event_name'],
			);
		}

		return array(
			'success'    => (bool) $dispatch->success && ! $dispatch->skipped,
			'skipped'    => (bool) $dispatch->skipped,
			'detail'     => sanitize_key( (string) $dispatch->message ),
			'event_id'   => $canonical['event_id'],
			'event_name' => $canonical['event_name'],
		);
	}

	/**
	 * Event ID for a lifecycle update sent without `event_id`.
	 *
	 * Built only from the sanitized values the route forwards, so equivalent updates
	 * share an ID whatever the key order or extra keys, and the body `token` (a secret)
	 * never reaches the hash, the queue or `wp_clicutcl_touch_events.event_id`.
	 *
	 * @param string $stage    Sanitized stage.
	 * @param string $lead_id  Sanitized lead ID.
	 * @param string $provider Sanitized provider.
	 * @return string
	 */
	private static function derive_lifecycle_event_id( string $stage, string $lead_id, string $provider ): string {
		return 'lifecycle_' . md5( (string) wp_json_encode( array( $stage, $lead_id, $provider ) ) );
	}

	/**
	 * Diagnostics permissions.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool
	 */
	public function diagnostics_permissions_check( WP_REST_Request $request ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		return current_user_can( 'manage_options' );
	}

	/**
	 * Delivery diagnostics.
	 *
	 * @return array
	 */
	public function diagnostics_delivery(): array {
		$data                 = Dispatcher::get_delivery_diagnostics();
		$data['event_intake'] = self::get_debug_event_buffer();

		return array(
			'success' => true,
			'data'    => $data,
		);
	}

	/**
	 * Dedup diagnostics.
	 *
	 * @return array
	 */
	public function diagnostics_dedup(): array {
		return array(
			'success' => true,
			'data'    => Dedup_Store::get_stats(),
		);
	}

	/**
	 * Resolve provider adapter.
	 *
	 * @param string $provider Provider key.
	 * @return \CLICUTCL\Tracking\WebhookProviderAdapterInterface|null
	 */
	private function provider_adapter( string $provider ) {
		switch ( sanitize_key( $provider ) ) {
			case 'calendly':
				return new CalendlyWebhookAdapter();
			case 'hubspot':
				return new HubSpotWebhookAdapter();
			case 'typeform':
				return new TypeformWebhookAdapter();
			default:
				return null;
		}
	}
}
