<?php
/**
 * Touch_Events_Store::build_row() columns added for the Conversions screen (DB v6):
 * intake (set by the receiving route), integration, and landing path.
 *
 * @package ClickTrail
 */

require_once dirname( __DIR__, 2 ) . '/includes/database/class-installer.php';
require_once dirname( __DIR__, 2 ) . '/includes/database/class-touch-events-store.php';

use CLICUTCL\Database\Touch_Events_Store;
use PHPUnit\Framework\TestCase;

/**
 * Class TouchEventsConversionFieldsTest
 */
final class TouchEventsConversionFieldsTest extends TestCase {

	private function event( array $overrides = array() ): array {
		return array_merge(
			array(
				'event_name'  => 'form_submission',
				'event_id'    => 'form_1',
				'timestamp'   => 1_700_000_000,
				'source'      => 'server',
				'form'        => array(),
				'commerce'    => array(),
				'attribution' => array(),
				'identity'    => array(),
				'meta'        => array(),
			),
			$overrides
		);
	}

	public function test_intake_is_recorded_from_the_caller_not_the_payload(): void {
		$row = Touch_Events_Store::build_row( $this->event( array( 'source' => 'server' ) ), true, 1, 'browser' );
		$this->assertSame( 'browser', $row['intake'], 'A browser payload claiming source=server is still a browser intake' );
	}

	public function test_unknown_or_missing_intake_is_unknown(): void {
		$this->assertSame( 'unknown', Touch_Events_Store::build_row( $this->event(), true, 1 )['intake'] );
		$this->assertSame( 'unknown', Touch_Events_Store::build_row( $this->event(), true, 1, 'trusted-please' )['intake'] );
		$this->assertSame( 'server', Touch_Events_Store::build_row( $this->event(), true, 1, 'server' )['intake'] );
	}

	public function test_integration_comes_from_the_form_platform(): void {
		$row = Touch_Events_Store::build_row( $this->event( array( 'form' => array( 'platform' => 'contact-form-7' ) ) ), true, 1, 'server' );
		$this->assertSame( 'contact-form-7', $row['integration'] );
	}

	public function test_integration_comes_from_commerce_meta_platform(): void {
		$row = Touch_Events_Store::build_row( $this->event( array( 'event_name' => 'purchase', 'meta' => array( 'platform' => 'woocommerce' ) ) ), true, 1, 'server' );
		$this->assertSame( 'woocommerce', $row['integration'] );
	}

	public function test_caller_supplied_integration_wins(): void {
		$row = Touch_Events_Store::build_row( $this->event( array( 'form' => array( 'platform' => 'x' ) ) ), true, 1, 'webhook', 'calendly' );
		$this->assertSame( 'calendly', $row['integration'] );
	}

	public function test_no_integration_is_null(): void {
		$this->assertNull( Touch_Events_Store::build_row( $this->event(), true, 1, 'server' )['integration'] );
	}

	public function test_landing_path_keeps_only_the_path(): void {
		$row = Touch_Events_Store::build_row(
			$this->event( array( 'attribution' => array( 'lt_landing_page' => 'https://example.com/offer/?email=a@b.c&token=xyz#top' ) ) ),
			true,
			1,
			'server'
		);
		$this->assertSame( '/offer/', $row['landing_path'], 'Query strings and fragments (emails, tokens) are never stored' );
	}

	public function test_landing_path_prefers_last_touch_and_reads_nested_shape(): void {
		$attribution = array(
			'first_touch' => array( 'landing_page' => 'https://example.com/first' ),
			'last_touch'  => array( 'landing_page' => 'https://example.com/last?utm_source=x' ),
		);
		$this->assertSame( '/last', Touch_Events_Store::landing_path( $attribution ) );
		$this->assertSame( '/first', Touch_Events_Store::landing_path( array( 'ft_landing_page' => 'https://example.com/first' ) ) );
	}

	public function test_unusable_landing_values_are_null(): void {
		$this->assertNull( Touch_Events_Store::landing_path( array() ) );
		$this->assertNull( Touch_Events_Store::landing_path( array( 'lt_landing_page' => 'javascript:alert(1)' ) ) );
		$this->assertNull( Touch_Events_Store::landing_path( array( 'lt_landing_page' => array( 'x' ) ) ) );
	}

	public function test_landing_path_is_capped(): void {
		$path = Touch_Events_Store::landing_path( array( 'lt_landing_page' => 'https://example.com/' . str_repeat( 'a', 400 ) ) );
		$this->assertSame( 255, strlen( (string) $path ) );
	}

	public function test_consent_denied_still_writes_nothing(): void {
		$this->assertNull( Touch_Events_Store::build_row( $this->event(), false, 1, 'server', 'woocommerce' ) );
	}

	public function test_trusted_write_replaces_a_browser_row_with_the_same_key(): void {
		$row    = Touch_Events_Store::build_row( $this->event(), true, 1, 'server', 'ultimate-member' );
		$clause = Touch_Events_Store::on_duplicate_clause( array_keys( $row ) );
		$upgrade = "intake = 'browser' AND VALUES(intake) IN ('server','webhook')";
		$this->assertStringContainsString( "integration = IF({$upgrade}, VALUES(integration), integration)", $clause );
		$this->assertStringContainsString( "touch_campaign = IF({$upgrade}, VALUES(touch_campaign), touch_campaign)", $clause );
		// intake is assigned last so every earlier condition reads the stored value.
		$this->assertStringEndsWith( "intake = IF({$upgrade}, VALUES(intake), intake)", $clause );
		$this->assertStringNotContainsString( 'event_key =', $clause );
		$this->assertStringNotContainsString( 'blog_id =', $clause );
	}

	public function test_rows_without_intake_keep_the_first_write(): void {
		$this->assertSame( 'id = id', Touch_Events_Store::on_duplicate_clause( array( 'blog_id', 'event_key', 'event_name' ) ) );
	}
}
