<?php
/**
 * Tracking health service.
 *
 * @package ClickTrail
 */

namespace CLICUTCL\Services;

use CLICUTCL\Admin\Conversions_Query;
use CLICUTCL\Core\Cookie_Scope;
use CLICUTCL\Intelligence\Order_Attribution_Coverage;
use CLICUTCL\Settings\Attribution_Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * `get-tracking-health`: browser heartbeat, cookie scope, WooCommerce order coverage, and whether any
 * conversion and an attributed conversion were ever stored (spec 040 US1).
 *
 * Reading the order coverage may write its 5-minute cache transient
 * (`clicutcl_order_attribution_coverage`); that is the only write. `build()` performs no permission
 * check and must never be wired to an external surface.
 */
final class Tracking_Health_Service {

	public const SCHEMA = 'clicktrail/tracking-health.v1';

	/**
	 * Option owned by `Admin\SiteHealth` (private constant there; pinned by a reflection test).
	 */
	public const SITEHEALTH_OPTION = 'clicutcl_sitehealth_status';

	/**
	 * Resolver reasons that mean the configured scope could not be used.
	 */
	private const FALLBACK_REASONS = array( 'ip_or_single_label', 'custom_not_suffix', 'public_suffix' );

	private const REASONS = array( 'host_scope', 'ip_or_single_label', 'custom_not_suffix', 'public_suffix', 'ok' );

	private const COVERAGE_STATUSES = array( 'good', 'recommended', 'insufficient' );

	/**
	 * Build the tracking-health envelope.
	 *
	 * @param array<string,mixed> $input Unused; the operation takes no input.
	 * @param int|null            $now   Generation time (Unix); defaults to now.
	 * @return Result
	 */
	public static function build( array $input = array(), ?int $now = null ): Result {
		$now    = $now ?? time();
		$result = new Result( self::SCHEMA, $now );

		$status    = get_option( self::SITEHEALTH_OPTION, array() );
		$last_seen = is_array( $status ) && isset( $status['js_last_seen'] ) ? absint( $status['js_last_seen'] ) : 0;

		$attribution = get_option( Attribution_Settings::OPTION_NAME, array() );
		$attribution = is_array( $attribution ) ? $attribution : array();
		$scope       = isset( $attribution['cookie_scope'] ) && in_array( $attribution['cookie_scope'], Cookie_Scope::scopes(), true ) ? (string) $attribution['cookie_scope'] : Cookie_Scope::SCOPE_HOST;
		$resolved    = Cookie_Scope::resolve_for_site(
			array(
				'cookie_scope'         => $scope,
				'cookie_custom_domain' => (string) ( $attribution['cookie_custom_domain'] ?? '' ),
			)
		);
		$reason      = Redactor::enum( $resolved['reason'] ?? '', self::REASONS, 'ok' );

		$available = Order_Attribution_Coverage::is_available();
		$coverage  = $available ? Order_Attribution_Coverage::get_coverage() : array();
		$windows   = array();
		if ( $available ) {
			foreach ( Order_Attribution_Coverage::WINDOWS as $days ) {
				$window    = isset( $coverage[ $days ] ) && is_array( $coverage[ $days ] ) ? $coverage[ $days ] : array();
				$assessed  = Order_Attribution_Coverage::assess( $window );
				$windows[] = array(
					'days'           => (int) $days,
					'total'          => absint( $window['total'] ?? 0 ),
					'attributed'     => (int) $assessed['attributed'],
					'consent_denied' => absint( $window['consent_denied'] ?? 0 ),
					'eligible'       => (int) $assessed['eligible'],
					'share'          => null === $assessed['share'] ? null : round( (float) $assessed['share'], 1 ),
					'status'         => Redactor::enum( $assessed['status'], self::COVERAGE_STATUSES, 'insufficient' ),
					'threshold'      => (int) $assessed['threshold'],
				);
			}
		}

		$ready = Conversions_Query::storage_ready();
		$seen  = $ready && Conversions_Query::has_attributed_conversion();
		$any   = $seen || ( $ready && Conversions_Query::has_conversion() );

		$result->set_data(
			array(
				'heartbeat'                  => array(
					'last_seen'   => $last_seen > 0 ? Result::iso( $last_seen ) : null,
					'age_seconds' => $last_seen > 0 ? max( 0, $now - $last_seen ) : null,
				),
				'cookie_scope'               => array(
					'scope'  => $scope,
					'domain' => self::domain( (string) ( $resolved['domain'] ?? '' ) ),
					'reason' => $reason,
				),
				'order_coverage'             => array(
					'available' => $available,
					'windows'   => array_map(
						static function ( array $window ): array {
							unset( $window['threshold'] );
							return $window;
						},
						$windows
					),
				),
				'conversions_seen'           => $any,
				'attributed_conversion_seen' => $seen,
				'storage_ready'              => $ready,
			)
		);

		// Spec 043 FR-026: a site with no stored conversion has nothing to fix, so the finding needs one.
		if ( $any && ! $seen ) {
			$result->add_finding(
				'tracking.no_attributed_conversion',
				'medium',
				'runtime',
				__( 'No stored conversion carries full attribution yet.', 'click-trail-handler' )
			);
		}
		foreach ( $windows as $window ) {
			if ( 'recommended' === $window['status'] ) {
				$result->add_finding(
					'tracking.order_coverage_low',
					'medium',
					'runtime',
					__( 'Fewer WooCommerce orders carry attribution than the coverage threshold.', 'click-trail-handler' ),
					array(
						'days'      => $window['days'],
						'share'     => (float) $window['share'],
						'threshold' => $window['threshold'],
					)
				);
			}
		}
		if ( 0 === $last_seen ) {
			$result->add_finding(
				'tracking.heartbeat_missing',
				'info',
				'runtime',
				__( 'The browser script has not reported a heartbeat yet.', 'click-trail-handler' )
			);
		}
		if ( in_array( $reason, self::FALLBACK_REASONS, true ) ) {
			$result->add_finding(
				'tracking.cookie_scope_fallback',
				'low',
				'configuration',
				__( 'The configured cookie scope cannot be used on this domain; cookies fall back to the host.', 'click-trail-handler' ),
				array( 'reason' => $reason )
			);
		}

		if ( ! $ready ) {
			$result->add_warning( 'storage.not_ready', __( 'The conversions table is not ready; no stored conversion was read.', 'click-trail-handler' ) );
		}

		$result->add_evidence( 'tracking.heartbeat', 'runtime', $last_seen > 0 ? $last_seen : null, __( 'Last heartbeat recorded from the browser script.', 'click-trail-handler' ) );
		$result->add_evidence( 'tracking.cookie_scope', 'configuration', $now, __( 'Cookie scope setting resolved against the site host.', 'click-trail-handler' ) );
		if ( $available ) {
			$result->add_evidence( 'tracking.order_coverage', 'runtime', $now, __( 'WooCommerce order counts, cached for up to 5 minutes.', 'click-trail-handler' ) );
		}
		if ( $ready ) {
			$result->add_evidence( 'tracking.stored_conversions', 'runtime', $now, __( 'Stored server-side conversions.', 'click-trail-handler' ) );
		}

		return $result;
	}

