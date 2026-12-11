<?php
/**
 * Boot seam for the surfaces that expose operations (abilities, WP-CLI).
 *
 * @package ClickTrail
 */

namespace CLICUTCL\Services;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Calls `register()` on each listed surface class that exists (spec 040 FR-037).
 *
 * Called once from `clicutcl.php` at file load, not from `Core::run()` on `init`, because core may
 * fire the Abilities API registration hooks before `init` priority 20. A surface class provides
 * `public static function register(): void`, which only adds hooks or registers commands, returns early
 * when its runtime is absent and may run before `plugins_loaded`. A surface whose `register()` throws
 * is recorded (redacted) for `Status_Service` and never stops the other surfaces or the site.
 */
final class Surfaces {

	/**
	 * Surface classes, in registration order. Wave 2 adds the files; this list already names them.
	 */
	public const SURFACES = array(
		'CLICUTCL\\Abilities\\Registrar',
		'CLICUTCL\\CLI\\Commands',
	);

	/**
	 * Whether boot() already ran in this process.
	 *
	 * @var bool
	 */
	private static $booted = false;

	/**
	 * Surfaces whose register() threw.
	 *
	 * @var array<int,array{class:string,error:string}>
	 */
	private static $failures = array();

	/**
	 * Register every listed surface that exists. Idempotent.
	 *
	 * @return void
	 */
	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		foreach ( self::surface_classes() as $class ) {
			if ( ! class_exists( $class ) ) {
				continue;
			}
			$register = array( $class, 'register' );
			if ( ! is_callable( $register ) ) {
				continue;
			}
			try {
				call_user_func( $register );
			} catch ( \Throwable $e ) {
				self::$failures[] = array(
					'class' => $class,
					'error' => Redactor::error_text( $e->getMessage() ),
				);
			}
		}
	}

	/**
	 * Surface class names. Typed as plain strings: the surfaces ship in later specs, so the classes may
	 * not exist in this build.
	 *
	 * @return array<int,string>
	 */
	private static function surface_classes(): array {
		return self::SURFACES;
	}

	/**
	 * Surfaces whose register() threw in this process.
	 *
	 * @return array<int,array{class:string,error:string}>
	 */
	public static function failures(): array {
		return self::$failures;
	}
}
