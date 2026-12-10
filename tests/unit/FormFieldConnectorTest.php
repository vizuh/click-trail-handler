<?php
/**
 * One-click ct_* field setup (#247): connect adds the standard set once, respects hand-added fields,
 * touches no other form, and inserts nothing on WPForms Lite.
 *
 * The builder APIs are stubbed with the shapes read from WPForms Lite 2.0.5.3, Formidable 7.1.1 and
 * Forminator 1.58.6. The Gravity Forms stub follows its public GFAPI / GF_Fields API (not read).
 *
 * @package ClickTrail
 */

// phpcs:disable WordPress.Files.FileName, WordPress.NamingConventions, Squiz.Commenting, Generic.Files.OneObjectStructurePerFile, Squiz.PHP.Eval.Discouraged

declare(strict_types=1);

namespace {
	use CLICUTCL\Admin\Form_Field_Connector;
	use CLICUTCL\Integrations\Forms\Formidable_Adapter;
	use CLICUTCL\Integrations\Forms\Forminator_Adapter;
	use CLICUTCL\Integrations\Forms\Gravity_Forms_Adapter;
	use CLICUTCL\Integrations\Forms\WPForms_Adapter;
	use PHPUnit\Framework\TestCase;

	/**
	 * Class FormFieldConnectorTest
	 *
	 * @runTestsInSeparateProcesses
	 * @preserveGlobalState disabled
	 */
	final class FormFieldConnectorTest extends TestCase {
		private const STANDARD = array( 'ct_ft_source', 'ct_ft_medium', 'ct_ft_campaign', 'ct_ft_channel', 'ct_lt_source', 'ct_lt_medium', 'ct_lt_campaign', 'ct_lt_channel', 'ct_gclid', 'ct_fbclid', 'ct_msclkid' );

		protected function setUp(): void {
			require_once __DIR__ . '/AdminSettingsSaveStubs.php';
			require_once dirname( __DIR__, 2 ) . '/includes/integrations/forms/interface-form-adapter.php';
			require_once dirname( __DIR__, 2 ) . '/includes/integrations/forms/class-abstract-form-adapter.php';
			if ( ! function_exists( 'wp_slash' ) ) {
				function wp_slash( $value ) {
					return $value;
				}
			}
			if ( ! function_exists( 'add_filter' ) ) {
				function add_filter( $hook, $callback, $priority = 10, $args = 1 ) {
					return true;
				}
			}
			if ( ! function_exists( 'esc_url' ) ) {
				function esc_url( $url ) {
					return (string) $url;
				}
			}
			$GLOBALS['clicktrail_test_current_user_can'] = true;
			$GLOBALS['clicktrail_test_nonce_ok']         = true;
			$GLOBALS['ct_frm']                           = array();
			$GLOBALS['ct_frm_creates']                   = 0;
			$GLOBALS['ct_fmn']                           = array();
			$GLOBALS['ct_wpf']                           = array();
			$GLOBALS['ct_wpf_pro']                       = true;
			$GLOBALS['ct_wpf_can']                       = true;
			$GLOBALS['ct_wpf_updates']                   = 0;
			$GLOBALS['ct_gf']                            = array();
			$GLOBALS['ct_gf_updates']                    = 0;
		}

		// --- Builder stubs -------------------------------------------------------------------

		/** Formidable: forms in $GLOBALS['ct_frm'][ form_id ] = list of field objects. */
		private function formidable( array $forms ): void {
			eval(
				'class FrmForm { public static function get_published_forms() { $out = array(); foreach ( array_keys( $GLOBALS["ct_frm"] ) as $id ) { $out[] = (object) array( "id" => $id, "name" => "Frm {$id}" ); } return $out; } }
				class FrmField {
					public static function get_all_for_form( $id ) { return $GLOBALS["ct_frm"][ $id ] ?? array(); }
					public static function create( $values ) {
						++$GLOBALS["ct_frm_creates"];
						if ( ! empty( $GLOBALS["ct_frm_refuse_after"] ) && $GLOBALS["ct_frm_creates"] > $GLOBALS["ct_frm_refuse_after"] ) { return false; }
						$GLOBALS["ct_frm"][ $values["form_id"] ][] = (object) array( "id" => 100 + $GLOBALS["ct_frm_creates"], "type" => $values["type"], "field_key" => $values["field_key"], "name" => $values["name"], "default_value" => $values["default_value"] );
						return 100 + $GLOBALS["ct_frm_creates"];
					}
				}
				class FrmFieldsHelper { public static function setup_new_vars( $type = "", $form_id = "" ) { return array( "type" => $type, "form_id" => $form_id, "name" => "Hidden", "field_key" => "abcde", "default_value" => "", "field_options" => array() ); } }'
			);
			$GLOBALS['ct_frm'] = $forms;
		}

