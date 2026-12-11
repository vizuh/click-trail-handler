<?php
/**
 * Redaction point for every string a service returns.
 *
 * @package ClickTrail
 */

namespace CLICUTCL\Services;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Redactor (spec 040 FR-014 to FR-017; plan.md "Redactor rules").
 *
 * `text()` is for stored attribution values, form titles and labels. It uses narrower token and phone
 * patterns than `error_text()`, so ordinary campaign slugs, dates and numeric campaign ids survive; an
 * unbroken run of digits and a name in plain words are not caught (spec "Known limitations").
 * `error_text()` is for exception messages and stored delivery errors and uses the strict patterns.
 */
final class Redactor {

	/**
	 * Replacement for a redacted run.
	 */
	public const MARKER = '[redacted]';

	/**
	 * E-mail address, also with a percent-encoded `@`.
	 */
	private const EMAIL = '/[A-Za-z0-9._%+\-]+(?:@|%40)[A-Za-z0-9\-]+(?:\.[A-Za-z0-9\-]+)*\.[A-Za-z]{2,}/i';

	/**
	 * Unicode format characters (general category Cf): bidi controls and marks, zero-width characters,
	 * the BOM, soft hyphens, invisible operators and the tag block U+E0000 to U+E007F, which can carry
	 * text a reader does not see.
	 */
	private const FORMAT_CHARS = '/\p{Cf}/u';

	/**
	 * Host of a URL, lowercased, without credentials, port or path. '' when the URL has no valid host.
	 *
	 * @param mixed $url URL.
	 * @return string
	 */
	public static function host( $url ): string {
		if ( ! is_string( $url ) || '' === trim( $url ) ) {
			return '';
		}
		$host = wp_parse_url( trim( $url ), PHP_URL_HOST );
		if ( ! is_string( $host ) ) {
			return '';
		}
		$host = strtolower( $host );
		if ( 1 === preg_match( '/^\[[0-9a-f:.]+\]$/', $host ) ) {
			return $host;
		}
		return 1 === preg_match( '/^[a-z0-9](?:[a-z0-9\-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9\-]*[a-z0-9])?)*$/', $host ) ? $host : '';
	}

	/**
	 * Free-form error text: markup stripped, sensitive runs replaced with `[redacted]`, cut to `$max`.
	 *
	 * Replaced, in this order: URLs, query strings, e-mail addresses, IPv6 literals (IPv4-mapped ones
	 * first), IPv4 literals, absolute
	 * filesystem paths, quoted substrings longer than 8 characters, token-like runs (24 or more of
	 * `[A-Za-z0-9_-]`) and phone-like runs (7 or more digits with `+ ( ) - .` and spaces).
	 *
	 * @param mixed $value Text.
	 * @param int   $max   Maximum characters.
	 * @return string
	 */
	public static function error_text( $value, int $max = 200 ): string {
		$text = self::clean( $value );

		$patterns = array(
			'#\b[a-z][a-z0-9+.\-]*://\S+#i',
			'/\?[A-Za-z0-9_.%\-\[\]]+=\S*/',
			'/(?<![\w.\-])[A-Za-z0-9_.%\-\[\]]+=[^\s&]*(?:&[A-Za-z0-9_.%\-\[\]]+=[^\s&]*)+/',
			self::EMAIL,
			'/(?<![\w:])(?:[0-9A-Fa-f]{0,4}:){2,6}(?:\d{1,3}\.){3}\d{1,3}(?![\d.])/',
			'/(?<![\w:])(?:[0-9A-Fa-f]{1,4}:){7}[0-9A-Fa-f]{1,4}(?![\w:])/',
			'/(?<![\w:])(?:[0-9A-Fa-f]{1,4}(?::[0-9A-Fa-f]{1,4})*)?::(?:[0-9A-Fa-f]{1,4}(?::[0-9A-Fa-f]{1,4})*)?(?![\w:])/',
			'/(?<![\d.])(?:\d{1,3}\.){3}\d{1,3}(?![\d.])/',
			'#(?<![\w./\-])(?:/[^\s/\\\\\'"]+){2,}/?#',
			'#\b[A-Za-z]:(?:\\\\[^\s\\\\\'"]+){2,}\\\\?#',
			'/\'[^\']{9,}\'|"[^"]{9,}"/',
			'/[A-Za-z0-9_\-]{24,}/',
		);
		foreach ( $patterns as $pattern ) {
			$text = (string) preg_replace( $pattern, self::MARKER, $text );
		}

		$text = (string) preg_replace_callback(
			'/\+?\(?\d[\d\s().\-]*\d\)?/',
			static function ( array $found ): string {
				return preg_match_all( '/\d/', $found[0] ) >= 7 ? self::MARKER : $found[0];
			},
			$text
		);

		return self::bounded( self::squash( $text ), $max );
	}

