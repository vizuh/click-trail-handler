<?php
/**
 * Privacy erase of the delivery queue removes the subject's rows and nobody else's.
 *
 * The queue payload is a JSON event that normally holds the SHA-256 of the email, and can hold the raw
 * address inside other values (a landing page URL, free text, a prefixed trail ID). A substring match for
 * `b@x.com` also hits `bob@x.com`, so rows are verified in PHP before they are deleted.
 *
 * `$wpdb` is an in-memory fake that evaluates the LIKE patterns the handler sends, case-insensitively.
 *
 * @package ClickTrail
 */

declare(strict_types=1);

namespace {
	if ( ! defined( 'CLICUTCL_DIR' ) ) {
		define( 'CLICUTCL_DIR', dirname( __DIR__, 2 ) . '/' );
	}
	if ( ! defined( 'ARRAY_A' ) ) {
		define( 'ARRAY_A', 'ARRAY_A' );
	}

	require_once dirname( __DIR__, 2 ) . '/includes/Core/Storage/class-option-cache.php';
	require_once dirname( __DIR__, 2 ) . '/includes/database/class-whatsapp-ref-store.php';
	require_once dirname( __DIR__, 2 ) . '/includes/privacy/class-woo-order-privacy.php';
	require_once dirname( __DIR__, 2 ) . '/includes/privacy/class-edd-order-privacy.php';
	require_once dirname( __DIR__, 2 ) . '/includes/privacy/class-privacy-handler.php';
	require_once dirname( __DIR__, 2 ) . '/includes/server-side/class-event.php';
	require_once dirname( __DIR__, 2 ) . '/includes/server-side/class-adapter-result.php';

	if ( ! function_exists( 'esc_sql' ) ) {
		function esc_sql( $value ) {
			return $value;
		}
	}
	if ( ! function_exists( 'email_exists' ) ) {
		function email_exists( $email ) {
			return $GLOBALS['clicktrail_test_email_users'][ strtolower( (string) $email ) ] ?? false;
		}
	}

	use CLICUTCL\Privacy\Privacy_Handler;
	use CLICUTCL\Server_Side\Adapter_Result;
	use CLICUTCL\Server_Side\Event;
	use PHPUnit\Framework\TestCase;

	/**
	 * In-memory `$wpdb` where only the queue table exists, unless a test adds one. Like the real one, it clears
	 * `last_error` at the start of every query.
	 */
	final class Fake_Queue_Wpdb {
		public string $prefix     = 'wp_';
		public string $last_error = '';
		/** @var array<int,string> Payload by row ID, ascending. */
		public array $rows         = array();
		public int $selects        = 0;
		public int $largest_page   = 0;
		/** @var string[] */
		public array $tables       = array( 'wp_clicutcl_queue' );
		/** @var array<int,string> Payload by row ID of the events table. */
		public array $events       = array();
		/** Start of the statements that fail, with the arguments filled in. */
		public string $fail_on     = '';
		public bool $fail_selects  = false;
		public bool $fail_deletes  = false;
		/** Method after which every preg call fails, as with an exhausted PCRE limit. */
		public string $break_pcre_after = '';

		public function esc_like( string $text ): string {
			return addcslashes( $text, '_%\\' );
		}

		public function prepare( string $query, ...$args ): array {
			if ( 1 === count( $args ) && is_array( $args[0] ) ) {
				$args = $args[0];
			}
			if ( false !== strpos( $query, ' FROM %i ' ) ) {
				$query = str_replace( ' FROM %i ', ' FROM ' . array_shift( $args ) . ' ', $query );
			}
			return array(
				'sql'  => $query,
				'args' => $args,
			);
		}

		private function break_pcre( string $method ): void {
			if ( $method === $this->break_pcre_after ) {
				ini_set( 'pcre.jit', '0' );
				ini_set( 'pcre.backtrack_limit', '0' );
			}
		}

		private function fails( array $q ): bool {
			$sql              = vsprintf( preg_replace( '/%(?![ds])/', '%%', $q['sql'] ), $q['args'] );
			$this->last_error = '' !== $this->fail_on && 0 === strpos( $sql, $this->fail_on ) ? 'Lost connection' : '';
			return '' !== $this->last_error;
		}

		public function get_var( $q ) {
			$failed = $this->fails( $q );
			$this->break_pcre( __FUNCTION__ );
			return ! $failed && in_array( $q['args'][0] ?? '', $this->tables, true ) ? $q['args'][0] : null;
		}

		private function like( string $value, string $pattern ): bool {
			$regex = '';
			$chars = str_split( $pattern );
			for ( $i = 0, $n = count( $chars ); $i < $n; $i++ ) {
				if ( '\\' === $chars[ $i ] && $i + 1 < $n ) {
					$regex .= preg_quote( $chars[ ++$i ], '/' );
				} elseif ( '%' === $chars[ $i ] ) {
					$regex .= '.*';
				} else {
					$regex .= '_' === $chars[ $i ] ? '.' : preg_quote( $chars[ $i ], '/' );
				}
			}
			return 1 === preg_match( '/^' . $regex . '$/is', $value );
		}

