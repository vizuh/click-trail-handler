<?php
/**
 * Everest Forms: render, submit-time refresh and entry log of ClickTrail-marked Hidden fields (#249).
 *
 * Everest posts every field as `everest_forms[form_fields][<field id>]`, so a Hidden field is ClickTrail's
 * when its label is exactly `ct_<key>` or its CSS Classes carry a `ct_<key>` token. Render goes through
 * `everest_forms_field_properties_hidden`, submit through `everest_forms_process_filter`, logging and the
 * `{prefix}evf_entrymeta` write through `everest_forms_process_complete`. Shapes read from Everest Forms 3.6.7.
 *
 * @package ClickTrail
 */

declare(strict_types=1);

namespace CLICUTCL\Server_Side {
	if ( ! class_exists( Dispatcher::class, false ) ) {
		/**
		 * Counting Dispatcher double; the real one needs the full server-side stack.
		 */
		class Dispatcher {
			/**
			 * Record a form submission dispatch.
			 *
			 * @param string $platform    Platform.
			 * @param mixed  $form_id     Form ID.
			 * @param array  $attribution Attribution.
			 * @param array  $context     Context.
			 * @return void
			 */
			public static function dispatch_form_submission( $platform, $form_id, $attribution, $context = array() ) {
				$GLOBALS['clicktrail_test_dispatches'][] = array( $platform, $form_id, $attribution, $context );
			}
		}
	}
}

namespace {
	require_once dirname( __DIR__, 2 ) . '/includes/Consent/class-decision-v1.php';
	require_once dirname( __DIR__, 2 ) . '/includes/Consent/class-resolver-v1.php';
	require_once dirname( __DIR__, 2 ) . '/includes/Consent/class-snapshot-v1.php';
	require_once dirname( __DIR__, 2 ) . '/includes/server-side/class-consent.php';
	require_once dirname( __DIR__, 2 ) . '/includes/tracking/class-dedup-store.php';
	require_once dirname( __DIR__, 2 ) . '/includes/Core/class-attribution-provider.php';
	require_once dirname( __DIR__, 2 ) . '/includes/integrations/forms/interface-form-adapter.php';
	require_once dirname( __DIR__, 2 ) . '/includes/tracking/class-claim-lock.php';
	require_once dirname( __DIR__, 2 ) . '/includes/integrations/forms/class-abstract-form-adapter.php';
	require_once dirname( __DIR__, 2 ) . '/includes/integrations/forms/class-everest-forms-adapter.php';

	use CLICUTCL\Integrations\Forms\Everest_Forms_Adapter;
	use PHPUnit\Framework\TestCase;

	if ( ! function_exists( 'is_admin' ) ) {
		function is_admin() {
			return ! empty( $GLOBALS['clicktrail_test_is_admin'] );
		}
	}

	if ( ! function_exists( 'wp_doing_ajax' ) ) {
		function wp_doing_ajax() {
			return ! empty( $GLOBALS['clicktrail_test_doing_ajax'] );
		}
	}

	/**
	 * `$wpdb` double: records inserts per table, answers the entry meta table and row-count lookups, and
	 * supports the claim-lock queries.
	 */
	final class ClickTrailEverestWpdb {
		use \Claim_Options_Wpdb {
			get_var as claim_get_var;
		}

		public $prefix         = 'wp_';
		public $options        = 'wp_options';
		public $rows           = array();
		public $has_meta_table = true;

		public function insert( $table, $data ) {
			$this->rows[] = array( 'table' => $table, 'data' => $data );
			return 1;
		}

		public function delete( $table, $where ) {
			$name = (string) $where['option_name'];
			if ( ! isset( $GLOBALS['clicktrail_test_options'][ $name ] ) || (string) $GLOBALS['clicktrail_test_options'][ $name ] !== (string) $where['option_value'] ) {
				return 0;
			}
			unset( $GLOBALS['clicktrail_test_options'][ $name ] );
			return 1;
		}

		public function get_var( $q ) {
			if ( is_array( $q ) && 0 === strpos( $q['sql'], 'SHOW TABLES LIKE' ) ) {
				return $this->has_meta_table ? $q['args'][0] : null;
			}
			if ( is_array( $q ) && 0 === strpos( $q['sql'], 'SELECT COUNT(*) FROM %i ' ) && 'wp_evf_entrymeta' === $q['args'][0] ) {
				return (string) count( $this->meta_rows( (int) $q['args'][1], (string) $q['args'][2] ) );
			}
			return $this->claim_get_var( $q );
		}

		/**
		 * Rows inserted into a table.
		 */
		public function table( string $table ): array {
			return array_values( array_filter( $this->rows, static fn( $row ) => $table === $row['table'] ) );
		}

