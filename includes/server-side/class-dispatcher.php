<?php
/**
 * Server-side Dispatcher
 *
 * @package ClickTrail
 */

namespace CLICUTCL\Server_Side;

use CLICUTCL\Support\Feature_Registry;
use CLICUTCL\Tracking\Bot_Request;
use CLICUTCL\Tracking\Claim_Lock;
use CLICUTCL\Tracking\Dedup_Store;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/../tracking/class-bot-request.php';

/**
 * Class Dispatcher
 */
class Dispatcher {
	/**
	 * Transient key for dispatch ring buffer.
	 */
	private const DISPATCH_BUFFER_TRANSIENT = 'clicutcl_dispatch_buffer';

	/**
	 * Transient key for last error.
	 */
	private const LAST_ERROR_TRANSIENT = 'clicutcl_last_error';

	/**
	 * Transient key for aggregated failure telemetry.
	 */
	private const FAILURE_TELEMETRY_TRANSIENT = 'clicutcl_failure_telemetry';

	/**
	 * Transient key for telemetry write throttling.
	 */
	private const FAILURE_TELEMETRY_FLUSH_LOCK = 'clicutcl_failure_flush_lock';

	/**
	 * Transient key prefix for per-destination circuit breaker state.
	 */
	private const BREAKER_TRANSIENT_PREFIX = 'clicutcl_delivery_breaker_';

	/**
	 * Claim key prefix for the single half-open probe. Matches the `clicutcl_%_lock_%`
	 * pattern Claim_Lock::purge_stale() sweeps, so a probe that died unreleased is cleaned up.
	 */
	private const BREAKER_PROBE_PREFIX = 'clicutcl_breaker_probe_lock_';

	/**
	 * Registered adapter keys mapped to their class names.
	 * Used for allowlist validation and as the single source of truth for
	 * which adapters exist — avoids duplicating this list across Admin and Dispatcher.
	 *
	 * @var array<string,true>
	 */
	public const ALLOWED_ADAPTERS = array(
		'generic'           => true,
		'sgtm'              => true,
		'meta_capi'         => true,
		'google_ads'        => true,
		'linkedin_capi'     => true,
		'pinterest_capi'    => true,
		'tiktok_events_api' => true,
	);

	/**
	 * Return adapter allowlist from the shared feature registry.
	 *
	 * @return array<string,true>
	 */
	public static function allowed_adapters(): array {
		$allowed = Feature_Registry::allowed_adapter_keys();
		if ( ! empty( $allowed ) ) {
			return $allowed;
		}

		return self::ALLOWED_ADAPTERS;
	}

	/**
	 * In-request failure counters waiting for flush.
	 *
	 * @var array<string,int>
	 */
	private static $failure_deltas = array();

	/**
	 * Whether shutdown flush hook is registered.
	 *
	 * @var bool
	 */
	private static $failure_flush_registered = false;

	/**
	 * Dispatch WA click event.
	 *
	 * @param array $payload Payload.
	 * @return Adapter_Result
	 */
	public static function dispatch_wa_click( $payload ) {
		$event = Event::from_wa_click( $payload );
		return self::dispatch( $event );
	}

	/**
	 * Dispatch form submission event.
	 *
	 * @param string $platform Platform name.
	 * @param mixed  $form_id Form ID.
	 * @param array  $attribution Attribution payload.
	 * @param array  $context Optional context.
	 * @return Adapter_Result
	 */
	public static function dispatch_form_submission( $platform, $form_id, $attribution, $context = array() ) {
		$event = Event::from_form_submission( $platform, $form_id, $attribution, $context );
		return self::dispatch( $event );
	}

	/**
	 * Dispatch purchase event.
	 *
	 * @param array $payload Purchase payload.
	 * @return Adapter_Result
	 */
	public static function dispatch_purchase( $payload ) {
		return self::dispatch_commerce_event( $payload );
	}

	/**
	 * Dispatch a commerce event payload through the purchase/event builder.
	 *
	 * @param array     $payload           Commerce payload.
	 * @param bool|null $consent_authority Explicit marketing-consent decision from a
	 *                                     trusted caller (e.g. the order's checkout
	 *                                     snapshot outside the buyer's request). Null
	 *                                     keeps the default consent precedence.
	 * @return Adapter_Result
	 */
	public static function dispatch_commerce_event( $payload, ?bool $consent_authority = null ) {
		$event = Event::from_purchase( $payload );
		if ( null !== $consent_authority ) {
			$event->set_consent_authority( $consent_authority );
		}
		return self::dispatch( $event );
	}

