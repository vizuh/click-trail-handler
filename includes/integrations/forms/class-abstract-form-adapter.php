<?php
/**
 * Abstract Form Adapter
 *
 * @package ClickTrail
 */

namespace CLICUTCL\Integrations\Forms;

use CLICUTCL\Core\Attribution_Provider;
use CLICUTCL\Server_Side\Consent;
use CLICUTCL\Server_Side\Dispatcher;
use CLICUTCL\Tracking\Claim_Lock;
use CLICUTCL\Tracking\Dedup_Store;
use CLICUTCL\Tracking\Identity_Resolver;
use CLICUTCL\Tracking\Settings as Tracking_Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// The plugin autoloader maps names to class-*.php files, so it cannot find this interface.
require_once __DIR__ . '/interface-form-adapter.php';

/**
 * Class Abstract_Form_Adapter
 */
abstract class Abstract_Form_Adapter implements Form_Adapter_Interface {

	/**
	 * Width in seconds of the time bucket in the best-effort dedupe key used when a
	 * provider supplies no entry ID. A repeat is caught in the same or the previous bucket,
	 * so the effective window is one to two buckets (10 to 20 s).
	 */
	const DEDUPE_BUCKET_SECONDS = 10;

	/**
	 * Seconds a submission claim may be held before it is considered abandoned.
	 */
	const SUBMISSION_CLAIM_TTL = 30;

	/**
	 * Claim key prefix for in-flight submissions.
	 */
	const SUBMISSION_CLAIM_PREFIX = 'clicutcl_form_claim_';

	/**
	 * Field prefix for ClickTrail fields.
	 *
	 * @var string
	 */
	protected $field_prefix = 'ct_';

	/**
	 * Get attribution payload from core provider.
	 *
	 * @return array
	 */
	protected function get_attribution_payload() {
		return Attribution_Provider::get_payload();
	}

	/**
	 * Check if methods should populate.
	 *
	 * @return bool
	 */
	protected function should_populate() {
		return Attribution_Provider::should_populate();
	}

	/**
	 * Whether a submit-time refresh or render fill may touch provider data.
	 *
	 * Submission-time consent is authoritative: the same gate `log_submission()` applies.
	 *
	 * @return bool
	 */
	protected function refresh_allowed() {
		return $this->should_populate() && ! ( Consent::is_required() && ! Consent::marketing_allowed() );
	}

