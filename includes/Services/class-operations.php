<?php
/**
 * Operations catalog and the guarded entry point.
 *
 * @package ClickTrail
 */

namespace CLICUTCL\Services;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The catalog every surface reads (spec 040 US4) and `run()`, the one guarded entry point for external
 * callers: it checks access first, then validates and clamps input, then calls the service.
 *
 * Providers are classes with `public static function operations(): array` returning definitions:
 * `id`, `ability`, `cli`, `label`, `description`, `schema`, `input_schema`, `output_schema`,
 * `capability`, `readonly`, `callable` and, optionally, `input_rules` (per-property `min`/`max` and
 * `format` `date` or `key`, enforced here and not exported, because the input schemas carry no bounds).
 */
final class Operations {

	/**
	 * Default providers. `Repair_Operations` arrives in spec 044; until then it is skipped.
	 */
	public const PROVIDERS = array(
		Core_Operations::class,
		'CLICUTCL\\Services\\Repair_Operations',
	);

	/**
	 * Names held for later slices. A provider that supplies one makes it available.
	 */
	public const RESERVED = array(
		'plan-repair'  => array(
			'ability' => 'clicktrail/plan-repair',
			'cli'     => 'repair plan',
		),
		'run-test'     => array(
			'ability' => 'clicktrail/run-test',
			'cli'     => null,
		),
		'apply-repair' => array(
			'ability' => 'clicktrail/apply-repair',
			'cli'     => null,
		),
	);

	/**
	 * Version of the exported catalog format.
	 */
	public const CONTRACT = 1;

	/**
	 * Keys of a definition that are not exported.
	 */
	private const PRIVATE_KEYS = array( 'callable', 'input_rules' );

	/**
	 * Provider list in use; null means PROVIDERS.
	 *
	 * @var string[]|null
	 */
	private static $providers = null;

	/**
	 * Catalogs built so far, keyed by the provider list.
	 *
	 * @var array<string,array<string,array<string,mixed>>>
	 */
	private static $memo = array();

	/**
	 * Replace the provider list for this process.
	 *
	 * @internal Tests only.
	 *
	 * @param string[] $class_names Provider classes.
	 * @return void
	 */
	public static function use_providers( array $class_names ): void {
		self::$providers = array_values( array_map( 'strval', $class_names ) );
	}

	/**
	 * Back to PROVIDERS, memo cleared.
	 *
	 * @internal Tests only.
	 *
	 * @return void
	 */
	public static function reset(): void {
		self::$providers = null;
		self::$memo      = array();
	}

	/**
	 * Every available operation, keyed by id, in provider order. The first provider that supplies an id
	 * wins.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function all(): array {
		$providers = self::$providers ?? self::PROVIDERS;
		$key       = implode( '|', $providers );
		if ( isset( self::$memo[ $key ] ) ) {
			return self::$memo[ $key ];
		}

		$catalog = array();
		foreach ( $providers as $provider ) {
			foreach ( self::provided_by( $provider ) as $definition ) {
				$id = (string) ( $definition['id'] ?? '' );
				if ( '' !== $id && ! isset( $catalog[ $id ] ) ) {
					$catalog[ $id ] = $definition;
				}
			}
		}

		self::$memo[ $key ] = $catalog;
		return $catalog;
	}

	/**
	 * One operation definition.
	 *
	 * @param string $id Operation id.
	 * @return array<string,mixed>|null
	 */
	public static function get( string $id ): ?array {
		$all = self::all();
		return $all[ $id ] ?? null;
	}

	/**
	 * Reserved names no provider supplies.
	 *
	 * @return array<int,array{id:string,ability:string,cli:?string,status:string}>
	 */
	public static function reserved(): array {
		return self::reserved_except( array_keys( self::all() ) );
	}

	/**
	 * The catalog of one provider as data: no callable, no rules, untranslated labels when no
	 * translation is loaded. This is the shape of `docs/reference/agent-operations/<provider>.json`.
	 *
	 * @param string $provider_class Provider class.
	 * @return array<string,mixed>
	 */
	public static function export( string $provider_class ): array {
		$operations = array();
		foreach ( self::provided_by( $provider_class ) as $definition ) {
			foreach ( self::PRIVATE_KEYS as $private ) {
				unset( $definition[ $private ] );
			}
			$operations[] = $definition;
		}

		$short = substr( (string) strrchr( '\\' . $provider_class, '\\' ), 1 );

		return array(
			'provider'   => strtolower( (string) preg_replace( '/_Operations$/', '', $short ) ),
			'contract'   => self::CONTRACT,
			'capability' => Access::CAPABILITY,
			'operations' => $operations,
			'reserved'   => self::reserved_except( array_column( $operations, 'id' ) ),
		);
	}

