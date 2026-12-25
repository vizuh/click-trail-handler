<?php
/**
 * Gravity Forms Adapter
 *
 * Thin coordinator: registers GF hooks that need adapter-level context
 * (entry meta, dynamic populate, submission persistence, entry-edit safety)
 * and delegates the rest to extracted helpers (`Gf_Channel_Resolver`,
 * `Gf_Form_Settings_Tab`, `Gf_Merge_Tags`).
 *
 * @package ClickTrail
 */

namespace CLICUTCL\Integrations\Forms;

use CLICUTCL\Core\Attribution_Provider;
use CLICUTCL\Server_Side\Consent;
use CLICUTCL\Settings\Attribution_Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Gravity_Forms_Adapter
 */
class Gravity_Forms_Adapter extends Abstract_Form_Adapter {

	/**
	 * `utm_medium` values that name an unpaid visit. A medium outside this list (`display`, `cpm`,
	 * `paid-social`) says nothing about the ad click ID next to it.
	 *
	 * @var string[]
	 */
	private const UNPAID_MEDIUMS = array( 'email', 'e-mail', 'newsletter', 'organic', 'referral', 'sms', 'push' );

	/**
	 * Entry meta keys that hold the IDs `log_submission()` returns.
	 *
	 * @var string[]
	 */
	private const ID_KEYS = array( 'event_id', 'lead_id' );

	/**
	 * Memoized Attribution_Settings instance (M-2).
	 *
	 * @var Attribution_Settings|null
	 */
	private $settings_cache = null;

	/**
	 * Memoized channel resolver.
	 *
	 * @var Gf_Channel_Resolver|null
	 */
	private $channel_resolver = null;

	/**
	 * Per-form settings tab helper (also owns the per-form gate).
	 *
	 * @var Gf_Form_Settings_Tab|null
	 */
	private $settings_tab = null;

	/**
	 * Form whose `ct_*` inputs `refresh_submitted_fields()` is resolving, for the channel filter.
	 *
	 * @var array
	 */
	private $refreshing_form = array();

	/**
	 * Attribution `on_entry_created()` wrote in this request, by entry ID.
	 *
	 * @var array<string,array>
	 */
	private $written_payloads = array();

	/**
	 * Lazy getter for the shared Attribution_Settings instance.
	 *
	 * @return Attribution_Settings
	 */
	private function get_settings(): Attribution_Settings {
		if ( null === $this->settings_cache ) {
			$this->settings_cache = new Attribution_Settings();
		}
		return $this->settings_cache;
	}

	/**
	 * Lazy getter for the channel resolver.
	 *
	 * @return Gf_Channel_Resolver
	 */
	private function get_channel_resolver(): Gf_Channel_Resolver {
		if ( null === $this->channel_resolver ) {
			$this->channel_resolver = new Gf_Channel_Resolver();
		}
		return $this->channel_resolver;
	}

	/**
	 * Check if Gravity Forms is active.
	 *
	 * @return bool
	 */
	public function is_active() {
		return class_exists( 'GFForms' );
	}

	/**
	 * Get platform name.
	 *
	 * @return string
	 */
	public function get_platform_name() {
		return 'Gravity Forms';
	}

	/**
	 * Register hooks.
	 */
	public function register_hooks() {
		add_filter( 'gform_entry_meta', array( $this, 'register_entry_meta' ), 10, 2 );
		add_filter( 'gform_field_value', array( $this, 'populate_fields_dynamic' ), 10, 3 );
		add_action( 'gform_pre_submission', array( $this, 'refresh_submitted_fields' ), 10, 1 );
		// Notifications and confirmations read the entry meta, and `gform_after_submission` runs after both.
		add_action( 'gform_entry_created', array( $this, 'on_entry_created' ), 10, 2 );
		add_action( 'gform_after_submission', array( $this, 'on_submission' ), 10, 2 );
		add_action( 'gform_after_update_entry', array( $this, 'restore_tracking_meta_after_edit' ), 10, 3 );

		// Extracted helpers — each self-registers in its constructor.
		$this->settings_tab = new Gf_Form_Settings_Tab( $this->get_settings() );
		new Gf_Merge_Tags( $this->settings_tab );
	}

