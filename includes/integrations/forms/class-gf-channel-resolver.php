<?php
/**
 * Gravity Forms Channel Resolver
 *
 * Server-side mirror of the JS `resolveChannelLabel` function in
 * `assets/js/clicutcl-attribution.js`. Used as a fallback at form-submission
 * time when no `ft_channel` is present in the attribution payload (e.g. the
 * page was cached and JS attribution did not run, or the visitor's browser
 * blocked the channel field). The output is stored verbatim in `ct_ft_channel`.
 *
 * Classification rules MUST stay in sync with the JS counterpart. When you
 * change a rule here, also update `resolveChannelLabel` in the JS file, and
 * vice versa.
 *
 * @package ClickTrail
 */

namespace CLICUTCL\Integrations\Forms;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Gf_Channel_Resolver
 *
 * Pure logic — no GF dependency, no WP DB access. Takes a payload + optional
 * referrer and returns a channel label string. This is the unit-tested surface.
 */
class Gf_Channel_Resolver {

	/**
	 * AI assistants by referrer host and utm_source (#246).
	 *
	 * Mirror of `AI_ASSISTANTS` in `assets/js/clicutcl-attribution.js`: keep the
	 * entries and their order identical. utm_source matches a listed host (or a
	 * subdomain of one) or a bare name; bare names are only ones no other channel
	 * uses (`meta` stays Facebook; `you` and `duck` are too generic).
	 *
	 * @var array<int, array{label: string, hosts: string[], sources: string[]}>
	 */
	private const AI_ASSISTANTS = array(
		array(
			'label'   => 'ChatGPT',
			'hosts'   => array( 'chatgpt.com', 'chat.openai.com' ),
			'sources' => array( 'chatgpt' ),
		),
		array(
			'label'   => 'Perplexity',
			'hosts'   => array( 'perplexity.ai' ),
			'sources' => array( 'perplexity' ),
		),
		array(
			'label'   => 'Microsoft Copilot',
			'hosts'   => array( 'copilot.microsoft.com' ),
			'sources' => array( 'copilot' ),
		),
		array(
			'label'   => 'Gemini',
			'hosts'   => array( 'gemini.google.com' ),
			'sources' => array( 'gemini' ),
		),
		array(
			'label'   => 'Claude',
			'hosts'   => array( 'claude.ai' ),
			'sources' => array( 'claude' ),
		),
		array(
			'label'   => 'Grok',
			'hosts'   => array( 'grok.com' ),
			'sources' => array( 'grok' ),
		),
		array(
			'label'   => 'DeepSeek',
			'hosts'   => array( 'deepseek.com' ),
			'sources' => array( 'deepseek' ),
		),
		array(
			'label'   => 'Meta AI',
			'hosts'   => array( 'meta.ai' ),
			'sources' => array(),
		),
		array(
			'label'   => 'Mistral',
			'hosts'   => array( 'chat.mistral.ai' ),
			'sources' => array( 'mistral' ),
		),
		array(
			'label'   => 'Poe',
			'hosts'   => array( 'poe.com' ),
			'sources' => array( 'poe' ),
		),
		array(
			'label'   => 'You.com',
			'hosts'   => array( 'you.com' ),
			'sources' => array(),
		),
		array(
			'label'   => 'Duck.ai',
			'hosts'   => array( 'duck.ai' ),
			'sources' => array(),
		),
		array(
			'label'   => 'Phind',
			'hosts'   => array( 'phind.com' ),
			'sources' => array( 'phind' ),
		),
	);

	/**
	 * Values of utm_medium that mark a visit as paid.
	 *
	 * Mirror of `PAID_MEDIUMS` in `assets/js/clicutcl-attribution.js`.
	 *
	 * @var string[]
	 */
	private const PAID_MEDIUMS = array( 'cpc', 'ppc', 'paid', 'paidsearch', 'paid_social' );

