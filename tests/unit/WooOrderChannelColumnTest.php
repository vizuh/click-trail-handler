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
}
