<?php
/**
 * One-click ct_* field setup for Gravity Forms, WPForms, Formidable and Forminator (#247).
 *
 * These builders only carry attribution into an entry when the form has fields marked with a
 * ClickTrail key. Connect adds the missing fields of a fixed standard set to one form, through
 * the builder's own API, and never touches another form. "Already present" uses each adapter's
 * own marker rule (`marked_keys()`), so Connect, the submit-time fill and the Conflict Scan agree.
 *
 * Inserted fields carry no value: they render empty (cached HTML stays visitor-neutral, #152) and
 * the existing adapters fill them from the attribution cookie at submit. Nothing is stored about
 * which forms were connected; the state is read from the form's fields on every request.
 *
 * @package ClickTrail
 */

namespace CLICUTCL\Admin;

use CLICUTCL\Integrations\Forms\Formidable_Adapter;
use CLICUTCL\Integrations\Forms\Forminator_Adapter;
use CLICUTCL\Integrations\Forms\Gf_Form_Settings_Tab;
use CLICUTCL\Integrations\Forms\Gravity_Forms_Adapter;
use CLICUTCL\Integrations\Forms\WPForms_Adapter;
use CLICUTCL\Settings\Attribution_Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Form_Field_Connector
 */
class Form_Field_Connector {

	/**
	 * Standard field set Connect adds, as unprefixed keys of `Attribution_Provider::get_field_mapping()`.
	 *
	 * @var string[]
	 */
	public const STANDARD_KEYS = array(
		'ft_source',
		'ft_medium',
		'ft_campaign',
		'ft_channel',
		'lt_source',
		'lt_medium',
		'lt_campaign',
		'lt_channel',
		'gclid',
		'fbclid',
		'msclkid',
	);

	/**
	 * Builders Connect supports.
	 *
	 * @var string[]
	 */
	public const BUILDERS = array( 'gravity', 'wpforms', 'formidable', 'forminator' );

	/**
	 * Forms of every active builder with their connection state, grouped by builder.
	 *
	 * @return array<int,array<string,mixed>> Each group: `builder`, `label`, `can_connect`, `note`, `forms`.
	 */
	public function list_forms(): array {
		$groups = array();
		foreach ( self::BUILDERS as $builder ) {
			if ( ! $this->is_available( $builder ) ) {
				continue;
			}

			$manual = 'wpforms' === $builder && ! $this->wpforms_is_pro();
			$forms  = array();
			foreach ( $this->forms_of( $builder ) as $form_id => $title ) {
				$present = $this->present_keys( $builder, $form_id );
				if ( null === $present ) {
					continue;
				}
				$forms[] = $this->describe( $form_id, $title, $present );
			}

			$groups[] = array(
				'builder'     => $builder,
				'label'       => $this->builder_label( $builder ),
				'can_connect' => ! $manual,
				'note'        => $manual ? $this->wpforms_lite_steps() : '',
				'forms'       => $forms,
			);
		}

		return $groups;
	}

