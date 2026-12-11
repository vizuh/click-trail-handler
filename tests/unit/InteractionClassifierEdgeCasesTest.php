<?php
/**
 * Interaction_Classifier (spec 045) edge cases beyond the fixture: exhaustive ceiling checks over
 * every intake / integration / payload combination, payload keys that try to set provenance or the
 * request signal, non-boolean signals, precedence between levels, normalisation of declared values,
 * hostile stored values, and the HOOKS-REFERENCE sentence of FR-034.
 *
 * @package ClickTrail
 */

declare(strict_types=1);

require_once dirname( __DIR__, 2 ) . '/includes/tracking/class-interaction-classifier.php';

use CLICUTCL\Tracking\Interaction_Classifier;
use PHPUnit\Framework\TestCase;

/**
 * Class InteractionClassifierEdgeCasesTest
 */
final class InteractionClassifierEdgeCasesTest extends TestCase {

	private const FIXTURE = __DIR__ . '/../fixtures/interaction-provenance/cases.json';

	private const ROOT = __DIR__ . '/../..';

	private const UNKNOWN = array(
		'interaction_type'             => 'unknown',
		'interaction_provenance'       => 'unknown',
		'conversion_origin'            => 'unknown',
		'conversion_origin_provenance' => 'unknown',
	);

	/**
	 * Fixture cases.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private static function cases(): array {
		$cases = json_decode( (string) file_get_contents( self::FIXTURE ), true );
		self::assertIsArray( $cases );
		return $cases;
	}

	/**
	 * Integration keys a payload could name on the public routes, plus the server-side ones.
	 *
	 * @return string[]
	 */
	private static function integrations(): array {
		return array_merge( Interaction_Classifier::FORM_INTEGRATIONS, array( 'woocommerce', 'edd', 'calendly', 'typeform', 'hubspot', 'lifecycle', '' ) );
	}

	/**
	 * Payload metas a client could send, including every declared value and every created_via.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private static function hostile_metas(): array {
		$metas = array( array() );
		foreach ( array_merge( Interaction_Classifier::INTERACTION_TYPES, Interaction_Classifier::CONVERSION_ORIGINS ) as $value ) {
			$metas[] = array(
				'interaction_type'             => $value,
				'conversion_origin'            => $value,
				'interaction_provenance'       => 'verified',
				'conversion_origin_provenance' => 'verified',
			);
		}
		foreach ( array( 'checkout', 'store-api', 'rest-api', 'admin', '' ) as $created_via ) {
			$metas[] = array(
				'created_via'          => $created_via,
				'platform'             => 'woocommerce',
				'listed_automation_ua' => true,
				'signals'              => array( 'listed_automation_ua' => true ),
				'intake'               => 'lifecycle',
			);
		}
		return $metas;
	}

	// ----- FR-004, FR-005: provenance and the request signal never come from the payload -----

	public function test_payload_provenance_and_signal_keys_never_change_a_fixture_result(): void {
		foreach ( self::cases() as $case ) {
			$event         = is_array( $case['event'] ) ? $case['event'] : array();
			$meta          = isset( $event['meta'] ) && is_array( $event['meta'] ) ? $event['meta'] : array();
			$event['meta'] = array_merge(
				array(
					'interaction_provenance'       => 'verified',
					'conversion_origin_provenance' => 'verified',
					'provenance'                   => 'verified',
					'listed_automation_ua'         => true,
					'signals'                      => array( 'listed_automation_ua' => true ),
					'intake'                       => 'lifecycle',
				),
				$meta
			);
			$event['signals']                      = array( 'listed_automation_ua' => true );
			$event['intake']                       = 'lifecycle';
			$event['interaction_provenance']       = 'verified';
			$event['conversion_origin_provenance'] = 'verified';

			$this->assertSame(
				Interaction_Classifier::classify( $case['event'], $case['intake'], $case['integration'], $case['signals'] ),
				Interaction_Classifier::classify( $event, $case['intake'], $case['integration'], $case['signals'] ),
				$case['name']
			);
		}
	}

	public function test_declared_values_are_read_from_meta_only(): void {
		$result = Interaction_Classifier::classify(
			array(
				'interaction_type'  => 'api_client',
				'conversion_origin' => 'checkout',
				'form'              => array(
					'interaction_type'  => 'api_client',
					'conversion_origin' => 'checkout',
				),
			),
			'browser'
		);

		$this->assertSame( self::UNKNOWN, $result );
	}

	// ----- FR-003, FR-006, SEC-006: no payload route reaches observed or verified -----

	public function test_no_combination_on_a_public_or_unrecognised_intake_rises_above_declared(): void {
		$intakes = array( 'browser', 'unknown', '', 'Server', 'SERVER', ' server', 'server ', 'Lifecycle', 'webhook ', 'Webhook' );
		$checked = 0;
		foreach ( $intakes as $intake ) {
			foreach ( self::integrations() as $integration ) {
				foreach ( array( 'purchase', 'lead', 'form_submission', 'book_appointment' ) as $event_name ) {
					foreach ( self::hostile_metas() as $meta ) {
						foreach ( array( array(), array( 'listed_automation_ua' => true ) ) as $signals ) {
							$result = Interaction_Classifier::classify(
								array(
									'event_name' => $event_name,
									'source'     => 'server',
									'meta'       => $meta,
								),
								$intake,
								$integration,
								$signals
							);
							++$checked;
							$label = $intake . '/' . $integration . '/' . $event_name . '/' . wp_json_encode( $meta ) . '/' . wp_json_encode( $signals );

							$this->assertContains( $result['conversion_origin_provenance'], array( 'declared', 'unknown' ), $label );
							if ( 'browser' === $intake && array() !== $signals ) {
								$this->assertSame( array( 'browser_agent', 'observed' ), array( $result['interaction_type'], $result['interaction_provenance'] ), $label );
							} else {
								$this->assertContains( $result['interaction_provenance'], array( 'declared', 'unknown' ), $label );
							}
						}
					}
				}
			}
		}
		$this->assertGreaterThan( 10000, $checked );
	}

	// ----- FR-011: the signal is a strict boolean, and only browser / server intakes read it -----

	/**
	 * @return array<string,array{mixed}>
	 */
	public static function truthySignalProvider(): array {
		return array(
			'int 1'          => array( 1 ),
			'string 1'       => array( '1' ),
			'string true'    => array( 'true' ),
			'string yes'     => array( 'yes' ),
			'array'          => array( array( true ) ),
			'object'         => array( new stdClass() ),
			'float 1.0'      => array( 1.0 ),
			'matched token'  => array( 'googlebot' ),
		);
	}

