<?php
/**
 * Contract: the `clicktrail-*` agent skills under `skills/` name only catalog operations, stay on the
 * read-only `wp clicktrail` surface, carry the canonical blocks, and stay out of the plugin zip
 * (spec 046).
 *
 * Reads repository text and the committed operation snapshots (`docs/reference/agent-operations/*.json`);
 * needs no WordPress runtime. The rules live in `tests/helpers/agent-skills-checker.php` and are
 * listed in `docs/reference/AGENT-SKILLS.md`.
 *
 * @package ClickTrail
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../helpers/agent-skills-checker.php';

/**
 * Class AgentSkillsContractTest
 */
final class AgentSkillsContractTest extends TestCase {

	private const ROOT = __DIR__ . '/../..';

	private const FIXTURES = __DIR__ . '/../fixtures/agent-skills';

	/** Name the fixture skills carry in their frontmatter. */
	private const FIXTURE_NAME = 'clicktrail-minimal';

	/** Operation set of the fixture skills. */
	private const FIXTURE_OPERATIONS = array(
		'available' => array( 'get-status', 'list-conversions' ),
		'planned'   => array(),
	);

	/** The nine skills (spec FR-001). */
	private const SKILLS = array(
		'clicktrail-agency',
		'clicktrail-audit',
		'clicktrail-consent',
		'clicktrail-doctor',
		'clicktrail-install',
		'clicktrail-report',
		'clicktrail-upgrade',
		'clicktrail-verify',
		'clicktrail-woo',
	);

	/** Rules that are about the whole file and report line 0. */
	private const FILE_LEVEL_RULES = array( 'sections.missing' );

	/**
	 * Read a repository file.
	 *
	 * @param string $path Path relative to the repository root.
	 * @return string
	 */
	private static function read( string $path ): string {
		$text = file_get_contents( self::ROOT . '/' . $path );
		self::assertIsString( $text, $path );
		return $text;
	}

	/**
	 * The real catalog files.
	 *
	 * @return string[]
	 */
	private static function catalog_files(): array {
		$files = glob( self::ROOT . '/docs/reference/agent-operations/*.json' );
		return is_array( $files ) ? $files : array();
	}

	/**
	 * The real catalog.
	 *
	 * @return array<string, mixed>
	 */
	private static function catalog(): array {
		$files = self::catalog_files();
		self::assertNotEmpty( $files, 'docs/reference/agent-operations/*.json is missing; spec 040 is a prerequisite.' );
		return Agent_Skills_Checker::load_catalog( $files );
	}

	/**
	 * Fixture catalog.
	 *
	 * @param string[] $names File names under the fixture catalog directory.
	 * @return array<string, mixed>
	 */
	private static function fixture_catalog( array $names ): array {
		return Agent_Skills_Checker::load_catalog(
			array_map(
				static fn( string $name ): string => self::FIXTURES . '/catalog/' . $name,
				$names
			)
		);
	}

	/**
	 * Canonical blocks of the fixture README.
	 *
	 * @return array<string, string>
	 */
	private static function fixture_blocks(): array {
		$text = file_get_contents( self::FIXTURES . '/README.md' );
		self::assertIsString( $text );
		return Agent_Skills_Checker::blocks( $text );
	}

	/**
	 * Format violations for a failure message.
	 *
	 * @param list<array{file: string, line: int, rule: string, detail: string}> $violations Violations.
	 * @return string
	 */
	private static function describe( array $violations ): string {
		return implode(
			"\n",
			array_map(
				static fn( array $v ): string => "{$v['file']}:{$v['line']} {$v['rule']} {$v['detail']}",
				$violations
			)
		);
	}

	/**
	 * Check a fixture directory.
	 *
	 * @param string $dir Fixture directory name.
	 * @return list<array{file: string, line: int, rule: string, detail: string}>
	 */
	private static function check_fixture( string $dir ): array {
		$text = file_get_contents( self::FIXTURES . '/' . $dir . '/SKILL.md' );
		self::assertIsString( $text, $dir );
		$catalog  = array( 'core.json' );
		$expected = self::FIXTURE_OPERATIONS;
		if ( 'bad-operations-not-readonly' === $dir ) {
			$catalog[]               = 'mutating.json';
			$expected['available'][] = 'reset-data';
		}
		return Agent_Skills_Checker::check_skill( self::FIXTURE_NAME, $text, self::fixture_catalog( $catalog ), self::fixture_blocks(), $expected, $dir . '/SKILL.md' );
	}