		/**
		 * @param string[] $patterns
		 * @return array<int,string>
		 */
		private function matching( array $patterns ): array {
			return array_filter(
				$this->rows,
				function ( string $payload ) use ( $patterns ): bool {
					foreach ( $patterns as $pattern ) {
						if ( $this->like( $payload, $pattern ) ) {
							return true;
						}
					}
					return false;
				}
			);
		}

		public function get_results( array $q, $output = null ): array {
			$failed = $this->fails( $q );
			if ( 0 === strpos( $q['sql'], 'SELECT id, event_data FROM wp_clicutcl_events' ) && ! $failed ) {
				$rows = array();
				foreach ( $this->events as $id => $data ) {
					$rows[] = array(
						'id'         => (string) $id,
						'event_data' => $data,
					);
				}
				return $rows;
			}
			if ( false === strpos( $q['sql'], 'FROM wp_clicutcl_queue' ) ) {
				return array();
			}
			++$this->selects;
			$this->last_error = $this->fail_selects ? 'Lost connection' : '';
			if ( $this->fail_selects ) {
				return array();
			}
			$last  = (int) $q['args'][0];
			$limit = (int) end( $q['args'] );
			$out   = array();
			foreach ( $this->matching( array_slice( $q['args'], 1, -1 ) ) as $id => $payload ) {
				if ( $id > $last && count( $out ) < $limit ) {
					$out[] = array(
						'id'      => (string) $id,
						'payload' => $payload,
					);
				}
			}
			$this->largest_page = max( $this->largest_page, count( $out ) );
			$this->break_pcre( __FUNCTION__ );
			return $out;
		}

		public function query( array $q ) {
			if ( $this->fails( $q ) ) {
				return false;
			}
			if ( 0 === strpos( $q['sql'], 'DELETE FROM wp_clicutcl_events' ) ) {
				$left         = array_diff_key( $this->events, array_flip( $q['args'] ) );
				$deleted      = count( $this->events ) - count( $left );
				$this->events = $left;
				return $deleted;
			}
			if ( 0 !== strpos( $q['sql'], 'DELETE FROM wp_clicutcl_queue' ) ) {
				return 0;
			}
			if ( $this->fail_deletes ) {
				return false;
			}
			$hits       = $this->matching( $q['args'] );
			$this->rows = array_diff_key( $this->rows, $hits );
			return count( $hits );
		}

		public function delete( string $table, array $where, $format = null ) {
			if ( $this->fail_deletes ) {
				return false;
			}
			$found = 'wp_clicutcl_queue' === $table && isset( $this->rows[ $where['id'] ] );
			unset( $this->rows[ $where['id'] ] );
			return $found ? 1 : 0;
		}
	}

	/**
	 * Class PrivacyQueueEraseTest
	 *
	 * @runTestsInSeparateProcesses
	 * @preserveGlobalState disabled
	 */
	final class PrivacyQueueEraseTest extends TestCase {
		private Fake_Queue_Wpdb $db;

		protected function setUp(): void {
			// Declared here, not at file level, so it only exists in this test's own process.
			if ( ! function_exists( 'update_option' ) ) {
				function update_option( $option, $value, $autoload = null ) {
					$GLOBALS['clicktrail_test_options'][ $option ] = $value;
					return true;
				}
			}
			if ( ! function_exists( 'sanitize_textarea_field' ) ) {
				function sanitize_textarea_field( $value ) {
					return trim( (string) $value );
				}
			}
			if ( ! function_exists( 'CLICUTCL\Privacy\set_transient' ) ) {
				eval( 'namespace CLICUTCL\Privacy; function set_transient( $key, $value, $ttl = 0 ) { $GLOBALS["clicktrail_test_ttl"][ $key ] = $ttl; return \set_transient( $key, $value, $ttl ); }' );
			}

			$this->db                               = new Fake_Queue_Wpdb();
			$GLOBALS['wpdb']                        = $this->db;
			$GLOBALS['clicktrail_test_email_users'] = array();
			$GLOBALS['clicktrail_test_transients']  = array();
			$GLOBALS['clicktrail_test_options']     = array();
		}

		private function queue_raw( string $payload ): int {
			$id                    = count( $this->db->rows ) + 1;
			$this->db->rows[ $id ] = $payload;
			return $id;
		}

		private function queue( array $payload ): int {
			return $this->queue_raw( (string) json_encode( $payload ) ); // wp_json_encode() passes no flags either.
		}

		private function erase( string $email ): array {
			return ( new Privacy_Handler() )->erase_user_data( $email );
		}

		private function assert_erased( bool $expected, string $payload, string $email ): void {
			$this->db->rows = array( 1 => $payload );
			$result         = $this->erase( $email );
			$this->assertSame( $expected ? array() : array( 1 => $payload ), $this->db->rows, "erase of {$email} against {$payload}" );
			$this->assertSame( $expected, $result['items_removed'] );
			$this->assertFalse( $result['items_retained'] );
			$this->assertTrue( $result['done'] );
		}

		public function test_an_address_that_ends_with_the_requested_one_is_kept(): void {
			$this->queue( array( 'lead_context' => array( 'contact' => 'b@x.com' ) ) );
			$theirs = $this->queue( array( 'lead_context' => array( 'contact' => 'bob@x.com' ) ) );

			$result = $this->erase( 'b@x.com' );
			$this->assertTrue( $result['items_removed'] );
			$this->assertSame( array( $theirs ), array_keys( $this->db->rows ) );
		}