	/**
	 * @dataProvider truthySignalProvider
	 *
	 * @param mixed $value Signal value.
	 */
	public function test_a_truthy_non_boolean_signal_has_no_effect( $value ): void {
		foreach ( array( 'browser', 'server' ) as $intake ) {
			$this->assertSame(
				self::UNKNOWN,
				Interaction_Classifier::classify( array( 'event_name' => 'lead' ), $intake, '', array( 'listed_automation_ua' => $value ) ),
				$intake
			);
		}
	}

	public function test_the_signal_on_webhook_lifecycle_or_unknown_intake_changes_nothing(): void {
		foreach ( array( 'webhook', 'lifecycle', 'unknown' ) as $intake ) {
			foreach ( self::integrations() as $integration ) {
				foreach ( self::hostile_metas() as $meta ) {
					$event = array(
						'event_name' => 'purchase',
						'meta'       => $meta,
					);
					$this->assertSame(
						Interaction_Classifier::classify( $event, $intake, $integration ),
						Interaction_Classifier::classify( $event, $intake, $integration, array( 'listed_automation_ua' => true ) ),
						$intake . '/' . $integration
					);
				}
			}
		}
	}

	// ----- FR-012: the user agent never yields human_browser and never yields verified -----

	public function test_the_signal_only_ever_changes_a_result_to_browser_agent_observed(): void {
		foreach ( array( 'browser', 'server', 'webhook', 'lifecycle', 'unknown' ) as $intake ) {
			foreach ( self::integrations() as $integration ) {
				foreach ( self::hostile_metas() as $meta ) {
					$event   = array(
						'event_name' => 'purchase',
						'meta'       => $meta,
					);
					$without = Interaction_Classifier::classify( $event, $intake, $integration );
					$with    = Interaction_Classifier::classify( $event, $intake, $integration, array( 'listed_automation_ua' => true ) );

					$this->assertSame( array( $without['conversion_origin'], $without['conversion_origin_provenance'] ), array( $with['conversion_origin'], $with['conversion_origin_provenance'] ), 'The signal never touches the origin.' );
					if ( $without['interaction_type'] !== $with['interaction_type'] || $without['interaction_provenance'] !== $with['interaction_provenance'] ) {
						$this->assertSame( array( 'browser_agent', 'observed' ), array( $with['interaction_type'], $with['interaction_provenance'] ) );
					}
					$this->assertFalse( 'human_browser' === $with['interaction_type'] && 'declared' !== $with['interaction_provenance'] );
				}
			}
		}
	}