	/**
	 * Resolve a channel label from an attribution payload and optional referrer.
	 *
	 * Priority order matches the JS classifier (`resolveChannelLabel`). Order:
	 *   1. Paid click IDs (Google, Microsoft, LinkedIn, X, Reddit, TikTok,
	 *      Pinterest, Snapchat) → respective Ads label. `gad_source` counts as
	 *      Google Ads and `oppref` as `ChatGPT Ads`.
	 *   2. `fbclid` plus a paid utm_medium (`PAID_MEDIUMS`) → `Facebook Ads`.
	 *   3. Email-platform signals (`mc_cid`/`mc_eid`, `utm_source` matches
	 *      `hubspot`/`pardot`/`constantcontact`).
	 *   3b. A paid utm_medium (`PAID_MEDIUMS`) → `paid_label_from_source()`
	 *      (ad-network label, else `Paid Search` / `Paid Social`). Wins over the
	 *      AI-assistant utm_source and the referrer.
	 *   4. AI assistants from `AI_ASSISTANTS`: first by `utm_source` (works with
	 *      no referrer), then by referrer host. Checked BEFORE the generic Google
	 *      check so `gemini.google.com` does not match `Google Organic`.
	 *   5. Referrer-based organic search and social.
	 *   6. `fbclid` without a paid medium → `Facebook Organic`.
	 *   7. No signal → `Unknown`.
	 *
	 * @param array  $payload      Attribution payload (cookie/session shape;
	 *                             supports both top-level and `ft_*` / `lt_*`
	 *                             prefixed keys).
	 * @param string $referrer     Optional raw referrer URL. Empty string when
	 *                             called from contexts without referrer (e.g.
	 *                             GF submission server-side fallback).
	 * @param string $current_host Optional current site host for internal-
	 *                             referrer detection. Production callers pass
	 *                             `$_SERVER['HTTP_HOST']`. Tests pass an
	 *                             explicit value.
	 * @return string Channel label.
	 */
	public function resolve( array $payload, string $referrer = '', string $current_host = '' ): string {
		$has = static function ( $key ) use ( $payload ) {
			return ! empty( $payload[ $key ] ) || ! empty( $payload[ 'ft_' . $key ] );
		};

		// 1. Paid click IDs.
		if ( $has( 'gclid' ) || $has( 'gbraid' ) || $has( 'wbraid' ) || $has( 'gad_source' ) ) {
			return 'Google Ads';
		}
		if ( $has( 'msclkid' ) ) {
			return 'Microsoft Ads';
		}
		if ( $has( 'li_fat_id' ) ) {
			return 'LinkedIn Ads';
		}
		if ( $has( 'twclid' ) ) {
			return 'X Ads';
		}
		if ( $has( 'rdt_cid' ) ) {
			return 'Reddit Ads';
		}
		if ( $has( 'ttclid' ) ) {
			return 'TikTok Ads';
		}
		if ( $has( 'pin_cid' ) || $has( 'epik' ) ) {
			return 'Pinterest Ads';
		}
		if ( $has( 'snap_cid' ) || $has( 'sccid' ) ) {
			return 'Snapchat Ads';
		}
		if ( $has( 'dclid' ) ) {
			return 'Display & Video 360';
		}
		if ( $has( 'oppref' ) ) {
			return 'ChatGPT Ads';
		}

		// 2. fbclid only when a paid medium is present.
		$utm_medium = $this->lower_string( $payload, 'utm_medium', 'ft_medium' );
		if ( $has( 'fbclid' ) && in_array( $utm_medium, self::PAID_MEDIUMS, true ) ) {
			return 'Facebook Ads';
		}

		// 3. Email platforms.
		if ( $has( 'mc_cid' ) || $has( 'mc_eid' ) ) {
			return 'Mailchimp';
		}
		$utm_source = $this->lower_string( $payload, 'utm_source', 'ft_source' );
		if ( 'hubspot' === $utm_source || ! empty( $payload['hs_cta'] ) ) {
			return 'HubSpot';
		}
		if ( 'pardot' === $utm_source || ! empty( $payload['pi_u'] ) ) {
			return 'Salesforce Pardot';
		}
		if ( 'constantcontact' === $utm_source ) {
			return 'Constant Contact';
		}

		// Paid medium with no surviving click ID: classify by source before the AI and referrer
		// blocks, so a paid visit never degrades to an AI or organic label (mirrors JS).
		if ( in_array( $utm_medium, self::PAID_MEDIUMS, true ) ) {
			return $this->paid_label_from_source( $utm_source, $utm_medium );
		}

		// 4. AI assistant named in utm_source: app clicks often arrive with no referrer.
		$ai_source_label = $this->ai_label_from_source( $utm_source );
		if ( '' !== $ai_source_label ) {
			return $ai_source_label;
		}

		// 4–5. Referrer-based classification.
		$ref_host = $this->normalize_hostname( $this->parse_host( $referrer ) );
		$ref_path = $this->parse_path( $referrer );

		if ( '' !== $ref_host ) {
			// Internal referrer (same site) is treated as direct/no signal.
			$normalized_current = $this->normalize_hostname( $current_host );
			if ( '' !== $normalized_current && $this->are_related_hosts( $ref_host, $normalized_current ) ) {
				$ref_host = '';
			}
		}

		if ( '' !== $ref_host ) {
			// AI assistants — checked BEFORE search engines so that
			// gemini.google.com does not match `Google Organic`.
			$ai_host_label = $this->ai_label_from_host( $ref_host );
			if ( '' !== $ai_host_label ) {
				return $ai_host_label;
			}
			if ( $this->host_matches_domain( $ref_host, 'bing.com' ) && 0 === strpos( $ref_path, '/chat' ) ) {
				return 'Microsoft Copilot';
			}
			if ( $this->host_matches_domain( $ref_host, 'x.com' ) && 0 === strpos( $ref_path, '/i/grok' ) ) {
				return 'Grok';
			}

			// Organic search.
			if ( $this->host_matches_label( $ref_host, 'google' ) ) {
				return 'Google Organic';
			}
			if ( $this->host_matches_domain( $ref_host, 'bing.com' ) ) {
				return 'Bing Organic';
			}
			if ( $this->host_matches_label( $ref_host, 'yahoo' ) ) {
				return 'Yahoo';
			}
			if ( $this->host_matches_domain( $ref_host, 'duckduckgo.com' ) ) {
				return 'DuckDuckGo';
			}
			if ( $this->host_matches_label( $ref_host, 'yandex' ) ) {
				return 'Yandex';
			}

			// Organic social.
			if ( $this->host_matches_domain( $ref_host, 'facebook.com' ) || $this->host_matches_domain( $ref_host, 'fb.com' ) ) {
				return 'Facebook Organic';
			}
			if ( $this->host_matches_domain( $ref_host, 'instagram.com' ) ) {
				return 'Instagram Organic';
			}
			if ( $this->host_matches_domain( $ref_host, 'linkedin.com' ) || $this->host_matches_domain( $ref_host, 'lnkd.in' ) ) {
				return 'LinkedIn Organic';
			}
			if ( $this->host_matches_domain( $ref_host, 'twitter.com' )
				|| $this->host_matches_domain( $ref_host, 't.co' )
				|| $this->host_matches_domain( $ref_host, 'x.com' )
			) {
				return 'X Organic';
			}
			if ( $this->host_matches_domain( $ref_host, 'reddit.com' ) ) {
				return 'Reddit Organic';
			}
			if ( $this->host_matches_domain( $ref_host, 'tiktok.com' ) ) {
				return 'TikTok Organic';
			}
			if ( $this->host_matches_domain( $ref_host, 'pinterest.com' ) ) {
				return 'Pinterest Organic';
			}
			if ( $this->host_matches_domain( $ref_host, 'snapchat.com' ) ) {
				return 'Snapchat Organic';
			}
		}

		// 6. fbclid without paid medium → organic Facebook.
		if ( $has( 'fbclid' ) ) {
			return 'Facebook Organic';
		}

		// 7. No signal.
		return 'Unknown';
	}

