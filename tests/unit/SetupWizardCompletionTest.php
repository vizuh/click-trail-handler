<?php
/**
 * Setup_Wizard completion: lands on the Conversions screen, and lists only the
 * detected form plugins that need ClickTrail fields added.
 *
 * @package ClickTrail
 */

require_once dirname( __DIR__, 2 ) . '/includes/admin/class-conversions-page.php';
require_once dirname( __DIR__, 2 ) . '/includes/admin/class-setup-wizard.php';

use CLICUTCL\Admin\Setup_Wizard;
use PHPUnit\Framework\TestCase;

if ( ! function_exists( 'admin_url' ) ) {
	function admin_url( $path = '' ) {
		return 'https://www.example.com/wp-admin/' . $path;
	}
}

/**
 * Class SetupWizardCompletionTest
 */
final class SetupWizardCompletionTest extends TestCase {

	public function test_completion_lands_on_conversions(): void {
		$this->assertStringEndsWith( 'admin.php?page=clicutcl-conversions', Setup_Wizard::completion_url() );
	}

	public function test_only_active_builders_that_need_fields_are_listed(): void {
		$env = array(
			'forms' => array(
				array( 'key' => 'cf7', 'label' => 'Contact Form 7', 'active' => true ),
				array( 'key' => 'gf', 'label' => 'Gravity Forms', 'active' => true ),
				array( 'key' => 'wpforms', 'label' => 'WPForms', 'active' => false ),
				array( 'key' => 'forminator', 'label' => 'Forminator', 'active' => true ),
				array( 'key' => 'fluent', 'label' => 'Fluent Forms', 'active' => true ),
			),
		);
		$this->assertSame( array( 'Gravity Forms', 'Forminator' ), Setup_Wizard::forms_needing_fields( $env ) );
	}

	public function test_no_forms_means_no_field_prompt(): void {
		$this->assertSame( array(), Setup_Wizard::forms_needing_fields( array() ) );
		$this->assertSame( array(), Setup_Wizard::forms_needing_fields( array( 'forms' => 'garbage' ) ) );
	}
}
