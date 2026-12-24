<?php
/**
 * WooCommerce and EDD decide the consent of a server-side order event from the same inputs.
 *
 * `WooCommerce::get_order_consent_authority()` and `Edd::get_order_consent_authority()` return true / false
 * for an explicit decision taken from the order's checkout snapshot or the policy, and null to leave it to
 * the live consent cookie of the current request. Every row runs through both. The only allowed differences
 * are the ones known_differences() names.
 *
 * @package ClickTrail
 */

declare(strict_types=1);

namespace {
	use CLICUTCL\Consent\Snapshot_V1;
	use CLICUTCL\Integrations\Edd;
	use CLICUTCL\Integrations\WooCommerce;
	use PHPUnit\Framework\TestCase;

	/**
	 * @runTestsInSeparateProcesses
	 * @preserveGlobalState disabled
	 */
	final class OrderConsentAuthorityParityTest extends TestCase {
		private const ORDER_ID = 701;

		private const CONTEXTS  = array( 'front-end', 'wp-admin', 'admin-ajax', 'REST', 'cron', 'WP-CLI' );
		private const COOKIES   = array( 'none', 'granted', 'denied' );
		private const SNAPSHOTS = array( 'none', 'granted', 'denied', 'unanswered', 'not needed', 'expired grant', 'expired denial', 'malformed' );
		private const POLICIES  = array( 'not required', 'required', 'geo, requester outside' );

		/**
		 * Rows where the two copies return different answers today, as `policy | context | cookie | snapshot`
		 * => array( WooCommerce, EDD ).
		 *
		 * One cause: `Edd::is_customer_request_context()` counts admin-ajax and REST as the buyer's own
		 * request, because EDD takes checkouts through both (`wp_ajax_edd_process_checkout`, its gateway REST
		 * routes). WooCommerce counts neither and follows the order's snapshot or the policy there. A staff
		 * request can reach EDD's status hook this way too (the order abilities over REST in EDD 3.7.3), and
		 * its cookie is not the buyer's. So on those two contexts EDD:
		 *
		 * - with a consent cookie, denies when the snapshot holds an unexpired denial (WooCommerce agrees while
		 *   consent is required) and otherwise follows that cookie (null), unless this request needs consent and
		 *   the snapshot holds no unexpired grant: then it denies, as WooCommerce does except for an expired
		 *   grant, whose expiry WooCommerce does not check
		 * - without one, honours a snapshot that does not grant even when the policy is off
		 * - without one, in geo mode with no usable snapshot, asks whether the requester's location needs
		 *   consent, where WooCommerce treats the unknown buyer location as needing it
		 *
		 * This list records current behaviour; it does not approve it. Shrink it when a copy changes.
		 *
		 * @return array<string,array{bool|null,bool|null}>
		 */
		private static function known_differences(): array {
			$rows = array();

			foreach ( array( 'admin-ajax', 'REST' ) as $context ) {
				foreach ( array( 'granted', 'denied' ) as $cookie ) {
					foreach ( array_diff( self::SNAPSHOTS, array( 'denied' ) ) as $snapshot ) {
						$rows[ "not required | $context | $cookie | $snapshot" ]          = array( true, null );
						$rows[ "geo, requester outside | $context | $cookie | $snapshot" ] = array( in_array( $snapshot, array( 'granted', 'not needed', 'expired grant' ), true ), null );
					}
					$rows[ "required | $context | $cookie | granted" ]       = array( true, null );
					$rows[ "required | $context | $cookie | not needed" ]    = array( true, null );
					$rows[ "required | $context | $cookie | expired grant" ] = array( true, false );
					$rows[ "not required | $context | $cookie | denied" ]    = array( true, false );
				}
				foreach ( array( 'denied', 'unanswered', 'expired denial' ) as $snapshot ) {
					$rows[ "not required | $context | none | $snapshot" ] = array( true, false );
				}
				foreach ( array( 'none', 'malformed' ) as $snapshot ) {
					$rows[ "geo, requester outside | $context | none | $snapshot" ] = array( false, true );
				}
			}

			return $rows;
		}

		protected function setUp(): void {
			require_once dirname( __DIR__ ) . '/helpers/consent-mode-settings-stub.php';
			require_once dirname( __DIR__ ) . '/helpers/edd-functions.php';
			foreach ( array(
				'Consent/class-decision-v1.php',
				'Consent/class-resolver-v1.php',
				'Consent/class-snapshot-v1.php',
				'server-side/class-consent.php',
				'Core/class-attribution-provider.php',
				'privacy/class-woo-order-privacy.php',
				'privacy/class-edd-order-privacy.php',
				'integrations/class-woocommerce.php',
				'integrations/class-edd.php',
			) as $file ) {
				require_once dirname( __DIR__, 2 ) . '/includes/' . $file;
			}

			// Process-local request-context functions.
			if ( ! function_exists( 'is_admin' ) ) {
				function is_admin() {
					return ! empty( $GLOBALS['clicktrail_test_is_admin'] );
				}
			}
			if ( ! function_exists( 'wp_doing_ajax' ) ) {
				function wp_doing_ajax() {
					return ! empty( $GLOBALS['clicktrail_test_doing_ajax'] );
				}
			}
		}

