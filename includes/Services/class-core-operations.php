<?php
/**
 * Core operations provider.
 *
 * @package ClickTrail
 */

namespace CLICUTCL\Services;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The ten read-only operations of the core plugin (spec 040 US4). Each has an ability name and a
 * WP-CLI path; `docs/reference/agent-operations/core.json` is the exported snapshot.
 */
final class Core_Operations {

	/**
	 * Operation definitions.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function operations(): array {
		$rows = array(
			array( 'get-status', 'clicktrail/get-status', 'status', Status_Service::class, __( 'Get ClickTrail status', 'click-trail-handler' ), __( 'Plugin and database versions, table readiness, feature flags and module switches.', 'click-trail-handler' ), array() ),
			array( 'list-integrations', 'clicktrail/list-integrations', 'integrations list', Integrations_Service::class, __( 'List ClickTrail integrations', 'click-trail-handler' ), __( 'Form, commerce and membership integrations: detected, capture switch, and whether a conversion from each was stored.', 'click-trail-handler' ), array() ),
			array( 'get-tracking-health', 'clicktrail/get-tracking-health', 'tracking health', Tracking_Health_Service::class, __( 'Get tracking health', 'click-trail-handler' ), __( 'Browser heartbeat, cookie scope, WooCommerce order attribution coverage and whether an attributed conversion was stored.', 'click-trail-handler' ), array() ),
			array(
				'get-attribution-summary',
				'clicktrail/get-attribution-summary',
				'attribution summary',
				Attribution_Summary_Service::class,
				__( 'Get attribution summary', 'click-trail-handler' ),
				__( 'Stored conversions of a window grouped by source, medium or campaign, with status counts and revenue per currency.', 'click-trail-handler' ),
				array(
					'days' => array(
						'min' => 1,
						'max' => Attribution_Summary_Service::MAX_DAYS,
					),
				),
			),
			array(
				'list-conversions',
				'clicktrail/list-conversions',
				'conversions list',
				Conversions_Service::class,
				__( 'List conversions', 'click-trail-handler' ),
				__( 'One page of stored conversions, newest first, with first- and last-touch attribution.', 'click-trail-handler' ),
				array(
					'page'        => array(
						'min' => 1,
						'max' => Conversions_Service::MAX_PAGE,
					),
					'per_page'    => array(
						'min' => 1,
						'max' => Conversions_Service::MAX_PER_PAGE,
					),
					'from'        => array( 'format' => 'date' ),
					'to'          => array( 'format' => 'date' ),
					'integration' => array( 'format' => 'key' ),
				),
			),
			array( 'get-delivery-health', 'clicktrail/get-delivery-health', 'delivery health', Delivery_Health_Service::class, __( 'Get delivery health', 'click-trail-handler' ), __( 'Server-side delivery settings, queue counts, scheduler and the last delivery error (redacted).', 'click-trail-handler' ), array() ),
			array(
				'inspect-form',
				'clicktrail/inspect-form',
				'forms inspect',
				Form_Inspection_Service::class,
				__( 'Inspect forms', 'click-trail-handler' ),
				__( 'Whether the forms of Gravity Forms, WPForms, Formidable and Forminator carry the standard ct_* attribution fields.', 'click-trail-handler' ),
				array(
					'form_id' => array( 'min' => 0 ),
					'limit'   => array(
						'min' => 1,
						'max' => Form_Inspection_Service::MAX_FORMS,
					),
				),
			),
			array( 'check-consent', 'clicktrail/check-consent', 'consent check', Consent_Check_Service::class, __( 'Check consent configuration', 'click-trail-handler' ), __( 'Consent-mode settings and the consent platforms detected; configuration only, not a browser test.', 'click-trail-handler' ), array() ),
			array( 'get-compatibility', 'clicktrail/get-compatibility', 'compatibility', Compatibility_Service::class, __( 'Get compatibility', 'click-trail-handler' ), __( 'WordPress and PHP versions, Abilities API, caching, optimizer and call tracking plugins, order storage and object cache.', 'click-trail-handler' ), array() ),
			array( 'doctor', 'clicktrail/run-doctor', 'doctor', Doctor_Service::class, __( 'Run the ClickTrail doctor', 'click-trail-handler' ), __( 'One report over status, compatibility, tracking, delivery, consent, integrations and the conflict scan.', 'click-trail-handler' ), array() ),
		);

		$operations = array();
		foreach ( $rows as $row ) {
			list( $id, $ability, $cli, $service, $label, $description, $rules ) = $row;
			$operations[] = array(
				'id'            => $id,
				'ability'       => $ability,
				'cli'           => $cli,
				'label'         => $label,
				'description'   => $description,
				'schema'        => (string) constant( $service . '::SCHEMA' ),
				'readonly'      => true,
				'capability'    => Access::CAPABILITY,
				'input_schema'  => call_user_func( array( $service, 'input_schema' ) ),
				'output_schema' => call_user_func( array( $service, 'output_schema' ) ),
				'callable'      => array( $service, 'build' ),
				'input_rules'   => $rules,
			);
		}

		return $operations;
	}
}