		/**
		 * `wp_evf_entrymeta` rows of an entry, optionally of one key.
		 */
		public function meta_rows( int $entry_id, string $meta_key = '' ): array {
			return array_values(
				array_filter(
					$this->table( 'wp_evf_entrymeta' ),
					static fn( $row ) => $entry_id === (int) $row['data']['entry_id'] && ( '' === $meta_key || $meta_key === $row['data']['meta_key'] )
				)
			);
		}
	}

	/**
	 * Adapter that records the identity input instead of resolving it (the resolver needs the full stack).
	 */
	final class ClickTrailEverestAdapter extends Everest_Forms_Adapter {
		public $identity_inputs = array();

		protected function resolve_identity_payload( $identity_input = array() ) {
			$this->identity_inputs[] = $identity_input;
			return array();
		}
	}

	/**
	 * Class EverestFormsAdapterTest
	 *
	 * @runTestsInSeparateProcesses
	 * @preserveGlobalState disabled
	 */
	final class EverestFormsAdapterTest extends TestCase {
		/**
		 * Row recorder.
		 *
		 * @var ClickTrailEverestWpdb
		 */
		private $db;

		protected function setUp(): void {
			require_once dirname( __DIR__ ) . '/helpers/consent-mode-settings-stub.php';
			$_COOKIE = array(
				'attribution' => json_encode(
					array(
						'gclid'      => 'abc',
						'ft_source'  => 'google',
						'lt_source'  => 'newsletter',
						'lt_content' => 'banner-a',
					)
				),
			);
			$_GET                                            = array();
			$_POST                                           = array();
			$GLOBALS['clicktrail_test_consent_required']     = false;
			$GLOBALS['clicktrail_test_consent_mode_enabled'] = false;
			$GLOBALS['clicktrail_test_filters']              = array();
			$GLOBALS['clicktrail_test_actions']              = array();
			$GLOBALS['clicktrail_test_dispatches']           = array();
			$GLOBALS['clicktrail_test_transients']           = array();
			$GLOBALS['clicktrail_test_is_admin']             = false;
			$GLOBALS['clicktrail_test_doing_ajax']           = false;
			$this->db                                        = new ClickTrailEverestWpdb();
			$GLOBALS['wpdb']                                 = $this->db;
		}

		private function opt_in_to_server_render(): void {
			$GLOBALS['clicktrail_test_filters']['clicutcl_render_server_attribution_values'] = static fn() => true;
		}

		private function block_consent(): void {
			$GLOBALS['clicktrail_test_consent_required']     = true;
			$GLOBALS['clicktrail_test_consent_mode_enabled'] = true;
			$_COOKIE['production_consent']                   = 'denied';
		}

		/**
		 * An Everest field definition as `form_data['form_fields']` holds it.
		 */
		private static function field( string $id, string $type, string $label, string $css = '' ): array {
			return array(
				'id'            => $id,
				'type'          => $type,
				'label'         => $label,
				'css'           => $css,
				'default_value' => '',
				'meta-key'      => sanitize_key( $label ) . '_1234',
			);
		}

		/**
		 * The fixture form 7: a name, an email, and Hidden fields marked by label or CSS class.
		 */
		private static function form_data( ?array $fields = null ): array {
			return array(
				'id'          => 7,
				'settings'    => array(),
				'form_fields' => null !== $fields ? $fields : array(
					'name1'  => self::field( 'name1', 'first-name', 'Name' ),
					'mail1'  => self::field( 'mail1', 'email', 'Email' ),
					'hGclid' => self::field( 'hGclid', 'hidden', 'ct_gclid' ),
					'hTerm'  => self::field( 'hTerm', 'hidden', 'ct_lt_term' ),
					'hFt'    => self::field( 'hFt', 'hidden', 'First source', 'tracking ct_ft_source' ),
					'hLt'    => self::field( 'hLt', 'hidden', ' ct_lt_source ' ),
					'hCnt'   => self::field( 'hCnt', 'hidden', 'ct_lt_content' ),
				),
			);
		}

		/**
		 * `EVF_Form_Task::$form_fields` after each field's `format()`: posted (stale) values.
		 */
		private static function form_fields( ?array $form_data = null ): array {
			$posted = array(
				'name1' => 'Jonas',
				'mail1' => 'jonas@example.com',
			);
			$out    = array();
			foreach ( ( $form_data ?? self::form_data() )['form_fields'] as $id => $field ) {
				$out[ $id ] = array(
					'name'     => $field['label'],
					'value'    => $posted[ $id ] ?? 'stale',
					'id'       => $id,
					'type'     => $field['type'],
					'meta_key' => $field['meta-key'],
				);
			}
			return $out;
		}

