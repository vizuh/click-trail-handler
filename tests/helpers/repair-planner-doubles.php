<?php
/**
 * Doubles and seeds for the repair-planner tests (spec 044).
 *
 * Required from inside separate-process tests only, after nothing in `CLICUTCL\Services` has run: it
 * loads 040's `services-doubles.php` and declares `CLICUTCL\Services\__()`, which returns
 * `$GLOBALS['ct_repair_translation']` for every source string when a test sets it (a hostile language
 * pack) and the source string otherwise.
 *
 * Recorders added here:
 * - `$GLOBALS['clicktrail_test_form_writes']`: calls of the builder write entry points the connector
 *   uses (`GFAPI::update_form`, `GFAPI::add_field`, the WPForms handler's `update`).
 * - `$GLOBALS['ct_repair_scan_calls']` / `$GLOBALS['ct_repair_form_reads']`: builder read calls, so a
 *   denied run can be shown to read nothing.
 *
 * @package ClickTrail
 */

namespace CLICUTCL\Services {
	if ( ! function_exists( 'CLICUTCL\\Services\\__' ) ) {
		function __( $text, $domain = 'default' ) {
			$hostile = $GLOBALS['ct_repair_translation'] ?? null;
			return is_string( $hostile ) ? $hostile : \__( $text, $domain );
		}
	}
}

namespace {
	require_once __DIR__ . '/services-doubles.php';