		/** Forminator: $GLOBALS['ct_fmn'][ form_id ] = list of formatted field arrays. */
		private function forminator( array $forms ): void {
			eval(
				'class CtFmnField { public $s; public function __construct( $s ) { $this->s = $s; } public function to_formatted_array() { return $this->s; } }
				class CtFmnModel { public $id; public $settings; public function __construct( $id ) { $this->id = $id; $this->settings = array( "formName" => "Fmn {$id}" ); } public function get_fields() { return array_map( fn( $s ) => new CtFmnField( $s ), $GLOBALS["ct_fmn"][ $this->id ] ); } }
				class Forminator_API {
					public static function get_forms( $ids = null, $page = 1, $per = 10, $status = "" ) { return array_map( fn( $id ) => new CtFmnModel( $id ), array_keys( $GLOBALS["ct_fmn"] ) ); }
					public static function get_form( $id ) { return isset( $GLOBALS["ct_fmn"][ $id ] ) ? new CtFmnModel( $id ) : null; }
					public static function add_form_field( $form_id, $type, $data = array(), $wrapper = null ) {
						$count = count( array_filter( $GLOBALS["ct_fmn"][ $form_id ], fn( $f ) => $type === ( $f["type"] ?? "" ) ) );
						$id    = $type . "-" . ( $count + 1 );
						$data["id"] = $id; $data["element_id"] = $id; $data["type"] = $type; $data["form_id"] = $wrapper ? $wrapper : "wrapper-new" . count( $GLOBALS["ct_fmn"][ $form_id ] );
						$GLOBALS["ct_fmn"][ $form_id ][] = $data;
						return $id;
					}
					public static function get_form_field( $form_id, $id, $to_array = true ) { foreach ( $GLOBALS["ct_fmn"][ $form_id ] as $f ) { if ( ( $f["element_id"] ?? "" ) === $id ) { return $f; } } return null; }
				}'
			);
			$GLOBALS['ct_fmn'] = $forms;
		}

		/** WPForms: $GLOBALS['ct_wpf'][ form_id ] = form data array. */
		private function wpforms( array $forms ): void {
			eval(
				'class CtWpfHandler {
					public function get( $id = "", $args = array() ) {
						if ( "" === $id ) { $out = array(); foreach ( $GLOBALS["ct_wpf"] as $fid => $data ) { $out[] = (object) array( "ID" => $fid, "post_title" => "Wpf {$fid}", "post_content" => json_encode( $data ) ); } return $out; }
						return $GLOBALS["ct_wpf"][ $id ] ?? false;
					}
					public function update( $id, $data ) { ++$GLOBALS["ct_wpf_updates"]; if ( ! $GLOBALS["ct_wpf_can"] ) { return false; } $GLOBALS["ct_wpf"][ $id ] = $data; return $id; }
				}
				class CtWpf { public $form; public function __construct() { $this->form = new CtWpfHandler(); } public function is_pro() { return $GLOBALS["ct_wpf_pro"]; } }
				function wpforms() { static $w = null; return $w ? $w : ( $w = new CtWpf() ); }'
			);
			$GLOBALS['ct_wpf'] = $forms;
		}

		/** Gravity Forms: $GLOBALS['ct_gf'][ form_id ] = form array with field objects. */
		private function gravity( array $forms ): void {
			eval(
				'class GFForms {}
				class GF_Fields { public static function create( $props ) { return (object) $props; } }
				class GFAPI {
					public static function get_forms( $active = true ) { return array_values( $GLOBALS["ct_gf"] ); }
					public static function get_form( $id ) { return $GLOBALS["ct_gf"][ $id ] ?? false; }
					public static function update_form( $form, $id = null ) { ++$GLOBALS["ct_gf_updates"]; $GLOBALS["ct_gf"][ $id ] = $form; return true; }
				}'
			);
			$GLOBALS['ct_gf'] = $forms;
		}

		private function frm_field( string $key, string $type = 'hidden', string $name = '' ): object {
			return (object) array( 'id' => crc32( $key ), 'type' => $type, 'field_key' => $key, 'name' => $name );
		}

		private function marked( $adapter, array $fields ): array {
			$keys = array();
			foreach ( $fields as $field ) {
				$keys = array_merge( $keys, $adapter->marked_keys( $field ) );
			}
			sort( $keys );
			return $keys;
		}

