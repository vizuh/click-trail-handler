<?php
/**
 * Delivery health service.
 *
 * @package ClickTrail
 */

namespace CLICUTCL\Services;

use CLICUTCL\Server_Side\Dispatcher;
use CLICUTCL\Server_Side\Queue;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * `get-delivery-health`: server-side delivery settings, queue counts, scheduler and the last error
 * (spec 040 US2).
 *
 * The endpoint is reported as its host only; the last error passes through `Redactor::error_text()`.
 * No element of the dispatch buffer or the failure telemetry is copied, only their counts.
 * `Queue::get_stats()` may refresh the queue readiness options (`clicutcl_queue_table_ready`,
 * `clicutcl_queue_table_checked_at`); that is the only write. `build()` performs no permission check
 * and must never be wired to an external surface.
 */
final class Delivery_Health_Service {

	public const SCHEMA = 'clicktrail/delivery-health.v1';

	public const OVERDUE_SECONDS = 600;

	private const MAX_RECENT = 100;

	/**
	 * Build the delivery-health envelope.
	 *
	 * @param array<string,mixed> $input Unused; the operation takes no input.
	 * @param int|null            $now   Generation time (Unix); defaults to now.
	 * @return Result
	 */
	public static function build( array $input = array(), ?int $now = null ): Result {
		$now      = $now ?? time();
		$result   = new Result( self::SCHEMA, $now );
		$enabled  = (bool) Dispatcher::is_enabled();
		$endpoint = (string) Dispatcher::get_endpoint();
		$stats    = Queue::get_stats();
		$ready    = ! empty( $stats['ready'] );
		$due_now  = absint( $stats['due_now'] ?? 0 );
		$failed   = absint( $stats['failed'] ?? 0 );
		$oldest   = Redactor::iso( (string) ( $stats['oldest_next'] ?? '' ) );
		$oldest_t = null === $oldest ? null : (int) strtotime( $oldest );
		// `oldest_next` is MIN(next_attempt_at) over every row, and a failed row keeps its last
		// next_attempt_at. It is the oldest pending due time only while no failed row exists.
		$oldest_t = 0 === $failed ? $oldest_t : null;
		$overdue  = ( $due_now > 0 && null !== $oldest_t ) ? max( 0, $now - $oldest_t ) : null;
		$cron     = false !== wp_next_scheduled( Queue::CRON_HOOK );
		$as       = function_exists( 'as_schedule_recurring_action' );
		$diag     = Dispatcher::get_delivery_diagnostics();

		$last_error = null;
		$stored     = isset( $diag['last_error'] ) && is_array( $diag['last_error'] ) ? $diag['last_error'] : array();
		if ( isset( $stored['code'] ) || isset( $stored['message'] ) ) {
			$last_error = array(
				'code'    => Redactor::key( $stored['code'] ?? '' ),
				'message' => Redactor::error_text( $stored['message'] ?? '' ),
				'at'      => Redactor::iso( $stored['time'] ?? null ),
			);
		}

		$result->set_data(
			array(
				'enabled'       => $enabled,
				'adapter'       => Redactor::key( Dispatcher::get_adapter_key() ),
				'endpoint_host' => Redactor::host( $endpoint ),
				'queue'         => array(
					'ready'                => $ready,
					'pending'              => absint( $stats['pending'] ?? 0 ),
					'failed'               => $failed,
					'due_now'              => $due_now,
					'max_attempts_seen'    => absint( $stats['max_attempts'] ?? 0 ),
					'max_attempts_allowed' => Queue::MAX_ATTEMPTS,
					'oldest_next_attempt'  => $oldest,
					'overdue_seconds'      => $overdue,
				),
				'scheduler'     => array(
					'cron_scheduled'   => $cron,
					'action_scheduler' => $as,
				),
				'last_error'    => $last_error,
				'recent'        => array(
					'dispatches'      => min( self::MAX_RECENT, isset( $diag['recent_dispatches'] ) && is_array( $diag['recent_dispatches'] ) ? count( $diag['recent_dispatches'] ) : 0 ),
					'failure_buckets' => isset( $diag['failure_telemetry'] ) && is_array( $diag['failure_telemetry'] ) ? count( $diag['failure_telemetry'] ) : 0,
				),
			)
		);

		$runtime = $enabled ? null : 'info';

		if ( null !== $overdue && $overdue > self::OVERDUE_SECONDS ) {
			$result->add_finding(
				'delivery.pending_past_retry_interval',
				$runtime ?? 'high',
				'runtime',
				__( 'Queued deliveries are due and have waited longer than the retry interval.', 'click-trail-handler' ),
				array( 'due_now' => $due_now )
			);
		}
		if ( $failed > 0 ) {
			$result->add_finding(
				'delivery.failed_rows_present',
				$runtime ?? 'medium',
				'runtime',
				__( 'Some queued deliveries failed permanently.', 'click-trail-handler' ),
				array( 'failed' => $failed )
			);
		}
		if ( ! $ready ) {
			// Same condition and code as `get-status` (FR-041).
			$result->add_finding(
				'storage.table_not_ready',
				$enabled ? 'high' : 'info',
				'configuration',
				__( 'A ClickTrail database table is not ready.', 'click-trail-handler' ),
				array( 'table' => 'queue' )
			);
		}
		if ( $enabled && '' === $endpoint ) {
			$result->add_finding(
				'delivery.endpoint_missing',
				'high',
				'configuration',
				__( 'Server-side delivery is enabled, but the collector URL is empty.', 'click-trail-handler' )
			);
		}
		if ( $enabled && ! $cron && ! $as ) {
			$result->add_finding(
				'delivery.scheduler_missing',
				'medium',
				'runtime',
				__( 'No scheduled event processes the delivery queue.', 'click-trail-handler' )
			);
		}

		$result->add_evidence( 'delivery.settings', 'configuration', $now, __( 'Server-side delivery settings.', 'click-trail-handler' ) );
		$result->add_evidence( 'queue.stats', 'runtime', $now, __( 'Queue counts read now.', 'click-trail-handler' ) );
		if ( null !== $last_error ) {
			$result->add_evidence( 'delivery.last_error', 'runtime', null === $last_error['at'] ? null : (int) strtotime( $last_error['at'] ), __( 'Last recorded delivery error.', 'click-trail-handler' ) );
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
		$int  = array( 'type' => 'integer' );
		$bool = array( 'type' => 'boolean' );

		return Result::envelope_schema(
			self::SCHEMA,
			array(
				'type'       => 'object',
				'properties' => array(
					'enabled'       => $bool,
					'adapter'       => array(
						'type'        => 'string',
						'description' => 'Adapter key (a-z, 0-9, underscore, hyphen).',
					),
					'endpoint_host' => array(
						'type'        => 'string',
						'description' => 'Host of the collector URL; empty when unset. Never the path or query.',
					),
					'queue'         => array(
						'type'       => 'object',
						'properties' => array(
							'ready'                => $bool,
							'pending'              => $int,
							'failed'               => $int,
							'due_now'              => $int,
							'max_attempts_seen'    => $int,
							'max_attempts_allowed' => $int,
							'oldest_next_attempt'  => array(
								'type'        => array( 'string', 'null' ),
								'description' => 'UTC ISO 8601 time of the earliest next attempt over all rows; null when none.',
							),
							'overdue_seconds'      => array(
								'type'        => array( 'integer', 'null' ),
								'description' => 'Seconds since the earliest next attempt; null when no row is due or when failed rows exist (the earliest time may then be a failed row\'s).',
							),
						),
					),
					'scheduler'     => array(
						'type'       => 'object',
						'properties' => array(
							'cron_scheduled'   => $bool,
							'action_scheduler' => $bool,
						),
					),
					'last_error'    => array(
						'type'        => array( 'object', 'null' ),
						'description' => 'Last recorded delivery error; null when none.',
						'properties'  => array(
							'code'    => array(
								'type'        => 'string',
								'description' => 'Error code (a-z, 0-9, underscore, hyphen).',
							),
							'message' => array(
								'type'        => 'string',
								'description' => Result::UNTRUSTED . ' Error text with URLs, addresses, paths, quoted values and tokens replaced by [redacted]; at most 200 characters.',
							),
							'at'      => array(
								'type'        => array( 'string', 'null' ),
								'description' => 'UTC ISO 8601 time.',
							),
						),
					),
					'recent'        => array(
						'type'       => 'object',
						'properties' => array(
							'dispatches'      => $int,
							'failure_buckets' => $int,
						),
					),
				),
			)
		);
	}
}