	/**
	 * Unprefixed keys ClickTrail stores as entry meta: the attribution key set plus the
	 * `event_id` / `lead_id` pair `log_submission()` returns (#143).
	 *
	 * @return string[]
	 */
	private function tracking_meta_keys() {
		return array_merge( Attribution_Provider::get_field_mapping(), self::ID_KEYS );
	}

	/**
	 * Declare ClickTrail attribution keys as Gravity Forms entry meta.
	 *
	 * @param array $entry_meta Existing entry meta definitions.
	 * @param int   $form_id    Current form ID (unused; we register for all forms).
	 * @return array
	 */
	public function register_entry_meta( $entry_meta, $form_id ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		foreach ( $this->tracking_meta_keys() as $key ) {
			$meta_key                = $this->get_field_name( $key );
			$entry_meta[ $meta_key ] = array(
				'label'             => 'ClickTrail: ' . ucwords( str_replace( '_', ' ', $key ) ),
				'is_numeric'        => false,
				'is_default_column' => false,
			);
		}
		return $entry_meta;
	}

	/**
	 * Populate fields dynamically.
	 *
	 * @param string $value The field value.
	 * @param object $field The field object.
	 * @param string $name  The parameter name.
	 * @return string Modified value.
	 */
	public function populate_fields_dynamic( $value, $field, $name ) {
		if ( 0 !== strpos( $name, $this->field_prefix ) ) {
			return $value;
		}
		// Server-rendered values are opt-in: a page cache would serve one visitor's cookie to another (#152).
		if ( ! $this->render_server_values_enabled() || ! $this->should_populate() ) {
			return $value;
		}

		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- GF core property.
		$form_id = isset( $field->formId ) ? absint( $field->formId ) : 0;
		// Fail-open when form context is unavailable: continue with default behavior rather than break the integration.
		if ( 0 !== $form_id && null !== $this->settings_tab && ! $this->settings_tab->is_enabled( $form_id ) ) {
			return $value;
		}

		$payload = $this->get_attribution_payload();
		$key     = substr( $name, strlen( $this->field_prefix ) );

		return isset( $payload[ $key ] ) ? $payload[ $key ] : $value;
	}