		private function standard_keys(): array {
			$keys = array_map( static fn( $name ) => substr( $name, 3 ), self::STANDARD );
			sort( $keys );
			return $keys;
		}

		private function scan(): array {
			$admin  = ( new \ReflectionClass( \CLICUTCL\Admin\Admin::class ) )->newInstanceWithoutConstructor();
			$method = new \ReflectionMethod( $admin, 'check_form_attribution_fields' );
			$method->setAccessible( true );
			return $method->invoke( $admin );
		}

		// --- Formidable ----------------------------------------------------------------------

		public function test_formidable_connect_adds_the_standard_set_once(): void {
			$this->formidable( array( 5 => array( $this->frm_field( 'email', 'email' ) ) ) );
			$connector = new Form_Field_Connector();

			$first = $connector->connect( 'formidable', 5 );

			$this->assertSame( 'connected', $first['status'] );
			$this->assertSame( self::STANDARD, $first['added'] );
			$this->assertSame( $this->standard_keys(), $this->marked( new Formidable_Adapter(), $GLOBALS['ct_frm'][5] ), 'every new field must match the adapter rule' );
			foreach ( array_slice( $GLOBALS['ct_frm'][5], 1 ) as $field ) {
				$this->assertSame( 'hidden', $field->type );
				$this->assertSame( '', $field->default_value, 'inserted fields render empty' );
			}

			$second = $connector->connect( 'formidable', 5 );

			$this->assertSame( 'already_connected', $second['status'] );
			$this->assertSame( array(), $second['added'] );
			$this->assertSame( 11, $GLOBALS['ct_frm_creates'], 'a second connect adds nothing' );
		}

		public function test_formidable_hand_added_field_is_respected_and_other_forms_untouched(): void {
			$this->formidable(
				array(
					5 => array( $this->frm_field( 'ct_gclid3' ), $this->frm_field( 'x1', 'hidden', 'ct_lt_source' ) ),
					6 => array( $this->frm_field( 'name', 'text' ) ),
				)
			);
			$other = serialize( $GLOBALS['ct_frm'][6] );

			$result = ( new Form_Field_Connector() )->connect( 'formidable', 5 );

			$this->assertSame( 'connected', $result['status'] );
			$this->assertSame( array_values( array_diff( self::STANDARD, array( 'ct_gclid', 'ct_lt_source' ) ) ), $result['added'] );
			$this->assertSame( $other, serialize( $GLOBALS['ct_frm'][6] ), 'an unconnected form is byte-for-byte unchanged' );
		}

		public function test_formidable_refused_placement_reports_the_keys_not_added(): void {
			$this->formidable( array( 5 => array() ) );
			$GLOBALS['ct_frm_refuse_after'] = 3;

			$result = ( new Form_Field_Connector() )->connect( 'formidable', 5 );

			$this->assertSame( 'partial', $result['status'] );
			$this->assertSame( array( 'ct_ft_source', 'ct_ft_medium', 'ct_ft_campaign' ), $result['added'] );
			$this->assertCount( 8, $result['failed'] );
			$this->assertStringContainsString( 'ct_gclid', $result['message'] );
		}

		public function test_conflict_scan_sees_a_connected_formidable_form_and_offers_connect_for_others(): void {
			$this->formidable( array( 5 => array(), 6 => array() ) );
			$this->assertCount( 2, $this->scan() );

			( new Form_Field_Connector() )->connect( 'formidable', 5 );
			$findings = $this->scan();

			$this->assertCount( 1, $findings );
			$this->assertSame( 'Formidable Forms: "Frm 6" has no ct_* attribution fields', $findings[0]['title'] );
			$urls = array_column( $findings[0]['actions'], 'url' );
			$this->assertContains( 'https://www.example.com/wp-admin/admin.php?page=clicutcl-settings&tab=forms#forms-field-setup', $urls );
			$this->assertContains( 'https://www.example.com/wp-admin/admin.php?page=formidable&frm_action=edit&id=6', $urls );
		}

		// --- WPForms -------------------------------------------------------------------------