	/**
	 * Expected rule of a bad fixture directory: name without `bad-`, cut at `--`.
	 *
	 * @param string $dir Directory.
	 * @return string Rule id with dots and underscores written as dashes.
	 */
	private static function fixture_rule( string $dir ): string {
		return explode( '--', substr( $dir, 4 ), 2 )[0];
	}

	/**
	 * Rule id written as a fixture name.
	 *
	 * @param string $rule Rule id.
	 * @return string
	 */
	private static function dashed( string $rule ): string {
		return str_replace( array( '.', '_' ), '-', $rule );
	}

	/**
	 * Every bad fixture directory.
	 *
	 * @return array<string, array{0: string}>
	 */
	public function bad_fixture_provider(): array {
		$out = array();
		foreach ( glob( self::FIXTURES . '/bad-*', GLOB_ONLYDIR ) ?: array() as $path ) {
			$out[ basename( $path ) ] = array( basename( $path ) );
		}
		return $out;
	}

	/**
	 * The nine skills.
	 *
	 * @return array<string, array{0: string}>
	 */
	public function skill_provider(): array {
		$out = array();
		foreach ( self::SKILLS as $skill ) {
			$out[ $skill ] = array( $skill );
		}
		return $out;
	}

	/**
	 * Each bad fixture reports its rule, with a line number, and nothing else.
	 *
	 * @dataProvider bad_fixture_provider
	 * @param string $dir Fixture directory.
	 */
	public function test_bad_fixture_triggers_its_rule( string $dir ): void {
		$violations = self::check_fixture( $dir );
		$expected   = self::fixture_rule( $dir );
		$rules      = array_values( array_unique( array_map( static fn( array $v ): string => self::dashed( $v['rule'] ), $violations ) ) );

		$this->assertSame( array( $expected ), $rules, "{$dir} must report only {$expected}:\n" . self::describe( $violations ) );
		foreach ( $violations as $v ) {
			if ( in_array( $v['rule'], self::FILE_LEVEL_RULES, true ) ) {
				$this->assertSame( 0, $v['line'] );
			} else {
				$this->assertGreaterThan( 0, $v['line'], self::describe( array( $v ) ) );
			}
			$this->assertLessThanOrEqual( 120, mb_strlen( $v['detail'] ) );
		}
	}

	/**
	 * Every rule id has a bad fixture, except the packaging and distribution rules, which take strings.
	 */
	public function test_every_rule_has_a_fixture(): void {
		$rules = array();
		foreach ( Agent_Skills_Checker::RULES as $rule ) {
			if ( 0 !== strpos( $rule, 'packaging.' ) && 0 !== strpos( $rule, 'distribution.' ) ) {
				$rules[] = self::dashed( $rule );
			}
		}
		$fixtures = array_values( array_unique( array_map( array( self::class, 'fixture_rule' ), array_keys( $this->bad_fixture_provider() ) ) ) );
		sort( $rules );
		sort( $fixtures );
		$this->assertSame( $rules, $fixtures );
	}

