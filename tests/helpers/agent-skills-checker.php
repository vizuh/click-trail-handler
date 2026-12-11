<?php
/**
 * Contract checker for the `clicktrail-*` agent skills under `skills/` (spec 046).
 *
 * A pure function from (skill text, operations catalog, canonical blocks) to a list of violations.
 * It reads no WordPress function and runs nothing it reads. The rules and their ids are listed in
 * `docs/reference/AGENT-SKILLS.md`; the catalog is the union of `docs/reference/agent-operations/*.json`.
 *
 * A violation is `array( 'file' => string, 'line' => int, 'rule' => string, 'detail' => string )`;
 * `line` is 1-based, 0 when the rule is about the whole file.
 *
 * Limit: the rules are patterns. They prove that no skill names an unknown operation and that no
 * skill contains an executable form outside `wp clicktrail`; they cannot prove intent.
 *
 * @package ClickTrail
 */

declare(strict_types=1);

/**
 * Class Agent_Skills_Checker
 */
final class Agent_Skills_Checker {

	/** Planned marker, matched case-insensitively per unit. */
	public const MARKER = 'not yet available';

	/** Second-level headings every skill has, in this order. */
	public const SECTIONS = array(
		'Scope',
		'Requirements',
		'Operations',
		'Procedure',
		'Reading results',
		'Stop conditions',
		'Hard rules',
		'Untrusted data',
		'Output',
	);

	/** Canonical block ids, master copies in `skills/README.md`. */
	public const BLOCKS = array( 'reading-results', 'stop-conditions', 'hard-rules', 'untrusted-data' );

	/** Section that holds each canonical block. */
	public const BLOCK_SECTIONS = array(
		'reading-results' => 'Reading results',
		'stop-conditions' => 'Stop conditions',
		'hard-rules'      => 'Hard rules',
		'untrusted-data'  => 'Untrusted data',
	);

	/** Flags allowed on every `wp clicktrail` command. */
	public const EXTRA_FLAGS = array( 'format', 'url' );

	/** Flags allowed between `wp` and `clicktrail`. */
	public const LEADING_FLAGS = array( 'url' );

	/**
	 * A `--flag=value` value on a `wp clicktrail` line: letters, digits and `_ . , : / @ + = -`, or a
	 * `<placeholder>`. Anything else (`; & | $ ( ) < >`, a backtick, quotes, globs, a backslash) is
	 * shell syntax that would run or redirect something besides the command.
	 */
	public const FLAG_VALUE_PATTERN = '/^(?:[A-Za-z0-9_.,:\/@+=-]|<[A-Za-z0-9_.:\/-]+>)*$/';

	/** Alias tokens a skill may write; `@all` is refused separately. */
	public const ALIAS_PATTERN = '/^@(?:[a-z0-9_-]+|<alias>)$/';

	/** Required `license` value (the `License:` header of `clicutcl.php`). */
	public const LICENSE = 'GPL-2.0-or-later';

	/** Required `clicktrail-permission` value. */
	public const PERMISSION = 'manage_options';

	/** Top-level frontmatter keys, in the accepted subset. */
	private const FRONTMATTER_KEYS = array( 'name', 'description', 'license', 'compatibility', 'metadata' );

	/** Keys of the `metadata` map. */
	private const METADATA_KEYS = array( 'clicktrail-version', 'clicktrail-contract', 'clicktrail-permission' );

	/** Operations table header, in order. */
	private const TABLE_COLUMNS = array( 'operation', 'ability', 'cli', 'used for' );

	/** Every rule id the checker can report. */
	public const RULES = array(
		'frontmatter.missing',
		'frontmatter.syntax',
		'frontmatter.name',
		'frontmatter.description',
		'frontmatter.license',
		'frontmatter.metadata',
		'sections.missing',
		'sections.order',
		'requirements.incomplete',
		'operations.table',
		'operations.mismatch',
		'operations.not_readonly',
		'operations.set',
		'procedure.first_step',
		'canonical.drift',
		'ability.unknown',
		'schema.unknown',
		'cli.unknown',
		'cli.alias',
		'planned.unmarked',
		'cli.flag_unknown',
		'cli.flag_value',
		'forbidden.php_exec',
		'forbidden.sql',
		'forbidden.option',
		'forbidden.file_edit',
		'forbidden.http',
		'cli.foreign_command',
		'packaging.distignore',
		'packaging.make_zip_ps1',
		'packaging.package_yml',
		'distribution.npm_script',
		'distribution.releasing',
		'distribution.readme',
	);

	/**
	 * Operation set per skill (plan.md "Operations per skill").
	 *
	 * @var array<string, array{available: string[], planned: string[]}>
	 */
	public const SKILL_OPERATIONS = array(
		'clicktrail-install' => array(
			'available' => array( 'get-status', 'get-compatibility', 'list-integrations', 'inspect-form', 'check-consent' ),
			'planned'   => array( 'plan-repair' ),
		),
		'clicktrail-audit'   => array(
			'available' => array( 'doctor', 'get-status', 'get-compatibility', 'list-integrations', 'get-tracking-health', 'get-delivery-health', 'inspect-form', 'check-consent', 'get-attribution-summary' ),
			'planned'   => array(),
		),
		'clicktrail-doctor'  => array(
			'available' => array( 'doctor', 'get-status', 'get-tracking-health', 'get-delivery-health', 'list-integrations', 'inspect-form', 'check-consent', 'get-compatibility' ),
			'planned'   => array( 'plan-repair' ),
		),
		'clicktrail-verify'  => array(
			'available' => array( 'get-status', 'get-tracking-health', 'list-conversions', 'get-delivery-health', 'list-integrations' ),
			'planned'   => array( 'run-test' ),
		),
		'clicktrail-report'  => array(
			'available' => array( 'get-status', 'get-attribution-summary', 'list-conversions' ),
			'planned'   => array(),
		),
		'clicktrail-consent' => array(
			'available' => array( 'get-status', 'check-consent', 'get-compatibility', 'get-tracking-health' ),
			'planned'   => array(),
		),
		'clicktrail-upgrade' => array(
			'available' => array( 'get-status', 'doctor', 'get-compatibility', 'get-delivery-health' ),
			'planned'   => array( 'plan-repair' ),
		),
		'clicktrail-woo'     => array(
			'available' => array( 'get-status', 'get-compatibility', 'list-integrations', 'get-tracking-health', 'list-conversions', 'get-delivery-health' ),
			'planned'   => array(),
		),
		'clicktrail-agency'  => array(
			'available' => array( 'get-status', 'doctor', 'get-compatibility', 'get-attribution-summary' ),
			'planned'   => array(),
		),
	);

