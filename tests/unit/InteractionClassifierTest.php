<?php
/**
 * Interaction_Classifier (spec 045): ceiling rules for interaction type and conversion origin.
 *
 * Every case in tests/fixtures/interaction-provenance/cases.json runs through classify(); the
 * expectations there were written from the rule tables in specs/045-agentic-attribution-dimensions/plan.md,
 * not from running the code. The registry cross-checks read source text (as
 * FormPlatformRegistryContractTest does) because the form manager, Ultimate Member and the tracking
 * controller need a WordPress runtime to load.
 *
 * @package ClickTrail
 */

declare(strict_types=1);

require_once dirname( __DIR__, 2 ) . '/includes/tracking/class-interaction-classifier.php';

use CLICUTCL\Tracking\Interaction_Classifier;
use PHPUnit\Framework\TestCase;

/**
 * Class InteractionClassifierTest
 */
final class InteractionClassifierTest extends TestCase {

	private const FIXTURE = __DIR__ . '/../fixtures/interaction-provenance/cases.json';

	private const ROOT = __DIR__ . '/../..';

	/**
	 * Groups the plan's "Required cases" table names; each needs at least one case.
	 */
	private const REQUIRED_GROUPS = array( 'defaults', 'declared', 'ceiling', 'user agent', 'referrer', 'webhook', 'lifecycle', 'forms', 'commerce' );

	/**
	 * Fixture cases.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private static function cases(): array {
		$cases = json_decode( (string) file_get_contents( self::FIXTURE ), true );
		self::assertIsArray( $cases );
		return $cases;
	}

	/**
	 * @return array<string,array{array<string,mixed>}>
	 */
	public static function caseProvider(): array {
		$out = array();
		foreach ( self::cases() as $case ) {
			$out[ $case['group'] . ': ' . $case['name'] ] = array( $case );
		}
		return $out;
	}

	/**
	 * @dataProvider caseProvider
	 *
	 * @param array<string,mixed> $fixture_case One fixture case.
	 */
	public function test_fixture_case( array $fixture_case ): void {
		$result = Interaction_Classifier::classify( $fixture_case['event'], $fixture_case['intake'], $fixture_case['integration'], $fixture_case['signals'] );

		$this->assertSame( $fixture_case['expect'], $result );
	}

	public function test_fixture_names_are_unique_and_expectations_are_enum_members(): void {
		$names = array();
		foreach ( self::cases() as $case ) {
			$this->assertSame( array( 'name', 'group', 'event', 'intake', 'integration', 'signals', 'expect' ), array_keys( $case ) );
			$names[] = $case['name'];
			$expect  = $case['expect'];
			$this->assertSame( Interaction_Classifier::COLUMNS, array_keys( $expect ), $case['name'] );
			$this->assertContains( $expect['interaction_type'], Interaction_Classifier::INTERACTION_TYPES, $case['name'] );
			$this->assertContains( $expect['conversion_origin'], Interaction_Classifier::CONVERSION_ORIGINS, $case['name'] );
			$this->assertContains( $expect['interaction_provenance'], Interaction_Classifier::PROVENANCES, $case['name'] );
			$this->assertContains( $expect['conversion_origin_provenance'], Interaction_Classifier::PROVENANCES, $case['name'] );
			$this->assertSame( 'unknown' === $expect['interaction_type'], 'unknown' === $expect['interaction_provenance'], $case['name'] );
			$this->assertSame( 'unknown' === $expect['conversion_origin'], 'unknown' === $expect['conversion_origin_provenance'], $case['name'] );
		}
		$this->assertSame( count( $names ), count( array_unique( $names ) ) );
	}

	public function test_every_required_group_has_a_case(): void {
		$groups = array_unique( array_column( self::cases(), 'group' ) );
		foreach ( self::REQUIRED_GROUPS as $group ) {
			$this->assertContains( $group, $groups );
		}
		$this->assertSame( array(), array_values( array_diff( $groups, self::REQUIRED_GROUPS ) ), 'Every case belongs to a named group.' );
	}

	public function test_fixture_covers_every_form_integration_on_server_and_browser(): void {
		foreach ( Interaction_Classifier::FORM_INTEGRATIONS as $key ) {
			$intakes = array();
			foreach ( self::cases() as $case ) {
				if ( 'forms' === $case['group'] && $key === $case['integration'] ) {
					$intakes[] = $case['intake'];
				}
			}
			$this->assertContains( 'server', $intakes, $key );
			$this->assertContains( 'browser', $intakes, $key );
		}
	}

