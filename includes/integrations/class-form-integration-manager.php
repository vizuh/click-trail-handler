<?php
/**
 * Form Integration Manager
 *
 * @package ClickTrail
 */

namespace CLICUTCL\Integrations;

use CLICUTCL\Integrations\Forms\CF7_Adapter;
use CLICUTCL\Integrations\Forms\Elementor_Forms_Adapter;
use CLICUTCL\Integrations\Forms\Everest_Forms_Adapter;
use CLICUTCL\Integrations\Forms\Fluent_Forms_Adapter;
use CLICUTCL\Integrations\Forms\Formidable_Adapter;
use CLICUTCL\Integrations\Forms\Forminator_Adapter;
use CLICUTCL\Integrations\Forms\Gravity_Forms_Adapter;
use CLICUTCL\Integrations\Forms\JetFormBuilder_Adapter;
use CLICUTCL\Integrations\Forms\Kadence_Forms_Adapter;
use CLICUTCL\Integrations\Forms\MetForm_Adapter;
use CLICUTCL\Integrations\Forms\Ninja_Forms_Adapter;
use CLICUTCL\Integrations\Forms\SureForms_Adapter;
use CLICUTCL\Integrations\Forms\WPForms_Adapter;
use CLICUTCL\Tracking\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Form_Integration_Manager
 */
class Form_Integration_Manager {

	/**
	 * Form capture key (platform slug written to clicutcl_events) per adapter class.
	 *
	 * @var array
	 */
	const PLATFORM_KEYS = array(
		'CLICUTCL\Integrations\Forms\CF7_Adapter'          => 'contact-form-7',
		'CLICUTCL\Integrations\Forms\Elementor_Forms_Adapter' => 'elementor_forms',
		'CLICUTCL\Integrations\Forms\Everest_Forms_Adapter' => 'everestforms',
		'CLICUTCL\Integrations\Forms\Fluent_Forms_Adapter' => 'fluentform',
		'CLICUTCL\Integrations\Forms\Formidable_Adapter'   => 'formidable',
		'CLICUTCL\Integrations\Forms\Forminator_Adapter'   => 'forminator',
		'CLICUTCL\Integrations\Forms\Gravity_Forms_Adapter' => 'gravityforms',
		'CLICUTCL\Integrations\Forms\JetFormBuilder_Adapter' => 'jetformbuilder',
		'CLICUTCL\Integrations\Forms\Kadence_Forms_Adapter' => 'kadence_forms',
		'CLICUTCL\Integrations\Forms\MetForm_Adapter'      => 'metform',
		'CLICUTCL\Integrations\Forms\Ninja_Forms_Adapter'  => 'ninjaforms',
		'CLICUTCL\Integrations\Forms\SureForms_Adapter'    => 'sureforms',
		'CLICUTCL\Integrations\Forms\WPForms_Adapter'      => 'wpforms',
	);

	/**
	 * Active adapters.
	 *
	 * @var array
	 */
	private $adapters = array();

	/**
	 * Initialize the manager.
	 */
	public function init() {
		$this->register_adapters();
		$this->activate_adapters();
	}