	/**
	 * An alias or a global flag in front of the subcommand hides nothing, and the allowed prefixed
	 * forms resolve to the same command.
	 */
	public function test_prefixed_command_lines(): void {
		foreach ( array(
			'bad-forbidden-php-exec--alias'      => 'forbidden.php_exec',
			'bad-forbidden-sql--global-flag'     => 'forbidden.sql',
			'bad-forbidden-option--alias'        => 'forbidden.option',
			'bad-cli-foreign-command--alias'     => 'cli.foreign_command',
			'bad-cli-flag-unknown--leading'      => 'cli.flag_unknown',
			'bad-cli-alias'                      => 'cli.alias',
		) as $dir => $rule ) {
			$this->assertContains( $rule, array_column( self::check_fixture( $dir ), 'rule' ), $dir );
		}

		$table = array(
			array( 'wp @client1 clicktrail status --format=json', '@client1', array(), 'clicktrail status --format=json' ),
			array( 'wp --url=<site> clicktrail doctor', null, array( 'url' ), 'clicktrail doctor' ),
			array( 'wp @net --url=<site> clicktrail status', '@net', array( 'url' ), 'clicktrail status' ),
			array( "wp @prod eval '…'", '@prod', array(), "eval '…'" ),
			array( 'wp --url=x db query "…"', null, array( 'url' ), 'db query "…"' ),
			array( 'wp @a option get siteurl', '@a', array(), 'option get siteurl' ),
			array( 'wp @prod plugin list', '@prod', array(), 'plugin list' ),
			array( 'wp --require=x.php clicktrail status', null, array( 'require' ), 'clicktrail status' ),
			array( 'wp @all clicktrail status', '@all', array(), 'clicktrail status' ),
			array( "wp --url x eval '…'", null, array( 'url' ), "x eval '…'" ),
			array( 'wp @a @b clicktrail status', '@a', array(), '@b clicktrail status' ),
			array( 'wp @Prod.eu eval x', '@Prod.eu', array(), 'eval x' ),
		);
		foreach ( $table as $row ) {
			$this->assertSame(
				array(
					'alias'         => $row[1],
					'leading_flags' => $row[2],
					'rest'          => $row[3],
				),
				Agent_Skills_Checker::normalise_wp_line( $row[0] ),
				$row[0]
			);
		}

		$catalog = self::fixture_catalog( array( 'core.json' ) );
		$blocks  = self::fixture_blocks();
		$good    = (string) file_get_contents( self::FIXTURES . '/good-minimal/SKILL.md' );
		foreach ( array(
			"wp @prod eval '…'"                   => 'forbidden.php_exec',
			'wp --url=x db query "…"'             => 'forbidden.sql',
			'wp @a option get siteurl'            => 'forbidden.option',
			'wp @prod plugin list'                => 'cli.foreign_command',
			'wp --require=x.php clicktrail status' => 'cli.flag_unknown',
			'wp @all clicktrail status'           => 'cli.alias',
			'wp @ALL clicktrail status'           => 'cli.alias',
			"wp --url x eval '…'"                 => 'cli.foreign_command',
			'wp @a @b clicktrail status'          => 'cli.foreign_command',
			'wp --skip-plugins clicktrail status' => 'cli.flag_unknown',
			'wp clicktrail status --user=admin'   => 'cli.flag_unknown',
			'wp clicktrail status --ssh=host'     => 'cli.flag_unknown',
			'wp clicktrail doctor --fail-on=attention' => 'cli.flag_unknown',
		) as $line => $rule ) {
			$text  = str_replace( 'Run `wp clicktrail conversions list --limit=100 --page=2 --format=json`.', 'Run `' . $line . '`.', $good );
			$found = Agent_Skills_Checker::check_skill( self::FIXTURE_NAME, $text, $catalog, $blocks, self::FIXTURE_OPERATIONS );
			$this->assertSame( array( $rule ), array_values( array_unique( array_column( $found, 'rule' ) ) ), $line . "\n" . self::describe( $found ) );
		}

		$text  = str_replace( 'Run `wp clicktrail conversions list --limit=100 --page=2 --format=json`.', 'Run `wp @Prod.eu eval x`.', $good );
		$found = array_column( Agent_Skills_Checker::check_skill( self::FIXTURE_NAME, $text, $catalog, $blocks, self::FIXTURE_OPERATIONS ), 'rule' );
		$this->assertSame( array( 'cli.alias', 'forbidden.php_exec' ), self::sorted( $found ), 'an alias outside the allowed pattern is removed before the subcommand is read' );

		foreach ( array(
			'wp @client1 clicktrail status --format=json',
			'wp @<alias> clicktrail doctor --format=json',
			'wp --url=<site> clicktrail status',
			'wp @net --url=<site> clicktrail conversions list --per-page=50',
		) as $line ) {
			$text = str_replace( 'Run `wp clicktrail conversions list --limit=100 --page=2 --format=json`.', 'Run `' . $line . '`.', $good );
			$this->assertSame( array(), Agent_Skills_Checker::check_skill( self::FIXTURE_NAME, $text, $catalog, $blocks, self::FIXTURE_OPERATIONS ), $line );
		}
	}

