<?php
/**
 * Kadence Blocks Forms Adapter
 *
 * @package ClickTrail
 */

namespace CLICUTCL\Integrations\Forms;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Kadence_Forms_Adapter
 *
 * Kadence Blocks Advanced Form (the `kadence_form` post type, submitted through admin-ajax
 * `kb_process_advanced_form_submit`). A field is ClickTrail's when its Field Name is exactly
 * `ct_<key>` for a key in `Attribution_Provider::get_field_mapping()`; a Hidden field is the usual
 * choice. The adapter fills those fields from the submit-time cookie in the processed field list
 * Kadence mails, and logs the submission to ClickTrail's own events table. Kadence Blocks (free) has
 * no entry storage and no entry ID, so dedupe is best-effort.
 *
 * The older Form block (`kadence/form`) mails before its only hook and is not supported.
 */
class Kadence_Forms_Adapter extends Abstract_Form_Adapter {

	/**
	 * Resolved values of the `ct_*` fields the current submission carried, key (without the prefix)
	 * to value, recorded by `refresh_processed_fields()` for `on_submission()`.
	 *
	 * @var array<string,string>
	 */
	private $refreshed = array();

	/**
	 * Check if Kadence Blocks is active.
	 *
	 * @return bool
	 */
	public function is_active() {
		return defined( 'KADENCE_BLOCKS_VERSION' ) || class_exists( 'KB_Ajax_Advanced_Form' );
	}

	/**
	 * Get platform name.
	 *
	 * @return string
	 */
	public function get_platform_name() {
		return 'Kadence Blocks Forms';
	}

	/**
	 * Register hooks.
	 *
	 * Read from Kadence Blocks 3.9.3 (`includes/advanced-form/advanced-form-ajax.php`, `process_ajax()`):
	 * the filter `kadence_blocks_advanced_form_processed_fields( $processed_fields )` runs after the
	 * captcha check and field validation and before the submission action and the form actions (email,
	 * redirect, MailerLite, FluentCRM), so a value set there is the one they use; the action
	 * `kadence_blocks_advanced_form_submission( $form_args, $processed_fields, $post_id )` runs right
	 * after it unless `kadence_blocks_advanced_form_submission_reject` rejected the submission.
	 */
	public function register_hooks() {
		add_filter( 'kadence_blocks_advanced_form_processed_fields', array( $this, 'refresh_processed_fields' ), 10, 1 );
		add_action( 'kadence_blocks_advanced_form_submission', array( $this, 'on_submission' ), 10, 3 );
	}

	/**
	 * Interface compliance: ClickTrail fills no Kadence field at render, so the render rule (empty
	 * server-side values, #152) holds. A Hidden field whose own default comes from a query parameter
	 * or a shortcode still renders that value; see INTEGRATIONS.md.
	 *
	 * @param mixed $form_or_context Form or context passed through unchanged.
	 * @return mixed
	 */
	public function populate_fields( $form_or_context ) {
		return $form_or_context;
	}