		private static function properties( string $value = 'admin default' ): array {
			return array( 'inputs' => array( 'primary' => array( 'attr' => array( 'name' => 'everest_forms[form_fields][x]', 'value' => $value ) ) ) );
		}

		private static function rendered( $properties ): string {
			return $properties['inputs']['primary']['attr']['value'];
		}

		/**
		 * `wp_evf_entrymeta` rows of an entry as key => value.
		 */
		private function entry_meta( int $entry_id ): array {
			$meta = array();
			foreach ( $this->db->meta_rows( $entry_id ) as $row ) {
				$meta[ $row['data']['meta_key'] ] = $row['data']['meta_value'];
			}
			return $meta;
		}

		private function logged_rows(): array {
			return $this->db->table( 'wp_clicutcl_events' );
		}

		public function test_adapter_is_inert_without_everest(): void {
			$this->assertFalse( ( new Everest_Forms_Adapter() )->is_active(), 'No EverestForms class and no EVF_VERSION: the manager registers no hook.' );
		}

		public function test_adapter_is_active_with_everest(): void {
			define( 'EVF_VERSION', '3.6.7' );

			$this->assertTrue( ( new Everest_Forms_Adapter() )->is_active() );
			$this->assertSame( 'Everest Forms', ( new Everest_Forms_Adapter() )->get_platform_name() );
		}

		public function test_hooks_are_the_three_everest_names(): void {
			require_once dirname( __DIR__ ) . '/helpers/hook-recorder-forms-namespace.php';
			$GLOBALS['ct_forms_registered_hooks'] = array();

			( new Everest_Forms_Adapter() )->register_hooks();

			$this->assertSame(
				array( 'everest_forms_field_properties_hidden', 'everest_forms_process_filter', 'everest_forms_process_complete' ),
				$GLOBALS['ct_forms_registered_hooks']
			);
		}

		public function test_render_blanks_marked_fields_and_leaves_others_alone(): void {
			$adapter = new Everest_Forms_Adapter();
			$fields  = self::form_data()['form_fields'];

			$this->assertSame( '', self::rendered( $adapter->render_field_properties( self::properties(), $fields['hGclid'], self::form_data() ) ), 'Cached HTML must not carry the visitor\'s cookie (#152).' );
			$this->assertSame( '', self::rendered( $adapter->render_field_properties( self::properties(), $fields['hFt'], self::form_data() ) ), 'CSS-class marker.' );
			$this->assertSame( 'admin default', self::rendered( $adapter->render_field_properties( self::properties(), self::field( 'x', 'hidden', 'Campaign' ), self::form_data() ) ), 'Unmarked Hidden field.' );
			$this->assertSame( 'admin default', self::rendered( $adapter->render_field_properties( self::properties(), self::field( 'x', 'hidden', 'ct_company' ), self::form_data() ) ), 'Only mapped keys count.' );
		}

		public function test_render_fills_from_the_cookie_only_when_the_filter_opts_in(): void {
			$this->opt_in_to_server_render();
			$adapter = new Everest_Forms_Adapter();
			$fields  = self::form_data()['form_fields'];

			$this->assertSame( 'abc', self::rendered( $adapter->render_field_properties( self::properties(), $fields['hGclid'], self::form_data() ) ) );
			$this->assertSame( 'google', self::rendered( $adapter->render_field_properties( self::properties(), $fields['hFt'], self::form_data() ) ) );
			$this->assertSame( '', self::rendered( $adapter->render_field_properties( self::properties(), $fields['hTerm'], self::form_data() ) ), 'The cookie lacks lt_term.' );

			$this->block_consent();
			$this->assertSame( '', self::rendered( $adapter->render_field_properties( self::properties(), $fields['hGclid'], self::form_data() ) ), 'Consent blocked.' );
		}

		public function test_submit_fills_marked_fields_from_the_cookie_and_blanks_keys_it_lacks(): void {
			$out = ( new Everest_Forms_Adapter() )->refresh_form_fields( self::form_fields(), array(), self::form_data() );

			$this->assertSame( 'Jonas', $out['name1']['value'] );
			$this->assertSame( 'jonas@example.com', $out['mail1']['value'] );
			$this->assertSame( 'abc', $out['hGclid']['value'], 'Label marker: the cookie replaces the posted value.' );
			$this->assertSame( '', $out['hTerm']['value'], 'A key the cookie lacks is blank (#152).' );
			$this->assertSame( 'google', $out['hFt']['value'], 'CSS-class token marker.' );
			$this->assertSame( 'newsletter', $out['hLt']['value'], 'Label with surrounding whitespace.' );
			$this->assertSame( 'banner-a', $out['hCnt']['value'] );
			$this->assertSame( 'ct_gclid_1234', $out['hGclid']['meta_key'], 'Only the value is rewritten.' );
		}