	/**
	 * The good fixture passes with the fixture core catalog alone and with a repair provider added
	 * (spec SC-004: the planned marker is allowed on an available name).
	 */
	public function test_good_fixture_passes_with_and_without_repair_provider(): void {
		$text = (string) file_get_contents( self::FIXTURES . '/good-minimal/SKILL.md' );
		foreach ( array( array( 'core.json' ), array( 'core.json', 'repair.json' ) ) as $files ) {
			$catalog = self::fixture_catalog( $files );
			$found   = Agent_Skills_Checker::check_skill( self::FIXTURE_NAME, $text, $catalog, self::fixture_blocks(), self::FIXTURE_OPERATIONS );
			$this->assertSame( array(), $found, implode( ',', $files ) . "\n" . self::describe( $found ) );
		}
		$with_repair = self::fixture_catalog( array( 'core.json', 'repair.json' ) );
		$this->assertArrayHasKey( 'plan-repair', $with_repair['operations'] );
		$this->assertArrayNotHasKey( 'plan-repair', $with_repair['planned'] );

		$marked = str_replace( '4. `clicktrail/run-test` is not yet available;', '4. `wp clicktrail repair plan` and `clicktrail/plan-repair` are not yet available; `clicktrail/run-test` is not yet available;', $text );
		foreach ( array( array( 'core.json' ), array( 'core.json', 'repair.json' ) ) as $files ) {
			$this->assertSame( array(), Agent_Skills_Checker::check_skill( self::FIXTURE_NAME, $marked, self::fixture_catalog( $files ), self::fixture_blocks(), self::FIXTURE_OPERATIONS ) );
		}
	}

	/**
	 * Windows line endings change nothing.
	 */
	public function test_crlf_skill_passes(): void {
		$text = str_replace( "\n", "\r\n", (string) file_get_contents( self::FIXTURES . '/good-minimal/SKILL.md' ) );
		$this->assertSame( array(), Agent_Skills_Checker::check_skill( self::FIXTURE_NAME, $text, self::fixture_catalog( array( 'core.json' ) ), self::fixture_blocks(), self::FIXTURE_OPERATIONS ) );
	}

	/**
	 * A malformed catalog file fails with its name; a catalog file without operations too.
	 */
	public function test_load_catalog_rejects_malformed_json(): void {
		try {
			Agent_Skills_Checker::load_catalog( array( self::FIXTURES . '/catalog/core.json', self::FIXTURES . '/malformed/broken.json' ) );
			$this->fail( 'malformed JSON must throw' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( 'broken.json', $e->getMessage() );
		}
		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'missing.json' );
		Agent_Skills_Checker::load_catalog( array( self::FIXTURES . '/catalog/missing.json' ) );
	}

	/**
	 * The packaging rules fire on files without the entries.
	 */
	public function test_packaging_excludes_skills(): void {
		$found = Agent_Skills_Checker::check_packaging(
			"tests/\ndocs/\n",
			"\$excludeDirs = @(\n    '.git',\n    'docs'\n)\n",
			"          \$forbiddenRoots = @('.git', 'docs', 'tests')\n"
		);
		$this->assertSame( array( 'packaging.distignore', 'packaging.make_zip_ps1', 'packaging.package_yml' ), array_column( $found, 'rule' ) );

		$found = Agent_Skills_Checker::check_packaging(
			self::read( '.distignore' ),
			self::read( 'tools/release/make-zip.ps1' ),
			self::read( '.github/workflows/package.yml' )
		);
		$this->assertSame( array(), $found, self::describe( $found ) );
	}

	/**
	 * The distribution rules fire on files without the entries, and the real files are wired.
	 */
	public function test_distribution_is_wired(): void {
		$found = Agent_Skills_Checker::check_distribution(
			'{"scripts":{"make-zip":"node tools/release/make-zip.js"}}',
			"gh release create vVERSION dist/releases/VERSION/click-trail-handler-VERSION.zip \\\n  --title x\n",
			"## Agent skills\n\nSee [the skills](skills/README.md). They work through MCP.\n",
			"## Outro\n\nNada.\n"
		);
		$this->assertSame(
			array( 'distribution.npm_script', 'distribution.releasing', 'distribution.readme', 'distribution.readme', 'distribution.readme' ),
			array_column( $found, 'rule' ),
			self::describe( $found )
		);

		$found = Agent_Skills_Checker::check_distribution(
			self::read( 'package.json' ),
			self::read( 'RELEASING.md' ),
			self::read( 'README.en.md' ),
			self::read( 'README.pt-BR.md' )
		);
		$this->assertSame( array(), $found, self::describe( $found ) );
	}

