<?php
/**
 * Review_Request: who sees it, when, and that every outcome is permanent.
 *
 * @package ClickTrail
 */

require_once dirname( __DIR__, 2 ) . '/includes/database/class-installer.php';
require_once dirname( __DIR__, 2 ) . '/includes/admin/class-conversions-query.php';
require_once dirname( __DIR__, 2 ) . '/includes/admin/class-review-request.php';

use CLICUTCL\Admin\Review_Request;
use PHPUnit\Framework\TestCase;

if ( ! function_exists( 'update_option' ) ) {
	function update_option( $option, $value, $autoload = null ) {
		$GLOBALS['clicktrail_test_options'][ $option ] = $value;
		return true;
	}
}

/**
 * $wpdb double that counts eligibility queries and answers with a fixed id.
 */
final class ReviewRequestWpdbDouble {
	/** @var string */
	public $prefix = 'wp_';
	/** @var string[] */
	public $queries = array();
	/** @var string|null */
	public $answer = null;

	public function prepare( $query, ...$args ) {
		$i = 0;
		return preg_replace_callback(
			'/%[sdi]/',
			static function ( $m ) use ( &$i, $args ) {
				$value = $args[ $i++ ] ?? '';
				if ( '%i' === $m[0] ) {
					return '`' . str_replace( '`', '``', (string) $value ) . '`';
				}
				return '%d' === $m[0] ? (string) (int) $value : "'" . addslashes( (string) $value ) . "'";
			},
			$query
		);
	}

	public function esc_like( $text ) {
		return $text;
	}

	public function get_var( $query ) {
		$this->queries[] = $query;
		return $this->answer;
	}
}

/**
 * Class ReviewRequestTest
 */
final class ReviewRequestTest extends TestCase {

	/** @var mixed */
	private $previous_wpdb;

	private const NOW = 1_800_000_000;

	protected function setUp(): void {
		$this->previous_wpdb = $GLOBALS['wpdb'] ?? null;
		unset( $GLOBALS['clicktrail_test_options'][ Review_Request::OPTION ] );
		delete_transient( 'clicutcl_review_request_checked' );
		$GLOBALS['clicktrail_test_options'][ \CLICUTCL\Database\Installer::DB_VERSION_OPTION ] = \CLICUTCL\Database\Installer::DB_VERSION;
		$GLOBALS['clicktrail_test_options']['clicutcl_touch_events_table_ready']              = 1;
	}

	protected function tearDown(): void {
		if ( null === $this->previous_wpdb ) {
			unset( $GLOBALS['wpdb'] );
		} else {
			$GLOBALS['wpdb'] = $this->previous_wpdb;
		}
		unset( $GLOBALS['clicktrail_test_options'][ Review_Request::OPTION ] );
		delete_transient( 'clicutcl_review_request_checked' );
	}

	private function pending( int $shown_at = 0 ): array {
		return array(
			'state'       => 'pending',
			'shown_at'    => $shown_at,
			'eligible_at' => 0,
		);
	}

	public function test_fresh_site_without_conversions_sees_nothing(): void {
		$this->assertFalse( Review_Request::should_display( $this->pending(), true, true, false, self::NOW ) );
	}

	public function test_eligible_admin_on_a_clicktrail_screen_sees_it(): void {
		$this->assertTrue( Review_Request::should_display( $this->pending(), true, true, true, self::NOW ) );
	}

	public function test_user_without_capability_never_sees_it(): void {
		$this->assertFalse( Review_Request::should_display( $this->pending(), false, true, true, self::NOW ) );
	}

	public function test_other_admin_screens_never_show_it(): void {
		$this->assertFalse( Review_Request::should_display( $this->pending(), true, false, true, self::NOW ) );
	}

	/**
	 * @return array<string,array{0:string}>
	 */
	public static function final_states(): array {
		return array(
			'dismissed' => array( 'dismissed' ),
			'reviewed'  => array( 'reviewed' ),
			'expired'   => array( 'expired' ),
		);
	}