	/**
	 * Run an operation for an external caller.
	 *
	 * Order: access check, then unknown or unavailable id, then input validation and clamping, then the
	 * service. Unknown input keys are ignored.
	 *
	 * @param string              $id     Operation id.
	 * @param array<string,mixed> $input  Raw input.
	 * @param Access              $access Access gate of the caller.
	 * @param int|null            $now    Generation time (Unix); defaults to now.
	 * @return array<string,mixed>|\WP_Error Envelope, or an error with `status` in its data.
	 */
	public static function run( string $id, array $input, Access $access, ?int $now = null ) {
		$allowed = $access->check( Access::CAPABILITY );
		if ( true !== $allowed ) {
			return $allowed;
		}

		$operation = self::get( $id );
		if ( null === $operation ) {
			if ( isset( self::RESERVED[ $id ] ) ) {
				return new \WP_Error(
					'clicktrail_operation_unavailable',
					__( 'This operation is not available in this version of ClickTrail.', 'click-trail-handler' ),
					array( 'status' => 501 )
				);
			}
			return new \WP_Error(
				'clicktrail_operation_unknown',
				__( 'Unknown ClickTrail operation.', 'click-trail-handler' ),
				array( 'status' => 404 )
			);
		}

		$capability = (string) ( $operation['capability'] ?? Access::CAPABILITY );
		if ( Access::CAPABILITY !== $capability ) {
			$allowed = $access->check( $capability );
			if ( true !== $allowed ) {
				return $allowed;
			}
		}

		$warnings = array();
		$clean    = self::validate(
			isset( $operation['input_schema'] ) && is_array( $operation['input_schema'] ) ? $operation['input_schema'] : array(),
			isset( $operation['input_rules'] ) && is_array( $operation['input_rules'] ) ? $operation['input_rules'] : array(),
			$input,
			$warnings
		);
		if ( $clean instanceof \WP_Error ) {
			return $clean;
		}

		$result = call_user_func( $operation['callable'], $clean, $now ?? time() );
		foreach ( $warnings as $field ) {
			$result->add_warning(
				'input.clamped',
				Redactor::text(
					Redactor::fill(
						/* translators: %s: input field name. */
						__( 'The value of %s was outside its bounds and was clamped.', 'click-trail-handler' ),
						'The value of %s was outside its bounds and was clamped.',
						array( $field )
					),
					Result::MAX_MESSAGE
				)
			);
		}

		return $result->to_array();
	}

	/**
	 * Definitions a provider supplies; none when the class is missing or has no `operations()`.
	 *
	 * @param string $provider Provider class.
	 * @return array<int,array<string,mixed>>
	 */
	private static function provided_by( string $provider ): array {
		if ( ! class_exists( $provider ) ) {
			return array();
		}
		$callback = array( $provider, 'operations' );
		if ( ! is_callable( $callback ) ) {
			return array();
		}
		$definitions = call_user_func( $callback );
		return is_array( $definitions ) ? array_values( array_filter( $definitions, 'is_array' ) ) : array();
	}

	/**
	 * Reserved names minus the given ids.
	 *
	 * @param string[] $supplied Ids supplied.
	 * @return array<int,array{id:string,ability:string,cli:?string,status:string}>
	 */
	private static function reserved_except( array $supplied ): array {
		$out = array();
		foreach ( self::RESERVED as $id => $names ) {
			if ( in_array( $id, $supplied, true ) ) {
				continue;
			}
			$out[] = array(
				'id'      => $id,
				'ability' => $names['ability'],
				'cli'     => $names['cli'],
				'status'  => 'planned',
			);
		}
		return $out;
	}