	/**
	 * Input schema.
	 *
	 * @return array<string,mixed>
	 */
	public static function input_schema(): array {
		return array(
			'type'       => 'object',
			'properties' => array(),
			'default'    => array(),
		);
	}

	/**
	 * Output schema.
	 *
	 * @return array<string,mixed>
	 */
	public static function output_schema(): array {
		$int = array( 'type' => 'integer' );

		return Result::envelope_schema(
			self::SCHEMA,
			array(
				'type'       => 'object',
				'properties' => array(
					'heartbeat'                  => array(
						'type'       => 'object',
						'properties' => array(
							'last_seen'   => array(
								'type'        => array( 'string', 'null' ),
								'description' => 'UTC ISO 8601 time of the last heartbeat; null when none.',
							),
							'age_seconds' => array( 'type' => array( 'integer', 'null' ) ),
						),
					),
					'cookie_scope'               => array(
						'type'       => 'object',
						'properties' => array(
							'scope'  => array(
								'type' => 'string',
								'enum' => Cookie_Scope::scopes(),
							),
							'domain' => array(
								'type'        => 'string',
								'description' => 'Cookie domain the resolver returns for the site host (hostname characters only).',
							),
							'reason' => array(
								'type' => 'string',
								'enum' => self::REASONS,
							),
						),
					),
					'order_coverage'             => array(
						'type'       => 'object',
						'properties' => array(
							'available' => array( 'type' => 'boolean' ),
							'windows'   => array(
								'type'  => 'array',
								'items' => array(
									'type'       => 'object',
									'properties' => array(
										'days'           => $int,
										'total'          => $int,
										'attributed'     => $int,
										'consent_denied' => $int,
										'eligible'       => $int,
										'share'          => array( 'type' => array( 'number', 'null' ) ),
										'status'         => array(
											'type' => 'string',
											'enum' => self::COVERAGE_STATUSES,
										),
									),
								),
							),
						),
					),
					'conversions_seen'           => array(
						'type'        => 'boolean',
						'description' => 'Whether any trusted conversion is stored, attributed or not.',
					),
					'attributed_conversion_seen' => array( 'type' => 'boolean' ),
					'storage_ready'              => array( 'type' => 'boolean' ),
				),
			)
		);
	}

	/**
	 * A cookie domain reduced to hostname characters.
	 *
	 * @param string $domain Domain.
	 * @return string
	 */
	private static function domain( string $domain ): string {
		return substr( (string) preg_replace( '/[^a-z0-9.\-]/', '', strtolower( $domain ) ), 0, 253 );
	}
}