	/**
	 * Untrusted stored text (attribution values, form titles, labels): markup, control and format
	 * characters removed, whitespace collapsed, e-mail, phone-like and token-like runs replaced with
	 * `[redacted]`, then cut to `$max`.
	 *
	 * @param mixed $value Text.
	 * @param int   $max   Maximum characters.
	 * @return string
	 */
	public static function text( $value, int $max = 128 ): string {
		$text = self::clean( $value );
		$text = (string) preg_replace( self::EMAIL, self::MARKER, $text );

		$text = (string) preg_replace_callback(
			'/(?<![A-Za-z0-9])\+?[\d(][\d\s().\-]*\d(?![A-Za-z0-9])/',
			static function ( array $found ): string {
				return self::redact_phone_runs( $found[0] );
			},
			$text
		);

		$text = (string) preg_replace_callback(
			'/[A-Za-z0-9_\-]{24,}/',
			static function ( array $found ): string {
				foreach ( preg_split( '/[\-_]+/', $found[0] ) as $segment ) {
					if ( strlen( $segment ) >= 20 && preg_match( '/[A-Za-z]/', $segment ) && preg_match( '/\d/', $segment ) ) {
						return self::MARKER;
					}
				}
				return $found[0];
			},
			$text
		);

		return self::bounded( self::squash( $text ), $max );
	}

	/**
	 * A translated template filled with arguments. Only plain `%s` / `%d` placeholders (optionally
	 * numbered) and `%%` are accepted from a translation: a width or precision such as `%1$999999999s`
	 * would allocate before any bound, so such a translation, or one whose placeholders do not match the
	 * arguments, falls back to the English source instead of throwing (SEC-005).
	 *
	 * @param string                $translated Translated template.
	 * @param string                $source     English source template.
	 * @param array<int,string|int> $args       Arguments.
	 * @return string
	 */
	public static function fill( string $translated, string $source, array $args ): string {
		if ( false !== strpos( (string) preg_replace( '/%(?:%|(?:[1-9]\d?\$)?[sd])/', '', $translated ), '%' ) ) {
			$translated = $source;
		}
		try {
			return vsprintf( $translated, $args );
		} catch ( \Throwable $e ) {
			return vsprintf( $source, $args );
		}
	}

	/**
	 * Lowercased key of `[a-z0-9_-]` only (integration keys, error codes).
	 *
	 * @param mixed $value Value.
	 * @param int   $max   Maximum characters.
	 * @return string
	 */
	public static function key( $value, int $max = 64 ): string {
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		return substr( (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ), 0, max( 0, $max ) );
	}

	/**
	 * `set` or `unset`: the only thing a service says about a secret.
	 *
	 * @param mixed $value Stored secret.
	 * @return string
	 */
	public static function secret_state( $value ): string {
		if ( is_string( $value ) ) {
			return '' === trim( $value ) ? 'unset' : 'set';
		}
		return empty( $value ) ? 'unset' : 'set';
	}