	/**
	 * Validate input against an input schema and its rules. Enums, dates and keys reject; numbers clamp.
	 *
	 * @param array<string,mixed> $schema   Input schema.
	 * @param array<string,mixed> $rules    Per-property `min`, `max`, `format`.
	 * @param array<string,mixed> $input    Raw input.
	 * @param string[]            $clamped  Names of clamped fields (by reference).
	 * @return array<string,mixed>|\WP_Error
	 */
	private static function validate( array $schema, array $rules, array $input, array &$clamped ) {
		$clean      = array();
		$properties = isset( $schema['properties'] ) && is_array( $schema['properties'] ) ? $schema['properties'] : array();

		foreach ( $properties as $name => $property ) {
			$name  = (string) $name;
			$rule  = isset( $rules[ $name ] ) && is_array( $rules[ $name ] ) ? $rules[ $name ] : array();
			$value = array_key_exists( $name, $input ) ? $input[ $name ] : ( $property['default'] ?? null );
			$type  = (string) ( $property['type'] ?? 'string' );

			if ( 'integer' === $type ) {
				$value = self::to_integer( $value );
				if ( ! is_int( $value ) ) {
					return self::invalid( $name );
				}
				$bounded = $value;
				if ( isset( $rule['min'] ) ) {
					$bounded = max( (int) $rule['min'], $bounded );
				}
				if ( isset( $rule['max'] ) ) {
					$bounded = min( (int) $rule['max'], $bounded );
				}
				if ( $bounded !== $value ) {
					$clamped[] = $name;
				}
				$clean[ $name ] = $bounded;
				continue;
			}

			if ( 'boolean' === $type ) {
				if ( is_bool( $value ) ) {
					$clean[ $name ] = $value;
				} elseif ( in_array( $value, array( 0, 1, '0', '1', 'true', 'false' ), true ) ) {
					$clean[ $name ] = in_array( $value, array( 1, '1', 'true' ), true );
				} else {
					return self::invalid( $name );
				}
				continue;
			}

			if ( is_int( $value ) ) {
				$value = (string) $value;
			}
			if ( ! is_string( $value ) ) {
				return self::invalid( $name );
			}
			if ( isset( $property['enum'] ) && is_array( $property['enum'] ) && ! in_array( $value, $property['enum'], true ) ) {
				return self::invalid( $name );
			}
			$format = (string) ( $rule['format'] ?? ( $property['format'] ?? '' ) );
			if ( 'date' === $format && '' !== $value && ! self::is_date( $value ) ) {
				return self::invalid( $name );
			}
			if ( 'key' === $format && '' !== $value && 1 !== preg_match( '/^[a-z0-9_-]{1,40}$/', $value ) ) {
				return self::invalid( $name );
			}
			$clean[ $name ] = $value;
		}

		return $clean;
	}

	/**
	 * An integer input as an int, or null when it is not a whole number.
	 *
	 * Accepts ints, integral finite floats and digit strings with an optional sign (WP-CLI passes every
	 * value as a string). A whole number beyond the int range saturates at PHP_INT_MAX / PHP_INT_MIN, so
	 * an out-of-range number is clamped by the rules, never rejected (FR-021).
	 *
	 * @param mixed $value Raw value.
	 * @return int|null
	 */
	private static function to_integer( $value ): ?int {
		if ( is_int( $value ) ) {
			return $value;
		}
		if ( is_float( $value ) ) {
			if ( ! is_finite( $value ) || floor( $value ) !== $value ) {
				return null;
			}
			if ( $value >= (float) PHP_INT_MAX ) {
				return PHP_INT_MAX;
			}
			return $value <= (float) PHP_INT_MIN ? PHP_INT_MIN : (int) $value;
		}
		if ( ! is_string( $value ) || 1 !== preg_match( '/^([+-]?)0*(\d+)$/', trim( $value ), $parts ) ) {
			return null;
		}
		$negative = '-' === $parts[1];
		if ( strlen( $parts[2] ) > 18 ) {
			return $negative ? PHP_INT_MIN : PHP_INT_MAX;
		}
		return $negative ? - (int) $parts[2] : (int) $parts[2];
	}

	/**
	 * Whether a string is a real calendar date `YYYY-MM-DD`.
	 *
	 * @param string $value Value.
	 * @return bool
	 */
	private static function is_date( string $value ): bool {
		if ( 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $parts ) ) {
			return false;
		}
		return checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] );
	}

	/**
	 * The invalid-input error for a field.
	 *
	 * @param string $field Field name.
	 * @return \WP_Error
	 */
	private static function invalid( string $field ): \WP_Error {
		return new \WP_Error(
			'clicktrail_invalid_input',
			Redactor::text(
				Redactor::fill(
					/* translators: %s: input field name. */
					__( 'Invalid value for %s.', 'click-trail-handler' ),
					'Invalid value for %s.',
					array( $field )
				),
				Result::MAX_MESSAGE
			),
			array(
				'status' => 400,
				'field'  => $field,
			)
		);
	}
}
