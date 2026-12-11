<?php
/**
 * Redaction (spec 040 FR-014 to FR-017, SEC-002, SC-003; plan.md "Redactor rules").
 *
 * @package ClickTrail
 */

declare(strict_types=1);

use CLICUTCL\Services\Redactor;
use PHPUnit\Framework\TestCase;

/**
 * Class ServicesRedactionTest
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class ServicesRedactionTest extends TestCase {

	protected function setUp(): void {
		require_once dirname( __DIR__ ) . '/helpers/services-doubles.php';
		Services_Test::reset();
	}

	// ----- host() -----

	/**
	 * @return array<string,array{0:string,1:string}>
	 */
	public function host_cases(): array {
		return array(
			'path and query'     => array( 'https://collect.example.test/path?key=SECRET-MARKER-3', 'collect.example.test' ),
			'credentials, port'  => array( 'https://user:pass@Collect.Example.TEST:8443/g/collect', 'collect.example.test' ),
			'ipv6 literal'       => array( 'https://[2001:db8::1]:443/x', '[2001:db8::1]' ),
			'no scheme'          => array( 'collect.example.test/path', '' ),
			'malformed'          => array( 'http:///x', '' ),
			'space in host'      => array( 'https://exa mple.test/x', '' ),
			'empty'              => array( '', '' ),
		);
	}

	/**
	 * @dataProvider host_cases
	 */
	public function test_host_keeps_only_the_host( string $url, string $expected ): void {
		$this->assertSame( $expected, Redactor::host( $url ) );
	}

	// ----- error_text() -----

	/**
	 * @return array<string,array{0:string,1:string}>
	 */
	public function error_text_cases(): array {
		return array(
			'url, query, e-mail'  => array( 'HTTP 401 from https://collect.example.test/g/collect?api_secret=SECRET-MARKER-4 for jane@example.test', 'HTTP 401 from [redacted] for [redacted]' ),
			'bare query string'   => array( 'bad query ?key=value&other=thing and a=1&b=2', 'bad query [redacted] and [redacted]' ),
			'percent-encoded @'   => array( 'user jane%40example.test', 'user [redacted]' ),
			'token run'           => array( 'token abcdefghijklmnopqrstuvwxyz0123 used', 'token [redacted] used' ),
			'markup'              => array( '<b>Bold</b> error<script>x()</script>', 'Bold error' ),
			'ipv4 keeps the port' => array( 'cURL error 7: Failed to connect to 203.0.113.5 port 443', 'cURL error 7: Failed to connect to [redacted] port 443' ),
			'ipv6'                => array( 'connect to 2001:db8::8a2e:370:7334 failed; also fe80::1', 'connect to [redacted] failed; also [redacted]' ),
			'unix path'           => array( 'require(): Failed opening /home/site/public_html/wp-content/x.php', 'require(): Failed opening [redacted]' ),
			'windows path'        => array( 'Include failed: C:\\inetpub\\wwwroot\\wp-config.php not found', 'Include failed: [redacted] not found' ),
			'quoted substring'    => array( "Duplicate entry 'jane@example.test' for key 'email'", "Duplicate entry [redacted] for key 'email'" ),
			'phone-like runs'     => array( 'Call +1 (555) 010-9999 or 555.010.9999', 'Call [redacted] or [redacted]' ),
			'class names survive' => array( 'Call to undefined method Foo::bar()', 'Call to undefined method Foo::bar()' ),
		);
	}

	/**
	 * @dataProvider error_text_cases
	 */
	public function test_error_text_redacts_sensitive_runs( string $input, string $expected ): void {
		$this->assertSame( $expected, Redactor::error_text( $input ) );
	}

	public function test_error_text_is_bounded_to_200_characters_multibyte_safe(): void {
		$out = Redactor::error_text( str_repeat( 'é', 250 ) );

		$this->assertSame( 200, mb_strlen( $out ) );
		$this->assertSame( 1, preg_match( '//u', $out ) );
		$this->assertLessThanOrEqual( 50, mb_strlen( Redactor::error_text( str_repeat( 'x ', 100 ), 50 ) ) );
	}

	// ----- text() -----

	/**
	 * @return array<string,array{0:string,1:string}>
	 */
	public function text_cases(): array {
		return array(
			'tags'                => array( '<script>alert(1)</script><b>hi</b>  there', 'hi there' ),
			'C0 and C1 controls'  => array( "x\x01y\x7Fz\u{0085}w", 'xyz w' ),
			'bidi override'       => array( "cpc\u{202E}lave", 'cpclave' ),
			'isolates, zero-width' => array( "a\u{2066}b\u{200B}c\u{FEFF}d\u{2069}", 'abcd' ),
			'whitespace collapse' => array( "  spring\t\tsale \n 2026 ", 'spring sale 2026' ),
			'e-mail'              => array( 'jane@example.test', '[redacted]' ),
			'encoded e-mail'      => array( 'jane%40example.test', '[redacted]' ),
			'phone with plus'     => array( '+1 555 010 9999', '[redacted]' ),
			'phone with parens'   => array( '(555) 010-9999', '[redacted]' ),
			'hex token'           => array( 'd41d8cd98f00b204e9800998ecf8427e0123abcd', '[redacted]' ),
			'slug kept'           => array( 'black-friday-2026-retargeting', 'black-friday-2026-retargeting' ),
			'date kept'           => array( 'newsletter-2026-12-11', 'newsletter-2026-12-11' ),
			'dotted date kept'    => array( '11.12.2026 sale', '11.12.2026 sale' ),
			'campaign id kept'    => array( '21234567890', '21234567890' ),
			'formula is text'     => array( '=HYPERLINK("x")', '=HYPERLINK("x")' ),
		);
	}

	/**
	 * @dataProvider text_cases
	 */
	public function test_text_cleans_and_redacts_untrusted_values( string $input, string $expected ): void {
		$this->assertSame( $expected, Redactor::text( $input ) );
	}

	public function test_text_drops_invalid_utf8_and_non_scalars(): void {
		$this->assertSame( 'abc', Redactor::text( "ab\xffc" ) );
		$this->assertSame( '', Redactor::text( array( 'x' ) ) );
		$this->assertSame( '', Redactor::text( null ) );
	}

	public function test_text_bound_applies_after_redaction_and_never_splits_a_marker(): void {
		$out = Redactor::text( str_repeat( 'a', 120 ) . ' jane@example.test' );

		$this->assertSame( str_repeat( 'a', 120 ), $out, 'the cut would have left "[redac"; the partial marker is dropped' );
		$this->assertSame( str_repeat( 'a', 120 ) . ' [redacted]', Redactor::text( str_repeat( 'a', 120 ) . ' jane@example.test', 131 ) );
		$this->assertSame( 128, mb_strlen( Redactor::text( str_repeat( 'ü', 300 ) ) ) );
		$this->assertSame( 255, mb_strlen( Redactor::text( str_repeat( 'p', 300 ), 255 ) ) );
	}

	// ----- Small helpers -----

	public function test_secret_state(): void {
		$this->assertSame( 'set', Redactor::secret_state( 'SECRET-MARKER-1' ) );
		$this->assertSame( 'set', Redactor::secret_state( '********' ) );
		$this->assertSame( 'unset', Redactor::secret_state( '' ) );
		$this->assertSame( 'unset', Redactor::secret_state( '   ' ) );
		$this->assertSame( 'unset', Redactor::secret_state( null ) );
		$this->assertSame( 'unset', Redactor::secret_state( array() ) );
	}

	public function test_iso_reads_unix_and_mysql_utc(): void {
		$this->assertSame( '2026-12-17T12:00:00Z', Redactor::iso( 1797508800 ) );
		$this->assertSame( '2026-12-17T12:00:00Z', Redactor::iso( '1797508800' ) );
		$this->assertSame( '2026-12-17T12:00:00Z', Redactor::iso( '2026-12-17 12:00:00' ) );
		$this->assertNull( Redactor::iso( '0000-00-00 00:00:00' ) );
		$this->assertNull( Redactor::iso( '2026-02-30 00:00:00' ) );
		$this->assertNull( Redactor::iso( 'yesterday' ) );
		$this->assertNull( Redactor::iso( 0 ) );
		$this->assertNull( Redactor::iso( null ) );
	}

	public function test_enum_falls_back(): void {
		$this->assertSame( 'human_browser', Redactor::enum( 'human_browser', array( 'human_browser', 'unknown' ), 'unknown' ) );
		$this->assertSame( 'unknown', Redactor::enum( 'robot', array( 'human_browser', 'unknown' ), 'unknown' ) );
		$this->assertSame( 'unknown', Redactor::enum( array( 'x' ), array( 'x' ), 'unknown' ) );
	}

	public function test_key_keeps_lowercase_slug_characters(): void {
		$this->assertSame( 'ultimate-member', Redactor::key( 'Ultimate-Member' ) );
		$this->assertSame( 'http_401', Redactor::key( 'HTTP_401 <>' ) );
		$this->assertSame( 'abc', Redactor::key( 'abcdef', 3 ) );
		$this->assertSame( '', Redactor::key( array() ) );
	}

	public function test_pick_keeps_allowed_keys_in_order(): void {
		$this->assertSame(
			array(
				'code'    => 'x',
				'message' => 'y',
			),
			Redactor::pick(
				array(
					'message'  => 'y',
					'endpoint' => 'https://collect.example.test/?k=SECRET',
					'code'     => 'x',
				),
				array( 'code', 'message', 'time' )
			)
		);
	}
}
