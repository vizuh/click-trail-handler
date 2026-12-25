<?php
/**
 * Privacy Handler
 *
 * @package ClickTrail
 */

namespace CLICUTCL\Privacy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/../tracking/class-interaction-classifier.php';

use CLICUTCL\Tracking\Interaction_Classifier;

/**
 * Registers WordPress personal data exporter and eraser callbacks.
 */
class Privacy_Handler {

	/**
	 * Export/erase page size.
	 */
	private const PAGE_SIZE = 50;

	/**
	 * Related transient keys that may contain debug/event snapshots.
	 */
	private const RELATED_TRANSIENT_KEYS = array(
		'clicutcl_dispatch_buffer',
		'clicutcl_v2_events_buffer',
		'clicutcl_last_error',
	);

	/**
	 * Related option keys that may contain debug/event snapshots.
	 */
	private const RELATED_OPTION_KEYS = array(
		'clicutcl_dispatch_log',
		'clicutcl_last_error',
		'clicutcl_attempts',
	);

	/**
	 * Whether a text holds an email address, see email_presence(). Ordered: a higher value is surer.
	 */
	private const EMAIL_ABSENT  = 0;
	private const EMAIL_GLUED   = 1;
	private const EMAIL_PRESENT = 2;

	/**
	 * A URL in a text: from the first `/` or `?` of a word to its end.
	 */
	private const URL_WORD = '/[\/?][^\s"<>]*+/';

	/**
	 * What may stand before an email address, see address_match().
	 *
	 * CLEAR: nothing that can belong to the address. `b@x.com` is not in `bob@x.com`, `a.b@x.com` or `a+b@x.com`.
	 * Characters that are legal in an address but in practice separate it (`/`, `=`, `&`, `?` and similar) may.
	 *
	 * LOOSE: also a `-`, `_`, `+` or `.` with nothing before it, as in a list, and an ID prefix that
	 * Event::normalize() adds to a value (`lead_b@x.com`).
	 */
	private const CLEAR_BEFORE = '(?<![%1$s_.+-])(?<![%1$s]\')';
	private const LOOSE_BEFORE = '(?:(?<![%1$s])(?<![%1$s_+-][_.+-])(?<![%1$s]\')|(?<=(?<![%1$s_.+-])evt_|(?<![%1$s_.+-])trl_|(?<![%1$s_.+-])anon_|(?<![%1$s_.+-])lead_))';