	/**
	 * Add the missing standard fields to one form.
	 *
	 * The form is read again right before the write, so a field added by hand since the list was
	 * loaded is respected.
	 *
	 * @param string $builder Builder slug from `BUILDERS`.
	 * @param int    $form_id Form ID.
	 * @return array<string,mixed> `status` (connected, already_connected, partial, manual, error), `added`, `failed`, `missing`, `message`, `notes`.
	 */
	public function connect( string $builder, int $form_id ): array {
		if ( ! in_array( $builder, self::BUILDERS, true ) || $form_id < 1 || ! $this->is_available( $builder ) ) {
			return $this->result( 'error', array(), array(), array(), __( 'This form builder is not active.', 'click-trail-handler' ) );
		}

		if ( 'wpforms' === $builder && ! $this->wpforms_is_pro() ) {
			// The Hidden field is a Pro field: WPForms Lite never renders it, and a visible text field is worse than none.
			return $this->result( 'manual', array(), array(), array(), $this->wpforms_lite_steps() );
		}

		$present = $this->present_keys( $builder, $form_id );
		if ( null === $present ) {
			return $this->result( 'error', array(), array(), array(), __( 'The form could not be read.', 'click-trail-handler' ) );
		}

		$missing = array_values( array_diff( self::STANDARD_KEYS, $present ) );
		if ( array() === $missing ) {
			return $this->result( 'already_connected', array(), array(), array(), __( 'Already connected: this form has every ClickTrail field of the standard set. Nothing was added.', 'click-trail-handler' ) );
		}

		switch ( $builder ) {
			case 'gravity':
				$outcome = $this->insert_gravity( $form_id, $missing );
				break;
			case 'wpforms':
				$outcome = $this->insert_wpforms( $form_id, $missing );
				break;
			case 'formidable':
				$outcome = $this->insert_formidable( $form_id, $missing );
				break;
			default:
				$outcome = $this->insert_forminator( $form_id, $missing );
		}

		$added   = $outcome['added'];
		$failed  = array_values( array_diff( $missing, $added ) );
		$notes   = $outcome['notes'];
		$notes[] = __( 'If this form is open in the form editor, reload the editor before saving it, or the editor will remove the new fields.', 'click-trail-handler' );
		if ( 'gravity' === $builder && ! $this->gravity_tracking_enabled( $form_id ) ) {
			$notes[] = __( 'ClickTrail Attribution Tracking is off in this form\'s Gravity Forms settings, so the fields stay empty until it is turned on.', 'click-trail-handler' );
		}

		if ( array() === $added ) {
			return $this->result(
				'error',
				array(),
				$failed,
				$missing,
				__( 'No field was added.', 'click-trail-handler' ) . ( '' !== $outcome['error'] ? ' ' . $outcome['error'] : '' ),
				$notes
			);
		}

		if ( array() !== $failed ) {
			return $this->result(
				'partial',
				$added,
				$failed,
				$missing,
				sprintf(
					/* translators: 1: number of fields added, 2: comma-separated ClickTrail field names that were not added. */
					__( 'Added %1$d ClickTrail fields; these were not added: %2$s.', 'click-trail-handler' ),
					count( $added ),
					implode( ', ', $this->prefixed( $failed ) )
				) . ( '' !== $outcome['error'] ? ' ' . $outcome['error'] : '' ),
				$notes
			);
		}

		return $this->result(
			'connected',
			$added,
			array(),
			$missing,
			sprintf(
				/* translators: %d: number of fields added. */
				__( 'Connected: added %d hidden ClickTrail fields. They render empty and are filled when the form is submitted.', 'click-trail-handler' ),
				count( $added )
			),
			$notes
		);
	}

	/**
	 * Whether a builder's plugin is active with the API Connect uses.
	 *
	 * @param string $builder Builder slug.
	 * @return bool
	 */
	private function is_available( string $builder ): bool {
		switch ( $builder ) {
			case 'gravity':
				return class_exists( 'GFAPI' ) && class_exists( Gravity_Forms_Adapter::class );
			case 'wpforms':
				return function_exists( 'wpforms' ) && class_exists( WPForms_Adapter::class );
			case 'formidable':
				return class_exists( 'FrmForm' ) && class_exists( 'FrmField' ) && class_exists( 'FrmFieldsHelper' ) && class_exists( Formidable_Adapter::class );
			case 'forminator':
				return class_exists( 'Forminator_API' ) && class_exists( Forminator_Adapter::class );
		}
		return false;
	}

	/**
	 * Builder display name.
	 *
	 * @param string $builder Builder slug.
	 * @return string
	 */
	private function builder_label( string $builder ): string {
		$labels = array(
			'gravity'    => 'Gravity Forms',
			'wpforms'    => 'WPForms',
			'formidable' => 'Formidable Forms',
			'forminator' => 'Forminator',
		);
		return $labels[ $builder ] ?? $builder;
	}