	/**
	 * Forbidden patterns per rule. Patterns marked `wp` are case-sensitive and are also matched
	 * against the normalised WP-CLI line; the others read the raw text and are case-insensitive
	 * unless they carry no `i` modifier (lower-case command names, so that prose such as "WP-CLI
	 * commands" or "MySQL 8" does not match).
	 *
	 * @var array<string, array{wp: string[], text: string[]}>
	 */
	private const FORBIDDEN = array(
		'forbidden.php_exec'  => array(
			'wp'   => array( '/\bwp\s+(?:eval|eval-file|shell)\b/' ),
			'text' => array(
				'/\beval\s*\(/i',
				'/<\?php/i',
				// The PHP binary with an option (`php -r`, `php -a`) or a script or archive argument
				// (`php x.php`, `php wp-cli.phar eval …`).
				'/\bphp[ \t]+(?:-|\S*\.(?:php|phar)\b)/i',
				// WP-CLI under another binary name, which the `wp` line rules would not read.
				'/\bwp-cli(?:\.phar)?[ \t]+\S/',
			),
		),
		'forbidden.sql'       => array(
			'wp'   => array( '/\bwp\s+db\b/' ),
			'text' => array(
				'/\$wpdb/i',
				'/\bselect\b.+\bfrom\b/i',
				'/\binsert\s+into\b/i',
				'/\bupdate\s+\S+\s+set\b/i',
				'/\bdelete\s+from\b/i',
				'/\b(?:drop|alter)\s+table\b/i',
				'/\btruncate\s+(?:table\s+)?\S/i',
				// A database client on the command line.
				'/\b(?:mysql|mariadb|mysqldump)(?:[ \t]+-|[ \t]*<)/',
			),
		),
		'forbidden.option'    => array(
			'wp'   => array( '/\bwp\s+(?:option|site\s+option|transient)\b/' ),
			'text' => array(
				'/\b(?:get|update|add|delete)_(?:site_)?(?:option|transient)\s*\(/i',
				'/\bset_(?:site_)?transient\s*\(/i',
			),
		),
		'forbidden.file_edit' => array(
			'wp'   => array(),
			'text' => array(
				'/wp-config\.php/i',
				'/functions\.php/i',
				'/\.htaccess/i',
				'/clicutcl\.php/i',
				'/wp-content\//i',
				'/\bsed\s+-i\b/i',
				'/\badd_(?:filter|action)\s*\(/i',
			),
		),
		// SEC-009: no HTTP request to the site or to a third party.
		'forbidden.http'      => array(
			'wp'   => array(),
			'text' => array(
				'/\b(?:curl|wget)[ \t]+\S/',
				'/\bInvoke-(?:WebRequest|RestMethod)\b/i',
			),
		),
	);

	/**
	 * Decode and merge catalog files.
	 *
	 * @param string[] $json_files Paths to `docs/reference/agent-operations/*.json`.
	 * @return array{contract: ?int, operations: array<string, array<string, mixed>>, planned: array<string, array<string, mixed>>}
	 * @throws \RuntimeException When a file is unreadable, not JSON or has no `operations` list.
	 */
	public static function load_catalog( array $json_files ): array {
		$catalog  = array(
			'contract'   => null,
			'operations' => array(),
			'planned'    => array(),
		);
		$reserved = array();

		foreach ( $json_files as $file ) {
			$name = basename( $file );
			$raw  = is_readable( $file ) ? file_get_contents( $file ) : false;
			if ( false === $raw ) {
				throw new \RuntimeException( "Catalog file {$name} cannot be read." );
			}
			$doc = json_decode( $raw, true );
			if ( ! is_array( $doc ) ) {
				throw new \RuntimeException( "Catalog file {$name} is not valid JSON: " . json_last_error_msg() );
			}
			if ( ! isset( $doc['operations'] ) || ! is_array( $doc['operations'] ) ) {
				throw new \RuntimeException( "Catalog file {$name} has no operations list." );
			}
			if ( null === $catalog['contract'] && isset( $doc['contract'] ) && is_int( $doc['contract'] ) ) {
				$catalog['contract'] = $doc['contract'];
			}

			foreach ( $doc['operations'] as $op ) {
				if ( ! is_array( $op ) || ! isset( $op['id'] ) || ! is_string( $op['id'] ) ) {
					throw new \RuntimeException( "Catalog file {$name} has an operation without an id." );
				}
				$catalog['operations'][ $op['id'] ] = self::operation_entry( $op );
			}

			foreach ( (array) ( $doc['reserved'] ?? array() ) as $entry ) {
				if ( is_array( $entry ) && isset( $entry['id'] ) && is_string( $entry['id'] ) ) {
					$reserved[ $entry['id'] ] = array(
						'id'      => $entry['id'],
						'ability' => isset( $entry['ability'] ) && is_string( $entry['ability'] ) ? $entry['ability'] : null,
						'cli'     => isset( $entry['cli'] ) && is_string( $entry['cli'] ) ? $entry['cli'] : null,
					);
				}
			}
		}

		foreach ( $reserved as $id => $entry ) {
			if ( ! isset( $catalog['operations'][ $id ] ) ) {
				$catalog['planned'][ $id ] = $entry;
			}
		}

		return $catalog;
	}

