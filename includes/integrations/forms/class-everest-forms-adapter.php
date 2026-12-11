<?php
/**
 * Everest Forms Adapter
 *
 * @package ClickTrail
 */

namespace CLICUTCL\Integrations\Forms;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Everest_Forms_Adapter
 *
 * Everest Forms posts every field as `everest_forms[form_fields][<field id>]`, so no input carries a
 * `ct_*` name and the browser Injector never fills one. A Hidden field is ClickTrail's when its label is
 * exactly `ct_<key>` or its CSS Classes option carries a `ct_<key>` token, for a key in
 * `Attribution_Provider::get_field_mapping()`. Its meta key is not a marker: Everest appends a random
 * suffix to it and the builder renders it read-only. The submit-time rule is the cookie sent with the
 * submit, or blank. Hooks and storage verified against the Everest Forms 3.6.7 (free) source.
 */
class Everest_Forms_Adapter extends Abstract_Form_Adapter {

	/**
	 * Everest entry meta table, without the WordPress table prefix (`EVF_Install::get_schema()`).
	 *
	 * @var string
	 */
	const ENTRY_META_TABLE = 'evf_entrymeta';

	/**
	 * Check if Everest Forms is active.
	 *
	 * @return bool
	 */
	public function is_active() {
		return defined( 'EVF_VERSION' ) || class_exists( 'EverestForms' );
	}

	/**
	 * Get platform name.
	 *
	 * @return string
	 */
	public function get_platform_name() {
		return 'Everest Forms';
	}

	/**
	 * Register hooks.
	 *
	 * Both submit paths (`EVF_Form_Task::listen_task()` on `wp` and the `everest_forms_ajax_submission`
	 * admin-ajax action) run `EVF_Form_Task::do_task()`:
	 *
	 * - `everest_forms_field_properties_hidden` builds a Hidden field's render properties: a marked field is
	 *   rendered empty unless `clicutcl_render_server_attribution_values` opts in (#152).
	 * - `everest_forms_process_filter` runs after validation and formatting and before the entry is saved
	 *   and the email is sent, so the stored entry, the email and ClickTrail's log hold one value.
	 * - `everest_forms_process_complete` runs after the entry is saved and carries the entry ID (empty when
	 *   the form does not store entries).
	 */
	public function register_hooks() {
		add_filter( 'everest_forms_field_properties_hidden', array( $this, 'render_field_properties' ), 20, 3 );
		add_filter( 'everest_forms_process_filter', array( $this, 'refresh_form_fields' ), 10, 3 );
		add_action( 'everest_forms_process_complete', array( $this, 'on_submission' ), 10, 4 );
	}

	/**
	 * Attribution key an Everest field is marked with.
	 *
	 * Only `hidden` fields count. A CSS class token wins over the label; the label must be exactly
	 * `ct_<key>` (`ct_gclid note` is a label, not a marker), and the key must be in `get_field_mapping()`.
	 *
	 * @param mixed $field Everest field settings from the form data (`type`, `label`, `css`).
	 * @return string|null Unprefixed attribution key, or null when the field is not marked.
	 */
	private function field_key_for( $field ) {
		if ( ! is_array( $field ) || 'hidden' !== ( $field['type'] ?? '' ) ) {
			return null;
		}

		if ( ! empty( $field['css'] ) && is_string( $field['css'] ) ) {
			foreach ( preg_split( '/\s+/', trim( $field['css'] ) ) as $token ) {
				$key = $this->mapped_key( $token );
				if ( null !== $key ) {
					return $key;
				}
			}
		}

		return $this->mapped_key( isset( $field['label'] ) && is_string( $field['label'] ) ? trim( $field['label'] ) : '' );
	}

	/**
	 * Whether an Everest field is a ClickTrail attribution field (the rule above, for Diagnostics).
	 *
	 * @param mixed $field Everest field settings (`type`, `label`, `css`).
	 * @return bool
	 */
	public function is_marked_field( $field ) {
		return null !== $this->field_key_for( $field );
	}

	/**
	 * Field ID to attribution key for every marked Hidden field of a form.
	 *
	 * @param mixed $form_data Everest form data (`form_fields` keyed by field ID).
	 * @return array<string,string>
	 */
	private function marked_fields( $form_data ) {
		$fields = is_array( $form_data ) && isset( $form_data['form_fields'] ) && is_array( $form_data['form_fields'] ) ? $form_data['form_fields'] : array();
		$marked = array();

		foreach ( $fields as $field_id => $field ) {
			$key = $this->field_key_for( $field );
			if ( null !== $key ) {
				$marked[ (string) $field_id ] = $key;
			}
		}

		return $marked;
	}