	/**
	 * @dataProvider final_states
	 */
	public function test_every_outcome_is_permanent( string $state ): void {
		$stored          = $this->pending();
		$stored['state'] = $state;
		$this->assertFalse( Review_Request::should_display( $stored, true, true, true, self::NOW ) );
	}

	public function test_it_stays_available_for_a_bounded_window_after_first_display(): void {
		$day = DAY_IN_SECONDS;
		$this->assertTrue( Review_Request::should_display( $this->pending( self::NOW - $day ), true, true, true, self::NOW ) );
		$this->assertFalse( Review_Request::should_display( $this->pending( self::NOW - Review_Request::DISPLAY_DAYS * $day ), true, true, true, self::NOW ) );
	}

	public function test_stored_state_survives_and_garbage_is_normalized(): void {
		$GLOBALS['clicktrail_test_options'][ Review_Request::OPTION ] = array(
			'state'    => 'dismissed',
			'shown_at' => '123',
		);
		$this->assertSame( 'dismissed', Review_Request::state()['state'], 'A dismissal stored by an older version is still honored' );

		$GLOBALS['clicktrail_test_options'][ Review_Request::OPTION ] = 'not-an-array';
		$this->assertSame( 'pending', Review_Request::state()['state'] );

		$GLOBALS['clicktrail_test_options'][ Review_Request::OPTION ] = array( 'state' => 'show-forever' );
		$this->assertSame( 'pending', Review_Request::state()['state'] );
	}

	public function test_eligibility_is_cached_once_true_and_never_queried_again(): void {
		$db                 = new ReviewRequestWpdbDouble();
		$db->answer         = '42';
		$GLOBALS['wpdb']    = $db;

		$this->assertTrue( Review_Request::is_eligible() );
		$this->assertCount( 1, $db->queries );
		$this->assertGreaterThan( 0, Review_Request::state()['eligible_at'] );

		$this->assertTrue( Review_Request::is_eligible() );
		$this->assertCount( 1, $db->queries, 'Eligibility is stored, not re-queried' );
	}

	public function test_eligibility_query_counts_only_trusted_attributed_conversions(): void {
		$db              = new ReviewRequestWpdbDouble();
		$GLOBALS['wpdb'] = $db;

		Review_Request::is_eligible();

		$this->assertStringContainsString( "intake IN ( 'server', 'webhook' )", $db->queries[0], 'Browser-posted events cannot make a site eligible' );
		$this->assertStringContainsString( "touch_source <> ''", $db->queries[0], 'Unattributed conversions do not count' );
		$this->assertStringContainsString( 'LIMIT 1', $db->queries[0] );
	}

	public function test_a_negative_answer_is_throttled(): void {
		$db              = new ReviewRequestWpdbDouble();
		$GLOBALS['wpdb'] = $db;

		$this->assertFalse( Review_Request::is_eligible() );
		$this->assertFalse( Review_Request::is_eligible() );
		$this->assertCount( 1, $db->queries, 'A site with no conversions is not queried on every admin page load' );
	}

	public function test_no_query_runs_before_the_schema_upgrade(): void {
		$db              = new ReviewRequestWpdbDouble();
		$db->answer      = '1';
		$GLOBALS['wpdb'] = $db;
		$GLOBALS['clicktrail_test_options'][ \CLICUTCL\Database\Installer::DB_VERSION_OPTION ] = \CLICUTCL\Database\Installer::TOUCH_EVENTS_MIN_DB_VERSION - 1;

		$this->assertFalse( Review_Request::is_eligible() );
		$this->assertSame( array(), $db->queries );
	}

	public function test_review_link_is_the_fixed_wordpress_org_review_page(): void {
		$this->assertSame( 'https://wordpress.org/support/plugin/click-trail-handler/reviews/#new-post', Review_Request::REVIEW_URL );
	}
}
