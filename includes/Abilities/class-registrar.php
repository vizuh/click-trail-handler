<?php
/**
 * Abilities API adapter for the operations catalog.
 *
 * @package ClickTrail
 */

namespace CLICUTCL\Abilities;

use CLICUTCL\Services\Access;
use CLICUTCL\Services\Operations;
use CLICUTCL\Services\Result;
use CLICUTCL\Tracking\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers each read-only catalog operation as a `clicktrail/*` ability (spec 041).
 *
 * Started by `Services\Surfaces::boot()` at plugin load. Does nothing below WordPress 6.9 (no Abilities
 * API) and registers nothing while `feature_flags.abilities_enabled` is off. Holds no business logic:
 * every ability returns the envelope `Operations::run` builds, in the JSON shape of `Result::json_shape()`.
 */
final class Registrar {

	/**
	 * Ability category slug.
	 */
	public const CATEGORY = 'clicktrail';

	/**
	 * Feature flag (option `clicutcl_tracking_v2`, `feature_flags`) that turns the abilities on.
	 */
	public const ENABLED_FLAG = 'abilities_enabled';

	/**
	 * Valid ability name: the `clicktrail` namespace and one lowercase slug.
	 */
	private const NAME_PATTERN = '/^clicktrail\/[a-z0-9-]+\z/';

	/**
	 * Whether register() attached the registration callbacks in this request.
	 *
	 * @var bool
	 */
	private static $hooked = false;

