<?php
/**
 * Kadence Blocks Advanced Form: submit-time fill of ct_* fields in the processed field list, consent
 * blanking and the best-effort log (#258).
 *
 * The processed field shape (`label`, `type`, `required`, `value`, `uniqueID`, `name`, `file_name`) and
 * the form lookup (`kadence_form` post, first block `kadence/advanced-form`) are those of Kadence Blocks
 * 3.9.3 `includes/advanced-form/advanced-form-ajax.php`. `get_post()` and `parse_blocks()` are doubles.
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
			public static function dispatch_form_submission( $platform, $form_id, $attribution, $context = array() ) {
				$GLOBALS['clicktrail_test_dispatches'][] = array( $platform, $form_id, $attribution, $context );
			}
		}
	}
}

namespace CLICUTCL\Integrations\Forms {
	// In the isolated child process only this file is loaded.
	if ( ! function_exists( __NAMESPACE__ . '\add_filter' ) ) {
		function add_filter( $tag, $callback, $priority = 10, $accepted_args = 1 ) {
			$GLOBALS['ct_kadence_hooks'][] = array( 'filter', $tag, $priority, $accepted_args );
			return true;
		}
	}
	if ( ! function_exists( __NAMESPACE__ . '\add_action' ) ) {
		function add_action( $tag, $callback, $priority = 10, $accepted_args = 1 ) {
			$GLOBALS['ct_kadence_hooks'][] = array( 'action', $tag, $priority, $accepted_args );
			return true;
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
	require_once dirname( __DIR__, 2 ) . '/includes/integrations/forms/class-kadence-forms-adapter.php';

	use CLICUTCL\Integrations\Forms\Kadence_Forms_Adapter;
	use PHPUnit\Framework\TestCase;

	if ( ! function_exists( 'current_time' ) ) {
		function current_time( $type ) {
			return '2026-12-10 12:00:00';
		}
	}
	if ( ! function_exists( 'wp_strip_all_tags' ) ) {
		function wp_strip_all_tags( $text ) {
			return trim( strip_tags( (string) $text ) );
		}
	}
	if ( ! function_exists( 'get_post' ) ) {
		function get_post( $post_id ) {
			return $GLOBALS['ct_kadence_posts'][ $post_id ] ?? null;
		}
	}
	if ( ! function_exists( 'parse_blocks' ) ) {
		function parse_blocks( $content ) {
			return json_decode( (string) $content, true );
		}
	}

	/**
	 * Records `$wpdb->insert()` calls.
	 */
	final class ClickTrailKadenceWpdb {
		use \Claim_Options_Wpdb;

		public $prefix  = 'wp_';
		public $options = 'wp_options';
		public $rows    = array();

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
	}

	/**
	 * Skips the identity resolver, which needs the full stack; everything else is real.
	 */
	final class ClickTrailKadenceAdapter extends Kadence_Forms_Adapter {
		protected function resolve_identity_payload( $identity_input = array() ) {
			$GLOBALS['ct_kadence_identity_input'] = $identity_input;
			return array();
		}
	}

	/**
	 * Class KadenceFormsAdapterTest
	 *
	 * @runTestsInSeparateProcesses
	 * @preserveGlobalState disabled
	 */
	final class KadenceFormsAdapterTest extends TestCase {
		/**
		 * Row recorder.
		 *
		 * @var ClickTrailKadenceWpdb
		 */
		private $db;

		protected function setUp(): void {
			require_once dirname( __DIR__ ) . '/helpers/consent-mode-settings-stub.php';
			$_COOKIE = array(
				'attribution' => json_encode(
					array(
						'gclid'     => 'abc',
						'ft_source' => 'google',
						'lt_source' => 'bing',
					)
				),
			);
			$_POST = array(
				'_kb_adv_form_id'      => '77_1a2b',
				'_kb_adv_form_post_id' => '77',
			);
			$GLOBALS['clicktrail_test_consent_required']     = false;
			$GLOBALS['clicktrail_test_consent_mode_enabled'] = false;
			$GLOBALS['clicktrail_test_filters']              = array();
			$GLOBALS['clicktrail_test_transients']           = array();
			$GLOBALS['clicktrail_test_dispatches']           = array();
			$GLOBALS['clicktrail_test_actions']              = array();
			$GLOBALS['ct_kadence_hooks']                     = array();
			$GLOBALS['ct_kadence_posts']                     = array( 77 => self::form_post() );
			$this->db                                        = new ClickTrailKadenceWpdb();
			$GLOBALS['wpdb']                                 = $this->db;
		}

		private static function block( string $type, array $attrs ): array {
			return array(
				'blockName'   => 'kadence/advanced-form-' . $type,
				'attrs'       => $attrs,
				'innerBlocks' => array(),
			);
		}

		/**
		 * Form post: name, email, three ct_* Hidden fields (one nested in a row layout), a visitor
		 * `ct_company` field and the submit button.
		 */
		private static function form_post(): object {
			$blocks = array(
				array(
					'blockName'   => 'kadence/advanced-form',
					'attrs'       => array( 'id' => 77 ),
					'innerBlocks' => array(
						self::block( 'text', array( 'uniqueID' => '77_a', 'label' => 'Name' ) ),
						self::block( 'email', array( 'uniqueID' => '77_b', 'label' => 'Email' ) ),
						self::block( 'hidden', array( 'uniqueID' => '77_c', 'inputName' => 'ct_lt_source', 'label' => 'Last source' ) ),
						self::block( 'hidden', array( 'uniqueID' => '77_d', 'inputName' => 'ct_lt_term' ) ),
						array(
							'blockName'   => 'kadence/rowlayout',
							'attrs'       => array(),
							'innerBlocks' => array(
								self::block( 'hidden', array( 'uniqueID' => '77_e', 'inputName' => 'ct_ft_source', 'label' => '<b>First</b> source' ) ),
							),
						),
						self::block( 'text', array( 'uniqueID' => '77_f', 'inputName' => 'ct_company', 'label' => 'Company' ) ),
						self::block( 'submit', array( 'uniqueID' => '77_g', 'inputName' => 'ct_gclid' ) ),
					),
				),
			);

			return (object) array(
				'post_type'    => 'kadence_form',
				'post_content' => json_encode( $blocks ),
			);
		}

		private static function field( string $type, string $name, string $value, string $label = '' ): array {
			return array(
				'label'     => $label,
				'type'      => $type,
				'required'  => false,
				'value'     => $value,
				'uniqueID'  => '77_x',
				'name'      => $name,
				'file_name' => '',
			);
		}

		/**
		 * What Kadence passes when `ct_lt_source` was posted from cached HTML and the other ct_* fields
		 * were posted empty (so Kadence dropped them).
		 */
		private static function processed(): array {
			return array(
				self::field( 'text', 'field77_a', 'Jonas', 'Name' ),
				self::field( 'email', 'field77_b', 'jonas@example.com', 'Email' ),
				self::field( 'hidden', 'ct_lt_source', 'visitor-a', 'Last source' ),
				self::field( 'text', 'ct_company', 'Acme', 'Company' ),
			);
		}

		private function adapter(): Kadence_Forms_Adapter {
			return new ClickTrailKadenceAdapter();
		}

		/**
		 * Value per field name.
		 */
		private static function values( array $fields ): array {
			return array_column( $fields, 'value', 'name' );
		}

		public function test_the_filter_fills_from_the_cookie_and_adds_back_dropped_ct_fields(): void {
			$out    = $this->adapter()->refresh_processed_fields( self::processed() );
			$values = self::values( $out );

			$this->assertSame( 'bing', $values['ct_lt_source'], 'The cookie replaces a value posted from cached HTML.' );
			$this->assertSame( 'google', $values['ct_ft_source'], 'A ct_* field Kadence dropped is added back with the cookie value.' );
			$this->assertSame( '', $values['ct_lt_term'], 'A dropped field the cookie lacks is added back blank.' );
			$this->assertSame( 'Acme', $values['ct_company'], 'A visitor field that only starts with ct_ is never touched.' );
			$this->assertSame( 'Jonas', $values['field77_a'] );
			$this->assertArrayNotHasKey( 'ct_gclid', $values, 'The submit button is not a field.' );
			$this->assertCount( 6, $out );

			$added = $out[4];
			$this->assertSame( array( 'label', 'type', 'required', 'value', 'uniqueID', 'name', 'file_name' ), array_keys( $added ), 'Added entries have Kadence\'s processed-field shape.' );
			$this->assertSame( 'ct_lt_term', $added['name'] );
			$this->assertSame( 'ct_lt_term', $added['label'], 'Without a label the field name is the label in the email.' );
			$this->assertSame( 'hidden', $added['type'] );
			$this->assertSame( 'First source', $out[5]['label'] );
		}

		public function test_a_form_without_a_ct_field_is_unchanged(): void {
			$fields = array( self::field( 'text', 'field77_a', 'Jonas', 'Name' ) );
			$GLOBALS['ct_kadence_posts'][77]->post_content = json_encode(
				array(
					array(
						'blockName'   => 'kadence/advanced-form',
						'attrs'       => array(),
						'innerBlocks' => array( self::block( 'text', array( 'uniqueID' => '77_a' ) ) ),
					),
				)
			);

			$this->assertSame( $fields, $this->adapter()->refresh_processed_fields( $fields ) );
		}

		public function test_only_a_kadence_form_post_is_read_for_dropped_fields(): void {
			$GLOBALS['ct_kadence_posts'][77]->post_type = 'page';

			$values = self::values( $this->adapter()->refresh_processed_fields( self::processed() ) );

			$this->assertSame( 'bing', $values['ct_lt_source'], 'Listed fields are still refreshed.' );
			$this->assertArrayNotHasKey( 'ct_ft_source', $values );
		}

		public function test_no_cookie_blanks_the_fields_unless_the_js_fill_marker_is_posted(): void {
			$_COOKIE = array();
			$values  = self::values( $this->adapter()->refresh_processed_fields( self::processed() ) );
			$this->assertSame( '', $values['ct_lt_source'], 'No cookie, no marker: blank.' );
			$this->assertSame( '', $values['ct_ft_source'] );

			$_POST['ct_fill_source'] = 'js';
			$values                  = self::values( $this->adapter()->refresh_processed_fields( self::processed() ) );
			$this->assertSame( 'visitor-a', $values['ct_lt_source'], 'No cookie but the Injector marker: the posted value is kept.' );
			$this->assertSame( '', $values['ct_ft_source'], 'A field posted empty stays empty.' );
			$this->assertArrayNotHasKey( 'ct_fill_source', $values, 'The marker is not a form field, so Kadence never lists or mails it.' );

			$_POST['ct_fill_source'] = 'nope';
			$values                  = self::values( $this->adapter()->refresh_processed_fields( self::processed() ) );
			$this->assertSame( '', $values['ct_lt_source'], 'Only `js` counts as the marker.' );
		}

		public function test_denied_consent_blanks_every_ct_entry_and_logs_nothing(): void {
			$GLOBALS['clicktrail_test_consent_required']     = true;
			$GLOBALS['clicktrail_test_consent_mode_enabled'] = true;
			$_COOKIE['production_consent']                   = 'denied';
			$_POST['ct_fill_source']                         = 'js';
			$adapter                                         = $this->adapter();

			$out    = $adapter->refresh_processed_fields( self::processed() );
			$values = self::values( $out );
			$adapter->on_submission( array(), $out, 77 );

			foreach ( array( 'ct_lt_source', 'ct_lt_term', 'ct_ft_source' ) as $name ) {
				$this->assertSame( '', $values[ $name ], "$name is blank before Kadence mails it." );
			}
			$this->assertSame( 'Acme', $values['ct_company'] );
			$this->assertSame( array(), $this->db->rows );
			$this->assertSame( array(), $GLOBALS['clicktrail_test_dispatches'] );
		}

		public function test_the_submission_is_logged_without_an_entry_id_and_a_repeat_is_deduped(): void {
			$adapter = $this->adapter();
			$out     = $adapter->refresh_processed_fields( self::processed() );
			$adapter->on_submission( array(), $out, '77' );

			$this->assertCount( 1, $this->db->rows );
			$data = json_decode( $this->db->rows[0]['data']['event_data'], true );
			$this->assertSame( 'kadence_forms', $data['platform'] );
			$this->assertSame( 77, $data['form_id'] );
			$this->assertArrayNotHasKey( 'entry_id', $data, 'Kadence Blocks free has no entry ID.' );
			$this->assertSame( array( 'gclid' => 'abc', 'ft_source' => 'google', 'lt_source' => 'bing' ), $data['attribution'] );
			$this->assertSame( 'jonas@example.com', $GLOBALS['ct_kadence_identity_input']['email'], 'The Email field type is an identity candidate.' );
			$this->assertArrayNotHasKey( 'ct_lt_source', $GLOBALS['ct_kadence_identity_input'] );

			$out = $adapter->refresh_processed_fields( self::processed() );
			$adapter->on_submission( array(), $out, '77' );
			$this->assertCount( 1, $this->db->rows, 'A repeat inside the best-effort window writes no second row.' );
			$this->assertCount( 1, $GLOBALS['clicktrail_test_dispatches'] );
		}

		public function test_no_cookie_and_no_marker_logs_nothing(): void {
			$_COOKIE = array();
			$adapter = $this->adapter();

			$adapter->on_submission( array(), $adapter->refresh_processed_fields( self::processed() ), 77 );

			$this->assertSame( array(), $this->db->rows );
		}

		public function test_non_array_input_is_returned_untouched(): void {
			$this->assertSame( 'x', $this->adapter()->refresh_processed_fields( 'x' ) );
		}

		public function test_hooks_are_the_verified_names_with_matching_arity(): void {
			( new Kadence_Forms_Adapter() )->register_hooks();

			$this->assertSame(
				array(
					array( 'filter', 'kadence_blocks_advanced_form_processed_fields', 10, 1 ),
					array( 'action', 'kadence_blocks_advanced_form_submission', 10, 3 ),
				),
				$GLOBALS['ct_kadence_hooks']
			);
		}

		public function test_the_adapter_is_inert_without_the_vendor_plugin(): void {
			$adapter = new Kadence_Forms_Adapter();

			$this->assertFalse( $adapter->is_active() );
			$this->assertSame( 'form', $adapter->populate_fields( 'form' ), 'No render output: nothing to leak into cached HTML.' );
		}
	}
}
