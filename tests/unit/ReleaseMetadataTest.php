<?php
/**
 * Release metadata agrees across files (spec 048 FR-044, SC-005): the plugin header, CLICUTCL_VERSION,
 * changelog.txt and readme.txt name the same version; the minimums stay; the current Upgrade Notice fits
 * WordPress.org's 300 characters; product copy carries no forbidden claim; the readme FAQ lists exactly
 * the snapshot WP-CLI commands. No assertion names the current version, so nothing here is edited at a
 * version bump. One method concerns the 2.0.0 blocks by name.
 *
 * @package ClickTrail
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Class ReleaseMetadataTest
 */
final class ReleaseMetadataTest extends TestCase {

	private const ROOT = __DIR__ . '/../..';

	private const FAQ_HEADING = '= Can I check ClickTrail from WP-CLI? =';

	private const WP_CLI_DOC = 'https://github.com/vizuh/click-trail-handler/blob/main/docs/reference/WP-CLI.md';

	/**
	 * First sentence of the 2.0.0 entry on path A (spec 048 FR-029).
	 */
	private const PATH_A_SENTENCE = 'No breaking changes: settings, forms and tracking keep working as before.';

	/**
	 * Phrases product copy must not use (spec 048 FR-037, plan.md "Copy rules").
	 */
	private const FORBIDDEN = array(
		'AI fixes',
		'auto-repair',
		'auto repair',
		'self-healing',
		'self healing',
		'agent can change',
		'applies the repair',
		'repairs automatically',
		'MCP support',
		'MCP server included',
		'correção automática',
		'autocorreção',
		'auto-reparo',
		'autorreparo',
		'autocura',
		'o agente pode alterar',
		'aplica o reparo',
		'suporte a MCP',
	);

	private static function read( string $file ): string {
		$path = self::ROOT . '/' . $file;
		return is_file( $path ) ? (string) file_get_contents( $path ) : '';
	}

	private static function header_version(): string {
		preg_match( '/^\s*\*\s*Version:\s*(\S+)\s*$/m', self::read( 'clicutcl.php' ), $m );
		return $m[1] ?? '';
	}

	private static function constant_version(): string {
		preg_match( "/define\(\s*'CLICUTCL_VERSION',\s*'([^']+)'\s*\)/", self::read( 'clicutcl.php' ), $m );
		return $m[1] ?? '';
	}

	/**
	 * Section of readme.txt under `== $name ==`, up to the next `== ... ==` heading.
	 */
	private static function readme_section( string $name ): string {
		$readme = self::read( 'readme.txt' );
		$start  = strpos( $readme, '== ' . $name . ' ==' );
		if ( false === $start ) {
			return '';
		}
		$rest = substr( $readme, $start + strlen( $name ) + 6 );
		return preg_match( '/^== [^=]+ ==\s*$/m', $rest, $m, PREG_OFFSET_CAPTURE ) ? substr( $rest, 0, $m[0][1] ) : $rest;
	}

	/**
	 * Body of the `= $heading =` entry inside a text, up to the next `= ... =` heading.
	 */
	private static function entry( string $text, string $heading ): ?string {
		$marker = '= ' . $heading . ' =';
		$start  = strpos( $text, $marker );
		if ( false === $start ) {
			return null;
		}
		$rest = substr( $text, $start + strlen( $marker ) );
		return trim( preg_match( '/^= [^=]+ =\s*$/m', $rest, $m, PREG_OFFSET_CAPTURE ) ? substr( $rest, 0, $m[0][1] ) : $rest );
	}

	/**
	 * Release headings of changelog.txt in file order (`Unreleased` included).
	 *
	 * @return string[]
	 */
	private static function changelog_headings(): array {
		preg_match_all( '/^= ([^=]+?) =\s*$/m', self::read( 'changelog.txt' ), $m );
		return $m[1];
	}