	/**
	 * One available operation in checker form.
	 *
	 * @param array<string, mixed> $op Decoded catalog entry.
	 * @return array<string, mixed>
	 */
	private static function operation_entry( array $op ): array {
		$properties = array();
		if ( isset( $op['input_schema']['properties'] ) && is_array( $op['input_schema']['properties'] ) ) {
			$properties = $op['input_schema']['properties'];
		}

		$flags  = self::EXTRA_FLAGS;
		$maxima = array();
		foreach ( $properties as $key => $schema ) {
			$key     = (string) $key;
			$flags[] = $key;
			$max     = self::property_maximum( is_array( $schema ) ? $schema : array() );
			if ( null !== $max ) {
				$maxima[ $key ] = $max;
			}
		}
		// 042 FR-008: `per_page` is also `--limit` when the schema has no `limit` of its own.
		if ( isset( $properties['per_page'] ) && ! isset( $properties['limit'] ) ) {
			$flags[] = 'limit';
			if ( isset( $maxima['per_page'] ) ) {
				$maxima['limit'] = $maxima['per_page'];
			}
		}

		return array(
			'id'       => (string) $op['id'],
			'ability'  => isset( $op['ability'] ) && is_string( $op['ability'] ) ? $op['ability'] : null,
			'cli'      => isset( $op['cli'] ) && is_string( $op['cli'] ) ? $op['cli'] : null,
			'schema'   => isset( $op['schema'] ) && is_string( $op['schema'] ) ? $op['schema'] : null,
			'readonly' => true === ( $op['readonly'] ?? null ),
			'flags'    => array_values( array_unique( $flags ) ),
			'maxima'   => $maxima,
		);
	}

	/**
	 * Upper bound of an integer input: `maximum` when present, else the "1 to N" the 040 input
	 * schemas state in their description (they carry no `maximum`).
	 *
	 * @param array<string, mixed> $schema Property schema.
	 * @return int|null
	 */
	private static function property_maximum( array $schema ): ?int {
		if ( isset( $schema['maximum'] ) && is_int( $schema['maximum'] ) ) {
			return $schema['maximum'];
		}
		if ( 'integer' === ( $schema['type'] ?? null ) && isset( $schema['description'] ) && is_string( $schema['description'] )
			&& preg_match( '/\b\d+ to (\d+)\b/', $schema['description'], $m ) ) {
			return (int) $m[1];
		}
		return null;
	}

	/**
	 * Parse the frontmatter subset.
	 *
	 * @param string $text Skill text.
	 * @return array<string, mixed>|null Parsed fields, or null when absent or outside the subset.
	 */
	public static function parse_frontmatter( string $text ): ?array {
		$scan = self::scan_frontmatter( self::eol( $text ) );
		if ( null === $scan || array() !== $scan['errors'] ) {
			return null;
		}
		return $scan['fields'];
	}

	/**
	 * Scan the frontmatter block.
	 *
	 * @param string $text Text with `\n` line ends.
	 * @return array{fields: array<string, mixed>, lines: array<string, int>, errors: list<array{0: int, 1: string}>, end: int}|null
	 */
	private static function scan_frontmatter( string $text ): ?array {
		$lines = explode( "\n", $text );
		if ( '---' !== ( $lines[0] ?? '' ) ) {
			return null;
		}
		$end = null;
		$n   = count( $lines );
		for ( $i = 1; $i < $n; $i++ ) {
			if ( '---' === $lines[ $i ] ) {
				$end = $i;
				break;
			}
		}
		if ( null === $end ) {
			return null;
		}

		$fields      = array();
		$where       = array();
		$errors      = array();
		$in_metadata = false;
		$pair        = '/^([a-z][a-z0-9-]*): "((?:[^"\\\\]|\\\\")*)"$/';

		for ( $i = 1; $i < $end; $i++ ) {
			$line   = $lines[ $i ];
			$number = $i + 1;
			if ( 'metadata:' === $line && ! isset( $fields['metadata'] ) ) {
				$fields['metadata'] = array();
				$where['metadata']  = $number;
				$in_metadata        = true;
				continue;
			}
			if ( $in_metadata && 0 === strpos( $line, '  ' ) && preg_match( $pair, substr( $line, 2 ), $m ) ) {
				if ( in_array( $m[1], self::METADATA_KEYS, true ) && ! isset( $fields['metadata'][ $m[1] ] ) ) {
					$fields['metadata'][ $m[1] ] = str_replace( '\\"', '"', $m[2] );
					$where[ 'metadata.' . $m[1] ] = $number;
					continue;
				}
				$errors[] = array( $number, $line );
				continue;
			}
			$in_metadata = false;
			if ( preg_match( $pair, $line, $m ) && 'metadata' !== $m[1] && in_array( $m[1], self::FRONTMATTER_KEYS, true ) && ! isset( $fields[ $m[1] ] ) ) {
				$fields[ $m[1] ] = str_replace( '\\"', '"', $m[2] );
				$where[ $m[1] ]  = $number;
				continue;
			}
			$errors[] = array( $number, $line );
		}

		return array(
			'fields' => $fields,
			'lines'  => $where,
			'errors' => $errors,
			'end'    => $end + 1,
		);
	}

	/**
	 * Canonical blocks between `<!-- clicktrail:<id> -->` and `<!-- /clicktrail:<id> -->`.
	 *
	 * @param string $readme README text.
	 * @return array<string, string> id => trimmed text.
	 */
	public static function blocks( string $readme ): array {
		$readme = self::eol( $readme );
		$out    = array();
		foreach ( self::BLOCKS as $id ) {
			$pattern = '/<!-- clicktrail:' . preg_quote( $id, '/' ) . ' -->\n(.*?)\n<!-- \/clicktrail:' . preg_quote( $id, '/' ) . ' -->/s';
			if ( preg_match( $pattern, $readme, $m ) ) {
				$out[ $id ] = trim( $m[1] );
			}
		}
		return $out;
	}

	/**
	 * Normalise a WP-CLI line: remove at most one alias token and then every leading `--flag`.
	 *
	 * @param string $line A WP-CLI line starting with `wp`.
	 * @return array{alias: ?string, leading_flags: string[], rest: string}
	 */
	public static function normalise_wp_line( string $line ): array {
		$after  = trim( (string) preg_replace( '/^\s*wp(?=\s|$)/', '', $line ) );
		$tokens = '' === $after ? array() : preg_split( '/\s+/', $after );
		$tokens = is_array( $tokens ) ? $tokens : array();
		$alias  = null;
		if ( isset( $tokens[0] ) && 0 === strpos( $tokens[0], '@' ) ) {
			$alias = array_shift( $tokens );
		}
		$flags = array();
		while ( isset( $tokens[0] ) && 0 === strpos( $tokens[0], '--' ) ) {
			$token   = (string) array_shift( $tokens );
			$flags[] = self::flag_name( $token );
		}
		return array(
			'alias'         => $alias,
			'leading_flags' => $flags,
			'rest'          => implode( ' ', $tokens ),
		);
	}