	/**
	 * Dispatch event through adapter.
	 *
	 * @param Event  $event       Event.
	 * @param string $intake      Route that received the event, recorded on the touch row
	 *                            (`server` for events ClickTrail's own hooks built).
	 * @param string $integration Integration key when the caller knows it.
	 * @return Adapter_Result
	 */
	public static function dispatch( Event $event, string $intake = 'server', string $integration = '' ) {
		// Structured touch-events write: fires for every event source (browser,
		// WooCommerce, forms, webhooks, lifecycle) regardless of whether
		// server-side delivery is configured -- most free users never
		// configure an adapter, and the roadmap is explicit this must collect
		// silently on every touch event and conversion. Placed ahead of the
		// is_enabled()/endpoint gates below on purpose. The one request signal comes from
		// Bot_Request's built-in list (no filter), and only for intakes whose request is the
		// converting party's own; a webhook or lifecycle request comes from another server.
		\CLICUTCL\Database\Touch_Events_Store::record(
			$event->to_array(),
			self::consent_allows( $event ),
			function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1,
			$intake,
			$integration,
			in_array( $intake, array( 'browser', 'server' ), true )
				? array( 'listed_automation_ua' => '' !== Bot_Request::matched_default_token() )
				: array()
		);

		if ( ! self::is_enabled() ) {
			return Adapter_Result::skipped( 'disabled' );
		}

		if ( ! self::environment_allows_dispatch() ) {
			return Adapter_Result::skipped( 'non_production_environment' );
		}

		$endpoint = self::get_endpoint();
		if ( ! $endpoint ) {
			self::record_last_error( 'missing_endpoint', 'missing_endpoint' );
			self::record_failure( 'missing_endpoint' );
			return Adapter_Result::skipped( 'missing_endpoint' );
		}

		if ( ! self::consent_allows( $event ) ) {
			return Adapter_Result::skipped( 'consent_denied' );
		}

		$adapter = self::get_adapter();
		if ( ! $adapter ) {
			self::record_last_error( 'missing_adapter', 'missing_adapter' );
			self::record_failure( 'missing_adapter' );
			return Adapter_Result::error( 0, 'missing_adapter' );
		}

		$event_payload   = $event->to_array();
		$event_name      = isset( $event_payload['event_name'] ) ? sanitize_key( (string) $event_payload['event_name'] ) : '';
		$event_id        = isset( $event_payload['event_id'] ) ? sanitize_text_field( (string) $event_payload['event_id'] ) : '';
		$destination_key = method_exists( $adapter, 'get_name' ) ? sanitize_key( (string) $adapter->get_name() ) : 'adapter';
		if ( $event_name && $event_id && Dedup_Store::is_duplicate( $destination_key, $event_name, $event_id ) ) {
			return Adapter_Result::skipped( 'duplicate_event' );
		}

		// Circuit breaker: while a destination is failing, skip the blocking live send and queue
		// the event directly. After the cool-down exactly one request (an atomic claim) probes.
		$breaker_key = self::BREAKER_TRANSIENT_PREFIX . md5( $destination_key . '|' . $endpoint );
		$probe_key   = self::BREAKER_PROBE_PREFIX . md5( $destination_key . '|' . $endpoint );
		$breaker     = self::breaker_state( $breaker_key );
		$probe       = '';
		if ( $breaker['open_until'] > 0 ) {
			if ( $breaker['open_until'] <= time() ) {
				$probe = Claim_Lock::acquire( $probe_key, self::get_timeout() + 10 );
			}
			if ( '' === $probe ) {
				$result       = Adapter_Result::error( 0, 'circuit_open' );
				$result->meta = array(
					'queued' => (bool) Queue::enqueue( $event, $adapter->get_name(), $endpoint, 'circuit_open' ),
				);
				self::record_last_error( 'circuit_open', 'circuit_open' );
				self::record_failure( 'circuit_open' );
				return $result;
			}
		}

		try {
			$result = $adapter->send( $event );
			self::breaker_record( $breaker_key, $result );
		} finally {
			if ( '' !== $probe ) {
				Claim_Lock::release( $probe_key, $probe );
			}
		}
		self::log_dispatch( $event, $adapter, $result );
		if ( ! $result->success && ! $result->skipped ) {
			self::record_last_error( 'adapter_error', $result->message );
			self::record_failure( 'adapter_error' );
			$result->meta = is_array( $result->meta ) ? $result->meta : array();
			if ( $result->retryable ) {
				$queued                 = Queue::enqueue( $event, $adapter->get_name(), self::get_endpoint(), $result->message );
				$result->meta['queued'] = (bool) $queued;
			} else {
				// Terminal client error (4xx other than 408/425/429): retrying the
				// same payload cannot succeed, so do not enqueue.
				self::record_failure( 'adapter_rejected' );
				$result->meta['queued'] = false;
			}
		}
		if ( $result->success && ! $result->skipped && $event_name && $event_id ) {
			Dedup_Store::mark( $destination_key, $event_name, $event_id );
		}

		return $result;
	}