	/**
	 * CLI paths of every snapshot operation.
	 *
	 * @return string[]
	 */
	private static function snapshot_cli_paths(): array {
		$paths = array();
		foreach ( (array) glob( self::ROOT . '/docs/reference/agent-operations/*.json' ) as $file ) {
			$snapshot = json_decode( (string) file_get_contents( (string) $file ), true );
			foreach ( $snapshot['operations'] as $operation ) {
				if ( is_string( $operation['cli'] ?? null ) ) {
					$paths[] = $operation['cli'];
				}
			}
		}
		sort( $paths );
		return $paths;
	}

	public function test_version_strings_agree(): void {
		$version = self::constant_version();
		$this->assertMatchesRegularExpression( '/^\d+\.\d+\.\d+$/', $version );
		$this->assertSame( $version, self::header_version() );

		$releases = array_values( array_filter( self::changelog_headings(), static fn( $h ) => 'Unreleased' !== $h ) );
		$this->assertNotEmpty( $releases );
		$this->assertSame( $version, $releases[0], 'the first release heading of changelog.txt is the plugin version' );

		$this->assertNotNull( self::entry( self::readme_section( 'Changelog' ), $version ), 'readme.txt == Changelog == has an entry for ' . $version );
		$this->assertNotNull( self::entry( self::readme_section( 'Upgrade Notice' ), $version ), 'readme.txt == Upgrade Notice == has an entry for ' . $version );

		preg_match( '/^Stable tag:\s*(\S+)\s*$/m', self::read( 'readme.txt' ), $m );
		$stable = $m[1] ?? '';
		$this->assertTrue( $stable === $version || in_array( $stable, $releases, true ), 'Stable tag is this version or a released one, got ' . $stable );
	}

	public function test_product_readmes_name_the_current_release(): void {
		$version = self::constant_version();
		$lines   = array(
			'README.md'       => 'The current release is ' . $version . ' on GitHub and WordPress.org.',
			'README.en.md'    => 'The current release is ' . $version . ' on GitHub and WordPress.org.',
			'README.pt-BR.md' => 'A versão atual é a ' . $version . ', no GitHub e no WordPress.org.',
		);
		foreach ( $lines as $file => $line ) {
			$this->assertStringContainsString( $line, self::read( $file ), $file . ' names the current release' );
		}
	}

	public function test_minimums_unchanged(): void {
		foreach ( array( 'clicutcl.php', 'readme.txt' ) as $file ) {
			$text = self::read( $file );
			$this->assertMatchesRegularExpression( '/Requires at least:\s*6\.5\s*$/m', $text, $file );
			$this->assertMatchesRegularExpression( '/Requires PHP:\s*8\.1\s*$/m', $text, $file );
		}
	}

	public function test_current_upgrade_notice_fits(): void {
		$notice = self::entry( self::readme_section( 'Upgrade Notice' ), self::constant_version() );
		$this->assertNotNull( $notice );
		$this->assertNotSame( '', $notice );
		$this->assertLessThanOrEqual( 300, mb_strlen( $notice ), 'Upgrade Notice: ' . mb_strlen( $notice ) . ' characters' );
	}

	public function test_short_description_fits(): void {
		$readme = self::read( 'readme.txt' );
		$this->assertSame( 1, preg_match( '/^License URI:.*\R\R(.+)\R\R== Description ==/m', $readme, $m ) );
		$this->assertLessThanOrEqual( 150, mb_strlen( trim( $m[1] ) ) );
	}