	/**
	 * Every WP-CLI line in a text: each case-sensitive `\bwp\s+` up to the end of its code span or line.
	 *
	 * @param string $text Text.
	 * @return list<array{line: int, raw: string, normalised: string, parts: array{alias: ?string, leading_flags: string[], rest: string}}>
	 */
	public static function wp_lines( string $text ): array {
		$out = array();
		foreach ( explode( "\n", self::eol( $text ) ) as $index => $line ) {
			if ( ! preg_match_all( '/\bwp[ \t]+/', $line, $matches, PREG_OFFSET_CAPTURE ) ) {
				continue;
			}
			foreach ( $matches[0] as $match ) {
				$offset   = (int) $match[1];
				$in_code  = 1 === substr_count( substr( $line, 0, $offset ), '`' ) % 2;
				$end      = $in_code ? strpos( $line, '`', $offset ) : false;
				$raw      = false === $end ? substr( $line, $offset ) : substr( $line, $offset, $end - $offset );
				$raw      = rtrim( $raw );
				$parts    = self::normalise_wp_line( $raw );
				$out[]    = array(
					'line'       => $index + 1,
					'raw'        => $raw,
					'normalised' => rtrim( 'wp ' . $parts['rest'] ),
					'parts'      => $parts,
				);
			}
		}
		return $out;
	}

	/**
	 * Rows of the Operations table.
	 *
	 * @param string $text Skill text.
	 * @return list<array{line: int, id: string, ability: string, cli: string, raw: string}>|null Null when there is no table with the four columns.
	 */
	public static function operations_rows( string $text ): ?array {
		$section = self::sections( self::eol( $text ) )['Operations'] ?? null;
		if ( null === $section ) {
			return null;
		}
		$rows   = null;
		$header = false;
		foreach ( $section['lines'] as $number => $line ) {
			if ( 0 !== strpos( ltrim( $line ), '|' ) ) {
				if ( null !== $rows ) {
					break;
				}
				continue;
			}
			$cells = self::cells( $line );
			if ( null === $rows ) {
				if ( array_map( 'strtolower', $cells ) === self::TABLE_COLUMNS ) {
					$rows   = array();
					$header = true;
				}
				continue;
			}
			if ( $header ) {
				$header = false;
				if ( preg_match( '/^\|?[\s:|-]+$/', trim( $line ) ) ) {
					continue;
				}
			}
			$plain  = array_map(
				static function ( string $cell ): string {
					return trim( str_replace( '`', '', $cell ) );
				},
				$cells
			);
			$rows[] = array(
				'line'    => $number,
				'id'      => $plain[0] ?? '',
				'ability' => $plain[1] ?? '',
				'cli'     => (string) preg_replace( '/^wp\s+clicktrail\s+/', '', $plain[2] ?? '' ),
				'raw'     => $line,
			);
		}
		return $rows;
	}

	/**
	 * Check one skill.
	 *
	 * @param string                                          $dir_name Skill directory name (the expected `name`).
	 * @param string                                          $text     `SKILL.md` text.
	 * @param array<string, mixed>                            $catalog  From load_catalog().
	 * @param array<string, string>                           $blocks   From blocks().
	 * @param array{available: string[], planned: string[]}|null $expected Operation set; null reads SKILL_OPERATIONS.
	 * @param string|null                                     $file     File label for violations.
	 * @return list<array{file: string, line: int, rule: string, detail: string}>
	 */
	public static function check_skill( string $dir_name, string $text, array $catalog, array $blocks, ?array $expected = null, ?string $file = null ): array {
		$text     = self::eol( $text );
		$file     = $file ?? "skills/{$dir_name}/SKILL.md";
		$expected = $expected ?? ( self::SKILL_OPERATIONS[ $dir_name ] ?? array(
			'available' => array(),
			'planned'   => array(),
		) );
		$out      = array();
		$add      = static function ( int $line, string $rule, string $detail ) use ( &$out, $file ): void {
			$out[] = self::violation( $file, $line, $rule, $detail );
		};

		$range = self::check_frontmatter( $dir_name, $text, $catalog, $add );

		$sections = self::sections( $text );
		self::check_sections( $text, $add );

		if ( isset( $sections['Requirements'] ) ) {
			$body = implode( "\n", $sections['Requirements']['lines'] );
			if ( false === strpos( $body, self::PERMISSION ) || ( null !== $range && false === strpos( $body, $range ) ) ) {
				$add( $sections['Requirements']['heading'], 'requirements.incomplete', 'Requirements must state the version range and ' . self::PERMISSION );
			}
		}

		if ( isset( $sections['Operations'] ) ) {
			self::check_operations( $text, $sections['Operations']['heading'], $catalog, $expected, $add );
		}

		if ( isset( $sections['Procedure'] ) ) {
			self::check_first_step( $sections['Procedure'], $add );
		}

		foreach ( self::BLOCK_SECTIONS as $id => $heading ) {
			$master = $blocks[ $id ] ?? '';
			if ( ! isset( $sections[ $heading ] ) ) {
				$add( 0, 'canonical.drift', "block {$id}: section {$heading} absent" );
				continue;
			}
			$body = implode( "\n", $sections[ $heading ]['lines'] );
			if ( '' === $master || false === strpos( $body, $master ) ) {
				$add( $sections[ $heading ]['heading'], 'canonical.drift', "block {$id} differs from skills/README.md" );
			}
		}

		// A mutating row of the Operations table is already reported by the table rule.
		$table = array();
		foreach ( $out as $v ) {
			if ( 'operations.not_readonly' === $v['rule'] ) {
				$table[ $v['line'] ] = true;
			}
		}
		foreach ( self::reference_violations( $text, $catalog, true ) as $v ) {
			if ( 'operations.not_readonly' === $v[1] && isset( $table[ $v[0] ] ) ) {
				continue;
			}
			$add( $v[0], $v[1], $v[2] );
		}

		return $out;
	}