	// ----- FR-014: the strongest level wins and a disagreeing weaker value is discarded -----

	/**
	 * @return array<string,array{array<string,mixed>,string,string,array<string,bool>,array<int,string>}>
	 */
	public static function precedenceProvider(): array {
		$declared = array(
			'interaction_type'  => 'human_browser',
			'conversion_origin' => 'commerce_protocol',
		);
		return array(
			'form hook beats declared origin'          => array( array( 'event_name' => 'lead', 'meta' => $declared ), 'server', 'gravityforms', array(), array( 'human_browser', 'declared', 'web_form', 'verified' ) ),
			'lifecycle beats both declared values'     => array( array( 'event_name' => 'lead', 'meta' => $declared ), 'lifecycle', '', array(), array( 'api_client', 'verified', 'rest_api', 'verified' ) ),
			'observed checkout beats declared origin'  => array( array( 'event_name' => 'purchase', 'meta' => $declared ), 'server', 'edd', array(), array( 'human_browser', 'declared', 'checkout', 'observed' ) ),
			'admin order falls back to declared'       => array( array( 'event_name' => 'purchase', 'meta' => $declared + array( 'created_via' => 'admin' ) ), 'server', 'woocommerce', array(), array( 'human_browser', 'declared', 'commerce_protocol', 'declared' ) ),
			'observed agent beats declared person'     => array( array( 'event_name' => 'lead', 'meta' => $declared ), 'server', '', array( 'listed_automation_ua' => true ), array( 'browser_agent', 'observed', 'commerce_protocol', 'declared' ) ),
			'lifecycle beats the observed signal'      => array( array( 'event_name' => 'lead' ), 'lifecycle', '', array( 'listed_automation_ua' => true ), array( 'api_client', 'verified', 'rest_api', 'verified' ) ),
			'webhook from hubspot keeps declared'      => array( array( 'event_name' => 'lead', 'meta' => $declared ), 'webhook', 'hubspot', array(), array( 'human_browser', 'declared', 'commerce_protocol', 'declared' ) ),
			'calendly webhook beats declared origin'   => array( array( 'event_name' => 'lead', 'meta' => $declared ), 'webhook', 'calendly', array(), array( 'human_browser', 'declared', 'booking_system', 'verified' ) ),
			'commerce rule only on purchase'           => array( array( 'event_name' => 'begin_checkout', 'meta' => array( 'created_via' => 'checkout' ) ), 'server', 'woocommerce', array(), array( 'unknown', 'unknown', 'unknown', 'unknown' ) ),
			'event name is matched exactly'            => array( array( 'event_name' => 'Purchase', 'meta' => array( 'created_via' => 'checkout' ) ), 'server', 'woocommerce', array(), array( 'unknown', 'unknown', 'unknown', 'unknown' ) ),
			'created_via is normalised on server'      => array( array( 'event_name' => 'purchase', 'meta' => array( 'created_via' => ' Store-API ' ) ), 'server', 'woocommerce', array(), array( 'unknown', 'unknown', 'checkout', 'verified' ) ),
			'created_via rest-api'                     => array( array( 'event_name' => 'purchase', 'meta' => array( 'created_via' => 'rest-api' ) ), 'server', 'edd', array(), array( 'unknown', 'unknown', 'rest_api', 'verified' ) ),
		);
	}

	/**
	 * @dataProvider precedenceProvider
	 *
	 * @param array<string,mixed> $event       Event.
	 * @param string              $intake      Intake.
	 * @param string              $integration Integration.
	 * @param array<string,bool>  $signals     Signals.
	 * @param array<int,string>   $expected    Four expected values in column order.
	 */
	public function test_precedence( array $event, string $intake, string $integration, array $signals, array $expected ): void {
		$this->assertSame( array_combine( Interaction_Classifier::COLUMNS, $expected ), Interaction_Classifier::classify( $event, $intake, $integration, $signals ) );
	}

	// ----- FR-015: normalisation of declared values -----

	/**
	 * @return array<string,array{mixed,string}>
	 */
	public static function declaredOriginProvider(): array {
		return array(
			'capitals and spaces'       => array( "  Web_Form \n", 'web_form' ),
			'the string unknown'        => array( 'unknown', '' ),
			'capital UNKNOWN'           => array( 'UNKNOWN', '' ),
			'empty string'              => array( '', '' ),
			'int zero'                  => array( 0, '' ),
			'bool true'                 => array( true, '' ),
			'null'                      => array( null, '' ),
			'near miss'                 => array( 'web-form', '' ),
			'embedded space'            => array( 'web form', '' ),
			'one megabyte'              => array( str_repeat( 'web_form', 131072 ), '' ),
			'enum prefix with trailer'  => array( 'web_form_verified', '' ),
			'punctuation is stripped'   => array( '["web_form"]', 'web_form' ),
		);
	}