	/**
	 * Consecutive retryable failures (within the window) that open the breaker; 0 disables it.
	 *
	 * @return int
	 */
	private static function breaker_threshold(): int {
		return max( 0, (int) apply_filters( 'clicutcl_delivery_breaker_threshold', 5 ) );
	}

	/**
	 * Read circuit breaker state for one destination.
	 *
	 * Timestamps live inside the value, so an evicted or TTL-less transient only ever
	 * closes the breaker early; it never keeps it open.
	 *
	 * @param string $key Transient key.
	 * @return array{count:int,first_at:int,open_until:int}
	 */
	private static function breaker_state( string $key ): array {
		$state = self::breaker_threshold() > 0 ? get_transient( $key ) : false;
		$state = is_array( $state ) ? $state : array();

		return array(
			'count'      => absint( $state['count'] ?? 0 ),
			'first_at'   => absint( $state['first_at'] ?? 0 ),
			'open_until' => absint( $state['open_until'] ?? 0 ),
		);
	}

	/**
	 * Update circuit breaker state from a live send result.
	 *
	 * Only retryable transport/server failures count. A delivery or a terminal rejection
	 * proves the collector answered, so it closes the breaker; skipped results change nothing.
	 *
	 * ponytail: get-then-set transient, so a burst of parallel failing requests can exceed the
	 * threshold by the concurrency level before the breaker opens. Use an atomic counter
	 * (wp_cache_incr) if that ever matters.
	 *
	 * @param string         $key    Transient key.
	 * @param Adapter_Result $result Send result.
	 * @return void
	 */
	private static function breaker_record( string $key, Adapter_Result $result ): void {
		$threshold = self::breaker_threshold();
		if ( $threshold < 1 || $result->skipped ) {
			return;
		}

		// Re-read after the send: another request may have opened the breaker meanwhile.
		$state = self::breaker_state( $key );

		if ( $result->success || ! $result->retryable ) {
			if ( $state['count'] > 0 || $state['open_until'] > 0 ) {
				delete_transient( $key );
			}
			return;
		}

		$now      = time();
		$window   = max( 1, (int) apply_filters( 'clicutcl_delivery_breaker_window', MINUTE_IN_SECONDS ) );
		$cooldown = max( 1, (int) apply_filters( 'clicutcl_delivery_breaker_cooldown', MINUTE_IN_SECONDS ) );

		if ( $state['open_until'] > 0 ) {
			// Failed half-open probe (or opened by a parallel request): stay open another cool-down.
			$state['open_until'] = $now + $cooldown;
		} else {
			if ( ! $state['first_at'] || ( $now - $state['first_at'] ) > $window ) {
				$state['count']    = 0;
				$state['first_at'] = $now;
			}
			++$state['count'];
			if ( $state['count'] >= $threshold ) {
				$state['open_until'] = $now + $cooldown;
				self::record_failure( 'circuit_opened' );
			}
		}

		set_transient( $key, $state, max( HOUR_IN_SECONDS, $window + $cooldown ) );
	}