	/**
	 * Check `skills/README.md`: reference rules everywhere, forbidden rules outside the `rejects` section.
	 *
	 * @param string               $text    README text.
	 * @param array<string, mixed> $catalog From load_catalog().
	 * @return list<array{file: string, line: int, rule: string, detail: string}>
	 */
	public static function check_readme( string $text, array $catalog ): array {
		$text  = self::eol( $text );
		$lines = explode( "\n", $text );
		$skip  = false;
		foreach ( $lines as $i => $line ) {
			// Only a section that is closed further down is exempt: without the closing marker the
			// exemption would run to the end of the file.
			if ( '<!-- clicktrail:rejects -->' === trim( $line ) && in_array( '<!-- /clicktrail:rejects -->', array_map( 'trim', array_slice( $lines, $i + 1 ) ), true ) ) {
				$skip = true;
			}
			if ( $skip ) {
				$lines[ $i ] = self::blank_forbidden( $line );
			}
			if ( '<!-- /clicktrail:rejects -->' === trim( $line ) ) {
				$skip = false;
			}
		}
		$out = array();
		foreach ( self::reference_violations( implode( "\n", $lines ), $catalog, true ) as $v ) {
			$out[] = self::violation( 'skills/README.md', $v[0], $v[1], $v[2] );
		}
		return $out;
	}

	/**
	 * Packaging: `skills/` is kept out of the plugin zip on every path.
	 *
	 * @param string $distignore   `.distignore`.
	 * @param string $make_zip_ps1 `tools/release/make-zip.ps1`.
	 * @param string $package_yml  `.github/workflows/package.yml`.
	 * @return list<array{file: string, line: int, rule: string, detail: string}>
	 */
	public static function check_packaging( string $distignore, string $make_zip_ps1, string $package_yml ): array {
		$out = array();
		if ( ! in_array( 'skills/', array_map( 'trim', explode( "\n", self::eol( $distignore ) ) ), true ) ) {
			$out[] = self::violation( '.distignore', 0, 'packaging.distignore', 'no line skills/' );
		}
		if ( ! preg_match( '/\$excludeDirs\s*=\s*@\((.*?)\n\)/s', self::eol( $make_zip_ps1 ), $m ) || ! preg_match( "/^\s*'skills',?\s*$/m", $m[1] ) ) {
			$out[] = self::violation( 'tools/release/make-zip.ps1', 0, 'packaging.make_zip_ps1', "\$excludeDirs has no 'skills'" );
		}
		if ( ! preg_match( '/\$forbiddenRoots\s*=\s*@\(([^)\n]*)\)/', $package_yml, $m ) || false === strpos( $m[1], "'skills'" ) ) {
			$out[] = self::violation( '.github/workflows/package.yml', 0, 'packaging.package_yml', "\$forbiddenRoots has no 'skills'" );
		}
		return $out;
	}

	/**
	 * Distribution: the archive script, the release procedure and the readme paragraphs.
	 *
	 * @param string $package_json `package.json`.
	 * @param string $releasing_md `RELEASING.md`.
	 * @param string $readme_en    `README.en.md`.
	 * @param string $readme_pt    `README.pt-BR.md`.
	 * @return list<array{file: string, line: int, rule: string, detail: string}>
	 */
	public static function check_distribution( string $package_json, string $releasing_md, string $readme_en, string $readme_pt ): array {
		$out = array();

		$package = json_decode( $package_json, true );
		$script  = is_array( $package ) && isset( $package['scripts']['make-skills-zip'] ) && is_string( $package['scripts']['make-skills-zip'] ) ? $package['scripts']['make-skills-zip'] : '';
		if ( false === strpos( $script, 'tools/release/make-skills-zip.js' ) ) {
			$out[] = self::violation( 'package.json', 0, 'distribution.npm_script', 'scripts.make-skills-zip does not run tools/release/make-skills-zip.js' );
		}

		$asset    = 'clicktrail-skills-VERSION.zip';
		$releasing = self::eol( $releasing_md );
		$command  = preg_match( '/gh release create(?:[^\n]*\\\\\n)*[^\n]*/', $releasing, $m ) ? $m[0] : '';
		if ( substr_count( $releasing, $asset ) < 2 || false === strpos( $command, $asset ) ) {
			$out[] = self::violation( 'RELEASING.md', 0, 'distribution.releasing', "{$asset} must be in the release folder step and the gh release create command" );
		}

		foreach ( array(
			'README.en.md'    => array( $readme_en, 'Agent skills' ),
			'README.pt-BR.md' => array( $readme_pt, 'Skills para agentes' ),
		) as $name => $pair ) {
			$section = preg_match( '/^## ' . preg_quote( $pair[1], '/' ) . '\n(.*?)(?=^## |\z)/ms', self::eol( $pair[0] ), $m ) ? $m[1] : null;
			if ( null === $section ) {
				$out[] = self::violation( $name, 0, 'distribution.readme', "no heading ## {$pair[1]}" );
				continue;
			}
			if ( ! preg_match( '/\]\((?:\.\/)?skills\/README\.md\)/', $section ) || false === strpos( $section, '](https://github.com/vizuh/click-trail-handler/releases)' ) ) {
				$out[] = self::violation( $name, 0, 'distribution.readme', 'paragraph lacks the link to skills/README.md or to the releases page' );
			}
			if ( false !== strpos( $section, 'MCP' ) || false !== stripos( $section, 'wp ability' ) ) {
				$out[] = self::violation( $name, 0, 'distribution.readme', 'paragraph claims MCP or wp ability support' );
			}
		}

		return $out;
	}