	/**
	 * Published forms of a builder, the same lists the Conflict Scan reads.
	 *
	 * @param string $builder Builder slug.
	 * @return array<int,string> Form ID to title.
	 */
	private function forms_of( string $builder ): array {
		$forms = array();
		switch ( $builder ) {
			case 'gravity':
				$list = \GFAPI::get_forms( true );
				foreach ( is_array( $list ) ? $list : array() as $form ) {
					$id = isset( $form['id'] ) ? (int) $form['id'] : 0;
					if ( $id > 0 ) {
						$forms[ $id ] = isset( $form['title'] ) ? (string) $form['title'] : "Form #{$id}";
					}
				}
				break;
			case 'wpforms':
				$handler = $this->wpforms_handler();
				$list    = $handler ? $handler->get( '', array( 'status' => 'publish' ) ) : array();
				foreach ( is_array( $list ) ? $list : array() as $form ) {
					$id = isset( $form->ID ) ? (int) $form->ID : 0;
					if ( $id > 0 ) {
						$forms[ $id ] = isset( $form->post_title ) ? (string) $form->post_title : "Form #{$id}";
					}
				}
				break;
			case 'formidable':
				$list = method_exists( 'FrmForm', 'get_published_forms' ) ? \FrmForm::get_published_forms() : array();
				foreach ( is_array( $list ) ? $list : array() as $form ) {
					$id = isset( $form->id ) ? (int) $form->id : 0;
					if ( $id > 0 ) {
						$forms[ $id ] = isset( $form->name ) && '' !== (string) $form->name ? (string) $form->name : "Form #{$id}";
					}
				}
				break;
			case 'forminator':
				$list = \Forminator_API::get_forms( null, 1, 100, 'publish' );
				foreach ( is_array( $list ) ? $list : array() as $form ) {
					$id = is_object( $form ) && isset( $form->id ) ? (int) $form->id : 0;
					if ( $id > 0 ) {
						$forms[ $id ] = isset( $form->settings['formName'] ) ? (string) $form->settings['formName'] : "Form #{$id}";
					}
				}
				break;
		}
		return $forms;
	}

	/**
	 * Attribution keys a form already carries, by the builder adapter's own marker rule.
	 *
	 * @param string $builder Builder slug.
	 * @param int    $form_id Form ID.
	 * @return string[]|null Unprefixed keys, or null when the form cannot be read.
	 */
	private function present_keys( string $builder, int $form_id ): ?array {
		$keys = array();
		switch ( $builder ) {
			case 'gravity':
				$form = \GFAPI::get_form( $form_id );
				if ( ! is_array( $form ) ) {
					return null;
				}
				$adapter = new Gravity_Forms_Adapter();
				foreach ( isset( $form['fields'] ) && is_array( $form['fields'] ) ? $form['fields'] : array() as $field ) {
					$keys = array_merge( $keys, $adapter->marked_keys( $field ) );
				}
				break;
			case 'wpforms':
				$data = $this->wpforms_form_data( $form_id );
				if ( null === $data ) {
					return null;
				}
				$adapter = new WPForms_Adapter();
				foreach ( isset( $data['fields'] ) && is_array( $data['fields'] ) ? $data['fields'] : array() as $field ) {
					$keys = array_merge( $keys, $adapter->marked_keys( $field ) );
				}
				break;
			case 'formidable':
				$fields  = \FrmField::get_all_for_form( $form_id );
				$adapter = new Formidable_Adapter();
				foreach ( is_array( $fields ) ? $fields : array() as $field ) {
					$keys = array_merge( $keys, $adapter->marked_keys( $field ) );
				}
				break;
			case 'forminator':
				$fields = $this->forminator_fields( $form_id );
				if ( null === $fields ) {
					return null;
				}
				$adapter = new Forminator_Adapter();
				foreach ( $fields as $settings ) {
					$keys = array_merge( $keys, $adapter->marked_keys( $settings ) );
				}
				break;
		}
		return array_values( array_unique( $keys ) );
	}

	/**
	 * Row for the forms list.
	 *
	 * @param int      $form_id Form ID.
	 * @param string   $title   Form title.
	 * @param string[] $present Keys the form carries.
	 * @return array<string,mixed>
	 */
	private function describe( int $form_id, string $title, array $present ): array {
		$missing = array_values( array_diff( self::STANDARD_KEYS, $present ) );
		if ( array() === $missing ) {
			$state = 'connected';
		} else {
			$state = array() === $present ? 'none' : 'partial';
		}

		return array(
			'id'      => $form_id,
			'title'   => $title,
			'state'   => $state,
			'present' => $this->prefixed( $present ),
			'missing' => $this->prefixed( $missing ),
		);
	}

