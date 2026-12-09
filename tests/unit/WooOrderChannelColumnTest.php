<?php
/**
 * Woo orders list channel column and order panel click IDs (#256).
 *
 * @package ClickTrail
 */

declare(strict_types=1);

if ( ! class_exists( 'WC_Order' ) ) {
	// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound
	class WC_Order {
		/** @var array<string,string> */
		public array $meta = array();

		public function get_meta( $key ) {
			return $this->meta[ $key ] ?? '';
		}
	}
}

foreach ( array( 'esc_html', 'esc_url' ) as $clicutcl_fn ) {
	if ( ! function_exists( $clicutcl_fn ) ) {
		eval( 'function ' . $clicutcl_fn . '( $v ) { return htmlspecialchars( (string) $v, ENT_QUOTES ); }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged
	}
}
if ( ! function_exists( 'esc_html__' ) ) {
	function esc_html__( $text, $domain = 'default' ) {
		return htmlspecialchars( $text, ENT_QUOTES );
	}
}

require_once dirname( __DIR__, 2 ) . '/includes/Core/class-attribution-provider.php';
require_once dirname( __DIR__, 2 ) . '/includes/integrations/forms/class-gf-channel-resolver.php';
require_once dirname( __DIR__, 2 ) . '/includes/admin/class-clicutcl-woocommerce-admin.php';

use CLICUTCL\Core\Attribution_Provider;
use PHPUnit\Framework\TestCase;

/**
 * Class WooOrderChannelColumnTest
 */
final class WooOrderChannelColumnTest extends TestCase {

	private function column( array $meta ): string {
		$order       = new WC_Order();
		$order->meta = $meta;
		ob_start();
		( new CLICUTCL_WooCommerce_Admin() )->render_source_column( 'clicutcl_source', $order );
		return (string) ob_get_clean();
	}

	private function panel( array $meta ): string {
		$order       = new WC_Order();
		$order->meta = $meta;
		ob_start();
		( new CLICUTCL_WooCommerce_Admin() )->render_attribution_meta_box( $order );
		return (string) ob_get_clean();
	}

	public function test_gclid_only_order_is_google_ads_not_direct(): void {
		$this->assertSame( 'Google Ads', $this->column( array( '_clicutcl_ft_gclid' => 'abc' ) ) );
	}

	public function test_msclkid_and_oppref_resolve_their_channels(): void {
		$this->assertSame( 'Microsoft Ads', $this->column( array( '_clicutcl_msclkid' => 'm1' ) ) );
		$this->assertSame( 'ChatGPT Ads', $this->column( array( '_clicutcl_ft_oppref' => 'o1' ) ) );
	}

	public function test_no_signal_stays_direct(): void {
		$this->assertStringContainsString( 'Direct', $this->column( array() ) );
	}

	public function test_unclassified_source_medium_keeps_old_display(): void {
		$this->assertSame(
			'newsletter / email',
			$this->column(
				array(
					'_clicutcl_ft_source' => 'newsletter',
					'_clicutcl_ft_medium' => 'email',
				)
			)
		);
	}

	public function test_panel_lists_every_stored_click_id_escaped(): void {
		$html = $this->panel(
			array(
				'_clicutcl_ft_msclkid' => '<b>ms1</b>',
				'_clicutcl_ft_ttclid'  => 'tt1',
				'_clicutcl_ft_gclid'   => 'g1',
			)
		);
		$this->assertStringContainsString( 'Google Click ID:</strong> g1', $html );
		$this->assertStringContainsString( 'msclkid:</strong> &lt;b&gt;ms1&lt;/b&gt;', $html );
		$this->assertStringContainsString( 'ttclid:</strong> tt1', $html );
		$this->assertStringNotContainsString( 'wbraid', $html );
		$this->assertStringNotContainsString( '<b>', $html );
	}

	public function test_panel_lists_paid_markers_with_their_raw_key_escaped(): void {
		$html = $this->panel(
			array(
				'_clicutcl_ft_oppref'         => 'o<1>',
				'_clicutcl_ft_gad_source'     => '1',
				'_clicutcl_ft_gad_campaignid' => '22',
			)
		);
		$this->assertStringContainsString( 'oppref:</strong> o&lt;1&gt;', $html );
		$this->assertStringContainsString( 'gad_source:</strong> 1', $html );
		$this->assertStringContainsString( 'gad_campaignid:</strong> 22', $html );
		$this->assertStringNotContainsString( 'o<1>', $html );
	}

	public function test_first_touch_microsoft_click_beats_a_later_google_click(): void {
		$this->assertSame(
			'Microsoft Ads',
			$this->column(
				array(
					'_clicutcl_ft_source'  => 'bing',
					'_clicutcl_ft_medium'  => 'cpc',
					'_clicutcl_ft_msclkid' => 'm1',
					'_clicutcl_lt_gclid'   => 'g1',
					'_clicutcl_lt_medium'  => 'cpc',
					'_clicutcl_gclid'      => 'g1',
					'_clicutcl_msclkid'    => 'm1',
				)
			)
		);
	}

	public function test_first_touch_source_without_click_id_ignores_later_google_click(): void {
		$this->assertSame(
			'newsletter / email',
			$this->column(
				array(
					'_clicutcl_ft_source' => 'newsletter',
					'_clicutcl_ft_medium' => 'email',
					'_clicutcl_lt_gclid'  => 'g1',
					'_clicutcl_gclid'     => 'g1',
				)
			)
		);
	}

	public function test_first_touch_referrer_without_click_id_ignores_later_google_click(): void {
		$this->assertSame(
			'Bing Organic',
			$this->column(
				array(
					'_clicutcl_ft_referrer' => 'https://www.bing.com/search?q=x',
					'_clicutcl_lt_gclid'    => 'g1',
					'_clicutcl_gclid'       => 'g1',
				)
			)
		);
	}

	public function test_mirrored_journeys_each_follow_their_first_touch(): void {
		$microsoft_first = array(
			'_clicutcl_ft_msclkid' => 'm1',
			'_clicutcl_lt_gclid'   => 'g1',
			'_clicutcl_gclid'      => 'g1',
			'_clicutcl_msclkid'    => 'm1',
		);
		$google_first    = array(
			'_clicutcl_ft_gclid'   => 'g1',
			'_clicutcl_lt_msclkid' => 'm1',
			'_clicutcl_gclid'      => 'g1',
			'_clicutcl_msclkid'    => 'm1',
		);
		$this->assertSame( 'Microsoft Ads', $this->column( $microsoft_first ) );
		$this->assertSame( 'Google Ads', $this->column( $google_first ) );
	}

	public function test_no_first_touch_signal_uses_the_latest_touch_as_a_whole(): void {
		$this->assertSame(
			'Microsoft Ads',
			$this->column(
				array(
					'_clicutcl_lt_msclkid' => 'm1',
					'_clicutcl_gclid'      => 'g1',
				)
			)
		);
		$this->assertSame(
			'Facebook Ads',
			$this->column(
				array(
					'_clicutcl_lt_fbclid' => 'f1',
					'_clicutcl_lt_medium' => 'cpc',
					'_clicutcl_gclid'     => 'g1',
				)
			)
		);
	}

	public function test_no_first_or_latest_touch_signal_uses_top_level_click_ids(): void {
		$this->assertSame( 'Google Ads', $this->column( array( '_clicutcl_gclid' => 'g1' ) ) );
		$this->assertSame( 'ChatGPT Ads', $this->column( array( '_clicutcl_oppref' => 'o1' ) ) );
	}

	/**
	 * @dataProvider first_touch_click_ids
	 */
	public function test_each_first_touch_click_id_alone_resolves_its_channel( string $field, string $expected ): void {
		$this->assertSame( $expected, $this->column( array( '_clicutcl_ft_' . $field => 'v1' ) ) );
	}

	/**
	 * Every provider click ID plus the oppref and gad_source markers; a new provider click ID without a row here fails.
	 *
	 * @return array<string,array{0:string,1:string}>
	 */
	public static function first_touch_click_ids(): array {
		$expected = array(
			'gclid'      => 'Google Ads',
			'fbclid'     => 'Facebook Organic',
			'msclkid'    => 'Microsoft Ads',
			'ttclid'     => 'TikTok Ads',
			'wbraid'     => 'Google Ads',
			'gbraid'     => 'Google Ads',
			'twclid'     => 'X Ads',
			'li_fat_id'  => 'LinkedIn Ads',
			'sccid'      => 'Snapchat Ads',
			'epik'       => 'Pinterest Ads',
			'rdt_cid'    => 'Reddit Ads',
			'pin_cid'    => 'Pinterest Ads',
			'snap_cid'   => 'Snapchat Ads',
			'mc_cid'     => 'Mailchimp',
			'mc_eid'     => 'Mailchimp',
			'dclid'      => 'Display &amp; Video 360',
			'gad_source' => 'Google Ads',
			'oppref'     => 'ChatGPT Ads',
		);

		$cases = array();
		foreach ( array_merge( Attribution_Provider::get_click_id_fields(), array( 'gad_source', 'oppref' ) ) as $field ) {
			$cases[ $field ] = array( $field, $expected[ $field ] ?? '(no expected channel listed)' );
		}

		return $cases;
	}
}