	/**
	 * Log submission to ClickTrail events table, once per entry.
	 *
	 * Dedupe: a repeat call for the same `(provider, form_id, entry_id)` writes no second
	 * `form_submission` row and dispatches no second event; it returns the first call's
	 * `event_id` with `duplicate` set. The `event_id` is derived from the dedupe key, so it is
	 * the same on every call for an entry (a best-effort repeat inside the window returns the
	 * marked earlier submission's IDs). When the provider supplies no entry ID (CF7,
	 * Elementor), the key is `(provider, form_id, HMAC of the ct_* values and the submitter's
	 * email/phone, 10 s time bucket)`. The fingerprint is `hash_hmac( 'sha256', ..., wp_salt( 'auth' ) )`,
	 * so neither the dedupe store key nor the event ID exposes a guessable hash of an email or phone.
	 * That is best-effort: a repeat is caught when it lands in the same or the previous 10 s bucket
	 * (an effective 10 to 20 s window); a later repeat, or one with different posted ct_* values,
	 * counts as a new submission.
	 *
	 * Concurrency: the key is claimed atomically (`Claim_Lock`) before the row is written, so two
	 * simultaneous calls for one key write one row and dispatch once. Best-effort keys claim a
	 * bucket-less identity, so simultaneous repeats serialize even across a bucket boundary. The loser
	 * returns `duplicate` set; for a best-effort boundary case its IDs may differ from the winner's.
	 * The dedupe marker is kept only after a successful insert and dispatch,
	 * and the claim is always released, so a failed attempt does not suppress a retry.
	 *
	 * @param string          $platform       Platform name.
	 * @param mixed           $form_id        Form ID.
	 * @param array           $attribution    Attribution data associated with submission.
	 * @param array           $identity_input Optional raw identity input candidates.
	 * @param int|string|null $entry_id       Provider entry ID, when the provider has one.
	 * @return array Empty when consent or empty attribution stopped the log; otherwise
	 *               `event_id` (string), `lead_id` (string, `lead_` + the event ID without a
	 *               leading `evt_`) and `duplicate` (bool). A repeat returns the same IDs.
	 */
	protected function log_submission( $platform, $form_id, $attribution, $identity_input = array(), $entry_id = null ) {
		// Submission-time consent is authoritative. Do not persist or dispatch
		// stale/client-posted attribution after marketing consent is withdrawn.
		if ( ! $this->should_populate() || ( Consent::is_required() && ! Consent::marketing_allowed() ) ) {
			return array();
		}

		// `ct_channel` / `ct_source_summary` are per-submit form values, not attribution (#259).
		$attribution = is_array( $attribution ) ? $this->without_derived_keys( $attribution ) : $attribution;

		if ( empty( $attribution ) ) {
			return array(); // Don't log empty attribution events? Maybe log them anyway but data is empty.
		}

		$entry_id    = $this->normalize_entry_id( $entry_id );
		$keys        = $this->submission_keys( $platform, $form_id, $attribution, $identity_input, $entry_id );
		$fingerprint = $keys['fingerprint'];
		$event_id    = 'form_' . substr( $fingerprint, 0, 32 );
		$lead_id     = $this->derive_lead_id( $event_id );

		$duplicate = array(
			'event_id'  => $event_id,
			'lead_id'   => $lead_id,
			'duplicate' => true,
		);

		// Claim the bucket-less identity atomically before reading the markers: a request that
		// loses the claim is a simultaneous repeat of one still in flight.
		$claim_key = self::SUBMISSION_CLAIM_PREFIX . md5( $platform . '|' . $keys['claim'] );
		$claim     = Claim_Lock::acquire( $claim_key, self::SUBMISSION_CLAIM_TTL );
		if ( '' === $claim ) {
			return $duplicate;
		}

		try {
			// Sequential repeats (double click, retried AJAX, a hook firing twice) hit a marker:
			// the current bucket's, or, for best-effort keys, the previous bucket's.
			foreach ( array( $fingerprint, $keys['previous'] ) as $marked ) {
				if ( '' !== $marked && Dedup_Store::is_duplicate( 'form_submission', (string) $platform, $marked, false ) ) {
					$marked_event = 'form_' . substr( $marked, 0, 32 );
					return array(
						'event_id'  => $marked_event,
						'lead_id'   => $this->derive_lead_id( $marked_event ),
						'duplicate' => true,
					);
				}
			}

			return $this->write_and_dispatch_submission( $platform, $form_id, $attribution, $identity_input, $entry_id, $fingerprint, $event_id, $lead_id );
		} finally {
			Claim_Lock::release( $claim_key, $claim );
		}
	}

	/**
	 * Write the `form_submission` row, dispatch, and keep the dedupe marker once the row is stored.
	 *
	 * Runs while `log_submission()` holds the claim. The marker is set only after a successful
	 * insert and dispatch, so a failed or interrupted attempt leaves nothing that suppresses a retry.
	 *
	 * @param string          $platform       Platform name.
	 * @param mixed           $form_id        Form ID.
	 * @param array           $attribution    Attribution data.
	 * @param array           $identity_input Raw identity input candidates.
	 * @param int|string|null $entry_id       Normalized entry ID.
	 * @param string          $fingerprint    Dedupe fingerprint.
	 * @param string          $event_id       Event ID.
	 * @param string          $lead_id        Lead ID.
	 * @return array
	 */
	private function write_and_dispatch_submission( $platform, $form_id, $attribution, $identity_input, $entry_id, $fingerprint, $event_id, $lead_id ) {
		global $wpdb;

		$table_name = $wpdb->prefix . 'clicutcl_events';

		$identity = $this->resolve_identity_payload( $identity_input );

		$event_data = array(
			'event_id'    => $event_id,
			'lead_id'     => $lead_id,
			'platform'    => $platform,
			'form_id'     => $form_id,
			'attribution' => $attribution,
		);

		if ( null !== $entry_id ) {
			$event_data['entry_id'] = $entry_id;
		}

		if ( ! empty( $identity ) ) {
			// Persist an IP-anonymized copy in the diagnostic log; the full identity below
			// still flows to server-side dispatch where the raw IP aids CAPI match quality.
			$event_data['identity'] = $this->anonymize_identity_for_log( $identity );
		}

		$inserted = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Intentional insert into custom plugin table.
			$table_name,
			array(
				'event_type' => 'form_submission',
				'event_data' => wp_json_encode( $event_data ),
			)
		);

