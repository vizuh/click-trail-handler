<?php
/**
 * Request-level check for clients that are not the buyer's browser (thank-you bot gate).
 *
 * @package ClickTrail
 */

namespace CLICUTCL\Tracking;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Bot_Request
 *
 * A crawler, link-preview fetcher or read-aloud agent that opens the order-received or receipt
 * URL runs the same PHP as the buyer. Without this check it would dispatch the server copy and
 * write the sent marker, so the buyer's own later load pushes nothing. Decides from the current
 * request's user agent only, never from an order's stored checkout user agent. An empty user
 * agent is not a bot: losing a real buyer's purchase is worse than letting one unknown client in.
 */
class Bot_Request {
	/**
	 * Default lowercase user-agent substrings: crawlers and link-preview fetchers only.
	 *
	 * Each token is tested against the Facebook, Instagram and LINE in-app browsers, which must
	 * not match (`facebookexternalhit` is the preview fetcher, not the in-app `FBAN`/`FBAV` UA).
	 *
	 * Not the browser `BotDetector` list in clicutcl-attribution.js, which only decides whether
	 * attribution capture runs; the two serve different policies on purpose (specs/031-thank-you-bot-gate).
	 */
	private const DEFAULT_TOKENS = array(
		'googlebot',
		'bingbot',
		'applebot',
		'facebookexternalhit',
		'twitterbot',
		'linkedinbot',
		'slackbot',
		'telegrambot',
		'discordbot',
		'skypeuripreview',
	);

	/**
	 * Whether the current request comes from a listed non-buyer client.
	 *
	 * @return bool
	 */
	public static function is_non_buyer(): bool {
		return '' !== self::matched_token();
	}

	/**
	 * The first listed token found in the current request's user agent, or '' when none matches.
	 *
	 * @return string
	 */
	public static function matched_token(): string {
		return self::first_match( self::tokens() );
	}

	/**
	 * The first built-in token found in the current request's user agent, or '' when none matches.
	 *
	 * Reads DEFAULT_TOKENS only and applies no filter, so site code cannot change what it returns.
	 * Feeds the `listed_automation_ua` signal of the touch-events interaction type; the user agent
	 * and the token are never stored.
	 *
	 * @return string
	 */
	public static function matched_default_token(): string {
		return self::first_match( self::DEFAULT_TOKENS );
	}

	/**
	 * The first of the given lowercase tokens found in the current request's user agent, or ''.
	 *
	 * @param string[] $tokens Lowercase user-agent substrings.
	 * @return string
	 */
	private static function first_match( array $tokens ): string {
		$user_agent = self::current_user_agent();
		if ( '' === $user_agent ) {
			return '';
		}

		foreach ( $tokens as $token ) {
			if ( false !== strpos( $user_agent, $token ) ) {
				return $token;
			}
		}

		return '';
	}

	/**
	 * Filtered, lowercased token list; non-string and empty entries are dropped.
	 *
	 * @return string[]
	 */
	public static function tokens(): array {
		/**
		 * Filter the user-agent substrings that mark a thank-you or receipt request as a
		 * non-buyer client (crawler, link preview, read-aloud agent). Matching is
		 * case-insensitive substring matching. Such a request emits no purchase, dispatches
		 * nothing and leaves the sent marker untouched. The filter does not affect the
		 * `interaction_type` stored on touch events, which uses the built-in list only.
		 *
		 * @param string[] $tokens Lowercase user-agent substrings.
		 */
		$tokens = apply_filters( 'clicutcl_thank_you_bot_user_agents', self::DEFAULT_TOKENS );
		if ( ! is_array( $tokens ) ) {
			return array();
		}

		$clean = array();
		foreach ( $tokens as $token ) {
			if ( ! is_string( $token ) ) {
				continue;
			}
			$token = strtolower( trim( $token ) );
			if ( '' !== $token ) {
				$clean[ $token ] = $token;
			}
		}

		return array_values( $clean );
	}

	/**
	 * Record one debug line for a gated request (surface, order ID, matched token), when debug logging is on.
	 *
	 * @param string $surface  `woocommerce_thankyou` or `edd_receipt`.
	 * @param int    $order_id Order ID.
	 * @param string $token    Matched token.
	 * @return void
	 */
	public static function log_gated( string $surface, int $order_id, string $token ): void {
		$until = get_transient( 'clicutcl_debug_until' );
		if ( ! $until || (int) $until <= time() || ! function_exists( 'error_log' ) ) {
			return;
		}

		$payload = array(
			'source'   => 'clicktrail',
			'event'    => 'thank_you_bot_gate',
			'surface'  => $surface,
			'order_id' => $order_id,
			'token'    => $token,
		);

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug-window only; carries no request data beyond the matched token.
		error_log( wp_json_encode( $payload ) );
	}

	/**
	 * Current request user agent, unslashed and lowercased ('' when absent).
	 *
	 * @return string
	 */
	private static function current_user_agent(): string {
		if ( ! isset( $_SERVER['HTTP_USER_AGENT'] ) || ! is_string( $_SERVER['HTTP_USER_AGENT'] ) ) {
			return '';
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only lowercased and substring-matched against the token list; never stored or printed.
		return strtolower( trim( (string) wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) );
	}
}