	/**
	 * UTC ISO 8601 time from a Unix time or a MySQL UTC datetime; null when absent or unreadable.
	 *
	 * @param mixed $time Unix time (int or digit string) or `Y-m-d H:i:s` in UTC.
	 * @return string|null
	 */
	public static function iso( $time ): ?string {
		if ( is_int( $time ) || ( is_string( $time ) && 1 === preg_match( '/^\d{1,12}$/', $time ) ) ) {
			return (int) $time > 0 ? Result::iso( (int) $time ) : null;
		}
		if ( ! is_string( $time ) || 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})$/', $time, $parts ) ) {
			return null;
		}
		if ( ! checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] ) || (int) $parts[4] > 23 || (int) $parts[5] > 59 || (int) $parts[6] > 59 ) {
			return null;
		}
		$date = \DateTime::createFromFormat( 'Y-m-d H:i:s', $time, new \DateTimeZone( 'UTC' ) );
		return $date ? Result::iso( $date->getTimestamp() ) : null;
	}

	/**
	 * The value when it is one of `$allowed`, else `$fallback`.
	 *
	 * @param mixed    $value    Value.
	 * @param string[] $allowed  Allowed values.
	 * @param string   $fallback Fallback.
	 * @return string
	 */
	public static function enum( $value, array $allowed, string $fallback ): string {
		if ( ! is_scalar( $value ) ) {
			return $fallback;
		}
		return in_array( (string) $value, $allowed, true ) ? (string) $value : $fallback;
	}

	/**
	 * The allowed keys of a row, in the order of `$allowed_keys`; missing keys are skipped.
	 *
	 * @param array<string,mixed> $row          Row.
	 * @param string[]            $allowed_keys Keys to keep.
	 * @return array<string,mixed>
	 */
	public static function pick( array $row, array $allowed_keys ): array {
		$out = array();
		foreach ( $allowed_keys as $key ) {
			if ( array_key_exists( $key, $row ) ) {
				$out[ $key ] = $row[ $key ];
			}
		}
		return $out;
	}

	/**
	 * Steps 1 to 3 of the rules: string cast, invalid UTF-8 dropped, tags stripped, control and format
	 * characters removed (tabs and line breaks become a space), whitespace collapsed.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	private static function clean( $value ): string {
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		$text = wp_check_invalid_utf8( (string) $value, true );
		if ( 1 !== preg_match( '//u', $text ) ) {
			return '';
		}
		$text = wp_strip_all_tags( $text );
		$text = (string) preg_replace( '/[\t\n\r\x{0085}\x{2028}\x{2029}]/u', ' ', $text );
		$text = (string) preg_replace( '/[\x{0000}-\x{001F}\x{007F}-\x{009F}]/u', '', $text );
		$text = (string) preg_replace( self::FORMAT_CHARS, '', $text );
		return self::squash( $text );
	}

	/**
	 * Collapse whitespace runs to one space and trim.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function squash( string $text ): string {
		return trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
	}

	/**
	 * A digit run from an attribution value with each phone-like part replaced by the marker.
	 *
	 * The run pattern lets spaces continue a run, so two numbers side by side arrive as one run with
	 * more than 15 digits. Such a run is not cleared as a whole: it is split at whitespace and, from
	 * each part, the longest sequence of whole parts that reads as a phone number is replaced.
	 *
	 * @param string $run Candidate run.
	 * @return string
	 */
	private static function redact_phone_runs( string $run ): string {
		if ( self::is_phone_like( $run ) ) {
			return self::MARKER;
		}
		if ( (int) preg_match_all( '/\d/', $run ) <= 15 ) {
			return $run;
		}
		$pieces = preg_split( '/(\s+)/', $run, -1, PREG_SPLIT_DELIM_CAPTURE );
		if ( ! is_array( $pieces ) ) {
			return self::MARKER;
		}
		// Even indexes are parts, odd indexes the whitespace between them.
		$out   = '';
		$count = count( $pieces );
		for ( $i = 0; $i < $count; $i += 2 ) {
			$end = -1;
			for ( $j = $i; $j < $count; $j += 2 ) {
				$window = implode( '', array_slice( $pieces, $i, $j - $i + 1 ) );
				if ( (int) preg_match_all( '/\d/', $window ) > 15 ) {
					break;
				}
				if ( self::is_phone_like( $window ) ) {
					$end = $j;
				}
			}
			if ( $end < 0 ) {
				$out .= $pieces[ $i ] . ( $pieces[ $i + 1 ] ?? '' );
				continue;
			}
			$out .= self::MARKER . ( $pieces[ $end + 1 ] ?? '' );
			$i    = $end;
		}
		return $out;
	}

	/**
	 * Whether a digit run from an attribution value reads as a phone number: 7 to 15 digits that start
	 * with `+` or are broken up by spaces, parentheses, dots or hyphens, and not a date.
	 *
	 * @param string $run Candidate run.
	 * @return bool
	 */
	private static function is_phone_like( string $run ): bool {
		$digits = (int) preg_match_all( '/\d/', $run );
		if ( $digits < 7 || $digits > 15 ) {
			return false;
		}
		if ( '+' === $run[0] ) {
			return true;
		}
		if ( 1 !== preg_match( '/[\s().\-]/', $run ) ) {
			return false;
		}
		return 1 !== preg_match( '/^(?:\d{4}-\d{2}-\d{2}|\d{2}\.\d{2}\.\d{4}|\d{4}\.\d{2}\.\d{2})$/', trim( $run ) );
	}

	/**
	 * Multibyte-safe cut that never leaves part of a `[redacted]` marker at the end.
	 *
	 * @param string $text Text.
	 * @param int    $max  Maximum characters.
	 * @return string
	 */
	private static function bounded( string $text, int $max ): string {
		$max = max( 0, $max );
		if ( mb_strlen( $text ) <= $max ) {
			return $text;
		}
		$cut  = mb_substr( $text, 0, $max );
		$open = mb_strrpos( $cut, '[' );
		if ( false !== $open ) {
			$tail = mb_substr( $cut, $open );
			if ( self::MARKER !== $tail && 0 === strpos( self::MARKER, $tail ) ) {
				$cut = mb_substr( $cut, 0, $open );
			}
		}
		return rtrim( $cut );
	}
}