	/**
	 * ClickTrail inputs of a field: input ID => attribution key.
	 *
	 * A field counts when it allows dynamic population and its parameter name (`inputName`, or
	 * `inputs[].name` on multi-input fields) is `ct_<key>` for a mapped key.
	 *
	 * @param mixed $field Gravity Forms field object.
	 * @return array<string,string>
	 */
	private function marked_inputs( $field ): array {
		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- GF core property.
		if ( ! is_object( $field ) || empty( $field->allowsPrepopulate ) ) {
			return array();
		}

		$inputs = array();
		if ( ! empty( $field->inputs ) && is_array( $field->inputs ) ) {
			foreach ( $field->inputs as $input ) {
				if ( is_array( $input ) && isset( $input['id'], $input['name'] ) ) {
					$inputs[ (string) $input['id'] ] = (string) $input['name'];
				}
			}
		} elseif ( isset( $field->id ) && isset( $field->inputName ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- GF core property.
			$inputs[ (string) $field->id ] = (string) $field->inputName; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- GF core property.
		}

		$marked = array();
		foreach ( $inputs as $input_id => $name ) {
			$key = $this->mapped_key( $name );
			if ( null !== $key ) {
				$marked[ $input_id ] = $key;
			}
		}
		return $marked;
	}

	/**
	 * Whether a Gravity Forms field is a ClickTrail attribution field (the fill rule, for Diagnostics).
	 *
	 * @param mixed $field Gravity Forms field object.
	 * @return bool
	 */
	public function is_marked_field( $field ): bool {
		return array() !== $this->marked_inputs( $field );
	}

	/**
	 * Attribution keys a Gravity Forms field is marked with (the fill rule, for field setup).
	 *
	 * @param mixed $field Gravity Forms field object.
	 * @return string[] Unprefixed attribution keys.
	 */
	public function marked_keys( $field ): array {
		return array_values( array_unique( $this->marked_inputs( $field ) ) );
	}

	/**
	 * Resolve ct_* dynamic-population inputs at submit time (#152).
	 *
	 * The hidden values come from whatever request rendered the page, which a page cache can make
	 * another visitor's. The cookie sent with the submission is authoritative: its keys replace the
	 * posted values and keys it lacks are blanked. GF inputs are named `input_N`, so the Injector
	 * never marks them; without a cookie every `ct_*` input is blanked. Consent blocked blanks them
	 * too. Runs before GF saves the entry.
	 *
	 * @param array $form Form object.
	 */
	public function refresh_submitted_fields( $form ) {
		if ( ! is_array( $form ) || empty( $form['fields'] ) || ! is_array( $form['fields'] ) ) {
			return;
		}
		$form_id = isset( $form['id'] ) ? absint( $form['id'] ) : 0;
		if (
			$this->refresh_allowed() &&
			0 !== $form_id && null !== $this->settings_tab && ! $this->settings_tab->is_enabled( $form_id, $form )
		) {
			return;
		}

		// Collect every ct_* input of the form: POST key => attribution key.
		$targets = array();
		foreach ( $form['fields'] as $field ) {
			foreach ( $this->marked_inputs( $field ) as $input_id => $key ) {
				$targets[ 'input_' . str_replace( '.', '_', $input_id ) ] = $key;
			}
		}
		if ( empty( $targets ) ) {
			return;
		}

		$posted = array();
		foreach ( $targets as $post_key => $key ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- GF verifies its own nonce; the value only feeds the resolver, which sanitizes it.
			$posted[ $key ] = isset( $_POST[ $post_key ] ) && is_scalar( $_POST[ $post_key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $post_key ] ) ) : '';
		}

		// GF inputs never carry the Injector marker: no cookie means blank.
		$this->refreshing_form = $form;
		$resolved              = $this->resolve_submitted_attribution( $posted, false );
		$this->refreshing_form = array();
		foreach ( $targets as $post_key => $key ) {
			// GF reads submitted values from $_POST, which WordPress keeps slashed.
			$_POST[ $post_key ] = wp_slash( $resolved[ $key ] );
		}
	}

	/**
	 * Channel for the derived `ct_channel` / `ct_source_summary` inputs (#259): the value
	 * `on_submission()` stores as `ct_lt_channel`, `clicutcl_gf_channel_label` included.
	 *
	 * This runs at `gform_pre_submission`, before Gravity Forms creates the entry, so the filter
	 * receives an empty `$entry` array.
	 *
	 * @param array $payload Attribution cookie payload.
	 * @return string
	 */
	protected function submission_channel( array $payload ) {
		$channel = isset( $payload['lt_channel'] ) && is_scalar( $payload['lt_channel'] ) && '' !== (string) $payload['lt_channel']
			? (string) $payload['lt_channel']
			: $this->last_touch_channel_fallback( $payload );

		return (string) apply_filters( 'clicutcl_gf_channel_label', $channel, $payload, array(), $this->refreshing_form );
	}

	/**
	 * Placeholder for interface compliance. GF uses its own filter signature.
	 *
	 * @param mixed $form_or_context Form or context data (passed through unchanged).
	 * @return mixed
	 */
	public function populate_fields( $form_or_context ) {
		return $form_or_context;
	}