	/**
	 * Apply the same environment policy to initial and queued delivery.
	 *
	 * @return bool
	 */
	public static function environment_allows_dispatch(): bool {
		$env = wp_get_environment_type();
		return ! in_array( $env, array( 'local', 'development' ), true )
			|| (bool) apply_filters( 'clicutcl_dispatch_in_environment', false, $env );
	}

	/**
	 * Dispatch canonical event v2 payload through the existing adapter pipeline.
	 *
	 * @param array  $event_v2    Canonical event v2 payload.
	 * @param string $intake      Route that received it: `browser`, `webhook` or `lifecycle`.
	 *                            Unknown callers default to `unknown`, which the Conversions
	 *                            screen does not list.
	 * @param string $integration Integration key (e.g. the webhook provider).
	 * @return Adapter_Result
	 */
	public static function dispatch_from_v2( array $event_v2, string $intake = 'unknown', string $integration = '' ) {
		$event_name = isset( $event_v2['event_name'] ) ? sanitize_key( (string) $event_v2['event_name'] ) : '';
		$event_id   = isset( $event_v2['event_id'] ) ? sanitize_text_field( (string) $event_v2['event_id'] ) : '';
		if ( ! $event_name || ! $event_id ) {
			return Adapter_Result::error( 0, 'invalid_v2_event' );
		}

		$legacy = array(
			'event_name'      => $event_name,
			'event_id'        => $event_id,
			'timestamp'       => isset( $event_v2['event_time'] ) ? absint( $event_v2['event_time'] ) : time(),
			'source'          => isset( $event_v2['source_channel'] ) ? sanitize_text_field( (string) $event_v2['source_channel'] ) : 'web',
			'page'            => isset( $event_v2['page_context'] ) && is_array( $event_v2['page_context'] ) ? $event_v2['page_context'] : array(),
			'attribution'     => isset( $event_v2['attribution'] ) && is_array( $event_v2['attribution'] ) ? $event_v2['attribution'] : array(),
			'consent'         => isset( $event_v2['consent'] ) && is_array( $event_v2['consent'] ) ? $event_v2['consent'] : array(),
			'marketing_trail' => isset( $event_v2['marketing_trail'] ) && is_array( $event_v2['marketing_trail'] ) ? $event_v2['marketing_trail'] : array(),
			'meta'            => isset( $event_v2['meta'] ) && is_array( $event_v2['meta'] ) ? $event_v2['meta'] : array(),
		);

		if ( isset( $event_v2['lead_context'] ) && is_array( $event_v2['lead_context'] ) ) {
			$legacy['form'] = $event_v2['lead_context'];
		}
		if ( isset( $event_v2['commerce_context'] ) && is_array( $event_v2['commerce_context'] ) ) {
			$legacy['commerce'] = $event_v2['commerce_context'];
		}
		if ( isset( $event_v2['identity'] ) && is_array( $event_v2['identity'] ) ) {
			$legacy['identity'] = $event_v2['identity'];
		}
		if ( isset( $event_v2['delivery_context'] ) && is_array( $event_v2['delivery_context'] ) ) {
			$legacy['meta']['delivery_context'] = $event_v2['delivery_context'];
		}
		if ( isset( $event_v2['session_id'] ) ) {
			$legacy['meta']['session_id'] = sanitize_text_field( (string) $event_v2['session_id'] );
		}
		if ( isset( $event_v2['funnel_stage'] ) ) {
			$legacy['meta']['funnel_stage'] = sanitize_key( (string) $event_v2['funnel_stage'] );
		}

		$event = new Event( $legacy );
		return self::dispatch( $event, $intake, $integration );
	}

	/**
	 * Transient key for health-check result cache.
	 */
	private const HEALTH_CHECK_TRANSIENT = 'clicutcl_health_check_result';

	/**
	 * How long (seconds) to cache a successful health-check result.
	 * Prevents hammering the remote endpoint on repeated admin AJAX clicks.
	 */
	private const HEALTH_CHECK_TTL = 30;