		/**
		 * One process per request context: REST_REQUEST and WP_CLI are constants.
		 *
		 * @return array<string,array{string}>
		 */
		public static function contexts(): array {
			return array_combine(
				self::CONTEXTS,
				array_map(
					static function ( string $context ): array {
						return array( $context );
					},
					self::CONTEXTS
				)
			);
		}

		/**
		 * @dataProvider contexts
		 */
		public function test_the_same_request_and_order_give_the_same_authority_outside_the_known_differences( string $context ): void {
			$this->enter( $context );

			$woo         = new \ReflectionMethod( WooCommerce::class, 'get_order_consent_authority' );
			$edd         = new \ReflectionMethod( Edd::class, 'get_order_consent_authority' );
			$differences = array();
			$answers     = array();
			$woo->setAccessible( true );
			$edd->setAccessible( true );

			foreach ( self::POLICIES as $policy ) {
				$GLOBALS['clicktrail_test_consent_mode_enabled'] = 'not required' !== $policy;
				$GLOBALS['clicktrail_test_consent_required']     = 'required' === $policy;
				$GLOBALS['clicktrail_test_consent_mode']         = 'required' === $policy ? 'strict' : 'geo';

				foreach ( self::COOKIES as $cookie ) {
					$_COOKIE = 'none' === $cookie ? array() : array( 'production_consent' => $cookie );

					foreach ( self::SNAPSHOTS as $snapshot ) {
						$stored = $this->snapshot( $snapshot );

						$GLOBALS['clicktrail_test_edd_meta'][ self::ORDER_ID ] = '' === $stored ? array() : array( Edd::CONSENT_META_KEY => $stored );

						$from_woo = $woo->invoke( new WooCommerce(), $this->woo_order( $stored ) );
						$from_edd = $edd->invoke( new Edd(), self::ORDER_ID );

						$answers[] = $from_woo;
						if ( $from_woo !== $from_edd ) {
							$differences[ "$policy | $context | $cookie | $snapshot" ] = array( $from_woo, $from_edd );
						}
					}
				}
			}

			$this->assertCount( 72, $answers );
			$this->assertContains( true, $answers, 'The matrix reaches a grant.' );
			$this->assertContains( false, $answers, 'The matrix reaches a denial.' );

			$known = array_filter(
				self::known_differences(),
				static function ( string $row ) use ( $context ): bool {
					return false !== strpos( $row, " | $context | " );
				},
				ARRAY_FILTER_USE_KEY
			);
			ksort( $known );
			ksort( $differences );
			$this->assertSame( $known, $differences, 'Rows as policy | context | cookie | snapshot => ( WooCommerce, EDD ).' );
		}

		private function enter( string $context ): void {
			$GLOBALS['clicktrail_test_is_admin']   = in_array( $context, array( 'wp-admin', 'admin-ajax' ), true );
			$GLOBALS['clicktrail_test_doing_ajax'] = 'admin-ajax' === $context;
			$GLOBALS['clicktrail_test_doing_cron'] = 'cron' === $context;
			if ( 'REST' === $context ) {
				define( 'REST_REQUEST', true );
			}
			if ( 'WP-CLI' === $context ) {
				define( 'WP_CLI', true );
			}
		}

		private function snapshot( string $kind ): string {
			if ( 'none' === $kind ) {
				return '';
			}
			if ( 'malformed' === $kind ) {
				return '{not json';
			}
			if ( 'unanswered' === $kind ) {
				// Consent was required and the buyer had not answered yet.
				return (string) wp_json_encode( Snapshot_V1::capture( array(), true ) );
			}

			$state    = array(
				'marketing' => in_array( $kind, array( 'granted', 'expired grant' ), true ),
				'analytics' => in_array( $kind, array( 'granted', 'expired grant' ), true ),
			);
			$snapshot = Snapshot_V1::capture( $state, 'not needed' !== $kind );
			if ( in_array( $kind, array( 'expired grant', 'expired denial' ), true ) ) {
				$snapshot['expires_at'] = time() - 60;
			}
			return (string) wp_json_encode( $snapshot );
		}

		private function woo_order( string $consent ): object {
			return new class( $consent ) {
				private string $consent;

				public function __construct( string $consent ) {
					$this->consent = $consent;
				}

				public function get_meta( $key, $single = true ) {
					return WooCommerce::CONSENT_META_KEY === $key ? $this->consent : '';
				}
			};
		}
	}
}
