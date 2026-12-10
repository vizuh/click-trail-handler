<?php
/**
 * Thank-you bot gate: which request user agents count as a non-buyer client (#257, spec 031).
 *
 * @package ClickTrail
 */

declare(strict_types=1);

require_once dirname( __DIR__, 2 ) . '/includes/tracking/class-bot-request.php';
require_once dirname( __DIR__ ) . '/helpers/thank-you-user-agents.php';

use CLICUTCL\Tracking\Bot_Request;
use PHPUnit\Framework\TestCase;

/**
 * Class BotRequestTest
 */
final class BotRequestTest extends TestCase {
	/**
	 * @return array<string,array{string,string}>
	 */
	public static function botUserAgentProvider(): array {
		return ClickTrail_Test_User_Agents::bots();
	}

	/**
	 * @return array<string,array{string}>
	 */
	public static function buyerUserAgentProvider(): array {
		return ClickTrail_Test_User_Agents::buyers();
	}

	protected function tearDown(): void {
		unset( $_SERVER['HTTP_USER_AGENT'], $GLOBALS['clicktrail_test_filters'], $GLOBALS['clicktrail_test_transients'], $GLOBALS['clicktrail_test_real_unslash'] );
	}

	/**
	 * @dataProvider botUserAgentProvider
	 */
	public function test_default_token_matches_its_published_user_agent( string $token, string $user_agent ): void {
		$_SERVER['HTTP_USER_AGENT'] = $user_agent;

		$this->assertTrue( Bot_Request::is_non_buyer() );
		$this->assertContains( Bot_Request::matched_token(), Bot_Request::tokens() );
		$this->assertStringContainsString( Bot_Request::matched_token(), strtolower( $user_agent ) );
		$this->assertContains( $token, Bot_Request::tokens(), 'Each published fetcher has its own default token.' );
	}

	/**
	 * @dataProvider buyerUserAgentProvider
	 */
	public function test_buyer_and_in_app_browsers_match_no_default_token( string $user_agent ): void {
		$_SERVER['HTTP_USER_AGENT'] = $user_agent;

		$this->assertFalse( Bot_Request::is_non_buyer() );
		$this->assertSame( '', Bot_Request::matched_token() );
	}

	public function test_empty_or_missing_user_agent_is_not_a_bot(): void {
		unset( $_SERVER['HTTP_USER_AGENT'] );
		$this->assertFalse( Bot_Request::is_non_buyer() );

		$_SERVER['HTTP_USER_AGENT'] = '';
		$this->assertFalse( Bot_Request::is_non_buyer() );

		$_SERVER['HTTP_USER_AGENT'] = '   ';
		$this->assertFalse( Bot_Request::is_non_buyer() );
	}

	public function test_matching_is_case_insensitive_and_slashed_input_is_unslashed(): void {
		$_SERVER['HTTP_USER_AGENT'] = 'GOOGLEBOT/2.1';
		$this->assertSame( 'googlebot', Bot_Request::matched_token() );

		$GLOBALS['clicktrail_test_filters']['clicutcl_thank_you_bot_user_agents'] = static function () {
			return array( "o'brien-agent" );
		};
		$GLOBALS['clicktrail_test_real_unslash'] = true;
		$_SERVER['HTTP_USER_AGENT'] = "O\\'Brien-Agent/1.0";
		$this->assertSame( "o'brien-agent", Bot_Request::matched_token() );
	}

	public function test_filter_can_add_and_remove_tokens_and_bad_entries_are_dropped(): void {
		$GLOBALS['clicktrail_test_filters']['clicutcl_thank_you_bot_user_agents'] = static function ( $tokens ) {
			$tokens   = array_values( array_diff( $tokens, array( 'slackbot' ) ) );
			$tokens[] = '  ReadAloud-Agent  ';
			$tokens[] = '';
			$tokens[] = 42;
			$tokens[] = null;
			$tokens[] = array( 'nested' );
			return $tokens;
		};

		$this->assertContains( 'readaloud-agent', Bot_Request::tokens() );
		$this->assertNotContains( 'slackbot', Bot_Request::tokens() );
		foreach ( Bot_Request::tokens() as $token ) {
			$this->assertIsString( $token );
			$this->assertNotSame( '', $token );
		}

		$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 ReadAloud-Agent/3';
		$this->assertTrue( Bot_Request::is_non_buyer() );

		$_SERVER['HTTP_USER_AGENT'] = 'Slackbot-LinkExpanding 1.0 (+https://api.slack.com/robots)';
		$this->assertFalse( Bot_Request::is_non_buyer(), 'A removed token no longer gates.' );
	}

	public function test_non_array_filter_result_gates_nothing(): void {
		$GLOBALS['clicktrail_test_filters']['clicutcl_thank_you_bot_user_agents'] = static function () {
			return 'googlebot';
		};
		$_SERVER['HTTP_USER_AGENT'] = 'Googlebot/2.1';

		$this->assertSame( array(), Bot_Request::tokens() );
		$this->assertFalse( Bot_Request::is_non_buyer() );
	}

	public function test_gated_request_logs_one_line_only_while_debug_is_on(): void {
		$log = tempnam( sys_get_temp_dir(), 'ct-bot-log' );
		$old = ini_set( 'error_log', $log ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- Test-only capture of the debug line.
		$_SERVER['HTTP_USER_AGENT'] = 'Googlebot/2.1 secret-request-detail';

		try {
			Bot_Request::log_gated( 'woocommerce_thankyou', 4815, 'googlebot' );
			$this->assertSame( '', (string) file_get_contents( $log ), 'No line outside the debug window.' );

			$GLOBALS['clicktrail_test_transients']['clicutcl_debug_until'] = time() + 600;
			Bot_Request::log_gated( 'woocommerce_thankyou', 4815, 'googlebot' );

			$lines = array_values( array_filter( explode( "\n", (string) file_get_contents( $log ) ) ) );
			$this->assertCount( 1, $lines );
			$this->assertStringContainsString( '"event":"thank_you_bot_gate"', $lines[0] );
			$this->assertStringContainsString( '"order_id":4815', $lines[0] );
			$this->assertStringContainsString( '"token":"googlebot"', $lines[0] );
			$this->assertStringNotContainsString( 'secret-request-detail', $lines[0], 'Only the matched token, never the raw user agent.' );
		} finally {
			ini_set( 'error_log', (string) $old ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- Restore.
			unlink( $log ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test temp file.
		}
	}
}