	/**
	 * Add hidden, dynamically populated `ct_<key>` fields to a Gravity Forms form.
	 *
	 * Source-unverified: Gravity Forms is licensed and was not read. `GFAPI::get_form()`,
	 * `GFAPI::update_form()` and `GF_Fields::create()` are its documented public API; the field
	 * properties are the ones `Gravity_Forms_Adapter` reads (`allowsPrepopulate`, `inputName`).
	 *
	 * @param int      $form_id Form ID.
	 * @param string[] $keys    Keys to add.
	 * @return array{added:string[],notes:string[],error:string}
	 */
	private function insert_gravity( int $form_id, array $keys ): array {
		$form = \GFAPI::get_form( $form_id );
		if ( ! is_array( $form ) || ! class_exists( 'GF_Fields' ) || ! method_exists( 'GF_Fields', 'create' ) ) {
			return $this->outcome( array(), __( 'Gravity Forms did not return the form.', 'click-trail-handler' ) );
		}

		$fields  = isset( $form['fields'] ) && is_array( $form['fields'] ) ? $form['fields'] : array();
		$next_id = 1;
		foreach ( $fields as $field ) {
			$id      = is_object( $field ) && isset( $field->id ) ? (int) $field->id : ( is_array( $field ) && isset( $field['id'] ) ? (int) $field['id'] : 0 );
			$next_id = max( $next_id, $id + 1 );
		}

		foreach ( $keys as $key ) {
			$name     = 'ct_' . $key;
			$fields[] = \GF_Fields::create(
				array(
					'type'              => 'hidden',
					'id'                => $next_id++,
					'formId'            => $form_id,
					'label'             => $name,
					'allowsPrepopulate' => true,
					'inputName'         => $name,
					'defaultValue'      => '',
				)
			);
		}
		$form['fields'] = $fields;

		$result = \GFAPI::update_form( $form, $form_id );
		if ( true !== $result ) {
			$error = is_object( $result ) && method_exists( $result, 'get_error_message' ) ? (string) $result->get_error_message() : '';
			return $this->outcome( array(), '' !== $error ? $error : __( 'Gravity Forms did not save the form.', 'click-trail-handler' ) );
		}

		return $this->outcome( $keys );
	}

	/**
	 * Add Hidden fields with a `ct_<key>` CSS class to a WPForms (Pro) form.
	 *
	 * `WPForms_Form_Handler::update()` checks `edit_form_single` itself and returns false without it.
	 * New field IDs follow `next_field_id()` (above every existing ID and the stored counter) without
	 * its extra write per field.
	 *
	 * @param int      $form_id Form ID.
	 * @param string[] $keys    Keys to add.
	 * @return array{added:string[],notes:string[],error:string}
	 */
	private function insert_wpforms( int $form_id, array $keys ): array {
		$handler = $this->wpforms_handler();
		$data    = $this->wpforms_form_data( $form_id );
		if ( ! $handler || null === $data || ! method_exists( $handler, 'update' ) ) {
			return $this->outcome( array(), __( 'WPForms did not return the form.', 'click-trail-handler' ) );
		}

		$fields  = isset( $data['fields'] ) && is_array( $data['fields'] ) ? $data['fields'] : array();
		$next_id = array() !== $fields ? max( array_map( 'intval', array_keys( $fields ) ) ) + 1 : 0;
		if ( ! empty( $data['field_id'] ) ) {
			$next_id = max( $next_id, absint( $data['field_id'] ) );
		}

		foreach ( $keys as $key ) {
			$name               = 'ct_' . $key;
			$fields[ $next_id ] = array(
				'id'            => (string) $next_id,
				'type'          => 'hidden',
				'label'         => $name,
				'label_hide'    => '1',
				'default_value' => '',
				'css'           => $name,
			);
			++$next_id;
		}
		$data['fields']   = $fields;
		$data['field_id'] = $next_id;
		$data['id']       = $form_id;

		// The builder saves slashed $_POST data; update() unslashes it (or keeps it slashed when form data slashing is on).
		$saved = $handler->update( $form_id, wp_slash( $data ) );
		if ( ! $saved ) {
			return $this->outcome( array(), __( 'WPForms did not save the form (your account may lack permission to edit it).', 'click-trail-handler' ) );
		}

		return $this->outcome( $keys );
	}