	/**
	 * Health check for current adapter.
	 *
	 * Results are cached for HEALTH_CHECK_TTL seconds to avoid repeated
	 * remote requests on rapid admin AJAX calls.
	 *
	 * @param bool $force_refresh Skip the cache and re-check immediately.
	 * @return Adapter_Result
	 */
	public static function health_check( $force_refresh = false ) {
		if ( ! self::is_enabled() ) {
			return Adapter_Result::skipped( 'disabled' );
		}

		$endpoint = self::get_endpoint();
		if ( ! $endpoint ) {
			return Adapter_Result::error( 0, 'missing_endpoint' );
		}

		$adapter = self::get_adapter();
		if ( ! $adapter ) {
			return Adapter_Result::error( 0, 'missing_adapter' );
		}

		$cache_key = self::HEALTH_CHECK_TRANSIENT . '_' . md5( $endpoint );
		$cached    = get_transient( $cache_key );

		if ( false !== $cached && ! $force_refresh && $cached instanceof Adapter_Result ) {
			return $cached;
		}

		$result = $adapter->health_check();
		set_transient( $cache_key, $result, self::HEALTH_CHECK_TTL );

		return $result;
	}

	/**
	 * Check if server-side sending is enabled.
	 *
	 * @return bool
	 */
	public static function is_enabled() {
		$options = Settings::get();
		return ! empty( $options['enabled'] );
	}

	/**
	 * Return endpoint URL.
	 *
	 * @return string
	 */
	public static function get_endpoint() {
		$options  = Settings::get();
		$endpoint = isset( $options['endpoint_url'] ) ? esc_url_raw( (string) $options['endpoint_url'] ) : '';
		return $endpoint;
	}

	/**
	 * Return timeout.
	 *
	 * @return int
	 */
	public static function get_timeout() {
		$options = Settings::get();
		return isset( $options['timeout'] ) ? absint( $options['timeout'] ) : 5;
	}

	/**
	 * Return adapter key.
	 *
	 * @return string
	 */
	public static function get_adapter_key() {
		$options = Settings::get();
		return isset( $options['adapter'] ) ? sanitize_key( $options['adapter'] ) : 'generic';
	}

	/**
	 * Build adapter instance from settings.
	 *
	 * @param string $adapter Adapter key.
	 * @param string $endpoint Endpoint URL.
	 * @param int    $timeout Timeout.
	 * @return Adapter_Interface|null
	 */
	public static function build_adapter( $adapter, $endpoint, $timeout ) {
		$endpoint = esc_url_raw( (string) $endpoint );
		if ( ! $endpoint ) {
			return null;
		}

		$timeout = max( 1, absint( $timeout ) );
		$adapter = sanitize_key( (string) $adapter );

		// Fallback to generic for any unrecognised adapter key.
		$allowed = self::allowed_adapters();
		if ( ! isset( $allowed[ $adapter ] ) ) {
			$adapter = 'generic';
		}

		$class = Feature_Registry::adapter_class( $adapter );
		if ( $class && class_exists( $class ) ) {
			return new $class( $endpoint, $timeout );
		}

		switch ( $adapter ) {
			case 'generic':
			default:
				return new Generic_Collector_Adapter( $endpoint, $timeout );
		}
	}

	/**
	 * Return adapter instance.
	 *
	 * @return Adapter_Interface|null
	 */
	private static function get_adapter() {
		$endpoint = self::get_endpoint();
		if ( ! $endpoint ) {
			return null;
		}

		$timeout = self::get_timeout();
		$adapter = self::get_adapter_key();

		return self::build_adapter( $adapter, $endpoint, $timeout );
	}

	/**
	 * Consent gate for sending.
	 *
	 * Prefers the consent snapshot carried on the event itself (captured in the
	 * buyer's browser context and persisted, e.g. to order meta). The live
	 * cookie is only a fallback: payment webhooks, cron, and admin requests
	 * have no visitor cookie, and reading it there would silently drop
	 * conversions from buyers who did consent at capture time.
	 *
	 * @param Event|null $event Event being dispatched, when available.
	 * @return bool
	 */
	private static function consent_allows( ?Event $event = null ) {
		// An explicit decision from a trusted server caller is final: WooCommerce
		// order events outside the buyer's own request are decided from the
		// order's checkout snapshot, so neither the cookie nor the consent policy
		// of whoever triggered this request (manager, gateway) may override it.
		if ( $event instanceof Event && null !== $event->get_consent_authority() ) {
			return $event->get_consent_authority();
		}

		if ( ! Consent::is_required() ) {
			return true;
		}

		// A live cookie is authoritative when present, including a withdrawal
		// that happened after the event snapshot was captured. Background hooks
		// without a cookie still fall back to the event's checkout snapshot.
		if ( Consent::has_state() ) {
			return Consent::marketing_allowed();
		}

		if ( $event instanceof Event ) {
			$data = $event->to_array();
			if ( isset( $data['consent'] ) && is_array( $data['consent'] ) && array_key_exists( 'marketing', $data['consent'] ) ) {
				return ! empty( $data['consent']['marketing'] );
			}
		}

		return Consent::marketing_allowed();
	}

