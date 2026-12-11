<?php
/**
 * Conflict Scan form-field checks use the adapters' own rules (#272).
 *
 * @package ClickTrail
 */

// phpcs:disable WordPress.Files.FileName, WordPress.NamingConventions, Squiz.Commenting, Generic.Files.OneObjectStructurePerFile

declare(strict_types=1);

namespace {
	use PHPUnit\Framework\TestCase;

	/**
	 * Class ConflictScanFormFieldsTest
	 *
	 * @runTestsInSeparateProcesses
	 * @preserveGlobalState disabled
	 */
	final class ConflictScanFormFieldsTest extends TestCase {
		protected function setUp(): void {
			require_once __DIR__ . '/AdminSettingsSaveStubs.php';
			// Production loads these through Form_Integration_Manager::register_adapters(); the autoloader cannot.
			require_once dirname( __DIR__, 2 ) . '/includes/integrations/forms/interface-form-adapter.php';
			require_once dirname( __DIR__, 2 ) . '/includes/integrations/forms/class-abstract-form-adapter.php';
			if ( ! function_exists( 'esc_url' ) ) {
				function esc_url( $url ) {
					return (string) $url;
				}
			}
			$GLOBALS['clicktrail_test_gf_forms']  = array();
			$GLOBALS['clicktrail_test_wpf_forms'] = array();
		}