	/**
	 * Resolve the `ct_*` fields of the submission at submit time (#152).
	 *
	 * Kadence leaves a field posted empty out of `$processed_fields`, so every `ct_*` field the form
	 * defines and the list lacks is added back (value from the cookie, or blank). Readable cookie:
	 * authoritative, keys it lacks are blanked. No cookie: the posted value survives only with the
	 * `ct_fill_source=js` marker. Consent blocked: every `ct_*` entry blank. The marker is not a form
	 * field, so Kadence never lists or mails it.
	 *
	 * @param mixed $processed_fields List of `label`, `type`, `required`, `value`, `uniqueID`, `name`, `file_name`.
	 * @return mixed
	 */
	public function refresh_processed_fields( $processed_fields ) {
		$this->refreshed = array();

		if ( ! is_array( $processed_fields ) ) {
			return $processed_fields;
		}

		$posted  = array();
		$indexes = array();
		foreach ( $processed_fields as $index => $field ) {
			$key = is_array( $field ) && isset( $field['name'] ) && is_string( $field['name'] ) ? $this->mapped_key( $field['name'] ) : null;
			if ( null === $key ) {
				continue;
			}
			$indexes[ $index ] = $key;
			$posted[ $key ]    = $field['value'] ?? '';
		}

		$missing = array();
		foreach ( $this->form_fields( $this->posted_form_post_id() ) as $field ) {
			$name = isset( $field['inputName'] ) && is_string( $field['inputName'] ) ? $field['inputName'] : '';
			$key  = $this->mapped_key( $name );
			if ( null !== $key && ! in_array( $key, $indexes, true ) && ! isset( $missing[ $name ] ) ) {
				$missing[ $name ] = $field;
			}
		}

		if ( empty( $indexes ) && empty( $missing ) ) {
			return $processed_fields;
		}

		$resolved = $this->resolve_submitted_attribution( $posted, $this->has_fill_marker( $this->posted_marker() ) );

		foreach ( $indexes as $index => $key ) {
			$processed_fields[ $index ]['value'] = $resolved[ $key ];
			$this->record( $key, $resolved[ $key ] );
		}

		foreach ( $missing as $name => $field ) {
			$key                = $this->mapped_key( $name );
			$processed_fields[] = array(
				'label'     => isset( $field['label'] ) && is_string( $field['label'] ) && '' !== $field['label'] ? wp_strip_all_tags( $field['label'] ) : $name,
				'type'      => isset( $field['type'] ) && is_string( $field['type'] ) ? $field['type'] : 'hidden',
				'required'  => false,
				'value'     => $resolved[ $key ],
				'uniqueID'  => isset( $field['uniqueID'] ) && is_scalar( $field['uniqueID'] ) ? (string) $field['uniqueID'] : '',
				'name'      => $name,
				'file_name' => '',
			);
			$this->record( $key, $resolved[ $key ] );
		}

		return $processed_fields;
	}

	/**
	 * Log the submission (no entry ID: best-effort dedupe).
	 *
	 * ClickTrail's record holds the consented cookie payload overlaid by the refreshed values (what the
	 * mailed `ct_*` fields hold), so a form with no `ct_*` field still gets the full record.
	 *
	 * @param mixed $arg1    `$form_args` (unused).
	 * @param mixed $arg2    `$processed_fields`, for identity candidates.
	 * @param mixed $post_id Form post ID (`kadence_form`).
	 * @return void
	 */
	public function on_submission( $arg1, $arg2 = array(), $post_id = 0 ) {
		$refreshed       = $this->refreshed;
		$this->refreshed = array();

		if ( ! $this->refresh_allowed() ) {
			return;
		}

		$payload     = $this->get_attribution_payload();
		$attribution = is_array( $payload ) ? $payload : array();
		foreach ( $refreshed as $key => $value ) {
			$attribution[ $key ] = $value;
		}

		if ( empty( $attribution ) ) {
			return;
		}

		$form_id = is_scalar( $post_id ) ? absint( $post_id ) : 0;
		$this->log_submission( 'kadence_forms', $form_id, $attribution, $this->identity_input( $arg2 ) );
	}

	/**
	 * Identity candidates from the processed fields.
	 *
	 * Kadence names a field `field<uniqueID>` unless the site sets a Field Name, so the Email and
	 * Telephone field types are passed as `email` / `phone` in addition to the name-to-value pairs.
	 *
	 * @param mixed $processed_fields Processed field list.
	 * @return array
	 */
	private function identity_input( $processed_fields ) {
		$identity = array();
		foreach ( is_array( $processed_fields ) ? $processed_fields : array() as $field ) {
			if ( ! is_array( $field ) || ! isset( $field['name'], $field['value'] ) || ! is_string( $field['name'] ) || ! is_scalar( $field['value'] ) ) {
				continue;
			}
			if ( null !== $this->mapped_key( $field['name'] ) ) {
				continue;
			}
			$identity[ $field['name'] ] = $field['value'];

			$type = $field['type'] ?? '';
			if ( 'email' === $type && ! isset( $identity['email'] ) ) {
				$identity['email'] = $field['value'];
			} elseif ( 'telephone' === $type && ! isset( $identity['phone'] ) ) {
				$identity['phone'] = $field['value'];
			}
		}

		return $identity;
	}

