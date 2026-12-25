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

	/**
	 * Class name => adapter source file, from the manager's register map.
	 *
	 * @return array<string,string>
	 */
	private static function adapter_files(): array {
		$manager = self::read( 'includes/integrations/class-form-integration-manager.php' );
		preg_match_all( "/'(CLICUTCL\\\\Integrations\\\\Forms\\\\[A-Za-z0-9_]+)'\s*=>\s*'forms\/(class-[a-z0-9-]+\.php)'/", $manager, $rows, PREG_SET_ORDER );
		$files = array();
		foreach ( $rows as $row ) {
			$files[ str_replace( '\\\\', '\\', $row[1] ) ] = 'includes/integrations/forms/' . $row[2];
		}
		self::assertNotEmpty( $files );
		return $files;
	}

	/**
	 * The slug each adapter passes to log_submission() is its PLATFORM_KEYS value.
	 */
	public function test_log_submission_slug_equals_platform_key(): void {
		$keys  = self::platform_keys();
		$files = self::adapter_files();
		foreach ( $keys as $class => $slug ) {
			self::assertArrayHasKey( $class, $files, "{$class} is not in the register map" );
			$count = preg_match_all( "/->log_submission\(\s*'([^']*)'/", self::read( $files[ $class ] ), $calls );
			self::assertSame( 1, $count, "{$class}: expected exactly one log_submission() call with a literal slug" );
			self::assertSame( $slug, $calls[1][0], "{$class} logs under a slug that differs from PLATFORM_KEYS" );
		}
	}

	/**
	 * Browser provider key => platform slug, from Core::disabled_form_capture_providers().
	 *
	 * @return array<string,string>
	 */
	private static function browser_provider_map(): array {
		$source = self::read( 'includes/class-clicutcl-core.php' );
		self::assertSame( 1, preg_match( '/function disabled_form_capture_providers\(\).*?\$slugs\s*=\s*array\((.*?)\);/s', $source, $block ) );
		preg_match_all( "/'([a-z0-9_]+)'\s*=>\s*'([a-z0-9_-]+)'/", $block[1], $pairs );
		self::assertNotEmpty( $pairs[1] );
		$map = array_combine( $pairs[1], $pairs[2] );
		self::assertCount( count( $pairs[1] ), $map, 'the browser map repeats a key' );
		return $map;
	}

	/**
	 * Every value of the browser provider map is a PLATFORM_KEYS slug.
	 */
	public function test_browser_provider_map_values_are_platform_keys(): void {
		foreach ( self::browser_provider_map() as $slug ) {
			self::assertContains( $slug, self::platform_keys(), "browser map slug {$slug} is not a PLATFORM_KEYS value" );
		}
	}

	/**
	 * The browser provider map covers every platform once, so each capture switch reaches the browser.
	 */
	public function test_browser_provider_map_covers_exactly_the_platform_keys(): void {
		$mapped = array_values( self::browser_provider_map() );
		$slugs  = array_values( self::platform_keys() );
		sort( $mapped );
		sort( $slugs );
		self::assertSame( $slugs, $mapped, 'disabled_form_capture_providers() and PLATFORM_KEYS differ' );
	}

	/**
	 * The keys PHP sends in `disabledForms` are exactly the names detectFormProvider() can return.
	 */
	public function test_browser_provider_map_keys_equal_the_detected_providers(): void {
		$script = self::read( 'assets/js/clicutcl-events.js' );
		self::assertSame( 1, preg_match( '/const FORM_PROVIDER_MARKERS = \[(.*?)\n    \];/s', $script, $block ) );
		preg_match_all( "/provider: '([^']+)'/", $block[1], $detected );
		self::assertSame( 1, preg_match( '/\n        detectFormProvider\(form\) \{(.*?)\n        \}/s', $script, $body ) );
		self::assertStringContainsString( 'FORM_PROVIDER_MARKERS.find(', $body[1] );
		self::assertSame( 0, preg_match( "/return '[^']+'/", $body[1] ), 'detectFormProvider() returns a name that is not in FORM_PROVIDER_MARKERS' );

		$keys  = array_keys( self::browser_provider_map() );
		$names = $detected[1];
		sort( $keys );
		sort( $names );
		self::assertSame( $names, $keys, 'disabled_form_capture_providers() and FORM_PROVIDER_MARKERS differ' );
	}

	/**
	 * Setup_Detector::detect_forms() rows as label => presence expression (whitespace collapsed).
	 *
	 * @return array<int,array{0:string,1:string}>
	 */
	private static function detector_rows(): array {
		$source = self::read( 'includes/admin/class-setup-detector.php' );
		self::assertSame( 1, preg_match( '/function detect_forms\(\): array \{(.*?)\n\t\}/s', $source, $block ) );
		preg_match_all( "/'label'\s*=>\s*'([^']+)',\s*'active'\s*=>\s*(.*?),\s*\)/s", $block[1], $rows, PREG_SET_ORDER );
		$out = array();
		foreach ( $rows as $row ) {
			$out[] = array( $row[1], (string) preg_replace( '/\s+/', ' ', trim( $row[2] ) ) );
		}
		return $out;
	}

	/**
	 * detect_forms() has exactly one row per adapter, with the adapter's label and presence check.
	 */
	public function test_setup_detector_rows_mirror_the_adapters(): void {
		$rows   = self::detector_rows();
		$files  = self::adapter_files();
		$labels = array_column( $rows, 1, 0 );
		self::assertCount( count( self::platform_keys() ), $rows, 'detect_forms() needs one row per PLATFORM_KEYS adapter' );
		self::assertCount( count( $rows ), $labels, 'detect_forms() repeats a label' );

		foreach ( array_keys( self::platform_keys() ) as $class ) {
			$source = self::read( $files[ $class ] );
			self::assertSame( 1, preg_match( "/function get_platform_name\(\) \{\s*return '([^']+)';/", $source, $name ), "{$class}: platform name" );
			self::assertSame( 1, preg_match( '/function is_active\(\) \{\s*return (.*?);\s*\}/s', $source, $active ), "{$class}: is_active()" );
			self::assertArrayHasKey( $name[1], $labels, "detect_forms() has no row labelled {$name[1]}" );
			self::assertSame( (string) preg_replace( '/\s+/', ' ', trim( $active[1] ) ), $labels[ $name[1] ], "{$name[1]}: detect_forms() check differs from is_active()" );
		}
	}

	/**
	 * The wizard and the Conflict Scan share one cache-plugin list.
	 */
	public function test_cache_detection_has_one_shared_list(): void {
		$detector = self::read( 'includes/admin/class-setup-detector.php' );
		$trait    = self::read( 'includes/admin/traits/trait-admin-diagnostics-ajax.php' );

		self::assertSame( 1, preg_match( '/function detect_cache_conflict_labels\(\): array \{(.*?)\n\t\}/s', $trait, $body ) );
		self::assertSame( 'return Setup_Detector::detect_caching();', trim( $body[1] ), 'the scan must use the shared list' );
		self::assertStringNotContainsString( "defined( 'WP_ROCKET_VERSION' )", $trait, 'the scan carries its own copy of the list' );

		self::assertSame( 1, preg_match( '/function detect_caching\(\): array \{(.*?)\n\t\}/s', $detector, $list ) );
		foreach ( array( 'WP Rocket', 'LiteSpeed Cache', 'WP Super Cache', 'Autoptimize', 'NitroPack', 'SiteGround Optimizer', 'W3 Total Cache', 'WP Engine', 'Cloudflare' ) as $label ) {
			self::assertStringContainsString( "'{$label}'", $list[1], "{$label} is missing from the shared cache list" );
		}
	}

	/**
	 * Form-readiness analyzer id => platform slug. The analyzer uses its own ids; this map is the one
	 * place that ties them to PLATFORM_KEYS.
	 *
	 * @return array<string,string>
	 */
	private static function readiness_slugs(): array {
		return array(
			'cf7'        => 'contact-form-7',
			'elementor'  => 'elementor_forms',
			'everest'    => 'everestforms',
			'fluent'     => 'fluentform',
			'formidable' => 'formidable',
			'forminator' => 'forminator',
			'gravity'    => 'gravityforms',
			'jetform'    => 'jetformbuilder',
			'kadence'    => 'kadence_forms',
			'metform'    => 'metform',
			'ninja'      => 'ninjaforms',
			'sureforms'  => 'sureforms',
			'wpforms'    => 'wpforms',
		);
	}

	/**
	 * The readiness ids are exactly the analyzer's ADAPTER_PATTERNS keys and map onto exactly the platform slugs.
	 */
	public function test_readiness_ids_map_onto_platform_slugs(): void {
		$source = self::read( 'includes/Intelligence/class-form-readiness-analyzer.php' );
		self::assertSame( 1, preg_match( '/const ADAPTER_PATTERNS = array\((.*?)\);/s', $source, $block ) );
		preg_match_all( "/'([a-z0-9_]+)'\s*=>\s*'[a-z_]+'/", $block[1], $ids );

		$map = self::readiness_slugs();
		$got = $ids[1];
		$ids = array_keys( $map );
		sort( $got );
		sort( $ids );
		self::assertSame( $got, $ids, 'readiness map and ADAPTER_PATTERNS keys differ' );

		$slugs    = array_values( $map );
		$expected = array_values( self::platform_keys() );
		sort( $slugs );
		sort( $expected );
		self::assertSame( $expected, $slugs, 'readiness map does not cover exactly the PLATFORM_KEYS slugs' );
	}
}
