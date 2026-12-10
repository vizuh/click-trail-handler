<?php
/**
 * Contract: every form adapter is registered, has a platform slug, has a capture switch, and is listed
 * in the docs that enumerate the slugs.
 *
 * Adding an adapter touches five lists (adapter file, register map, PLATFORM_KEYS, the form_capture
 * defaults, three doc lines). They drifted in practice: Everest Forms, JetFormBuilder and Kadence each
 * landed with a doc list that the next merge had to repair by hand. This test makes the drift a failure.
 *
 * Reads source text rather than loading the classes, so it needs no WordPress runtime.
 *
 * @package ClickTrail
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Class FormPlatformRegistryContractTest
 */
final class FormPlatformRegistryContractTest extends TestCase {

	private const ROOT = __DIR__ . '/../..';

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
	 * Adapter class => platform slug, from Form_Integration_Manager::PLATFORM_KEYS.
	 *
	 * @return array<string,string>
	 */
	private static function platform_keys(): array {
		$source = self::read( 'includes/integrations/class-form-integration-manager.php' );
		self::assertSame( 1, preg_match( '/const PLATFORM_KEYS = array\((.*?)\);/s', $source, $block ) );
		preg_match_all( "/'(CLICUTCL\\\\[^']+)'\s*=>\s*'([a-z0-9_-]+)'/", $block[1], $pairs, PREG_SET_ORDER );
		$map = array();
		foreach ( $pairs as $pair ) {
			$map[ str_replace( '\\\\', '\\', $pair[1] ) ] = $pair[2];
		}
		self::assertNotEmpty( $map );
		return $map;
	}

	/**
	 * Slugs listed between backticks on the one line of $path that contains $marker.
	 *
	 * @param string $path   Doc path.
	 * @param string $marker Text that identifies the line.
	 * @return string[]
	 */
	private static function doc_slugs( string $path, string $marker ): array {
		$lines = array_values(
			array_filter(
				explode( "\n", self::read( $path ) ),
				static function ( string $line ) use ( $marker ): bool {
					return false !== strpos( $line, $marker );
				}
			)
		);
		self::assertCount( 1, $lines, "{$path}: expected exactly one line containing {$marker}" );
		preg_match_all( '/`([a-z0-9]+(?:[_-][a-z0-9]+)*)`/', $lines[0], $matches );
		$slugs = array_values( array_intersect( $matches[1], array_values( self::platform_keys() ) ) );
		sort( $slugs );
		return $slugs;
	}


	/**
	 * Every adapter file (except the abstract base) is in PLATFORM_KEYS and in the register map.
	 */
	public function test_every_adapter_file_is_registered_with_a_slug(): void {
		$keys     = self::platform_keys();
		$manager  = self::read( 'includes/integrations/class-form-integration-manager.php' );
		$files    = glob( self::ROOT . '/includes/integrations/forms/class-*-adapter.php' );
		$expected = array();
		foreach ( $files as $file ) {
			$name = basename( $file );
			if ( 'class-abstract-form-adapter.php' === $name ) {
				continue;
			}
			$expected[] = $name;
			self::assertStringContainsString( "'forms/{$name}'", $manager, "{$name} is not in Form_Integration_Manager's register map" );
		}

		preg_match_all( "/'(CLICUTCL\\\\Integrations\\\\Forms\\\\[A-Za-z0-9_]+)'\s*=>\s*'forms\/(class-[a-z0-9-]+\.php)'/", $manager, $registered, PREG_SET_ORDER );
		$registered_files = array_column( $registered, 2 );
		sort( $expected );
		sort( $registered_files );
		self::assertSame( $expected, $registered_files, 'register map and adapter files differ' );
		foreach ( $registered as $row ) {
			self::assertArrayHasKey( $row[1], $keys, "{$row[1]} is registered but has no PLATFORM_KEYS slug" );
		}
		self::assertCount( count( $expected ), $keys, 'PLATFORM_KEYS and adapter files differ' );
	}

	/**
	 * The form_capture defaults have one switch per slug, and no other.
	 */
	public function test_form_capture_defaults_match_platform_keys(): void {
		$source = self::read( 'includes/tracking/class-settings.php' );
		self::assertSame( 1, preg_match( "/'form_capture'\s*=>\s*array\((.*?)\),/s", $source, $block ) );
		preg_match_all( "/'([a-z0-9_-]+)'\s*=>\s*1/", $block[1], $matches );

		$defaults = $matches[1];
		$slugs    = array_values( self::platform_keys() );
		sort( $defaults );
		sort( $slugs );
		self::assertSame( $slugs, $defaults );
	}

	/**
	 * Doc lines that enumerate the slugs.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public function doc_lists(): array {
		return array(
			'HOOKS clicutcl_form_adapter_* $platform' => array( 'docs/reference/HOOKS-REFERENCE.md', '`$platform` is the slug written to `clicutcl_events`' ),
			'HOOKS clicutcl_form_submission_logged $provider' => array( 'docs/reference/HOOKS-REFERENCE.md', '- `$provider` (`string`):' ),
			'SETTINGS form_capture'                   => array( 'docs/guides/SETTINGS-AND-ADMIN.md', '- `form_capture`: one switch per form platform' ),
		);
	}

	/**
	 * Each doc list names every slug.
	 *
	 * @dataProvider doc_lists
	 *
	 * @param string $path   Doc path.
	 * @param string $marker Line marker.
	 */
	public function test_doc_list_names_every_platform_slug( string $path, string $marker ): void {
		$slugs = array_values( self::platform_keys() );
		sort( $slugs );
		self::assertSame( $slugs, self::doc_slugs( $path, $marker ), "{$path} slug list is out of date" );
	}
}