	public function test_no_browser_or_unknown_case_rises_above_declared_except_through_the_listed_signal(): void {
		$checked = 0;
		foreach ( self::cases() as $case ) {
			if ( ! in_array( $case['intake'], array( 'browser', 'unknown' ), true ) ) {
				continue;
			}
			++$checked;
			$result = Interaction_Classifier::classify( $case['event'], $case['intake'], $case['integration'], $case['signals'] );
			$this->assertNotSame( 'verified', $result['interaction_provenance'], $case['name'] );
			$this->assertNotSame( 'verified', $result['conversion_origin_provenance'], $case['name'] );
			$this->assertNotSame( 'observed', $result['conversion_origin_provenance'], $case['name'] );
			if ( 'observed' === $result['interaction_provenance'] ) {
				$this->assertSame( 'browser', $case['intake'], $case['name'] );
				$this->assertTrue( $case['signals']['listed_automation_ua'] ?? false, $case['name'] );
				$this->assertSame( 'browser_agent', $result['interaction_type'], $case['name'] );
			}
		}
		$this->assertGreaterThan( 20, $checked );
	}

	public function test_human_browser_is_never_more_than_declared(): void {
		foreach ( self::cases() as $case ) {
			$result = Interaction_Classifier::classify( $case['event'], $case['intake'], $case['integration'], $case['signals'] );
			if ( 'human_browser' === $result['interaction_type'] ) {
				$this->assertSame( 'declared', $result['interaction_provenance'], $case['name'] );
			}
		}
	}

	public function test_the_classifier_reads_no_acquisition_or_referrer_field(): void {
		foreach ( self::cases() as $case ) {
			$event = $case['event'];
			unset( $event['attribution'], $event['page'], $event['source'], $event['identity'], $event['consent'] );
			$this->assertSame(
				Interaction_Classifier::classify( $case['event'], $case['intake'], $case['integration'], $case['signals'] ),
				Interaction_Classifier::classify( $event, $case['intake'], $case['integration'], $case['signals'] ),
				$case['name']
			);
		}
	}

	public function test_non_array_inputs_return_four_enum_strings(): void {
		$result = Interaction_Classifier::classify(
			array(
				'event_name' => array( 'purchase' ),
				'meta'       => array(
					'interaction_type'  => new stdClass(),
					'conversion_origin' => 3.5,
					'created_via'       => null,
				),
			),
			'',
			''
		);

		$this->assertSame(
			array(
				'interaction_type'             => 'unknown',
				'interaction_provenance'       => 'unknown',
				'conversion_origin'            => 'unknown',
				'conversion_origin_provenance' => 'unknown',
			),
			$result
		);
	}

	public function test_form_integrations_equal_the_form_platform_keys_plus_ultimate_member(): void {
		$manager = (string) file_get_contents( self::ROOT . '/includes/integrations/class-form-integration-manager.php' );
		$this->assertSame( 1, preg_match( '/const PLATFORM_KEYS = array\((.*?)\);/s', $manager, $block ) );
		preg_match_all( "/=>\s*'([a-z0-9_\-]+)'/", $block[1], $platforms );

		$um = (string) file_get_contents( self::ROOT . '/includes/integrations/class-ultimate-member.php' );
		$this->assertSame( 1, preg_match( "/public const PLATFORM = '([a-z0-9_\-]+)';/", $um, $um_platform ) );

		$expected = array_merge( $platforms[1], array( $um_platform[1] ) );
		$this->assertCount( 13, $platforms[1] );
		$this->assertEqualsCanonicalizing( $expected, Interaction_Classifier::FORM_INTEGRATIONS );
		$this->assertSame( count( $expected ), count( Interaction_Classifier::FORM_INTEGRATIONS ) );
	}

	public function test_webhook_origins_are_providers_of_the_signed_webhook_route(): void {
		$controller = (string) file_get_contents( self::ROOT . '/includes/api/class-tracking-controller.php' );
		$this->assertSame( 1, preg_match( '/function provider_adapter\(.*?\n\t}\n/s', $controller, $method ) );
		preg_match_all( "/case '([a-z0-9_\-]+)':/", $method[0], $providers );

		$this->assertNotEmpty( $providers[1] );
		foreach ( array_keys( Interaction_Classifier::WEBHOOK_ORIGINS ) as $provider ) {
			$this->assertContains( $provider, $providers[1] );
		}
		$this->assertArrayNotHasKey( 'hubspot', Interaction_Classifier::WEBHOOK_ORIGINS, 'HubSpot events carry no evidence of a form (spec 045 edge cases).' );
	}