	/**
	 * Register privacy hooks.
	 */
	public function register_hooks(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'register_eraser' ) );
	}

	/**
	 * Register exporter callback.
	 *
	 * @param array<string,array<string,mixed>> $exporters Exporters list.
	 * @return array<string,array<string,mixed>>
	 */
	public function register_exporter( array $exporters ): array {
		$exporters['clicutcl'] = array(
			'exporter_friendly_name' => __( 'ClickTrail Tracking Data', 'click-trail-handler' ),
			'callback'               => array( $this, 'export_user_data' ),
		);

		// Registration attribution lives in user meta and is matched through the WordPress user with this
		// email, not through the events-table match above, so it is a separate exporter and eraser.
		$exporters['clicutcl-user-registration'] = array(
			'exporter_friendly_name' => __( 'ClickTrail Registration Attribution', 'click-trail-handler' ),
			'callback'               => array( $this, 'export_registration_data' ),
		);

		return $exporters;
	}

	/**
	 * Register eraser callback.
	 *
	 * @param array<string,array<string,mixed>> $erasers Erasers list.
	 * @return array<string,array<string,mixed>>
	 */
	public function register_eraser( array $erasers ): array {
		$erasers['clicutcl'] = array(
			'eraser_friendly_name' => __( 'ClickTrail Tracking Data', 'click-trail-handler' ),
			'callback'             => array( $this, 'erase_user_data' ),
		);

		$erasers['clicutcl-user-registration'] = array(
			'eraser_friendly_name' => __( 'ClickTrail Registration Attribution', 'click-trail-handler' ),
			'callback'             => array( $this, 'erase_registration_data' ),
		);

		return $erasers;
	}

	/**
	 * Export the attribution ClickTrail stored on the user at registration (Ultimate Member).
	 *
	 * @param string $email Email address.
	 * @param int    $page  Page number.
	 * @return array{data:array<int,array<string,mixed>>,done:bool}
	 */
	public function export_registration_data( string $email, int $page = 1 ): array {
		$export = ( new User_Registration_Privacy() )->export_user_data( $email, $page );

		return array(
			'data' => $export['items'],
			'done' => $export['done'],
		);
	}

	/**
	 * Erase the attribution ClickTrail stored on the user at registration (Ultimate Member).
	 *
	 * @param string $email Email address.
	 * @param int    $page  Page number.
	 * @return array{items_removed:bool,items_retained:bool,messages:array<int,string>,done:bool}
	 */
	public function erase_registration_data( string $email, int $page = 1 ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Required by the WordPress personal data eraser callback signature.
		return ( new User_Registration_Privacy() )->erase_user_data( $email );
	}

	/**
	 * Export tracked data for a specific email address.
	 *
	 * @param string $email Email address.
	 * @param int    $page  Page number.
	 * @return array{data:array<int,array<string,mixed>>,done:bool}
	 */
	public function export_user_data( string $email, int $page = 1 ): array {
		global $wpdb;

		$page = max( 1, $page );

		if ( ! is_email( $email ) ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}

		$table = $this->get_events_table_name();
		$rows  = array();

		$user_id = (int) email_exists( $email );
		if ( $this->table_exists( $table ) ) {
			$table_escaped = esc_sql( $table );
			$where         = $this->build_event_match_where( $email, $user_id );
			$offset        = ( $page - 1 ) * self::PAGE_SIZE;

			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name and WHERE clause are plugin-owned.
			$query = "SELECT id, event_type, event_data, created_at FROM {$table_escaped} WHERE {$where['sql']} ORDER BY created_at DESC LIMIT %d OFFSET %d";

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Required for privacy export callbacks.
			$rows = $wpdb->get_results(
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Params merged dynamically via array_merge.
				$wpdb->prepare(
					$query, // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $query built above.
					array_merge( $where['params'], array( self::PAGE_SIZE, $offset ) )
				),
				ARRAY_A
			);
			$rows = is_array( $rows ) ? $rows : array();
		}

		// Paging follows the rows the page query returned; the SQL match is only a prefilter, so
		// rows that merely contain the email or ID as a substring are dropped here.
		$fetched = count( $rows );
		$rows    = $this->filter_rows_for_subject( $rows, $email, $user_id );

		$export_items = array();

		foreach ( $rows as $row ) {
			$raw_data = $this->normalize_event_data_for_export( $row['event_data'] ?? '' );

			$export_items[] = array(
				'group_id'    => 'clicutcl_events',
				'group_label' => __( 'ClickTrail Events', 'click-trail-handler' ),
				'item_id'     => 'clicutcl-event-' . absint( $row['id'] ?? 0 ),
				'data'        => array(
					array(
						'name'  => __( 'Event Type', 'click-trail-handler' ),
						'value' => sanitize_text_field( (string) ( $row['event_type'] ?? '' ) ),
					),
					array(
						'name'  => __( 'Date', 'click-trail-handler' ),
						'value' => sanitize_text_field( (string) ( $row['created_at'] ?? '' ) ),
					),
					array(
						'name'  => __( 'Event Data', 'click-trail-handler' ),
						'value' => $raw_data,
					),
				),
			);
		}

		if ( 1 === $page ) {
			$export_items = array_merge(
				$export_items,
				$this->export_related_storage_items( $email, $user_id )
			);
		}

		if ( 1 === $page ) {
			$export_items = array_merge(
				$export_items,
				$this->export_whatsapp_ref_items( $this->collect_subject_visitor_ids( $email, $user_id ) )
			);
		}

		$touch_items  = $this->export_touch_events_items( $email, $page );
		$export_items = array_merge( $export_items, $touch_items['items'] );
		$woo_items    = ( new Woo_Order_Privacy() )->export_order_data( $email, $page );
		$edd_items    = ( new Edd_Order_Privacy() )->export_order_data( $email, $page );
		$export_items = array_merge( $export_items, $woo_items['items'], $edd_items['items'] );

		return array(
			'data' => $export_items,
			'done' => $fetched < self::PAGE_SIZE && $touch_items['done'] && $woo_items['done'] && $edd_items['done'],
		);
	}

	/**
	 * Export the WhatsApp reference rows of the given visitor IDs.
	 *
	 * The rows hold no email; they are matched like the eraser matches them, through the visitor IDs
	 * recorded in the subject's logged events.
	 *
	 * @param string[] $visitor_ids Visitor IDs.
	 * @return array<int,array<string,mixed>> Export items.
	 */
	public function export_whatsapp_ref_items( array $visitor_ids ): array {
		$items = array();
		$rows  = \CLICUTCL\Database\Whatsapp_Ref_Store::find_by_visitor_ids(
			$visitor_ids,
			function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1
		);

		foreach ( $rows as $row ) {
			$items[] = array(
				'group_id'    => 'clicutcl_whatsapp_refs',
				'group_label' => __( 'ClickTrail WhatsApp References', 'click-trail-handler' ),
				'item_id'     => 'clicutcl-whatsapp-ref-' . sanitize_key( (string) $row['code'] ),
				'data'        => array(
					array(
						'name'  => __( 'Reference code', 'click-trail-handler' ),
						'value' => sanitize_text_field( (string) $row['code'] ),
					),
					array(
						'name'  => __( 'Created', 'click-trail-handler' ),
						'value' => sanitize_text_field( (string) $row['created_at'] ),
					),
					array(
						'name'  => __( 'Expires', 'click-trail-handler' ),
						'value' => sanitize_text_field( (string) $row['expires_at'] ),
					),
					array(
						'name'  => __( 'Attribution snapshot', 'click-trail-handler' ),
						'value' => (string) wp_json_encode(
							array(
								'selected_click_id' => $row['selected_click_id'],
								'attribution'       => $row['attribution'],
							)
						),
					),
				),
			);
		}

		return $items;
	}

	/**
	 * Visitor IDs recorded in all of the subject's logged events (same match as the export and eraser).
	 *
	 * @param string $email   Email address.
	 * @param int    $user_id WordPress user ID (0 when none).
	 * @return string[]
	 */
	private function collect_subject_visitor_ids( string $email, int $user_id ): array {
		global $wpdb;

		$table = $this->get_events_table_name();
		if ( ! $this->table_exists( $table ) ) {
			return array();
		}

		$table_escaped = esc_sql( $table );
		$where         = $this->build_event_match_where( $email, $user_id );
		$ids           = array();
		// Read-only walk in pages, bounded so a very large log cannot stall the export request.
		for ( $offset = 0; $offset < self::PAGE_SIZE * 200; $offset += self::PAGE_SIZE ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name and WHERE clause are plugin-owned.
			$query = "SELECT event_data FROM {$table_escaped} WHERE {$where['sql']} ORDER BY id ASC LIMIT %d OFFSET %d";
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Required for privacy export callbacks; params merged dynamically.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					$query, // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $query built above.
					array_merge( $where['params'], array( self::PAGE_SIZE, $offset ) )
				),
				ARRAY_A
			);
			$rows = is_array( $rows ) ? $rows : array();
			$ids  = array_merge( $ids, \CLICUTCL\Database\Whatsapp_Ref_Store::visitor_ids_from_event_rows( $this->filter_rows_for_subject( $rows, $email, $user_id ) ) );
			if ( count( $rows ) < self::PAGE_SIZE ) {
				break;
			}
		}

		return array_values( array_unique( $ids ) );
	}

	/**
	 * Erase tracked data for a specific email address.
	 *
	 * @param string $email Email address.
	 * @param int    $page  Page number.
	 * @return array{items_removed:bool,items_retained:bool,messages:array<int,string>,done:bool}
	 */
	public function erase_user_data( string $email, int $page = 1 ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Required by the WordPress personal data eraser callback signature.
		global $wpdb;

		if ( ! is_email( $email ) ) {
			return array(
				'items_removed'  => false,
				'items_retained' => false,
				'messages'       => array(),
				'done'           => true,
			);
		}

		$table     = $this->get_events_table_name();
		$rows      = array();
		$scan_done = true;

		$user_id  = (int) email_exists( $email );
		$exists   = $this->table_exists( $table );
		$retained = $this->last_query_failed();
		if ( $exists ) {
			$scan      = $this->select_subject_rows_for_erase( esc_sql( $table ), $this->build_event_match_where( $email, $user_id ), $email, $user_id );
			$rows      = $scan['rows'];
			$scan_done = $scan['done'];
			$retained  = $scan['failed'];
		}

		$table_escaped = esc_sql( $table );

		$removed_any = false;
		$messages    = $retained ? array( __( 'Some ClickTrail event records could not be deleted.', 'click-trail-handler' ) ) : array();

		// WhatsApp reference rows hold a random browser visitor ID and no email, so they are reached only
		// through the visitor IDs recorded in this subject's logged events. They go first: when that fails, the
		// events stay too, so that a repeated request still finds them. It ends here, as after a failed read.
		$wa_deleted = \CLICUTCL\Database\Whatsapp_Ref_Store::delete_by_visitor_ids(
			\CLICUTCL\Database\Whatsapp_Ref_Store::visitor_ids_from_event_rows( $rows )
		);
		if ( false === $wa_deleted ) {
			$rows       = array();
			$scan_done  = true;
			$retained   = true;
			$messages[] = __( 'Some ClickTrail WhatsApp reference records could not be deleted.', 'click-trail-handler' );
		} elseif ( $wa_deleted > 0 ) {
			$removed_any = true;
		}

		$event_ids = array_values(
			array_filter(
				array_map(
					static function ( array $row ): int {
						return absint( $row['id'] ?? 0 );
					},
					$rows
				)
			)
		);

		if ( ! empty( $event_ids ) ) {
			$placeholders = implode( ', ', array_fill( 0, count( $event_ids ), '%d' ) );

			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name and placeholder count are plugin-owned.
			$delete_query = "DELETE FROM {$table_escaped} WHERE id IN ({$placeholders})";

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Required for privacy erasure callbacks.
			$deleted = $wpdb->query(
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Placeholder list assembled to match the selected IDs.
				$wpdb->prepare( $delete_query, $event_ids )
			);

			if ( false !== $deleted && $deleted > 0 ) {
				$removed_any = true;
				if ( $deleted < count( $event_ids ) ) {
					$retained   = true;
					$messages[] = __( 'Some ClickTrail event records could not be deleted.', 'click-trail-handler' );
				}
			} elseif ( ! empty( $rows ) ) {
				$retained   = true;
				$messages[] = __( 'Some ClickTrail event records could not be deleted.', 'click-trail-handler' );
			}

			if ( $retained && defined( 'WP_DEBUG' ) && WP_DEBUG && ! empty( $wpdb->last_error ) ) {
				// translators: %s: database error message.
				$messages[] = sprintf( __( 'Database error: %s', 'click-trail-handler' ), sanitize_text_field( $wpdb->last_error ) );
			}
		}

		$related = $this->erase_related_storage( $email, $user_id );
		if ( ! empty( $related['items_removed'] ) ) {
			$removed_any = true;
		}
		if ( ! empty( $related['items_retained'] ) ) {
			$retained = true;
		}
		if ( ! empty( $related['messages'] ) && is_array( $related['messages'] ) ) {
			$messages = array_merge( $messages, $related['messages'] );
		}

		$queue = $this->erase_queue_records( $email );
		if ( ! empty( $queue['items_removed'] ) ) {
			$removed_any = true;
		}
		if ( ! empty( $queue['items_retained'] ) ) {
			$retained = true;
		}
		if ( ! empty( $queue['messages'] ) && is_array( $queue['messages'] ) ) {
			$messages = array_merge( $messages, $queue['messages'] );
		}

		$touch_events = $this->erase_touch_events( $email );
		if ( ! empty( $touch_events['items_removed'] ) ) {
			$removed_any = true;
		}
		if ( ! empty( $touch_events['items_retained'] ) ) {
			$retained = true;
		}
		if ( ! empty( $touch_events['messages'] ) && is_array( $touch_events['messages'] ) ) {
			$messages = array_merge( $messages, $touch_events['messages'] );
		}

		$woo = ( new Woo_Order_Privacy() )->erase_order_data( $email, $page );
		$edd = ( new Edd_Order_Privacy() )->erase_order_data( $email, $page );
		if ( ! empty( $woo['items_removed'] ) || ! empty( $edd['items_removed'] ) ) {
			$removed_any = true;
		}
		if ( ! empty( $woo['items_retained'] ) || ! empty( $edd['items_retained'] ) ) {
			$retained = true;
		}
		foreach ( array( $woo, $edd ) as $order_result ) {
			if ( ! empty( $order_result['messages'] ) && is_array( $order_result['messages'] ) ) {
				$messages = array_merge( $messages, $order_result['messages'] );
			}
		}

		return array(
			'items_removed'  => $removed_any,
			'items_retained' => $retained,
			'messages'       => array_values( array_unique( $messages ) ),
			'done'           => $scan_done && $woo['done'] && $edd['done'],
		);
	}

	/**
	 * Build table name.
	 *
	 * @return string
	 */
	private function get_events_table_name(): string {
		global $wpdb;
		return $wpdb->prefix . 'clicutcl_events';
	}

	/**
	 * Build touch events table name.
	 *
	 * @return string
	 */
	private function get_touch_events_table_name(): string {
		global $wpdb;
		return $wpdb->prefix . 'clicutcl_touch_events';
	}

	/**
	 * Check if table exists.
	 *
	 * @param string $table Table name.
	 * @return bool
	 */
	private function table_exists( string $table ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Lightweight existence check.
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );

		return is_string( $found ) && $found === $table;
	}

	/**
	 * Whether the query that just ran failed. `wpdb` clears its error at the start of every query, so an older
	 * error does not count.
	 *
	 * @return bool
	 */
	private function last_query_failed(): bool {
		global $wpdb;

		return ! empty( $wpdb->last_error );
	}

	/**
	 * Select up to one page of event rows that exactly belong to the subject, for erasure.
	 *
	 * The SQL match is a substring prefilter, so rows are verified in PHP. Candidates are read by
	 * `id` cursor (not by page): a page of look-alike rows that are not deleted would otherwise be
	 * re-read forever. The scan stops once a page of verified rows is collected or the table is
	 * exhausted; `done` is true only for the latter, so the eraser is called again after a full page
	 * and always makes progress (each call deletes the rows it returns). A failed read ends the scan with
	 * `failed`, because asking for another page would repeat it for as long as the database is broken.
	 *
	 * @param string                                     $table_escaped Escaped events table name.
	 * @param array{sql:string,params:array<int,string>} $where         Prefilter from build_event_match_where().
	 * @param string                                     $email         Email address.
	 * @param int                                        $user_id       WordPress user ID (0 when none).
	 * @return array{rows:array<int,array<string,mixed>>,done:bool,failed:bool}
	 */
	private function select_subject_rows_for_erase( string $table_escaped, array $where, string $email, int $user_id ): array {
		global $wpdb;

		$matched = array();
		$last_id = 0;
		while ( true ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name and WHERE clause are plugin-owned.
			$query = "SELECT id, event_data FROM {$table_escaped} WHERE id > %d AND {$where['sql']} ORDER BY id ASC LIMIT %d";

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Required for privacy erasure callbacks; params merged dynamically.
			$candidates = $wpdb->get_results(
				$wpdb->prepare(
					$query, // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $query built above.
					array_merge( array( $last_id ), $where['params'], array( self::PAGE_SIZE ) )
				),
				ARRAY_A
			);
			$candidates = is_array( $candidates ) ? $candidates : array();
			$failed     = $this->last_query_failed();

			foreach ( $candidates as $candidate ) {
				$last_id = max( $last_id, absint( $candidate['id'] ?? 0 ) );
				if ( ! $this->event_row_belongs_to_subject( (string) ( $candidate['event_data'] ?? '' ), $email, $user_id ) ) {
					continue;
				}

				$matched[] = $candidate;
				if ( count( $matched ) >= self::PAGE_SIZE ) {
					return array(
						'rows'   => $matched,
						'done'   => false,
						'failed' => $failed,
					);
				}
			}

			if ( count( $candidates ) < self::PAGE_SIZE ) {
				return array(
					'rows'   => $matched,
					'done'   => true,
					'failed' => $failed,
				);
			}
		}
	}

	/**
	 * Keep only the rows whose payload exactly belongs to the subject.
	 *
	 * @param array<int,array<string,mixed>> $rows    Candidate rows with an `event_data` column.
	 * @param string                         $email   Email address.
	 * @param int                            $user_id WordPress user ID (0 when none).
	 * @return array<int,array<string,mixed>>
	 */
	private function filter_rows_for_subject( array $rows, string $email, int $user_id ): array {
		return array_values(
			array_filter(
				$rows,
				function ( array $row ) use ( $email, $user_id ): bool {
					return $this->event_row_belongs_to_subject( (string) ( $row['event_data'] ?? '' ), $email, $user_id );
				}
			)
		);
	}

	/**
	 * Whether an event payload exactly identifies the subject.
	 *
	 * A value matches when it is the email itself (whole value, case-insensitive: `b@x.com` is not
	 * inside `bob@x.com`), a `hashed_email` field equal to the SHA-256 of the email (what form
	 * submissions store), a `user_id` field equal to the user ID (`5` is not `55`), or a `user_hash`
	 * field equal to the user's salted hash. Fields are looked up at any depth, as the SQL prefilter
	 * does. A payload that is not JSON matches only when the whole string is the email.
	 *
	 * @param string $event_data Raw `event_data`.
	 * @param string $email      Email address.
	 * @param int    $user_id    WordPress user ID (0 when none).
	 * @return bool
	 */
	private function event_row_belongs_to_subject( string $event_data, string $email, int $user_id ): bool {
		$email_lc = strtolower( trim( $email ) );
		$decoded  = json_decode( $event_data, true );
		if ( ! is_array( $decoded ) ) {
			return '' !== $email_lc && strtolower( trim( $event_data ) ) === $email_lc;
		}

		$user_hash = $user_id > 0 ? hash( 'sha256', (string) $user_id . wp_salt( 'auth' ) ) : '';

		return $this->payload_node_matches_subject( $decoded, $email_lc, $this->hashed_email( $email ), $user_id, $user_hash );
	}

	/**
	 * The `identity.hashed_email` value a form submission stores for an email: plain SHA-256 of the
	 * trimmed, lower-cased address, no salt (`Identity_Resolver::resolve()`).
	 *
	 * @param string $email Email address.
	 * @return string '' for an empty address.
	 */
	private function hashed_email( string $email ): string {
		$email = strtolower( trim( $email ) );

		return '' === $email ? '' : hash( 'sha256', $email );
	}

	/**
	 * Depth-first exact match of a decoded payload node.
	 *
	 * @param array  $node       Decoded JSON node.
	 * @param string $email_lc   Lower-cased email.
	 * @param string $email_hash Identity-resolver hash of the email ('' when none).
	 * @param int    $user_id    WordPress user ID (0 when none).
	 * @param string $user_hash  Salted user hash ('' when no user).
	 * @return bool
	 */
	private function payload_node_matches_subject( array $node, string $email_lc, string $email_hash, int $user_id, string $user_hash ): bool {
		foreach ( $node as $key => $value ) {
			if ( is_array( $value ) ) {
				if ( $this->payload_node_matches_subject( $value, $email_lc, $email_hash, $user_id, $user_hash ) ) {
					return true;
				}
				continue;
			}

			if ( is_string( $value ) && '' !== $email_lc && strtolower( trim( $value ) ) === $email_lc ) {
				return true;
			}

			if ( '' !== $email_hash && 'hashed_email' === $key && is_string( $value ) && hash_equals( $email_hash, strtolower( $value ) ) ) {
				return true;
			}

			if ( $user_id > 0 && 'user_id' === $key && ( is_int( $value ) || is_string( $value ) ) && (string) $value === (string) $user_id ) {
				return true;
			}

			if ( '' !== $user_hash && 'user_hash' === $key && is_string( $value ) && hash_equals( $user_hash, $value ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Build WHERE clause/params to match user-linked event records.
	 *
	 * Event table currently stores JSON in `event_data`, so the SQL match is a substring prefilter that
	 * callers MUST verify with event_row_belongs_to_subject():
	 * - legacy numeric user id (`"user_id":123` or `"user_id":"123"`),
	 * - email values,
	 * - the SHA-256 `identity.hashed_email` form submissions store,
	 * - salted user hash used by current tracking flows.
	 *
	 * @param string $email   Email address.
	 * @param int    $user_id WordPress user ID (if found).
	 * @return array{sql:string,params:array<int,string>}
	 */
	private function build_event_match_where( string $email, int $user_id ): array {
		$params = array(
			'%' . $this->escape_like( $email ) . '%',
			'%' . $this->hashed_email( $email ) . '%', // Hex digest: nothing to escape.
		);

		$clauses = array(
			'event_data LIKE %s',
			'event_data LIKE %s',
		);

		if ( $user_id > 0 ) {
			$user_id_raw   = '%' . $this->escape_like( '"user_id":' . $user_id ) . '%';
			$user_id_str   = '%' . $this->escape_like( '"user_id":"' . $user_id . '"' ) . '%';
			$user_hash     = hash( 'sha256', (string) $user_id . wp_salt( 'auth' ) );
			$user_hash_raw = '%' . $this->escape_like( '"user_hash":"' . $user_hash . '"' ) . '%';

			$clauses[] = 'event_data LIKE %s';
			$clauses[] = 'event_data LIKE %s';
			$clauses[] = 'event_data LIKE %s';

			$params[] = $user_id_raw;
			$params[] = $user_id_str;
			$params[] = $user_hash_raw;
		}

		return array(
			'sql'    => '( ' . implode( ' OR ', $clauses ) . ' )',
			'params' => $params,
		);
	}

	/**
	 * Normalize raw JSON event payload for export.
	 *
	 * @param string $event_data Raw event payload.
	 * @return string
	 */
	private function normalize_event_data_for_export( string $event_data ): string {
		$decoded = json_decode( $event_data, true );

		if ( is_array( $decoded ) ) {
			$json = wp_json_encode( $decoded );
			return is_string( $json ) ? $json : '';
		}

		return sanitize_textarea_field( $event_data );
	}

	/**
	 * Export matching entries from related debug options/transients.
	 *
	 * @param string $email   Email address.
	 * @param int    $user_id WordPress user ID.
	 * @return array<int,array<string,mixed>>
	 */
	private function export_related_storage_items( string $email, int $user_id ): array {
		$markers = $this->build_personal_markers( $email, $user_id );
		$items   = array();

		foreach ( self::RELATED_TRANSIENT_KEYS as $key ) {
			$stored  = get_transient( $key );
			$records = false === $stored ? null : $this->exportable_records( $stored, $markers, $email, $user_id );
			if ( null === $records ) {
				continue;
			}

			$items[] = array(
				'group_id'    => 'clicutcl_debug_storage',
				'group_label' => __( 'ClickTrail Debug Storage', 'click-trail-handler' ),
				'item_id'     => 'transient-' . sanitize_key( $key ),
				'data'        => array(
					array(
						'name'  => __( 'Storage Type', 'click-trail-handler' ),
						'value' => 'transient',
					),
					array(
						'name'  => __( 'Storage Key', 'click-trail-handler' ),
						'value' => sanitize_text_field( $key ),
					),
					array(
						'name'  => __( 'Data Snapshot', 'click-trail-handler' ),
						'value' => $this->value_to_snapshot( $records ),
					),
				),
			);
		}

		$missing = new \stdClass();
		foreach ( self::RELATED_OPTION_KEYS as $key ) {
			$stored  = get_option( $key, $missing );
			$records = $missing === $stored ? null : $this->exportable_records( $stored, $markers, $email, $user_id );
			if ( null === $records ) {
				continue;
			}

			$items[] = array(
				'group_id'    => 'clicutcl_debug_storage',
				'group_label' => __( 'ClickTrail Debug Storage', 'click-trail-handler' ),
				'item_id'     => 'option-' . sanitize_key( $key ),
				'data'        => array(
					array(
						'name'  => __( 'Storage Type', 'click-trail-handler' ),
						'value' => 'option',
					),
					array(
						'name'  => __( 'Storage Key', 'click-trail-handler' ),
						'value' => sanitize_text_field( $key ),
					),
					array(
						'name'  => __( 'Data Snapshot', 'click-trail-handler' ),
						'value' => $this->value_to_snapshot( $records ),
					),
				),
			);
		}

		return $items;
	}

	/**
	 * The records of a debug value that an export may show to the subject.
	 *
	 * ClickTrail writes a list of records, or one flat record (the last error). Any other value is not shown,
	 * because nothing tells where one person's data ends. An erase deletes such a value whole.
	 *
	 * @param mixed             $stored  Stored value.
	 * @param array<int,string> $markers Marker strings.
	 * @param string            $email   Email address.
	 * @param int               $user_id WordPress user ID (0 when none).
	 * @return array|null Null when there is nothing to show.
	 */
	private function exportable_records( $stored, array $markers, string $email, int $user_id ): ?array {
		if ( ! is_array( $stored ) ) {
			return null;
		}

		if ( $this->is_list_array( $stored ) ) {
			$own = array();
			foreach ( $stored as $record ) {
				$own[] = is_array( $record ) ? $this->exportable_record( $record, $markers, $email, $user_id ) : null;
			}
			$own = array_values( array_filter( $own ) );

			return empty( $own ) ? null : $own;
		}

		foreach ( $stored as $field ) {
			if ( is_array( $field ) || is_object( $field ) ) {
				return null;
			}
		}

		return $this->exportable_record( $stored, $markers, $email, $user_id );
	}

	/**
	 * A debug record as an export shows it, or null when it is not surely the subject's.
	 *
	 * The whole record decides whether it is the subject's. Its `message` can be the answer of a remote server,
	 * which can name anybody in any form, so a note takes its place. In what is left every address must be exactly
	 * the subject's, and so must every user ID and hash: `lead_b@x.com` is good enough to erase, not to show.
	 *
	 * @param array             $record  Record.
	 * @param array<int,string> $markers Marker strings.
	 * @param string            $email   Email address.
	 * @param int               $user_id WordPress user ID (0 when none).
	 * @return array|null
	 */
	private function exportable_record( array $record, array $markers, string $email, int $user_id ): ?array {
		if ( ! $this->value_matches_markers( $record, $markers, self::EMAIL_PRESENT ) ) {
			return null;
		}

		if ( isset( $record['message'] ) ) {
			$record['message'] = __( 'Left out: this text can come from another server and can name other people.', 'click-trail-handler' );
		}

		$json  = strtolower( (string) wp_json_encode( $record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
		$email = strtolower( trim( $email ) );
		if ( false === preg_match_all( '/[^\s"<>(),:;]*(?:@|%(?:25)*40)[^\s"<>(),:;]*/', $json, $addresses )
			|| false === preg_match_all( '/"(?:user_id|user_hash|hashed_email)":"?([^",}\]]*)/', $json, $ids ) ) {
			return null;
		}

		$own = array( $email, '', '0', 'null', $this->hashed_email( $email ) );
		if ( $user_id > 0 ) {
			$own[] = (string) $user_id;
			$own[] = hash( 'sha256', (string) $user_id . wp_salt( 'auth' ) );
		}

		return array() === array_diff( array_merge( $addresses[0], $ids[1] ), $own ) ? $record : null;
	}

	/**
	 * Erase matching records from related debug options/transients.
	 *
	 * @param string $email   Email address.
	 * @param int    $user_id WordPress user ID.
	 * @return array{items_removed:bool,items_retained:bool,messages:array<int,string>}
	 */
	private function erase_related_storage( string $email, int $user_id ): array {
		$markers     = $this->build_personal_markers( $email, $user_id );
		$removed_any = false;
		$retained    = false;
		$messages    = array();

		$changed        = false;
		$removed_record = false;
		foreach ( self::RELATED_TRANSIENT_KEYS as $key ) {
			$stored = get_transient( $key );
			if ( false === $stored || ! $this->value_matches_markers( $stored, $markers ) ) {
				continue;
			}

			$others  = is_array( $stored ) ? $this->scrub_storage_data( $stored, $markers, $changed, $removed_record ) : array();
			$updated = empty( $others ) ? delete_transient( $key ) : set_transient( $key, $others, $this->transient_seconds_left( $key ) );
			if ( $updated ) {
				$removed_any = true;
			} else {
				$retained   = true;
				$messages[] = __( 'Some ClickTrail transient debug records could not be deleted.', 'click-trail-handler' );
			}
		}

		$missing = new \stdClass();
		foreach ( self::RELATED_OPTION_KEYS as $key ) {
			$stored = get_option( $key, $missing );
			if ( $missing === $stored || ! $this->value_matches_markers( $stored, $markers ) ) {
				continue;
			}

			if ( is_array( $stored ) ) {
				$changed        = false;
				$removed_record = false;
				$scrubbed       = $this->scrub_storage_data( $stored, $markers, $changed, $removed_record );

				if ( ! $changed ) {
					continue;
				}

				$updated = empty( $scrubbed ) ? delete_option( $key ) : update_option( $key, $scrubbed, false );
				if ( $updated ) {
					if ( $removed_record ) {
						$removed_any = true;
					}
				} else {
					$retained   = true;
					$messages[] = __( 'Some ClickTrail option debug records could not be updated.', 'click-trail-handler' );
				}
				continue;
			}

			if ( delete_option( $key ) ) {
				$removed_any = true;
			} else {
				$retained   = true;
				$messages[] = __( 'Some ClickTrail option debug records could not be deleted.', 'click-trail-handler' );
			}
		}

		return array(
			'items_removed'  => $removed_any,
			'items_retained' => $retained,
			'messages'       => array_values( array_unique( $messages ) ),
		);
	}

	/**
	 * Seconds until a transient expires, so that rewriting it does not keep other people's records longer.
	 *
	 * A site with an external object cache does not tell. One hour is then used, the shortest life ClickTrail
	 * gives these buffers.
	 *
	 * @param string $key Transient key.
	 * @return int
	 */
	private function transient_seconds_left( string $key ): int {
		$left = (int) get_option( '_transient_timeout_' . $key, 0 ) - time();

		return $left > 0 ? $left : HOUR_IN_SECONDS;
	}

	/**
	 * Eraser result when table_exists() found no table: nothing to erase, unless the check itself failed.
	 *
	 * @param string $message Message for a failed check.
	 * @return array{items_removed:bool,items_retained:bool,messages:array<int,string>}
	 */
	private function missing_table_result( string $message ): array {
		$failed = $this->last_query_failed();

		return array(
			'items_removed'  => false,
			'items_retained' => $failed,
			'messages'       => $failed ? array( $message ) : array(),
		);
	}

	/**
	 * Erase queued server-side delivery records for a subject.
	 *
	 * The payload normally identifies the person by the SHA-256 hashed email. Such a row is deleted in SQL:
	 * a digest cannot be part of somebody else's value. A raw address can only sit inside other text (a landing
	 * page URL, a field an extension added), where a substring match for `b@x.com` also hits `bob@x.com`. So the
	 * raw match is only a prefilter, read by `id` cursor one page at a time and verified in PHP before deletion.
	 * An unclear match is deleted: missing the subject's row is worse than deleting one row too many.
	 *
	 * @param string $email Email address.
	 * @return array{items_removed:bool,items_retained:bool,messages:array<int,string>}
	 */
	private function erase_queue_records( string $email ): array {
		global $wpdb;

		$table = $wpdb->prefix . 'clicutcl_queue';
		if ( ! $this->table_exists( $table ) ) {
			return $this->missing_table_result( __( 'Some ClickTrail queued delivery records could not be deleted.', 'click-trail-handler' ) );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Required for privacy erasure callbacks.
		$deleted     = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE LOWER( payload ) LIKE %s', $table, '%' . $this->hashed_email( $email ) . '%' ) );
		$removed_any = is_int( $deleted ) && $deleted > 0;
		$failed      = false === $deleted;
		$last_id     = 0;

		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Required for privacy erasure callbacks.
			$candidates = $wpdb->get_results( $wpdb->prepare( 'SELECT id, payload FROM %i WHERE id > %d AND LOWER( payload ) LIKE %s ORDER BY id ASC LIMIT %d', $table, $last_id, $this->loose_email_like( $email ), self::PAGE_SIZE ), ARRAY_A );
			$candidates = is_array( $candidates ) ? $candidates : array();
			$fetched    = count( $candidates );
			$failed     = $failed || $this->last_query_failed();

			foreach ( $candidates as $candidate ) {
				$last_id = absint( $candidate['id'] );
				if ( ! $this->queue_payload_is_erasable( (string) $candidate['payload'], $email ) ) {
					continue;
				}

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Required for privacy erasure callbacks.
				$deleted     = $wpdb->delete( $table, array( 'id' => $last_id ), array( '%d' ) );
				$failed      = $failed || false === $deleted;
				$removed_any = $removed_any || ( is_int( $deleted ) && $deleted > 0 );
			}
		} while ( self::PAGE_SIZE === $fetched );

		return array(
			'items_removed'  => $removed_any,
			'items_retained' => $failed,
			'messages'       => $failed ? array( __( 'Some ClickTrail queued delivery records could not be deleted.', 'click-trail-handler' ) ) : array(),
		);
	}

	/**
	 * LIKE pattern, for a lower-cased column, that hits every text in which email_presence() can find the address.
	 *
	 * Letters, digits, `.`, `_` and `-` are stored as they are. Any other character of an address (`@`, `/`,
	 * `+`, `'`, non-ASCII) can be stored as a JSON or URL escape, so it becomes a wildcard.
	 *
	 * @param string $email Email address.
	 * @return string
	 */
	private function loose_email_like( string $email ): string {
		$literals = preg_split( '/[^a-z0-9._-]+/', strtolower( trim( $email ) ) );

		return '%' . implode( '%', array_map( array( $this, 'escape_like' ), is_array( $literals ) ? $literals : array() ) ) . '%';
	}

	/**
	 * Whether a queue payload that does not hold the subject's hashed email is erased for the raw address.
	 *
	 * An unclear address (EMAIL_GLUED) can be the subject's or somebody else's. The row's own hashed email
	 * decides: rows with the subject's hash are already deleted, so a hash found here is another person's.
	 *
	 * @param string $payload Queue payload.
	 * @param string $email   Email address.
	 * @return bool
	 */
	private function queue_payload_is_erasable( string $payload, string $email ): bool {
		$presence = $this->email_presence( $payload, $email );
		if ( self::EMAIL_GLUED === $presence ) {
			return 1 !== preg_match( '/"hashed_email"\s*:\s*"[0-9a-f]{64}"/i', $payload );
		}

		return self::EMAIL_PRESENT === $presence;
	}

	/**
	 * Whether a text (JSON, valid or not, or anything else) holds this email address, and not merely a longer
	 * address that contains it.
	 *
	 * The text is read as stored, with JSON escapes resolved (three levels, for JSON kept as a string inside
	 * JSON) and with URL encoding resolved (three times). Case is ignored.
	 *
	 * - EMAIL_PRESENT: it does, or that is likely, or the text could not be checked. Good enough to erase. An
	 *   export needs more, see exportable_record().
	 *   Outside a URL a LOOSE_BEFORE is enough, because missing the subject's row is worse than deleting one row
	 *   too many.
	 * - EMAIL_GLUED: only in a URL, and what stands before it can belong to the address or not: `?u=lead_b@x.com`,
	 *   a `+` that can be a space, or any text where octets were removed, see stripped_url_holds_email().
	 * - EMAIL_ABSENT: not there, or only as part of somebody else's address.
	 *
	 * @param string $text  Text.
	 * @param string $email Email address.
	 * @return int One of the EMAIL_* constants.
	 */
	private function email_presence( string $text, string $email ): int {
		$email = trim( $email );
		$best  = self::EMAIL_ABSENT;
		if ( '' === $email ) {
			return $best;
		}

		for ( $level = 0; $level <= 3; $level++ ) {
			$plain = $text;
			$form  = $text;
			for ( $pass = 0; $pass <= 3; $pass++ ) {
				if ( $this->address_match( self::CLEAR_BEFORE, $plain, $email )
					|| $this->address_match( self::LOOSE_BEFORE, (string) preg_replace( self::URL_WORD, ' ', $plain ), $email ) ) {
					return self::EMAIL_PRESENT;
				}

				// Form encoding writes a space as `+`, but a `+` can also belong to an address. After n decoding
				// passes that is still open only for a URL nested n deep, so in the query after its own `?`.
				$form = (string) preg_replace_callback(
					'/(?:\?[^\s"<>?]*+){' . $pass . '}\K\?[^\s"<>]*+/',
					static function ( array $query ): string {
						return str_replace( '+', ' ', $query[0] );
					},
					$form
				);
				if ( $this->address_match( self::LOOSE_BEFORE, $form, $email ) ) {
					$best = self::EMAIL_GLUED;
				}

				$decoded = rawurldecode( $plain );
				if ( $decoded === $plain ) {
					break;
				}
				$plain = $decoded;
				$form  = rawurldecode( $form );
			}

			if ( false === strpos( $text, '\\' ) ) {
				break;
			}

			$text = preg_replace_callback(
				'/\\\\(?:u[dD][89abAB][0-9a-fA-F]{2}\\\\u[dD][c-fC-F][0-9a-fA-F]{2}|u[0-9a-fA-F]{4}|.)/s',
				static function ( array $escape ): string {
					$character = json_decode( '"' . $escape[0] . '"' );
					return is_string( $character ) ? $character : ' ';
				},
				$text
			);
			if ( null === $text ) {
				return self::EMAIL_PRESENT;
			}
		}

		return $this->stripped_url_holds_email( $text, $email ) ? self::EMAIL_GLUED : $best;
	}

	/**
	 * Whether a URL holds the address in any way and can have lost octets.
	 *
	 * `sanitize_text_field()` deletes `%20`, `%3C` and every other octet before an event is queued, so
	 * `?text=Hi%20b@x.com` is stored as `?text=Hib@x.com` and `?text=b@x.com.%20Thanks` as `?text=b@x.com.Thanks`.
	 * By their text those are other addresses. A URL that still has an octet was not stripped and is taken as
	 * written.
	 *
	 * @param string $text  Text without JSON escapes.
	 * @param string $email Email address, trimmed and not empty.
	 * @return bool
	 */
	private function stripped_url_holds_email( string $text, string $email ): bool {
		preg_match_all( self::URL_WORD, $text, $urls );
		foreach ( $urls[0] ?? array() as $url ) {
			if ( false !== stripos( $url, $email ) && 1 !== preg_match( '/%[0-9a-f]{2}/i', $url ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Match an email address that does not continue after its domain, with a condition on the text before it.
	 *
	 * In the condition `%1$s` stands for the letters and digits of an address: Latin, Greek and Cyrillic, with
	 * combining accents. Other scripts do not continue an address, because Chinese or Japanese text has no spaces.
	 *
	 * @param string $before CLEAR_BEFORE or LOOSE_BEFORE.
	 * @param string $text   Text.
	 * @param string $email  Email address, trimmed and not empty.
	 * @return bool True also when PCRE could not check the text.
	 */
	private function address_match( string $before, string $text, string $email ): bool {
		if ( false === stripos( $text, $email ) ) {
			return false;
		}

		// An unresolved `\u` escape after the address can be a letter that continues it; the next JSON level tells.
		$pattern = '/' . $before . str_replace( '%', '%%', preg_quote( $email, '/' ) ) . '(?!\\\\+u[0-9a-f]{4})(?!(?:\.|-+)?[%1$s])/i';

		// Fullwidth letters and digits are left out: they are used in Chinese and Japanese text, not in addresses.
		$found = preg_match( sprintf( $pattern, '0-9a-z\x{C0}-\x{D6}\x{D8}-\x{F6}\x{F8}-\x{24F}\x{300}-\x{36F}\x{1E00}-\x{1EFF}\p{Greek}\p{Cyrillic}' ) . 'u', $text );
		if ( false === $found ) {
			// Not valid UTF-8, for example a decoded Latin-1 URL: compare bytes.
			$found = preg_match( sprintf( $pattern, '0-9a-z' ), $text );
		}

		return 0 !== $found;
	}

	/**
	 * Whether the touch events table has the schema-7 interaction / conversion-origin columns.
	 *
	 * @return bool
	 */
	private function touch_events_provenance_ready(): bool {
		return is_callable( array( 'CLICUTCL\\Database\\Installer', 'touch_events_provenance_ready' ) )
			&& \CLICUTCL\Database\Installer::touch_events_provenance_ready();
	}

	/**
	 * Export touch-event rows matched by hashed-identity visitor key.
	 *
	 * The touch events table stores a pseudonymous `visitor_id` (the same
	 * SHA-256 hashed-email format Identity_Resolver and the queue matcher
	 * use), so matching is an exact-value lookup rather than the LIKE-based
	 * best-effort match `clicutcl_events` needs against its JSON blob.
	 *
	 * @param string $email Email address.
	 * @param int    $page  Page number (this table paginates independently of
	 *                      the main events table, since a single visitor can
	 *                      accumulate far more than PAGE_SIZE browser-event rows).
	 * @return array{items:array<int,array<string,mixed>>,done:bool}
	 */
	private function export_touch_events_items( string $email, int $page = 1 ): array {
		global $wpdb;

		$table = $this->get_touch_events_table_name();
		if ( ! $this->table_exists( $table ) ) {
			return array(
				'items' => array(),
				'done'  => true,
			);
		}
		$hashed_email = hash( 'sha256', strtolower( trim( $email ) ) );
		$offset       = ( max( 1, $page ) - 1 ) * self::PAGE_SIZE;

		// The schema-7 columns are named only once the installer confirmed them, so an access
		// request never fails on a site where they could not be added.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Required for privacy export callbacks.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The optional select list is the Interaction_Classifier::COLUMNS class constant.
				'SELECT id, event_name, funnel_stage, source_channel, touch_source, touch_medium, touch_campaign, ft_source, ft_medium, ft_campaign, landing_path, integration, order_id, amount, currency, created_at' . ( $this->touch_events_provenance_ready() ? ', ' . implode( ', ', Interaction_Classifier::COLUMNS ) : '' ) . ' FROM %i WHERE visitor_id = %s ORDER BY created_at DESC LIMIT %d OFFSET %d',
				$table,
				$hashed_email,
				self::PAGE_SIZE,
				$offset
			),
			ARRAY_A
		);

		$items = array();
		foreach ( $rows as $row ) {
			$classification = Interaction_Classifier::from_row( $row );
			$items[]        = array(
				'group_id'    => 'clicutcl_touch_events',
				'group_label' => __( 'ClickTrail Touch Events', 'click-trail-handler' ),
				'item_id'     => 'clicutcl-touch-event-' . absint( $row['id'] ?? 0 ),
				'data'        => array(
					array(
						'name'  => __( 'Event', 'click-trail-handler' ),
						'value' => sanitize_text_field( (string) ( $row['event_name'] ?? '' ) ),
					),
					array(
						'name'  => __( 'Funnel Stage', 'click-trail-handler' ),
						'value' => sanitize_text_field( (string) ( $row['funnel_stage'] ?? '' ) ),
					),
					array(
						'name'  => __( 'Source Channel', 'click-trail-handler' ),
						'value' => sanitize_text_field( (string) ( $row['source_channel'] ?? '' ) ),
					),
					array(
						'name'  => __( 'Touch Source', 'click-trail-handler' ),
						'value' => sanitize_text_field( (string) ( $row['touch_source'] ?? '' ) ),
					),
					array(
						'name'  => __( 'Touch Medium', 'click-trail-handler' ),
						'value' => sanitize_text_field( (string) ( $row['touch_medium'] ?? '' ) ),
					),
					array(
						'name'  => __( 'Touch Campaign', 'click-trail-handler' ),
						'value' => sanitize_text_field( (string) ( $row['touch_campaign'] ?? '' ) ),
					),
					array(
						'name'  => __( 'First Touch Source', 'click-trail-handler' ),
						'value' => sanitize_text_field( (string) ( $row['ft_source'] ?? '' ) ),
					),
					array(
						'name'  => __( 'First Touch Medium', 'click-trail-handler' ),
						'value' => sanitize_text_field( (string) ( $row['ft_medium'] ?? '' ) ),
					),
					array(
						'name'  => __( 'First Touch Campaign', 'click-trail-handler' ),
						'value' => sanitize_text_field( (string) ( $row['ft_campaign'] ?? '' ) ),
					),
					array(
						'name'  => __( 'Landing Page Path', 'click-trail-handler' ),
						'value' => sanitize_text_field( (string) ( $row['landing_path'] ?? '' ) ),
					),
					array(
						'name'  => __( 'Integration', 'click-trail-handler' ),
						'value' => sanitize_text_field( (string) ( $row['integration'] ?? '' ) ),
					),
					array(
						'name'  => __( 'Interaction Type', 'click-trail-handler' ),
						'value' => $classification['interaction_type'],
					),
					array(
						'name'  => __( 'Interaction Type Provenance', 'click-trail-handler' ),
						'value' => $classification['interaction_provenance'],
					),
					array(
						'name'  => __( 'Conversion Origin', 'click-trail-handler' ),
						'value' => $classification['conversion_origin'],
					),
					array(
						'name'  => __( 'Conversion Origin Provenance', 'click-trail-handler' ),
						'value' => $classification['conversion_origin_provenance'],
					),
					array(
						'name'  => __( 'Order ID', 'click-trail-handler' ),
						'value' => absint( $row['order_id'] ?? 0 ),
					),
					array(
						'name'  => __( 'Amount', 'click-trail-handler' ),
						'value' => sanitize_text_field( (string) ( $row['amount'] ?? '' ) ),
					),
					array(
						'name'  => __( 'Currency', 'click-trail-handler' ),
						'value' => sanitize_text_field( (string) ( $row['currency'] ?? '' ) ),
					),
					array(
						'name'  => __( 'Date', 'click-trail-handler' ),
						'value' => sanitize_text_field( (string) ( $row['created_at'] ?? '' ) ),
					),
				),
			);
		}

		return array(
			'items' => $items,
			'done'  => count( $rows ) < self::PAGE_SIZE,
		);
	}

	/**
	 * Erase touch-event rows matched by hashed-identity visitor key.
	 *
	 * @param string $email Email address.
	 * @return array{items_removed:bool,items_retained:bool,messages:array<int,string>}
	 */
	private function erase_touch_events( string $email ): array {
		global $wpdb;

		$table = $this->get_touch_events_table_name();
		if ( ! $this->table_exists( $table ) ) {
			return $this->missing_table_result( __( 'Some ClickTrail touch event records could not be deleted.', 'click-trail-handler' ) );
		}
		$table_escaped = esc_sql( $table );
		$hashed_email  = hash( 'sha256', strtolower( trim( $email ) ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is plugin-owned.
		$delete_query = "DELETE FROM {$table_escaped} WHERE visitor_id = %s";

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Required for privacy erasure callbacks.
		$deleted = $wpdb->query(
			$wpdb->prepare( $delete_query, $hashed_email ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $delete_query built above.
		);

		if ( false === $deleted ) {
			return array(
				'items_removed'  => false,
				'items_retained' => true,
				'messages'       => array( __( 'Some ClickTrail touch event records could not be deleted.', 'click-trail-handler' ) ),
			);
		}

		return array(
			'items_removed'  => $deleted > 0,
			'items_retained' => false,
			'messages'       => array(),
		);
	}

	/**
	 * Build marker strings used to detect user-linked records.
	 *
	 * @param string $email   Email address.
	 * @param int    $user_id WordPress user ID.
	 * @return array<int,string>
	 */
	private function build_personal_markers( string $email, int $user_id ): array {
		$markers = array( strtolower( $email ) );

		if ( $user_id > 0 ) {
			$user_hash = hash( 'sha256', (string) $user_id . wp_salt( 'auth' ) );
			$markers[] = strtolower( $user_hash );
			$markers[] = strtolower( '"user_id":' . $user_id );
			$markers[] = strtolower( '"user_id":"' . $user_id . '"' );
			$markers[] = strtolower( '"user_hash":"' . $user_hash . '"' );
		}

		return array_values( array_unique( $markers ) );
	}

	/**
	 * Detect whether a value contains any user marker.
	 *
	 * @param mixed             $value   Stored value.
	 * @param array<int,string> $markers Marker strings.
	 * @param int               $least   Lowest email_presence() that counts. An erase also takes an unclear one.
	 * @return bool
	 */
	private function value_matches_markers( $value, array $markers, int $least = self::EMAIL_GLUED ): bool {
		$haystack = '';
		if ( is_array( $value ) || is_object( $value ) ) {
			$json     = wp_json_encode( $value );
			$haystack = is_string( $json ) ? $json : '';
		} else {
			$haystack = (string) $value;
		}

		if ( '' === $haystack ) {
			return false;
		}

		$haystack = strtolower( $haystack );
		foreach ( $markers as $marker ) {
			// `b@x.com` is not `bob@x.com`, and `"user_id":5` is not `"user_id":55`.
			$found = false !== strpos( $marker, '@' )
				? $this->email_presence( $haystack, $marker ) >= $least
				: 0 !== preg_match( '/' . preg_quote( $marker, '/' ) . '(?![0-9])/', $haystack );
			if ( $found ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Scrub matching entries from option data arrays.
	 *
	 * @param array             $value          Option value.
	 * @param array<int,string> $markers        Marker strings.
	 * @param bool              $changed        Whether the array changed.
	 * @param bool              $removed_record Whether any record was removed.
	 * @return array
	 */
	private function scrub_storage_data( array $value, array $markers, bool &$changed, bool &$removed_record ): array {
		$changed        = false;
		$removed_record = false;

		if ( $this->is_list_array( $value ) ) {
			$filtered = array();
			foreach ( $value as $row ) {
				if ( $this->value_matches_markers( $row, $markers ) ) {
					$changed        = true;
					$removed_record = true;
					continue;
				}
				$filtered[] = $row;
			}

			return $filtered;
		}

		if ( $this->value_matches_markers( $value, $markers ) ) {
			$changed        = true;
			$removed_record = true;
			return array();
		}

		return $value;
	}

	/**
	 * Determine whether an array is a zero-based list.
	 *
	 * @param array $value Input array.
	 * @return bool
	 */
	private function is_list_array( array $value ): bool {
		$expected = 0;
		foreach ( array_keys( $value ) as $key ) {
			if ( $key !== $expected ) {
				return false;
			}
			++$expected;
		}
		return true;
	}

	/**
	 * Convert storage values to safe export snapshots.
	 *
	 * @param mixed $value Stored value.
	 * @return string
	 */
	private function value_to_snapshot( $value ): string {
		$text = '';
		if ( is_array( $value ) || is_object( $value ) ) {
			$json = wp_json_encode( $value );
			$text = is_string( $json ) ? $json : '';
		} else {
			$text = sanitize_textarea_field( (string) $value );
		}

		if ( strlen( $text ) > 800 ) {
			$text = substr( $text, 0, 800 ) . '...';
		}

		return $text;
	}

	/**
	 * Escape wildcard characters for LIKE patterns.
	 *
	 * @param string $value Value to escape.
	 * @return string
	 */
	private function escape_like( string $value ): string {
		global $wpdb;
		return $wpdb->esc_like( $value );
	}
}