		$context = array(
			'event_id' => $event_id,
			'identity' => $identity,
		);

		$session = Attribution_Provider::get_session();
		if ( ! empty( $session['session_id'] ) ) {
			$context['session_id'] = $session['session_id'];
		}

		Dispatcher::dispatch_form_submission(
			$platform,
			$form_id,
			$attribution,
			$context
		);

		if ( false !== $inserted ) {
			Dedup_Store::mark( 'form_submission', (string) $platform, $fingerprint, DAY_IN_SECONDS );
		}

		/**
		 * Fires after a form submission was logged and dispatched, once per entry (not on a
		 * deduplicated repeat). Lets add-ons copy the IDs into a CRM record or another
		 * entry store: `$event_id` matches the `clicutcl_events` row and the server-side event;
		 * `$lead_id` is derived from it and is what the entry meta carries. Neither is the ID of
		 * the browser `lead` push.
		 *
		 * @param string          $provider Provider key, e.g. `gravityforms`.
		 * @param mixed           $form_id  Provider form ID.
		 * @param int|string|null $entry_id Provider entry ID, null when the provider has none.
		 * @param string          $event_id ClickTrail event ID.
		 * @param string          $lead_id  ClickTrail lead ID.
		 * @param array           $payload  Attribution payload that was logged.
		 */
		do_action( 'clicutcl_form_submission_logged', $platform, $form_id, $entry_id, $event_id, $lead_id, $attribution );