	/**
	 * Add Hidden fields whose Field Key is `ct_<key>` to a Formidable form.
	 *
	 * `FrmField::create()` makes the key unique across forms (a second form gets `ct_gclid2`, which the
	 * adapter accepts) and returns false when Formidable refuses the placement.
	 *
	 * @param int      $form_id Form ID.
	 * @param string[] $keys    Keys to add.
	 * @return array{added:string[],notes:string[],error:string}
	 */
	private function insert_formidable( int $form_id, array $keys ): array {
		$added = array();
		foreach ( $keys as $key ) {
			$name                    = 'ct_' . $key;
			$values                  = \FrmFieldsHelper::setup_new_vars( 'hidden', $form_id );
			$values['name']          = $name;
			$values['field_key']     = $name;
			$values['default_value'] = '';
			$values['form_id']       = $form_id;

			$field_id = \FrmField::create( $values );
			if ( ! $field_id ) {
				return $this->outcome( $added, __( 'Formidable refused to add a field to this form.', 'click-trail-handler' ) );
			}
			$added[] = $key;
		}

		return $this->outcome( $added );
	}

	/**
	 * Add Hidden fields with a `ct_<key>` custom CSS class to a Forminator form, in one new row.
	 *
	 * `Forminator_API::add_form_field()` names the field `hidden-<count + 1>`, which can already exist
	 * when a lower-numbered Hidden field was deleted; Connect stops before that collision. The Default
	 * value is an empty Custom value, not Forminator's default `user_ip`.
	 *
	 * @param int      $form_id Form ID.
	 * @param string[] $keys    Keys to add.
	 * @return array{added:string[],notes:string[],error:string}
	 */
	private function insert_forminator( int $form_id, array $keys ): array {
		$fields = $this->forminator_fields( $form_id );
		if ( null === $fields ) {
			return $this->outcome( array(), __( 'Forminator did not return the form.', 'click-trail-handler' ) );
		}

		$ids    = array();
		$hidden = 0;
		foreach ( $fields as $settings ) {
			if ( isset( $settings['element_id'] ) && is_string( $settings['element_id'] ) ) {
				$ids[ $settings['element_id'] ] = true;
			}
			if ( 'hidden' === ( $settings['type'] ?? '' ) ) {
				++$hidden;
			}
		}

		$added   = array();
		$wrapper = null;
		foreach ( $keys as $key ) {
			$next_id = 'hidden-' . ( $hidden + 1 );
			if ( isset( $ids[ $next_id ] ) ) {
				return $this->outcome(
					$added,
					sprintf(
						/* translators: %s: Forminator field ID such as hidden-3. */
						__( 'Forminator would reuse the field ID %s, which this form already has; add the remaining fields by hand.', 'click-trail-handler' ),
						$next_id
					)
				);
			}

			$name   = 'ct_' . $key;
			$result = \Forminator_API::add_form_field(
				$form_id,
				'hidden',
				array(
					'field_label'   => $name,
					'custom-class'  => $name,
					'default_value' => 'custom_value',
					'custom_value'  => '',
				),
				$wrapper
			);
			if ( ! is_string( $result ) || '' === $result ) {
				$error = is_object( $result ) && method_exists( $result, 'get_error_message' ) ? (string) $result->get_error_message() : '';
				return $this->outcome( $added, '' !== $error ? $error : __( 'Forminator did not save the field.', 'click-trail-handler' ) );
			}

			if ( null === $wrapper ) {
				$created = \Forminator_API::get_form_field( $form_id, $result, true );
				$wrapper = is_array( $created ) && ! empty( $created['form_id'] ) && is_string( $created['form_id'] ) ? $created['form_id'] : null;
			}
			$ids[ $result ] = true;
			++$hidden;
			$added[] = $key;
		}

		return $this->outcome( $added );
	}