	/**
	 * Record last error for diagnostics.
	 *
	 * @param string $code Error code.
	 * @param string $message Error message.
	 * @return void
	 */
	public static function record_last_error( $code, $message ) {
		$entry = array(
			'code'    => sanitize_key( $code ),
			'message' => sanitize_text_field( $message ),
			'time'    => time(),
		);

		$existing = get_transient( self::LAST_ERROR_TRANSIENT );
		if (
			is_array( $existing ) &&
			( $existing['code'] ?? '' ) === $entry['code'] &&
			( $existing['message'] ?? '' ) === $entry['message'] &&
			( (int) ( $existing['time'] ?? 0 ) + 30 ) > time()
		) {
			return;
		}

		$ttl = (int) apply_filters( 'clicutcl_diag_last_error_ttl', DAY_IN_SECONDS );
		$ttl = max( 300, $ttl );
		set_transient( self::LAST_ERROR_TRANSIENT, $entry, $ttl );
	}

	/**
	 * Record a failure signal without payload data (failure-only telemetry).
	 *
	 * @param string $code Failure code.
	 * @return void
	 */
	public static function record_failure( $code ) {
		$code = self::normalize_failure_code( $code );

		if ( ! isset( self::$failure_deltas[ $code ] ) ) {
			self::$failure_deltas[ $code ] = 0;
		}
		++self::$failure_deltas[ $code ];

		if ( ! self::$failure_flush_registered ) {
			self::$failure_flush_registered = true;
			add_action( 'shutdown', array( __CLASS__, 'flush_failure_telemetry' ), 1 );
		}
	}

	/**
	 * Flush in-request failure counters to aggregated transient storage.
	 *
	 * @return void
	 */
	public static function flush_failure_telemetry() {
		if ( empty( self::$failure_deltas ) ) {
			return;
		}

		$deltas               = self::$failure_deltas;
		self::$failure_deltas = array();

		$flush_interval_default = self::get_tracking_diagnostics_value( 'failure_flush_interval', 10 );
		$flush_interval         = (int) apply_filters( 'clicutcl_failure_telemetry_flush_interval', $flush_interval_default );
		$flush_interval         = max( 0, $flush_interval );

		if ( $flush_interval > 0 && get_transient( self::FAILURE_TELEMETRY_FLUSH_LOCK ) ) {
			self::log_failure_telemetry_line( $deltas, true );
			return;
		}

		if ( $flush_interval > 0 ) {
			set_transient( self::FAILURE_TELEMETRY_FLUSH_LOCK, 1, $flush_interval );
		}

		$telemetry = get_transient( self::FAILURE_TELEMETRY_TRANSIENT );
		$telemetry = is_array( $telemetry ) ? $telemetry : array();

		$bucket_key = gmdate( 'YmdH' );
		if ( ! isset( $telemetry[ $bucket_key ] ) || ! is_array( $telemetry[ $bucket_key ] ) ) {
			$telemetry[ $bucket_key ] = array(
				'bucket_start' => time() - ( time() % HOUR_IN_SECONDS ),
				'updated_at'   => time(),
				'total'        => 0,
				'codes'        => array(),
			);
		}

		foreach ( $deltas as $code => $count ) {
			$count = absint( $count );
			if ( $count < 1 ) {
				continue;
			}

			$telemetry[ $bucket_key ]['total'] += $count;
			if ( ! isset( $telemetry[ $bucket_key ]['codes'][ $code ] ) ) {
				$telemetry[ $bucket_key ]['codes'][ $code ] = 0;
			}
			$telemetry[ $bucket_key ]['codes'][ $code ] += $count;
		}
		$telemetry[ $bucket_key ]['updated_at'] = time();

		krsort( $telemetry, SORT_STRING );
		$bucket_limit_default = self::get_tracking_diagnostics_value( 'failure_bucket_retention', 72 );
		$bucket_limit         = (int) apply_filters( 'clicutcl_failure_telemetry_bucket_limit', $bucket_limit_default );
		$bucket_limit         = max( 1, min( 720, $bucket_limit ) );
		$telemetry            = array_slice( $telemetry, 0, $bucket_limit, true );

		$ttl = (int) apply_filters( 'clicutcl_failure_telemetry_ttl', 7 * DAY_IN_SECONDS );
		$ttl = max( HOUR_IN_SECONDS, $ttl );
		set_transient( self::FAILURE_TELEMETRY_TRANSIENT, $telemetry, $ttl );

		self::maybe_emit_remote_failure_telemetry( $bucket_key, $deltas );
	}

