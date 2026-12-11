<?php
/**
 * WP-CLI surface: `wp clicktrail ...` commands over the operations catalog.
 *
 * @package ClickTrail
 */

namespace CLICUTCL\CLI;

use CLICUTCL\Services\Access;
use CLICUTCL\Services\Operations;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Thin adapter from the spec 040 operations catalog to WP-CLI (spec 042).
 *
 * Every catalog operation that is read-only, callable and has a CLI path becomes `wp clicktrail <path>`;
 * a reserved name with a CLI path becomes a command that answers "not available". A command turns its
 * flags into typed input, calls `Operations::run` with the gate of `Access::from_runtime` and prints the
 * envelope as one JSON line or as a plain summary. Exit codes: 0 for any envelope, 1 for an error,
 * 2 when the doctor's status is at or above `--fail-on`.
 *
 * No business logic, query, option read or data field lives here. The class has no public non-static
 * method: WP-CLI turns the public non-static methods of a class registered as a command into
 * subcommands (`CommandFactory::is_good_method()`, read in WP-CLI v2.12.0), and the class is
 * registered as the container of the `clicktrail` command and its groups.
 */
final class Commands {

	/**
	 * Top-level command.
	 */
	public const ROOT = 'clicktrail';

	/**
	 * Accepted `--format` values.
	 */
	public const FORMATS = array( 'table', 'json' );

	/**
	 * Exit code of a gated operation at or above its threshold.
	 */
	public const EXIT_GATED = 2;

	/**
	 * Operation ids whose envelope status can set exit code 2; they get `--fail-on`.
	 */
	public const EXIT_GATE = array( 'doctor' );

	/**
	 * Order of the envelope statuses used by the gate.
	 */
	public const STATUS_RANK = array(
		'ok'        => 0,
		'attention' => 1,
		'critical'  => 2,
	);

	/**
	 * Accepted `--fail-on` values.
	 */
	public const FAIL_ON = array( 'critical', 'attention' );

	/**
	 * Default `--fail-on` threshold.
	 */
	public const FAIL_ON_DEFAULT = 'critical';

	/**
	 * Flags of the command itself, never input fields.
	 */
	public const COMMAND_FLAGS = array( 'format', 'fail-on' );

	/**
	 * CLI name of a field, used only when the schema has no field of the alias name.
	 */
	public const FLAG_ALIASES = array( 'per_page' => 'limit' );

	/**
	 * Input bounds: bytes of a string value, items of a list value.
	 */
	public const MAX_STRING = 200;
	public const MAX_LIST   = 50;

	/**
	 * Summary bounds: characters of a cell, characters of a message or description, tables and rows
	 * per invocation.
	 */
	public const MAX_CELL   = 120;
	public const MAX_TEXT   = 400;
	public const MAX_TABLES = 20;
	public const MAX_ROWS   = 500;

	/**
	 * Path pattern: one or two lowercase words.
	 */
	private const PATH_PATTERN = '/^[a-z][a-z0-9-]*( [a-z][a-z0-9-]*)?\z/';

	/**
	 * Schema types that can be set from a flag.
	 */
	private const FLAG_TYPES = array( 'integer', 'string', 'boolean', 'array' );

	/**
	 * Static only.
	 */
	private function __construct() {
	}

