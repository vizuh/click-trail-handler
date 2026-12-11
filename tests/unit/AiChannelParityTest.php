<?php
/**
 * AI assistant channel labels, PHP side of the shared fixture (#246).
 *
 * tools/qa/ai-channel.test.js runs the same cases through the browser classifier.
 *
 * @package ClickTrail
 */

declare(strict_types=1);

require_once dirname( __DIR__, 2 ) . '/includes/integrations/forms/class-gf-channel-resolver.php';

use CLICUTCL\Integrations\Forms\Gf_Channel_Resolver;
use PHPUnit\Framework\TestCase;

/**
 * Class AiChannelParityTest
 */
final class AiChannelParityTest extends TestCase {

	/**
	 * Cases from tests/fixtures/ai-channel/cases.json and tests/fixtures/channel-medium/cases.json.
	 *
	 * @return array<string, array{0: array<string,string>, 1: string, 2: string}>
	 */
	public function cases(): array {
		$rows = array();
		// channel-medium (#261): utm_medium cases, also read by UtmLinkBuilderTest.
		foreach ( array( 'ai-channel', 'channel-medium' ) as $name ) {
			$fixture = json_decode( (string) file_get_contents( dirname( __DIR__ ) . '/fixtures/' . $name . '/cases.json' ), true, 512, JSON_THROW_ON_ERROR );
			foreach ( $fixture['cases'] as $case ) {
				$rows[ $case['id'] ] = array( $case['params'], $case['referrer'], $case['expected'] );
			}
		}
		return $rows;
	}

	/**
	 * @dataProvider cases
	 *
	 * @param array<string,string> $params   Landing query parameters, used as the payload.
	 * @param string               $referrer Document referrer.
	 * @param string               $expected Channel label.
	 */
	public function test_resolver_matches_fixture( array $params, string $referrer, string $expected ): void {
		$this->assertSame( $expected, ( new Gf_Channel_Resolver() )->resolve( $params, $referrer, 'shop.example.test' ) );
	}
}
