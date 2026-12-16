<?php
/**
 * UTM link builder for the ClickTrail > Link Builder screen (#261).
 *
 * @package ClickTrail
 */

namespace CLICUTCL\Admin;

use CLICUTCL\Integrations\Forms\Gf_Channel_Resolver;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Utm_Link_Builder
 *
 * Pure logic: builds a tagged landing URL and asks the existing server classifier
 * (`Gf_Channel_Resolver`) which channel a click on it gets with no referrer. It holds no
 * medium list of its own and stores, logs or sends nothing.
 */
class Utm_Link_Builder {

	/**
	 * Request fields: landing URL plus the five UTM values, in output order.
	 */
	const FIELDS = array( 'url', 'source', 'medium', 'campaign', 'term', 'content' );

	/**
	 * Fields that must be non-empty.
	 */
	const REQUIRED = array( 'url', 'source', 'medium' );

	/**
	 * Byte cap per value, the cap `Attribution_Provider::sanitize()` applies on capture.
	 */
	const MAX_BYTES = 255;

	/**
	 * Build the link and run the channel check.
	 *
	 * @param array  $input     Raw values keyed by `FIELDS` (missing keys count as empty).
	 * @param string $site_host Host of this site, for the resolver's internal-referrer rule and the other-host note.
	 * @return array{url:string,channel:string,warnings:string[],notes:string[],errors:array<string,string>}
	 *               `errors` maps a field to `required`, `invalid` or `scheme`/`credentials`; when it is
	 *               not empty, `url` and `channel` are ''. `warnings`: `unknown`, `medium_not_paid`.
	 *               `notes`: `macro`, `other_host`.
	 */
	public function build( array $input, $site_host = '' ) {
		$result = array(
			'url'      => '',
			'channel'  => '',
			'warnings' => array(),
			'notes'    => array(),
			'errors'   => array(),
		);

		$values = array();
		foreach ( self::FIELDS as $field ) {
			$raw = isset( $input[ $field ] ) && is_scalar( $input[ $field ] ) ? (string) $input[ $field ] : '';
			if ( 1 === preg_match( '/[\x00-\x1F\x7F]/', $raw ) || 1 !== preg_match( '//u', $raw ) ) {
				$result['errors'][ $field ] = 'invalid';
				continue;
			}
			$values[ $field ] = 'url' === $field ? trim( $raw ) : $this->cap( $this->lower( trim( $raw ) ) );
			if ( '' === $values[ $field ] && in_array( $field, self::REQUIRED, true ) ) {
				$result['errors'][ $field ] = 'required';
			}
		}

		if ( ! isset( $result['errors']['url'] ) ) {
			$url_error = $this->url_error( $values['url'] );
			if ( '' !== $url_error ) {
				$result['errors']['url'] = $url_error;
			}
		}

		if ( ! empty( $result['errors'] ) ) {
			return $result;
		}

		// Split by hand so the base and any existing query keep their exact encoding.
		$hash     = strpos( $values['url'], '#' );
		$fragment = false === $hash ? '' : substr( $values['url'], $hash );
		$rest     = false === $hash ? $values['url'] : substr( $values['url'], 0, $hash );
		$question = strpos( $rest, '?' );
		$base     = false === $question ? $rest : substr( $rest, 0, $question );
		$query    = false === $question ? '' : substr( $rest, $question + 1 );
		if ( '' === (string) wp_parse_url( $base, PHP_URL_PATH ) ) {
			$base .= '/';
		}

		// Existing parameters are kept in order; the builder's own utm_* keys are replaced.
		$pairs  = array();
		$params = array();
		foreach ( '' === $query ? array() : explode( '&', $query ) as $pair ) {
			if ( '' === $pair ) {
				continue;
			}
			$parts = explode( '=', $pair, 2 );
			$name  = strtolower( rawurldecode( str_replace( '+', ' ', $parts[0] ) ) );
			if ( in_array( $name, array( 'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content' ), true ) ) {
				continue;
			}
			$pairs[]         = $pair;
			$params[ $name ] = isset( $parts[1] ) ? rawurldecode( str_replace( '+', ' ', $parts[1] ) ) : '';
		}

		foreach ( array_slice( self::FIELDS, 1 ) as $field ) {
			if ( '' === $values[ $field ] ) {
				continue;
			}
			// RFC 3986 encoding, but `{` `}` stay literal so ValueTrack / Meta macros remain substitutable.
			$pairs[]                   = 'utm_' . $field . '=' . str_replace( array( '%7B', '%7D' ), array( '{', '}' ), rawurlencode( $values[ $field ] ) );
			$params[ 'utm_' . $field ] = $values[ $field ];
			if ( 1 === preg_match( '/\{[^{}]*\}/', $values[ $field ] ) ) {
				$result['notes'][] = 'macro';
			}
		}

		$result['url']   = $base . '?' . implode( '&', $pairs ) . $fragment;
		$result['notes'] = array_values( array_unique( $result['notes'] ) );

		// The classifier sees the landing query a click would carry, with no referrer.
		$channel           = ( new Gf_Channel_Resolver() )->resolve( $params, '', (string) $site_host );
		$result['channel'] = $channel;

		if ( 'Unknown' === $channel ) {
			$result['warnings'][] = 'unknown';
		}
		if ( $this->looks_paid( $values['medium'] ) && ! $this->is_paid_label( $channel ) ) {
			$result['warnings'][] = 'medium_not_paid';
		}

		if ( '' !== $site_host && ! $this->same_site( (string) wp_parse_url( $values['url'], PHP_URL_HOST ), (string) $site_host ) ) {
			$result['notes'][] = 'other_host';
		}

		return $result;
	}

