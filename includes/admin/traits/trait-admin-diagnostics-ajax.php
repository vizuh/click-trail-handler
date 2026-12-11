<?php
/**
 * Admin diagnostics/ajax trait.
 *
 * @package ClickTrail
 */

namespace CLICUTCL\Admin;

use CLICUTCL\Database\Whatsapp_Ref_Store;
use CLICUTCL\Modules\Consent_Mode\Consent_Mode_Settings;
use CLICUTCL\Modules\GTM\GTM_Settings;
use CLICUTCL\Privacy\Edd_Order_Privacy;
use CLICUTCL\Privacy\User_Registration_Privacy;
use CLICUTCL\Privacy\Woo_Order_Privacy;
use CLICUTCL\Server_Side\Dispatcher;
use CLICUTCL\Server_Side\Queue;
use CLICUTCL\Server_Side\Settings;
use CLICUTCL\Support\Feature_Registry;
use CLICUTCL\Tracking\Settings as Tracking_Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait Admin_Diagnostics_Ajax_Trait {

	/**
	 * Handle the AJAX request that records whether PII risk was detected.
	 *
	 * @return void
	 */
	public function ajax_log_pii_risk() {
		check_ajax_referer( 'clicutcl_pii_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Forbidden', 'click-trail-handler' ) ), 403 );
		}

		// OPTIMIZATION: Check if already detected to save DB writes.
		if ( get_option( 'clicutcl_pii_risk_detected' ) ) {
			wp_send_json_success();
		}

		$pii_found = isset( $_POST['pii_found'] ) ? filter_var( wp_unslash( $_POST['pii_found'] ), FILTER_VALIDATE_BOOLEAN ) : false;

		if ( $pii_found ) {
			update_option( 'clicutcl_pii_risk_detected', true, false );
			wp_send_json_success();
		}
		wp_send_json_error();
	}

	/**
	 * Render the admin notice warning about detected PII risk.
	 *
	 * @return void
	 */
	public function display_pii_warning() {
		if ( get_option( 'clicutcl_pii_risk_detected' ) ) {
			$diagnostics_url = admin_url( 'admin.php?page=clicutcl-diagnostics' );
			$settings_url    = admin_url( 'admin.php?page=clicutcl-settings&tab=capture' );
			?>
			<div class="notice notice-error is-dismissible">
				<p><strong><?php esc_html_e( 'ClickTrail Audit detected PII risk on your Thank You page. Your tracking may be deactivated by Google.', 'click-trail-handler' ); ?></strong></p>
				<p>
					<a href="<?php echo esc_url( $diagnostics_url ); ?>" class="button button-primary">
						<?php esc_html_e( 'Open Diagnostics', 'click-trail-handler' ); ?>
					</a>
					<a href="<?php echo esc_url( $settings_url ); ?>" class="button button-secondary">
						<?php esc_html_e( 'Review Tracking Settings', 'click-trail-handler' ); ?>
					</a>
				</p>
			</div>
			<?php
		}
	}

	/**
	 * Handle the AJAX request that performs a server-side endpoint health check.
	 *
	 * @return void
	 */
	public function ajax_test_endpoint() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Forbidden', 'click-trail-handler' ) ), 403 );
		}
		check_ajax_referer( 'clicutcl_diag', 'nonce' );

		$result = Dispatcher::health_check();

		if ( $result->skipped ) {
			wp_send_json_error(
				array(
					'message' => __( 'Server-side adapter not configured.', 'click-trail-handler' ),
				)
			);
		}

		if ( $result->success ) {
			wp_send_json_success(
				array(
					// translators: %1$d: HTTP status code.
					'message' => sprintf( __( 'Endpoint reachable (HTTP %1$d).', 'click-trail-handler' ), (int) $result->status ),
				)
			);
		}

		wp_send_json_error(
			array(
				// translators: %1$d: HTTP status code, %2$s: error message.
				'message' => sprintf( __( 'Endpoint error (HTTP %1$d): %2$s', 'click-trail-handler' ), (int) $result->status, $result->message ),
			)
		);
	}

	/**
	 * Handle the AJAX request that toggles temporary debug mode on or off.
	 *
	 * @return void
	 */
	public function ajax_toggle_debug() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Forbidden', 'click-trail-handler' ) ), 403 );
		}
		check_ajax_referer( 'clicutcl_diag', 'nonce' );

		$mode = isset( $_POST['mode'] ) ? sanitize_text_field( wp_unslash( $_POST['mode'] ) ) : 'on';
		if ( 'off' === $mode ) {
			delete_transient( 'clicutcl_debug_until' );
			wp_send_json_success( array( 'message' => __( 'Debug disabled.', 'click-trail-handler' ) ) );
		}

		$until = time() + ( 15 * MINUTE_IN_SECONDS );
		set_transient( 'clicutcl_debug_until', $until, 15 * MINUTE_IN_SECONDS );
		wp_send_json_success( array( 'message' => __( 'Debug enabled for 15 minutes.', 'click-trail-handler' ) ) );
	}

	/**
	 * Purge local tracking data (events, queue, diagnostics transients).
	 *
	 * @return void
	 */
	public function ajax_purge_tracking_data() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Forbidden', 'click-trail-handler' ) ), 403 );
		}
		check_ajax_referer( 'clicutcl_diag', 'nonce' );

		global $wpdb;

		$events_table = $wpdb->prefix . 'clicutcl_events';
		$queue_table  = $wpdb->prefix . 'clicutcl_queue';
		$touch_table  = $wpdb->prefix . 'clicutcl_touch_events';
		$errors       = array();

		// Clear plugin-owned event and retry tables if present.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$events_ready = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $events_table ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$queue_ready = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $queue_table ) );
		if ( $events_ready === $events_table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name from $wpdb->prefix.
			$result = $wpdb->query( "TRUNCATE TABLE {$events_table}" );
			if ( false === $result ) {
				$errors[] = 'events_truncate_failed';
			}
		}
		if ( $queue_ready === $queue_table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name from $wpdb->prefix.
			$result = $wpdb->query( "TRUNCATE TABLE {$queue_table}" );
			if ( false === $result ) {
				$errors[] = 'queue_truncate_failed';
			}
		}

		// Structured touch events are part of the same local purge surface.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$touch_ready = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $touch_table ) );
		if ( $touch_ready === $touch_table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name from $wpdb->prefix.
			$result = $wpdb->query( "TRUNCATE TABLE {$touch_table}" );
			if ( false === $result ) {
				$errors[] = 'touch_events_truncate_failed';
			}
		}

		// WhatsApp reference codes are local tracking data too.
		$whatsapp_table = Whatsapp_Ref_Store::table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$whatsapp_ready = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $whatsapp_table ) );
		if ( $whatsapp_ready === $whatsapp_table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name from $wpdb->prefix.
			$result = $wpdb->query( "TRUNCATE TABLE {$whatsapp_table}" );
			if ( false === $result ) {
				$errors[] = 'whatsapp_refs_truncate_failed';
			}
		}

		delete_transient( 'clicutcl_last_error' );
		delete_transient( 'clicutcl_dispatch_buffer' );
		delete_transient( 'clicutcl_failure_telemetry' );
		delete_transient( 'clicutcl_failure_flush_lock' );
		delete_transient( 'clicutcl_v2_dedup_stats' );
		delete_transient( 'clicutcl_v2_events_buffer' );

		// Remove legacy fallback options if present.
		delete_option( 'clicutcl_last_error' );
		delete_option( 'clicutcl_dispatch_log' );
		delete_option( 'clicutcl_attempts' );

		$woo_purge = ( new Woo_Order_Privacy() )->purge_all_order_metadata();
		if ( ! empty( $woo_purge['remaining'] ) ) {
			$errors[] = 'woocommerce_order_meta_purge_incomplete';
		}

		$edd_purge = ( new Edd_Order_Privacy() )->purge_all_order_metadata();
		if ( ! empty( $edd_purge['remaining'] ) ) {
			$errors[] = 'edd_order_meta_purge_incomplete';
		}

		$user_purge = ( new User_Registration_Privacy() )->purge_all_user_metadata();
		if ( ! empty( $user_purge['remaining'] ) ) {
			$errors[] = 'registration_user_meta_purge_incomplete';
		}

		if ( ! empty( $errors ) ) {
			wp_send_json_error(
				array(
					'message' => __( 'Could not purge all tracking tables.', 'click-trail-handler' ),
					'errors'  => $errors,
				),
				500
			);
		}

		wp_send_json_success(
			array(
				'message' => __( 'Tracking data purged.', 'click-trail-handler' ),
			)
		);
	}

	/**
	 * AJAX: requeue dead-letter (failed) delivery rows for another round of attempts.
	 *
	 * @return void
	 */
	public function ajax_requeue_failed_deliveries() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Forbidden', 'click-trail-handler' ) ), 403 );
		}
		check_ajax_referer( 'clicutcl_diag', 'nonce' );

		if ( ! class_exists( 'CLICUTCL\\Server_Side\\Queue' ) ) {
			wp_send_json_error( array( 'message' => __( 'Queue is unavailable.', 'click-trail-handler' ) ) );
		}

		$requeued = \CLICUTCL\Server_Side\Queue::requeue_failed();

		wp_send_json_success(
			array(
				/* translators: %d: number of failed delivery rows requeued for retry. */
				'message'  => sprintf( _n( '%d failed delivery requeued.', '%d failed deliveries requeued.', $requeued, 'click-trail-handler' ), $requeued ),
				'requeued' => $requeued,
			)
		);
	}

	/**
	 * Return unified admin settings via AJAX.
	 *
	 * @return void
	 */
	public function ajax_get_admin_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Forbidden', 'click-trail-handler' ) ), 403 );
		}
		check_ajax_referer( 'clicutcl_admin_settings', 'nonce' );

		wp_send_json_success(
			array(
				'settings' => $this->get_unified_admin_settings(),
			)
		);
	}

	/**
	 * Save unified admin settings via AJAX.
	 *
	 * @return void
	 */
	public function ajax_save_admin_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Forbidden', 'click-trail-handler' ) ), 403 );
		}
		check_ajax_referer( 'clicutcl_admin_settings', 'nonce' );

		// Decode the raw JSON first: sanitize_text_field() on the encoded string would strip percent-octets
		// and <...> spans, collapse whitespace and corrupt escapes inside secrets and URLs. Per-field
		// sanitisers run in save_unified_admin_settings().
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce verified above; JSON is decoded here and every field is sanitised by its own setting sanitiser.
		$raw     = isset( $_POST['settings'] ) && is_string( $_POST['settings'] ) ? wp_unslash( $_POST['settings'] ) : '';
		$decoded = json_decode( $raw, true );
		if ( ! is_array( $decoded ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid settings payload.', 'click-trail-handler' ) ), 400 );
		}

		wp_send_json_success(
			array(
				'message'  => __( 'Settings saved.', 'click-trail-handler' ),
				'settings' => $this->save_unified_admin_settings( $decoded ),
			)
		);
	}

	/**
	 * Run the interactive conflict scan.
	 *
	 * @return void
	 */
	public function ajax_conflict_scan() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error(
				array(
					'code'    => 'forbidden',
					'message' => __( 'Forbidden', 'click-trail-handler' ),
				),
				403
			);
		}
		check_ajax_referer( 'clicutcl_diag', 'nonce' );

		try {
			$payload = $this->conflict_scan_payload();
		} catch ( \Throwable $e ) {
			// A thrown error used to surface only as the generic "Conflict scan failed." Keep the cause
			// in Diagnostics' last error so a later copy of the page still has it.
			$detail = sprintf( '%s (%s:%d)', $e->getMessage(), basename( $e->getFile() ), $e->getLine() );
			Dispatcher::record_last_error( 'conflict_scan_failed', 'Conflict scan: ' . $detail );
			wp_send_json_error(
				array(
					'code'    => 'conflict_scan_failed',
					/* translators: %s: PHP error message, file and line. */
					'message' => sprintf( __( 'The scan stopped with a PHP error: %s', 'click-trail-handler' ), $detail ),
				),
				500
			);
		}

		wp_send_json_success( $payload );
	}

	/**
	 * Build the conflict scan response payload.
	 *
	 * @return array{message: string, html: string, report: array}
	 */
	protected function conflict_scan_payload(): array {
		$report = $this->build_conflict_scan_report();

		return array(
			'message' => isset( $report['summary'] ) ? $report['summary'] : '',
			'html'    => $this->render_conflict_scan_results( $report ),
			'report'  => $report,
		);
	}

	/**
	 * Run sGTM preview and setup checks against the current admin payload.
	 *
	 * @return void
	 */
	public function ajax_sgtm_preview_check() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Forbidden', 'click-trail-handler' ) ), 403 );
		}
		check_ajax_referer( 'clicutcl_admin_settings', 'nonce' );

		$settings = $this->get_unified_admin_settings();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce verified above; raw JSON is decoded before recursive sanitization.
		$raw = isset( $_POST['settings'] ) ? wp_unslash( $_POST['settings'] ) : '';
		if ( is_string( $raw ) && '' !== trim( $raw ) ) {
			$decoded = json_decode( $raw, true );
			if ( is_array( $decoded ) ) {
				$settings = array_replace_recursive( $settings, $decoded );
			}
		}

		$report = $this->build_sgtm_preview_report( $settings );
		wp_send_json_success(
			array(
				'message' => $report['summary'] ?? '',
				'report'  => $report,
			)
		);
	}

	/**
	 * List Gravity Forms, WPForms, Formidable and Forminator forms with their ct_* field state (#247).
	 *
	 * @return void
	 */
	public function ajax_list_form_connections() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Forbidden', 'click-trail-handler' ) ), 403 );
		}
		check_ajax_referer( 'clicutcl_admin_settings', 'nonce' );

		wp_send_json_success(
			array(
				'standard' => array_map( static fn( $key ) => 'ct_' . $key, Form_Field_Connector::STANDARD_KEYS ),
				'groups'   => ( new Form_Field_Connector() )->list_forms(),
			)
		);
	}

	/**
	 * Add the missing standard ct_* fields to one form (#247). One form per request; never site-wide.
	 *
	 * @return void
	 */
	public function ajax_connect_form_fields() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Forbidden', 'click-trail-handler' ) ), 403 );
		}
		check_ajax_referer( 'clicutcl_admin_settings', 'nonce' );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified above.
		$builder = isset( $_POST['builder'] ) ? sanitize_key( wp_unslash( $_POST['builder'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified above.
		$form_id = isset( $_POST['form_id'] ) ? absint( wp_unslash( $_POST['form_id'] ) ) : 0;

		$result = ( new Form_Field_Connector() )->connect( $builder, $form_id );
		if ( 'error' === $result['status'] ) {
			wp_send_json_error( $result, 400 );
		}
		wp_send_json_success( $result );
	}

	/**
	 * Export a privileged settings backup.
	 *
	 * @return void
	 */
	public function ajax_export_settings_backup() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Forbidden', 'click-trail-handler' ) ), 403 );
		}
		check_ajax_referer( 'clicutcl_diag', 'nonce' );

		$snapshot = $this->build_settings_backup_snapshot();
		$filename = sprintf(
			'clicktrail-backup-%s.json',
			gmdate( 'Ymd-His' )
		);

		wp_send_json_success(
			array(
				'message'  => __( 'Backup prepared.', 'click-trail-handler' ),
				'filename' => $filename,
				'snapshot' => $snapshot,
			)
		);
	}

	/**
	 * Import a privileged settings backup.
	 *
	 * @return void
	 */
	public function ajax_import_settings_backup() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Forbidden', 'click-trail-handler' ) ), 403 );
		}
		check_ajax_referer( 'clicutcl_diag', 'nonce' );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Verified above; backup JSON is decoded before import validation and sanitization.
		$raw = isset( $_POST['snapshot'] ) ? wp_unslash( $_POST['snapshot'] ) : '';
		if ( ! is_string( $raw ) || '' === trim( $raw ) ) {
			wp_send_json_error( array( 'message' => __( 'Missing backup payload.', 'click-trail-handler' ) ), 400 );
		}

		$snapshot = json_decode( $raw, true );
		if ( ! is_array( $snapshot ) ) {
			wp_send_json_error( array( 'message' => __( 'Backup file is not valid JSON.', 'click-trail-handler' ) ), 400 );
		}

		$result = $this->import_settings_backup_snapshot( $snapshot );
		if ( is_wp_error( $result ) ) {
			$status = $result->get_error_data();
			$status = is_array( $status ) && isset( $status['status'] ) ? absint( $status['status'] ) : 400;
			wp_send_json_error(
				array(
					'message' => $result->get_error_message(),
				),
				$status
			);
		}

		wp_send_json_success(
			array(
				'message'  => __( 'Backup restored.', 'click-trail-handler' ),
				'settings' => $this->get_unified_admin_settings(),
			)
		);
	}

	/**
	 * Lookup stored Woo order traces.
	 *
	 * @return void
	 */
	public function ajax_lookup_woo_order_trace() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Forbidden', 'click-trail-handler' ) ), 403 );
		}
		check_ajax_referer( 'clicutcl_diag', 'nonce' );

		if ( ! class_exists( 'WooCommerce' ) || ! class_exists( 'CLICUTCL\\Integrations\\WooCommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'WooCommerce is not active.', 'click-trail-handler' ) ), 400 );
		}

		$order_id = isset( $_POST['order_id'] ) ? absint( wp_unslash( $_POST['order_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified above.
		if ( $order_id < 1 ) {
			wp_send_json_error( array( 'message' => __( 'Enter a valid WooCommerce order ID.', 'click-trail-handler' ) ), 400 );
		}

		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			wp_send_json_error( array( 'message' => __( 'Order not found.', 'click-trail-handler' ) ), 404 );
		}

		$trace_meta = $order->get_meta( \CLICUTCL\Integrations\WooCommerce::TRACE_META_KEY, true );
		$trace_meta = is_array( $trace_meta ) ? $trace_meta : array();
		if ( empty( $trace_meta ) ) {
			wp_send_json_success(
				array(
					'message' => __( 'No ClickTrail traces stored for this order yet.', 'click-trail-handler' ),
					'html'    => $this->render_woo_order_lookup_results( array(), __( 'No ClickTrail traces stored for this order yet.', 'click-trail-handler' ) ),
				)
			);
		}

		$consent_raw       = (string) $order->get_meta( \CLICUTCL\Integrations\WooCommerce::CONSENT_META_KEY, true );
		$consent_decoded   = \CLICUTCL\Consent\Snapshot_V1::normalize( $consent_raw );
		$consent_marketing = ( is_array( $consent_decoded ) && array_key_exists( 'marketing', $consent_decoded ) )
			? ! empty( $consent_decoded['marketing'] )
			: null;

		$lookup = array(
			'order_id'          => $order_id,
			'status'            => sanitize_key( (string) $order->get_status() ),
			'consent_marketing' => $consent_marketing,
			'traces'            => array(),
		);

		foreach ( $trace_meta as $event_name => $trace ) {
			if ( ! is_array( $trace ) ) {
				continue;
			}

			$event_name          = sanitize_key( (string) $event_name );
			$event_id            = isset( $trace['event_id'] ) ? sanitize_text_field( (string) $trace['event_id'] ) : '';
			$queue_row           = $event_id ? Queue::find_event_row( $event_name, $event_id ) : array();
			$queue               = array(
				'state'  => empty( $queue_row ) ? __( 'not_queued', 'click-trail-handler' ) : __( 'queued', 'click-trail-handler' ),
				'detail' => empty( $queue_row )
					? __( 'No pending retry row found.', 'click-trail-handler' )
					: sprintf(
						/* translators: 1: attempts count, 2: next attempt timestamp. */
						__( 'Attempts: %1$d. Next attempt: %2$s.', 'click-trail-handler' ),
						absint( $queue_row['attempts'] ?? 0 ),
						sanitize_text_field( (string) ( $queue_row['next_attempt_at'] ?? '-' ) )
					),
			);
			$trace['event_name'] = $event_name;
			$trace['queue']      = $queue;
			$lookup['traces'][]  = $trace;
		}

		wp_send_json_success(
			array(
				'message' => __( 'Order trace loaded.', 'click-trail-handler' ),
				'html'    => $this->render_woo_order_lookup_results( $lookup ),
				'lookup'  => $lookup,
			)
		);
	}

	/**
	 * Lookup a WhatsApp reference code (the same store method as the REST route).
	 *
	 * @return void
	 */
	public function ajax_lookup_whatsapp_ref() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Forbidden', 'click-trail-handler' ) ), 403 );
		}
		check_ajax_referer( 'clicutcl_diag', 'nonce' );

		$raw_code = isset( $_POST['code'] ) ? sanitize_text_field( wp_unslash( $_POST['code'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified above.
		if ( '' === Whatsapp_Ref_Store::normalize_code( $raw_code ) ) {
			wp_send_json_error( array( 'message' => __( 'Enter a reference code such as CT-ABCD2345.', 'click-trail-handler' ) ), 400 );
		}

		$row = Whatsapp_Ref_Store::find( $raw_code, function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1, time() );
		if ( null === $row ) {
			wp_send_json_error( array( 'message' => __( 'Reference code not found or expired.', 'click-trail-handler' ) ), 404 );
		}

		wp_send_json_success(
			array(
				'message' => __( 'Reference code found.', 'click-trail-handler' ),
				'lookup'  => $row,
			)
		);
	}

	/**
	 * Build a UTM-tagged link and report the channel the classifier gives it (#261).
	 *
	 * Settings app, Capture tab. Read-only: nothing is stored, logged, counted or sent off the site.
	 * Values are passed raw to `Utm_Link_Builder`, which rejects control characters and invalid
	 * UTF-8 (`sanitize_text_field()` would silently strip a URL's percent-encoded octets).
	 *
	 * @return void
	 */
	public function ajax_build_utm_link() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'code' => 'forbidden' ), 403 );
		}
		check_ajax_referer( 'clicutcl_admin_settings', 'nonce' );

		$input = array();
		foreach ( Utm_Link_Builder::FIELDS as $field ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce verified above; validated by Utm_Link_Builder and only echoed back as JSON.
			$input[ $field ] = isset( $_POST[ $field ] ) && is_scalar( $_POST[ $field ] ) ? (string) wp_unslash( $_POST[ $field ] ) : '';
		}

		$result = ( new Utm_Link_Builder() )->build( $input, (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		if ( ! empty( $result['errors'] ) ) {
			wp_send_json_error(
				array(
					'code'   => 'invalid_input',
					'errors' => $result['errors'],
				),
				400
			);
		}

		wp_send_json_success( $result );
	}

	/**
	 * Run the read-only Attribution Readiness analyzer against a test payload.
	 *
	 * The payload is never persisted or dispatched. The response is allowlisted
	 * so a future analyzer change cannot expose click-ID values accidentally.
	 *
	 * @return void
	 */
	public function ajax_attribution_readiness() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'code' => 'forbidden' ), 403 );
		}
		check_ajax_referer( 'clicutcl_diag', 'nonce' );

		// Raw JSON: sanitize_text_field() would corrupt it. Size-capped and json_decode-validated below.
		$raw_payload = isset( $_POST['payload'] ) && is_scalar( $_POST['payload'] )
			? (string) wp_unslash( $_POST['payload'] ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON validated by json_decode().
			: '';
		if ( strlen( $raw_payload ) > 65536 ) {
			wp_send_json_error( array( 'code' => 'oversized_payload' ), 400 );
		}

		$payload = json_decode( $raw_payload, true );
		if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $payload ) ) {
			wp_send_json_error( array( 'code' => 'malformed_payload' ), 400 );
		}

		$referrer     = isset( $_POST['referrer'] ) && is_scalar( $_POST['referrer'] )
			? substr( sanitize_text_field( (string) wp_unslash( $_POST['referrer'] ) ), 0, 2048 )
			: '';
		$current_host = isset( $_POST['current_host'] ) && is_scalar( $_POST['current_host'] )
			? substr( sanitize_text_field( (string) wp_unslash( $_POST['current_host'] ) ), 0, 255 )
			: '';

		if ( ! class_exists( 'CLICUTCL\\Intelligence\\Attribution_Readiness_Analyzer' ) ) {
			wp_send_json_error( array( 'code' => 'analyzer_unavailable' ), 500 );
		}

		$alias_result = $this->parse_attribution_source_aliases(
			isset( $_POST['source_aliases'] ) && is_scalar( $_POST['source_aliases'] )
				? (string) wp_unslash( $_POST['source_aliases'] ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON validated by parse_attribution_source_aliases().
				: ''
		);
		if ( '' !== $alias_result['error_code'] ) {
			wp_send_json_error( array( 'code' => $alias_result['error_code'] ), 400 );
		}

		$options  = ! empty( $alias_result['aliases'] ) ? array( 'source_aliases' => $alias_result['aliases'] ) : array();
		$analyzer = new \CLICUTCL\Intelligence\Attribution_Readiness_Analyzer();
		$result   = $analyzer->analyze( $payload, $referrer, $current_host, $options );

		wp_send_json_success( $this->format_attribution_readiness_response( $result, $analyzer, home_url( '/' ) ) );
	}

	/**
	 * Format the versioned Diagnostics response and optional copy-only test URL.
	 *
	 * @param array<string,mixed>                                   $result Analyzer result.
	 * @param \CLICUTCL\Intelligence\Attribution_Readiness_Analyzer $analyzer Analyzer instance.
	 * @param string                                                $base_url Site base URL.
	 * @return array<string,mixed>
	 */
	private function format_attribution_readiness_response(
		array $result,
		\CLICUTCL\Intelligence\Attribution_Readiness_Analyzer $analyzer,
		string $base_url
	): array {
		$analysis = $this->sanitize_attribution_readiness_result( $result );
		$response = array(
			'version'  => 1,
			'analysis' => $analysis,
		);
		$test_url = $analyzer->build_test_url( $base_url, $analysis );
		if ( null !== $test_url ) {
			$response['test_url'] = $test_url;
		}
		return $response;
	}

	/**
	 * Validate request-scoped source aliases for the readiness test harness.
	 *
	 * @param string $raw JSON object mapping recognized platforms to UTM source aliases.
	 * @return array{aliases:array<string,string>,error_code:string}
	 */
	private function parse_attribution_source_aliases( string $raw ): array {
		$result = array(
			'aliases'    => array(),
			'error_code' => '',
		);

		if ( '' === trim( $raw ) ) {
			return $result;
		}
		if ( strlen( $raw ) > 4096 ) {
			$result['error_code'] = 'source_aliases_too_large';
			return $result;
		}

		$decoded = json_decode( $raw );
		if ( JSON_ERROR_NONE !== json_last_error() ) {
			$result['error_code'] = 'source_aliases_invalid_json';
			return $result;
		}
		if ( ! is_object( $decoded ) ) {
			$result['error_code'] = 'source_aliases_invalid_shape';
			return $result;
		}

		$aliases = get_object_vars( $decoded );
		if ( count( $aliases ) > 16 ) {
			$result['error_code'] = 'source_aliases_too_many';
			return $result;
		}

		$recognized = \CLICUTCL\Intelligence\Attribution_Readiness_Analyzer::source_alias_platforms();
		foreach ( $aliases as $platform => $alias ) {
			if ( ! in_array( $platform, $recognized, true ) ) {
				$result['error_code'] = 'source_alias_unknown_platform';
				return $result;
			}
			if ( ! is_string( $alias ) || '' === $alias || strlen( $alias ) > 64 || 1 !== preg_match( '/^[a-z0-9][a-z0-9_-]*$/D', $alias ) ) {
				$result['error_code'] = 'source_alias_invalid_value';
				return $result;
			}
			$result['aliases'][ $platform ] = $alias;
		}

		return $result;
	}

	/**
	 * Allowlist the analyzer response for the admin diagnostics surface.
	 *
	 * @param array<string,mixed> $result Analyzer result.
	 * @return array<string,mixed>
	 */
	private function sanitize_attribution_readiness_result( array $result ): array {
		$policy       = \CLICUTCL\Intelligence\Attribution_Readiness_Analyzer::field_policy();
		$field_names  = array_merge( (array) ( $policy['required'] ?? array() ), (array) ( $policy['optional'] ?? array() ) );
		$raw_fields   = isset( $result['fields'] ) && is_array( $result['fields'] ) ? $result['fields'] : array();
		$fields       = array();
		$field_values = array( 'observed_value', 'suggested_value', 'suggestion_basis' );

		foreach ( $field_names as $field_name ) {
			$field_name = sanitize_key( (string) $field_name );
			if ( '' === $field_name || ! isset( $raw_fields[ $field_name ] ) || ! is_array( $raw_fields[ $field_name ] ) ) {
				continue;
			}

			$row   = $raw_fields[ $field_name ];
			$clean = array(
				'status'         => sanitize_key( (string) ( $row['status'] ?? '' ) ),
				'required'       => ! empty( $row['required'] ),
				'observed_key'   => sanitize_key( (string) ( $row['observed_key'] ?? '' ) ),
				'observed_value' => null,
				'selection_tier' => sanitize_key( (string) ( $row['selection_tier'] ?? 'none' ) ),
			);

			foreach ( $field_values as $value_key ) {
				if ( ! array_key_exists( $value_key, $row ) || ! is_scalar( $row[ $value_key ] ) ) {
					continue;
				}
				$clean[ $value_key ] = substr( sanitize_text_field( (string) $row[ $value_key ] ), 0, 255 );
			}
			if ( array_key_exists( 'deterministic', $row ) ) {
				$clean['deterministic'] = (bool) $row['deterministic'];
			}
			$fields[ $field_name ] = $clean;
		}

		$click_ids = array(
			'keys'      => array(),
			'platforms' => array(),
		);
		if ( isset( $result['click_ids'] ) && is_array( $result['click_ids'] ) ) {
			foreach ( array( 'keys', 'platforms' ) as $click_id_key ) {
				$values                     = isset( $result['click_ids'][ $click_id_key ] ) && is_array( $result['click_ids'][ $click_id_key ] )
					? $result['click_ids'][ $click_id_key ]
					: array();
				$click_ids[ $click_id_key ] = array_values(
					array_unique(
						array_map(
							static function ( $value ): string {
								return sanitize_key( (string) $value );
							},
							$values
						)
					)
				);
			}
		}

		$source_evidence = array();
		foreach ( array( 'platform', 'basis', 'signal_type', 'referrer_host' ) as $key ) {
			if ( isset( $result['source_evidence'][ $key ] ) && is_scalar( $result['source_evidence'][ $key ] ) ) {
				$source_evidence[ $key ] = substr( sanitize_text_field( (string) $result['source_evidence'][ $key ] ), 0, 255 );
			}
		}

		$issues = array();
		foreach ( ( isset( $result['issues'] ) && is_array( $result['issues'] ) ? $result['issues'] : array() ) as $issue ) {
			if ( ! is_array( $issue ) ) {
				continue;
			}
			$clean_issue = array();
			foreach ( array( 'code', 'field', 'severity', 'basis', 'platform' ) as $key ) {
				if ( isset( $issue[ $key ] ) && is_scalar( $issue[ $key ] ) ) {
					$clean_issue[ $key ] = substr( sanitize_text_field( (string) $issue[ $key ] ), 0, 255 );
				}
			}
			$issues[] = $clean_issue;
		}

		$recommendations = array();
		foreach ( ( isset( $result['recommendations'] ) && is_array( $result['recommendations'] ) ? $result['recommendations'] : array() ) as $recommendation ) {
			if ( ! is_array( $recommendation ) ) {
				continue;
			}
			$clean_recommendation = array();
			foreach ( array( 'code', 'field', 'suggested_value', 'basis', 'value_type' ) as $key ) {
				if ( isset( $recommendation[ $key ] ) && is_scalar( $recommendation[ $key ] ) ) {
					$clean_recommendation[ $key ] = substr( sanitize_text_field( (string) $recommendation[ $key ] ), 0, 255 );
				}
			}
			if ( array_key_exists( 'deterministic', $recommendation ) ) {
				$clean_recommendation['deterministic'] = (bool) $recommendation['deterministic'];
			}
			$recommendations[] = $clean_recommendation;
		}

		return array(
			'status'          => sanitize_key( (string) ( $result['status'] ?? '' ) ),
			'fields'          => $fields,
			'click_ids'       => $click_ids,
			'source_evidence' => $source_evidence,
			'issues'          => $issues,
			'recommendations' => $recommendations,
		);
	}

	/**
	 * Build deterministic conflict-scan findings.
	 *
	 * @return array<string,mixed>
	 */
	private function build_conflict_scan_report(): array {
		$settings         = $this->get_unified_admin_settings();
		$server_effective = Settings::get();
		$gtm_settings     = get_option( GTM_Settings::OPTION, array() );
		$findings         = array();
		$detected_cache   = $this->detect_cache_conflict_labels();
		$current_adapter  = isset( $server_effective['adapter'] ) ? sanitize_key( (string) $server_effective['adapter'] ) : 'generic';
		$adapter_meta     = Feature_Registry::delivery_adapters();
		$destination_meta = Feature_Registry::destinations();

		if ( ! empty( $detected_cache ) && empty( $settings['forms']['client_fallback'] ) ) {
			$findings[] = array(
				'severity' => 'high',
				'title'    => __( 'Caching or script optimization detected', 'click-trail-handler' ),
				'detail'   => sprintf(
					/* translators: %s: detected plugin labels. */
					__( 'Detected: %s. Turn on the client-side capture fallback to reduce stale attribution and delayed event issues.', 'click-trail-handler' ),
					implode( ', ', $detected_cache )
				),
			);
		}

		$detected_call_tracking = $this->detect_call_tracking_labels();
		if ( ! empty( $detected_call_tracking ) ) {
			$findings[] = array(
				'severity' => 'info',
				'title'    => sprintf(
					/* translators: %s: detected call tracking provider labels. */
					__( 'Call tracking script detected: %s', 'click-trail-handler' ),
					implode( ', ', $detected_call_tracking )
				),
				'detail'   => __( 'A call tracking script was detected. ClickTrail skips tel: link decoration automatically. No action needed unless you are seeing unexpected behaviour.', 'click-trail-handler' ),
			);
		}

		if ( defined( 'NITROPACK_VERSION' ) ) {
			$findings[] = array(
				'severity'       => 'warn',
				'title'          => __( 'NitroPack detected — check JS postpone exclusions', 'click-trail-handler' ),
				'detail'         => __( 'NitroPack\'s "Postpone JS" feature can prevent attribution scripts from running before the user interacts with the page, causing empty UTM data on leads. ClickTrail attempts to exclude its scripts automatically. To verify: NitroPack > Optimization > JavaScript > Script exclusions -- confirm clicutcl-attribution.js and clicutcl-consent-bridge.js are listed.', 'click-trail-handler' ),
				'target_tab'     => 'capture',
				'target_section' => 'capture-general',
			);
		}

		$flyingpress_warning = Setup_Detector::flyingpress_delay_warning();
		if ( '' !== $flyingpress_warning ) {
			$findings[] = array(
				'severity'       => 'warn',
				'title'          => __( 'FlyingPress detected — check Delay JavaScript exclusions', 'click-trail-handler' ),
				'detail'         => $flyingpress_warning,
				'target_tab'     => 'capture',
				'target_section' => 'capture-general',
			);
		}

		if ( ! empty( $server_effective['enabled'] ) && empty( $server_effective['endpoint_url'] ) ) {
			$findings[] = array(
				'severity' => 'high',
				'title'    => __( 'Server-side delivery has no endpoint', 'click-trail-handler' ),
				'detail'   => __( 'Delivery is enabled, but the collector URL is empty.', 'click-trail-handler' ),
			);
		}

		if ( ! class_exists( 'WooCommerce' ) && ! empty( $settings['events']['woocommerce_storefront_events'] ) ) {
			$findings[] = array(
				'severity' => 'high',
				'title'    => __( 'Woo storefront events enabled without WooCommerce', 'click-trail-handler' ),
				'detail'   => __( 'Disable Woo storefront events or activate WooCommerce on this site.', 'click-trail-handler' ),
			);
		}

		$gtm_mode = isset( $gtm_settings['mode'] ) ? sanitize_key( (string) $gtm_settings['mode'] ) : 'standard';
		if ( 'sgtm' === $gtm_mode && empty( $gtm_settings['container_id'] ) ) {
			$findings[] = array(
				'severity' => 'high',
				'title'    => __( 'sGTM mode enabled without a web container', 'click-trail-handler' ),
				'detail'   => __( 'Add a GTM web container ID before testing sGTM mode.', 'click-trail-handler' ),
			);
		}

		if ( 'sgtm' === $gtm_mode && empty( $gtm_settings['tagging_server_url'] ) && empty( $gtm_settings['custom_loader_url'] ) ) {
			$findings[] = array(
				'severity' => 'high',
				'title'    => __( 'sGTM mode has no loader source', 'click-trail-handler' ),
				'detail'   => __( 'Provide a tagging server URL or a custom loader path so ClickTrail can deliver the GTM script in sGTM mode.', 'click-trail-handler' ),
			);
		}

		if ( ! empty( $gtm_settings['custom_loader_enabled'] ) && empty( $gtm_settings['custom_loader_url'] ) ) {
			$findings[] = array(
				'severity' => 'medium',
				'title'    => __( 'Custom loader enabled without a path', 'click-trail-handler' ),
				'detail'   => __( 'Add a same-site path or loader URL before enabling the custom loader option.', 'click-trail-handler' ),
			);
		}

		if ( 'sgtm' === $gtm_mode && ! empty( $server_effective['enabled'] ) && 'sgtm' !== $current_adapter ) {
			$findings[] = array(
				'severity' => 'medium',
				'title'    => __( 'sGTM mode does not match the active delivery adapter', 'click-trail-handler' ),
				'detail'   => __( 'GTM is configured for sGTM mode, but Delivery is not currently using the sGTM adapter.', 'click-trail-handler' ),
			);
		}

		if ( ! empty( $gtm_settings['woo_include_user_data'] ) && empty( $gtm_settings['woo_enhanced_datalayer'] ) ) {
			$findings[] = array(
				'severity' => 'info',
				'title'    => __( 'Woo user_data is enabled without the richer contract', 'click-trail-handler' ),
				'detail'   => __( 'Turn on the richer Woo dataLayer contract if you want ClickTrail to emit consent-aware user_data objects.', 'click-trail-handler' ),
			);
		}

		if ( ! empty( $adapter_meta[ $current_adapter ]['destination'] ) ) {
			$destination_key = sanitize_key( (string) $adapter_meta[ $current_adapter ]['destination'] );
			if ( empty( $settings['events']['destinations'][ $destination_key ] ) ) {
				$findings[] = array(
					'severity' => 'medium',
					'title'    => __( 'Adapter selected without matching destination toggle', 'click-trail-handler' ),
					'detail'   => sprintf(
						/* translators: 1: adapter label, 2: destination label. */
						__( '%1$s is selected as the delivery adapter, but %2$s is off in Events.', 'click-trail-handler' ),
						Feature_Registry::adapter_label( $current_adapter ),
						Feature_Registry::destination_label( $destination_key )
					),
				);
			}
		}

		foreach ( $destination_meta as $destination_key => $destination_row ) {
			$destination_key = sanitize_key( (string) $destination_key );
			$enabled         = ! empty( $settings['events']['destinations'][ $destination_key ] );
			if ( ! $enabled ) {
				continue;
			}

			$adapter_keys = isset( $destination_row['adapter_keys'] ) && is_array( $destination_row['adapter_keys'] ) ? $destination_row['adapter_keys'] : array();
			if ( empty( $adapter_keys ) ) {
				continue;
			}

			if ( ! in_array( $current_adapter, $adapter_keys, true ) && 'generic' !== $current_adapter && 'sgtm' !== $current_adapter ) {
				$findings[] = array(
					'severity' => 'medium',
					'title'    => __( 'Destination toggle does not match the active adapter', 'click-trail-handler' ),
					'detail'   => sprintf(
						/* translators: 1: destination label, 2: adapter label. */
						__( '%1$s is enabled in Events, but Delivery currently uses %2$s.', 'click-trail-handler' ),
						Feature_Registry::destination_label( $destination_key ),
						Feature_Registry::adapter_label( $current_adapter )
					),
				);
			}
		}

		if ( ! empty( $gtm_settings['container_id'] ) ) {
			$native_destinations = array_filter(
				(array) $settings['events']['destinations']
			);
			if ( ! empty( $native_destinations ) ) {
				$findings[] = array(
					'severity' => 'info',
					'title'    => __( 'Review duplicate destination ownership', 'click-trail-handler' ),
					'detail'   => __( 'GTM is configured alongside native destination toggles. Confirm each platform is owned by only one runtime path.', 'click-trail-handler' ),
				);
			}
		}

		// Check GF / WPForms / Everest / Formidable / Forminator for missing ct_* hidden fields.
		foreach ( $this->check_form_attribution_fields() as $item ) {
			$findings[] = $item;
		}

		if ( empty( $findings ) ) {
			return array(
				'summary'  => __( 'No common conflicts detected in the current ClickTrail configuration.', 'click-trail-handler' ),
				'findings' => array(),
			);
		}

		return array(
			'summary'  => sprintf(
				/* translators: %d: findings count. */
				_n( 'Conflict scan found %d item worth reviewing.', 'Conflict scan found %d items worth reviewing.', count( $findings ), 'click-trail-handler' ),
				count( $findings )
			),
			'findings' => $findings,
		);
	}

	/**
	 * Detect common cache and optimization conflicts.
	 *
	 * @return array<int,string>
	 */

	/**
	 * Links offered with a "has no ct_* attribution fields" finding: the builder's form editor and the
	 * one-click field setup in Settings > Forms (#247).
	 *
	 * @param string $edit_url Form editor URL.
	 * @param bool   $connect  Whether the builder supports the one-click Connect action (not Everest Forms).
	 * @return array<int,array{label:string,url:string}>
	 */
	private function form_finding_actions( string $edit_url, bool $connect = true ): array {
		$actions = array(
			array(
				'label' => __( 'Edit form', 'click-trail-handler' ),
				'url'   => $edit_url,
			),
		);

		if ( $connect ) {
			$actions[] = array(
				'label' => __( 'Connect ClickTrail fields', 'click-trail-handler' ),
				'url'   => admin_url( 'admin.php?page=clicutcl-settings&tab=forms#forms-field-setup' ),
			);
		}

		return $actions;
	}

	/**
	 * Check whether Gravity Forms, WPForms, Everest Forms, Formidable Forms and Forminator have ct_* hidden fields in active forms.
	 *
	 * Gravity Forms, WPForms and Forminator require manually placed ct_* hidden fields for
	 * attribution data to be captured in form entries. When those fields are absent,
	 * attribution silently fails. This check surfaces a warning per affected form
	 * with links to the form editor and to the one-click field setup (`actions`).
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function check_form_attribution_fields(): array {
		$findings = array();

		// --- Gravity Forms ---
		if ( class_exists( 'GFForms' ) && class_exists( 'GFAPI' ) && class_exists( 'CLICUTCL\\Integrations\\Forms\\Gravity_Forms_Adapter' ) ) {
			// Same rule as Gravity_Forms_Adapter: dynamic population on and a `ct_<key>` parameter name for a mapped key.
			$gf_adapter = new \CLICUTCL\Integrations\Forms\Gravity_Forms_Adapter();
			$gf_forms   = \GFAPI::get_forms( true ); // active forms only.
			if ( is_array( $gf_forms ) ) {
				foreach ( $gf_forms as $form ) {
					$form_id    = isset( $form['id'] ) ? (int) $form['id'] : 0;
					$form_title = isset( $form['title'] ) ? (string) $form['title'] : "Form #{$form_id}";
					$fields     = isset( $form['fields'] ) && is_array( $form['fields'] ) ? $form['fields'] : array();

					$has_ct = false;
					foreach ( $fields as $field ) {
						if ( $gf_adapter->is_marked_field( $field ) ) {
							$has_ct = true;
							break;
						}
					}

					if ( ! $has_ct ) {
						$edit_url   = admin_url( 'admin.php?page=gf_edit_forms&id=' . $form_id );
						$findings[] = array(
							'severity' => 'medium',
							'title'    => sprintf(
								/* translators: %s: form title. */
								__( 'Gravity Forms: "%s" has no ct_* attribution fields', 'click-trail-handler' ),
								$form_title
							),
							'detail'   => __( 'Add Hidden fields with "Allow field to be populated dynamically" on and the Parameter Name set to a ClickTrail key such as ct_lt_source, ct_ft_source or ct_gclid to capture attribution in this entry.', 'click-trail-handler' ),
							'actions'  => $this->form_finding_actions( $edit_url ),
						);
					}
				}
			}
		}

		// --- WPForms ---
		if ( function_exists( 'wpforms' ) && class_exists( 'CLICUTCL\\Integrations\\Forms\\WPForms_Adapter' ) ) {
			$wpforms_obj = wpforms();
			if ( $wpforms_obj && isset( $wpforms_obj->form ) && method_exists( $wpforms_obj->form, 'get' ) ) {
				$wpf_forms = $wpforms_obj->form->get( '', array( 'status' => 'publish' ) );
				// Same rule as WPForms_Adapter: a CSS class token or a label that is exactly `ct_<key>` for a mapped key.
				$wpf_adapter = new \CLICUTCL\Integrations\Forms\WPForms_Adapter();
				if ( is_array( $wpf_forms ) ) {
					foreach ( $wpf_forms as $form ) {
						$form_id    = isset( $form->ID ) ? (int) $form->ID : 0;
						$form_title = isset( $form->post_title ) ? (string) $form->post_title : "Form #{$form_id}";
						$form_data  = isset( $form->post_content ) ? json_decode( $form->post_content, true ) : array();
						$form_data  = is_array( $form_data ) ? $form_data : array();
						$fields     = isset( $form_data['fields'] ) && is_array( $form_data['fields'] ) ? $form_data['fields'] : array();

						$has_ct = false;
						foreach ( $fields as $field ) {
							if ( $wpf_adapter->is_marked_field( $field ) ) {
								$has_ct = true;
								break;
							}
						}

						if ( ! $has_ct ) {
							$edit_url   = admin_url( 'admin.php?page=wpforms-builder&action=edit&form_id=' . $form_id );
							$findings[] = array(
								'severity' => 'medium',
								'title'    => sprintf(
									/* translators: %s: form title. */
									__( 'WPForms: "%s" has no ct_* attribution fields', 'click-trail-handler' ),
									$form_title
								),
								'detail'   => __( 'Add fields with a ClickTrail key as their CSS class, such as ct_lt_source, ct_ft_source or ct_gclid, to capture attribution in this entry. Use a Hidden field (WPForms Pro) or, on WPForms Lite, a Single Line Text field hidden with CSS.', 'click-trail-handler' ),
								'actions'  => $this->form_finding_actions( $edit_url ),
							);
						}
					}
				}
			}
		}

		// --- Everest Forms ---
		if ( function_exists( 'evf' ) && class_exists( 'CLICUTCL\\Integrations\\Forms\\Everest_Forms_Adapter' ) ) {
			$evf_obj = evf();
			if ( is_object( $evf_obj ) && isset( $evf_obj->form ) && is_object( $evf_obj->form ) && method_exists( $evf_obj->form, 'get_multiple' ) ) {
				// Same rule as Everest_Forms_Adapter: a Hidden field whose label is exactly `ct_<key>` or whose CSS Classes carry a `ct_<key>` token, for a mapped key.
				$everest_adapter = new \CLICUTCL\Integrations\Forms\Everest_Forms_Adapter();
				$everest_forms   = $evf_obj->form->get_multiple();
				if ( is_array( $everest_forms ) ) {
					foreach ( $everest_forms as $form ) {
						$form_id    = isset( $form->ID ) ? (int) $form->ID : 0;
						$form_title = isset( $form->post_title ) && '' !== (string) $form->post_title ? (string) $form->post_title : "Form #{$form_id}";
						$form_data  = isset( $form->post_content ) ? json_decode( (string) $form->post_content, true ) : array();
						$fields     = is_array( $form_data ) && isset( $form_data['form_fields'] ) && is_array( $form_data['form_fields'] ) ? $form_data['form_fields'] : array();

						$has_ct = false;
						foreach ( $fields as $field ) {
							if ( $everest_adapter->is_marked_field( $field ) ) {
								$has_ct = true;
								break;
							}
						}

						if ( ! $has_ct ) {
							$edit_url   = admin_url( 'admin.php?page=evf-builder&tab=fields&form_id=' . $form_id );
							$findings[] = array(
								'severity' => 'medium',
								'title'    => sprintf(
									/* translators: %s: form title. */
									__( 'Everest Forms: "%s" has no ct_* attribution fields', 'click-trail-handler' ),
									$form_title
								),
								'detail'   => __( 'Add Hidden fields labelled ct_lt_source, ct_gclid, etc. (or with that CSS class) to capture attribution in this entry. ClickTrail fills them when the form is submitted.', 'click-trail-handler' ),
								'actions'  => $this->form_finding_actions( $edit_url, false ),
							);
						}
					}
				}
			}
		}

		// --- Formidable Forms ---
		if ( class_exists( 'FrmForm' ) && class_exists( 'FrmField' ) && class_exists( 'CLICUTCL\\Integrations\\Forms\\Formidable_Adapter' ) && method_exists( 'FrmForm', 'get_published_forms' ) ) {
			// Same rule as Formidable_Adapter: a hidden field whose field key (or exact label) is `ct_<key>` for a mapped key.
			$formidable_adapter = new \CLICUTCL\Integrations\Forms\Formidable_Adapter();
			$formidable_forms   = \FrmForm::get_published_forms();
			if ( is_array( $formidable_forms ) ) {
				foreach ( $formidable_forms as $form ) {
					$form_id    = isset( $form->id ) ? (int) $form->id : 0;
					$form_title = isset( $form->name ) && '' !== (string) $form->name ? (string) $form->name : "Form #{$form_id}";
					$fields     = \FrmField::get_all_for_form( $form_id );

					$has_ct = false;
					foreach ( is_array( $fields ) ? $fields : array() as $field ) {
						if ( $formidable_adapter->is_marked_field( $field ) ) {
							$has_ct = true;
							break;
						}
					}

					if ( ! $has_ct ) {
						$edit_url   = admin_url( 'admin.php?page=formidable&frm_action=edit&id=' . $form_id );
						$findings[] = array(
							'severity' => 'medium',
							'title'    => sprintf(
								/* translators: %s: form title. */
								__( 'Formidable Forms: "%s" has no ct_* attribution fields', 'click-trail-handler' ),
								$form_title
							),
							'detail'   => __( 'Add Hidden fields whose Field Key is ct_lt_source, ct_gclid, etc. (Formidable adds a number when a key is already used, e.g. ct_gclid2) to capture attribution in this entry.', 'click-trail-handler' ),
							'actions'  => $this->form_finding_actions( $edit_url ),
						);
					}
				}
			}
		}

		// --- Forminator ---
		if ( class_exists( 'Forminator_API' ) && class_exists( 'CLICUTCL\\Integrations\\Forms\\Forminator_Adapter' ) ) {
			$forminator_forms = \Forminator_API::get_forms( null, 1, 100, 'publish' );
			// Same rule as Forminator_Adapter: a Hidden field with a `ct_<key>` custom CSS class token, a label that is exactly `ct_<key>`, or the Default value "Custom value" set to exactly `ct_<key>`, for a mapped key.
			$forminator_adapter = new \CLICUTCL\Integrations\Forms\Forminator_Adapter();
			if ( is_array( $forminator_forms ) ) {
				foreach ( $forminator_forms as $form ) {
					if ( ! is_object( $form ) || ! method_exists( $form, 'get_fields' ) ) {
						continue;
					}
					$form_id    = isset( $form->id ) ? (int) $form->id : 0;
					$form_title = isset( $form->settings['formName'] ) ? (string) $form->settings['formName'] : "Form #{$form_id}";

					$has_ct = false;
					foreach ( (array) $form->get_fields() as $field ) {
						$settings = is_object( $field ) && method_exists( $field, 'to_formatted_array' ) ? $field->to_formatted_array() : array();
						if ( $forminator_adapter->is_marked_field( $settings ) ) {
							$has_ct = true;
							break;
						}
					}

					if ( ! $has_ct ) {
						$edit_url   = admin_url( 'admin.php?page=forminator-cform-wizard&id=' . $form_id );
						$findings[] = array(
							'severity' => 'medium',
							'title'    => sprintf(
								/* translators: %s: form title. */
								__( 'Forminator: "%s" has no ct_* attribution fields', 'click-trail-handler' ),
								$form_title
							),
							'detail'   => __( 'Add Hidden fields with a ClickTrail key as their custom CSS class, such as ct_lt_source, ct_ft_source or ct_gclid, to capture attribution in this entry. ClickTrail fills them when the form is submitted.', 'click-trail-handler' ),
							'actions'  => $this->form_finding_actions( $edit_url ),
						);
					}
				}
			}
		}

		return $findings;
	}

	/**
	 * Detect active caching or optimization plugins that may conflict with tracking.
	 *
	 * @return array List of detected cache/optimization provider labels.
	 */
	private function detect_cache_conflict_labels(): array {
		$found = array();
		if ( defined( 'WP_ROCKET_VERSION' ) ) {
			$found[] = 'WP Rocket';
		}
		if ( defined( 'LSCWP_V' ) ) {
			$found[] = 'LiteSpeed Cache';
		}
		if ( defined( 'WPCACHEHOME' ) ) {
			$found[] = 'WP Super Cache';
		}
		if ( defined( 'AUTOPTIMIZE_PLUGIN_VERSION' ) ) {
			$found[] = 'Autoptimize';
		}
		if ( defined( 'NITROPACK_VERSION' ) ) {
			$found[] = 'NitroPack';
		}

		$wpe_api_key = filter_input( INPUT_SERVER, 'WPE_APIKEY', FILTER_UNSAFE_RAW );
		if ( defined( 'WPE_APIKEY' ) || ! empty( $wpe_api_key ) ) {
			$found[] = 'WP Engine';
		}

		$cf_ray = filter_input( INPUT_SERVER, 'HTTP_CF_RAY', FILTER_UNSAFE_RAW );
		if ( ! empty( $cf_ray ) ) {
			$found[] = 'Cloudflare';
		}

		return array_values( array_unique( $found ) );
	}

	/**
	 * Detect active call tracking scripts (CallRail, CallTrackingMetrics, WhatConverts, etc.).
	 *
	 * Delegates to `Setup_Detector::detect_call_tracking()` so the conflict
	 * scan and the setup wizard share one detection source.
	 *
	 * @return array<int,string>
	 */
	private function detect_call_tracking_labels(): array {
		return Setup_Detector::detect_call_tracking();
	}

	/**
	 * Build preview checks for the sGTM compatibility layer.
	 *
	 * @param array $settings Unified admin settings payload.
	 * @return array<string,mixed>
	 */
	private function build_sgtm_preview_report( array $settings ): array {
		$events              = isset( $settings['events'] ) && is_array( $settings['events'] ) ? $settings['events'] : array();
		$delivery            = isset( $settings['delivery']['server'] ) && is_array( $settings['delivery']['server'] ) ? $settings['delivery']['server'] : array();
		$destinations        = isset( $events['destinations'] ) && is_array( $events['destinations'] ) ? $events['destinations'] : array();
		$container_id        = sanitize_text_field( (string) ( $events['gtm_container_id'] ?? '' ) );
		$mode                = sanitize_key( (string) ( $events['gtm_mode'] ?? 'standard' ) );
		$gtm_payload         = GTM_Settings::sanitize(
			array(
				'container_id'           => $container_id,
				'mode'                   => $mode,
				'tagging_server_url'     => $events['gtm_tagging_server_url'] ?? '',
				'first_party_script'     => ! empty( $events['gtm_first_party_script'] ) ? 1 : 0,
				'custom_loader_enabled'  => ! empty( $events['gtm_custom_loader_enabled'] ) ? 1 : 0,
				'custom_loader_url'      => $events['gtm_custom_loader_url'] ?? '',
				'woo_enhanced_datalayer' => ! empty( $events['woo_enhanced_datalayer'] ) ? 1 : 0,
				'woo_include_user_data'  => ! empty( $events['woo_include_user_data'] ) ? 1 : 0,
			)
		);
		$tagging_server_url  = (string) ( $gtm_payload['tagging_server_url'] ?? '' );
		$loader_url          = GTM_Settings::build_script_src( $gtm_payload, $container_id );
		$current_adapter     = sanitize_key( (string) ( $delivery['adapter'] ?? 'generic' ) );
		$endpoint_url        = esc_url_raw( (string) ( $delivery['endpoint_url'] ?? '' ) );
		$delivery_enabled    = ! empty( $delivery['enabled'] );
		$first_party_on      = ! empty( $gtm_payload['first_party_script'] );
		$custom_loader_on    = ! empty( $gtm_payload['custom_loader_enabled'] );
		$native_destinations = count( array_filter( $destinations ) );

		$checks = array(
			array(
				'key'    => 'web_container',
				'label'  => __( 'Web container', 'click-trail-handler' ),
				'status' => '' !== $container_id ? 'ready' : 'attention',
				'detail' => '' !== $container_id
					? sprintf(
						/* translators: %s: GTM container ID. */
						__( 'Container %s is configured.', 'click-trail-handler' ),
						$container_id
					)
					: __( 'Add a GTM web container ID before using the wizard.', 'click-trail-handler' ),
			),
			array(
				'key'    => 'sgtm_mode',
				'label'  => __( 'sGTM mode', 'click-trail-handler' ),
				'status' => 'sgtm' === $mode ? 'ready' : 'neutral',
				'detail' => 'sgtm' === $mode
					? __( 'sGTM compatibility mode is active.', 'click-trail-handler' )
					: __( 'ClickTrail is still using the standard GTM loader mode.', 'click-trail-handler' ),
			),
			array(
				'key'    => 'tagging_server',
				'label'  => __( 'Tagging server URL', 'click-trail-handler' ),
				'status' => '' !== $tagging_server_url ? 'ready' : ( 'sgtm' === $mode ? 'attention' : 'neutral' ),
				'detail' => '' !== $tagging_server_url
					? $tagging_server_url
					: __( 'Add the tagging server URL if you want first-party script delivery or a stronger preview workflow.', 'click-trail-handler' ),
			),
			array(
				'key'    => 'loader_mode',
				'label'  => __( 'Loader path', 'click-trail-handler' ),
				'status' => ( $custom_loader_on || $first_party_on ) ? 'ready' : ( 'sgtm' === $mode ? 'attention' : 'neutral' ),
				'detail' => $custom_loader_on
					? sprintf(
						/* translators: %s: loader URL. */
						__( 'Custom loader enabled: %s', 'click-trail-handler' ),
						(string) ( $gtm_payload['custom_loader_url'] ?? '' )
					)
					: ( $first_party_on
						? __( 'First-party script delivery is enabled.', 'click-trail-handler' )
						: __( 'Enable first-party delivery or add a custom loader when you want the script to avoid the default Google host.', 'click-trail-handler' ) ),
			),
			array(
				'key'    => 'delivery_adapter',
				'label'  => __( 'Delivery adapter', 'click-trail-handler' ),
				'status' => ( $delivery_enabled && 'sgtm' === $current_adapter ) ? 'ready' : ( $delivery_enabled ? 'attention' : 'neutral' ),
				'detail' => $delivery_enabled
					? sprintf(
						/* translators: %s: adapter label. */
						__( 'Delivery is enabled with %s.', 'click-trail-handler' ),
						Feature_Registry::adapter_label( $current_adapter )
					)
					: __( 'Delivery is off. You can still validate browser-side GTM behavior before enabling server delivery.', 'click-trail-handler' ),
			),
			array(
				'key'    => 'destinations',
				'label'  => __( 'Destination toggles', 'click-trail-handler' ),
				'status' => $native_destinations > 0 ? 'ready' : 'info',
				'detail' => $native_destinations > 0
					? sprintf(
						/* translators: %d: enabled destination count. */
						_n( '%d destination is enabled in Events.', '%d destinations are enabled in Events.', $native_destinations, 'click-trail-handler' ),
						$native_destinations
					)
					: __( 'No native destination toggles are enabled. That is fine if GTM or another relay owns final delivery.', 'click-trail-handler' ),
			),
		);

		if ( '' !== $loader_url ) {
			$checks[] = $this->run_sgtm_http_preview_check(
				'loader_probe',
				__( 'Loader probe', 'click-trail-handler' ),
				$loader_url,
				__( 'Could not reach the configured GTM loader URL from WordPress.', 'click-trail-handler' )
			);
		}

		if ( $delivery_enabled && 'sgtm' === $current_adapter && '' !== $endpoint_url ) {
			$checks[] = $this->run_sgtm_http_preview_check(
				'collector_probe',
				__( 'Collector probe', 'click-trail-handler' ),
				$endpoint_url,
				__( 'Could not reach the configured sGTM collector URL from WordPress.', 'click-trail-handler' )
			);
		}

		$template_hints = $this->build_sgtm_template_hints( $destinations );
		$ready_count    = count(
			array_filter(
				$checks,
				static function ( $check ) {
					return isset( $check['status'] ) && 'ready' === $check['status'];
				}
			)
		);

		return array(
			'summary'        => sprintf(
				/* translators: 1: ready checks count, 2: total checks count. */
				__( 'sGTM preview checks marked %1$d of %2$d items as ready.', 'click-trail-handler' ),
				$ready_count,
				count( $checks )
			),
			'checks'         => $checks,
			'template_hints' => $template_hints,
		);
	}

	/**
	 * Whether a URL may be probed by the sGTM preview helper: http(s) only, and accepted by
	 * `wp_http_validate_url()` (which refuses user info, loopback, private and reserved addresses).
	 *
	 * @param string $url URL to probe.
	 * @return bool
	 */
	private function is_safe_sgtm_probe_url( string $url ): bool {
		$scheme = wp_parse_url( $url, PHP_URL_SCHEME );
		if ( ! is_string( $scheme ) || ! in_array( strtolower( $scheme ), array( 'http', 'https' ), true ) ) {
			return false;
		}

		return false !== wp_http_validate_url( $url );
	}

	/**
	 * Run an HTTP reachability check for the sGTM preview helper.
	 *
	 * @param string $key            Check key.
	 * @param string $label          Check label.
	 * @param string $url            URL to probe.
	 * @param string $fallback_error Default error message.
	 * @return array<string,string>
	 */
	private function run_sgtm_http_preview_check( string $key, string $label, string $url, string $fallback_error ): array {
		// The URL comes from the posted admin settings, so it is validated and fetched with the
		// SSRF-safe API: no loopback/private targets, no non-http(s) schemes, no redirects into them.
		if ( ! $this->is_safe_sgtm_probe_url( $url ) ) {
			return array(
				'key'    => sanitize_key( $key ),
				'label'  => $label,
				'status' => 'attention',
				'detail' => __( 'Not probed: the URL is not a public http(s) address.', 'click-trail-handler' ),
			);
		}

		$response = wp_safe_remote_request(
			$url,
			array(
				'timeout'            => 5,
				'method'             => 'GET',
				'redirection'        => 2,
				'reject_unsafe_urls' => true,
			)
		);

		if ( is_wp_error( $response ) ) {
			return array(
				'key'    => sanitize_key( $key ),
				'label'  => $label,
				'status' => 'attention',
				'detail' => $fallback_error . ' ' . sanitize_text_field( (string) $response->get_error_message() ),
			);
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$tone   = ( $status >= 200 && $status < 400 ) ? 'ready' : 'attention';

		return array(
			'key'    => sanitize_key( $key ),
			'label'  => $label,
			'status' => $tone,
			'detail' => sprintf(
				/* translators: 1: URL, 2: HTTP status code. */
				__( '%1$s responded with HTTP %2$d.', 'click-trail-handler' ),
				esc_url_raw( $url ),
				$status
			),
		);
	}

	/**
	 * Build destination template hints for the sGTM setup helper.
	 *
	 * @param array $destinations Destination toggle state.
	 * @return array<int,array<string,string>>
	 */
	private function build_sgtm_template_hints( array $destinations ): array {
		$hints = array();

		if ( ! empty( $destinations['meta'] ) ) {
			$hints[] = array(
				'key'    => 'meta',
				'label'  => Feature_Registry::destination_label( 'meta' ),
				'detail' => __( 'Load the Meta tag and matching server template in GTM, then confirm Meta is owned by either GTM or ClickTrail native delivery, not both.', 'click-trail-handler' ),
			);
		}

		if ( ! empty( $destinations['google'] ) ) {
			$hints[] = array(
				'key'    => 'google',
				'label'  => Feature_Registry::destination_label( 'google' ),
				'detail' => __( 'Confirm your server container has the GA4 client and the Google tags you expect before previewing purchase and checkout events.', 'click-trail-handler' ),
			);
		}

		if ( ! empty( $destinations['linkedin'] ) ) {
			$hints[] = array(
				'key'    => 'linkedin',
				'label'  => Feature_Registry::destination_label( 'linkedin' ),
				'detail' => __( 'Verify the LinkedIn server-side tag template and consent handling in GTM before you rely on ClickTrail purchase or lead events.', 'click-trail-handler' ),
			);
		}

		if ( ! empty( $destinations['pinterest'] ) ) {
			$hints[] = array(
				'key'    => 'pinterest',
				'label'  => Feature_Registry::destination_label( 'pinterest' ),
				'detail' => __( 'Install the Pinterest Conversions template in the server container if GTM owns Pinterest delivery for this site.', 'click-trail-handler' ),
			);
		}

		if ( ! empty( $destinations['tiktok'] ) ) {
			$hints[] = array(
				'key'    => 'tiktok',
				'label'  => Feature_Registry::destination_label( 'tiktok' ),
				'detail' => __( 'Install the TikTok Events API template in the server container if GTM owns TikTok delivery for this site.', 'click-trail-handler' ),
			);
		}

		if ( empty( $hints ) ) {
			$hints[] = array(
				'key'    => 'generic',
				'label'  => __( 'Template ownership', 'click-trail-handler' ),
				'detail' => __( 'Use destination toggles as ownership markers. Keep each downstream platform owned by exactly one delivery path.', 'click-trail-handler' ),
			);
		}

		return $hints;
	}

	/**
	 * Build a settings backup payload.
	 *
	 * @return array<string,mixed>
	 */
	private function build_settings_backup_snapshot(): array {
		return array(
			'meta'    => array(
				'format'         => 'clicktrail-settings-backup',
				'schema_version' => 1,
				'plugin_version' => defined( 'CLICUTCL_VERSION' ) ? CLICUTCL_VERSION : '',
				'generated_at'   => gmdate( DATE_ATOM ),
				'site_url'       => home_url( '/' ),
				'blog_id'        => function_exists( 'get_current_blog_id' ) ? get_current_blog_id() : 0,
			),
			'options' => array(
				'clicutcl_attribution_settings' => get_option( 'clicutcl_attribution_settings', array() ),
				Consent_Mode_Settings::OPTION   => get_option( Consent_Mode_Settings::OPTION, array() ),
				GTM_Settings::OPTION            => get_option( GTM_Settings::OPTION, array() ),
				Settings::OPTION_SITE           => get_option( Settings::OPTION_SITE, array() ),
				Tracking_Settings::OPTION       => Tracking_Settings::get(),
			),
		);
	}

	/**
	 * Import a settings backup payload.
	 *
	 * @param array $snapshot Backup payload.
	 * @return true|\WP_Error
	 */
	private function import_settings_backup_snapshot( array $snapshot ) {
		$meta    = isset( $snapshot['meta'] ) && is_array( $snapshot['meta'] ) ? $snapshot['meta'] : array();
		$options = isset( $snapshot['options'] ) && is_array( $snapshot['options'] ) ? $snapshot['options'] : array();

		if ( 'clicktrail-settings-backup' !== ( $meta['format'] ?? '' ) ) {
			return new \WP_Error( 'invalid_backup_format', __( 'Backup file format is not supported.', 'click-trail-handler' ), array( 'status' => 400 ) );
		}

		if ( empty( $options ) ) {
			return new \WP_Error( 'invalid_backup_payload', __( 'Backup file does not contain any ClickTrail options.', 'click-trail-handler' ), array( 'status' => 400 ) );
		}

		$attribution = isset( $options['clicutcl_attribution_settings'] ) && is_array( $options['clicutcl_attribution_settings'] )
			? $this->sanitize_settings( $options['clicutcl_attribution_settings'] )
			: $this->sanitize_settings( array() );
		update_option( 'clicutcl_attribution_settings', $attribution, false );

		$consent = isset( $options[ Consent_Mode_Settings::OPTION ] ) && is_array( $options[ Consent_Mode_Settings::OPTION ] )
			? sanitize_option( Consent_Mode_Settings::OPTION, $options[ Consent_Mode_Settings::OPTION ] )
			: sanitize_option( Consent_Mode_Settings::OPTION, array() );
		update_option( Consent_Mode_Settings::OPTION, $consent, false );

		$gtm = isset( $options[ GTM_Settings::OPTION ] ) && is_array( $options[ GTM_Settings::OPTION ] )
			? GTM_Settings::sanitize( $options[ GTM_Settings::OPTION ] )
			: GTM_Settings::sanitize( array() );
		update_option( GTM_Settings::OPTION, $gtm, false );

		$server = isset( $options[ Settings::OPTION_SITE ] ) && is_array( $options[ Settings::OPTION_SITE ] )
			? $this->sanitize_server_side_settings( $options[ Settings::OPTION_SITE ] )
			: $this->sanitize_server_side_settings( array() );
		update_option( Settings::OPTION_SITE, $server, false );

		$tracking = isset( $options[ Tracking_Settings::OPTION ] ) && is_array( $options[ Tracking_Settings::OPTION ] )
			? Tracking_Settings::sanitize( $options[ Tracking_Settings::OPTION ] )
			: Tracking_Settings::sanitize( array() );
		update_option( Tracking_Settings::OPTION, $tracking, false );

		return true;
	}
}