	/**
	 * Record a non-empty refreshed value for the log.
	 *
	 * @param string $key   Attribution key.
	 * @param string $value Resolved value.
	 * @return void
	 */
	private function record( $key, $value ) {
		if ( '' !== $value ) {
			$this->refreshed[ $key ] = $value;
		}
	}

	/**
	 * Form post ID Kadence is handling (`_kb_adv_form_post_id`), 0 when absent.
	 *
	 * @return int
	 */
	protected function posted_form_post_id() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Read inside Kadence's own submit handler, which applies its (optional) nonce check.
		return isset( $_POST['_kb_adv_form_post_id'] ) && is_scalar( $_POST['_kb_adv_form_post_id'] ) ? absint( wp_unslash( $_POST['_kb_adv_form_post_id'] ) ) : 0;
	}

	/**
	 * Posted `ct_fill_source` value, null when absent.
	 *
	 * @return string|null
	 */
	protected function posted_marker() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Read inside Kadence's own submit handler; only compared with `js`.
		return isset( $_POST[ self::FILL_MARKER_FIELD ] ) && is_scalar( $_POST[ self::FILL_MARKER_FIELD ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::FILL_MARKER_FIELD ] ) ) : null;
	}

	/**
	 * Field block attributes of an Advanced Form, each with its `type`.
	 *
	 * Mirrors Kadence's own form lookup (`get_form()` / `recursively_parse_blocks()`): the
	 * `kadence_form` post's first block must be `kadence/advanced-form`; every leaf block named
	 * `kadence/advanced-form-<type>` except the submit button is a field.
	 *
	 * @param int $post_id Form post ID.
	 * @return array<int,array<string,mixed>>
	 */
	protected function form_fields( $post_id ) {
		if ( $post_id < 1 || ! function_exists( 'get_post' ) || ! function_exists( 'parse_blocks' ) ) {
			return array();
		}

		$post = get_post( $post_id );
		if ( ! is_object( $post ) || ! isset( $post->post_type, $post->post_content ) || 'kadence_form' !== $post->post_type ) {
			return array();
		}

		$blocks = parse_blocks( (string) $post->post_content );
		if ( ! is_array( $blocks ) || ! isset( $blocks[0]['blockName'] ) || 'kadence/advanced-form' !== $blocks[0]['blockName'] || empty( $blocks[0]['innerBlocks'] ) || ! is_array( $blocks[0]['innerBlocks'] ) ) {
			return array();
		}

		$fields = array();
		$this->collect_fields( $blocks[0]['innerBlocks'], $fields );

		return $fields;
	}

	/**
	 * Walk inner blocks and collect field leaf blocks.
	 *
	 * @param array $blocks Parsed blocks.
	 * @param array $fields Collected fields (by reference).
	 * @return void
	 */
	private function collect_fields( array $blocks, array &$fields ) {
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) || ! isset( $block['blockName'] ) || ! is_string( $block['blockName'] ) ) {
				continue;
			}
			if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
				$this->collect_fields( $block['innerBlocks'], $fields );
				continue;
			}
			if ( 'kadence/advanced-form-submit' === $block['blockName'] || 0 !== strpos( $block['blockName'], 'kadence/advanced-form-' ) ) {
				continue;
			}
			$attrs    = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();
			$fields[] = array_merge( $attrs, array( 'type' => substr( $block['blockName'], strlen( 'kadence/advanced-form-' ) ) ) );
		}
	}
}