	/**
	 * Frontmatter rules. Returns the version range when it is readable.
	 *
	 * @param string               $dir_name Expected name.
	 * @param string               $text     Skill text.
	 * @param array<string, mixed> $catalog  Catalog.
	 * @param callable             $add      Violation sink.
	 * @return string|null
	 */
	private static function check_frontmatter( string $dir_name, string $text, array $catalog, callable $add ): ?string {
		$scan = self::scan_frontmatter( $text );
		if ( null === $scan ) {
			$add( 1, 'frontmatter.missing', 'no leading --- block' );
			return null;
		}
		foreach ( $scan['errors'] as $error ) {
			$add( $error[0], 'frontmatter.syntax', $error[1] );
		}
		$f    = $scan['fields'];
		$line = static function ( string $key ) use ( $scan ): int {
			return $scan['lines'][ $key ] ?? 1;
		};

		$name = $f['name'] ?? '';
		if ( ! is_string( $name ) || ! preg_match( '/^clicktrail-[a-z]+$/', $name ) || strlen( $name ) > 64 || $name !== $dir_name ) {
			$add( $line( 'name' ), 'frontmatter.name', 'name "' . ( is_string( $name ) ? $name : '' ) . "\" is not {$dir_name}" );
		}
		foreach ( array(
			'description'   => 1024,
			'compatibility' => 500,
		) as $key => $max ) {
			$value = $f[ $key ] ?? '';
			if ( ! is_string( $value ) || '' === trim( $value ) || mb_strlen( $value ) > $max ) {
				$add( $line( $key ), 'frontmatter.description', "{$key} must be 1 to {$max} characters" );
			}
		}
		if ( self::LICENSE !== ( $f['license'] ?? null ) ) {
			$add( $line( 'license' ), 'frontmatter.license', 'license must be ' . self::LICENSE );
		}

		$meta  = isset( $f['metadata'] ) && is_array( $f['metadata'] ) ? $f['metadata'] : array();
		$range = $meta['clicktrail-version'] ?? null;
		if ( ! is_string( $range ) || ! preg_match( '/^>=(\d+\.\d+\.\d+) <(\d+\.\d+\.\d+)$/', $range, $m ) || version_compare( $m[1], $m[2], '>=' ) ) {
			$add( $line( 'metadata.clicktrail-version' ), 'frontmatter.metadata', 'clicktrail-version must be ">=X.Y.Z <X.Y.Z" with the lower bound first' );
			$range = is_string( $range ) ? $range : null;
		}
		if ( (string) ( $catalog['contract'] ?? '' ) !== ( $meta['clicktrail-contract'] ?? null ) ) {
			$add( $line( 'metadata.clicktrail-contract' ), 'frontmatter.metadata', 'clicktrail-contract must equal the catalog contract' );
		}
		if ( self::PERMISSION !== ( $meta['clicktrail-permission'] ?? null ) ) {
			$add( $line( 'metadata.clicktrail-permission' ), 'frontmatter.metadata', 'clicktrail-permission must be ' . self::PERMISSION );
		}
		return $range;
	}

	/**
	 * Section presence and order.
	 *
	 * @param string   $text Skill text.
	 * @param callable $add  Violation sink.
	 */
	private static function check_sections( string $text, callable $add ): void {
		$seen = array();
		foreach ( self::headings( $text ) as $number => $heading ) {
			if ( in_array( $heading, self::SECTIONS, true ) ) {
				$seen[] = array( $heading, $number );
			}
		}
		$names = array_column( $seen, 0 );
		foreach ( self::SECTIONS as $section ) {
			$count = count( array_keys( $names, $section, true ) );
			if ( 1 !== $count ) {
				$add( 0, 'sections.missing', 0 === $count ? "## {$section} absent" : "## {$section} appears {$count} times" );
			}
		}
		$order = array_flip( self::SECTIONS );
		$last  = -1;
		foreach ( $seen as $item ) {
			if ( $order[ $item[0] ] < $last ) {
				$add( $item[1], 'sections.order', "## {$item[0]} out of order" );
			}
			$last = max( $last, $order[ $item[0] ] );
		}
	}

	/**
	 * Operations table rules.
	 *
	 * @param string                                       $text     Skill text.
	 * @param int                                          $heading  Heading line.
	 * @param array<string, mixed>                         $catalog  Catalog.
	 * @param array{available: string[], planned: string[]} $expected Expected set.
	 * @param callable                                     $add      Violation sink.
	 */
	private static function check_operations( string $text, int $heading, array $catalog, array $expected, callable $add ): void {
		$rows = self::operations_rows( $text );
		if ( null === $rows ) {
			$add( $heading, 'operations.table', 'no table with the columns Operation | Ability | CLI | Used for' );
			return;
		}
		$ids = array();
		foreach ( $rows as $row ) {
			$ids[] = $row['id'];
			$entry = $catalog['operations'][ $row['id'] ] ?? $catalog['planned'][ $row['id'] ] ?? null;
			if ( null === $entry || $row['ability'] !== ( $entry['ability'] ?? 'n/a' ) || $row['cli'] !== ( $entry['cli'] ?? 'n/a' ) ) {
				$add( $row['line'], 'operations.mismatch', $row['raw'] );
				continue;
			}
			if ( isset( $catalog['operations'][ $row['id'] ] ) && ! $catalog['operations'][ $row['id'] ]['readonly'] ) {
				$add( $row['line'], 'operations.not_readonly', $row['raw'] );
			}
			if ( isset( $catalog['planned'][ $row['id'] ] ) && ! self::has_marker( $row['raw'] ) ) {
				$add( $row['line'], 'planned.unmarked', $row['raw'] );
			}
		}
		$want = array_merge( $expected['available'], $expected['planned'] );
		sort( $want );
		$have = array_values( array_unique( $ids ) );
		sort( $have );
		if ( $want !== $have || count( $ids ) !== count( $have ) ) {
			$add( $heading, 'operations.set', 'rows ' . implode( ', ', $have ) . ' differ from ' . implode( ', ', $want ) );
		}
	}

	/**
	 * Step 1 of the Procedure names the status check on both surfaces.
	 *
	 * @param array{heading: int, lines: array<int, string>} $section Procedure section.
	 * @param callable                                       $add     Violation sink.
	 */
	private static function check_first_step( array $section, callable $add ): void {
		$step  = null;
		$start = $section['heading'];
		foreach ( $section['lines'] as $number => $line ) {
			if ( null === $step ) {
				if ( preg_match( '/^1\.\s/', $line ) ) {
					$step  = array( $line );
					$start = $number;
				}
				continue;
			}
			if ( preg_match( '/^\d+\.\s/', $line ) || 0 === strpos( $line, '#' ) ) {
				break;
			}
			$step[] = $line;
		}
		$body       = implode( "\n", $step ?? array() );
		$has_cli    = false;
		foreach ( self::wp_lines( $body ) as $wp ) {
			if ( preg_match( '/^wp clicktrail status(?:\s|$)/', $wp['normalised'] ) ) {
				$has_cli = true;
			}
		}
		if ( false === strpos( $body, 'clicktrail/get-status' ) || ! $has_cli ) {
			$add( $start, 'procedure.first_step', 'step 1 must run clicktrail/get-status and name wp clicktrail status' );
		}
	}