		return array(
			'event_id'  => $event_id,
			'lead_id'   => $lead_id,
			'duplicate' => false,
		);
	}

	/**
	 * Derive the lead ID from an event ID: `lead_` + the ID without a leading `evt_`.
	 *
	 * Uses the same prefix rule as `buildMarketingTrailEnvelope()` in `clicutcl-events.js`, but
	 * from the server event ID: it is not the ID of the browser `lead` (that one is random).
	 *
	 * @param string $event_id Event ID.
	 * @return string
	 */
	protected function derive_lead_id( $event_id ) {
		$id = preg_replace( '/^evt_/', '', (string) $event_id );
		return 0 === strpos( $id, 'lead_' ) ? $id : 'lead_' . $id;
	}

	/**
	 * Attribution-style meta pairs carrying the IDs `log_submission()` returned.
	 *
	 * Keys are unprefixed like attribution keys (`event_id`, `lead_id`); writers run them
	 * through `get_field_name()` to get `ct_event_id` / `ct_lead_id`. Empty when the log was
	 * gated (consent, empty attribution), so a gated submission never gets IDs.
	 *
	 * @param mixed $logged `log_submission()` result.
	 * @return array<string, string>
	 */
	protected function entry_id_meta( $logged ) {
		if ( ! is_array( $logged ) || empty( $logged['event_id'] ) || empty( $logged['lead_id'] ) ) {
			return array();
		}

		return array(
			'event_id' => (string) $logged['event_id'],
			'lead_id'  => (string) $logged['lead_id'],
		);
	}

	/**
	 * Meta pairs a provider adapter should write to the entry after `log_submission()`.
	 *
	 * First call of an entry: the attribution plus the IDs. Repeat of an entry: the first call
	 * wrote everything, except when it died after marking the dedupe key and before the meta
	 * write, so only IDs the provider reports as absent are written (write-if-missing).
	 *
	 * @param mixed    $logged      `log_submission()` result.
	 * @param array    $attribution Unprefixed attribution pairs.
	 * @param callable $has_meta    Receives the prefixed meta key, returns whether the entry already has it.
	 * @return array<string, string> Unprefixed key to value.
	 */
	protected function entry_meta_to_write( $logged, array $attribution, callable $has_meta ) {
		$ids         = $this->entry_id_meta( $logged );
		$attribution = $this->without_derived_keys( $attribution );

		if ( empty( $logged['duplicate'] ) ) {
			return array_merge( $attribution, $ids );
		}

		foreach ( array_keys( $ids ) as $key ) {
			if ( $has_meta( $this->get_field_name( $key ) ) ) {
				unset( $ids[ $key ] );
			}
		}

		return $ids;
	}

	/**
	 * Provider entry ID as an int/string, or null when absent or zero.
	 *
	 * @param mixed $entry_id Raw entry ID.
	 * @return int|string|null
	 */
	private function normalize_entry_id( $entry_id ) {
		if ( ! is_scalar( $entry_id ) ) {
			return null;
		}

		$entry_id = is_string( $entry_id ) ? trim( $entry_id ) : $entry_id;

		return '' === $entry_id || 0 === $entry_id || '0' === $entry_id || false === $entry_id ? null : $entry_id;
	}

	/**
	 * Current Unix time for the best-effort dedupe bucket. Overridable for tests.
	 *
	 * @return int
	 */
	protected function submission_time() {
		return time();
	}

	/**
	 * Dedupe keys for one form submission.
	 *
	 * With a provider entry ID the key is exact: `fingerprint` only. Without one (best-effort)
	 * the bucketed `fingerprint` is paired with the `previous` bucket's fingerprint and a
	 * bucket-less `claim` identity, so simultaneous repeats serialize on one lock even when
	 * they finish in different time buckets.
	 *
	 * @param string          $platform       Platform name.
	 * @param mixed           $form_id        Form ID.
	 * @param array           $attribution    Attribution data.
	 * @param array           $identity_input Raw identity input candidates.
	 * @param int|string|null $entry_id       Normalized provider entry ID, null when none.
	 * @return array{fingerprint:string,previous:string,claim:string} 64-character HMAC-SHA256 hex values; `previous` is empty for entry-ID keys.
	 */
	protected function submission_keys( $platform, $form_id, $attribution, $identity_input, $entry_id ) {
		$scope = (int) get_current_blog_id() . '|' . $platform . '|' . ( is_scalar( $form_id ) ? (string) $form_id : '' );
		$salt  = wp_salt( 'auth' );

		if ( null !== $entry_id ) {
			$fingerprint = hash_hmac( 'sha256', $scope . '|entry|' . $entry_id, $salt );
			return array(
				'fingerprint' => $fingerprint,
				'previous'    => '',
				'claim'       => $fingerprint,
			);
		}

		$candidates = $this->extract_identity_candidates( is_array( $identity_input ) ? $identity_input : array() );
		$values     = array_merge( (array) $attribution, array_intersect_key( $candidates, array_flip( array( 'email', 'phone' ) ) ) );
		ksort( $values );
		$json   = wp_json_encode( $values );
		$bucket = (int) floor( $this->submission_time() / self::DEDUPE_BUCKET_SECONDS );

		return array(
			'fingerprint' => hash_hmac( 'sha256', $scope . '|best_effort|' . $bucket . '|' . $json, $salt ),
			'previous'    => hash_hmac( 'sha256', $scope . '|best_effort|' . ( $bucket - 1 ) . '|' . $json, $salt ),
			'claim'       => hash_hmac( 'sha256', $scope . '|best_effort|' . $json, $salt ),
		);
	}

	/**
	 * Resolve identity payload for server-side delivery.
	 *
	 * @param array $identity_input Raw submitted form data or candidate identity fields.
	 * @return array
	 */
	protected function resolve_identity_payload( $identity_input = array() ) {
		$identity_input = is_array( $identity_input ) ? $identity_input : array();

		// identity_policy.form_submission_identity = none: nothing is logged or dispatched as identity.
		if ( 'none' === Tracking_Settings::get()['identity_policy']['form_submission_identity'] ) {
			return array();
		}

		$candidates = $this->extract_identity_candidates( $identity_input );

		if ( isset( $identity_input['email'] ) && is_scalar( $identity_input['email'] ) ) {
			$email = (string) $identity_input['email'];
			if ( is_email( $email ) ) {
				$candidates['email'] = sanitize_email( $email );
			}
		}

		if ( isset( $identity_input['phone'] ) && is_scalar( $identity_input['phone'] ) && $this->looks_like_phone( $identity_input['phone'] ) ) {
			$candidates['phone'] = sanitize_text_field( (string) $identity_input['phone'] );
		}

		if ( empty( $candidates['ip'] ) && isset( $_SERVER['REMOTE_ADDR'] ) ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validated by Identity_Resolver.
			$candidates['ip'] = wp_unslash( $_SERVER['REMOTE_ADDR'] );
		}

		if ( empty( $candidates['user_agent'] ) && isset( $_SERVER['HTTP_USER_AGENT'] ) ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized by Identity_Resolver.
			$candidates['user_agent'] = wp_unslash( $_SERVER['HTTP_USER_AGENT'] );
		}

		$resolver = new Identity_Resolver();

		return $resolver->resolve(
			$candidates,
			array(
				'marketing_allowed' => Consent::marketing_allowed(),
				'include_ip_ua'     => true,
			)
		);
	}

	/**
	 * Return an identity payload with the IP anonymized, for at-rest logging.
	 *
	 * Zeroes the last octet (IPv4) / last 80 bits (IPv6) via WordPress core so the
	 * diagnostic events table does not retain a full personal IP address.
	 *
	 * @param array $identity Resolved identity payload.
	 * @return array
	 */
	protected function anonymize_identity_for_log( $identity ) {
		$identity = is_array( $identity ) ? $identity : array();
		if ( ! empty( $identity['ip_address'] ) ) {
			$identity['ip_address'] = wp_privacy_anonymize_ip( (string) $identity['ip_address'] );
		}
		return $identity;
	}

	/**
	 * Extract likely email/phone candidates from nested form payloads.
	 *
	 * @param array $payload Raw payload.
	 * @return array
	 */
	protected function extract_identity_candidates( $payload ) {
		$payload = is_array( $payload ) ? $payload : array();
		$out     = array();

		foreach ( $payload as $key => $value ) {
			if ( ! empty( $out['email'] ) && ! empty( $out['phone'] ) ) {
				break;
			}

			if ( is_array( $value ) ) {
				$out = array_merge( $out, $this->extract_identity_candidates( $value ) );
				continue;
			}

			if ( ! is_scalar( $value ) ) {
				continue;
			}

			$key_name = strtolower( sanitize_key( (string) $key ) );
			$string   = trim( (string) $value );

			if ( '' === $string ) {
				continue;
			}

			if ( empty( $out['email'] ) && $this->is_email_candidate( $key_name, $string ) ) {
				$out['email'] = sanitize_email( $string );
			}

			if ( empty( $out['phone'] ) && $this->is_phone_candidate( $key_name, $string ) ) {
				$out['phone'] = sanitize_text_field( $string );
			}
		}

		return $out;
	}

	/**
	 * Determine whether a value looks like an email candidate.
	 *
	 * @param string $key   Field key.
	 * @param string $value Field value.
	 * @return bool
	 */
	protected function is_email_candidate( $key, $value ) {
		return ( false !== strpos( $key, 'email' ) || false !== strpos( $key, 'mail' ) ) && is_email( $value );
	}

	/**
	 * Determine whether a value looks like a phone candidate.
	 *
	 * @param string $key   Field key.
	 * @param string $value Field value.
	 * @return bool
	 */
	protected function is_phone_candidate( $key, $value ) {
		$hints = array( 'phone', 'tel', 'mobile', 'cell', 'whatsapp' );
		foreach ( $hints as $hint ) {
			if ( false !== strpos( $key, $hint ) ) {
				return $this->looks_like_phone( $value );
			}
		}

		return false;
	}

	/**
	 * Check whether a scalar resembles a phone number.
	 *
	 * @param mixed $value Candidate value.
	 * @return bool
	 */
	protected function looks_like_phone( $value ) {
		$normalized = preg_replace( '/[^0-9+]/', '', (string) $value );
		return is_string( $normalized ) && (bool) preg_match( '/^\+?[0-9]{7,20}$/', $normalized );
	}

	/**
	 * Get the field name with prefix.
	 *
	 * @param string $key Original key (e.g., ft_source).
	 * @return string Prefixed key (e.g., ct_ft_source).
	 */
	protected function get_field_name( $key ) {
		return $this->field_prefix . $key;
	}

	/**
	 * Submit-time value for a ct_* field: a cookie key that is present and non-empty wins.
	 *
	 * @param string $field_name Provider field name, e.g. `ct_gclid`.
	 * @param array  $payload    Attribution payload from the cookie sent with the submit.
	 * @return string|null Cookie value, or null when the field is not a ct_* field, is a derived
	 *                     field (`ct_channel`, `ct_source_summary`: submit time only), or the cookie lacks the key.
	 */
	protected function cookie_value_for( $field_name, $payload ) {
		$field_name = (string) $field_name;
		if ( 0 !== strpos( $field_name, $this->field_prefix ) ) {
			return null;
		}
		$key = substr( $field_name, strlen( $this->field_prefix ) );
		if ( $this->is_derived_key( $key ) || ! isset( $payload[ $key ] ) || '' === (string) $payload[ $key ] ) {
			return null;
		}
		return (string) $payload[ $key ];
	}

	/**
	 * Hidden input the browser Injector writes into a form it filled.
	 *
	 * @var string
	 */
	const FILL_MARKER_FIELD = 'ct_fill_source';

	/**
	 * Whether the server may write the requesting visitor's attribution into rendered form HTML.
	 *
	 * Off by default: a page cache that does not vary on the attribution cookie would serve
	 * visitor A's values to visitor B (#152).
	 *
	 * @return bool
	 */
	protected function render_server_values_enabled() {
		return (bool) apply_filters( 'clicutcl_render_server_attribution_values', false, $this->get_platform_name() );
	}

	/**
	 * Attribution values to write into rendered form HTML.
	 *
	 * @return array Cookie payload when the filter opts in and population is allowed, otherwise every mapped key empty.
	 *               Never carries the derived `channel` / `source_summary` keys.
	 */
	protected function get_render_payload() {
		if ( $this->render_server_values_enabled() && $this->should_populate() ) {
			$payload = $this->get_attribution_payload();
			if ( is_array( $payload ) ) {
				// Derived keys exist only at submit time (#259): never rendered.
				return array_merge( array_fill_keys( Attribution_Provider::get_field_mapping(), '' ), $this->without_derived_keys( $payload ) );
			}
		}
		return array_fill_keys( Attribution_Provider::get_field_mapping(), '' );
	}

	/**
	 * Whether a posted value set carries the Injector's JS fill marker.
	 *
	 * @param mixed $marker Posted `ct_fill_source` value.
	 * @return bool
	 */
	protected function has_fill_marker( $marker ) {
		return is_scalar( $marker ) && 'js' === (string) $marker;
	}

	/**
	 * Attribution key for a posted field name, or null when it is not ClickTrail's.
	 *
	 * Only `ct_<key>` names whose key is in `Attribution_Provider::get_field_mapping()`, or one of the
	 * submit-time derived keys (`ct_channel`, `ct_source_summary`), belong to ClickTrail; a
	 * visitor-typed field such as `ct_company` must never be rewritten or blanked.
	 *
	 * @param mixed $name Posted field name.
	 * @return string|null
	 */
	protected function mapped_key( $name ) {
		$name = (string) $name;
		if ( 0 !== strpos( $name, $this->field_prefix ) ) {
			return null;
		}
		$key = substr( $name, strlen( $this->field_prefix ) );
		return in_array( $key, Attribution_Provider::get_field_mapping(), true ) || $this->is_derived_key( $key ) ? $key : null;
	}

	/**
	 * Whether an unprefixed key is one of the submit-time derived keys (#259).
	 *
	 * @param mixed $key Unprefixed key.
	 * @return bool
	 */
	protected function is_derived_key( $key ) {
		return in_array( (string) $key, Attribution_Provider::get_derived_form_keys(), true );
	}

	/**
	 * Drop the derived keys from an attribution set, so the events row, dispatch and entry meta
	 * carry the cookie attribution only.
	 *
	 * @param array $attribution Unprefixed attribution pairs.
	 * @return array
	 */
	protected function without_derived_keys( array $attribution ) {
		return array_diff_key( $attribution, array_flip( Attribution_Provider::get_derived_form_keys() ) );
	}

	/**
	 * Submit-time `channel` and `source_summary` values from the consented cookie payload (#259).
	 *
	 * `channel` is the last-touch label: `lt_channel` from the cookie, else `Gf_Channel_Resolver` on the
	 * last-touch keys with `lt_referrer`, else `Unknown`. `source_summary` is
	 * `<channel> / <lt_campaign or (not set)> / <lt_landing_page path or (not set)>`, capped at 255 bytes.
	 *
	 * @param array $payload Attribution cookie payload (non-empty).
	 * @return array{channel:string,source_summary:string}
	 */
	protected function derived_values( array $payload ) {
		$channel  = sanitize_text_field( $this->submission_channel( $payload ) );
		$channel  = '' === $channel ? 'Unknown' : $channel;
		$campaign = isset( $payload['lt_campaign'] ) && is_scalar( $payload['lt_campaign'] ) ? sanitize_text_field( (string) $payload['lt_campaign'] ) : '';
		$landing  = isset( $payload['lt_landing_page'] ) && is_scalar( $payload['lt_landing_page'] ) ? (string) $payload['lt_landing_page'] : '';

		return array(
			'channel'        => $this->cap_value( $channel ),
			'source_summary' => $this->cap_value( $channel . ' / ' . ( '' === $campaign ? '(not set)' : $campaign ) . ' / ' . $this->landing_path( $landing ) ),
		);
	}

	/**
	 * Last-touch channel label for the derived `channel` key.
	 *
	 * The cookie's `lt_channel` (set by the browser classifier) wins. Without it (cached page, older
	 * cookie) the server resolver classifies the last touch: `lt_*` keys unprefixed, `lt_source` /
	 * `lt_medium` as `utm_source` / `utm_medium`, and `lt_referrer`. Adapters may override.
	 *
	 * @param array $payload Attribution cookie payload.
	 * @return string Label, '' to fall back to `Unknown`.
	 */
	protected function submission_channel( array $payload ) {
		if ( isset( $payload['lt_channel'] ) && is_scalar( $payload['lt_channel'] ) && '' !== (string) $payload['lt_channel'] ) {
			return (string) $payload['lt_channel'];
		}

		$touch = array();
		foreach ( $payload as $key => $value ) {
			if ( is_string( $key ) && 0 === strpos( $key, 'lt_' ) ) {
				$touch[ substr( $key, 3 ) ] = $value;
			}
		}
		if ( isset( $touch['source'] ) ) {
			$touch['utm_source'] = $touch['source'];
		}
		if ( isset( $touch['medium'] ) ) {
			$touch['utm_medium'] = $touch['medium'];
		}
		$referrer = isset( $touch['referrer'] ) && is_scalar( $touch['referrer'] ) ? (string) $touch['referrer'] : '';

		return ( new Gf_Channel_Resolver() )->resolve( $touch, $referrer, $this->current_host() );
	}

	/**
	 * Host of the current request, for the resolver's internal-referrer check.
	 *
	 * @return string
	 */
	protected function current_host() {
		if ( ! isset( $_SERVER['HTTP_HOST'] ) ) {
			return '';
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitised here.
		return sanitize_text_field( wp_unslash( (string) $_SERVER['HTTP_HOST'] ) );
	}

	/**
	 * Path of a landing page URL for the source summary: no scheme, host, query or fragment.
	 *
	 * @param string $url Landing page URL.
	 * @return string Path, `/` for a bare host, `(not set)` when empty or unparsable.
	 */
	private function landing_path( $url ) {
		$url = trim( (string) $url );
		if ( '' === $url ) {
			return '(not set)';
		}

		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) ) {
			return '(not set)';
		}

		$path = isset( $parts['path'] ) ? sanitize_text_field( (string) $parts['path'] ) : '';
		if ( ! empty( $parts['host'] ) ) {
			return '' === $path ? '/' : $path;
		}

		return 0 === strpos( $path, '/' ) ? $path : '(not set)';
	}

	/**
	 * Cap a posted attribution value at 255 bytes, the limit the cookie path applies, so a visitor
	 * cannot store an arbitrarily long value in the events JSON. A multibyte character is never cut
	 * in half (an invalid sequence would make the row fail to encode).
	 *
	 * @param string $value Sanitised value.
	 * @return string
	 */
	private function cap_value( $value ) {
		if ( strlen( $value ) <= 255 ) {
			return $value;
		}

		$capped = substr( $value, 0, 255 );
		// Drop the bytes of a character the cut split (at most three).
		while ( '' !== $capped && 1 !== preg_match( '//u', $capped ) ) {
			$capped = substr( $capped, 0, -1 );
		}

		return $capped;
	}

	/**
	 * Resolve the submit-time attribution set for posted ct_* values.
	 *
	 * Consent blocked: every key blank. Readable cookie present: the cookie is authoritative and
	 * keys it lacks are blank. Cookie absent: posted values survive only with the JS fill marker,
	 * each capped at 255 bytes.
	 *
	 * The derived keys `channel` and `source_summary` (#259) are never taken from the post: with a
	 * readable cookie and consent they are computed from the cookie (`derived_values()`), otherwise
	 * blank. They are computed only when `$posted` names one, so a form without them pays nothing.
	 *
	 * @param array $posted Posted values keyed by mapped attribution key (without the `ct_` prefix).
	 * @param bool  $marker Whether the form posted `ct_fill_source=js`.
	 * @return array Value per mapped and derived key; '' for blanked keys.
	 */
	protected function resolve_submitted_attribution( array $posted, $marker ) {
		$keys    = Attribution_Provider::get_field_mapping();
		$derived = Attribution_Provider::get_derived_form_keys();
		$out     = array_fill_keys( array_merge( $keys, $derived ), '' );

		if ( ! $this->refresh_allowed() ) {
			return $out;
		}

		$payload = $this->get_attribution_payload();
		if ( ! empty( $payload ) && is_array( $payload ) ) {
			foreach ( $keys as $key ) {
				$value       = $this->cookie_value_for( $this->get_field_name( $key ), $payload );
				$out[ $key ] = null === $value ? '' : sanitize_text_field( $value );
			}
			if ( ! empty( array_intersect_key( $posted, array_flip( $derived ) ) ) ) {
				$out = array_merge( $out, $this->derived_values( $payload ) );
			}
			return $out;
		}

		if ( $marker ) {
			foreach ( $posted as $key => $value ) {
				if ( ! isset( $out[ $key ] ) || $this->is_derived_key( $key ) ) {
					continue;
				}
				$out[ $key ] = is_scalar( $value ) ? $this->cap_value( sanitize_text_field( (string) $value ) ) : '';
			}
		}

		return $out;
	}
}