	/**
	 * Formatted settings of every field of a Forminator form.
	 *
	 * @param int $form_id Form ID.
	 * @return array<int,array>|null Null when the form cannot be read.
	 */
	private function forminator_fields( int $form_id ): ?array {
		$model = \Forminator_API::get_form( $form_id );
		if ( ! is_object( $model ) || ! method_exists( $model, 'get_fields' ) ) {
			return null;
		}

		$fields = array();
		foreach ( (array) $model->get_fields() as $field ) {
			$settings = is_object( $field ) && method_exists( $field, 'to_formatted_array' ) ? $field->to_formatted_array() : null;
			if ( is_array( $settings ) ) {
				$fields[] = $settings;
			}
		}
		return $fields;
	}

	/**
	 * WPForms form handler (`wpforms()->form`).
	 *
	 * @return object|null
	 */
	private function wpforms_handler() {
		$wpforms = wpforms();
		return is_object( $wpforms ) && isset( $wpforms->form ) && is_object( $wpforms->form ) && method_exists( $wpforms->form, 'get' ) ? $wpforms->form : null;
	}

	/**
	 * Decoded form data of a WPForms form.
	 *
	 * @param int $form_id Form ID.
	 * @return array|null
	 */
	private function wpforms_form_data( int $form_id ): ?array {
		$handler = $this->wpforms_handler();
		$data    = $handler ? $handler->get( $form_id, array( 'content_only' => true ) ) : null;
		return is_array( $data ) ? $data : null;
	}

	/**
	 * Whether WPForms runs as Pro, where the Hidden field renders.
	 *
	 * @return bool
	 */
	private function wpforms_is_pro(): bool {
		$wpforms = function_exists( 'wpforms' ) ? wpforms() : null;
		return is_object( $wpforms ) && method_exists( $wpforms, 'is_pro' ) && (bool) $wpforms->is_pro();
	}

	/**
	 * Manual steps for WPForms Lite.
	 *
	 * @return string
	 */
	private function wpforms_lite_steps(): string {
		return __( 'WPForms Lite does not render Hidden fields, so ClickTrail adds nothing here. Add a Single Line Text field per key, set its CSS Classes (Advanced tab) to the key, such as ct_lt_source or ct_gclid, and hide it with your theme\'s CSS. ClickTrail fills it when the form is submitted.', 'click-trail-handler' );
	}

	/**
	 * Whether the per-form Gravity Forms Attribution Tracking switch is on.
	 *
	 * @param int $form_id Form ID.
	 * @return bool
	 */
	private function gravity_tracking_enabled( int $form_id ): bool {
		if ( ! class_exists( Gf_Form_Settings_Tab::class ) || ! class_exists( Attribution_Settings::class ) ) {
			return true;
		}
		$tab = new Gf_Form_Settings_Tab( new Attribution_Settings() );
		return $tab->is_enabled( $form_id );
	}

	/**
	 * `ct_`-prefixed names.
	 *
	 * @param string[] $keys Unprefixed keys.
	 * @return string[]
	 */
	private function prefixed( array $keys ): array {
		return array_values( array_map( static fn( $key ) => 'ct_' . $key, $keys ) );
	}

	/**
	 * Insert outcome.
	 *
	 * @param string[] $added Keys added.
	 * @param string   $error Reason the rest were not added.
	 * @param string[] $notes Extra notes.
	 * @return array{added:string[],notes:string[],error:string}
	 */
	private function outcome( array $added, string $error = '', array $notes = array() ): array {
		return array(
			'added' => $added,
			'notes' => $notes,
			'error' => $error,
		);
	}

	/**
	 * Connect result.
	 *
	 * @param string   $status  Status.
	 * @param string[] $added   Keys added.
	 * @param string[] $failed  Keys not added.
	 * @param string[] $missing Keys that were missing before Connect.
	 * @param string   $message Message for the operator.
	 * @param string[] $notes   Extra notes.
	 * @return array<string,mixed>
	 */
	private function result( string $status, array $added, array $failed, array $missing, string $message, array $notes = array() ): array {
		return array(
			'status'  => $status,
			'added'   => $this->prefixed( $added ),
			'failed'  => $this->prefixed( $failed ),
			'missing' => $this->prefixed( $missing ),
			'message' => $message,
			'notes'   => array_values( $notes ),
		);
	}
}
