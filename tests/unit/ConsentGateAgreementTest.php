<?php
/**
 * The attribution gate and the consent decision read the same cookies the same way.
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
use CLICUTCL\Server_Side\Consent;
use PHPUnit\Framework\TestCase;

/**
 * Class ConsentGateAgreementTest
 *
 * The `Consent_Mode_Settings` stub is loaded in setUp, in separate processes, so it never leaks into
 * tests that expect the class absent.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class ConsentGateAgreementTest extends TestCase {

	protected function setUp(): void {
		require_once dirname( __DIR__ ) . '/helpers/consent-mode-settings-stub.php';
		$_COOKIE = array();
	}

	protected function tearDown(): void {
		$_COOKIE = array();
		unset( $GLOBALS['clicktrail_test_consent_mode_enabled'], $GLOBALS['clicktrail_test_consent_required'] );
	}

	/**
	 * Banner cookie, bridge cookie, and the decision when consent is required.
	 *
	 * @return array<string, array{0: ?string, 1: ?string, 2: bool}>
	 */
	public function cells(): array {
		$state = static fn( bool $granted, string $source ): string => (string) json_encode( array( 'marketing' => $granted, 'analytics' => $granted, 'source' => $source ) );
		$grant = $state( true, 'cookiebot' );
		$deny  = $state( false, 'cookiebot' );

		return array(
			'nothing recorded'                 => array( null, null, false ),
			'external CMP grant'               => array( null, $grant, true ),
			'external CMP denial'              => array( null, $deny, false ),
			'unreadable banner, CMP grant'     => array( 'garbage', $grant, true ),
			'unreadable banner, CMP denial'    => array( 'garbage', $deny, false ),
			'banner grant'                     => array( '{"marketing":true}', null, true ),
			'banner grant token'               => array( 'granted', null, true ),
			'banner denial, CMP grant'         => array( '{"marketing":false}', $grant, false ),
			'banner denial token, CMP grant'   => array( 'denied', $grant, false ),
			'banner denial token 0, CMP grant' => array( '0', $grant, false ),
			'banner grant, CMP denial'         => array( '{"marketing":true}', $deny, false ),
			'banner grant, default denial'     => array( '{"marketing":true}', $state( false, 'timeout-fallback-denied' ), true ),
			'banner grant, default grant'      => array( '{"marketing":true}', $state( true, 'mode-default-granted' ), true ),
			'CMP grant from another tab'       => array( null, $state( true, 'storage:cookiebot' ), true ),
			'default grant from another tab'   => array( null, $state( true, 'storage:timeout-fallback-granted' ), false ),
			'default grant, prefix twice'      => array( null, $state( true, 'storage:storage:mode-default-granted' ), false ),
			'grant without a source'           => array( null, '{"marketing":true,"analytics":true}', false ),
			'grant as a plain token'           => array( null, 'granted', false ),
			'grant restored without a source'  => array( null, $state( true, 'server-cookie' ), false ),
			'possible gtag default grant'      => array( null, $state( true, 'gcm-datalayer' ), false ),
			'gtag update grant'                => array( null, $state( true, 'gcm-datalayer-update' ), true ),
			'source that is not a string'      => array( null, '{"marketing":true,"source":["cookiebot"]}', false ),
			'default grant after timeout'      => array( null, $state( true, 'timeout-fallback-granted' ), false ),
			'default grant from mode'          => array( null, $state( true, 'mode-default-granted' ), false ),
			'default grant, unreadable banner' => array( 'garbage', $state( true, 'timeout-fallback-granted' ), false ),
			'default denial after timeout'     => array( null, $state( false, 'timeout-fallback-denied' ), false ),
		);
	}

	/**
	 * @dataProvider cells
	 *
	 * @param string|null $banner   Banner cookie.
	 * @param string|null $bridge   `ct_consent_state` cookie.
	 * @param bool        $expected Decision when consent is required.
	 */
	public function test_gate_and_decision_agree( ?string $banner, ?string $bridge, bool $expected ): void {
		foreach ( array( array( false, false ), array( true, false ), array( true, true ) ) as list( $enabled, $required ) ) {
			$GLOBALS['clicktrail_test_consent_mode_enabled'] = $enabled;
			$GLOBALS['clicktrail_test_consent_required']     = $required;
			$_COOKIE = array_filter(
				array(
					'production_consent' => $banner,
					'ct_consent_state'   => $bridge,
				),
				'is_string'
			);

			$decision = $required ? $expected : true;
			$this->assertSame( $decision, Consent::marketing_allowed(), 'marketing_allowed()' );
			$this->assertSame( $decision, Attribution_Provider::should_populate(), 'should_populate()' );
		}
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public function default_grants(): array {
		return array(
			'timeout'     => array( 'timeout-fallback-granted' ),
			'mode'        => array( 'mode-default-granted' ),
			'another tab' => array( 'storage:timeout-fallback-granted' ),
		);
	}

	/**
	 * @dataProvider default_grants
	 *
	 * @param string $source Cookie source.
	 */
	public function test_a_default_grant_is_a_state_only_where_consent_is_not_required( string $source ): void {
		$_COOKIE['ct_consent_state'] = (string) json_encode( array( 'marketing' => true, 'analytics' => true, 'source' => $source ) );
		$GLOBALS['clicktrail_test_consent_mode_enabled'] = true;

		$GLOBALS['clicktrail_test_consent_required'] = false;
		$this->assertSame( array( 'marketing' => true, 'analytics' => true ), Consent::get_state() );

		$GLOBALS['clicktrail_test_consent_required'] = true;
		$this->assertSame( array(), Consent::get_state() );
	}

	/**
	 * A CMP decision with marketing on and analytics off, beside an old Accept in the banner cookie.
	 */
	public function test_analytics_refused_by_the_cmp_stays_off_beside_a_banner_grant(): void {
		$GLOBALS['clicktrail_test_consent_mode_enabled'] = true;
		foreach ( array( true, false ) as $required ) {
			$GLOBALS['clicktrail_test_consent_required'] = $required;
			foreach ( array( '{"marketing":true,"analytics":true}', 'granted' ) as $banner ) {
				$_COOKIE = array(
					'production_consent' => $banner,
					'ct_consent_state'   => '{"marketing":true,"analytics":false,"source":"cookiebot"}',
				);
				$this->assertSame( array( 'marketing' => true, 'analytics' => false ), Consent::get_state(), $banner );
			}
		}

		// A default is no decision: the banner's answer stands.
		$_COOKIE['ct_consent_state'] = '{"marketing":false,"analytics":false,"source":"timeout-fallback-denied"}';
		$this->assertSame( array( 'marketing' => true, 'analytics' => true ), Consent::get_state() );
	}

	public function test_an_array_cookie_is_no_state(): void {
		$GLOBALS['clicktrail_test_consent_mode_enabled'] = true;
		$GLOBALS['clicktrail_test_consent_required']     = true;
		$_COOKIE = array(
			'production_consent' => array( 'x' => '1' ),
			'ct_consent_state'   => array( 'marketing' => '1' ),
		);

		$this->assertSame( array(), Consent::get_state() );
		$this->assertFalse( Attribution_Provider::should_populate() );
	}

	/**
	 * A `clicutcl_request_country_code` filter can read consent while the requirement is being worked out.
	 */
	public function test_a_requirement_filter_that_reads_consent_ends_and_fails_closed(): void {
		$seen  = array();
		$calls = 0;
		$GLOBALS['clicktrail_test_consent_mode_enabled'] = true;
		$GLOBALS['clicktrail_test_consent_required']     = static function () use ( &$seen, &$calls ): bool {
			if ( ++$calls > 5 ) {
				throw new RuntimeException( 'The requirement asks for itself without end.' );
			}
			$seen[] = Consent::marketing_allowed();
			return false;
		};
		$_COOKIE['ct_consent_state'] = '{"marketing":true,"analytics":true,"source":"mode-default-granted"}';

		$this->assertTrue( Consent::has_state(), 'The outer answer still follows the filter: consent is not required.' );
		$this->assertSame( array( false ), $seen, 'The filter itself sees consent as required.' );

		// The guard is released, and the next question is answered afresh.
		$GLOBALS['clicktrail_test_consent_required'] = true;
		$this->assertFalse( Consent::has_state() );
		$GLOBALS['clicktrail_test_consent_required'] = static function (): bool {
			throw new RuntimeException( 'filter failed' );
		};
		try {
			Consent::is_required();
			$this->fail( 'The exception must reach the caller.' );
		} catch ( RuntimeException $e ) {
			$GLOBALS['clicktrail_test_consent_required'] = false;
			$this->assertFalse( Consent::is_required(), 'An exception releases the guard too.' );
		}
	}

	/**
	 * The browser and the server must sort sources the same way.
	 */
	public function test_source_lists_match_the_bridge(): void {
		$script = (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/js/clicutcl-consent-bridge.js' );
		foreach ( array( 'DEFAULT_SOURCES', 'UNVERIFIED_SOURCES' ) as $name ) {
			$this->assertSame( 1, preg_match( "/var {$name} = \\[(.*?)\\];/", $script, $match ), $name );
			$this->assertSame( ( new ReflectionClassConstant( Consent::class, $name ) )->getValue(), array_map( static fn( string $item ): string => trim( $item, " '" ), explode( ',', $match[1] ) ), $name );
		}
	}

	public function test_payload_is_stored_after_an_external_cmp_grant(): void {
		$GLOBALS['clicktrail_test_consent_mode_enabled'] = true;
		$GLOBALS['clicktrail_test_consent_required']     = true;
		$_COOKIE = array(
			'ct_consent_state' => '{"marketing":true,"analytics":true,"source":"cookiebot"}',
			'attribution'      => '{"lt_source":"google","lt_gclid":"GCL1"}',
		);

		$this->assertSame( 'GCL1', Attribution_Provider::get_payload()['lt_gclid'] ?? null );
	}
}
