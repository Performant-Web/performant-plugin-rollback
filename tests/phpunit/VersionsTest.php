<?php
/**
 * Versions reads an item's version from its header (SPEC §9).
 *
 * @package Performant\PluginRollback
 */

namespace Performant\PluginRollback\Tests;

use Performant\PluginRollback\Tests\Lab\Fixtures;
use Performant\PluginRollback\Versions;
use WP_UnitTestCase;

/**
 * Covers the version header reads that UpdateWatcher, Copier and CopyVerifier depend on.
 */
class VersionsTest extends WP_UnitTestCase {

	/**
	 * The fixtures.
	 *
	 * @var Fixtures
	 */
	private Fixtures $fixtures;

	/**
	 * Files this test wrote by hand, removed in tear_down.
	 *
	 * @var string[]
	 */
	private array $written = array();

	public function set_up() {
		parent::set_up();
		$this->fixtures = new Fixtures();
	}

	public function tear_down() {
		foreach ( $this->written as $path ) {
			wp_delete_file( $path );
		}
		$this->fixtures->cleanup();
		parent::tear_down();
	}

	public function test_plugin_in_a_folder_gives_its_header_version() {
		$basename = $this->fixtures->install_plugin( 'perfrb-fixture', '1.1' );

		$this->assertSame( '1.1', Versions::plugin( WP_PLUGIN_DIR . '/' . $basename ) );
	}

	public function test_single_file_plugin_gives_its_header_version() {
		$basename = $this->fixtures->install_plugin( 'perfrb-single.php', '2.3' );

		$this->assertSame( '2.3', Versions::plugin( WP_PLUGIN_DIR . '/' . $basename ) );
	}

	public function test_theme_gives_its_style_css_version() {
		$this->fixtures->install_theme( 'perfrb-fixture-theme', '1.4' );

		$this->assertSame( '1.4', Versions::theme( get_theme_root() . '/perfrb-fixture-theme' ) );
	}

	public function test_main_file_of_a_folder_plugin() {
		$this->assertSame(
			'/srv/plugins/akismet/akismet.php',
			Versions::main_file( '/srv/plugins/akismet', 'akismet/akismet.php' )
		);
	}

	public function test_main_file_of_a_single_file_plugin() {
		$this->assertSame(
			'/srv/plugins/hello.php',
			Versions::main_file( '/srv/plugins', 'hello.php' )
		);
	}

	public function test_missing_plugin_file_gives_empty_string() {
		$this->assertSame( '', Versions::plugin( WP_PLUGIN_DIR . '/perfrb-missing/perfrb-missing.php' ) );
	}

	public function test_missing_theme_gives_empty_string() {
		$this->assertSame( '', Versions::theme( get_theme_root() . '/perfrb-missing' ) );
	}

	public function test_empty_file_gives_empty_string() {
		$path = $this->write_file( 'perfrb-empty.php', '' );

		$this->assertSame( '', Versions::plugin( $path ) );
	}

	public function test_header_without_version_gives_empty_string() {
		$path = $this->write_file( 'perfrb-no-version.php', "<?php\n/**\n * Plugin Name: No version\n */\n" );

		$this->assertSame( '', Versions::plugin( $path ) );
	}

	/**
	 * Write a file in the plugins folder, for a case the fixtures do not build.
	 *
	 * @param string $name     File name.
	 * @param string $contents Contents.
	 * @return string Path.
	 */
	private function write_file( string $name, string $contents ): string {
		$path = WP_PLUGIN_DIR . '/' . $name;
		file_put_contents( $path, $contents ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.
		$this->written[] = $path;
		return $path;
	}
}