	/**
	 * Attach the registration callbacks when the Abilities API exists. Reads no setting and builds no
	 * catalog: it runs at plugin load, before translations are available.
	 *
	 * @return void
	 */
	public static function register(): void {
		if ( ! function_exists( 'wp_register_ability' ) || ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}

		add_action( 'wp_abilities_api_categories_init', array( self::class, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( self::class, 'register_abilities' ) );
		self::$hooked = true;
	}

	/**
	 * Whether ClickTrail can register its abilities in this request: register() found the whole
	 * Abilities API at plugin load and attached its callbacks. The one availability answer for every
	 * caller (the settings toggle, `get-compatibility`, Site Health), so none of them reports the API
	 * as usable when it was supplied too late, by a plugin that loads after ClickTrail, or only in part.
	 *
	 * @return bool
	 */
	public static function available(): bool {
		return self::$hooked;
	}

	/**
	 * Register the `clicktrail` category. Callback of `wp_abilities_api_categories_init`.
	 *
	 * @return void
	 */
	public static function register_category(): void {
		if ( ! Settings::feature_enabled( self::ENABLED_FLAG ) ) {
			return;
		}

		wp_register_ability_category(
			self::CATEGORY,
			array(
				'label'       => __( 'ClickTrail', 'click-trail-handler' ),
				'description' => __( 'Read-only ClickTrail diagnostics: status, integrations, tracking, attribution, conversions, delivery, forms, consent and compatibility.', 'click-trail-handler' ),
			)
		);
	}

	/**
	 * Register one ability per registrable catalog operation, in catalog order. Callback of
	 * `wp_abilities_api_init`. The first operation with a given ability name wins.
	 *
	 * @return void
	 */
	public static function register_abilities(): void {
		if ( ! Settings::feature_enabled( self::ENABLED_FLAG ) ) {
			return;
		}

		$seen = array();
		foreach ( Operations::all() as $operation ) {
			if ( ! self::is_registrable( $operation ) ) {
				continue;
			}
			$name = (string) $operation['ability'];
			if ( isset( $seen[ $name ] ) ) {
				continue;
			}
			$seen[ $name ] = true;

			wp_register_ability( $name, self::ability_args( $operation, true ) );
		}
	}

	/**
	 * Whether an operation definition can become an ability: read-only, not a planned entry, runnable
	 * and named `clicktrail/<slug>`.
	 *
	 * @param array<string,mixed> $operation Operation definition.
	 * @return bool
	 */
	public static function is_registrable( array $operation ): bool {
		if ( true !== ( $operation['readonly'] ?? null ) ) {
			return false;
		}
		if ( 'planned' === ( $operation['status'] ?? null ) ) {
			return false;
		}
		if ( ! isset( $operation['id'] ) || ! is_string( $operation['id'] ) || '' === $operation['id'] ) {
			return false;
		}
		if ( ! isset( $operation['callable'] ) || ! is_callable( $operation['callable'] ) ) {
			return false;
		}
		$name = $operation['ability'] ?? null;

		return is_string( $name ) && 1 === preg_match( self::NAME_PATTERN, $name );
	}

	/**
	 * Registration arguments of one operation. Pure: reads no setting and calls no Abilities API function.
	 *
	 * `required_capabilities` is not passed: it exists only from WordPress 7.2.0, and the 6.9
	 * `WP_Ability` constructor reports every unknown argument with `_doing_it_wrong()`. The permission
	 * callback is the one permission mechanism on every supported version.
	 *
	 * @param array<string,mixed> $operation Operation definition.
	 * @param bool                $exposed   Value of `meta.show_in_rest`.
	 * @return array<string,mixed>
	 */
	public static function ability_args( array $operation, bool $exposed ): array {
		$id         = (string) ( $operation['id'] ?? '' );
		$capability = isset( $operation['capability'] ) && is_string( $operation['capability'] ) && '' !== $operation['capability']
			? $operation['capability']
			: Access::CAPABILITY;

		// Never the runtime gate of Access: in a WP-CLI process with no user it is operator mode, and an
		// ability can be reached there by code that is not the operator's own command (wp eval, an MCP
		// STDIO transport, a cron run). Abilities always check the current user's capability.
		$access = Access::for_current_user();

		return array(
			'label'               => (string) ( $operation['label'] ?? '' ),
			'description'         => (string) ( $operation['description'] ?? '' ),
			'category'            => self::CATEGORY,
			'input_schema'        => self::input_schema( isset( $operation['input_schema'] ) && is_array( $operation['input_schema'] ) ? $operation['input_schema'] : array() ),
			'output_schema'       => isset( $operation['output_schema'] ) && is_array( $operation['output_schema'] ) ? $operation['output_schema'] : array(),
			'execute_callback'    => static function ( $input = null ) use ( $id, $access ) {
				try {
					$result = Operations::run( $id, is_array( $input ) ? $input : array(), $access );
					// The same document as `wp clicktrail ... --format=json`: empty objects stay `{}` in REST.
					return is_array( $result ) ? Result::json_shape( $result ) : $result;
				} catch ( \Throwable $e ) {
					return new \WP_Error(
						'clicktrail_ability_failed',
						__( 'The ClickTrail operation could not be completed.', 'click-trail-handler' ),
						array( 'status' => 500 )
					);
				}
			},
			// A boolean, never the WP_Error from check(): WordPress 6.9 WP_Ability::execute() logs
			// _doing_it_wrong() whenever a permission callback returns a WP_Error.
			'permission_callback' => static function () use ( $capability, $access ): bool {
				return true === $access->check( $capability );
			},
			'meta'                => array(
				'annotations'  => array(
					'readonly'    => true,
					'destructive' => false,
					'idempotent'  => true,
				),
				'show_in_rest' => $exposed,
				'public'       => false,
			),
		);
	}

	/**
	 * The catalog input schema as an object schema with a top-level default, so that WordPress can
	 * substitute the default for a null input. An empty `properties` is dropped: PHP encodes it as the
	 * JSON array `[]`, which is not a valid JSON Schema, and core only turns the top-level `default`
	 * into an object. It is not cast to an object because core's validator reads `properties` as an
	 * array. Dropping it removes no bound. Every other keyword is kept as the catalog declares it.
	 *
	 * @param array<string,mixed> $schema Catalog input schema.
	 * @return array<string,mixed>
	 */
	private static function input_schema( array $schema ): array {
		$schema['type'] = 'object';
		if ( isset( $schema['properties'] ) && array() === $schema['properties'] ) {
			unset( $schema['properties'] );
		}
		if ( ! array_key_exists( 'default', $schema ) ) {
			$schema['default'] = array();
		}
		return $schema;
	}
}