	/**
	 * Return aggregated failure telemetry buckets.
	 *
	 * @return array
	 */
	public static function get_failure_telemetry() {
		$telemetry = get_transient( self::FAILURE_TELEMETRY_TRANSIENT );
		if ( ! is_array( $telemetry ) ) {
			return array();
		}

		krsort( $telemetry, SORT_STRING );
		return $telemetry;
	}

	/**
	 * Return delivery diagnostics bundle.
	 *
	 * @return array
	 */
	public static function get_delivery_diagnostics() {
		$last_error = get_transient( self::LAST_ERROR_TRANSIENT );
		if ( ! is_array( $last_error ) ) {
			$legacy     = get_option( 'clicutcl_last_error', array() );
			$last_error = is_array( $legacy ) ? $legacy : array();
		}

		$dispatches = get_transient( self::DISPATCH_BUFFER_TRANSIENT );
		if ( ! is_array( $dispatches ) ) {
			$legacy     = get_option( 'clicutcl_dispatch_log', array() );
			$dispatches = is_array( $legacy ) ? $legacy : array();
		}

		return array(
			'last_error'        => $last_error,
			'recent_dispatches' => $dispatches,
			'failure_telemetry' => self::get_failure_telemetry(),
		);
	}

	/**
	 * Check if debug logging is enabled.
	 *
	 * @return bool
	 */
	private static function is_debug_enabled() {
		$until = get_transient( 'clicutcl_debug_until' );
		return $until && (int) $until > time();
	}

	/**
	 * Should we record dispatch for diagnostics.
	 *
	 * @param Adapter_Result $result Adapter result.
	 * @return bool
	 */
	private static function should_log_dispatch( Adapter_Result $result ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Typed $result documents the call contract and keeps a stable signature for callers.
		return self::is_debug_enabled();
	}

	/**
	 * Record dispatch for diagnostics.
	 *
	 * @param Event             $event Event.
	 * @param Adapter_Interface $adapter Adapter instance.
	 * @param Adapter_Result    $result Result.
	 * @return void
	 */
	public static function log_dispatch( Event $event, $adapter, Adapter_Result $result ) {
		if ( ! self::should_log_dispatch( $result ) ) {
			return;
		}

		$data = $event->to_array();

		$event_name = isset( $data['event_name'] ) ? sanitize_text_field( (string) $data['event_name'] ) : '';
		$event_id   = isset( $data['event_id'] ) ? sanitize_text_field( (string) $data['event_id'] ) : '';
		$adapter_id = method_exists( $adapter, 'get_name' ) ? sanitize_key( $adapter->get_name() ) : 'adapter';

		$status = $result->skipped ? 'skipped' : ( $result->success ? 'sent' : 'error' );

		$message = sanitize_text_field( (string) $result->message );
		if ( strlen( $message ) > 200 ) {
			$message = substr( $message, 0, 200 );
		}

		$endpoint_host = '';
		if ( isset( $result->meta['endpoint'] ) ) {
			$endpoint_host = wp_parse_url( (string) $result->meta['endpoint'], PHP_URL_HOST );
			$endpoint_host = $endpoint_host ? sanitize_text_field( $endpoint_host ) : '';
		}

		$entry = array(
			'time'          => time(),
			'event_name'    => $event_name,
			'event_id'      => $event_id,
			'adapter'       => $adapter_id,
			'status'        => $status,
			'http_status'   => (int) $result->status,
			'message'       => $message,
			'endpoint_host' => $endpoint_host,
		);

		$dispatches = get_transient( self::DISPATCH_BUFFER_TRANSIENT );
		if ( ! is_array( $dispatches ) ) {
			$legacy     = get_option( 'clicutcl_dispatch_log', array() );
			$dispatches = is_array( $legacy ) ? $legacy : array();
		}

		$max_default = self::get_tracking_diagnostics_value( 'dispatch_buffer_size', 20 );
		$max         = (int) apply_filters( 'clicutcl_diag_dispatch_buffer_size', $max_default );
		$max         = max( 1, min( 200, $max ) );

		array_unshift( $dispatches, $entry );
		$dispatches = array_slice( $dispatches, 0, $max );

		$ttl = (int) apply_filters( 'clicutcl_diag_buffer_ttl', 6 * HOUR_IN_SECONDS );
		$ttl = max( HOUR_IN_SECONDS, $ttl );
		set_transient( self::DISPATCH_BUFFER_TRANSIENT, $dispatches, $ttl );
	}

