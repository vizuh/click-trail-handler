<?php
/**
 * Doubles for the Site Health tests of spec 043.
 *
 * Loaded with `require_once` from inside test methods (or `setUp()`), never at file scope: every
 * global function here is declared only when no other test file declared it first, so the file is
 * safe in the shared PHPUnit process. It also loads the classes `Admin\SiteHealth` reads, so a test
 * needs no autoloader.
 *
 * - `Site_Health_Test::seed_result()` builds a `Services\Result` through the public API of spec 040.
 * - `Site_Health_Test::resolver()` returns the `SiteHealth` resolver seam: the seeded result for a
 *   listed service class, a `\LogicException` for any other class, and a call count per class in
 *   `Site_Health_Test::$calls`.
 * - `Site_Health_Test::copied_report()` reproduces the rule of `WP_Debug_Data::format()` for the
 *   "Copy site info to clipboard" text: `debug`, else `value`, of every field whose `private` is not
 *   `true`.
 * - `Site_Health_Test::validate_issue_data()` ports `validateIssueData()` of `wp-admin/js/site-health.js`.
 *
 * No `add_filter()` is declared here: other test files declare their own recording one when none
 * exists. The hook recorder (`$GLOBALS['clicktrail_test_site_health_hooks']`) and a translation double
 * are declared in the `CLICUTCL\Admin` namespace by `site-health-admin-namespace.php`, which only
 * separate-process tests may load.
 *
 * @package ClickTrail
 */

namespace {
	$ct_site_health_root = dirname( __DIR__, 2 );

	if ( ! defined( 'CLICUTCL_DIR' ) ) {
		define( 'CLICUTCL_DIR', $ct_site_health_root . '/' );
	}

	foreach (
		array(
			'includes/Services/class-result.php',
			'includes/Services/class-access.php',
			'includes/Services/class-redactor.php',
			'includes/Services/class-tracking-health-service.php',
			'includes/Services/class-form-inspection-service.php',
			'includes/Services/class-integrations-service.php',
			'includes/Services/class-consent-check-service.php',
			'includes/Services/class-delivery-health-service.php',
			'includes/Services/class-compatibility-service.php',
			'includes/Services/class-status-service.php',
			'includes/Core/class-cookie-scope.php',
			'includes/Core/Storage/class-option-cache.php',
			'includes/settings/class-attribution-settings.php',
			'includes/integrations/class-optimizer-compat.php',
			'includes/admin/class-setup-detector.php',
			'includes/Intelligence/class-order-attribution-coverage.php',
			'includes/admin/class-sitehealth.php',
		) as $ct_site_health_file
	) {
		require_once $ct_site_health_root . '/' . $ct_site_health_file;
	}

	if ( ! function_exists( 'esc_html' ) ) {
		function esc_html( $text ) {
			return htmlspecialchars( (string) $text, ENT_QUOTES );
		}
	}
	if ( ! function_exists( 'esc_html__' ) ) {
		function esc_html__( $text, $domain = 'default' ) {
			return htmlspecialchars( (string) $text, ENT_QUOTES );
		}
	}
	if ( ! function_exists( '_n' ) ) {
		function _n( $single, $plural, $number, $domain = 'default' ) {
			return 1 === (int) $number ? $single : $plural;
		}
	}
	if ( ! function_exists( 'number_format_i18n' ) ) {
		function number_format_i18n( $number, $decimals = 0 ) {
			return number_format( (float) $number, (int) $decimals );
		}
	}

	if ( ! class_exists( 'Site_Health_Test' ) ) {
		/**
		 * Seeds and checks shared by `SiteHealthServiceTestsTest` and `SiteHealthDebugInformationTest`.
		 */
		final class Site_Health_Test {
			/**
			 * Service class => number of times the resolver was asked for it.
			 *
			 * @var array<string,int>
			 */
			public static $calls = array();

			/**
			 * A `Services\Result` with the given data, findings and evidence.
			 *
			 * @param string                         $schema   Schema id.
			 * @param array<string,mixed>            $data     Data object.
			 * @param array<int,array<int|string,mixed>> $findings Each `array( code, severity, basis[, context] )`.
			 * @param array<int,array<int,mixed>>    $evidence Each `array( id, basis )`.
			 * @return \CLICUTCL\Services\Result
			 */
			public static function seed_result( string $schema, array $data, array $findings = array(), array $evidence = array() ): \CLICUTCL\Services\Result {
				$result = new \CLICUTCL\Services\Result( $schema, 1797508800 );
				$result->set_data( $data );
				foreach ( $findings as $finding ) {
					$result->add_finding( (string) $finding[0], (string) $finding[1], (string) $finding[2], 'Seeded finding.', isset( $finding[3] ) ? (array) $finding[3] : array() );
				}
				foreach ( $evidence as $item ) {
					$result->add_evidence( (string) $item[0], (string) $item[1], null, 'Seeded evidence.' );
				}
				return $result;
			}

			/**
			 * Resolver for `new SiteHealth( $resolver )`.
			 *
			 * A value that is a `\Throwable` is thrown instead of returned.
			 *
			 * @param array<string,mixed> $results_by_class Service class => Result or Throwable.
			 * @return callable
			 */
			public static function resolver( array $results_by_class ): callable {
				self::$calls = array();
				return static function ( string $service_class ) use ( $results_by_class ) {
					self::$calls[ $service_class ] = ( self::$calls[ $service_class ] ?? 0 ) + 1;
					if ( ! array_key_exists( $service_class, $results_by_class ) ) {
						throw new \LogicException( 'Unexpected service: ' . $service_class );
					}
					$value = $results_by_class[ $service_class ];
					if ( $value instanceof \Throwable ) {
						throw $value;
					}
					return $value;
				};
			}

			/**
			 * Text of the "Copy site info to clipboard" report for one section, by core's rule.
			 *
			 * @param array<string,mixed> $section Section.
			 * @return string
			 */
			public static function copied_report( array $section ): string {
				if ( ! empty( $section['private'] ) ) {
					return '';
				}
				$lines = array();
				foreach ( (array) ( $section['fields'] ?? array() ) as $key => $field ) {
					if ( isset( $field['private'] ) && true === $field['private'] ) {
						continue;
					}
					$value = $field['debug'] ?? $field['value'];
					if ( is_array( $value ) ) {
						$parts = array();
						foreach ( $value as $sub_key => $sub_value ) {
							$parts[] = $sub_key . ': ' . $sub_value;
						}
						$value = implode( ', ', $parts );
					}
					$lines[] = $key . ': ' . $value;
				}
				return implode( "\n", $lines );
			}

			/**
			 * PHP port of `validateIssueData()` in `wp-admin/js/site-health.js` (6.5-branch and trunk):
			 * a result is listed only when `test`, `label` and `description` are strings.
			 *
			 * @param mixed $issue Result.
			 * @return bool
			 */
			public static function validate_issue_data( $issue ): bool {
				return is_array( $issue )
					&& isset( $issue['test'], $issue['label'], $issue['description'] )
					&& is_string( $issue['test'] )
					&& is_string( $issue['label'] )
					&& is_string( $issue['description'] );
			}
		}
	}
}