	/**
	 * Whether a utm_medium value marks a visit as paid.
	 *
	 * @param string $medium Raw utm_medium.
	 * @return bool
	 */
	public static function is_paid_medium( string $medium ): bool {
		return in_array( strtolower( trim( $medium ) ), self::PAID_MEDIUMS, true );
	}

	/**
	 * Ad-network label for a paid visit's utm_source.
	 *
	 * Mirror of `paidLabelFromSource()` in `assets/js/clicutcl-attribution.js`: a
	 * coarse Paid Social / Paid Search fallback so a paid visit never degrades to
	 * organic.
	 *
	 * @param string $source Lowercased utm_source.
	 * @param string $medium Lowercased utm_medium.
	 * @return string
	 */
	private function paid_label_from_source( string $source, string $medium ): string {
		if ( in_array( $source, array( 'google', 'google ads', 'googleads', 'youtube', 'gdn' ), true ) ) {
			return 'Google Ads';
		}
		if ( in_array( $source, array( 'bing', 'microsoft', 'msn' ), true ) ) {
			return 'Microsoft Ads';
		}
		if ( in_array( $source, array( 'facebook', 'meta', 'instagram', 'fb', 'ig' ), true ) ) {
			return 'Facebook Ads';
		}
		if ( 'linkedin' === $source ) {
			return 'LinkedIn Ads';
		}
		if ( in_array( $source, array( 'twitter', 'x' ), true ) ) {
			return 'X Ads';
		}
		if ( 'reddit' === $source ) {
			return 'Reddit Ads';
		}
		if ( 'tiktok' === $source ) {
			return 'TikTok Ads';
		}
		if ( 'pinterest' === $source ) {
			return 'Pinterest Ads';
		}
		if ( in_array( $source, array( 'snapchat', 'snap' ), true ) ) {
			return 'Snapchat Ads';
		}
		return 'paid_social' === $medium ? 'Paid Social' : 'Paid Search';
	}