	/**
	 * Whether the request is an admin screen or an entry edit, not a front-end submission.
	 *
	 * Everest submits through admin-ajax.php too, so AJAX requests are front-end. An admin's own cookie must
	 * never fill or be logged for an entry edited on a visitor's behalf (`?edit-entry`).
	 *
	 * @return bool
	 */
	private function is_entry_edit() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only presence check of Everest's own edit flag.
		return isset( $_GET['edit-entry'] ) || ( is_admin() && ! wp_doing_ajax() );
	}

	/**
	 * Render value of a marked Hidden field: empty, or the cookie value when the render filter opts in (#152).
	 *
	 * Everest renders a Hidden field's admin Default Value (through its smart tags); a marked field is
	 * ClickTrail's, so cached HTML never carries a value for it.
	 *
	 * @param mixed $properties Field render properties (`inputs.primary.attr.value`).
	 * @param mixed $field      Field settings.
	 * @param mixed $form_data  Form data (unused).
	 * @return mixed
	 */
	public function render_field_properties( $properties, $field = array(), $form_data = array() ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		$key = $this->field_key_for( $field );
		if ( null === $key || ! is_array( $properties ) || $this->is_entry_edit() ) {
			return $properties;
		}

		$value = '';
		if ( $this->render_server_values_enabled() && $this->refresh_allowed() ) {
			$cookie_value = $this->cookie_value_for( $this->get_field_name( $key ), $this->get_attribution_payload() );
			if ( null !== $cookie_value ) {
				$value = $cookie_value;
			}
		}

		$properties['inputs']['primary']['attr']['value'] = $value;

		return $properties;
	}

	/**
	 * Resolve the marked Hidden fields of a submission about to be stored (#152).
	 *
	 * Runs on `everest_forms_process_filter`, which receives `EVF_Form_Task::$form_fields` (field ID to
	 * `name`, `value`, `id`, `type`, `meta_key`) after validation and formatting and before Everest saves the
	 * entry (one meta row per non-empty value) and sends the email. Readable cookie: authoritative, keys it
	 * lacks are blanked. No cookie: blanked (Everest inputs carry no Injector marker). Consent blocked:
	 * blanked. Only marked fields Everest formatted are rewritten.
	 *
	 * @param mixed $form_fields Formatted fields.
	 * @param mixed $entry       Sanitized submission (unused).
	 * @param mixed $form_data   Form data.
	 * @return mixed
	 */
	public function refresh_form_fields( $form_fields, $entry = array(), $form_data = array() ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		if ( ! is_array( $form_fields ) || $this->is_entry_edit() ) {
			return $form_fields;
		}

		$marked = $this->marked_fields( $form_data );
		if ( empty( $marked ) ) {
			return $form_fields;
		}

		$resolved = $this->resolve_submitted_attribution( array(), false );
		foreach ( $marked as $field_id => $key ) {
			if ( isset( $form_fields[ $field_id ] ) && is_array( $form_fields[ $field_id ] ) ) {
				$form_fields[ $field_id ]['value'] = $resolved[ $key ];
			}
		}

		return $form_fields;
	}

	/**
	 * Interface compliance.
	 *
	 * @param mixed $form_or_context Form or context passed through unchanged.
	 * @return mixed
	 */
	public function populate_fields( $form_or_context ) {
		return $form_or_context;
	}

	/**
	 * Log a completed submission and write ClickTrail's IDs and attribution to the Everest entry meta.
	 *
	 * Skips spam (Akismet/CleanTalk set `evf_spam_status` and Everest still stores the entry) and entry
	 * edits. ClickTrail's own lead carries the full consented cookie payload, overlaid by the refreshed
	 * values of the marked fields, so a form without a marked field is still logged. Without a stored entry
	 * (entries disabled, or `everest_forms_entry_save` returned false) the log uses the best-effort dedupe
	 * key and no meta is written.
	 *
	 * @param mixed $form_fields Formatted fields as stored.
	 * @param mixed $entry       Sanitized submission (`evf_spam_status`).
	 * @param mixed $form_data   Form data (`id`, `form_fields`).
	 * @param mixed $entry_id    Entry ID; empty or a WP_Error when no entry was stored.
	 * @return void
	 */
	public function on_submission( $form_fields, $entry = array(), $form_data = array(), $entry_id = 0 ) {
		if ( ! $this->refresh_allowed() || $this->is_entry_edit() ) {
			return;
		}

		if ( is_array( $entry ) && 'spam' === ( $entry['evf_spam_status'] ?? '' ) ) {
			return;
		}

		$form_id  = is_array( $form_data ) ? absint( $form_data['id'] ?? 0 ) : 0;
		$entry_id = is_scalar( $entry_id ) ? absint( $entry_id ) : 0;

		$payload     = $this->get_attribution_payload();
		$attribution = is_array( $payload ) ? $payload : array();

		$marked = $this->marked_fields( $form_data );
		if ( ! empty( $marked ) ) {
			$resolved = $this->resolve_submitted_attribution( array(), false );
			foreach ( array_unique( $marked ) as $key ) {
				if ( '' !== $resolved[ $key ] ) {
					$attribution[ $key ] = $resolved[ $key ];
				}
			}
		}

		// Log first: the entry meta carries the IDs it returns. A repeat of the same entry writes
		// only the IDs the entry lacks (the first call wrote the rest, or died before it could).
		$logged = $this->log_submission( 'everestforms', $form_id, $attribution, $this->identity_input( $form_fields ), $entry_id );

		if ( $entry_id < 1 || ! $this->entry_meta_table_exists() ) {
			return;
		}

		$meta = $this->entry_meta_to_write(
			$logged,
			$attribution,
			function ( $meta_key ) use ( $entry_id ) {
				return $this->entry_has_meta( $entry_id, $meta_key );
			}
		);

		$this->write_entry_meta( $entry_id, $meta );
	}

	/**
	 * Prefixed entry meta table name.
	 *
	 * @return string
	 */
	private function entry_meta_table() {
		global $wpdb;

		return $wpdb->prefix . self::ENTRY_META_TABLE;
	}

	/**
	 * Whether the Everest entry meta table exists (Everest offers no entry meta API to write through).
	 *
	 * @return bool
	 */
	private function entry_meta_table_exists() {
		global $wpdb;

		$table = $this->entry_meta_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One schema check per stored submission.
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
	}

	/**
	 * Whether an entry already holds a meta row with this key.
	 *
	 * A failed lookup answers "yes", so a repeat never writes a row it cannot rule out.
	 *
	 * @param int    $entry_id Entry ID.
	 * @param string $meta_key Prefixed meta key, e.g. `ct_event_id`.
	 * @return bool
	 */
	private function entry_has_meta( $entry_id, $meta_key ) {
		global $wpdb;

		$table = $this->entry_meta_table();
		$count = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write-if-missing check on a repeat submission.
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$table} WHERE entry_id = %d AND meta_key = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name built from $wpdb->prefix and a constant.
				$entry_id,
				$meta_key
			)
		);

		return null === $count || (int) $count > 0;
	}

	/**
	 * Insert `ct_<key>`, `ct_event_id` and `ct_lead_id` rows into the Everest entry meta table.
	 *
	 * Same three columns Everest writes in `EVF_Form_Task::entry_save()`; the entry caches Everest keeps
	 * are cleared the same way.
	 *
	 * @param int   $entry_id Entry ID.
	 * @param array $meta     Unprefixed key to value.
	 * @return void
	 */
	private function write_entry_meta( $entry_id, array $meta ) {
		global $wpdb;

		$written = false;
		foreach ( $meta as $key => $value ) {
			if ( ! is_scalar( $value ) || '' === (string) $value ) {
				continue;
			}
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Everest has no entry meta API; same insert Everest makes.
				$this->entry_meta_table(),
				array(
					'entry_id'   => $entry_id,
					'meta_key'   => sanitize_key( $this->get_field_name( $key ) ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Everest entry meta column.
					'meta_value' => (string) $value, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Everest entry meta column.
				)
			);
			$written = true;
		}

		if ( $written ) {
			wp_cache_delete( $entry_id, 'evf-entry' );
			wp_cache_delete( $entry_id, 'evf-entrymeta' );
		}
	}

	/**
	 * Email/phone candidates from the formatted fields.
	 *
	 * @param mixed $form_fields Formatted fields (`name`, `value`, `type`).
	 * @return array
	 */
	private function identity_input( $form_fields ) {
		$identity = array();

		foreach ( is_array( $form_fields ) ? $form_fields : array() as $field ) {
			if ( ! is_array( $field ) || ! isset( $field['value'] ) || ! is_scalar( $field['value'] ) ) {
				continue;
			}
			$value = trim( (string) $field['value'] );
			if ( '' === $value ) {
				continue;
			}

			$type = isset( $field['type'] ) ? (string) $field['type'] : '';
			if ( 'email' === $type && empty( $identity['email'] ) ) {
				$identity['email'] = $value;
			} elseif ( 'phone' === $type && empty( $identity['phone'] ) ) {
				$identity['phone'] = $value;
			} else {
				$slug = sanitize_key( isset( $field['name'] ) && is_scalar( $field['name'] ) ? (string) $field['name'] : '' );
				if ( '' !== $slug && ! isset( $identity[ $slug ] ) ) {
					$identity[ $slug ] = $value;
				}
			}
		}

		return $identity;
	}
}