		/**
		 * Define Gravity Forms stubs serving `$GLOBALS['clicktrail_test_gf_forms']`.
		 */
		private function gravity_forms( array $forms ): void {
			if ( ! class_exists( 'GFForms', false ) ) {
				eval( 'class GFForms {} class GFAPI { public static function get_forms( $active = true ) { return $GLOBALS["clicktrail_test_gf_forms"]; } }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Test-only stub of a licensed plugin's API.
			}
			$GLOBALS['clicktrail_test_gf_forms'] = $forms;
		}

		/**
		 * Define a WPForms stub serving `$GLOBALS['clicktrail_test_wpf_forms']`.
		 */
		private function wpforms( array $forms ): void {
			if ( ! function_exists( 'wpforms' ) ) {
				eval( 'function wpforms() { $form = new class() { public function get( $id = "", $args = array() ) { return $GLOBALS["clicktrail_test_wpf_forms"]; } }; return (object) array( "form" => $form ); }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Test-only stub.
			}
			$GLOBALS['clicktrail_test_wpf_forms'] = $forms;
		}

		private function gf_field( array $props ): object {
			return (object) array_merge( array( 'id' => 1, 'label' => '', 'allowsPrepopulate' => false, 'inputName' => '' ), $props );
		}

		private function wpf_form( int $id, array $fields ): object {
			return (object) array(
				'ID'           => $id,
				'post_title'   => "WPForms {$id}",
				'post_content' => json_encode( array( 'fields' => $fields ) ),
			);
		}

		/** @return array<int,array> */
		private function scan(): array {
			$admin  = ( new \ReflectionClass( \CLICUTCL\Admin\Admin::class ) )->newInstanceWithoutConstructor();
			$method = new \ReflectionMethod( $admin, 'check_form_attribution_fields' );
			$method->setAccessible( true );
			return $method->invoke( $admin );
		}

		private function titles( array $findings ): array {
			return array_map( static fn( $f ) => (string) $f['title'], $findings );
		}

		public function test_gravity_form_set_up_by_parameter_name_is_not_flagged(): void {
			$this->gravity_forms(
				array(
					array(
						'id'     => 7,
						'title'  => 'Lead',
						'fields' => array( $this->gf_field( array( 'label' => 'Source', 'allowsPrepopulate' => true, 'inputName' => 'ct_lt_source' ) ) ),
					),
				)
			);

			$this->assertSame( array(), $this->scan(), 'a field filled by the adapter must count' );
		}

		public function test_gravity_form_with_only_a_ct_label_is_flagged(): void {
			$this->gravity_forms(
				array(
					array(
						'id'     => 8,
						'title'  => 'Label only',
						'fields' => array( $this->gf_field( array( 'label' => 'ct_lt_source' ) ) ),
					),
				)
			);

			$this->assertSame( array( 'Gravity Forms: "Label only" has no ct_* attribution fields' ), $this->titles( $this->scan() ) );
		}

		public function test_gravity_form_with_unmapped_parameter_name_is_flagged(): void {
			$this->gravity_forms(
				array(
					array(
						'id'     => 9,
						'title'  => 'Wrong key',
						'fields' => array( $this->gf_field( array( 'allowsPrepopulate' => true, 'inputName' => 'ct_utm_source' ) ) ),
					),
				)
			);

			$this->assertCount( 1, $this->scan() );
		}

		public function test_wpforms_mapped_css_class_counts_and_unmapped_token_does_not(): void {
			$this->wpforms(
				array(
					$this->wpf_form( 3, array( array( 'label' => 'Click', 'css' => 'hidden-x ct_gclid' ) ) ),
					$this->wpf_form( 4, array( array( 'label' => 'UTM', 'css' => 'ct_utm_source' ) ) ),
				)
			);

			$this->assertSame( array( 'WPForms: "WPForms 4" has no ct_* attribution fields' ), $this->titles( $this->scan() ) );
		}

		public function test_scan_runs_with_formidable_and_forminator_apis_present(): void {
			// Before #272 these global classes were called unqualified inside CLICUTCL\Admin and the scan died.
			eval( 'class FrmForm { public static function get_published_forms() { return array(); } } class FrmField { public static function get_all_for_form( $id ) { return array(); } } class Forminator_API { public static function get_forms( $ids = null, $page = 1, $per = 10, $status = "" ) { return array(); } }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Test-only stubs.

			$this->assertSame( array(), $this->scan() );
		}

		public function test_forminator_uses_the_adapter_rule(): void {
			eval( 'class CtScanFmnField { public $s; public function __construct( $s ) { $this->s = $s; } public function to_formatted_array() { return $this->s; } } class CtScanFmnForm { public $id; public $settings; public $fields; public function __construct( $id, $fields ) { $this->id = $id; $this->settings = array( "formName" => "Fmn {$id}" ); $this->fields = $fields; } public function get_fields() { return array_map( fn( $s ) => new CtScanFmnField( $s ), $this->fields ); } } class Forminator_API { public static function get_forms( $ids = null, $page = 1, $per = 10, $status = "" ) { return array( new CtScanFmnForm( 1, array( array( "type" => "hidden", "element_id" => "hidden-1", "custom-class" => "ct_gclid", "default_value" => "custom_value", "custom_value" => "" ) ) ), new CtScanFmnForm( 2, array( array( "type" => "text", "element_id" => "text-1", "custom-class" => "ct_gclid" ) ) ) ); } }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Test-only stubs.

			$this->assertSame( array( 'Forminator: "Fmn 2" has no ct_* attribution fields' ), $this->titles( $this->scan() ), 'only Hidden fields count, as in Forminator_Adapter' );
		}

		public function test_findings_render_edit_and_connect_links(): void {
			$this->gravity_forms( array( array( 'id' => 1, 'title' => 'G', 'fields' => array() ) ) );
			if ( ! function_exists( 'esc_html' ) ) {
				function esc_html( $text ) {
					return (string) $text;
				}
			}

			$admin  = ( new \ReflectionClass( \CLICUTCL\Admin\Admin::class ) )->newInstanceWithoutConstructor();
			$render = new \ReflectionMethod( $admin, 'render_conflict_scan_results' );
			$render->setAccessible( true );
			$html = $render->invoke( $admin, array( 'summary' => 'x', 'findings' => $this->scan() ) );

			$this->assertStringContainsString( '<a href="https://www.example.com/wp-admin/admin.php?page=gf_edit_forms&id=1">Edit form &rarr;</a>', $html );
			$this->assertStringContainsString( '<a href="https://www.example.com/wp-admin/admin.php?page=clicutcl-settings&tab=forms#forms-field-setup">Connect ClickTrail fields &rarr;</a>', $html );
		}

		public function test_everest_finding_carries_only_an_edit_action_and_no_markup_in_detail(): void {
			if ( ! function_exists( 'evf' ) ) {
				eval( 'function evf() { $form = new class() { public function get_multiple() { return array( (object) array( "ID" => 5, "post_title" => "Everest 5", "post_content" => json_encode( array( "form_fields" => array() ) ) ) ); } }; return (object) array( "form" => $form ); }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Test-only stub.
			}
			$this->gravity_forms( array( array( 'id' => 1, 'title' => 'G', 'fields' => array() ) ) );

			$findings = $this->scan();
			$by_title = array();
			foreach ( $findings as $finding ) {
				$by_title[ (string) $finding['title'] ] = $finding;
			}

			$this->assertArrayHasKey( 'Everest Forms: "Everest 5" has no ct_* attribution fields', $by_title );
			$everest = $by_title['Everest Forms: "Everest 5" has no ct_* attribution fields'];

			$this->assertSame( (string) $everest['detail'], strip_tags( (string) $everest['detail'] ), 'detail is rendered as plain text, so it carries no markup' );
			$this->assertArrayHasKey( 'actions', $everest );
			$this->assertSame(
				array( array( 'label' => 'Edit form', 'url' => 'https://www.example.com/wp-admin/admin.php?page=evf-builder&tab=fields&form_id=5' ) ),
				$everest['actions'],
				'Everest is not a Connect builder, so only the edit link is offered'
			);

			$gravity = $by_title['Gravity Forms: "G" has no ct_* attribution fields'];
			$this->assertCount( 2, $gravity['actions'], 'the other builders keep Edit and Connect' );
		}

		public function test_hints_never_suggest_ct_utm_keys(): void {
			$this->gravity_forms( array( array( 'id' => 1, 'title' => 'G', 'fields' => array() ) ) );
			$this->wpforms( array( $this->wpf_form( 2, array() ) ) );

			$findings = $this->scan();

			$this->assertCount( 2, $findings );
			foreach ( $findings as $finding ) {
				$this->assertStringNotContainsString( 'ct_utm_', (string) $finding['detail'] );
				$this->assertStringContainsString( 'ct_lt_source', (string) $finding['detail'] );
			}
		}
	}
}