	/**
	 * Read a string from the payload at $key or fallback $alt_key, lowercased.
	 *
	 * @param array  $payload Payload.
	 * @param string $key     Primary key.
	 * @param string $alt_key Fallback key.
	 * @return string
	 */
	private function lower_string( array $payload, string $key, string $alt_key ): string {
		$value = '';
		if ( isset( $payload[ $key ] ) && is_scalar( $payload[ $key ] ) ) {
			$value = (string) $payload[ $key ];
		} elseif ( isset( $payload[ $alt_key ] ) && is_scalar( $payload[ $alt_key ] ) ) {
			$value = (string) $payload[ $alt_key ];
		}
		return strtolower( sanitize_text_field( $value ) );
	}

	/**
	 * Normalize a hostname: lowercase, drop trailing dots and leading `www.`.
	 *
	 * @param string $host Hostname.
	 * @return string
	 */
	private function normalize_hostname( string $host ): string {
		$host = strtolower( trim( $host ) );
		$host = rtrim( $host, '.' );
		if ( 0 === strpos( $host, 'www.' ) ) {
			$host = substr( $host, 4 );
		}
		return $host;
	}

	/**
	 * Extract the hostname component from a URL string.
	 *
	 * @param string $url URL.
	 * @return string Hostname or empty string.
	 */
	private function parse_host( string $url ): string {
		if ( '' === $url ) {
			return '';
		}
		$parsed = parse_url( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- pure URL parsing, no WP-specific behavior needed.
		if ( ! is_array( $parsed ) || empty( $parsed['host'] ) ) {
			return '';
		}
		return (string) $parsed['host'];
	}

	/**
	 * Extract the path component from a URL string.
	 *
	 * @param string $url URL.
	 * @return string Path or empty string.
	 */
	private function parse_path( string $url ): string {
		if ( '' === $url ) {
			return '';
		}
		$parsed = parse_url( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- pure URL parsing, no WP-specific behavior needed.
		if ( ! is_array( $parsed ) || empty( $parsed['path'] ) ) {
			return '';
		}
		return (string) $parsed['path'];
	}

	/**
	 * AI assistant label for a referrer host, or ''.
	 *
	 * @param string $host Host (already normalized).
	 * @return string
	 */
	private function ai_label_from_host( string $host ): string {
		foreach ( self::AI_ASSISTANTS as $assistant ) {
			foreach ( $assistant['hosts'] as $domain ) {
				if ( $this->host_matches_domain( $host, $domain ) ) {
					return $assistant['label'];
				}
			}
		}
		return '';
	}

	/**
	 * AI assistant label for a utm_source value, or ''.
	 *
	 * The utm_source value is free text: accepts `chatgpt.com`, `https://chatgpt.com/` or a bare name.
	 *
	 * @param string $source Lowercased utm_source.
	 * @return string
	 */
	private function ai_label_from_source( string $source ): string {
		$value = trim( strtolower( $source ) );
		$value = (string) preg_replace( '#^[a-z][a-z0-9+.-]*://#', '', $value );
		$value = (string) preg_split( '#[/?\#]#', $value )[0];
		if ( '' === $value ) {
			return '';
		}
		foreach ( self::AI_ASSISTANTS as $assistant ) {
			if ( in_array( $value, $assistant['sources'], true ) ) {
				return $assistant['label'];
			}
		}
		return false !== strpos( $value, '.' ) ? $this->ai_label_from_host( $this->normalize_hostname( $value ) ) : '';
	}

	/**
	 * Whether $host equals $domain or is a subdomain of $domain.
	 *
	 * @param string $host   Host (already normalized).
	 * @param string $domain Domain to match.
	 * @return bool
	 */
	private function host_matches_domain( string $host, string $domain ): bool {
		$domain = $this->normalize_hostname( $domain );
		if ( '' === $host || '' === $domain ) {
			return false;
		}
		return $host === $domain || $this->ends_with( $host, '.' . $domain );
	}

	/**
	 * Whether $host contains $label as a domain segment (e.g. `google` matches
	 * `google.com.br` but not `notgoogle.com`).
	 *
	 * @param string $host  Host (already normalized).
	 * @param string $label Label.
	 * @return bool
	 */
	private function host_matches_label( string $host, string $label ): bool {
		$label = strtolower( trim( $label ) );
		if ( '' === $host || '' === $label ) {
			return false;
		}
		$pattern = '/(^|\.)' . preg_quote( $label, '/' ) . '\./';
		return 1 === preg_match( $pattern, $host );
	}

	/**
	 * Whether two hosts are related (same host or one is a subdomain of the
	 * other). Used to detect internal referrers.
	 *
	 * @param string $first  First host (already normalized).
	 * @param string $second Second host (already normalized).
	 * @return bool
	 */
	private function are_related_hosts( string $first, string $second ): bool {
		if ( '' === $first || '' === $second ) {
			return false;
		}
		return $first === $second
			|| $this->ends_with( $first, '.' . $second )
			|| $this->ends_with( $second, '.' . $first );
	}

	/**
	 * String ends_with helper (PHP 8.0+ has str_ends_with; written here for
	 * portability and to avoid a dependency).
	 *
	 * @param string $haystack Haystack.
	 * @param string $needle   Needle.
	 * @return bool
	 */
	private function ends_with( string $haystack, string $needle ): bool {
		$len = strlen( $needle );
		if ( 0 === $len ) {
			return true;
		}
		return substr( $haystack, -$len ) === $needle;
	}
}
