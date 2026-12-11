<?php
/**
 * Form adapter classes autoload on their own, without Form_Integration_Manager::register_adapters().
 *
 * @package ClickTrail
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Class FormAdapterAutoloadTest
 */
final class FormAdapterAutoloadTest extends TestCase {

	/**
	 * With only the plugin autoloader registered, an adapter class loads: its interface and base class
	 * come with it.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_adapter_class_autoloads_without_the_manager(): void {
		define( 'CLICUTCL_DIR', dirname( __DIR__, 2 ) . '/' );
		require_once CLICUTCL_DIR . 'includes/class-autoloader.php';
		\CLICUTCL\Autoloader::run();

		$this->assertFalse( interface_exists( 'CLICUTCL\Integrations\Forms\Form_Adapter_Interface', false ) );
		$this->assertTrue( class_exists( 'CLICUTCL\Integrations\Forms\Gravity_Forms_Adapter' ) );
		$this->assertTrue( interface_exists( 'CLICUTCL\Integrations\Forms\Form_Adapter_Interface', false ) );
	}
}
