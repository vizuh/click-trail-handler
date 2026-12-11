<?php
/**
 * Interaction type and conversion origin of a touch event, each with its provenance.
 *
 * @package ClickTrail
 */

namespace CLICUTCL\Tracking;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Interaction_Classifier
 *
 * Pure: the result depends only on the arguments (no superglobal, option, database, filter,
 * clock or HTTP access), so every rule is pinned by tests/fixtures/interaction-provenance/cases.json.
 *
 * Provenance levels, weakest to strongest:
 *
 * - `unknown`: no usable signal. The value is `unknown` too.
 * - `declared`: the value was read from the event payload. Whoever built the payload chose it.
 * - `observed`: the server derived the value from the request it received (a listed user-agent
 *   token, an in-process hook firing). Nothing authenticates it.
 * - `verified`: the value follows from a server-side fact the client cannot set (a signed webhook,
 *   the lifecycle token, a form plugin's server-side hook, `created_via`); it does not mean the
 *   sender was authenticated, except for webhook and lifecycle intakes.
 *
 * `verified` describes how the value was established, not the person: it does not say a human was
 * present, that the person was identified, and it is not a fraud verdict.
 *
 * `browser_agent` means an automated client that requests the site's pages, including crawlers and
 * link previewers. A `browser_agent` row is not evidence of an AI agent.
 *
 * Provenance is never read from the payload, a payload value never rises above `declared`, and every
 * `observed` or `verified` rule tests the server-set intake first: the integration key alone can come
 * from the payload on the public browser route. The referrer, the attribution payload and `source`
 * are not read.
 */
final class Interaction_Classifier {

	/**
	 * How the converting party interacted.
	 */
	public const INTERACTION_TYPES = array( 'human_browser', 'browser_agent', 'api_client', 'unknown' );

	/**
	 * Which kind of system produced the conversion.
	 */
	public const CONVERSION_ORIGINS = array( 'web_form', 'checkout', 'rest_api', 'commerce_protocol', 'booking_system', 'unknown' );

	/**
	 * How a value was obtained.
	 */
	public const PROVENANCES = array( 'declared', 'observed', 'verified', 'unknown' );

	/**
	 * Touch-events columns that hold a classification, in row order.
	 */
	public const COLUMNS = array( 'interaction_type', 'interaction_provenance', 'conversion_origin', 'conversion_origin_provenance' );

	/**
	 * Integration keys whose server-side hook is a form submission: the values of
	 * Form_Integration_Manager::PLATFORM_KEYS plus Ultimate_Member::PLATFORM (pinned by a test).
	 */
	public const FORM_INTEGRATIONS = array(
		'contact-form-7',
		'elementor_forms',
		'everestforms',
		'fluentform',
		'formidable',
		'forminator',
		'gravityforms',
		'jetformbuilder',
		'kadence_forms',
		'metform',
		'ninjaforms',
		'sureforms',
		'wpforms',
		'ultimate-member',
	);

	/**
	 * Webhook provider key => origin established by its signed webhook.
	 */
	public const WEBHOOK_ORIGINS = array(
		'calendly' => 'booking_system',
		'typeform' => 'web_form',
	);

	/**
	 * Order `created_via` => origin, read on `server` intake only.
	 */
	public const CREATED_VIA_ORIGINS = array(
		'checkout'  => 'checkout',
		'store-api' => 'checkout',
		'rest-api'  => 'rest_api',
	);

	/**
	 * Commerce integrations whose `purchase` hook shows an order exists.
	 */
	private const COMMERCE_INTEGRATIONS = array( 'woocommerce', 'edd' );

	/**
	 * Classify one event.
	 *
	 * @param array<string,mixed>               $event_data  Event::to_array() payload.
	 * @param string                            $intake      Touch_Events_Store::INTAKES key, set by the server.
	 * @param string                            $integration Resolved integration key, '' when none.
	 * @param array{listed_automation_ua?:bool} $signals     Server-side request facts.
	 * @return array{interaction_type:string,interaction_provenance:string,conversion_origin:string,conversion_origin_provenance:string}
	 */
	public static function classify( array $event_data, string $intake, string $integration = '', array $signals = array() ): array {
		$meta = isset( $event_data['meta'] ) && is_array( $event_data['meta'] ) ? $event_data['meta'] : array();

		$interaction = self::interaction( $meta, $intake, $signals );
		$origin      = self::origin( $event_data, $meta, $intake, $integration );

		return array(
			'interaction_type'             => $interaction[0],
			'interaction_provenance'       => $interaction[1],
			'conversion_origin'            => $origin[0],
			'conversion_origin_provenance' => $origin[1],
		);
	}

	/**
	 * Clamp a classification or a stored row to the enums.
	 *
	 * Per dimension, a missing, NULL or non-enum value or provenance, or a pair where only one of the
	 * two is `unknown`, gives `unknown` / `unknown`.
	 *
	 * @param array<string,mixed> $row Classification or touch-events row.
	 * @return array{interaction_type:string,interaction_provenance:string,conversion_origin:string,conversion_origin_provenance:string}
	 */
	public static function from_row( array $row ): array {
		$interaction = self::clamp_pair( $row['interaction_type'] ?? null, $row['interaction_provenance'] ?? null, self::INTERACTION_TYPES );
		$origin      = self::clamp_pair( $row['conversion_origin'] ?? null, $row['conversion_origin_provenance'] ?? null, self::CONVERSION_ORIGINS );

		return array(
			'interaction_type'             => $interaction[0],
			'interaction_provenance'       => $interaction[1],
			'conversion_origin'            => $origin[0],
			'conversion_origin_provenance' => $origin[1],
		);
	}

	/**
	 * Interaction rules I1 to I4, strongest first.
	 *
	 * @param array<string,mixed> $meta    Event meta.
	 * @param string              $intake  Server-set intake.
	 * @param array<string,mixed> $signals Server-side request facts.
	 * @return array{0:string,1:string}
	 */
	private static function interaction( array $meta, string $intake, array $signals ): array {
		if ( 'lifecycle' === $intake ) {
			return array( 'api_client', 'verified' );
		}

		if ( in_array( $intake, array( 'browser', 'server' ), true ) && true === ( $signals['listed_automation_ua'] ?? false ) ) {
			return array( 'browser_agent', 'observed' );
		}

		$declared = self::declared( $meta['interaction_type'] ?? null, self::INTERACTION_TYPES );
		if ( '' !== $declared ) {
			return array( $declared, 'declared' );
		}

		return array( 'unknown', 'unknown' );
	}

	/**
	 * Origin rules O1 to O7, strongest first.
	 *
	 * @param array<string,mixed> $event_data  Event payload.
	 * @param array<string,mixed> $meta        Event meta.
	 * @param string              $intake      Server-set intake.
	 * @param string              $integration Resolved integration key.
	 * @return array{0:string,1:string}
	 */
	private static function origin( array $event_data, array $meta, string $intake, string $integration ): array {
		if ( 'webhook' === $intake && isset( self::WEBHOOK_ORIGINS[ $integration ] ) ) {
			return array( self::WEBHOOK_ORIGINS[ $integration ], 'verified' );
		}

		if ( 'lifecycle' === $intake ) {
			return array( 'rest_api', 'verified' );
		}

		if ( 'server' === $intake && in_array( $integration, self::FORM_INTEGRATIONS, true ) ) {
			return array( 'web_form', 'verified' );
		}

		$event_name = isset( $event_data['event_name'] ) && is_scalar( $event_data['event_name'] ) ? (string) $event_data['event_name'] : '';
		if ( 'server' === $intake && 'purchase' === $event_name && in_array( $integration, self::COMMERCE_INTEGRATIONS, true ) ) {
			$created_via = self::scalar_key( $meta['created_via'] ?? null );
			if ( isset( self::CREATED_VIA_ORIGINS[ $created_via ] ) ) {
				return array( self::CREATED_VIA_ORIGINS[ $created_via ], 'verified' );
			}
			if ( '' === $created_via ) {
				return array( 'checkout', 'observed' );
			}
		}

		$declared = self::declared( $meta['conversion_origin'] ?? null, self::CONVERSION_ORIGINS );
		if ( '' !== $declared ) {
			return array( $declared, 'declared' );
		}

		return array( 'unknown', 'unknown' );
	}

	/**
	 * A declared payload value when it is an enum member other than `unknown`, else ''.
	 *
	 * @param mixed    $value Payload value.
	 * @param string[] $allowed Allowed values.
	 * @return string
	 */
	private static function declared( $value, array $allowed ): string {
		$key = self::scalar_key( $value );
		return '' !== $key && 'unknown' !== $key && in_array( $key, $allowed, true ) ? $key : '';
	}

	/**
	 * A scalar payload value through sanitize_key(); '' for anything else.
	 *
	 * @param mixed $value Payload value.
	 * @return string
	 */
	private static function scalar_key( $value ): string {
		if ( ! is_string( $value ) && ! is_int( $value ) ) {
			return '';
		}
		return sanitize_key( strtolower( trim( (string) $value ) ) );
	}

	/**
	 * Clamp one value / provenance pair.
	 *
	 * @param mixed    $value      Stored value.
	 * @param mixed    $provenance Stored provenance.
	 * @param string[] $allowed    Allowed values.
	 * @return array{0:string,1:string}
	 */
	private static function clamp_pair( $value, $provenance, array $allowed ): array {
		$unknown = array( 'unknown', 'unknown' );
		if ( ! is_string( $value ) || ! is_string( $provenance ) ) {
			return $unknown;
		}
		if ( ! in_array( $value, $allowed, true ) || ! in_array( $provenance, self::PROVENANCES, true ) ) {
			return $unknown;
		}
		if ( 'unknown' === $value || 'unknown' === $provenance ) {
			return $unknown;
		}
		return array( $value, $provenance );
	}
}