	/**
	 * Why a landing URL is refused, or '' when it is usable.
	 *
	 * @param string $url Trimmed landing URL.
	 * @return string `invalid`, `scheme` or `credentials`.
	 */
	private function url_error( $url ) {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || empty( $parts['scheme'] ) || 1 === preg_match( '/\s/', $url ) ) {
			return 'invalid';
		}
		if ( ! in_array( strtolower( $parts['scheme'] ), array( 'http', 'https' ), true ) ) {
			return 'scheme';
		}
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return 'credentials';
		}
		return '';
	}

	/**
	 * A soft hint, not the classifier's paid-medium list: a medium that reads as paid to a person.
	 *
	 * @param string $medium Lower-cased medium.
	 * @return bool
	 */
	private function looks_paid( $medium ) {
		return 1 === preg_match( '/paid|cpc|ppc|cpm/', $medium );
	}

	/**
	 * Whether a classifier label is an ads label (`* Ads`, `Paid Search`, `Paid Social`, `Display & Video 360`).
	 *
	 * @param string $label Channel label.
	 * @return bool
	 */
	private function is_paid_label( $label ) {
		return 1 === preg_match( '/ Ads$|^Paid |^Display & Video 360$/', $label );
	}

	/**
	 * Whether two hosts are the same site (equal, or one a subdomain of the other, `www.` ignored).
	 *
	 * @param string $a Host.
	 * @param string $b Host.
	 * @return bool
	 */
	private function same_site( $a, $b ) {
		$a = preg_replace( '/^www\./', '', strtolower( $a ) );
		$b = preg_replace( '/^www\./', '', strtolower( $b ) );
		if ( '' === $a || '' === $b || $a === $b ) {
			return true;
		}
		return substr( $a, -strlen( '.' . $b ) ) === '.' . $b || substr( $b, -strlen( '.' . $a ) ) === '.' . $a;
	}

	/**
	 * Lower-case a UTF-8 value.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	private function lower( $value ) {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $value, 'UTF-8' ) : strtolower( $value );
	}

	/**
	 * Cap a value at `MAX_BYTES` without splitting a multibyte character.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	private function cap( $value ) {
		if ( strlen( $value ) <= self::MAX_BYTES ) {
			return $value;
		}
		$capped = substr( $value, 0, self::MAX_BYTES );
		while ( '' !== $capped && 1 !== preg_match( '//u', $capped ) ) {
			$capped = substr( $capped, 0, -1 );
		}
		return $capped;
	}
}