	/**
	 * @return array<string,array{array<string,mixed>,array<string,string>}>
	 */
	public static function fromRowProvider(): array {
		$valid = array(
			'interaction_type'             => 'browser_agent',
			'interaction_provenance'       => 'observed',
			'conversion_origin'            => 'web_form',
			'conversion_origin_provenance' => 'verified',
		);
		$both_unknown = array(
			'interaction_type'             => 'unknown',
			'interaction_provenance'       => 'unknown',
			'conversion_origin'            => 'unknown',
			'conversion_origin_provenance' => 'unknown',
		);
		$origin_unknown = array_merge(
			$valid,
			array(
				'conversion_origin'            => 'unknown',
				'conversion_origin_provenance' => 'unknown',
			)
		);
		$interaction_unknown = array_merge(
			$valid,
			array(
				'interaction_type'       => 'unknown',
				'interaction_provenance' => 'unknown',
			)
		);

		return array(
			'valid row passes through'                 => array( array_merge( array( 'id' => '9', 'event_name' => 'lead' ), $valid ), $valid ),
			'empty row'                                => array( array(), $both_unknown ),
			'null values'                              => array( array_fill_keys( Interaction_Classifier::COLUMNS, null ), $both_unknown ),
			'missing interaction provenance'           => array( array_diff_key( $valid, array( 'interaction_provenance' => 1 ) ), $interaction_unknown ),
			'non-enum origin value'                    => array( array_merge( $valid, array( 'conversion_origin' => 'crawler' ) ), $origin_unknown ),
			'non-enum provenance'                      => array( array_merge( $valid, array( 'interaction_provenance' => 'authenticated' ) ), $interaction_unknown ),
			'value set with provenance unknown'        => array( array_merge( $valid, array( 'interaction_provenance' => 'unknown' ) ), $interaction_unknown ),
			'unknown value with provenance verified'   => array( array_merge( $valid, array( 'conversion_origin' => 'unknown' ) ), $origin_unknown ),
			'capitals are not normalised on read'      => array( array_merge( $valid, array( 'interaction_type' => 'Browser_Agent' ) ), $interaction_unknown ),
			'non-string value'                         => array( array_merge( $valid, array( 'conversion_origin' => array( 'web_form' ) ) ), $origin_unknown ),
		);
	}

	/**
	 * @dataProvider fromRowProvider
	 *
	 * @param array<string,mixed>  $row      Stored row.
	 * @param array<string,string> $expected Clamped classification.
	 */
	public function test_from_row_clamps_each_dimension( array $row, array $expected ): void {
		$this->assertSame( $expected, Interaction_Classifier::from_row( $row ) );
	}

	public function test_from_row_accepts_every_classify_result_unchanged(): void {
		foreach ( self::cases() as $case ) {
			$result = Interaction_Classifier::classify( $case['event'], $case['intake'], $case['integration'], $case['signals'] );
			$this->assertSame( $result, Interaction_Classifier::from_row( $result ), $case['name'] );
		}
	}

	public function test_the_class_is_pure(): void {
		$source = (string) file_get_contents( self::ROOT . '/includes/tracking/class-interaction-classifier.php' );
		$code   = preg_replace( '#/\*.*?\*/|//[^\n]*#s', '', $source );

		foreach ( array( '$_SERVER', '$_GET', '$_POST', '$_COOKIE', '$_REQUEST', 'get_option', 'get_transient', 'apply_filters', 'do_action', '$wpdb', 'time(', 'date(', 'wp_remote_', 'use CLICUTCL' ) as $forbidden ) {
			$this->assertStringNotContainsString( $forbidden, (string) $code, $forbidden );
		}
		$this->assertStringContainsString( 'final class Interaction_Classifier', $source );
	}

	public function test_docblock_carries_the_verified_and_browser_agent_definitions(): void {
		$source = preg_replace( '/\s*\n\s*\*\s*/', ' ', (string) file_get_contents( self::ROOT . '/includes/tracking/class-interaction-classifier.php' ) );

		$this->assertStringContainsString( "the value follows from a server-side fact the client cannot set (a signed webhook, the lifecycle token, a form plugin's server-side hook, `created_via`); it does not mean the sender was authenticated, except for webhook and lifecycle intakes.", (string) $source );
		$this->assertStringContainsString( '`browser_agent` means an automated client that requests the site\'s pages, including crawlers and link previewers.', (string) $source );
	}
}