		public function test_no_cookie_blanks_every_marked_field(): void {
			$_COOKIE = array();

			$out = ( new Everest_Forms_Adapter() )->refresh_form_fields( self::form_fields(), array(), self::form_data() );

			foreach ( array( 'hGclid', 'hTerm', 'hFt', 'hLt', 'hCnt' ) as $id ) {
				$this->assertSame( '', $out[ $id ]['value'], "$id is blank without a cookie: Everest inputs carry no JS fill marker." );
			}
			$this->assertSame( 'Jonas', $out['name1']['value'] );
		}

		public function test_consent_denial_blanks_every_marked_field_and_logs_nothing(): void {
			$this->block_consent();
			$adapter = new ClickTrailEverestAdapter();

			$out = $adapter->refresh_form_fields( self::form_fields(), array(), self::form_data() );
			foreach ( array( 'hGclid', 'hTerm', 'hFt', 'hLt', 'hCnt' ) as $id ) {
				$this->assertSame( '', $out[ $id ]['value'], "$id is blanked." );
			}
			$this->assertSame( 'Jonas', $out['name1']['value'] );

			$adapter->on_submission( $out, array(), self::form_data(), 501 );
			$this->assertSame( array(), $this->db->rows, 'Consent withdrawn: no log and no entry meta.' );
			$this->assertSame( array(), $GLOBALS['clicktrail_test_dispatches'] );
		}

		public function test_unmapped_ct_fields_partial_labels_and_non_hidden_fields_are_never_touched(): void {
			$form_data = self::form_data(
				array(
					'a' => self::field( 'a', 'hidden', 'ct_company' ),
					'b' => self::field( 'b', 'hidden', 'ct_gclid note' ),
					'c' => self::field( 'c', 'text', 'ct_gclid', 'ct_gclid' ),
					'd' => self::field( 'd', 'hidden', 'Tracking', 'ct_gclidx' ),
				)
			);
			$fields    = self::form_fields( $form_data );

			foreach ( array( 'valid cookie', 'no cookie', 'consent blocked' ) as $state ) {
				if ( 'no cookie' === $state ) {
					$_COOKIE = array();
				}
				if ( 'consent blocked' === $state ) {
					$this->block_consent();
				}
				$this->assertSame( $fields, ( new Everest_Forms_Adapter() )->refresh_form_fields( $fields, array(), $form_data ), "Left alone ($state)." );
			}
		}

		public function test_odd_input_and_entry_edits_pass_through(): void {
			$adapter = new Everest_Forms_Adapter();

			$this->assertSame( 'x', $adapter->refresh_form_fields( 'x', array(), self::form_data() ) );
			$this->assertSame( self::form_fields(), $adapter->refresh_form_fields( self::form_fields(), array(), array() ), 'No form data.' );

			$_GET['edit-entry'] = '501';
			$this->assertSame( self::form_fields(), $adapter->refresh_form_fields( self::form_fields(), array(), self::form_data() ), '?edit-entry: no refresh.' );
			$adapter->on_submission( self::form_fields(), array(), self::form_data(), 501 );
			$this->assertSame( array(), $this->db->rows, '?edit-entry: no log.' );
		}

		public function test_on_submission_logs_once_per_entry_and_writes_entry_meta_rows(): void {
			$adapter = new ClickTrailEverestAdapter();
			$fields  = $adapter->refresh_form_fields( self::form_fields(), array(), self::form_data() );

			$adapter->on_submission( $fields, array( 'id' => 7 ), self::form_data(), 501 );
			$adapter->on_submission( $fields, array( 'id' => 7 ), self::form_data(), 501 ); // Retried AJAX.

			$this->assertCount( 1, $this->logged_rows(), 'One form_submission row per (form_id, entry_id).' );
			$this->assertCount( 1, $GLOBALS['clicktrail_test_dispatches'], 'One dispatch.' );
			$data = json_decode( $this->logged_rows()[0]['data']['event_data'], true );
			$this->assertSame( 'everestforms', $data['platform'] );
			$this->assertSame( 7, $data['form_id'] );
			$this->assertSame( 501, $data['entry_id'] );
			$this->assertSame( 'abc', $data['attribution']['gclid'] );
			$this->assertSame( 'banner-a', $data['attribution']['lt_content'] );

			$meta = $this->entry_meta( 501 );
			$this->assertSame( $data['event_id'], $meta['ct_event_id'] );
			$this->assertSame( $data['lead_id'], $meta['ct_lead_id'] );
			$this->assertSame( 'abc', $meta['ct_gclid'] );
			$this->assertSame( 'google', $meta['ct_ft_source'] );
			$this->assertCount( 1, $this->db->meta_rows( 501, 'ct_event_id' ), 'The repeat wrote no second row.' );
			$this->assertCount( 6, $this->db->meta_rows( 501 ), 'Four cookie keys plus the two IDs, once.' );

			$this->assertSame( 'jonas@example.com', $adapter->identity_inputs[0]['email'] );
			$this->assertContains( 'Jonas', $adapter->identity_inputs[0], 'Other fields are passed by label.' );
		}