	/**
	 * Reference, WP-CLI and forbidden rules over a text.
	 *
	 * @param string               $text      Text with `\n` line ends.
	 * @param array<string, mixed> $catalog   Catalog.
	 * @param bool                 $forbidden Whether to apply the forbidden rules.
	 * @return list<array{0: int, 1: string, 2: string}>
	 */
	private static function reference_violations( string $text, array $catalog, bool $forbidden ): array {
		$out    = array();
		$lines  = explode( "\n", $text );
		$units  = self::units( $lines );
		$cli    = array();
		$abil   = array();
		$schema = array();
		// FR-018, SEC-007: an available mutating operation is reported wherever it is named.
		$mutating = array();
		foreach ( $catalog['operations'] as $op ) {
			if ( null !== $op['cli'] ) {
				$cli[ $op['cli'] ] = array( 'planned' => false, 'flags' => $op['flags'], 'readonly' => $op['readonly'] );
			}
			if ( null !== $op['ability'] ) {
				$abil[ $op['ability'] ] = false;
				if ( ! $op['readonly'] ) {
					$mutating[ $op['ability'] ] = true;
				}
			}
			if ( null !== $op['schema'] ) {
				$schema[ $op['schema'] ] = true;
			}
		}
		foreach ( $catalog['planned'] as $op ) {
			if ( null !== $op['cli'] && ! isset( $cli[ $op['cli'] ] ) ) {
				$cli[ $op['cli'] ] = array( 'planned' => true, 'flags' => self::EXTRA_FLAGS, 'readonly' => true );
			}
			if ( null !== $op['ability'] && ! isset( $abil[ $op['ability'] ] ) ) {
				$abil[ $op['ability'] ] = true;
			}
		}

		foreach ( $lines as $index => $line ) {
			$number = $index + 1;
			$marked = self::has_marker( $units[ $index ] );
			$detail = self::detail( $line );

			if ( preg_match_all( '/(?<![A-Za-z0-9_-])clicktrail\/([a-z0-9][a-z0-9_-]*)((?:\.v\d+)?)/', $line, $refs, PREG_SET_ORDER ) ) {
				foreach ( $refs as $ref ) {
					$name = 'clicktrail/' . $ref[1];
					if ( '' !== $ref[2] ) {
						if ( ! isset( $schema[ $name . $ref[2] ] ) && ! $marked ) {
							$out[] = array( $number, 'schema.unknown', $detail );
						}
						continue;
					}
					if ( ! isset( $abil[ $name ] ) ) {
						$out[] = array( $number, 'ability.unknown', $detail );
					} elseif ( $abil[ $name ] && ! $marked ) {
						$out[] = array( $number, 'planned.unmarked', $detail );
					} elseif ( isset( $mutating[ $name ] ) ) {
						$out[] = array( $number, 'operations.not_readonly', $detail );
					}
				}
			}

			$reported = array();
			if ( $forbidden ) {
				$targets = array( $line );
				foreach ( self::wp_lines( $line ) as $wp ) {
					$targets[] = $wp['normalised'];
				}
				foreach ( self::FORBIDDEN as $rule => $patterns ) {
					$hit = false;
					foreach ( $targets as $target ) {
						foreach ( $patterns['wp'] as $p ) {
							$hit = $hit || 1 === preg_match( $p, $target );
						}
					}
					foreach ( $patterns['text'] as $p ) {
						$hit = $hit || 1 === preg_match( $p, $line );
					}
					if ( $hit ) {
						$reported[ $rule ] = true;
						$out[]             = array( $number, $rule, $detail );
					}
				}
			}

			foreach ( self::wp_lines( $line ) as $wp ) {
				$parts = $wp['parts'];
				$raw   = self::detail( $wp['raw'] );
				if ( null !== $parts['alias'] && ( ! preg_match( self::ALIAS_PATTERN, $parts['alias'] ) || 0 === strcasecmp( $parts['alias'], '@all' ) ) ) {
					$out[] = array( $number, 'cli.alias', $raw );
				}
				foreach ( $parts['leading_flags'] as $flag ) {
					if ( ! in_array( $flag, self::LEADING_FLAGS, true ) ) {
						$out[] = array( $number, 'cli.flag_unknown', $raw );
					}
				}
				$tokens = '' === $parts['rest'] ? array() : explode( ' ', $parts['rest'] );
				if ( 'clicktrail' !== ( $tokens[0] ?? '' ) ) {
					if ( $forbidden && array() === $reported ) {
						$out[] = array( $number, 'cli.foreign_command', $raw );
					}
					continue;
				}
				array_shift( $tokens );
				// SEC-002: the flag name alone let `--format=json;reboot` through.
				foreach ( self::flag_values( $wp['raw'] ) as $value ) {
					if ( 1 !== preg_match( self::FLAG_VALUE_PATTERN, $value ) ) {
						$out[] = array( $number, 'cli.flag_value', $raw );
						break;
					}
				}
				if ( array() === $tokens ) {
					continue;
				}
				$path = null;
				$w1   = $tokens[0];
				$w2   = isset( $tokens[1] ) && 0 !== strpos( $tokens[1], '-' ) ? $tokens[1] : null;
				if ( null !== $w2 && isset( $cli[ $w1 . ' ' . $w2 ] ) ) {
					$path = $w1 . ' ' . $w2;
					$tokens = array_slice( $tokens, 2 );
				} elseif ( isset( $cli[ $w1 ] ) ) {
					$path = $w1;
					$tokens = array_slice( $tokens, 1 );
				}
				if ( null === $path ) {
					$out[] = array( $number, 'cli.unknown', $raw );
					continue;
				}
				if ( $cli[ $path ]['planned'] && ! $marked ) {
					$out[] = array( $number, 'planned.unmarked', $raw );
				}
				if ( ! $cli[ $path ]['readonly'] ) {
					$out[] = array( $number, 'operations.not_readonly', $raw );
				}
				foreach ( $tokens as $token ) {
					if ( 0 !== strpos( $token, '--' ) ) {
						$out[] = array( $number, 'cli.unknown', $raw );
						break;
					}
					if ( ! in_array( self::flag_name( $token ), $cli[ $path ]['flags'], true ) ) {
						$out[] = array( $number, 'cli.flag_unknown', $raw );
					}
				}
			}
		}
		return $out;
	}