		public function test_wpforms_lite_inserts_nothing_and_shows_the_manual_steps(): void {
			$this->wpforms( array( 3 => array( 'id' => 3, 'field_id' => 2, 'fields' => array( 1 => array( 'id' => '1', 'type' => 'email', 'label' => 'Email' ) ) ) ) );
			$GLOBALS['ct_wpf_pro'] = false;
			$before                = $GLOBALS['ct_wpf'];
			$connector             = new Form_Field_Connector();

			$result = $connector->connect( 'wpforms', 3 );

			$this->assertSame( 'manual', $result['status'] );
			$this->assertSame( array(), $result['added'] );
			$this->assertStringContainsString( 'Single Line Text', $result['message'] );
			$this->assertSame( 0, $GLOBALS['ct_wpf_updates'] );
			$this->assertSame( $before, $GLOBALS['ct_wpf'] );

			$groups = $connector->list_forms();
			$this->assertFalse( $groups[0]['can_connect'] );
			$this->assertNotSame( '', $groups[0]['note'] );
		}

		public function test_wpforms_pro_connect_adds_hidden_fields_with_the_css_marker(): void {
			$this->wpforms(
				array(
					3 => array(
						'id'       => 3,
						'field_id' => 9,
						'fields'   => array(
							1 => array( 'id' => '1', 'type' => 'text', 'label' => 'ct_gclid note' ),
							4 => array( 'id' => '4', 'type' => 'hidden', 'label' => 'Source', 'css' => 'ct_lt_source' ),
						),
					),
					8 => array( 'id' => 8, 'fields' => array() ),
				)
			);
			$other     = $GLOBALS['ct_wpf'][8];
			$connector = new Form_Field_Connector();

			$result = $connector->connect( 'wpforms', 3 );

			$this->assertSame( 'connected', $result['status'] );
			$this->assertContains( 'ct_gclid', $result['added'], 'a label "ct_gclid note" is not a ct_gclid field' );
			$this->assertNotContains( 'ct_lt_source', $result['added'] );
			$fields = $GLOBALS['ct_wpf'][3]['fields'];
			$this->assertSame( array( 1, 4, 9, 10, 11, 12, 13, 14, 15, 16, 17, 18 ), array_keys( $fields ), 'new IDs start at the stored counter' );
			$this->assertSame( 19, $GLOBALS['ct_wpf'][3]['field_id'] );
			$this->assertSame( array( 'id' => '9', 'type' => 'hidden', 'label' => 'ct_ft_source', 'label_hide' => '1', 'default_value' => '', 'css' => 'ct_ft_source' ), $fields[9] );
			$this->assertSame( $this->standard_keys(), array_values( array_unique( $this->marked( new WPForms_Adapter(), $fields ) ) ) );
			$this->assertSame( $other, $GLOBALS['ct_wpf'][8] );

			$this->assertSame( 'already_connected', $connector->connect( 'wpforms', 3 )['status'] );
			$this->assertSame( 1, $GLOBALS['ct_wpf_updates'] );
		}

		public function test_wpforms_refused_update_is_an_error(): void {
			$this->wpforms( array( 3 => array( 'id' => 3, 'fields' => array() ) ) );
			$GLOBALS['ct_wpf_can'] = false;

			$result = ( new Form_Field_Connector() )->connect( 'wpforms', 3 );

			$this->assertSame( 'error', $result['status'] );
			$this->assertSame( array(), $result['added'] );
			$this->assertCount( 11, $result['failed'] );
		}

		// --- Forminator ----------------------------------------------------------------------

		public function test_forminator_connect_adds_hidden_fields_in_one_row_without_user_ip(): void {
			$this->forminator(
				array(
					2 => array( array( 'type' => 'hidden', 'element_id' => 'hidden-1', 'custom-class' => 'ct_gclid', 'default_value' => 'user_ip' ) ),
					7 => array( array( 'type' => 'name', 'element_id' => 'name-1' ) ),
				)
			);
			$other     = $GLOBALS['ct_fmn'][7];
			$connector = new Form_Field_Connector();

			$result = $connector->connect( 'forminator', 2 );

			$this->assertSame( 'connected', $result['status'] );
			$this->assertNotContains( 'ct_gclid', $result['added'] );
			$new = array_slice( $GLOBALS['ct_fmn'][2], 1 );
			$this->assertCount( 10, $new );
			$this->assertSame( 'hidden-2', $new[0]['element_id'] );
			$this->assertSame( array( 'wrapper-new1' ), array_values( array_unique( array_column( $new, 'form_id' ) ) ), 'all new fields share one row' );
			foreach ( $new as $field ) {
				$this->assertSame( 'custom_value', $field['default_value'] );
				$this->assertSame( '', $field['custom_value'] );
			}
			$this->assertSame( $this->standard_keys(), $this->marked( new Forminator_Adapter(), $GLOBALS['ct_fmn'][2] ) );
			$this->assertSame( $other, $GLOBALS['ct_fmn'][7] );
			$this->assertSame( 'already_connected', $connector->connect( 'forminator', 2 )['status'] );
		}