	/**
	 * Write the attribution to the entry as soon as it exists (`gform_entry_created`), so the merge tags of
	 * its notifications and confirmation find it. The lead itself is logged by `on_submission()`.
	 *
	 * @param array $entry Entry data.
	 * @param array $form  Form object.
	 */
	public function on_entry_created( $entry, $form ) {
		if ( ! is_array( $entry ) || empty( $entry['id'] ) || ! is_array( $form ) ) {
			return;
		}

		$payload = $this->submission_payload( $entry, $form );
		if ( empty( $payload ) ) {
			return;
		}

		// The two IDs come from `log_submission()`, never from the visitor's cookie.
		$meta = array_diff_key( $this->without_derived_keys( $payload ), array_flip( self::ID_KEYS ) );
		foreach ( $meta as $key => $value ) {
			\gform_add_meta( $entry['id'], $this->get_field_name( $key ), $value );
		}
		$this->written_payloads[ (string) $entry['id'] ] = $payload;
	}

	/**
	 * Handle form submission: log the lead, and write what the entry meta still lacks.
	 *
	 * @param array $arg1 Entry data.
	 * @param array $arg2 Form object.
	 */
	public function on_submission( $arg1, $arg2 ) {
		$entry = $arg1;
		$form  = $arg2;

		$entry_id = (string) ( $entry['id'] ?? '' );
		$written  = $this->written_payloads[ $entry_id ] ?? array();
		$payload  = ! empty( $written ) ? $written : $this->submission_payload( $entry, $form );
		if ( empty( $payload ) ) {
			return;
		}

		// Log first: the entry meta carries the IDs it returns. A repeat of the same entry writes
		// only the IDs the entry lacks (the first call wrote the rest, or died before it could).
		$logged = $this->log_submission( 'gravityforms', $form['id'], $payload, $this->extract_identity_from_entry( $entry, $form ), $entry['id'] ?? null );
		$meta   = $this->entry_meta_to_write(
			$logged,
			$payload,
			static function ( $meta_key ) use ( $entry ) {
				return '' !== (string) \gform_get_meta( $entry['id'], $meta_key );
			}
		);

		if ( ! empty( $written ) ) {
			$meta = array_intersect_key( $meta, array_flip( self::ID_KEYS ) );
		}

		foreach ( $meta as $key => $value ) {
			\gform_add_meta( $entry['id'], $this->get_field_name( $key ), $value );
		}
	}

	/**
	 * Attribution to store for an entry, with both channel labels; empty when nothing may be stored.
	 *
	 * @param array $entry Entry data.
	 * @param array $form  Form object.
	 * @return array
	 */
	private function submission_payload( $entry, $form ): array {
		// Submission-time consent is authoritative for both provider and legacy modes.
		if ( ! $this->should_populate() || ( Consent::is_required() && ! Consent::marketing_allowed() ) ) {
			return array();
		}

		if ( null !== $this->settings_tab && ! $this->settings_tab->is_enabled( absint( $form['id'] ), $form ) ) {
			return array();
		}

		$payload = $this->get_attribution_payload();
		if ( empty( $payload ) ) {
			return array();
		}

		// Server-side channel fallback when JS attribution was unavailable.
		if ( empty( $payload['ft_channel'] ) ) {
			$payload['ft_channel'] = $this->resolve_channel_fallback( $payload );
		}

		$payload['ft_channel'] = (string) apply_filters(
			'clicutcl_gf_channel_label',
			$payload['ft_channel'],
			$payload,
			$entry,
			$form
		);

		if ( '' === $payload['ft_channel'] ) {
			$payload['ft_channel'] = 'Unknown';
		}

		if ( empty( $payload['lt_channel'] ) ) {
			$payload['lt_channel'] = $this->last_touch_channel_fallback( $payload );
		}

		$payload['lt_channel'] = (string) apply_filters(
			'clicutcl_gf_channel_label',
			$payload['lt_channel'],
			$payload,
			$entry,
			$form
		);

		if ( '' === $payload['lt_channel'] ) {
			$payload['lt_channel'] = 'Unknown';
		}

		return $payload;
	}