		public function test_addresses_of_other_people_are_kept(): void {
			foreach ( array( 'bob@x.com', 'BOB@X.COM', 'b@x.com.au', 'b@x.community', 'b@x.com-shop.net', 'b@x.com--shop.net', 'a.b@x.com', 'a-b@x.com', 'a_b@x.com', 'a+b@x.com', "o'b@x.com", '7b@x.com', 'éb@x.com', 'b@xx.com', 'b@xacom' ) as $other ) {
				$this->assert_erased( false, (string) json_encode( array( 'meta' => array( 'note' => $other ) ) ), 'b@x.com' );
				$this->assert_erased( false, (string) json_encode( array( 'url' => 'https://s.test/?u=' . rawurlencode( $other ) ) ), 'b@x.com' );
			}
			// `_` and `%` in an address are literal characters, not LIKE wildcards.
			$this->assert_erased( false, '{"v":"jxdoe@x.com"}', 'j_doe@x.com' );
			$this->assert_erased( false, '{"v":"jane.doe@x.com"}', 'j%doe@x.com' );
		}

		public function test_the_raw_address_is_found_wherever_the_payload_holds_it(): void {
			$values = array(
				'b@x.com',
				'B@X.Com',
				' b@x.com ',
				'Bob <b@x.com>',
				'mailto:b@x.com',
				'Write to b@x.com.',
				'a@x.com,b@x.com;c@x.com',
				"'b@x.com'",
				"line\nb@x.com\tend",
				'“b@x.com”',
				'mail -b@x.com',
				'_b@x.com_',
				'mail...b@x.com',
				'bob@x.com and b@x.com',
				'https://s.test/?contact=b@x.com&x=1',
				'https://s.test/?q=mail+b@x.com',
				'https://s.test/u/b@x.com/edit',
				'https://s.test/?contact=b%40x.com',
				'https://s.test/?next=%2Fu%3Fc%3Db%40x.com%26d',
				'https://s.test/?name=%E9&contact=b%40x.com', // Latin-1 octet: not UTF-8 once decoded.
				'{"email":"b@x.com"}',                        // JSON kept as a string.
				'{"note":"line\nb@x.com"}',
			);
			foreach ( $values as $value ) {
				$this->assert_erased( true, (string) json_encode( array( 'attribution' => array( 'deep' => array( array( 'v' => $value ) ) ) ) ), 'b@x.com' );
				$this->assert_erased( true, (string) json_encode( array( 'v' => $value ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ), 'B@x.com' );
			}
			$this->assert_erased( true, '{"meta":{"b@x.com":1}}', 'b@x.com' );
		}

		public function test_addresses_with_characters_json_or_a_url_encodes_are_found(): void {
			foreach ( array( 'dept/b@x.com', 'b+shop@x.com', "o'neil@x.com", 'j_doe@x.com', 'j%doe@x.com', 'a&b=c@x.com', 'b@my-shop.co.uk' ) as $email ) {
				$this->assert_erased( true, (string) json_encode( array( 'v' => $email ) ), $email );
				$this->assert_erased( true, (string) json_encode( array( 'v' => strtoupper( $email ) ), JSON_HEX_APOS | JSON_HEX_AMP ), $email );
				$this->assert_erased( true, (string) json_encode( array( 'v' => 'https://s.test/?u=' . rawurlencode( $email ) ) ), $email );
				$this->assert_erased( true, (string) json_encode( array( 'v' => json_encode( array( 'email' => $email ) ) ) ), $email );
			}
		}

		public function test_the_hashed_email_is_found_in_every_place_an_event_keeps_it(): void {
			$mine   = $this->queue( ( new Event( $this->event( array( 'hashed_email' => hash( 'sha256', 'b@x.com' ) ) ) ) )->to_array() );
			$theirs = $this->queue( ( new Event( $this->event( array( 'hashed_email' => hash( 'sha256', 'bob@x.com' ) ) ) ) )->to_array() );
			$upper  = $this->queue( array( 'user_data' => array( 'em' => strtoupper( hash( 'sha256', 'b@x.com' ) ) ) ) );

			$this->assertTrue( $this->erase( 'B@X.com' )['items_removed'] );
			$this->assertSame( array( $theirs ), array_keys( $this->db->rows ), "rows {$mine} and {$upper} are the subject's" );
			$this->assertSame( 0, $this->db->largest_page, 'a hash match needs no payload in PHP' );
		}

		public function test_an_address_behind_a_marketing_trail_prefix_is_found(): void {
			// Event::prefixed_value() stores a supplied lead ID as `lead_<value>`; that is the only copy.
			$payload = ( new Event( $this->event( array() ) + array( 'marketing_trail' => array( 'lead_id' => 'b@x.com' ) ) ) )->to_array();
			$this->assertSame( 'lead_b@x.com', $payload['marketing_trail']['lead_id'] );
			$this->assert_erased( true, (string) json_encode( $payload ), 'b@x.com' );
		}

		public function test_payloads_that_are_not_valid_json_are_matched_as_text(): void {
			$this->assert_erased( true, 'b@x.com', 'b@x.com' );
			$this->assert_erased( true, '{"identity":{"email":"b@x.com"', 'b@x.com' );
			$this->assert_erased( true, '{"url":"https:\/\/s.test\/b@x.com","cut":"\u00', 'b@x.com' );
			$this->assert_erased( true, '{"email":"dept\/b@x.com","cut":"\\', 'dept/b@x.com' );
			$this->assert_erased( true, "\xff\xfe b@x.com \xc3", 'b@x.com' );
			$this->assert_erased( false, '{"identity":{"email":"bob@x.com"', 'b@x.com' );
			$this->assert_erased( false, '', 'b@x.com' );
		}

		public function test_a_long_run_of_lookalikes_is_walked_once_in_bounded_pages(): void {
			for ( $i = 0; $i < 120; $i++ ) {
				$this->queue( array( 'v' => 'bob@x.com' ) );
			}
			for ( $i = 0; $i < 130; $i++ ) {
				$this->queue( array( 'v' => 'b@x.com' ) );
			}

			$result = $this->erase( 'b@x.com' );
			$this->assertTrue( $result['done'] );
			$this->assertSame( range( 1, 120 ), array_keys( $this->db->rows ) );
			$this->assertSame( 50, $this->db->largest_page );
			$this->assertSame( 6, $this->db->selects );
		}

		public function test_a_database_failure_is_reported_as_retained(): void {
			$this->queue( array( 'v' => 'b@x.com' ) );
			foreach ( array( 'fail_selects', 'fail_deletes' ) as $failure ) {
				$this->db->$failure = true;
				$result             = $this->erase( 'b@x.com' );
				$this->db->$failure = false;
				$this->assertTrue( $result['items_retained'], $failure );
				$this->assertFalse( $result['items_removed'], $failure );
				$this->assertContains( 'Some ClickTrail queued delivery records could not be deleted.', $result['messages'], $failure );
			}
		}

		public function test_a_table_check_or_read_that_fails_is_reported_as_retained(): void {
			$events  = 'Some ClickTrail event records could not be deleted.';
			$queries = array(
				'SHOW TABLES LIKE wp_clicutcl_events'           => $events,
				'SELECT id, event_data FROM wp_clicutcl_events' => $events,
				'SHOW TABLES LIKE wp_clicutcl_queue'            => 'Some ClickTrail queued delivery records could not be deleted.',
				'SHOW TABLES LIKE wp_clicutcl_touch_events'     => 'Some ClickTrail touch event records could not be deleted.',
				'SHOW TABLES LIKE wp_clicutcl_whatsapp_refs'    => 'Some ClickTrail WhatsApp reference records could not be deleted.',
			);
			$tables  = array( 'wp_clicutcl_events', 'wp_clicutcl_queue', 'wp_clicutcl_touch_events', 'wp_clicutcl_whatsapp_refs' );
			foreach ( $queries as $query => $message ) {
				$this->db->tables  = $tables;
				$this->db->events  = array( 1 => '{"email":"b@x.com","visitor_id":"v1"}' );
				$this->db->fail_on = $query;
				$result            = $this->erase( 'b@x.com' );
				$this->assertTrue( $result['items_retained'], $query );
				$this->assertSame( array( $message ), $result['messages'], $query );
				$this->assertTrue( $result['done'], "{$query}: asking for the next page would not end while the database is broken" );
			}
		}

		public function test_the_events_stay_when_their_whatsapp_references_could_not_be_deleted(): void {
			$this->db->tables = array( 'wp_clicutcl_events', 'wp_clicutcl_queue', 'wp_clicutcl_touch_events', 'wp_clicutcl_whatsapp_refs' );
			$events           = array_fill( 1, 50, '{"email":"b@x.com","visitor_id":"v1"}' ); // A full page, which normally asks for the next one.
			foreach ( array( 'SHOW TABLES LIKE wp_clicutcl_whatsapp_refs', 'DELETE FROM wp_clicutcl_whatsapp_refs' ) as $query ) {
				$this->db->events  = $events;
				$this->db->fail_on = $query;
				$result            = $this->erase( 'b@x.com' );
				$this->assertSame( $events, $this->db->events, "{$query}: only the events hold the visitor ID that finds the references" );
				$this->assertSame( array( false, true, true ), array( $result['items_removed'], $result['items_retained'], $result['done'] ), $query );

				$this->db->fail_on = '';
				$result            = $this->erase( 'b@x.com' );
				$this->assertSame( array(), $this->db->events, "{$query}: a repeated request" );
				$this->assertSame( array( true, false ), array( $result['items_removed'], $result['items_retained'] ), $query );
			}
		}

		public function test_a_missing_table_or_an_older_error_is_not_reported_as_retained(): void {
			$this->db->last_error = 'An error of another plugin';
			$this->db->tables     = array();
			$expected             = array(
				'items_removed'  => false,
				'items_retained' => false,
				'messages'       => array(),
				'done'           => true,
			);
			$this->assertSame( $expected, $this->erase( 'b@x.com' ) );

			$this->db->tables = array( 'wp_clicutcl_events' );
			$this->db->events = array( 1 => '{"email":"b@x.com","visitor_id":"v1"}' );
			$this->assertFalse( $this->erase( 'b@x.com' )['items_retained'], 'the WhatsApp table is checked only for a known visitor' );

			$this->db->last_error = 'An error of another plugin';
			$this->db->tables     = array( 'wp_clicutcl_events', 'wp_clicutcl_queue', 'wp_clicutcl_touch_events', 'wp_clicutcl_whatsapp_refs' );
			$this->db->events     = array( 1 => '{"email":"b@x.com","visitor_id":"v1"}' );
			$result               = $this->erase( 'b@x.com' );
			$this->assertSame( array( true, false, array() ), array( $result['items_removed'], $result['items_retained'], $result['messages'] ) );
			$this->assertSame( array(), $this->db->events );
		}

		public function test_an_address_that_was_url_encoded_more_than_once_is_found(): void {
			foreach ( array( '?q=mail%2520b@x.com', '?next=%252Fu%253Fc%253Db@x.com', '?c=b%2540x.com', '?c=b%252540x.com', '?next=%2Fs%3Fq%3Dmail%2Bb@x.com' ) as $query ) {
				$this->assert_erased( true, (string) json_encode( array( 'page' => array( 'referrer' => 'https://s.test/' . $query ) ) ), 'b@x.com' );
			}
			// Encoded octets are still there, so the text is as it was sent: these are other people.
			foreach ( array( '?c=bob%2540x.com', '?c=foo%2Bb@x.com', '?q=x%20bob@x.com' ) as $query ) {
				$this->assert_erased( false, (string) json_encode( array( 'page' => array( 'referrer' => 'https://s.test/' . $query ) ) ), 'b@x.com' );
			}
		}

		public function test_a_url_that_is_not_utf8_once_decoded_is_compared_too(): void {
			$this->assert_erased( true, '{"v":"https:\/\/s.test\/?name=%E9&c=b%40x.com"}', 'b@x.com' );
			$this->assert_erased( false, '{"v":"https:\/\/s.test\/?name=%E9&c=bob%40x.com"}', 'b@x.com' );
		}

		public function test_text_in_a_script_that_addresses_do_not_use_does_not_hide_the_address(): void {
			foreach ( array( 'メールはb@x.comです', '邮箱b@x.com', 'b@x.com收到', 'ที่b@x.com', 'אימיילb@x.com', '메일b@x.com으로', '１b@x.com' ) as $value ) {
				$this->assert_erased( true, (string) json_encode( array( 'v' => $value ) ), 'b@x.com' );
				$this->assert_erased( true, (string) json_encode( array( 'v' => $value ), JSON_UNESCAPED_UNICODE ), 'b@x.com' );
			}
			foreach ( array( 'éb@x.com', "e\u{301}b@x.com", 'жb@x.com', 'λb@x.com', 'b@x.comé', '邮箱bob@x.com', 'bob@x.com收到' ) as $other ) {
				$this->assert_erased( false, (string) json_encode( array( 'v' => $other ) ), 'b@x.com' );
			}
		}

		/**
		 * `sanitize_text_field()` removes `%20`, `%3C` and similar, so the words around an address stick to it.
		 */
		public function test_an_address_glued_by_octet_stripping_is_erased_unless_the_row_is_somebody_elses(): void {
			$GLOBALS['clicktrail_test_strip_octets'] = true;
			foreach ( array( '?text=Hi%20b@x.com', '?from=Bob%20%3Cb@x.com%3E', '?text=b@x.com%20please', '?a=1&text=Dr.%20b@x.com', '?text=b@x.com.%20Thanks', '?t=b@x.com%20-%20Bob', 'search/Hi%20b@x.com', 'contact%3Ab@x.com', 'b@x.com%20please/x' ) as $query ) {
				$landing = sanitize_text_field( 'https://s.test/' . $query );
				$this->assertStringNotContainsString( '%', $landing );
				$event   = $this->event( array() ) + array( 'attribution' => array( 'lt_landing_page' => $landing ) );
				$this->assert_erased( true, (string) json_encode( ( new Event( $event ) )->to_array() ), 'b@x.com' );

				$event['identity'] = array( 'hashed_phone' => hash( 'sha256', '+15550001' ) );
				$this->assert_erased( true, (string) json_encode( ( new Event( $event ) )->to_array() ), 'b@x.com' );

				$event['identity'] = array( 'hashed_email' => hash( 'sha256', 'bob@x.com' ) );
				$this->assert_erased( false, (string) json_encode( ( new Event( $event ) )->to_array() ), 'b@x.com' );
			}
			// A whole address is the subject's data whoever the row belongs to.
			$event['attribution'] = array( 'lt_landing_page' => 'https://s.test/?ref=b@x.com' );
			$this->assert_erased( true, (string) json_encode( ( new Event( $event ) )->to_array() ), 'b@x.com' );
		}

		public function test_an_unclear_address_in_a_url_is_erased_unless_the_row_is_somebody_elses(): void {
			$urls = array(
				'https://s.test/?u=bob+b@x.com'       => 'bob+b@x.com',
				'https://s.test/?u=bob+b%40x.com'     => 'bob+b@x.com',
				'https://s.test/?u=lead_b@x.com'      => 'lead_b@x.com',
				'https://s.test/u/lead_b@x.com'       => 'lead_b@x.com',
				'https://s.test/?u=_b@x.com'          => '_b@x.com',
				'https://s.test/?u=b@x.com.au'        => 'b@x.com.au',
				'https://s.test/u/b@x.com.au/profile' => 'b@x.com.au',
				'/u/bob@x.com'                        => 'bob@x.com',
				'?u=bob@x.com'                        => 'bob@x.com',
				'https://s.test/?u=_b%40x.com'        => '_b@x.com',
				'https://s.test/?u=lead_b%40x.com'    => 'lead_b@x.com',
			);
			foreach ( $urls as $url => $owner ) {
				$this->assert_erased( true, (string) json_encode( array( 'v' => $url ) ), 'b@x.com' );
				$this->assert_erased( false, (string) json_encode( array( 'v' => $url, 'identity' => array( 'hashed_email' => hash( 'sha256', $owner ) ) ) ), 'b@x.com' );
			}
			// Only the URL is unclear, not the text next to it.
			$this->assert_erased( false, '{"v":"See https:\/\/s.test\/\nbob@x.com"}', 'b@x.com' );
			$this->assert_erased( true, (string) json_encode( array( 'v' => 'https://s.test/ lead_b@x.com', 'identity' => array( 'hashed_email' => hash( 'sha256', 'bob@x.com' ) ) ) ), 'b@x.com' );
		}

		public function test_addresses_that_stay_although_they_contain_the_requested_one(): void {
			foreach ( array( 'b@x.com-17000', 'form_b@x.com', 'visitor-b@x.com', 'b@x.com.json', 'b@x.com1', 'Hib@x.com' ) as $value ) {
				$this->assert_erased( false, (string) json_encode( array( 'v' => $value ) ), 'b@x.com' );
			}
		}

		public function test_three_levels_of_json_in_strings_are_read(): void {
			$value = "line\nb@x.com";
			for ( $level = 0; $level <= 2; $level++ ) {
				$value = (string) json_encode( $value );
				$this->assert_erased( true, $value, 'b@x.com' );
			}
			$this->assertSame( 'b@x.com', substr( json_decode( json_decode( json_decode( $value ) ) ), 5 ) );
		}

		public function test_every_trail_prefix_is_skipped_and_nothing_longer(): void {
			foreach ( array( 'evt_', 'trl_', 'anon_', 'lead_' ) as $prefix ) {
				$this->assert_erased( true, (string) json_encode( array( 'v' => $prefix . 'b@x.com' ) ), 'b@x.com' );
				$this->assert_erased( true, (string) json_encode( array( 'v' => '邮' . $prefix . 'b@x.com' ) ), 'b@x.com' );
				$this->assert_erased( false, (string) json_encode( array( 'v' => 'x' . $prefix . 'b@x.com' ) ), 'b@x.com' );
				$this->assert_erased( false, (string) json_encode( array( 'v' => $prefix . 'bob@x.com' ) ), 'b@x.com' );
			}
		}

		public function test_a_row_that_cannot_be_checked_is_erased(): void {
			foreach ( array( '{"v":"to b@x.com"}', '{"v":"b\u0040x.com"}', '{"v":"?c=b%40x.com"}' ) as $payload ) {
				$this->db->rows             = array( 1 => $payload );
				$this->db->break_pcre_after = 'get_results';
				$result                     = $this->erase( 'b@x.com' );
				$this->restore_pcre();
				$this->assertSame( array(), $this->db->rows, $payload );
				$this->assertTrue( $result['items_removed'] );
			}
		}

		private function restore_pcre(): void {
			ini_restore( 'pcre.backtrack_limit' );
			ini_restore( 'pcre.jit' );
		}

		// ----- Debug storage: the same substring match, in PHP -----

		public function test_debug_records_of_a_lookalike_address_are_neither_exported_nor_erased(): void {
			$mine   = array( 'event_id' => 'b@x.com' );
			$theirs = array( 'event_id' => 'bob@x.com' );
			$GLOBALS['clicktrail_test_options']['clicutcl_dispatch_log'] = array( $theirs );
			$this->assertSame( array(), ( new Privacy_Handler() )->export_user_data( 'b@x.com' )['data'] );

			$GLOBALS['clicktrail_test_options']['clicutcl_dispatch_log'] = array( $mine, $theirs );
			$this->erase( 'b@x.com' );
			$this->assertSame( array( $theirs ), $GLOBALS['clicktrail_test_options']['clicutcl_dispatch_log'] );
		}

		public function test_debug_records_of_user_55_do_not_belong_to_user_5(): void {
			$GLOBALS['clicktrail_test_email_users']['five@x.com'] = 5;
			$rows = array( array( 'user_id' => 5 ), array( 'user_id' => 55 ), array( 'user_id' => '5' ) );
			$GLOBALS['clicktrail_test_options']['clicutcl_attempts'] = $rows;
			$this->erase( 'five@x.com' );
			$this->assertSame( array( $rows[1] ), $GLOBALS['clicktrail_test_options']['clicutcl_attempts'] ?? 'all records erased' );
		}

		/**
		 * The debug snapshots of an export, decoded, by item ID.
		 */
		private function exported( string $email ): array {
			$out = array();
			foreach ( ( new Privacy_Handler() )->export_user_data( $email )['data'] as $item ) {
				if ( 'clicutcl_debug_storage' === $item['group_id'] ) {
					$out[ $item['item_id'] ] = json_decode( $item['data'][2]['value'], true ) ?? $item['data'][2]['value'];
				}
			}
			return $out;
		}

		public function test_an_export_lists_only_the_subjects_records_of_a_debug_buffer(): void {
			$mine   = array( 'event_id' => 'b@x.com', 'status' => 'sent' );
			$theirs = array( 'event_id' => 'bob@x.com', 'status' => 'sent' );
			$GLOBALS['clicktrail_test_transients'] = array( 'clicutcl_dispatch_buffer' => array( $theirs, $mine, array( 'event_id' => 'evt_9' ) ) );
			$GLOBALS['clicktrail_test_options']    = array( 'clicutcl_dispatch_log' => array( $mine, $theirs ) );
			$this->assertSame(
				array(
					'transient-clicutcl_dispatch_buffer' => array( $mine ),
					'option-clicutcl_dispatch_log'       => array( $mine ),
				),
				$this->exported( 'b@x.com' )
			);
		}

		public function test_an_erase_keeps_other_peoples_records_of_a_transient_buffer(): void {
			$mine   = array( 'event_id' => 'b@x.com' );
			$theirs = array( 'event_id' => 'bob@x.com' );
			$GLOBALS['clicktrail_test_transients'] = array(
				'clicutcl_dispatch_buffer'  => array( $theirs, $mine ),
				'clicutcl_v2_events_buffer' => array( $mine ),
			);
			$GLOBALS['clicktrail_test_options']    = array( '_transient_timeout_clicutcl_dispatch_buffer' => time() + 7200 );

			$result = $this->erase( 'b@x.com' );
			$this->assertTrue( $result['items_removed'] );
			$this->assertFalse( $result['items_retained'] );
			$this->assertSame( array( 'clicutcl_dispatch_buffer' => array( $theirs ) ), $GLOBALS['clicktrail_test_transients'] );
			$this->assertEqualsWithDelta( 7200, $GLOBALS['clicktrail_test_ttl']['clicutcl_dispatch_buffer'], 5, 'the buffer keeps its expiry' );

			$GLOBALS['clicktrail_test_options']    = array();
			$GLOBALS['clicktrail_test_transients'] = array( 'clicutcl_dispatch_buffer' => array( $theirs, $mine ) );
			$this->erase( 'b@x.com' );
			$this->assertSame( HOUR_IN_SECONDS, $GLOBALS['clicktrail_test_ttl']['clicutcl_dispatch_buffer'], 'an unknown expiry becomes a short one' );
		}

		public function test_unclear_matches_are_erased_but_never_exported(): void {
			foreach ( array( 'lead_b@x.com', 'a/b@x.com', 'q=b@x.com', '-b@x.com', '邮箱b@x.com', 'b@x.com收到', '?q=mail+b@x.com' ) as $event_id ) {
				$GLOBALS['clicktrail_test_options'] = array( 'clicutcl_dispatch_log' => array( array( 'event_id' => $event_id ) ) );
				$this->assertSame( array(), $this->exported( 'b@x.com' ), $event_id );
				$this->erase( 'b@x.com' );
				$this->assertSame( array(), $GLOBALS['clicktrail_test_options'], $event_id );
			}
		}

		public function test_an_unclear_address_in_a_url_of_a_debug_record_is_erased_but_not_exported(): void {
			foreach ( array( 'https://s.test/?u=bob@x.com', 'https://s.test/?text=Hib@x.com', 'https://s.test/?u=lead_b@x.com' ) as $url ) {
				$GLOBALS['clicktrail_test_options'] = array( 'clicutcl_dispatch_log' => array( array( 'message' => $url ) ) );
				$this->assertSame( array(), $this->exported( 'b@x.com' ), $url );
				$this->erase( 'b@x.com' );
				$this->assertSame( array(), $GLOBALS['clicktrail_test_options'], $url );
			}
		}

		private const NOTE = 'Left out: this text can come from another server and can name other people.';

		/**
		 * `Adapter_Result` keeps the error body of a collector as text in `message`.
		 */
		public function test_the_text_of_a_remote_server_is_never_exported(): void {
			$GLOBALS['clicktrail_test_email_users']['b@x.com'] = 5;
			$bodies = array(
				'{"errors":[{"message":"b@x.com is not valid"},{"name":"Bob Smith","phone":"+15550001","ip":"203.0.113.4"}]}',
				'{"errors":[{"message":"b@x.com is not valid"},{"user_id":99}]}',
				'{"errors":[{"m":"b@x.com"},{"m":"bob@x.com"},{"m":"bob&#64;x.com"}]}',
				'{"errors":[{"m":"b@x.com"},{"hashed_email":"' . hash( 'sha256', 'bob@x.com' ) . '"}]}',
				'{"error":{"email":"b@x.com","why":"bad"}}',
				'{"error":"bad b@x.com"}',
			);
			foreach ( $bodies as $body ) {
				$message  = Adapter_Result::from_http( 200, $body )->message;
				$dispatch = array( 'event_id' => 'evt_1', 'status' => 'error', 'http_status' => 200, 'message' => $message );
				$error    = array( 'code' => 'adapter_error', 'message' => $message, 'time' => 1 );
				$this->assertStringContainsString( 'b@x.com', $message );

				$GLOBALS['clicktrail_test_options']    = array( 'clicutcl_dispatch_log' => array( $dispatch, array( 'message' => 'about bob@x.com' ) ) );
				$GLOBALS['clicktrail_test_transients'] = array( 'clicutcl_last_error' => $error );
				$this->assertSame(
					array(
						'transient-clicutcl_last_error' => array_merge( $error, array( 'message' => self::NOTE ) ),
						'option-clicutcl_dispatch_log'  => array( array_merge( $dispatch, array( 'message' => self::NOTE ) ) ),
					),
					$this->exported( 'b@x.com' ),
					$body
				);
			}
		}

		public function test_a_record_that_names_somebody_else_is_not_exported(): void {
			$GLOBALS['clicktrail_test_email_users']['b@x.com'] = 5;
			$own_hash = hash( 'sha256', 'b@x.com' );
			$foreign  = array(
				array( 'source' => 'b@x.com and bob@x.com' ),
				array( 'source' => 'b@x.com https://s.test/?u=bob%40x.com' ),
				array( 'message' => 'b@x.com', 'event_id' => 'bob@x.com' ),
				array( 'message' => 'b@x.com', 'user_id' => 55 ),
				array( 'message' => 'b@x.com', 'user_id' => '55' ),
				array( 'message' => 'b@x.com', 'identity' => array( 'hashed_email' => hash( 'sha256', 'bob@x.com' ) ) ),
				array( 'message' => 'b@x.com', 'user_hash' => hash( 'sha256', '55' . wp_salt( 'auth' ) ) ),
				'a text about b@x.com',
			);
			$own      = array(
				array( 'source' => 'to B@x.com, b@x.com' ),
				array( 'user_id' => 5, 'identity' => array( 'hashed_email' => $own_hash ) ),
				array( 'user_id' => '5' ),
				array( 'source' => 'b@x.com', 'user_id' => 0 ),
				array( 'user_hash' => hash( 'sha256', '5' . wp_salt( 'auth' ) ) ),
			);
			foreach ( $foreign as $record ) {
				$GLOBALS['clicktrail_test_options'] = array( 'clicutcl_dispatch_log' => array( $record ) );
				$this->assertSame( array(), $this->exported( 'b@x.com' ), (string) json_encode( $record ) );
			}
			foreach ( $own as $record ) {
				$GLOBALS['clicktrail_test_options'] = array( 'clicutcl_dispatch_log' => array( $record ) );
				$this->assertSame( array( 'option-clicutcl_dispatch_log' => array( $record ) ), $this->exported( 'b@x.com' ), (string) json_encode( $record ) );
			}
		}

		public function test_a_value_that_is_neither_a_list_nor_one_flat_record_is_not_exported(): void {
			$flat = array( 'code' => 'http_error', 'message' => 'Rejected b@x.com', 'time' => 1 );
			$GLOBALS['clicktrail_test_transients'] = array( 'clicutcl_last_error' => $flat );
			$GLOBALS['clicktrail_test_options']    = array( 'clicutcl_last_error' => 'Rejected b@x.com' );
			$this->assertSame( array( 'transient-clicutcl_last_error' => array_merge( $flat, array( 'message' => self::NOTE ) ) ), $this->exported( 'b@x.com' ) );

			// Text, records under names, or an object: nobody can tell where one person's data ends.
			$map = array( 'one' => array( 'event_id' => 'b@x.com' ), 'two' => array( 'name' => 'Bob', 'city' => 'Rome' ) );
			foreach ( array( '[{"m":"b@x.com sent"},{"name":"Bob Smith"}]', $map, (object) $map ) as $value ) {
				$GLOBALS['clicktrail_test_transients'] = array( 'clicutcl_dispatch_buffer' => $value );
				$GLOBALS['clicktrail_test_options']    = array( 'clicutcl_attempts' => $value );
				$this->assertSame( array(), $this->exported( 'b@x.com' ) );
				$this->assertTrue( $this->erase( 'b@x.com' )['items_removed'] );
				$this->assertSame( array(), $GLOBALS['clicktrail_test_transients'] );
				$this->assertSame( array(), $GLOBALS['clicktrail_test_options'] );
			}
		}

		public function test_debug_records_that_cannot_be_checked_are_erased_and_not_exported(): void {
			$GLOBALS['clicktrail_test_options'] = array( 'clicutcl_dispatch_log' => array( array( 'event_id' => 'b@x.com' ) ) );
			// After the first query, because is_email() needs PCRE too.
			$this->db->break_pcre_after = 'get_var';
			$exported                   = $this->exported( 'b@x.com' );
			$this->restore_pcre();
			$this->assertSame( array(), $exported );
			$this->erase( 'b@x.com' );
			$this->restore_pcre();
			$this->assertSame( array(), $GLOBALS['clicktrail_test_options'] );
		}

		private function event( array $identity ): array {
			return array(
				'event_name' => 'lead',
				'event_id'   => 'evt_1',
				'timestamp'  => 1700000000,
				'source'     => 'server',
				'identity'   => $identity,
			);
		}
	}
}