		public function test_a_repeat_after_a_crash_before_the_meta_write_repairs_only_the_missing_ids(): void {
			$adapter = new ClickTrailEverestAdapter();

			$adapter->on_submission( self::form_fields(), array(), self::form_data(), 501 );
			$this->db->rows = $this->logged_rows(); // The first call died before the meta write.
			$adapter->on_submission( self::form_fields(), array(), self::form_data(), 501 );

			$this->assertCount( 1, $this->logged_rows() );
			$this->assertSame( array( 'ct_event_id', 'ct_lead_id' ), array_keys( $this->entry_meta( 501 ) ), 'A repeat writes only the IDs.' );
		}

		public function test_a_form_without_ct_fields_is_still_logged_with_meta(): void {
			$form_data = self::form_data( array( 'name1' => self::field( 'name1', 'first-name', 'Name' ) ) );

			( new ClickTrailEverestAdapter() )->on_submission( self::form_fields( $form_data ), array(), $form_data, 502 );

			$data = json_decode( $this->logged_rows()[0]['data']['event_data'], true );
			$this->assertSame( 'abc', $data['attribution']['gclid'] );
			$this->assertSame( 'abc', $this->entry_meta( 502 )['ct_gclid'] );
			$this->assertArrayHasKey( 'ct_event_id', $this->entry_meta( 502 ) );
		}

		public function test_no_cookie_logs_nothing(): void {
			$_COOKIE = array();

			( new ClickTrailEverestAdapter() )->on_submission( self::form_fields(), array(), self::form_data(), 501 );

			$this->assertSame( array(), $this->db->rows );
			$this->assertSame( array(), $GLOBALS['clicktrail_test_dispatches'] );
		}

		public function test_spam_is_not_logged(): void {
			( new ClickTrailEverestAdapter() )->on_submission( self::form_fields(), array( 'evf_spam_status' => 'spam' ), self::form_data(), 503 );

			$this->assertSame( array(), $this->db->rows );
		}

		public function test_entries_disabled_logs_without_an_entry_id_and_writes_no_meta(): void {
			$adapter = new ClickTrailEverestAdapter();

			$adapter->on_submission( self::form_fields(), array(), self::form_data(), '' );
			$adapter->on_submission( self::form_fields(), array(), self::form_data(), new WP_Error( 'could-not-create' ) );

			$this->assertCount( 1, $this->logged_rows(), 'Best-effort dedupe catches the immediate repeat.' );
			$data = json_decode( $this->logged_rows()[0]['data']['event_data'], true );
			$this->assertArrayNotHasKey( 'entry_id', $data );
			$this->assertSame( array(), $this->db->table( 'wp_evf_entrymeta' ) );
		}

		public function test_no_meta_is_written_when_the_entry_meta_table_is_missing(): void {
			$this->db->has_meta_table = false;

			( new ClickTrailEverestAdapter() )->on_submission( self::form_fields(), array(), self::form_data(), 501 );

			$this->assertCount( 1, $this->logged_rows() );
			$this->assertSame( array(), $this->db->table( 'wp_evf_entrymeta' ) );
		}

		public function test_is_marked_field_follows_the_adapter_rule(): void {
			$adapter = new Everest_Forms_Adapter();

			$this->assertTrue( $adapter->is_marked_field( self::field( 'a', 'hidden', 'ct_gclid' ) ) );
			$this->assertTrue( $adapter->is_marked_field( self::field( 'a', 'hidden', 'Source', 'x ct_lt_source' ) ) );
			$this->assertFalse( $adapter->is_marked_field( self::field( 'a', 'hidden', 'ct_gclid note' ) ) );
			$this->assertFalse( $adapter->is_marked_field( self::field( 'a', 'text', 'ct_gclid' ) ) );
			$this->assertFalse( $adapter->is_marked_field( 'ct_gclid' ) );
		}
	}
}