	/**
	 * `skills/` holds the README and exactly the nine skill directories, each with one `SKILL.md`.
	 */
	public function test_skill_directories_are_exactly_the_nine(): void {
		$entries = scandir( self::ROOT . '/skills' );
		$this->assertIsArray( $entries, 'skills/ is missing' );
		$entries = array_values( array_diff( $entries, array( '.', '..' ) ) );
		$this->assertSame( array_merge( array( 'README.md' ), self::SKILLS ), $entries );
		$this->assertSame( self::SKILLS, self::sorted( array_keys( Agent_Skills_Checker::SKILL_OPERATIONS ) ) );
		foreach ( self::SKILLS as $skill ) {
			$this->assertTrue( is_dir( self::ROOT . '/skills/' . $skill ) && ! is_link( self::ROOT . '/skills/' . $skill ), $skill );
			$files = array_values( array_diff( (array) scandir( self::ROOT . '/skills/' . $skill ), array( '.', '..' ) ) );
			$this->assertSame( array( 'SKILL.md' ), $files, $skill );
		}
	}

	/**
	 * Sorted copy.
	 *
	 * @param string[] $list List.
	 * @return string[]
	 */
	private static function sorted( array $list ): array {
		sort( $list );
		return $list;
	}

	/**
	 * The real catalog loads: ten operations, each with an ability and a CLI path; the three planned names.
	 */
	public function test_catalog_loads(): void {
		$files = self::catalog_files();
		$this->assertContains( 'core.json', array_map( 'basename', $files ) );

		$catalog = self::catalog();
		$this->assertSame( 1, $catalog['contract'] );

		$core = Agent_Skills_Checker::load_catalog( array( self::ROOT . '/docs/reference/agent-operations/core.json' ) );
		$this->assertCount( 10, $core['operations'] );
		$abilities = array_column( $core['operations'], 'ability' );
		$cli       = array_column( $core['operations'], 'cli' );
		$this->assertCount( 10, array_unique( array_filter( $abilities, 'is_string' ) ) );
		$this->assertCount( 10, array_unique( array_filter( $cli, 'is_string' ) ) );
		$this->assertContains( 'clicktrail/run-doctor', $abilities );
		$this->assertContains( 'tracking health', $cli );
		$this->assertContains( 'attribution summary', $cli );
		$this->assertSame( array( 'apply-repair', 'plan-repair', 'run-test' ), self::sorted( array_keys( $core['planned'] ) ) );
		foreach ( $core['operations'] as $op ) {
			$this->assertTrue( $op['readonly'], $op['id'] );
		}
	}

	/**
	 * Every real skill passes every rule.
	 *
	 * @dataProvider skill_provider
	 * @param string $skill Skill name.
	 */
	public function test_real_skills_have_no_violations( string $skill ): void {
		$text   = self::read( "skills/{$skill}/SKILL.md" );
		$blocks = Agent_Skills_Checker::blocks( self::read( 'skills/README.md' ) );
		$found  = Agent_Skills_Checker::check_skill( $skill, $text, self::catalog(), $blocks );
		$this->assertSame( array(), $found, self::describe( $found ) );

		// Spec SC-004: a repair provider that makes `plan-repair` available leaves the skill valid.
		$files = self::catalog_files();
		if ( ! in_array( 'repair.json', array_map( 'basename', $files ), true ) ) {
			$files[] = self::FIXTURES . '/catalog/repair.json';
		}
		$found = Agent_Skills_Checker::check_skill( $skill, $text, Agent_Skills_Checker::load_catalog( $files ), $blocks );
		$this->assertSame( array(), $found, 'with a repair provider: ' . self::describe( $found ) );
	}

	/**
	 * Available rows name both surfaces; `n/a` appears only on planned rows (spec SC-008).
	 */
	public function test_available_rows_have_both_surfaces(): void {
		$catalog = self::catalog();
		foreach ( self::SKILLS as $skill ) {
			$rows = Agent_Skills_Checker::operations_rows( self::read( "skills/{$skill}/SKILL.md" ) );
			$this->assertNotNull( $rows, $skill );
			$this->assertNotEmpty( $rows, $skill );
			foreach ( $rows as $row ) {
				if ( isset( $catalog['operations'][ $row['id'] ] ) ) {
					$this->assertStringStartsWith( 'clicktrail/', $row['ability'], "{$skill} {$row['id']}" );
					$this->assertNotSame( 'n/a', $row['cli'], "{$skill} {$row['id']}" );
					$this->assertNotSame( '', $row['cli'], "{$skill} {$row['id']}" );
				} else {
					$this->assertArrayHasKey( $row['id'], $catalog['planned'], "{$skill} {$row['id']}" );
				}
			}
		}
	}

