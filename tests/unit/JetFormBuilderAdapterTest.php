<?php
/**
 * JetFormBuilder: submit-time fill of ct_* fields, consent blanking and the once-per-record log (#258).
 *
 * `jet_fb_context()` and `jet_fb_handler()` are doubles of the JetFormBuilder 3.6.8.4 API the adapter
 * calls: `iterate_fields_types()`, `get_value()`, `get_request()`, `update_request()` and
 * `resolve_request()` on the Parser_Context, `$is_success` and `get_form_id()` on the Form_Handler.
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
			$GLOBALS['ct_jfb_hooks'][] = array( 'filter', $tag, $priority, $accepted_args );
			return true;
		}
	}
	if ( ! function_exists( __NAMESPACE__ . '\add_action' ) ) {
		function add_action( $tag, $callback, $priority = 10, $accepted_args = 1 ) {
			$GLOBALS['ct_jfb_hooks'][] = array( 'action', $tag, $priority, $accepted_args );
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
	require_once dirname( __DIR__, 2 ) . '/includes/integrations/forms/class-jetformbuilder-adapter.php';

	use CLICUTCL\Integrations\Forms\JetFormBuilder_Adapter;
	use PHPUnit\Framework\TestCase;

	if ( ! function_exists( 'current_time' ) ) {
		function current_time( $type ) {
			return '2026-12-10 12:00:00';
		}
	}

	/**
	 * Parser_Context double: top-level fields by name, plus the raw POST.
	 */
	final class ClickTrailJfbContext {
		/** @var array<string,array{type:string,value:mixed}> */
		public $fields = array();
		/** @var array<string,mixed> */
		public $raw = array();
		/** @var array<int,array{0:mixed,1:string}> */
		public $updates = array();

		public function iterate_fields_types(): \Generator {
			foreach ( $this->fields as $name => $field ) {
				yield $name => $field['type'];
			}
		}

		public function get_value( $name = '' ) {
			return $this->fields[ $name ]['value'] ?? ( $this->raw[ $name ] ?? '' );
		}

		public function get_request( string $name = '' ) {
			if ( $name && array_key_exists( $name, $this->raw ) ) {
				return $this->raw[ $name ];
			}
			return $this->fields[ $name ]['value'] ?? '';
		}

		public function update_request( $value, $name = '' ) {
			$this->updates[] = array( $value, $name );
			if ( isset( $this->fields[ $name ] ) ) {
				$this->fields[ $name ]['value'] = $value;
			} else {
				// JetFormBuilder stores a plain value for an unknown name: the adapter must never do this.
				$this->fields[ $name ] = array( 'type' => '', 'value' => $value );
			}
		}

		public function resolve_request(): array {
			return array_map(
				static function ( $field ) {
					return $field['value'];
				},
				$this->fields
			);
		}
	}

	/**
	 * Form_Handler double.
	 */
	final class ClickTrailJfbHandler {
		public $is_success = false;
		public $form_id    = 31;

		public function get_form_id() {
			return $this->form_id;
		}
	}

	if ( ! function_exists( 'jet_fb_context' ) ) {
		function jet_fb_context() {
			return $GLOBALS['ct_jfb_context'];
		}
	}
	if ( ! function_exists( 'jet_fb_handler' ) ) {
		function jet_fb_handler() {
			return $GLOBALS['ct_jfb_handler'];
		}
	}

	/**
	 * Records `$wpdb->insert()` calls.
	 */
	final class ClickTrailJfbWpdb {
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
	final class ClickTrailJfbAdapter extends JetFormBuilder_Adapter {
		protected function resolve_identity_payload( $identity_input = array() ) {
			$GLOBALS['ct_jfb_identity_input'] = $identity_input;
			return array();
		}
	}

	/**
	 * Class JetFormBuilderAdapterTest
	 *
	 * @runTestsInSeparateProcesses
	 * @preserveGlobalState disabled
	 */
	final class JetFormBuilderAdapterTest extends TestCase {
		/**
		 * Row recorder.
		 *
		 * @var ClickTrailJfbWpdb
		 */
		private $db;

		/**
		 * Request context double.
		 *
		 * @var ClickTrailJfbContext
		 */
		private $context;

		/**
		 * Handler double.
		 *
		 * @var ClickTrailJfbHandler
		 */
		private $handler;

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
			$GLOBALS['clicktrail_test_consent_required']     = false;
			$GLOBALS['clicktrail_test_consent_mode_enabled'] = false;
			$GLOBALS['clicktrail_test_filters']              = array();
			$GLOBALS['clicktrail_test_transients']           = array();
			$GLOBALS['clicktrail_test_dispatches']           = array();
			$GLOBALS['clicktrail_test_actions']              = array();
			$GLOBALS['ct_jfb_hooks']                         = array();

			$this->context         = new ClickTrailJfbContext();
			$this->context->fields = array(
				'name'         => array( 'type' => 'text-field', 'value' => 'Jonas' ),
				'email'        => array( 'type' => 'text-field', 'value' => 'jonas@example.com' ),
				'ct_lt_source' => array( 'type' => 'hidden-field', 'value' => 'visitor-a' ),
				'ct_lt_term'   => array( 'type' => 'hidden-field', 'value' => 'stale' ),
				'ct_ft_source' => array( 'type' => 'hidden-field', 'value' => '' ),
				'ct_company'   => array( 'type' => 'text-field', 'value' => 'Acme' ),
			);
			$this->context->raw    = array_merge( $this->context->resolve_request(), array( '__form_id' => '31' ) );
			$this->handler         = new ClickTrailJfbHandler();
			$GLOBALS['ct_jfb_context'] = $this->context;
			$GLOBALS['ct_jfb_handler'] = $this->handler;

			$this->db        = new ClickTrailJfbWpdb();
			$GLOBALS['wpdb'] = $this->db;
		}

		private function adapter(): JetFormBuilder_Adapter {
			return new ClickTrailJfbAdapter();
		}

		private function value( string $name ) {
			return $this->context->fields[ $name ]['value'];
		}

		/**
		 * Run one JetFormBuilder submission: before-send, then (on success) Save Form Record, then after-send.
		 */
		private function submit( JetFormBuilder_Adapter $adapter, bool $success = true, int $record_id = 42 ): void {
			$adapter->refresh_request( $this->handler );
			$this->handler->is_success = $success;
			if ( $record_id > 0 ) {
				$adapter->on_record_saved( $record_id, $this->context->resolve_request() );
			}
			$adapter->on_submission( $this->handler, $success );
		}

		private function logged(): array {
			return json_decode( $this->db->rows[0]['data']['event_data'], true );
		}

		public function test_before_send_fills_each_ct_field_from_the_cookie_and_blanks_keys_it_lacks(): void {
			$this->adapter()->refresh_request( $this->handler );

			$this->assertSame( 'bing', $this->value( 'ct_lt_source' ), 'The cookie replaces a value posted from cached HTML.' );
			$this->assertSame( 'google', $this->value( 'ct_ft_source' ), 'An empty posted value is filled from the cookie.' );
			$this->assertSame( '', $this->value( 'ct_lt_term' ), 'A key the cookie lacks is blank (#152).' );
			$this->assertSame( 'Jonas', $this->value( 'name' ) );
			$this->assertSame( 'Acme', $this->value( 'ct_company' ), 'A visitor field that only starts with ct_ is never touched.' );
			$this->assertSame(
				array( 'ct_lt_source', 'ct_lt_term', 'ct_ft_source' ),
				array_column( $this->context->updates, 1 ),
				'Only the form\'s own ct_<mapped key> fields are updated; none is added.'
			);
		}

		public function test_a_form_without_a_ct_field_is_not_touched(): void {
			$this->context->fields = array( 'name' => array( 'type' => 'text-field', 'value' => 'Jonas' ) );

			$this->adapter()->refresh_request( $this->handler );

			$this->assertSame( array(), $this->context->updates );
		}

		public function test_no_cookie_blanks_the_fields_unless_the_js_fill_marker_is_posted(): void {
			$_COOKIE = array();
			$this->adapter()->refresh_request( $this->handler );
			$this->assertSame( '', $this->value( 'ct_lt_source' ), 'No cookie, no marker: blank.' );
			$this->assertSame( '', $this->value( 'ct_lt_term' ) );

			$this->setUp();
			$_COOKIE                                 = array();
			$this->context->raw['ct_fill_source']    = 'js';
			$this->adapter()->refresh_request( $this->handler );
			$this->assertSame( 'visitor-a', $this->value( 'ct_lt_source' ), 'No cookie but the Injector marker: the posted value is kept.' );
			$this->assertSame( 'stale', $this->value( 'ct_lt_term' ) );
			$this->assertArrayNotHasKey( 'ct_fill_source', $this->context->resolve_request(), 'The marker is not a form field, so no action or record receives it.' );

			$this->setUp();
			$_COOKIE                              = array();
			$this->context->raw['ct_fill_source'] = 'nope';
			$this->adapter()->refresh_request( $this->handler );
			$this->assertSame( '', $this->value( 'ct_lt_source' ), 'Only `js` counts as the marker.' );
		}

		public function test_a_readable_cookie_overrides_the_marker(): void {
			$this->context->raw['ct_fill_source'] = 'js';
			$this->adapter()->refresh_request( $this->handler );

			$this->assertSame( 'bing', $this->value( 'ct_lt_source' ) );
			$this->assertSame( '', $this->value( 'ct_lt_term' ), 'The cookie is authoritative even with the marker.' );
		}

		public function test_denied_consent_blanks_every_ct_field_and_logs_nothing(): void {
			$GLOBALS['clicktrail_test_consent_required']     = true;
			$GLOBALS['clicktrail_test_consent_mode_enabled'] = true;
			$_COOKIE['production_consent']                   = 'denied';
			$this->context->raw['ct_fill_source']            = 'js';

			$this->submit( $this->adapter() );

			foreach ( array( 'ct_lt_source', 'ct_lt_term', 'ct_ft_source' ) as $name ) {
				$this->assertSame( '', $this->value( $name ), "$name is blank before the actions run." );
			}
			$this->assertSame( 'Acme', $this->value( 'ct_company' ) );
			$this->assertSame( array(), $this->db->rows );
			$this->assertSame( array(), $GLOBALS['clicktrail_test_dispatches'] );
		}

		public function test_save_record_logs_once_with_the_record_id_and_after_send_does_not_log_again(): void {
			$this->submit( $this->adapter() );

			$this->assertCount( 1, $this->db->rows );
			$data = $this->logged();
			$this->assertSame( 'jetformbuilder', $data['platform'] );
			$this->assertSame( 31, $data['form_id'] );
			$this->assertSame( 42, $data['entry_id'] );
			$this->assertSame( array( 'gclid' => 'abc', 'ft_source' => 'google', 'lt_source' => 'bing' ), $data['attribution'] );
			$this->assertSame( 'jonas@example.com', $GLOBALS['ct_jfb_identity_input']['email'] );
			$this->assertCount( 1, $GLOBALS['clicktrail_test_dispatches'] );
		}

		public function test_a_repeat_for_the_same_record_is_a_duplicate(): void {
			$adapter = $this->adapter();
			$this->submit( $adapter );
			$this->submit( $adapter );
			$this->submit( $this->adapter() );

			$this->assertCount( 1, $this->db->rows, 'Record 42 was already logged: no second row.' );
			$this->assertCount( 1, $GLOBALS['clicktrail_test_dispatches'] );

			$this->submit( $adapter, true, 43 );
			$this->assertCount( 2, $this->db->rows, 'Another record is another submission.' );
		}

		public function test_without_save_form_record_a_success_is_logged_best_effort(): void {
			$this->submit( $this->adapter(), true, 0 );

			$this->assertCount( 1, $this->db->rows );
			$data = $this->logged();
			$this->assertArrayNotHasKey( 'entry_id', $data );
			$this->assertSame( 'bing', $data['attribution']['lt_source'] );

			$this->submit( $this->adapter(), true, 0 );
			$this->assertCount( 1, $this->db->rows, 'The same values inside the dedupe window are a repeat.' );
		}

		public function test_a_failed_submission_logs_nothing(): void {
			$this->submit( $this->adapter(), false );

			$this->assertSame( array(), $this->db->rows, 'Save Form Record also runs for failures: is_success gates it.' );
			$this->assertSame( array(), $GLOBALS['clicktrail_test_dispatches'] );
		}

		public function test_no_cookie_and_no_marker_logs_nothing(): void {
			$_COOKIE = array();

			$this->submit( $this->adapter() );

			$this->assertSame( array(), $this->db->rows );
		}

		public function test_no_cookie_with_the_marker_logs_the_kept_values(): void {
			$_COOKIE                              = array();
			$this->context->raw['ct_fill_source'] = 'js';

			$this->submit( $this->adapter() );

			$this->assertSame( array( 'lt_source' => 'visitor-a', 'lt_term' => 'stale' ), $this->logged()['attribution'] );
		}

		public function test_hooks_are_the_verified_names_with_matching_arity(): void {
			( new JetFormBuilder_Adapter() )->register_hooks();

			$this->assertSame(
				array(
					array( 'action', 'jet-form-builder/form-handler/before-send', 10, 1 ),
					array( 'action', 'jet-form-builder/form-record/save-record-action', 10, 2 ),
					array( 'action', 'jet-form-builder/form-handler/after-send', 10, 2 ),
				),
				$GLOBALS['ct_jfb_hooks']
			);
		}

		public function test_the_adapter_renders_nothing(): void {
			$adapter = new JetFormBuilder_Adapter();

			$this->assertSame( 'JetFormBuilder', $adapter->get_platform_name() );
			$this->assertSame( 'form', $adapter->populate_fields( 'form' ), 'No render output: nothing to leak into cached HTML.' );
		}
	}
}
