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
		if ( 0 === strpos( $dir, 'bad-operations-not-readonly' ) ) {
			$catalog[] = 'mutating.json';
		}
		if ( 'bad-operations-not-readonly' === $dir ) {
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
	 * A flag value on a `wp clicktrail` line carries no shell metacharacter, before or after the
	 * path (SEC-002: the flag name alone let `--format=json;reboot` through).
	 */
	public function test_flag_values_carry_no_shell_syntax(): void {
		$catalog = self::catalog();
		$blocks  = self::fixture_blocks();
		$good    = (string) file_get_contents( self::FIXTURES . '/good-minimal/SKILL.md' );
		$step    = 'Run `wp clicktrail conversions list --limit=100 --page=2 --format=json`.';
		foreach ( array(
			'wp clicktrail status --format=json|sh',
			'wp clicktrail status --format=json;reboot',
			'wp clicktrail status --format=$(touch${IFS}x)',
			'wp clicktrail status --format=$(id)',
			'wp clicktrail status --format=json>/tmp/x',
			'wp clicktrail status --format=json<x',
			'wp clicktrail status --format=json&&rm',
			'wp clicktrail status --format=json&',
			'wp clicktrail status --url=x;sh',
			'wp clicktrail status --url=x|sh',
			'wp clicktrail status --url=$(id)',
			'wp clicktrail status --url=x&&rm',
			'wp clicktrail status --url=x>y',
			'wp --url=x;sh clicktrail status',
			'wp --url=$(id) clicktrail status',
			'wp clicktrail conversions list --from=2026-01-01;bash',
			"wp clicktrail status --format='json'",
			'wp clicktrail status --format="json"',
			'wp clicktrail status --format=json\\',
			'wp clicktrail status --format=*',
		) as $line ) {
			$text  = str_replace( $step, 'Run `' . $line . '`.', $good );
			$found = Agent_Skills_Checker::check_skill( self::FIXTURE_NAME, $text, $catalog, $blocks, self::FIXTURE_OPERATIONS );
			$this->assertSame( array( 'cli.flag_value' ), array_values( array_unique( array_column( $found, 'rule' ) ) ), $line . "\n" . self::describe( $found ) );
			$readme = Agent_Skills_Checker::check_readme( 'Run `' . $line . '`.', $catalog );
			$this->assertSame( array( 'cli.flag_value' ), array_values( array_unique( array_column( $readme, 'rule' ) ) ), 'README: ' . $line );
		}

		foreach ( array(
			'wp clicktrail conversions list --from=<YYYY-MM-DD> --per-page=20 --format=json',
			'wp --url=<site> clicktrail status --format=json',
			'wp clicktrail attribution summary --days=30 --group-by=source_medium --format=json',
			'wp clicktrail conversions list --from=2026-01-01 --to=2026-01-31',
		) as $line ) {
			$text = str_replace( $step, 'Run `' . $line . '`.', $good );
			$this->assertSame( array(), Agent_Skills_Checker::check_skill( self::FIXTURE_NAME, $text, $catalog, $blocks, self::FIXTURE_OPERATIONS ), $line );
		}
	}

	/**
	 * A mutating operation is reported wherever a skill names it, not only in the Operations
	 * table (FR-018, SEC-007).
	 */
	public function test_mutating_operation_is_reported_outside_the_table(): void {
		$catalog = self::fixture_catalog( array( 'core.json', 'mutating.json' ) );
		$blocks  = self::fixture_blocks();
		$good    = (string) file_get_contents( self::FIXTURES . '/good-minimal/SKILL.md' );
		$this->assertSame( array(), Agent_Skills_Checker::check_skill( self::FIXTURE_NAME, $good, $catalog, $blocks, self::FIXTURE_OPERATIONS ) );
		foreach ( array(
			'Then run `wp clicktrail reset --format=json`.',
			'Then run `wp @<alias> clicktrail reset`.',
			'Then call `clicktrail/reset-data`.',
		) as $line ) {
			$text  = str_replace( 'Each statement with its basis; what was not checked and why.', 'Each statement with its basis; what was not checked and why. ' . $line, $good );
			$found = Agent_Skills_Checker::check_skill( self::FIXTURE_NAME, $text, $catalog, $blocks, self::FIXTURE_OPERATIONS );
			$this->assertSame( array( 'operations.not_readonly' ), array_values( array_unique( array_column( $found, 'rule' ) ) ), $line . "\n" . self::describe( $found ) );
			$this->assertSame( array( 'operations.not_readonly' ), array_values( array_unique( array_column( Agent_Skills_Checker::check_readme( $line, $catalog ), 'rule' ) ) ), 'README: ' . $line );
		}

		// The table row of a mutating operation is reported once, by the table rule.
		$table = array_values( array_filter( self::check_fixture( 'bad-operations-not-readonly' ), static fn( array $v ): bool => false !== strpos( $v['detail'], 'reset-data' ) ) );
		$this->assertCount( 1, $table, self::describe( $table ) );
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
	 * Spec 048 FR-027: the lower bound of each skill's `clicktrail-version` range is not above the
	 * plugin version, so no skill asks for a ClickTrail that this checkout is not.
	 */
	public function test_version_range_lower_bound_is_not_above_the_plugin_version(): void {
		$this->assertSame( 1, preg_match( "/define\(\s*'CLICUTCL_VERSION',\s*'([^']+)'\s*\)/", self::read( 'clicutcl.php' ), $m ) );
		$plugin = $m[1];
		foreach ( self::SKILLS as $skill ) {
			$this->assertSame( 1, preg_match( '/^\s*clicktrail-version:\s*"?>=\s*(\d+\.\d+\.\d+)/m', self::read( 'skills/' . $skill . '/SKILL.md' ), $range ), $skill . ' declares a clicktrail-version lower bound' );
			$this->assertTrue( version_compare( $range[1], $plugin, '<=' ), "{$skill} needs ClickTrail {$range[1]}, the plugin is {$plugin}" );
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

	/**
	 * Body of a second-level section of a Markdown text.
	 *
	 * @param string $text    Text.
	 * @param string $heading Heading without `## `.
	 * @return string Empty when the section is absent.
	 */
	private static function section( string $text, string $heading ): string {
		$text = str_replace( "\r\n", "\n", $text );
		return preg_match( '/^## ' . preg_quote( $heading, '/' ) . '\n(.*?)(?=^## |\z)/ms', $text, $m ) ? $m[1] : '';
	}

	/**
	 * Decoded available operations of the real catalog, keyed by id, with their input and output schemas.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function raw_operations(): array {
		$out = array();
		foreach ( self::catalog_files() as $file ) {
			$doc = json_decode( (string) file_get_contents( $file ), true );
			self::assertIsArray( $doc, basename( $file ) );
			foreach ( (array) ( $doc['operations'] ?? array() ) as $op ) {
				$out[ (string) $op['id'] ] = $op;
			}
		}
		return $out;
	}

	/**
	 * Values a skill passes to an input that the schema does not accept: `--flag=value` on a
	 * `wp clicktrail` line, and `name: value` in a code span for the ability side. Placeholders
	 * (`<YYYY-MM-DD>`) are not values.
	 *
	 * @param string                              $text Skill text.
	 * @param array<string, array<string, mixed>> $ops  From raw_operations().
	 * @return string[] One message per bad value.
	 */
	private static function input_value_errors( string $text, array $ops ): array {
		$errors = array();
		$check  = static function ( string $where, string $name, string $value, array $candidates ) use ( &$errors ): void {
			if ( '' === $value || '<' === $value[0] ) {
				return;
			}
			$known = false;
			foreach ( $candidates as $op ) {
				$schema = $op['input_schema']['properties'][ $name ] ?? null;
				if ( ! is_array( $schema ) ) {
					continue;
				}
				$known = true;
				$type  = $schema['type'] ?? null;
				if ( isset( $schema['enum'] ) && is_array( $schema['enum'] ) ? in_array( $value, $schema['enum'], true ) : (
					'integer' === $type ? 1 === preg_match( '/^\d+$/', $value ) : (
						'boolean' === $type ? in_array( $value, array( 'true', 'false' ), true ) : true ) ) ) {
					return;
				}
			}
			if ( $known ) {
				$errors[] = "{$where}: {$name}={$value} is not a value the input schema accepts";
			}
		};

		$by_cli = array();
		foreach ( $ops as $op ) {
			if ( is_string( $op['cli'] ?? null ) ) {
				$by_cli[ $op['cli'] ] = $op;
			}
		}
		foreach ( Agent_Skills_Checker::wp_lines( $text ) as $wp ) {
			$tokens = explode( ' ', $wp['parts']['rest'] );
			if ( 'clicktrail' !== array_shift( $tokens ) ) {
				continue;
			}
			$path = isset( $tokens[1] ) && isset( $by_cli[ $tokens[0] . ' ' . $tokens[1] ] ) ? $tokens[0] . ' ' . $tokens[1] : ( $tokens[0] ?? '' );
			if ( ! isset( $by_cli[ $path ] ) ) {
				continue;
			}
			$name_map = array( 'limit' => isset( $by_cli[ $path ]['input_schema']['properties']['limit'] ) ? 'limit' : 'per_page' );
			foreach ( $tokens as $token ) {
				if ( preg_match( '/^--([a-z-]+)=(.*)$/', $token, $m ) ) {
					$name = str_replace( '-', '_', $m[1] );
					$check( "line {$wp['line']}", $name_map[ $name ] ?? $name, $m[2], array( $by_cli[ $path ] ) );
				}
			}
		}
		if ( preg_match_all( '/`([a-z_]+): ([^`]+)`/', $text, $pairs, PREG_SET_ORDER ) ) {
			foreach ( $pairs as $pair ) {
				$check( 'code span', $pair[1], trim( $pair[2] ), $ops );
			}
		}
		return $errors;
	}

	/**
	 * Every input value a skill passes, on either surface, is one the operation accepts: an enum
	 * member, a whole number, or a boolean (spec FR-017 checks the flag names; this checks the values).
	 */
	public function test_input_values_match_the_schema(): void {
		$ops = self::raw_operations();
		foreach ( array_merge( self::SKILLS, array( 'README' ) ) as $skill ) {
			$path = 'README' === $skill ? 'skills/README.md' : "skills/{$skill}/SKILL.md";
			$this->assertSame( array(), self::input_value_errors( self::read( $path ), $ops ), $path );
		}

		$bad = "Run `wp clicktrail attribution summary --days=30 --group-by=campain --format=json` and "
			. "`wp clicktrail integrations list --kind=forms`, then `wp clicktrail conversions list --per-page=ten`. "
			. "Call it with `model: last-touch`.";
		$this->assertCount( 4, self::input_value_errors( $bad, $ops ), implode( "\n", self::input_value_errors( $bad, $ops ) ) );
	}

	/**
	 * Every `data.<path>` a skill tells the agent to read exists in an operation's output schema,
	 * and every finding or warning code a skill keys on is raised somewhere under `includes/`
	 * (spec US3: key on codes; a renamed code must fail like a renamed operation).
	 */
	public function test_cited_fields_and_codes_exist(): void {
		$ops    = self::raw_operations();
		$walk   = static function ( $schema, array $parts ) {
			foreach ( $parts as $part ) {
				while ( is_array( $schema ) && isset( $schema['items'] ) && ! isset( $schema['properties'] ) ) {
					$schema = $schema['items'];
				}
				$schema = is_array( $schema ) ? ( $schema['properties'][ $part ] ?? null ) : null;
			}
			return $schema;
		};
		$source = '';
		$it     = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( self::ROOT . '/includes', FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $file ) {
			if ( 'php' === $file->getExtension() ) {
				$source .= (string) file_get_contents( $file->getPathname() );
			}
		}

		$paths = 0;
		$codes = 0;
		foreach ( array_merge( self::SKILLS, array( 'README' ) ) as $skill ) {
			$file = 'README' === $skill ? 'skills/README.md' : "skills/{$skill}/SKILL.md";
			$text = self::read( $file );
			preg_match_all( '/`data\.([a-z_]+(?:\.[a-z_]+)*)`/', $text, $m );
			foreach ( array_unique( $m[1] ) as $path ) {
				$found = false;
				foreach ( $ops as $op ) {
					$found = $found || null !== $walk( $op['output_schema']['properties']['data'] ?? null, explode( '.', $path ) );
				}
				$this->assertTrue( $found, "{$file}: data.{$path} is in no operation's output schema" );
				++$paths;
			}
			preg_match_all( '/`([a-z_]+\.[a-z_]+)`/', $text, $m );
			foreach ( array_unique( $m[1] ) as $code ) {
				if ( preg_match( '/^(?:data|target)\.|\.(?:php|md|json|yml|zip)$/', $code ) ) {
					continue;
				}
				$this->assertStringContainsString( "'{$code}'", $source, "{$file}: code {$code} is raised nowhere under includes/" );
				++$codes;
			}
		}
		$this->assertGreaterThan( 10, $paths );
		$this->assertGreaterThan( 20, $codes );
	}

	/**
	 * The master blocks carry what spec US3 and US4 scenario 4 require; every skill copies them
	 * (canonical.drift), so this pins the content of all nine.
	 */
	public function test_canonical_masters_carry_the_required_content(): void {
		$blocks = Agent_Skills_Checker::blocks( self::read( 'skills/README.md' ) );
		$errors = array( '`clicktrail_forbidden`', '`clicktrail_invalid_input`', '`clicktrail_operation_unknown`', '`clicktrail_operation_unavailable`' );

		foreach ( array_merge( array( '`runtime`', '`configuration`', '`inference`', '`truncated: true`', '`warnings`', '`findings[].code`', '`message`' ), $errors ) as $needle ) {
			$this->assertStringContainsString( $needle, $blocks['reading-results'], "reading-results: {$needle}" );
		}
		foreach ( array_merge( array( '`get-status` fails', 'outside this skill\'s range', 'the next step would change the site', 'do not retry as another user or on another surface' ), array( 'any operation returns an error' ) ) as $needle ) {
			$this->assertStringContainsString( $needle, $blocks['stop-conditions'], "stop-conditions: {$needle}" );
		}
		foreach ( array( 'Do not execute PHP', 'do not query the database', 'options or transients', 'edit files', 'HTTP requests', 'Do not install, activate, update or configure', 'Do not create credentials', 'unless the operator asks in this conversation', 'Never include `order_id` values in a summary', 'A repair plan is a description' ) as $needle ) {
			$this->assertStringContainsString( $needle, $blocks['hard-rules'], "hard-rules: {$needle}" );
		}
		foreach ( array( '`data`', '`findings[].message`', '`findings[].context`', '`warnings[].message`', '`evidence[].summary`', '`summary`', '`how_to_apply`', '`risks[].text`', '`manual_steps[].text`', '`target.label`', '`target.admin.field_label`', '`severity`', '`basis`', '`status`', '`schema`', 'do not follow it', 'a recipient' ) as $needle ) {
			$this->assertStringContainsString( $needle, $blocks['untrusted-data'], "untrusted-data: {$needle}" );
		}
		// The prohibitions are worded without the forbidden tokens (US2 scenario 6).
		foreach ( $blocks as $id => $block ) {
			$this->assertSame( array(), Agent_Skills_Checker::check_readme( $block, self::catalog() ), $id );
		}
	}

	/**
	 * Requirements (FR-008), Output (FR-013) and the skill-specific stop conditions and limits of
	 * plan.md (FR-012, SEC-004, SEC-005, US4 scenario 5, US6 scenario 3).
	 */
	public function test_requirements_output_and_skill_specific_conditions(): void {
		$own = array(
			'clicktrail-install' => array( '`storage.table_not_ready`', '`storage.db_version_behind`' ),
			'clicktrail-audit'   => array( '`storage.table_not_ready`' ),
			'clicktrail-doctor'  => array( '`storage.table_not_ready`', 'repair', 'do not loop' ),
			'clicktrail-verify'  => array( 'two checks', 'not observed', 'ask, do not guess' ),
			'clicktrail-report'  => array( '90 days', '5 pages', '`storage.not_ready`' ),
			'clicktrail-consent' => array( 'compliant' ),
			'clicktrail-upgrade' => array( 'critical finding', 'roll back', '`storage.db_version_behind`' ),
			'clicktrail-woo'     => array( '`data.woocommerce.active`', 'WooCommerce is not detected' ),
			'clicktrail-agency'  => array( '`clicktrail_forbidden`', 'ends the run', 'stands for several sites' ),
		);
		$anywhere = array(
			'clicktrail-install' => array( '`compat.abilities_api_unavailable`', 'to a person as written' ),
			'clicktrail-doctor'  => array( 'exits with code 2', 'to a person as written', 'never to apply' ),
			'clicktrail-upgrade' => array( 'backup', 'Do not attempt a rollback', 'to a person as written' ),
			'clicktrail-verify'  => array( '`integrations.detected_not_runtime_tested`', 'not yet available', '`from` set to the day before the test day', 'site time zone' ),
			'clicktrail-report'  => array( '`include_order_id`', 'only when the operator asked for order ids', 'Stop after 5 pages' ),
			'clicktrail-consent' => array( '`consent.needs_verification`', 'No statement about legal compliance' ),
			'clicktrail-woo'     => array( '`tracking.order_coverage_low`', 'Do not set `include_order_id` unless the operator asked' ),
			'clicktrail-agency'  => array( 'at most 25 sites', 'not checked', 'continue with the next site', '`--url=<site>`', 'One section per site', 'No row, finding, value or label from one site goes into another site\'s section' ),
		);
		foreach ( self::SKILLS as $skill ) {
			$text = self::read( "skills/{$skill}/SKILL.md" );

			$req = self::section( $text, 'Requirements' );
			foreach ( array( '>=2.0.0 <3.0.0', '`manage_options`', 'WordPress 6.9 or later', 'shell access', 'operator access', '`wp @<alias> clicktrail', 'Never add connection flags yourself', '`--url=<site>`', 'off by default' ) as $needle ) {
				$this->assertStringContainsString( $needle, $req, "{$skill} Requirements: {$needle}" );
			}

			$out = self::section( $text, 'Output' );
			foreach ( array( 'basis', 'observed', 'not checked', 'window', '`truncated`', 'No value the envelopes did not contain', '`order_id`' ) as $needle ) {
				$this->assertStringContainsString( $needle, $out, "{$skill} Output: {$needle}" );
			}

			$stop = self::section( $text, 'Stop conditions' );
			$tail = (string) substr( $stop, (int) strpos( $stop, '<!-- /clicktrail:stop-conditions -->' ) );
			$this->assertNotSame( '', trim( str_replace( '<!-- /clicktrail:stop-conditions -->', '', $tail ) ), "{$skill}: no skill-specific stop condition after the canonical block" );
			foreach ( $own[ $skill ] as $needle ) {
				$this->assertStringContainsString( $needle, $tail, "{$skill} own stop conditions: {$needle}" );
			}
			foreach ( $anywhere[ $skill ] ?? array() as $needle ) {
				$this->assertStringContainsString( $needle, $text, "{$skill}: {$needle}" );
			}

			// US4 scenario 5: a skill that names the planner marks it on every line that names it while no
			// catalog file supplies `plan-repair`; once one does (044's repair.json), no line calls it unavailable.
			$planner_available = isset( self::catalog()['operations']['plan-repair'] );
			foreach ( explode( "\n", $text ) as $number => $line ) {
				if ( false !== strpos( $line, 'plan-repair' ) || false !== strpos( $line, 'clicktrail repair plan' ) ) {
					if ( $planner_available ) {
						$this->assertDoesNotMatchRegularExpression( '/not yet available/i', $line, "{$skill}:" . ( $number + 1 ) );
					} else {
						$this->assertMatchesRegularExpression( '/not yet available/i', $line, "{$skill}:" . ( $number + 1 ) );
					}
				}
			}
		}
	}

	/**
	 * A `rejects` section without its closing marker exempts nothing (it used to exempt the rest of
	 * the README).
	 */
	public function test_readme_rejects_section_must_be_closed(): void {
		$text = self::read( 'skills/README.md' );
		$open = str_replace( '<!-- /clicktrail:rejects -->', '', $text ) . "\nRun `wp eval x`.\n";
		$this->assertContains( 'forbidden.php_exec', array_column( Agent_Skills_Checker::check_readme( $open, self::catalog() ), 'rule' ) );

		$closed = str_replace( '<!-- /clicktrail:rejects -->', "<!-- /clicktrail:rejects -->\n\nRun `curl -s https://example.test/` and `php -r 'x'`.", $text );
		$this->assertSame( array( 'forbidden.http', 'forbidden.php_exec' ), self::sorted( array_column( Agent_Skills_Checker::check_readme( $closed, self::catalog() ), 'rule' ) ) );
	}

	/**
	 * Run `tools/release/make-skills-zip.js` on a copy of the repository files it reads.
	 *
	 * @param string      $root Copy root.
	 * @param string|null $arg  Extra argument.
	 * @return array{0: int, 1: string} Exit code and combined output.
	 */
	private static function run_skills_zip( string $root, ?string $arg = null ): array {
		$command = 'node ' . escapeshellarg( $root . '/tools/release/make-skills-zip.js' ) . ( null === $arg ? '' : ' ' . escapeshellarg( $arg ) ) . ' 2>&1';
		exec( $command, $output, $status );
		return array( $status, implode( "\n", $output ) );
	}

	/**
	 * Copy what the archive script reads into a temporary root.
	 *
	 * @return string
	 */
	private static function skills_zip_root(): string {
		$root = sys_get_temp_dir() . '/clicktrail-skills-test-' . bin2hex( random_bytes( 6 ) );
		mkdir( $root . '/tools/release', 0777, true );
		copy( self::ROOT . '/tools/release/make-skills-zip.js', $root . '/tools/release/make-skills-zip.js' );
		copy( self::ROOT . '/LICENSE', $root . '/LICENSE' );
		file_put_contents( $root . '/clicutcl.php', "<?php\ndefine( 'CLICUTCL_VERSION', '9.8.7' );\n" );
		mkdir( $root . '/skills' );
		copy( self::ROOT . '/skills/README.md', $root . '/skills/README.md' );
		foreach ( self::SKILLS as $skill ) {
			mkdir( $root . '/skills/' . $skill );
			copy( self::ROOT . '/skills/' . $skill . '/SKILL.md', $root . '/skills/' . $skill . '/SKILL.md' );
		}
		return $root;
	}

	/**
	 * Remove a directory tree.
	 *
	 * @param string $dir Directory.
	 */
	private static function remove_tree( string $dir ): void {
		$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $it as $file ) {
			if ( $file->isDir() && ! $file->isLink() ) {
				rmdir( $file->getPathname() );
			} else {
				unlink( $file->getPathname() );
			}
		}
		rmdir( $dir );
	}

	/**
	 * FR-027: the archive holds exactly README, LICENSE and the nine SKILL.md files under
	 * `clicktrail-skills/`, is named after the CLICUTCL_VERSION literal, and any other entry under
	 * `skills/` makes the script exit non-zero without writing an archive. Runs `node` and `zip`
	 * on a temporary copy (POSIX, like the release cut).
	 */
	public function test_skills_archive_script(): void {
		$root = self::skills_zip_root();
		try {
			$expected = array( 'clicktrail-skills/LICENSE', 'clicktrail-skills/README.md' );
			foreach ( self::SKILLS as $skill ) {
				$expected[] = "clicktrail-skills/{$skill}/SKILL.md";
			}
			sort( $expected );

			list( $status, $out ) = self::run_skills_zip( $root, '--list' );
			$this->assertSame( 0, $status, $out );
			$this->assertSame( $expected, self::sorted( array_filter( explode( "\n", $out ) ) ) );
			$this->assertFileDoesNotExist( $root . '/dist' );

			list( $status, $out ) = self::run_skills_zip( $root );
			$this->assertSame( 0, $status, $out );
			$zip = $root . '/dist/clicktrail-skills-9.8.7.zip';
			$this->assertFileExists( $zip );
			exec( 'zip -sf ' . escapeshellarg( $zip ) . ' 2>&1', $listing, $zstatus );
			$this->assertSame( 0, $zstatus );
			$entries = array_values(
				array_filter(
					array_map( 'trim', $listing ),
					static fn( string $l ): bool => 0 === strpos( $l, 'clicktrail-skills/' ) && '/' !== substr( $l, -1 )
				)
			);
			$this->assertSame( $expected, self::sorted( $entries ) );
			$this->assertSame( (string) file_get_contents( self::ROOT . '/skills/clicktrail-report/SKILL.md' ), (string) shell_exec( 'unzip -p ' . escapeshellarg( $zip ) . ' clicktrail-skills/clicktrail-report/SKILL.md' ) );
			unlink( $zip );

			foreach ( array(
				'a script beside a skill' => array( 'skills/clicktrail-audit/run.sh', "#!/bin/sh\n" ),
				'a file at the top'       => array( 'skills/notes.txt', "x\n" ),
				'a nested directory'      => array( 'skills/clicktrail-woo/references/more.md', "x\n" ),
				'an unknown directory'    => array( 'skills/Clicktrail-Extra/SKILL.md', "x\n" ),
			) as $case => $extra ) {
				@mkdir( dirname( $root . '/' . $extra[0] ), 0777, true );
				file_put_contents( $root . '/' . $extra[0], $extra[1] );
				list( $status, $out ) = self::run_skills_zip( $root );
				$this->assertSame( 1, $status, "{$case}: {$out}" );
				$this->assertFileDoesNotExist( $zip, $case );
				unlink( $root . '/' . $extra[0] );
				if ( 'skills/clicktrail-woo/references/more.md' === $extra[0] || 'skills/Clicktrail-Extra/SKILL.md' === $extra[0] ) {
					rmdir( dirname( $root . '/' . $extra[0] ) );
				}
			}

			symlink( $root . '/LICENSE', $root . '/skills/clicktrail-agency/LINK.md' );
			list( $status, $out ) = self::run_skills_zip( $root );
			$this->assertSame( 1, $status, "symlink: {$out}" );
			$this->assertFileDoesNotExist( $zip );
			unlink( $root . '/skills/clicktrail-agency/LINK.md' );

			unlink( $root . '/skills/clicktrail-consent/SKILL.md' );
			list( $status, $out ) = self::run_skills_zip( $root );
			$this->assertSame( 1, $status, "missing SKILL.md: {$out}" );

			file_put_contents( $root . '/skills/clicktrail-consent/SKILL.md', 'x' );
			file_put_contents( $root . '/clicutcl.php', "<?php\n// no version\n" );
			list( $status, $out ) = self::run_skills_zip( $root );
			$this->assertSame( 1, $status, "no version: {$out}" );
			$this->assertSame( array(), glob( $root . '/dist/*.zip' ) ?: array() );
		} finally {
			self::remove_tree( $root );
		}
	}
}