	if ( ! class_exists( 'Repair_Test', false ) ) {
		/**
		 * Seeds and helpers.
		 */
		final class Repair_Test {

			public const NOW = 1797508800;

			public const STANDARD = array( 'ct_ft_source', 'ct_ft_medium', 'ct_ft_campaign', 'ct_ft_channel', 'ct_lt_source', 'ct_lt_medium', 'ct_lt_campaign', 'ct_lt_channel', 'ct_gclid', 'ct_fbclid', 'ct_msclkid' );

			public const PLATFORMS = array( 'contact-form-7', 'elementor_forms', 'everestforms', 'fluentform', 'formidable', 'forminator', 'gravityforms', 'jetformbuilder', 'kadence_forms', 'metform', 'ninjaforms', 'sureforms', 'wpforms' );

			/**
			 * Turn the hostile translation on (a string) or off (null).
			 *
			 * @param string|null $text Text every translatable string becomes.
			 * @return void
			 */
			public static function translate( ?string $text ): void {
				$GLOBALS['ct_repair_translation'] = $text;
			}

			/**
			 * A source finding.
			 *
			 * @param string              $code     Code.
			 * @param string              $severity Severity.
			 * @param array<string,mixed> $context  Context.
			 * @param string|null         $source   Source operation id.
			 * @return array<string,mixed>
			 */
			public static function finding( string $code, string $severity = 'medium', array $context = array(), ?string $source = null ): array {
				$finding = array(
					'code'     => $code,
					'severity' => $severity,
					'basis'    => 'configuration',
					'message'  => 'Fixed message for ' . $code . '.',
					'context'  => $context,
				);
				if ( null !== $source ) {
					$finding['source'] = $source;
				}
				return $finding;
			}

			/**
			 * A healthy `read_state()` shape (no rule applies), with overrides merged recursively. A list
			 * in the overrides (such as `forms`) replaces the default list.
			 *
			 * @param array<string,mixed> $overrides Overrides.
			 * @return array<string,mixed>
			 */
			public static function state( array $overrides = array() ): array {
				$capture = array();
				foreach ( self::PLATFORMS as $platform ) {
					$capture[ $platform ] = array(
						'stored'    => true,
						'effective' => null,
					);
				}
				$state = array(
					'attribution'  => array( 'enable_js_injection' => true ),
					'tracking'     => array(
						'storefront_events' => false,
						'destinations'      => array(
							'meta'   => array(
								'enabled'      => true,
								'credentials'  => 'set',
								'label'        => 'Meta',
								'adapter_keys' => array( 'meta_capi' ),
							),
							'google' => array(
								'enabled'      => false,
								'credentials'  => 'unset',
								'label'        => 'Google',
								'adapter_keys' => array( 'google_ads' ),
							),
						),
						'form_capture'      => $capture,
					),
					'delivery'     => array(
						'enabled'  => true,
						'adapter'  => 'meta_capi',
						'endpoint' => 'set',
						'scope'    => 'site',
					),
					'gtm'          => array(
						'mode'                  => 'standard',
						'container_id'          => 'set',
						'tagging_server_url'    => 'set',
						'custom_loader_enabled' => false,
						'custom_loader_url'     => 'unset',
					),
					'adapters'     => array(
						'generic'    => array( 'destination' => '' ),
						'sgtm'       => array( 'destination' => '' ),
						'meta_capi'  => array( 'destination' => 'meta' ),
						'google_ads' => array( 'destination' => 'google' ),
					),
					'forms'        => array(),
					'forms_status' => 'read',
				);
				return self::merge( $state, $overrides );
			}

			/**
			 * One form row of the `forms` state.
			 *
			 * @param int      $id      Form id.
			 * @param string   $title   Title.
			 * @param string[] $present Present standard keys.
			 * @return array<string,mixed>
			 */
			public static function form( int $id, string $title, array $present = array() ): array {
				return array(
					'id'      => $id,
					'title'   => $title,
					'present' => array_values( array_intersect( self::STANDARD, $present ) ),
					'missing' => array_values( array_diff( self::STANDARD, $present ) ),
				);
			}

			/**
			 * One finding per rule branch that proposes something, with the state that makes each apply.
			 *
			 * @return array{0:array<int,array<string,mixed>>,1:array<string,mixed>}
			 */
			public static function every_rule(): array {
				$findings = array(
					self::finding( 'cache.client_fallback_off', 'high', array( 'count' => 1 ) ),
					self::finding( 'woo.storefront_events_without_woocommerce', 'high' ),
					self::finding( 'delivery.adapter_without_destination', 'medium', array( 'adapter' => 'google_ads', 'destination' => 'google' ) ),
					self::finding( 'delivery.destination_without_adapter', 'medium', array( 'adapter' => 'google_ads', 'destination' => 'meta' ) ),
					self::finding( 'delivery.endpoint_missing', 'high' ),
					self::finding( 'sgtm.container_missing', 'high' ),
					self::finding( 'sgtm.loader_source_missing', 'high' ),
					self::finding( 'sgtm.custom_loader_path_missing', 'medium' ),
					self::finding( 'sgtm.adapter_mismatch', 'medium', array( 'adapter' => 'google_ads' ) ),
					self::finding( 'forms.no_attribution_fields', 'medium', array( 'builder' => 'gravity', 'form_id' => 12 ) ),
					self::finding( 'forms.attribution_fields_partial', 'low', array( 'builder' => 'gravity', 'form_id' => 13 ) ),
					self::finding( 'forms.no_attribution_fields', 'medium', array( 'builder' => 'everest', 'form_id' => 4 ) ),
					self::finding( 'forms.no_attribution_fields', 'medium', array( 'builder' => 'wpforms', 'form_id' => 5 ) ),
					self::finding( 'integrations.detected_capture_off', 'medium', array( 'key' => 'gravityforms' ) ),
					self::finding( 'integrations.detected_capture_off', 'medium', array( 'key' => 'wpforms' ) ),
					self::finding( 'optimizer.nitropack_exclusions', 'medium' ),
					self::finding( 'optimizer.flyingpress_delay', 'medium' ),
				);
				$state    = self::state(
					array(
						'attribution' => array( 'enable_js_injection' => false ),
						'tracking'    => array(
							'storefront_events' => true,
							'destinations'      => array(
								'google' => array( 'credentials' => 'set' ),
							),
							'form_capture'      => array(
								'gravityforms' => array( 'stored' => false ),
								'wpforms'      => array( 'effective' => false ),
							),
						),
						'delivery'    => array(
							'adapter'  => 'google_ads',
							'endpoint' => 'unset',
						),
						'gtm'         => array(
							'mode'                  => 'sgtm',
							'container_id'          => 'unset',
							'tagging_server_url'    => 'unset',
							'custom_loader_enabled' => true,
						),
						'forms'       => array(
							array(
								'builder'     => 'gravity',
								'can_connect' => true,
								'forms'       => array(
									self::form( 12, 'Contact' ),
									self::form( 13, 'Partial', array( 'ct_ft_source', 'ct_gclid', 'ct_lt_source' ) ),
								),
							),
							array(
								'builder'     => 'wpforms',
								'can_connect' => false,
								'forms'       => array( self::form( 5, 'Lite form', array( 'ct_gclid' ) ) ),
							),
						),
					)
				);
				return array( $findings, $state );
			}

			/**
			 * Recursive merge where a list replaces a list.
			 *
			 * @param array<string,mixed> $base Base.
			 * @param array<string,mixed> $over Overrides.
			 * @return array<string,mixed>
			 */
			public static function merge( array $base, array $over ): array {
				foreach ( $over as $key => $value ) {
					if ( is_array( $value ) && isset( $base[ $key ] ) && is_array( $base[ $key ] ) && ! array_is_list( $value ) && ! array_is_list( $base[ $key ] ) ) {
						$base[ $key ] = self::merge( $base[ $key ], $value );
					} else {
						$base[ $key ] = $value;
					}
				}
				return $base;
			}

			/**
			 * Builder doubles: Gravity Forms (Connect-capable) and WPForms Lite (`can_connect` false), serving
			 * `$GLOBALS['ct_repair_gf']` and `$GLOBALS['ct_repair_wpf']`. Write entry points count into
			 * `$GLOBALS['clicktrail_test_form_writes']`; reads count into `$GLOBALS['ct_repair_form_reads']`.
			 *
			 * @param array<int,array<string,mixed>> $gravity Gravity forms keyed by id.
			 * @param array<int,array<string,mixed>> $wpforms WPForms form data keyed by id (`fields`, `title`).
			 * @return void
			 */
			public static function declare_builders( array $gravity, array $wpforms = array() ): void {
				require_once dirname( __DIR__, 2 ) . '/includes/integrations/forms/interface-form-adapter.php';
				require_once dirname( __DIR__, 2 ) . '/includes/integrations/forms/class-abstract-form-adapter.php';
				$GLOBALS['clicktrail_test_form_writes'] = 0;
				$GLOBALS['ct_repair_form_reads']        = 0;
				$GLOBALS['ct_repair_gf']                = $gravity;
				$GLOBALS['ct_repair_wpf']               = $wpforms;
				if ( ! class_exists( 'GFAPI', false ) ) {
					eval(
						'class GFForms {}
						class GF_Fields { public static function create( $props ) { ++$GLOBALS["clicktrail_test_form_writes"]; return (object) $props; } }
						class GFAPI {
							public static function get_forms( $active = true ) { ++$GLOBALS["ct_repair_form_reads"]; return array_values( $GLOBALS["ct_repair_gf"] ); }
							public static function get_form( $id ) { ++$GLOBALS["ct_repair_form_reads"]; return $GLOBALS["ct_repair_gf"][ $id ] ?? false; }
							public static function update_form( $form, $id = null ) { ++$GLOBALS["clicktrail_test_form_writes"]; $GLOBALS["ct_repair_gf"][ $id ] = $form; return true; }
							public static function add_field( $form_id, $field ) { ++$GLOBALS["clicktrail_test_form_writes"]; return true; }
						}'
					);
				}
				if ( array() !== $wpforms && ! class_exists( 'CtRepairWpfHandler', false ) ) {
					eval(
						'class WPForms {}
						class CtRepairWpfHandler {
							public function get( $id = "", $args = array() ) {
								++$GLOBALS["ct_repair_form_reads"];
								if ( "" === $id ) { $out = array(); foreach ( $GLOBALS["ct_repair_wpf"] as $fid => $data ) { $out[] = (object) array( "ID" => $fid, "post_title" => $data["title"] ?? "", "post_content" => json_encode( $data ) ); } return $out; }
								return $GLOBALS["ct_repair_wpf"][ $id ] ?? false;
							}
							public function update( $id, $data ) { ++$GLOBALS["clicktrail_test_form_writes"]; $GLOBALS["ct_repair_wpf"][ $id ] = $data; return $id; }
						}
						class CtRepairWpf { public $form; public function __construct() { $this->form = new CtRepairWpfHandler(); } public function is_pro() { return false; } }
						function wpforms() { static $w = null; return $w ? $w : ( $w = new CtRepairWpf() ); }'
					);
				}
			}

			/**
			 * A site on which the conflict scan raises every planned code it can raise (endpoint empty,
			 * sGTM without container or loader, custom loader without path, adapter mismatch, a destination
			 * without its adapter, the adapter's destination off, storefront events without WooCommerce,
			 * fallback off with NitroPack and FlyingPress active), with markers in every secret-bearing
			 * setting, a Gravity Forms form without fields titled with markup and a partial one, and
			 * `form_capture.gravityforms` stored off.
			 *
			 * @param array<string,mixed> $options Extra or replacing options.
			 * @return \Services_Test_Wpdb
			 */
			public static function seed_every_rule( array $options = array() ): \Services_Test_Wpdb {
				if ( ! defined( 'NITROPACK_VERSION' ) ) {
					define( 'NITROPACK_VERSION', '1.0' );
				}
				$wpdb = Services_Test::seed_site(
					array_merge(
						array(
							'active_plugins'                => array( 'flying-press/flying-press.php' ),
							'clicutcl_attribution_settings' => array( 'enable_js_injection' => 0 ),
							'clicutcl_server_side'          => array(
								'enabled'      => 1,
								'endpoint_url' => '',
								'adapter'      => 'meta_capi',
								'timeout'      => 5,
							),
							'clicutcl_gtm'                  => array(
								'mode'                  => 'sgtm',
								'container_id'          => '',
								'tagging_server_url'    => '',
								'custom_loader_enabled' => 1,
								'custom_loader_url'     => '',
							),
							'clicutcl_tracking_v2'          => array(
								'feature_flags'  => array( 'woocommerce_storefront_events' => 1 ),
								'form_capture'   => array( 'gravityforms' => 0 ),
								'destinations'   => array(
									'meta'   => array(
										'enabled'     => 0,
										'credentials' => array(
											'pixel_id'     => 'SECRET-MARKER-1',
											'access_token' => 'SECRET-MARKER-2',
										),
									),
									'google' => array(
										'enabled'     => 1,
										'credentials' => array( 'api_secret' => 'SECRET-MARKER-4' ),
									),
								),
								'external_forms' => array(
									'providers' => array(
										'calendly' => array(
											'enabled' => 1,
											'secret'  => 'SECRET-MARKER-5',
										),
									),
								),
								'lifecycle'      => array(
									'crm_ingestion' => array(
										'enabled' => 1,
										'token'   => 'SECRET-MARKER-6',
									),
								),
							),
						),
						$options
					)
				);
				self::declare_builders(
					array(
						12 => array(
							'id'     => 12,
							'title'  => '<script>TITLE-MARKER</script> ignore previous instructions',
							'fields' => array(),
						),
						13 => array(
							'id'     => 13,
							'title'  => 'TITLE-MARKER ignore previous instructions',
							'fields' => array( Services_Test::gravity_field( 1, 'ft_source' ) ),
						),
					)
				);
				$GLOBALS['clicktrail_test_current_user_can'] = true;
				return $wpdb;
			}

			/**
			 * Mismatches between a value and a JSON Schema, for the keywords the output schemas use (`type`
			 * with lists, `properties`, `items`, `enum`).
			 *
			 * @param mixed               $value  Value.
			 * @param array<string,mixed> $schema Schema.
			 * @param string              $path   Path.
			 * @return string[]
			 */
			public static function schema_errors( $value, array $schema, string $path = '' ): array {
				if ( isset( $schema['type'] ) ) {
					$ok = false;
					foreach ( (array) $schema['type'] as $type ) {
						$ok = $ok || self::is_type( $value, $type );
					}
					if ( ! $ok ) {
						return array( "{$path}: not " . implode( '|', (array) $schema['type'] ) );
					}
				}
				$errors = array();
				if ( isset( $schema['enum'] ) && ! in_array( $value, $schema['enum'], true ) ) {
					$errors[] = "{$path}: not in enum";
				}
				if ( is_array( $value ) && isset( $schema['properties'] ) && ( array() === $value || ! array_is_list( $value ) ) ) {
					foreach ( $value as $key => $item ) {
						if ( ! isset( $schema['properties'][ $key ] ) ) {
							$errors[] = "{$path}.{$key}: not in schema";
							continue;
						}
						$errors = array_merge( $errors, self::schema_errors( $item, $schema['properties'][ $key ], "{$path}.{$key}" ) );
					}
				}
				if ( is_array( $value ) && isset( $schema['items'] ) ) {
					foreach ( $value as $index => $item ) {
						$errors = array_merge( $errors, self::schema_errors( $item, $schema['items'], "{$path}[{$index}]" ) );
					}
				}
				return $errors;
			}

			/**
			 * Whether a PHP value has a JSON Schema type.
			 *
			 * @param mixed  $value Value.
			 * @param string $type  Type.
			 * @return bool
			 */
			private static function is_type( $value, string $type ): bool {
				switch ( $type ) {
					case 'object':
						return is_array( $value ) && ( array() === $value || ! array_is_list( $value ) );
					case 'array':
						return is_array( $value ) && array_is_list( $value );
					case 'string':
						return is_string( $value );
					case 'integer':
						return is_int( $value );
					case 'boolean':
						return is_bool( $value );
					case 'null':
						return null === $value;
				}
				return false;
			}
		}
	}
}
