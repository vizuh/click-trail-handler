<?php
/**
 * JetFormBuilder Adapter
 *
 * @package ClickTrail
 */

namespace CLICUTCL\Integrations\Forms;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class JetFormBuilder_Adapter
 *
 * A JetFormBuilder field is ClickTrail's when its Form field name is exactly `ct_<key>` for a key in
 * `Attribution_Provider::get_field_mapping()` (a Hidden field is the usual choice). The adapter fills
 * those fields from the submit-time cookie after JetFormBuilder has parsed and validated the request
 * and before any form action runs, so the email, the Save Form Record row and every other action get
 * the same value. Rendered HTML is never filled by ClickTrail (#152).
 *
 * The submission is logged once: with the record ID when the form has the Save Form Record action,
 * otherwise (best-effort dedupe) after a successful submission.
 */
class JetFormBuilder_Adapter extends Abstract_Form_Adapter {

	/**
	 * Resolved values of the `ct_*` fields the current submission carried, key (without the prefix)
	 * to value, recorded by `refresh_request()` for the log.
	 *
	 * @var array<string,string>
	 */
	private $refreshed = array();

	/**
	 * Whether Save Form Record reported a record for the current submission, so the `after-send`
	 * fallback does not log the same submission again without the record ID.
	 *
	 * @var bool
	 */
	private $record_seen = false;

	/**
	 * Check if JetFormBuilder is active.
	 *
	 * @return bool
	 */
	public function is_active() {
		return defined( 'JET_FORM_BUILDER_VERSION' ) || function_exists( 'jet_form_builder' );
	}

	/**
	 * Get platform name.
	 *
	 * @return string
	 */
	public function get_platform_name() {
		return 'JetFormBuilder';
	}

	/**
	 * Register hooks.
	 *
	 * Read from JetFormBuilder 3.6.8.4 (`includes/form-handler.php`,
	 * `modules/form-record/action-types/save-record.php`, `modules/block-parsers/parser-context.php`):
	 *
	 * - `jet-form-builder/form-handler/before-send( $handler )` runs in `send_form()` once the request is
	 *   parsed and validated (spam and captcha checks run inside that parse) and before
	 *   `Default_Process_Event` executes the form actions; values set here with
	 *   `jet_fb_context()->update_request()` are what the actions receive.
	 * - `jet-form-builder/form-record/save-record-action( $record_id, $request )` fires inside the Save
	 *   Form Record action, which runs on `Default_Required_Event` in `send_response()`, for failed
	 *   submissions too; `on_record_saved()` therefore checks the handler's `is_success`.
	 * - `jet-form-builder/form-handler/after-send( $handler, $is_success )` fires at the end of
	 *   `send_response()` for every outcome; it logs only a success that Save Form Record did not report.
	 */
	public function register_hooks() {
		add_action( 'jet-form-builder/form-handler/before-send', array( $this, 'refresh_request' ), 10, 1 );
		add_action( 'jet-form-builder/form-record/save-record-action', array( $this, 'on_record_saved' ), 10, 2 );
		add_action( 'jet-form-builder/form-handler/after-send', array( $this, 'on_submission' ), 10, 2 );
	}

	/**
	 * Interface compliance: ClickTrail fills no JetFormBuilder field at render, so the render rule
	 * (empty server-side values, #152) holds. A Hidden field whose own value source (query variable,
	 * shortcode, post or user meta) is set still renders that value; see INTEGRATIONS.md.
	 *
	 * @param mixed $form_or_context Form or context passed through unchanged.
	 * @return mixed
	 */
	public function populate_fields( $form_or_context ) {
		return $form_or_context;
	}

	/**
	 * The request context of the submission being handled, or null when JetFormBuilder is not loaded.
	 *
	 * @return object|null `Jet_Form_Builder\Request\Parser_Context`.
	 */
	protected function context() {
		return function_exists( 'jet_fb_context' ) ? jet_fb_context() : null;
	}

	/**
	 * Resolve the `ct_*` fields of the submission at submit time (#152).
	 *
	 * Readable cookie: authoritative, keys it lacks are blanked. No cookie: the posted value survives
	 * only with the `ct_fill_source=js` marker. Consent blocked: every `ct_*` field blanked. Only fields
	 * the form defines are touched and none is added. The marker is not a form field, so JetFormBuilder
	 * never passes it to an action or the record.
	 *
	 * @param mixed $handler `Jet_Form_Builder\Form_Handler` (unused; the context holds the request).
	 * @return void
	 */
	public function refresh_request( $handler = null ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		$this->refreshed   = array();
		$this->record_seen = false;

		$context = $this->context();
		if ( ! is_object( $context ) || ! method_exists( $context, 'iterate_fields_types' ) ) {
			return;
		}

		$names  = array();
		$posted = array();
		foreach ( $context->iterate_fields_types() as $name => $type ) {
			$key = is_string( $name ) ? $this->mapped_key( $name ) : null;
			if ( null === $key ) {
				continue;
			}
			$names[ $name ] = $key;
			$posted[ $key ] = $context->get_value( $name );
		}
		if ( empty( $names ) ) {
			return;
		}

		$marker   = $this->has_fill_marker( $context->get_request( self::FILL_MARKER_FIELD ) );
		$resolved = $this->resolve_submitted_attribution( $posted, $marker );
		foreach ( $names as $name => $key ) {
			$context->update_request( $resolved[ $key ], $name );
			if ( '' !== $resolved[ $key ] ) {
				$this->refreshed[ $key ] = $resolved[ $key ];
			}
		}
	}

	/**
	 * Log a successful submission with its Save Form Record ID (exact dedupe).
	 *
	 * The record ID is not known before the actions run, so ClickTrail's IDs are not written to the
	 * record; they are in `clicutcl_events` and in `clicutcl_form_submission_logged` (entry ID = record ID).
	 *
	 * @param mixed $record_id Record ID.
	 * @param mixed $request   Resolved request (field name to value).
	 * @return void
	 */
	public function on_record_saved( $record_id, $request = array() ) {
		if ( ! $this->submission_succeeded() ) {
			return;
		}

		$this->record_seen = true;
		$this->log( is_array( $request ) ? $request : array(), is_scalar( $record_id ) ? absint( $record_id ) : 0 );
	}

	/**
	 * Fallback log for a successful submission without Save Form Record (best-effort dedupe).
	 *
	 * @param mixed $arg1 `Jet_Form_Builder\Form_Handler`.
	 * @param mixed $arg2 Whether the submission succeeded.
	 * @return void
	 */
	public function on_submission( $arg1, $arg2 = false ) {
		$record_seen       = $this->record_seen;
		$this->record_seen = false;

		if ( true !== $arg2 || $record_seen ) {
			$this->refreshed = array();
			return;
		}

		$context = $this->context();
		$request = is_object( $context ) && method_exists( $context, 'resolve_request' ) ? $context->resolve_request() : array();
		$this->log( is_array( $request ) ? $request : array(), 0 );
		$this->refreshed = array();
	}

	/**
	 * Whether the submission being handled has succeeded so far (`Form_Handler::$is_success`).
	 *
	 * @return bool
	 */
	protected function submission_succeeded() {
		if ( ! function_exists( 'jet_fb_handler' ) ) {
			return false;
		}

		$handler = jet_fb_handler();
		return is_object( $handler ) && isset( $handler->is_success ) && true === $handler->is_success;
	}

	/**
	 * Form ID of the submission being handled.
	 *
	 * @return int
	 */
	protected function form_id() {
		if ( ! function_exists( 'jet_fb_handler' ) ) {
			return 0;
		}

		$handler = jet_fb_handler();
		return is_object( $handler ) && method_exists( $handler, 'get_form_id' ) ? absint( $handler->get_form_id() ) : 0;
	}

	/**
	 * Log the consented cookie payload overlaid by the refreshed `ct_*` values.
	 *
	 * @param array $request  Submitted values, for identity candidates.
	 * @param int   $entry_id Record ID, 0 when none.
	 * @return void
	 */
	private function log( array $request, $entry_id ) {
		if ( ! $this->refresh_allowed() ) {
			return;
		}

		$payload     = $this->get_attribution_payload();
		$attribution = is_array( $payload ) ? $payload : array();
		foreach ( $this->refreshed as $key => $value ) {
			$attribution[ $key ] = $value;
		}

		if ( empty( $attribution ) ) {
			return;
		}

		$this->log_submission( 'jetformbuilder', $this->form_id(), $attribution, $request, $entry_id );
	}
}