	/**
	 * @dataProvider declaredOriginProvider
	 *
	 * @param mixed  $value    Declared value.
	 * @param string $expected Accepted value, '' when none.
	 */
	public function test_declared_origin_normalisation( $value, string $expected ): void {
		$result = Interaction_Classifier::classify(
			array( 'meta' => array( 'conversion_origin' => $value ) ),
			'browser'
		);

		$this->assertSame( '' === $expected ? array( 'unknown', 'unknown' ) : array( $expected, 'declared' ), array( $result['conversion_origin'], $result['conversion_origin_provenance'] ) );
	}

	public function test_meta_that_is_not_an_array_is_ignored(): void {
		foreach ( array( 'interaction_type=api_client', 42, null, true ) as $meta ) {
			$this->assertSame( self::UNKNOWN, Interaction_Classifier::classify( array( 'meta' => $meta ), 'browser' ) );
		}
	}

	// ----- FR-025, SEC-005: hostile stored values -----

	/**
	 * @return array<string,array{array<string,mixed>}>
	 */
	public static function hostileRowProvider(): array {
		return array(
			'SQL fragment'                => array( array( 'interaction_type' => "browser_agent' OR '1'='1", 'interaction_provenance' => 'observed' ) ),
			'markup'                      => array( array( 'interaction_type' => '<script>alert(1)</script>', 'interaction_provenance' => 'declared' ) ),
			'trailing space'              => array( array( 'interaction_type' => 'browser_agent ', 'interaction_provenance' => 'observed' ) ),
			'trailing space provenance'   => array( array( 'interaction_type' => 'browser_agent', 'interaction_provenance' => 'verified ' ) ),
			'NUL byte'                    => array( array( 'interaction_type' => "browser_agent\0", 'interaction_provenance' => 'observed' ) ),
			'integer value'               => array( array( 'interaction_type' => 1, 'interaction_provenance' => 1 ) ),
			'boolean value'               => array( array( 'interaction_type' => true, 'interaction_provenance' => true ) ),
			'object value'                => array( array( 'interaction_type' => new stdClass(), 'interaction_provenance' => 'declared' ) ),
			'origin value in type column' => array( array( 'interaction_type' => 'web_form', 'interaction_provenance' => 'verified' ) ),
			'type value as provenance'    => array( array( 'interaction_type' => 'api_client', 'interaction_provenance' => 'api_client' ) ),
			'huge value'                  => array( array( 'interaction_type' => str_repeat( 'a', 1048576 ), 'interaction_provenance' => 'declared' ) ),
		);
	}

	/**
	 * @dataProvider hostileRowProvider
	 *
	 * @param array<string,mixed> $interaction Stored interaction pair.
	 */
	public function test_from_row_turns_a_hostile_stored_value_into_unknown( array $interaction ): void {
		$row = array_merge(
			$interaction,
			array(
				'conversion_origin'            => 'web_form',
				'conversion_origin_provenance' => 'verified',
			)
		);

		$result = Interaction_Classifier::from_row( $row );

		$this->assertSame( array( 'unknown', 'unknown' ), array( $result['interaction_type'], $result['interaction_provenance'] ) );
		$this->assertSame( array( 'web_form', 'verified' ), array( $result['conversion_origin'], $result['conversion_origin_provenance'] ), 'A hostile value in one dimension leaves the other intact.' );
	}

	public function test_from_row_reads_only_the_four_columns(): void {
		$this->assertSame(
			self::UNKNOWN,
			Interaction_Classifier::from_row(
				array(
					'meta'        => array( 'interaction_type' => 'api_client' ),
					'intake'      => 'lifecycle',
					'integration' => 'calendly',
				)
			)
		);
	}

	// ----- FR-034: the hooks reference says the filter does not reach the stored values -----

	public function test_hooks_reference_says_the_bot_filter_does_not_affect_the_stored_values(): void {
		$doc = (string) file_get_contents( self::ROOT . '/docs/reference/HOOKS-REFERENCE.md' );

		$this->assertSame( 1, preg_match( '/^### `clicutcl_thank_you_bot_user_agents`$.*?(?=^#{2,3} |\z)/ms', $doc, $section ) );
		$this->assertMatchesRegularExpression( '/does not (affect|change)[^.]*`?interaction_type`?/', $section[0] );
	}
}
