<?php
/**
 * Recording Dispatcher double for lifecycle route tests.
 *
 * Required from inside a separate-process test only: other test files declare a different
 * `CLICUTCL\Server_Side\Dispatcher`, so this must never load into the shared PHPUnit process.
 * Each `dispatch_from_v2()` call is appended to `$GLOBALS['ct_lifecycle_dispatches']` and
 * reported as sent.
 *
 * @package ClickTrail
 */

namespace CLICUTCL\Server_Side;

/**
 * Recording Dispatcher double.
 */
class Dispatcher {

	/**
	 * Record the canonical event and report it as sent.
	 *
	 * @param array  $canonical   Canonical v2 event.
	 * @param string $intake      Intake code path.
	 * @param string $integration Integration slug.
	 * @return object
	 */
	public static function dispatch_from_v2( array $canonical, string $intake = 'unknown', string $integration = '' ): object {
		$GLOBALS['ct_lifecycle_dispatches'][] = $canonical;
		$GLOBALS['ct_lifecycle_intakes'][]    = $intake;
		return (object) array(
			'success' => true,
			'skipped' => false,
			'message' => 'sent',
			'meta'    => array(),
		);
	}

	/**
	 * Record a gate-rejection telemetry code.
	 *
	 * @param string $code Failure code.
	 * @return void
	 */
	public static function record_failure( string $code ): void {
		$GLOBALS['ct_lifecycle_failures'][] = $code;
	}
}