	/**
	 * Last-touch channel for a cookie without `lt_channel`.
	 *
	 * The `lt_*` keys decide, as on every other adapter. Unprefixed click IDs are read only when the
	 * last touch leaves the network open and the cookie has no click ID of either touch: a cookie
	 * restored from a cross-domain token alone, or written before the prefixed click IDs, cannot say
	 * which touch an ID belongs to. Such an ID may be older than the last touch. A payload with no
	 * `lt_*` value at all records a single touch, which is then also the last one.
	 *
	 * @param array $payload Attribution cookie payload.
	 * @return string Channel label.
	 */
	private function last_touch_channel_fallback( array $payload ): string {
		$has_last_touch = false;
		foreach ( $payload as $key => $value ) {
			if ( 0 === strpos( (string) $key, 'lt_' ) && ! empty( $value ) ) {
				$has_last_touch = true;
				break;
			}
		}
		if ( ! $has_last_touch ) {
			return $this->resolve_channel_fallback( $payload );
		}

		$channel = parent::submission_channel( $payload );
		if ( ! in_array( $channel, array( 'Unknown', 'Paid Search', 'Paid Social' ), true ) ) {
			return $channel;
		}
		foreach ( Attribution_Provider::get_click_id_fields() as $field ) {
			if ( ! empty( $payload[ 'ft_' . $field ] ) || ! empty( $payload[ 'lt_' . $field ] ) ) {
				return $channel;
			}
		}

		return $this->resolve_channel_fallback( $this->last_touch_signals( $payload ) );
	}

	/**
	 * Unprefixed signals of a payload with the source and medium of its last touch. When the last touch
	 * names an unpaid medium, an ad click ID came with an earlier touch; Mailchimp IDs mark email and stay.
	 *
	 * @param array $payload Attribution cookie payload.
	 * @return array Resolver payload without `ft_*` / `lt_*` keys.
	 */
	private function last_touch_signals( array $payload ): array {
		$source = (string) ( $payload['lt_source'] ?? '' );
		$medium = (string) ( $payload['lt_medium'] ?? '' );

		$signals = array();
		foreach ( $payload as $key => $value ) {
			if ( 1 !== preg_match( '/^[fl]t_/', (string) $key ) ) {
				$signals[ $key ] = $value;
			}
		}
		if ( in_array( strtolower( trim( $medium ) ), self::UNPAID_MEDIUMS, true ) ) {
			$signals = array_intersect_key( $signals, array_flip( array( 'mc_cid', 'mc_eid' ) ) );
		}

		if ( '' !== $source || '' !== $medium ) {
			$signals['utm_source'] = $source;
			$signals['utm_medium'] = $medium;
		}

		return $signals;
	}

	/**
	 * Backward-compat shim: delegates to the extracted Gf_Channel_Resolver.
	 *
	 * Kept public so any external code that called the previous method still
	 * works. New code should depend on `Gf_Channel_Resolver` directly.
	 *
	 * @param array $payload Attribution payload.
	 * @return string Channel label.
	 */
	public function resolve_channel_fallback( array $payload ): string {
		$current_host = '';
		if ( isset( $_SERVER['HTTP_HOST'] ) ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitised below.
			$current_host = sanitize_text_field( wp_unslash( (string) $_SERVER['HTTP_HOST'] ) );
		}
		return $this->get_channel_resolver()->resolve( $payload, '', $current_host );
	}