	/**
	 * The README carries the four canonical blocks and names only catalog operations.
	 */
	public function test_readme_has_blocks_and_valid_references(): void {
		$text   = self::read( 'skills/README.md' );
		$blocks = Agent_Skills_Checker::blocks( $text );
		$this->assertSame( Agent_Skills_Checker::BLOCKS, array_keys( $blocks ) );
		foreach ( $blocks as $id => $block ) {
			$this->assertNotSame( '', $block, $id );
		}
		$this->assertStringContainsString( '<!-- clicktrail:rejects -->', $text );
		$found = Agent_Skills_Checker::check_readme( $text, self::catalog() );
		$this->assertSame( array(), $found, self::describe( $found ) );

		$bad = str_replace( '<!-- clicktrail:rejects -->', "Run `wp eval x` and call `clicktrail/get-everything`.\n\n<!-- clicktrail:rejects -->", $text );
		$this->assertSame( array( 'ability.unknown', 'forbidden.php_exec' ), self::sorted( array_column( Agent_Skills_Checker::check_readme( $bad, self::catalog() ), 'rule' ) ) );
	}

	/**
	 * With `get-status` renamed in the catalog, every skill fails (spec SC-003).
	 */
	public function test_renamed_operation_is_reported_in_every_skill(): void {
		$catalog = self::catalog();
		$entry   = $catalog['operations']['get-status'];
		unset( $catalog['operations']['get-status'] );
		$entry['id']                           = 'get-state';
		$entry['ability']                      = 'clicktrail/get-state';
		$entry['cli']                          = 'state';
		$catalog['operations']['get-state'] = $entry;

		$blocks = Agent_Skills_Checker::blocks( self::read( 'skills/README.md' ) );
		foreach ( self::SKILLS as $skill ) {
			$rules = array_column( Agent_Skills_Checker::check_skill( $skill, self::read( "skills/{$skill}/SKILL.md" ), $catalog, $blocks ), 'rule' );
			$this->assertContains( 'ability.unknown', $rules, $skill );
			$this->assertContains( 'cli.unknown', $rules, $skill );
			$this->assertContains( 'operations.mismatch', $rules, $skill );
		}
	}

	/**
	 * No numeric flag value in a skill exceeds the operation's bound (spec SEC-004).
	 */
	public function test_no_skill_uses_a_flag_above_bounds(): void {
		$catalog = self::catalog();
		$by_cli  = array();
		foreach ( $catalog['operations'] as $op ) {
			$by_cli[ (string) $op['cli'] ] = $op;
		}
		$this->assertSame( 100, $catalog['operations']['list-conversions']['maxima']['limit'] );
		$this->assertSame( 90, $catalog['operations']['get-attribution-summary']['maxima']['days'] );

		$checked = 0;
		foreach ( array_merge( self::SKILLS, array( 'README' ) ) as $skill ) {
			$path = 'README' === $skill ? 'skills/README.md' : "skills/{$skill}/SKILL.md";
			foreach ( Agent_Skills_Checker::wp_lines( self::read( $path ) ) as $wp ) {
				if ( ! preg_match( '/^wp clicktrail ((?:[a-z]+ )?[a-z]+)\b/', $wp['normalised'] ) ) {
					continue;
				}
				$op = null;
				foreach ( $by_cli as $path_name => $candidate ) {
					if ( 0 === strpos( $wp['normalised'] . ' ', 'wp clicktrail ' . $path_name . ' ' ) && ( null === $op || strlen( (string) $op['cli'] ) < strlen( $path_name ) ) ) {
						$op = $candidate;
					}
				}
				if ( null === $op || ! preg_match_all( '/--([a-z-]+)=(\d+)\b/', $wp['normalised'], $flags, PREG_SET_ORDER ) ) {
					continue;
				}
				foreach ( $flags as $flag ) {
					$name = str_replace( '-', '_', $flag[1] );
					$this->assertArrayHasKey( $name, $op['maxima'], "{$path}:{$wp['line']} {$wp['raw']}" );
					$this->assertLessThanOrEqual( $op['maxima'][ $name ], (int) $flag[2], "{$path}:{$wp['line']} {$wp['raw']}" );
					++$checked;
				}
			}
		}
		$this->assertGreaterThan( 0, $checked, 'no numeric flag found; the bound check read nothing' );
	}
}
