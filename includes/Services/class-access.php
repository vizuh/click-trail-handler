<?php
/**
 * Access gate for operations run through Operations::run().
 *
 * @package ClickTrail
 */

namespace CLICUTCL\Services;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Capability gate (spec 040 FR-008 to FR-010, FR-042).
 *
 * The mode is fixed when a named constructor runs. Operator mode allows every operation without a
 * user; it is reachable only through `from_runtime()` in a WP-CLI process with no current user outside
 * a cron run, and through `operator()`, whose call sites a source-level test restricts to this file,
 * `includes/CLI/` and `tests/`. Nothing here ends the request: denial is a returned `WP_Error`.
 */
final class Access {

	/**
	 * Capability every operation requires: the one the ClickTrail admin AJAX handlers check.
	 */
	public const CAPABILITY = 'manage_options';

	/**
	 * Whether this gate is in operator mode.
	 *
	 * @var bool
	 */
	private $operator;

	/**
	 * Constructor.
	 *
	 * @param bool $operator Operator mode.
	 */
	private function __construct( bool $operator ) {
		$this->operator = $operator;
	}

	/**
	 * Gate for the current runtime: operator mode in a WP-CLI process with no current user that is not
	 * running cron; a capability check on the current user everywhere else (including `--user`).
	 *
	 * @return self
	 */
	public static function from_runtime(): self {
		return new self( defined( 'WP_CLI' ) && WP_CLI && 0 === get_current_user_id() && ! wp_doing_cron() );
	}

	/**
	 * Gate that checks the current user's capability in every runtime. Never operator mode.
	 *
	 * @return self
	 */
	public static function for_current_user(): self {
		return new self( false );
	}

	/**
	 * Operator-mode gate. Call sites are restricted (see the class comment).
	 *
	 * @return self
	 */
	public static function operator(): self {
		return new self( true );
	}

	/**
	 * Whether this gate is in operator mode.
	 *
	 * @return bool
	 */
	public function is_operator(): bool {
		return $this->operator;
	}

	/**
	 * Check access.
	 *
	 * @param string $capability Capability.
	 * @return true|\WP_Error `clicktrail_forbidden` with status 403 when denied.
	 */
	public function check( string $capability = self::CAPABILITY ) {
		if ( $this->operator || current_user_can( $capability ) ) {
			return true;
		}

		return new \WP_Error(
			'clicktrail_forbidden',
			__( 'You are not allowed to read ClickTrail diagnostics.', 'click-trail-handler' ),
			array( 'status' => 403 )
		);
	}
}