	/**
	 * Add the `init` hook that registers the commands, in a WP-CLI process only.
	 *
	 * Called by `Services\Surfaces::boot()` at plugin load. Outside WP-CLI it does nothing: no hook, no
	 * catalog, no option read.
	 *
	 * @return void
	 */
	public static function register(): void {
		if ( ! ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'WP_CLI' ) ) ) {
			return;
		}

		add_action( 'init', array( self::class, 'add_commands' ), 10 );
	}

	/**
	 * Register the root command, the groups of two-word paths, then the leaves, so that WP-CLI defers
	 * no addition. Runs on `init`, where the catalog's translated labels may be built.
	 *
	 * @return void
	 */
	public static function add_commands(): void {
		$map = self::command_map();

		\WP_CLI::add_command(
			self::ROOT,
			self::class,
			array(
				'shortdesc' => 'Read-only ClickTrail status and diagnostics.',
				'longdesc'  => '',
			)
		);

		$groups = array();
		foreach ( array_keys( $map ) as $path ) {
			$space = strpos( $path, ' ' );
			if ( false === $space ) {
				continue;
			}
			$group = substr( $path, 0, $space );
			if ( isset( $groups[ $group ] ) || isset( $map[ $group ] ) ) {
				continue;
			}
			$groups[ $group ] = true;
			\WP_CLI::add_command(
				self::ROOT . ' ' . $group,
				self::class,
				array(
					'shortdesc' => 'ClickTrail ' . $group . ' commands (read-only).',
					'longdesc'  => '',
				)
			);
		}

		foreach ( $map as $path => $entry ) {
			$path = (string) $path;
			\WP_CLI::add_command(
				self::ROOT . ' ' . $path,
				static function ( $args, $assoc_args ) use ( $path ): void {
					self::run( $path, (array) $args, (array) $assoc_args );
				},
				array(
					'shortdesc' => $entry['shortdesc'],
					'synopsis'  => $entry['synopsis'],
				)
			);
		}
	}

	/**
	 * CLI path => command entry, in catalog order: runnable operations, then reserved names no provider
	 * supplies. Pure apart from reading the catalog.
	 *
	 * @return array<string,array{id:string,available:bool,shortdesc:string,input_schema:array<string,mixed>,synopsis:array<int,array<string,mixed>>}>
	 */
	public static function command_map(): array {
		$map = array();

		foreach ( Operations::all() as $operation ) {
			if ( ! self::is_command( $operation ) ) {
				continue;
			}
			$path = (string) $operation['cli'];
			if ( self::collides( $map, $path ) ) {
				continue;
			}
			$id           = (string) ( $operation['id'] ?? '' );
			$schema       = isset( $operation['input_schema'] ) && is_array( $operation['input_schema'] ) ? $operation['input_schema'] : self::empty_schema();
			$map[ $path ] = array(
				'id'           => $id,
				'available'    => true,
				'shortdesc'    => self::clean( $operation['label'] ?? $id, self::MAX_TEXT ),
				'input_schema' => $schema,
				'synopsis'     => self::synopsis( $schema, in_array( $id, self::EXIT_GATE, true ) ),
			);
		}

		foreach ( Operations::reserved() as $reserved ) {
			$path = $reserved['cli'] ?? null;
			if ( ! is_string( $path ) || 1 !== preg_match( self::PATH_PATTERN, $path ) || self::collides( $map, $path ) ) {
				continue;
			}
			$map[ $path ] = array(
				'id'           => (string) $reserved['id'],
				'available'    => false,
				'shortdesc'    => 'Not available in this version of ClickTrail.',
				'input_schema' => self::empty_schema(),
				'synopsis'     => self::synopsis( self::empty_schema() ),
			);
		}

		return $map;
	}

	/**
	 * Whether a path cannot be added to the map: it is already there, it is one word and names the group
	 * of a two-word path already there, or it is two words under a one-word command already there. A
	 * one-word command is a leaf and WP-CLI cannot add a subcommand to a leaf, so the later path is
	 * skipped (first wins, as for duplicates).
	 *
	 * @param array<string,mixed> $map  Map built so far.
	 * @param string              $path Valid CLI path.
	 * @return bool
	 */
	private static function collides( array $map, string $path ): bool {
		if ( isset( $map[ $path ] ) ) {
			return true;
		}
		$space = strpos( $path, ' ' );
		if ( false !== $space ) {
			return isset( $map[ substr( $path, 0, $space ) ] );
		}
		foreach ( array_keys( $map ) as $existing ) {
			if ( 0 === strpos( (string) $existing, $path . ' ' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether one catalog operation becomes a command: read-only, a valid CLI path and a callable.
	 *
	 * @param array<string,mixed> $operation Operation definition.
	 * @return bool
	 */
	public static function is_command( array $operation ): bool {
		if ( true !== ( $operation['readonly'] ?? null ) ) {
			return false;
		}
		$path = $operation['cli'] ?? null;
		if ( ! is_string( $path ) || 1 !== preg_match( self::PATH_PATTERN, $path ) ) {
			return false;
		}
		return isset( $operation['callable'] ) && is_callable( $operation['callable'] );
	}

	/**
	 * WP-CLI synopsis for an input schema: one entry per settable field, one entry per other accepted
	 * spelling of a field, then `--format`, then, for a gated operation, `--fail-on`. Operation fields
	 * carry no `default` or `options`, so WP-CLI injects nothing into the input and the service stays the
	 * only validator.
	 *
	 * WP-CLI rejects a flag that is not in the synopsis before the handler runs
	 * (`SynopsisValidator::unknown_assoc()`), so every spelling `input_from_flags()` accepts is listed.
	 * Every value flag is marked `value.optional`: otherwise WP-CLI only warns about a value flag typed
	 * without a value and drops it (`SynopsisValidator::validate_assoc()`), and the command would run
	 * with the default (for `--fail-on`, the weaker gate). With it, the bare flag reaches the handler as
	 * `true` and is rejected with exit 1. Read in WP-CLI v2.12.0.
	 *
	 * @param array<string,mixed> $input_schema Input schema.
	 * @param bool                $gated        Whether the operation is in EXIT_GATE.
	 * @return array<int,array<string,mixed>>
	 */
	public static function synopsis( array $input_schema, bool $gated = false ): array {
		$synopsis = array();
		$extra    = array();
		foreach ( self::fields( $input_schema, $gated ) as $field ) {
			$synopsis[] = self::synopsis_entry( $field['type'], $field['flag'], self::describe( $field['property'] ) );
			foreach ( $field['spellings'] as $spelling ) {
				if ( $spelling !== $field['flag'] ) {
					$extra[] = self::synopsis_entry( $field['type'], $spelling, 'Same as --' . $field['flag'] . '.' );
				}
			}
		}
		$synopsis = array_merge( $synopsis, $extra );

		$synopsis[] = self::synopsis_entry( 'string', 'format', 'Output format.' ) + array(
			'default' => 'table',
			'options' => self::FORMATS,
		);

		if ( $gated ) {
			$synopsis[] = self::synopsis_entry( 'string', 'fail-on', 'Exit with code 2 when the status is at or above this level. Needs a value.' ) + array(
				'default' => self::FAIL_ON_DEFAULT,
				'options' => self::FAIL_ON,
			);
		}

		return $synopsis;
	}

	/**
	 * One optional synopsis entry: a `flag` for a boolean, else an `assoc` whose value WP-CLI passes
	 * through even when missing (see `synopsis()`).
	 *
	 * @param string $type        Schema type.
	 * @param string $name        Flag name.
	 * @param string $description Help text.
	 * @return array<string,mixed>
	 */
	private static function synopsis_entry( string $type, string $name, string $description ): array {
		if ( 'boolean' === $type ) {
			return array(
				'type'        => 'flag',
				'name'        => $name,
				'optional'    => true,
				'description' => $description,
			);
		}
		return array(
			'type'        => 'assoc',
			'name'        => $name,
			'optional'    => true,
			'value'       => array( 'optional' => true ),
			'description' => $description,
		);
	}

	/**
	 * Exit code for an envelope status: EXIT_GATED when the operation is gated and the status is at or
	 * above the threshold, else 0. An unknown status, or a threshold outside FAIL_ON, gives 0. Pure.
	 *
	 * @param string $id      Operation id.
	 * @param string $status  Envelope status.
	 * @param string $fail_on Threshold.
	 * @return int
	 */
	public static function exit_code( string $id, string $status, string $fail_on = self::FAIL_ON_DEFAULT ): int {
		if ( ! in_array( $id, self::EXIT_GATE, true ) || ! in_array( $fail_on, self::FAIL_ON, true ) || ! isset( self::STATUS_RANK[ $status ] ) ) {
			return 0;
		}
		return self::STATUS_RANK[ $status ] >= self::STATUS_RANK[ $fail_on ] ? self::EXIT_GATED : 0;
	}

	/**
	 * Typed input from WP-CLI flags. Only flags the caller passed are in the result; nothing is clamped,
	 * defaulted or dropped. `format` is never an input field. Pure.
	 *
	 * @param array<string,mixed> $input_schema Input schema.
	 * @param array<string,mixed> $assoc_args   Flags as WP-CLI passes them.
	 * @param bool                $gated        Whether the operation is in EXIT_GATE (then `fail_on` is
	 *                                          not a field either).
	 * @return array<string,mixed>|\WP_Error `clicktrail_cli_invalid_flag` with `flag` in its data.
	 */
	public static function input_from_flags( array $input_schema, array $assoc_args, bool $gated = false ) {
		$fields   = self::fields( $input_schema, $gated );
		$spelling = array();
		foreach ( $fields as $name => $field ) {
			foreach ( $field['spellings'] as $flag ) {
				$spelling[ $flag ] = $name;
			}
		}

		unset( $assoc_args['format'] );

		$input = array();
		foreach ( $assoc_args as $flag => $value ) {
			$flag = (string) $flag;
			if ( ! isset( $spelling[ $flag ] ) ) {
				return self::invalid_flag( $flag );
			}
			$name  = $spelling[ $flag ];
			$field = $fields[ $name ];
			if ( array_key_exists( $name, $input ) ) {
				return self::invalid_flag( $field['flag'] );
			}
			$converted = self::convert( $field['type'], $value );
			if ( null === $converted ) {
				return self::invalid_flag( $field['flag'] );
			}
			$input[ $name ] = $converted;
		}

		return $input;
	}

	/**
	 * Run one operation for the current WP-CLI caller. No output. The access gate is built here, on
	 * every call, so it sees the user WP-CLI set for `--user`.
	 *
	 * @param string              $id    Operation id.
	 * @param array<string,mixed> $input Typed input.
	 * @param int|null            $now   Generation time (Unix); defaults to now.
	 * @return array<string,mixed>|\WP_Error Envelope, the service's error, or `clicktrail_cli_failed`.
	 */
	public static function execute( string $id, array $input, ?int $now = null ) {
		try {
			return Operations::run( $id, $input, Access::from_runtime(), $now );
		} catch ( \Throwable ) {
			return new \WP_Error( 'clicktrail_cli_failed', 'ClickTrail could not complete the operation.' );
		}
	}

	/**
	 * The envelope as one line of JSON: empty `data` and empty finding `context` as `{}`, slashes
	 * unescaped, non-ASCII escaped (so the line is ASCII), zero fractions kept so that decoding gives
	 * the envelope back.
	 *
	 * @param array<string,mixed> $envelope Envelope.
	 * @return string JSON, or '' when encoding fails.
	 */
	public static function encode( array $envelope ): string {
		if ( array_key_exists( 'data', $envelope ) && array() === $envelope['data'] ) {
			$envelope['data'] = new \stdClass();
		}
		if ( isset( $envelope['findings'] ) && is_array( $envelope['findings'] ) ) {
			foreach ( $envelope['findings'] as $i => $finding ) {
				if ( is_array( $finding ) && array_key_exists( 'context', $finding ) && array() === $finding['context'] ) {
					$envelope['findings'][ $i ]['context'] = new \stdClass();
				}
			}
		}

		$json = wp_json_encode( $envelope, JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION );
		if ( ! is_string( $json ) ) {
			return '';
		}
		// The encoder escapes U+0000 to U+001F and every non-ASCII code point but leaves DEL (U+007F, a
		// `Cc` control) raw. Outside strings JSON has no DEL, so escaping it keeps the value and the line
		// printable ASCII.
		return str_replace( "\x7F", '\u007f', $json );
	}

	/**
	 * Command handler: validate flags, run the operation, print, set the exit code.
	 *
	 * @param string              $path       CLI path bound at registration.
	 * @param array<int,mixed>    $args       Positional arguments.
	 * @param array<string,mixed> $assoc_args Flags.
	 * @param int|null            $now        Generation time (Unix); defaults to now.
	 * @return void
	 */
	public static function run( string $path, array $args, array $assoc_args, ?int $now = null ): void {
		$map = self::command_map();
		if ( ! isset( $map[ $path ] ) ) {
			self::fail( 'Unknown ClickTrail command.' );
			return;
		}
		$entry = $map[ $path ];
		$id    = $entry['id'];
		$help  = ' See: wp help ' . self::ROOT . ' ' . $path;
		$gated = in_array( $id, self::EXIT_GATE, true );

		if ( array() !== $args ) {
			self::fail( 'This command takes no positional arguments.' . $help );
			return;
		}

		$format = $assoc_args['format'] ?? 'table';
		if ( ! is_string( $format ) || ! in_array( $format, self::FORMATS, true ) ) {
			self::fail( '--format must be table or json.' );
			return;
		}
		unset( $assoc_args['format'] );

		$fail_on = self::FAIL_ON_DEFAULT;
		if ( $gated ) {
			$fail_on = $assoc_args['fail-on'] ?? self::FAIL_ON_DEFAULT;
			if ( ! is_string( $fail_on ) || ! in_array( $fail_on, self::FAIL_ON, true ) ) {
				self::fail( '--fail-on must be critical or attention.' );
				return;
			}
			unset( $assoc_args['fail-on'] );
		}

		$input = self::input_from_flags( $entry['input_schema'], $assoc_args, $gated );
		if ( $input instanceof \WP_Error ) {
			$data = $input->get_error_data();
			$flag = is_array( $data ) ? (string) ( $data['flag'] ?? '' ) : '';
			self::fail( 'Invalid or unknown value for --' . $flag . '.' . $help );
			return;
		}

		$envelope = self::execute( $id, $input, $now );
		if ( $envelope instanceof \WP_Error ) {
			self::fail( self::error_message( $envelope, $path, $entry['input_schema'] ) );
			return;
		}

		if ( 'json' === $format ) {
			$json = self::encode( $envelope );
			if ( '' === $json ) {
				self::fail( 'ClickTrail could not encode the result as JSON. Nothing was changed.' );
				return;
			}
			\WP_CLI::line( $json );
		} else {
			self::render_summary( $envelope );
		}

		$status = isset( $envelope['status'] ) && is_string( $envelope['status'] ) ? $envelope['status'] : '';
		if ( self::EXIT_GATED === self::exit_code( $id, $status, $fail_on ) ) {
			\WP_CLI::halt( self::EXIT_GATED );
		}
	}

	/**
	 * Settable fields of an input schema, in schema order: name => type, primary flag, accepted
	 * spellings and the property. Fields of another type, `format`, and `fail_on` on a gated operation
	 * are left out.
	 *
	 * @param array<string,mixed> $input_schema Input schema.
	 * @param bool                $gated        Whether the operation is in EXIT_GATE.
	 * @return array<string,array{type:string,flag:string,spellings:string[],property:array<string,mixed>}>
	 */
	private static function fields( array $input_schema, bool $gated ): array {
		$properties = isset( $input_schema['properties'] ) && is_array( $input_schema['properties'] ) ? $input_schema['properties'] : array();
		$reserved   = array( 'format' );
		if ( $gated ) {
			$reserved[] = 'fail_on';
			$reserved[] = 'fail-on';
		}

		$fields = array();
		foreach ( $properties as $name => $property ) {
			$name = (string) $name;
			if ( ! is_array( $property ) || in_array( $name, $reserved, true ) || in_array( str_replace( '_', '-', $name ), $reserved, true ) ) {
				continue;
			}
			$type = (string) ( $property['type'] ?? '' );
			if ( ! in_array( $type, self::FLAG_TYPES, true ) ) {
				continue;
			}
			if ( 'array' === $type && 'string' !== ( $property['items']['type'] ?? 'string' ) ) {
				continue;
			}
			$dashed    = str_replace( '_', '-', $name );
			$flag      = $dashed;
			$spellings = array( $dashed, $name );
			$alias     = self::FLAG_ALIASES[ $name ] ?? null;
			if ( null !== $alias && ! array_key_exists( $alias, $properties ) ) {
				$flag        = $alias;
				$spellings[] = $alias;
			}
			$fields[ $name ] = array(
				'type'      => $type,
				'flag'      => $flag,
				'spellings' => array_values( array_unique( $spellings ) ),
				'property'  => $property,
			);
		}

		return $fields;
	}

	/**
	 * A flag value converted to the schema type, or null when it does not convert.
	 *
	 * @param string $type  Schema type.
	 * @param mixed  $value Flag value (string, or a bool for a bare or negated flag).
	 * @return mixed
	 */
	private static function convert( string $type, $value ) {
		if ( 'boolean' === $type ) {
			if ( is_bool( $value ) ) {
				return $value;
			}
			if ( in_array( $value, array( 'true', '1', 'yes' ), true ) ) {
				return true;
			}
			return in_array( $value, array( 'false', '0', 'no' ), true ) ? false : null;
		}

		if ( ! is_string( $value ) ) {
			return null;
		}

		if ( 'integer' === $type ) {
			if ( 1 !== preg_match( '/^(-?)0*(\d+)\z/', $value, $parts ) ) {
				return null;
			}
			$negative = '-' === $parts[1];
			if ( strlen( $parts[2] ) > 18 ) {
				return $negative ? PHP_INT_MIN : PHP_INT_MAX;
			}
			return $negative ? - (int) $parts[2] : (int) $parts[2];
		}

		if ( 'array' === $type ) {
			$items = array();
			foreach ( explode( ',', $value ) as $item ) {
				$item = trim( $item );
				if ( '' === $item ) {
					continue;
				}
				if ( strlen( $item ) > self::MAX_STRING ) {
					return null;
				}
				$items[] = $item;
			}
			return count( $items ) > self::MAX_LIST ? null : $items;
		}

		return strlen( $value ) > self::MAX_STRING ? null : $value;
	}

	/**
	 * Help text of a field: the schema's own description, then its enum values.
	 *
	 * @param array<string,mixed> $property Schema property.
	 * @return string
	 */
	private static function describe( array $property ): string {
		$text = is_string( $property['description'] ?? null ) ? $property['description'] : '';
		if ( isset( $property['enum'] ) && is_array( $property['enum'] ) ) {
			$values = array();
			foreach ( $property['enum'] as $value ) {
				$values[] = '' === $value ? '(empty)' : self::clean( $value, self::MAX_CELL );
			}
			$text = trim( $text . ' One of: ' . implode( ', ', $values ) . '.' );
		}
		return self::clean( $text, self::MAX_TEXT );
	}

	/**
	 * The `clicktrail_cli_invalid_flag` error.
	 *
	 * @param string $flag Flag name (never its value).
	 * @return \WP_Error
	 */
	private static function invalid_flag( string $flag ): \WP_Error {
		return new \WP_Error( 'clicktrail_cli_invalid_flag', 'Invalid or unknown flag value.', array( 'flag' => $flag ) );
	}

	/**
	 * The fixed message for an error from `execute()`.
	 *
	 * @param \WP_Error           $error        Error.
	 * @param string              $path         CLI path.
	 * @param array<string,mixed> $input_schema Input schema, to map a field back to its flag.
	 * @return string
	 */
	private static function error_message( \WP_Error $error, string $path, array $input_schema ): string {
		$command = 'wp ' . self::ROOT . ' ' . $path;
		$code    = (string) $error->get_error_code();

		switch ( $code ) {
			case 'clicktrail_invalid_input':
				$data  = $error->get_error_data();
				$field = is_array( $data ) && is_string( $data['field'] ?? null ) ? $data['field'] : '';
				if ( '' === $field ) {
					return 'Invalid input. See: wp help ' . self::ROOT . ' ' . $path;
				}
				$fields = self::fields( $input_schema, false );
				$flag   = isset( $fields[ $field ] ) ? $fields[ $field ]['flag'] : str_replace( '_', '-', $field );
				return 'Invalid value for --' . $flag . '. See: wp help ' . self::ROOT . ' ' . $path;
			case 'clicktrail_operation_unavailable':
				return '`' . $command . '` is not available: this ClickTrail version does not include it. Nothing was changed.';
			case 'clicktrail_forbidden':
				return 'The current user cannot read ClickTrail data: the manage_options capability is required. Run the command without --user, or with --user set to an administrator. Nothing was read.';
			case 'clicktrail_cli_failed':
				return 'ClickTrail could not complete `' . $command . '`. Nothing was changed. Run again with --debug to see PHP errors.';
			default:
				return 'ClickTrail could not run `' . $command . '` (error ' . $code . '). Nothing was changed.';
		}
	}

	/**
	 * Print the plain summary of an envelope. Not a contract: JSON is.
	 *
	 * @param array<string,mixed> $envelope Envelope.
	 * @return void
	 */
	private static function render_summary( array $envelope ): void {
		\WP_CLI::line(
			self::cell( $envelope['schema'] ?? '' )
			. '  status: ' . self::cell( $envelope['status'] ?? '' )
			. '  generated: ' . self::cell( $envelope['generated_at'] ?? '' )
		);

		$scalars = array();
		$lists   = array();
		$data    = isset( $envelope['data'] ) && is_array( $envelope['data'] ) ? $envelope['data'] : array();
		self::walk( $data, '', $scalars, $lists );

		$findings = array();
		if ( isset( $envelope['findings'] ) && is_array( $envelope['findings'] ) ) {
			foreach ( $envelope['findings'] as $finding ) {
				if ( is_array( $finding ) ) {
					$findings[] = array(
						'severity' => self::cell( $finding['severity'] ?? '' ),
						'code'     => self::cell( $finding['code'] ?? '' ),
						'basis'    => self::cell( $finding['basis'] ?? '' ),
						'message'  => self::cell( $finding['message'] ?? '' ),
					);
				}
			}
		}

		$budget = array(
			'tables'  => self::MAX_TABLES,
			'rows'    => self::MAX_ROWS,
			'omitted' => 0,
		);

		// Keep room for the findings table, the part a reader needs most.
		$reserve_rows   = array() === $findings ? 0 : min( count( $findings ), $budget['rows'] );
		$reserve_tables = array() === $findings ? 0 : 1;

		if ( array() !== $scalars ) {
			$rows = array();
			foreach ( $scalars as $field => $value ) {
				$rows[] = array(
					'field' => self::cell( $field ),
					'value' => self::cell( $value ),
				);
			}
			self::table( array( 'field', 'value' ), $rows, $budget, $reserve_tables, $reserve_rows );
		}
		foreach ( $lists as $list ) {
			$columns = self::columns( $list['rows'] );
			$rows    = array();
			foreach ( $list['rows'] as $row ) {
				$rows[] = self::row( $columns, $row );
			}
			if ( $budget['tables'] - $reserve_tables > 0 && $budget['rows'] - $reserve_rows > 0 ) {
				\WP_CLI::line( self::cell( $list['path'] ) . ' (' . count( $list['rows'] ) . ')' );
			}
			self::table( $columns, $rows, $budget, $reserve_tables, $reserve_rows );
		}

		if ( array() === $findings ) {
			\WP_CLI::line( 'No findings.' );
		} else {
			\WP_CLI::line( 'findings (' . count( $findings ) . ')' );
			self::table( array( 'severity', 'code', 'basis', 'message' ), $findings, $budget, 0, 0 );
		}

		if ( $budget['omitted'] > 0 ) {
			\WP_CLI::line( $budget['omitted'] . ' rows not shown. Use --format=json for the full result.' );
		}

		if ( isset( $envelope['warnings'] ) && is_array( $envelope['warnings'] ) ) {
			foreach ( $envelope['warnings'] as $warning ) {
				if ( is_array( $warning ) ) {
					\WP_CLI::warning( self::cell( $warning['code'] ?? '' ) . ': ' . self::cell( $warning['message'] ?? '', self::MAX_TEXT ) );
				}
			}
		}
		if ( true === ( $envelope['truncated'] ?? false ) ) {
			\WP_CLI::warning( 'Result truncated by a service limit. Narrow the query or use --page.' );
		}
	}

	/**
	 * Collect the scalar leaves of `$value` as dot paths and every list of objects, at any depth.
	 *
	 * @param array<mixed>                                        $value   Array to walk.
	 * @param string                                              $prefix  Dot path of `$value`.
	 * @param array<string,mixed>                                 $scalars Scalar leaves (by reference).
	 * @param array<int,array{path:string,rows:array<int,mixed>}> $lists   Lists of objects (by reference).
	 * @return void
	 */
	private static function walk( array $value, string $prefix, array &$scalars, array &$lists ): void {
		foreach ( $value as $key => $item ) {
			$path = '' === $prefix ? (string) $key : $prefix . '.' . $key;
			if ( ! is_array( $item ) ) {
				$scalars[ $path ] = $item;
				continue;
			}
			if ( ! array_is_list( $item ) || array() === $item ) {
				if ( array() === $item ) {
					$scalars[ $path ] = '';
					continue;
				}
				self::walk( $item, $path, $scalars, $lists );
				continue;
			}
			if ( self::is_object_list( $item ) ) {
				$lists[] = array(
					'path' => $path,
					'rows' => $item,
				);
				foreach ( $item as $i => $row ) {
					self::nested_lists( $row, $path . '.' . $i, $lists );
				}
				continue;
			}
			$scalars[ $path ] = self::join( $item );
		}
	}

	/**
	 * Lists of objects nested in one row, one level down, each as its own table (recursively).
	 *
	 * @param array<mixed>                                        $row   Row.
	 * @param string                                              $path  Dot path of the row.
	 * @param array<int,array{path:string,rows:array<int,mixed>}> $lists Lists of objects (by reference).
	 * @return void
	 */
	private static function nested_lists( array $row, string $path, array &$lists ): void {
		foreach ( $row as $key => $value ) {
			if ( ! is_array( $value ) || array() === $value ) {
				continue;
			}
			if ( array_is_list( $value ) && self::is_object_list( $value ) ) {
				$lists[] = array(
					'path' => $path . '.' . $key,
					'rows' => $value,
				);
				foreach ( $value as $i => $nested ) {
					self::nested_lists( $nested, $path . '.' . $key . '.' . $i, $lists );
				}
			} elseif ( ! array_is_list( $value ) ) {
				self::nested_lists( $value, $path . '.' . $key, $lists );
			}
		}
	}

	/**
	 * Whether a non-empty list holds only arrays.
	 *
	 * @param array<int,mixed> $items List.
	 * @return bool
	 */
	private static function is_object_list( array $items ): bool {
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) ) {
				return false;
			}
		}
		return array() !== $items;
	}

	/**
	 * Columns of a list table: the scalar keys of the first row, the scalar keys of its nested objects
	 * one level down (`first_touch.source`), and nested lists (printed as their item count).
	 *
	 * @param array<int,array<mixed>> $rows Rows.
	 * @return string[]
	 */
	private static function columns( array $rows ): array {
		$columns = array();
		$first   = $rows[0] ?? array();
		foreach ( $first as $key => $value ) {
			$key = (string) $key;
			if ( is_array( $value ) && array() !== $value && ! array_is_list( $value ) ) {
				foreach ( $value as $sub => $sub_value ) {
					if ( ! is_array( $sub_value ) ) {
						$columns[] = self::cell( $key . '.' . $sub );
					}
				}
				continue;
			}
			$columns[] = self::cell( $key );
		}
		return array_values( array_unique( $columns ) );
	}

	/**
	 * One row of a list table, every value cleaned.
	 *
	 * @param string[]     $columns Columns.
	 * @param array<mixed> $row     Row.
	 * @return array<string,string>
	 */
	private static function row( array $columns, array $row ): array {
		$flat = array();
		foreach ( $row as $key => $value ) {
			$key = (string) $key;
			if ( is_array( $value ) && array() !== $value && ! array_is_list( $value ) ) {
				foreach ( $value as $sub => $sub_value ) {
					$flat[ self::cell( $key . '.' . $sub ) ] = is_array( $sub_value ) ? count( $sub_value ) : $sub_value;
				}
				continue;
			}
			if ( is_array( $value ) ) {
				$flat[ self::cell( $key ) ] = self::is_object_list( $value ) ? count( $value ) : self::join( $value );
				continue;
			}
			$flat[ self::cell( $key ) ] = $value;
		}

		$out = array();
		foreach ( $columns as $column ) {
			$out[ $column ] = self::cell( $flat[ $column ] ?? '' );
		}
		return $out;
	}

	/**
	 * A list of scalars joined with `, `; arrays inside count as their item count.
	 *
	 * @param array<mixed> $items List.
	 * @return string
	 */
	private static function join( array $items ): string {
		$parts = array();
		foreach ( $items as $item ) {
			$parts[] = is_array( $item ) ? (string) count( $item ) : self::cell( $item );
		}
		return implode( ', ', $parts );
	}

	/**
	 * Print one table within the shared budget. Rows beyond the budget are counted as omitted.
	 *
	 * @param string[]                               $fields         Columns.
	 * @param array<int,array<string,string>>        $rows           Clean rows.
	 * @param array{tables:int,rows:int,omitted:int} $budget         Remaining budget (by reference).
	 * @param int                                    $reserve_tables Tables kept back for later.
	 * @param int                                    $reserve_rows   Rows kept back for later.
	 * @return void
	 */
	private static function table( array $fields, array $rows, array &$budget, int $reserve_tables, int $reserve_rows ): void {
		$tables = $budget['tables'] - $reserve_tables;
		$room   = $budget['rows'] - $reserve_rows;
		if ( $tables <= 0 || $room <= 0 || array() === $fields ) {
			$budget['omitted'] += count( $rows );
			return;
		}

		$shown              = array_slice( $rows, 0, $room );
		$budget['omitted'] += count( $rows ) - count( $shown );
		$budget['rows']    -= count( $shown );
		--$budget['tables'];

		$format_args = array( 'format' => 'table' );
		$formatter   = new \WP_CLI\Formatter( $format_args, $fields );
		$formatter->display_items( $shown );
	}

	/**
	 * A value as a summary cell: cleaned and cut to MAX_CELL characters.
	 *
	 * @param mixed $value Value.
	 * @param int   $max   Most characters.
	 * @return string
	 */
	private static function cell( $value, int $max = self::MAX_CELL ): string {
		return self::clean( $value, $max );
	}

	/**
	 * Clean a value for the terminal, in order: invalid UTF-8 bytes replaced, `Cc` controls and the line
	 * and paragraph separators replaced by a space, `Cf` format characters removed, then cut to `$max`
	 * characters. When the Unicode patterns fail the result is printable ASCII only (fail closed).
	 *
	 * @param mixed $value Value.
	 * @param int   $max   Most characters.
	 * @return string
	 */
	private static function clean( $value, int $max ): string {
		if ( is_bool( $value ) ) {
			$text = $value ? 'true' : 'false';
		} elseif ( null === $value ) {
			$text = '';
		} elseif ( is_scalar( $value ) ) {
			$text = (string) $value;
		} else {
			$text = '';
		}

		if ( 1 !== preg_match( '//u', $text ) ) {
			$text = (string) preg_replace( '/[\x80-\xFF]/', '?', $text );
		}

		$text  = self::strip_controls( $text );
		$chars = preg_split( '//u', $text, -1, PREG_SPLIT_NO_EMPTY );
		if ( ! is_array( $chars ) ) {
			$text  = self::ascii( $text );
			$chars = str_split( $text );
		}
		if ( count( $chars ) > $max ) {
			return implode( '', array_slice( $chars, 0, $max ) ) . '...';
		}
		return $text;
	}

	/**
	 * Steps 3 to 5 of the cell cleaning on an already repaired string: `Cc`, U+2028 and U+2029 become a
	 * space, `Cf` is removed; when a pattern fails, printable ASCII only.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function strip_controls( string $text ): string {
		$spaced = preg_replace( '/[\p{Cc}\x{2028}\x{2029}]/u', ' ', $text );
		if ( ! is_string( $spaced ) ) {
			return self::ascii( $text );
		}
		$stripped = preg_replace( '/\p{Cf}/u', '', $spaced );
		if ( ! is_string( $stripped ) ) {
			return self::ascii( $text );
		}
		return $stripped;
	}

	/**
	 * Printable ASCII only: every other byte becomes `?`.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function ascii( string $text ): string {
		return (string) preg_replace( '/[^\x20-\x7E]/', '?', $text );
	}

	/**
	 * End the command with exit code 1. The message is cleaned; `WP_CLI::error()` exits.
	 *
	 * @param string $message Fixed message.
	 * @return void
	 */
	private static function fail( string $message ): void {
		\WP_CLI::error( self::clean( $message, self::MAX_TEXT ) );
	}

	/**
	 * Input schema with no field.
	 *
	 * @return array<string,mixed>
	 */
	private static function empty_schema(): array {
		return array(
			'type'       => 'object',
			'properties' => array(),
		);
	}
}