	/**
	 * Extract email/phone candidates from a Gravity entry using field metadata.
	 *
	 * @param array $entry Entry data.
	 * @param array $form  Form object.
	 * @return array
	 */
	private function extract_identity_from_entry( $entry, $form ) {
		if ( ! is_array( $entry ) || ! is_array( $form ) || empty( $form['fields'] ) || ! is_array( $form['fields'] ) ) {
			return array();
		}

		$identity = array();

		foreach ( $form['fields'] as $field ) {
			if ( ! is_object( $field ) ) {
				continue;
			}

			$field_id = isset( $field->id ) ? (string) $field->id : '';
			if ( '' === $field_id || ! isset( $entry[ $field_id ] ) || ! is_scalar( $entry[ $field_id ] ) ) {
				continue;
			}

			$value = trim( (string) $entry[ $field_id ] );
			if ( '' === $value ) {
				continue;
			}

			$type = '';
			if ( method_exists( $field, 'get_input_type' ) ) {
				$type = sanitize_key( (string) $field->get_input_type() );
			}
			if ( '' === $type && isset( $field->type ) ) {
				$type = sanitize_key( (string) $field->type );
			}

			$label = '';
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- GF core property.
			if ( isset( $field->adminLabel ) && is_scalar( $field->adminLabel ) ) {
				// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- GF core property.
				$label = strtolower( (string) $field->adminLabel );
			} elseif ( isset( $field->label ) && is_scalar( $field->label ) ) {
				$label = strtolower( (string) $field->label );
			}

			if ( empty( $identity['email'] ) && ( 'email' === $type || false !== strpos( $label, 'email' ) ) && is_email( $value ) ) {
				$identity['email'] = sanitize_email( $value );
			}

			if ( empty( $identity['phone'] ) && ( 'phone' === $type || $this->is_phone_candidate( $label, $value ) ) ) {
				$identity['phone'] = sanitize_text_field( $value );
			}
		}

		return $identity;
	}

	/**
	 * Remove ClickTrail attribution fields from editable entry meta boxes.
	 *
	 * @param array $meta_boxes Registered meta box definitions.
	 * @param array $form       Current form object (unused).
	 * @param array $entry      Current entry object (unused).
	 * @return array
	 */
	public function exclude_fields_from_edit( $meta_boxes, $form, $entry ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		if ( ! is_array( $meta_boxes ) ) {
			return $meta_boxes;
		}

		$prefix = $this->field_prefix;

		foreach ( $meta_boxes as $box_key => $meta_box ) {
			if ( ! is_array( $meta_box ) || empty( $meta_box['fields'] ) || ! is_array( $meta_box['fields'] ) ) {
				continue;
			}

			$filtered = array();
			foreach ( $meta_box['fields'] as $field ) {
				if ( is_array( $field ) && isset( $field['meta_key'] ) && 0 === strpos( (string) $field['meta_key'], $prefix ) ) {
					continue;
				}
				$filtered[] = $field;
			}

			$meta_boxes[ $box_key ]['fields'] = $filtered;
		}

		return $meta_boxes;
	}

	/**
	 * Restore any ct_* entry meta cleared during a manual entry edit.
	 *
	 * @param array $form           Current form object (unused).
	 * @param int   $entry_id       Entry ID.
	 * @param array $original_entry Entry state before the update.
	 */
	public function restore_tracking_meta_after_edit( $form, $entry_id, $original_entry ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed
		// Do not restore attribution after consent is withdrawn.
		if ( ! $this->should_populate() || ( Consent::is_required() && ! Consent::marketing_allowed() ) ) {
			return;
		}

		if ( ! is_array( $original_entry ) ) {
			return;
		}

		foreach ( $this->tracking_meta_keys() as $key ) {
			$meta_key = $this->get_field_name( $key );

			if ( ! isset( $original_entry[ $meta_key ] ) || '' === (string) $original_entry[ $meta_key ] ) {
				continue;
			}

			$current = \gform_get_meta( $entry_id, $meta_key );
			if ( '' === (string) $current || null === $current ) {
				\gform_update_meta( $entry_id, $meta_key, $original_entry[ $meta_key ] );
			}
		}
	}
}
