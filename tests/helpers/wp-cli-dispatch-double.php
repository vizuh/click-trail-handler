<?php
/**
 * Flag checks WP-CLI makes before a command handler runs, for the `wp clicktrail` tests (spec 042).
 *
 * The WP-CLI doubles call the handler with the flags as given. The real dispatcher first checks them
 * against the synopsis. This double repeats those checks for an array synopsis registered through
 * `WP_CLI::add_command()`, as read in WP-CLI v2.12.0:
 * - `SynopsisParser::render()` then `SynopsisParser::parse()` (`add_command()` stores the rendered
 *   string): an `assoc` keeps `value.optional` only when the entry sets it.
 * - `Subcommand::validate_args()`: for each `assoc` that is absent, its `default` is set; a set value
 *   not loosely in `options` is fatal (the comma-list rule is left out: no entry here takes a list).
 * - `SynopsisValidator::validate_assoc()`: an optional `assoc` set to `true` (typed without a value)
 *   whose value is not optional is a warning and is removed before the handler runs.
 * - `SynopsisValidator::unknown_assoc()`: with no generic entry, a flag that is not the name of an
 *   `assoc` or `flag` entry is fatal ("unknown --X parameter").
 * The global config merge and `--prompt` are left out. Pure.
 *
 * @package ClickTrail
 */

if ( ! function_exists( 'clicktrail_test_wp_cli_dispatch' ) ) {
	/**
	 * The flags the handler would get, or the fatal errors WP-CLI would end the process with.
	 *
	 * @param array<int,array<string,mixed>> $synopsis   Synopsis as passed to `add_command()`.
	 * @param array<string,mixed>            $assoc_args Flags as parsed from the command line.
	 * @return array{fatal:array<int,string>,warning:array<int,string>,assoc_args:array<string,mixed>}
	 */
	function clicktrail_test_wp_cli_dispatch( array $synopsis, array $assoc_args ): array {
		$specs = array();
		foreach ( $synopsis as $entry ) {
			$type = (string) ( $entry['type'] ?? '' );
			$name = (string) ( $entry['name'] ?? '' );
			if ( 'generic' === $type ) {
				$specs[] = array( 'type' => 'generic' );
				continue;
			}
			if ( '' === $name || ! in_array( $type, array( 'assoc', 'flag' ), true ) ) {
				continue;
			}
			$specs[] = array(
				'type'           => $type,
				'name'           => $name,
				'optional'       => ! empty( $entry['optional'] ),
				'value_optional' => 'assoc' === $type && ! empty( $entry['value']['optional'] ),
				'default'        => $entry['default'] ?? null,
				'options'        => $entry['options'] ?? null,
			);
		}

		$fatal   = array();
		$warning = array();

		foreach ( $specs as $spec ) {
			if ( 'assoc' !== $spec['type'] ) {
				continue;
			}
			$key = $spec['name'];
			if ( ! isset( $assoc_args[ $key ] ) && null !== $spec['default'] ) {
				$assoc_args[ $key ] = $spec['default'];
			}
			// WP-CLI compares loosely here, so a bare flag (`true`) matches any non-empty option.
			if ( isset( $assoc_args[ $key ] ) && is_array( $spec['options'] ) && ! in_array( $assoc_args[ $key ], $spec['options'], false ) ) {
				$fatal[] = "Invalid value specified for '{$key}'";
			}
		}

		$to_unset = array();
		foreach ( $specs as $spec ) {
			if ( 'assoc' !== $spec['type'] ) {
				continue;
			}
			$key = $spec['name'];
			if ( ! isset( $assoc_args[ $key ] ) ) {
				if ( ! $spec['optional'] ) {
					$fatal[] = "missing --{$key} parameter";
				}
			} elseif ( true === $assoc_args[ $key ] && ! $spec['value_optional'] ) {
				if ( $spec['optional'] ) {
					$warning[] = "--{$key} parameter needs a value";
				} else {
					$fatal[] = "--{$key} parameter needs a value";
				}
				$to_unset[] = $key;
			}
		}

		if ( ! in_array( 'generic', array_column( $specs, 'type' ), true ) ) {
			$known = array_column( $specs, 'name' );
			foreach ( array_diff( array_keys( $assoc_args ), $known ) as $key ) {
				$fatal[] = "unknown --{$key} parameter";
			}
		}

		foreach ( $to_unset as $key ) {
			unset( $assoc_args[ $key ] );
		}

		return array(
			'fatal'      => $fatal,
			'warning'    => $warning,
			'assoc_args' => $assoc_args,
		);
	}
}