	/**
	 * Normalize error codes for telemetry buckets.
	 *
	 * @param string $code Raw code.
	 * @return string
	 */
	private static function normalize_failure_code( $code ) {
		$normalized = sanitize_key( (string) $code );
		if ( '' === $normalized ) {
			return 'unknown_failure';
		}

		return substr( $normalized, 0, 64 );
	}

	/**
	 * Emit remote telemetry hook when explicitly enabled.
	 *
	 * @param string $bucket_key Hour bucket key.
	 * @param array  $deltas Failure counters for this flush.
	 * @return void
	 */
	private static function maybe_emit_remote_failure_telemetry( $bucket_key, $deltas ) {
		if ( ! self::is_remote_failure_telemetry_enabled() ) {
			return;
		}

		do_action(
			'clicutcl_failure_telemetry_remote',
			array(
				'version'      => 1,
				'bucket'       => sanitize_text_field( (string) $bucket_key ),
				'emitted_at'   => time(),
				'site_host'    => sanitize_text_field( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ),
				'failure_code' => array_map( 'absint', is_array( $deltas ) ? $deltas : array() ),
			)
		);
	}

	/**
	 * Check remote telemetry opt-in.
	 *
	 * @return bool
	 */
	private static function is_remote_failure_telemetry_enabled() {
		$options = Settings::get();
		return ! empty( $options['remote_failure_telemetry'] );
	}

	/**
	 * Resolve diagnostics defaults from tracking v2 settings when available.
	 *
	 * @param string $key     Diagnostic key.
	 * @param int    $default Default value.
	 * @return int
	 */
	private static function get_tracking_diagnostics_value( $key, $default ) { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.defaultFound -- Conventional fallback-value parameter name matching surrounding diagnostics API.
		$key     = sanitize_key( (string) $key );
		$default = (int) $default;

		if ( ! class_exists( 'CLICUTCL\\Tracking\\Settings' ) ) {
			return $default;
		}

		$settings = \CLICUTCL\Tracking\Settings::get();
		if ( ! isset( $settings['diagnostics'] ) || ! is_array( $settings['diagnostics'] ) ) {
			return $default;
		}

		if ( ! isset( $settings['diagnostics'][ $key ] ) ) {
			return $default;
		}

		return (int) $settings['diagnostics'][ $key ];
	}

	/**
	 * Fallback server-log line when writes are throttled.
	 *
	 * @param array $deltas Failure counters.
	 * @param bool  $throttled Whether write was throttled.
	 * @return void
	 */
	private static function log_failure_telemetry_line( $deltas, $throttled ) {
		if ( ! function_exists( 'error_log' ) ) {
			return;
		}

		$payload = array(
			'source'    => 'clicktrail',
			'event'     => 'failure_telemetry',
			'throttled' => (bool) $throttled,
			'time'      => time(),
			'codes'     => array_map( 'absint', is_array( $deltas ) ? $deltas : array() ),
		);

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		error_log( wp_json_encode( $payload ) );
	}
}