		public function test_forminator_stops_before_a_hidden_id_collision(): void {
			// One Hidden field left after hidden-1 was deleted: Forminator would name the next one hidden-2 again.
			$this->forminator( array( 2 => array( array( 'type' => 'hidden', 'element_id' => 'hidden-2', 'field_label' => 'Other' ) ) ) );

			$result = ( new Form_Field_Connector() )->connect( 'forminator', 2 );

			$this->assertSame( 'error', $result['status'] );
			$this->assertCount( 1, $GLOBALS['ct_fmn'][2] );
			$this->assertStringContainsString( 'hidden-2', $result['message'] );
		}

		// --- Gravity Forms (source-unverified API) -------------------------------------------

		public function test_gravity_connect_adds_prepopulated_hidden_fields(): void {
			$this->gravity(
				array(
					4 => array(
						'id'                        => 4,
						'title'                     => 'Lead',
						'clicutcl_tracking_enabled' => '0',
						'fields'                    => array(
							(object) array( 'id' => 3, 'type' => 'hidden', 'label' => 'Click', 'allowsPrepopulate' => true, 'inputName' => 'ct_gclid' ),
						),
					),
				)
			);
			$connector = new Form_Field_Connector();

			$result = $connector->connect( 'gravity', 4 );

			$this->assertSame( 'connected', $result['status'] );
			$this->assertNotContains( 'ct_gclid', $result['added'] );
			$fields = $GLOBALS['ct_gf'][4]['fields'];
			$this->assertSame( 4, $fields[1]->id );
			$this->assertSame( 'ct_ft_source', $fields[1]->inputName );
			$this->assertTrue( $fields[1]->allowsPrepopulate );
			$this->assertSame( '', $fields[1]->defaultValue );
			$this->assertSame( $this->standard_keys(), $this->marked( new Gravity_Forms_Adapter(), $fields ) );
			$this->assertStringContainsString( 'Attribution Tracking is off', implode( ' ', $result['notes'] ) );

			$this->assertSame( 'already_connected', $connector->connect( 'gravity', 4 )['status'] );
			$this->assertSame( 1, $GLOBALS['ct_gf_updates'] );
		}

		public function test_list_reports_connection_state_per_form(): void {
			$this->formidable(
				array(
					5 => array(),
					6 => array( $this->frm_field( 'ct_gclid' ) ),
				)
			);

			$groups = ( new Form_Field_Connector() )->list_forms();

			$this->assertSame( 'formidable', $groups[0]['builder'] );
			$this->assertSame( array( 'none', 'partial' ), array_column( $groups[0]['forms'], 'state' ) );
			$this->assertSame( 0, $GLOBALS['ct_frm_creates'], 'listing never writes' );
		}

		// --- AJAX ----------------------------------------------------------------------------

		private function ajax( string $method ): \AdminSettingsSaveResponse {
			$admin = ( new \ReflectionClass( \CLICUTCL\Admin\Admin::class ) )->newInstanceWithoutConstructor();
			try {
				$admin->$method();
			} catch ( \AdminSettingsSaveResponse $response ) {
				return $response;
			}
			$this->fail( 'Handler did not respond.' );
		}

		public function test_connect_ajax_requires_manage_options_and_a_nonce(): void {
			$this->formidable( array( 5 => array() ) );
			$_POST = array(
				'nonce'   => 'n',
				'builder' => 'formidable',
				'form_id' => '5',
			);

			$GLOBALS['clicktrail_test_current_user_can'] = false;
			$this->assertSame( 403, $this->ajax( 'ajax_connect_form_fields' )->status );

			$GLOBALS['clicktrail_test_current_user_can'] = true;
			$GLOBALS['clicktrail_test_nonce_ok']         = false;
			try {
				( new \ReflectionClass( \CLICUTCL\Admin\Admin::class ) )->newInstanceWithoutConstructor()->ajax_connect_form_fields();
				$this->fail( 'Nonce failure must abort.' );
			} catch ( \RuntimeException $e ) {
				$this->assertSame( 'nonce_failed', $e->getMessage() );
			}
			$this->assertSame( 0, $GLOBALS['ct_frm_creates'] );

			$GLOBALS['clicktrail_test_nonce_ok'] = true;
			$response                            = $this->ajax( 'ajax_connect_form_fields' );
			$this->assertTrue( $response->ok );
			$this->assertSame( 'connected', $response->data['status'] );
		}
	}
}