	public function test_product_copy_has_no_forbidden_phrase(): void {
		$changelog = self::read( 'changelog.txt' );
		$releases  = array_values( array_filter( self::changelog_headings(), static fn( $h ) => 'Unreleased' !== $h ) );
		$texts     = array(
			'readme.txt'                => self::read( 'readme.txt' ),
			'README.md'                 => self::read( 'README.md' ),
			'README.en.md'              => self::read( 'README.en.md' ),
			'README.pt-BR.md'           => self::read( 'README.pt-BR.md' ),
			'changelog.txt newest block' => (string) self::entry( $changelog, $releases[0] ),
		);
		$dist = 'dist/releases/' . self::constant_version() . '/CHANGELOG.md';
		if ( is_file( self::ROOT . '/' . $dist ) ) {
			$texts[ $dist ] = self::read( $dist );
		}

		foreach ( $texts as $file => $text ) {
			$this->assertNotSame( '', $text, $file );
			foreach ( self::FORBIDDEN as $phrase ) {
				$this->assertStringNotContainsStringIgnoringCase( $phrase, $text, "{$file} uses \"{$phrase}\"" );
			}
			foreach ( preg_split( '/\R/', $text ) as $line ) {
				if ( 1 === preg_match( '/\bMCP\b|wp ability/', $line ) ) {
					$this->assertMatchesRegularExpression( '/not tested|não testad/i', $line, "{$file}: a line naming MCP or wp ability must say it was not tested" );
				}
			}
		}
	}

	public function test_wp_cli_faq_lists_the_catalog_commands(): void {
		$paths = self::snapshot_cli_paths();
		$this->assertNotEmpty( $paths, 'docs/reference/agent-operations/ holds the snapshots' );

		$faq = self::readme_section( 'Frequently Asked Questions' );
		$this->assertStringContainsString( self::FAQ_HEADING, $faq );
		$entry = (string) self::entry( $faq, 'Can I check ClickTrail from WP-CLI?' );

		preg_match_all( '/^\*\s*`wp clicktrail ([a-z -]+?)`/m', $entry, $m );
		$listed = $m[1];
		sort( $listed );
		$this->assertSame( $paths, $listed );
		foreach ( array( '--format=json', '0 success', '1 error', '2 when', self::WP_CLI_DOC ) as $needle ) {
			$this->assertStringContainsString( $needle, $entry );
		}
	}

	public function test_2_0_0_entry(): void {
		if ( version_compare( self::constant_version(), '2.0.0', '<' ) ) {
			$this->assertNull( self::entry( self::readme_section( 'Upgrade Notice' ), '2.0.0' ), 'no 2.0.0 notice before 2.0.0' );
			return;
		}

		$block = self::entry( self::read( 'changelog.txt' ), '2.0.0' );
		$this->assertNotNull( $block, 'changelog.txt has a = 2.0.0 = block' );
		// The first entry, after an optional release-date line.
		$first = preg_match( '/^\*.*$/m', $block, $m ) ? $m[0] : '';
		$this->assertTrue( str_contains( $first, self::PATH_A_SENTENCE ) || str_contains( $first, 'lifecycle_disabled' ), 'first 2.0.0 changelog line: ' . $first );

		$readme_entry = self::entry( self::readme_section( 'Changelog' ), '2.0.0' );
		$this->assertNotNull( $readme_entry );
		$readme_first = preg_match( '/^\*.*$/m', $readme_entry, $m ) ? $m[0] : '';
		$this->assertTrue( str_contains( $readme_first, self::PATH_A_SENTENCE ) || str_contains( $readme_first, 'lifecycle_disabled' ), 'first 2.0.0 readme line: ' . $readme_first );
		$this->assertStringContainsString( 'Site Health', $readme_entry );

		$notice = self::entry( self::readme_section( 'Upgrade Notice' ), '2.0.0' );
		if ( null !== $notice ) {
			foreach ( array( 'WP-CLI', 'Site Health', 'off by default' ) as $needle ) {
				$this->assertStringContainsString( $needle, $notice );
			}
			// FR-031: 2.0.0 changes the schema (045 shipped, path B), so the notice names the table update
			// and the backup, and says that saved settings are not changed. Release review: the wording is
			// "Your saved settings are not changed" (a bare "No setting changes" read as "nothing else
			// changes" after the behaviour-change sentence), and the update runs outside visitor requests.
			foreach ( array( 'schema 7', 'back up large sites first', 'Your saved settings are not changed', 'admin, cron or WP-CLI' ) as $needle ) {
				$this->assertStringContainsString( $needle, $notice );
			}
		}
	}
}