	/**
	 * Unit text for every line: the table row, list item or paragraph the line belongs to.
	 *
	 * @param string[] $lines Lines.
	 * @return array<int, string> line index => unit text.
	 */
	private static function units( array $lines ): array {
		$units = array();
		$group = array();
		$flush = static function () use ( &$group, &$units, $lines ): void {
			$text = implode( "\n", array_map( static fn( int $i ): string => $lines[ $i ], $group ) );
			foreach ( $group as $i ) {
				$units[ $i ] = $text;
			}
			$group = array();
		};
		$fence = false;
		foreach ( $lines as $i => $line ) {
			$trim = trim( $line );
			if ( 0 === strpos( $trim, '```' ) ) {
				$flush();
				$fence       = ! $fence;
				$units[ $i ] = $line;
				continue;
			}
			if ( $fence || '' === $trim || 0 === strpos( $trim, '|' ) || 0 === strpos( $trim, '#' ) ) {
				$flush();
				$units[ $i ] = $line;
				continue;
			}
			if ( preg_match( '/^\s*(?:[-*]|\d+\.)\s/', $line ) ) {
				$flush();
			}
			$group[] = $i;
		}
		$flush();
		return $units;
	}

	/**
	 * Sections by heading: heading line and body lines keyed by line number.
	 *
	 * @param string $text Text.
	 * @return array<string, array{heading: int, lines: array<int, string>}> First occurrence of each heading.
	 */
	private static function sections( string $text ): array {
		$out     = array();
		$current = null;
		$fence   = false;
		foreach ( explode( "\n", $text ) as $i => $line ) {
			if ( 0 === strpos( trim( $line ), '```' ) ) {
				$fence = ! $fence;
			}
			if ( ! $fence && preg_match( '/^## (.+?)\s*$/', $line, $m ) ) {
				$current = isset( $out[ $m[1] ] ) ? null : $m[1];
				if ( null !== $current ) {
					$out[ $current ] = array(
						'heading' => $i + 1,
						'lines'   => array(),
					);
				}
				continue;
			}
			if ( null !== $current ) {
				$out[ $current ]['lines'][ $i + 1 ] = $line;
			}
		}
		return $out;
	}

	/**
	 * Second-level headings outside code fences.
	 *
	 * @param string $text Text.
	 * @return array<int, string> line => heading.
	 */
	private static function headings( string $text ): array {
		$out   = array();
		$fence = false;
		foreach ( explode( "\n", $text ) as $i => $line ) {
			if ( 0 === strpos( trim( $line ), '```' ) ) {
				$fence = ! $fence;
			}
			if ( ! $fence && preg_match( '/^## (.+?)\s*$/', $line, $m ) ) {
				$out[ $i + 1 ] = $m[1];
			}
		}
		return $out;
	}

	/**
	 * Table cells of a Markdown row.
	 *
	 * @param string $line Row.
	 * @return string[]
	 */
	private static function cells( string $line ): array {
		$line = trim( $line );
		$line = (string) preg_replace( '/^\||\|$/', '', $line );
		return array_map( 'trim', explode( '|', $line ) );
	}

	/**
	 * In the README `rejects` section, the forbidden tokens are listed on purpose. Replace every
	 * WP-CLI line that is not `wp clicktrail` and every forbidden text pattern by spaces, so the
	 * reference rules still read the rest of the line.
	 *
	 * @param string $line Line.
	 * @return string
	 */
	private static function blank_forbidden( string $line ): string {
		foreach ( array_reverse( self::wp_lines( $line ) ) as $wp ) {
			if ( 0 !== strpos( $wp['normalised'], 'wp clicktrail' ) ) {
				$pos = strpos( $line, $wp['raw'] );
				if ( false !== $pos ) {
					$line = substr_replace( $line, str_repeat( ' ', strlen( $wp['raw'] ) ), $pos, strlen( $wp['raw'] ) );
				}
			}
		}
		foreach ( self::FORBIDDEN as $patterns ) {
			foreach ( $patterns['text'] as $p ) {
				$line = (string) preg_replace_callback(
					$p,
					static fn( array $m ): string => str_repeat( ' ', strlen( $m[0] ) ),
					$line
				);
			}
		}
		return $line;
	}

	/**
	 * Values of every `--flag=value` token of a WP-CLI line, before and after the command path.
	 *
	 * @param string $raw WP-CLI line starting with `wp`.
	 * @return string[]
	 */
	private static function flag_values( string $raw ): array {
		$values = array();
		foreach ( preg_split( '/\s+/', trim( $raw ) ) ?: array() as $token ) {
			if ( 0 === strpos( $token, '--' ) && false !== strpos( $token, '=' ) ) {
				$values[] = explode( '=', $token, 2 )[1];
			}
		}
		return $values;
	}

	/**
	 * Flag name of a `--flag` or `--flag=value` token, dashes read as underscores.
	 *
	 * @param string $token Token.
	 * @return string
	 */
	private static function flag_name( string $token ): string {
		$name = explode( '=', substr( $token, 2 ), 2 )[0];
		return str_replace( '-', '_', $name );
	}

	/**
	 * Whether a unit carries the planned marker.
	 *
	 * @param string $unit Unit text.
	 * @return bool
	 */
	private static function has_marker( string $unit ): bool {
		return false !== stripos( $unit, self::MARKER );
	}

	/**
	 * `\r\n` and `\r` to `\n`.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function eol( string $text ): string {
		return str_replace( array( "\r\n", "\r" ), "\n", $text );
	}

	/**
	 * Detail string: the trimmed line, at most 120 characters.
	 *
	 * @param string $line Line.
	 * @return string
	 */
	private static function detail( string $line ): string {
		return mb_substr( trim( $line ), 0, 120 );
	}

	/**
	 * One violation.
	 *
	 * @param string $file   File label.
	 * @param int    $line   Line, 0 for the whole file.
	 * @param string $rule   Rule id.
	 * @param string $detail Detail.
	 * @return array{file: string, line: int, rule: string, detail: string}
	 */
	private static function violation( string $file, int $line, string $rule, string $detail ): array {
		return array(
			'file'   => $file,
			'line'   => $line,
			'rule'   => $rule,
			'detail' => self::detail( $detail ),
		);
	}
}