	/**
	 * Register available adapters.
	 */
	private function register_adapters() {
		// Ensure Interface and Abstract are loaded first.
		if ( ! interface_exists( 'CLICUTCL\Integrations\Forms\Form_Adapter_Interface' ) ) {
			if ( file_exists( __DIR__ . '/forms/interface-form-adapter.php' ) ) {
				require_once __DIR__ . '/forms/interface-form-adapter.php';
			}
		}

		if ( ! class_exists( 'CLICUTCL\Integrations\Forms\Abstract_Form_Adapter' ) ) {
			if ( file_exists( __DIR__ . '/forms/class-abstract-form-adapter.php' ) ) {
				require_once __DIR__ . '/forms/class-abstract-form-adapter.php';
			}
		}

		// List of available adapters.
		$potential_adapters = array(
			'CLICUTCL\Integrations\Forms\CF7_Adapter'     => 'forms/class-cf7-adapter.php',
			'CLICUTCL\Integrations\Forms\Elementor_Forms_Adapter' => 'forms/class-elementor-forms-adapter.php',
			'CLICUTCL\Integrations\Forms\Everest_Forms_Adapter' => 'forms/class-everest-forms-adapter.php',
			'CLICUTCL\Integrations\Forms\Fluent_Forms_Adapter' => 'forms/class-fluent-forms-adapter.php',
			'CLICUTCL\Integrations\Forms\Formidable_Adapter' => 'forms/class-formidable-adapter.php',
			'CLICUTCL\Integrations\Forms\Forminator_Adapter' => 'forms/class-forminator-adapter.php',
			'CLICUTCL\Integrations\Forms\Gravity_Forms_Adapter' => 'forms/class-gravity-forms-adapter.php',
			'CLICUTCL\Integrations\Forms\JetFormBuilder_Adapter' => 'forms/class-jetformbuilder-adapter.php',
			'CLICUTCL\Integrations\Forms\Kadence_Forms_Adapter' => 'forms/class-kadence-forms-adapter.php',
			'CLICUTCL\Integrations\Forms\MetForm_Adapter' => 'forms/class-metform-adapter.php',
			'CLICUTCL\Integrations\Forms\Ninja_Forms_Adapter' => 'forms/class-ninja-forms-adapter.php',
			'CLICUTCL\Integrations\Forms\SureForms_Adapter' => 'forms/class-sureforms-adapter.php',
			'CLICUTCL\Integrations\Forms\WPForms_Adapter' => 'forms/class-wpforms-adapter.php',
		);

		foreach ( $potential_adapters as $class => $file ) {
			// Require the file manually if class doesn't exist.
			if ( ! class_exists( $class ) ) {
				$path = __DIR__ . '/' . $file;
				if ( file_exists( $path ) ) {
					require_once $path;
				}
			}

			// Instantiate if class exists after require.
			if ( class_exists( $class ) ) {
				$this->adapters[] = new $class();
			}
		}
	}

	/**
	 * Activate adapters for active plugins.
	 */
	private function activate_adapters() {
		foreach ( $this->adapters as $adapter ) {
			if ( $adapter->is_active() && $this->is_capture_enabled( $adapter ) ) {
				$adapter->register_hooks();
			}
		}
	}

	/**
	 * Whether form capture is enabled for an adapter's platform.
	 *
	 * Disabled platforms register no submission hooks, so nothing is logged or dispatched for them.
	 * The `clicutcl_form_capture_enabled` filter receives the platform slug.
	 *
	 * @param object $adapter Form adapter instance.
	 * @return bool
	 */
	private function is_capture_enabled( $adapter ) {
		return self::capture_enabled( self::PLATFORM_KEYS[ get_class( $adapter ) ] ?? '' );
	}

	/**
	 * Whether form capture is enabled for a platform slug (`form_capture.<platform>`).
	 *
	 * Shared by the server-side adapters and the browser events config, so both honor one switch.
	 * The `clicutcl_form_capture_enabled` filter receives the platform slug.
	 *
	 * @param string $platform Platform slug written to `clicutcl_events`.
	 * @return bool
	 */
	public static function capture_enabled( $platform ) {
		$settings = Settings::get();
		$enabled  = ! isset( $settings['form_capture'][ $platform ] ) || ! empty( $settings['form_capture'][ $platform ] );

		return (bool) apply_filters( 'clicutcl_form_capture_enabled', $enabled, $platform );
	}

	/**
	 * Get active adapters.
	 *
	 * @return array
	 */
	public function get_active_adapters() {
		$active = array();
		foreach ( $this->adapters as $adapter ) {
			if ( $adapter->is_active() ) {
				$active[] = $adapter;
			}
		}
		return $active;
	}
}
