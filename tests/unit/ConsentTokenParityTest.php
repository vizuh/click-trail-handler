<?php
/**
 * Consent cookie values, PHP side of the shared fixture.
 *
 * tools/qa/consent-token.test.js runs the same cases through the three browser readers.
 *
 * @package ClickTrail
 */

declare(strict_types=1);

require_once dirname( __DIR__, 2 ) . '/includes/Consent/class-decision-v1.php';
require_once dirname( __DIR__, 2 ) . '/includes/Consent/class-resolver-v1.php';
require_once dirname( __DIR__, 2 ) . '/includes/Consent/class-snapshot-v1.php';
require_once dirname( __DIR__, 2 ) . '/includes/Core/class-attribution-provider.php';
require_once dirname( __DIR__, 2 ) . '/includes/server-side/class-consent.php';

use CLICUTCL\Core\Attribution_Provider;
use CLICUTCL\Modules\Consent_Mode\Consent_Mode_Settings;
use CLICUTCL\Server_Side\Consent;
use PHPUnit\Framework\TestCase;

/**
 * Class ConsentTokenParityTest
 *
 * The `Consent_Mode_Settings` stub is loaded in setUp, in separate processes, so it never leaks into
 * tests that expect the class absent.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class ConsentTokenParityTest extends TestCase {

	protected function setUp(): void {
		require_once dirname( __DIR__ ) . '/helpers/consent-mode-settings-stub.php';
		$_COOKIE = array();
		$GLOBALS['clicktrail_test_consent_mode_enabled'] = true;
		$GLOBALS['clicktrail_test_consent_required']     = true;
	}

	protected function tearDown(): void {
		$_COOKIE = array();
		unset( $GLOBALS['clicktrail_test_consent_mode_enabled'], $GLOBALS['clicktrail_test_consent_required'] );
	}

	/**
	 * Cases from tests/fixtures/consent-token/cases.json.
	 *
	 * @return array<string, array{0: string, 1: array}>
	 */
	public function cases(): array {
		$fixture = json_decode( (string) file_get_contents( dirname( __DIR__ ) . '/fixtures/consent-token/cases.json' ), true, 512, JSON_THROW_ON_ERROR );
		$rows    = array();
		foreach ( $fixture['cases'] as $case ) {
			$rows[ $case['id'] ] = array( $case['value'], $case );
		}
		foreach ( $fixture['never_granted'] as $case ) {
			$rows[ $case['id'] ] = array( $case['value'], array() );
		}
		return $rows;
	}

	/**
	 * @dataProvider cases
	 *
	 * @param string $value Decoded cookie value.
	 * @param array  $case  Fixture case; empty for a value that only must not grant.
	 */
	public function test_server_readers_match_fixture( string $value, array $case ): void {
		$_COOKIE[ ( new Consent_Mode_Settings() )->get_cookie_name() ] = $value;

		$expected = $case['expected'] ?? 'none';
		$this->assertSame( 'granted' === $expected, Consent::marketing_allowed(), 'marketing_allowed()' );
		$this->assertSame( 'granted' === $expected, Attribution_Provider::should_populate(), 'should_populate()' );

		if ( array() === $case ) {
			return;
		}

		$state = 'none' === $expected ? array() : array(
			'marketing' => 'granted' === $expected,
			'analytics' => $case['analytics'] ?? 'granted' === $expected,
		);
		$this->assertSame( $state, Consent::get_state(), 'get_state()' );
	}

	public function test_a_denied_zero_is_not_overridden_by_the_bridge_cookie(): void {
		$_COOKIE[ ( new Consent_Mode_Settings() )->get_cookie_name() ] = '0';
		$_COOKIE['ct_consent_state'] = '{"marketing":true,"analytics":true}';

		$this->assertFalse( Consent::marketing_allowed() );
	}
}
