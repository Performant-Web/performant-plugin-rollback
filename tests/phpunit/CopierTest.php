<?php
/**
 * Copier: copies an item's files before it updates, or says why not (SPEC §9, F1, F2).
 *
 * @package Performant\PluginRollback
 */

namespace Performant\PluginRollback\Tests;

use Performant\PluginRollback\Copier;
use Performant\PluginRollback\CopyStore;
use Performant\PluginRollback\FilesystemCheck;
use Performant\PluginRollback\Tests\Lab\FailingFilesystem;
use Performant\PluginRollback\Tests\Lab\Fixtures;
use WP_UnitTestCase;

/**
 * Covers Copier.
 */
class CopierTest extends WP_UnitTestCase {

	/**
	 * Fixtures.
	 *
	 * @var Fixtures
	 */
	private Fixtures $fixtures;

	/**
	 * Filesystem standing in as the global one.
	 *
	 * @var FailingFilesystem
	 */
	private FailingFilesystem $fs;

	/**
	 * Store.
	 *
	 * @var CopyStore
	 */
	private CopyStore $store;

	public function set_up() {
		parent::set_up();
		$this->fixtures = new Fixtures();
		$this->fs       = ( new FailingFilesystem() )->install();
		$this->store    = new CopyStore();
		$this->wipe();
		add_filter( 'filesystem_method', fn() => 'direct' ); // As root, WordPress would pick FTP.
	}

	public function tear_down() {
		$this->wipe();
		$this->fixtures->cleanup();
		$this->fs->restore();
		parent::tear_down();
	}

	/**
	 * Delete the copy folder.
	 */
	private function wipe(): void {
		if ( is_dir( $this->store->root() ) ) {
			$this->fs->delete( $this->store->root(), true );
		}
	}

	/**
	 * A copier, optionally with a free-space reader.
	 *
	 * @param callable|null $free Reader.
	 */
	private function copier( ?callable $free = null ): Copier {
		return new Copier( $this->store, new FilesystemCheck( $this->store, $free ) );
	}

	public function test_plugin_copy_reads_its_version() {
		$basename = $this->fixtures->install_plugin( 'perfrb-one', '1.0' );
		$result   = $this->copier()->copy( 'plugin', $basename );
		$this->assertTrue( $result['kept'], $result['code'] . ': ' . $result['reason'] );
		$this->assertSame( '1.0', $result['version'] );
		$this->assertStringContainsString( 'Version: 1.0', (string) file_get_contents( $this->store->path( 'plugin', $basename ) . '/perfrb-one.php' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	}

	public function test_single_file_plugin_and_theme_are_copied() {
		$single = $this->fixtures->install_plugin( 'perfrb-single.php', '2.0' );
		$this->fixtures->install_theme( 'perfrb-fixture-theme', '3.0' );
		$this->assertSame( '2.0', $this->copier()->copy( 'plugin', $single )['version'] );
		$this->assertFileExists( $this->store->path( 'plugin', $single ) . '/perfrb-single.php' );
		$this->assertSame( '3.0', $this->copier()->copy( 'theme', 'perfrb-fixture-theme' )['version'] );
		$this->assertFileExists( $this->store->path( 'theme', 'perfrb-fixture-theme' ) . '/style.css' );
	}

	public function test_a_second_copy_replaces_the_first() {
		$basename = $this->fixtures->install_plugin( 'perfrb-one', '1.0' );
		$this->copier()->copy( 'plugin', $basename );
		$this->fixtures->install_plugin( 'perfrb-one', '1.1' );
		$this->assertSame( '1.1', $this->copier()->copy( 'plugin', $basename )['version'] );
		$this->assertCount( 1, glob( $this->store->root() . '/plugins/*', GLOB_ONLYDIR ) );
		$this->assertStringContainsString( 'Version: 1.1', (string) file_get_contents( $this->store->path( 'plugin', $basename ) . '/perfrb-one.php' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	}

	public function test_low_space_keeps_the_older_copy() {
		$basename = $this->fixtures->install_plugin( 'perfrb-one', '1.0' );
		$this->copier()->copy( 'plugin', $basename );
		$this->fixtures->install_plugin( 'perfrb-one', '1.1' );
		$result = $this->copier( static fn() => 1 )->copy( 'plugin', $basename );
		$this->assertFalse( $result['kept'] );
		$this->assertSame( 'no-space', $result['code'] );
		$this->assertStringContainsString( 'Version: 1.0', (string) file_get_contents( $this->store->path( 'plugin', $basename ) . '/perfrb-one.php' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	}

	public function test_a_failing_copy_leaves_no_staging_folder() {
		$basename = $this->fixtures->install_plugin( 'perfrb-one', '1.0' );
		$this->fs->fail_on( 'copy', 1 );
		$result = $this->copier()->copy( 'plugin', $basename );
		$this->assertFalse( $result['kept'] );
		$this->assertSame( 'copy-failed', $result['code'] );
		$this->assertSame( array(), (array) glob( $this->store->root() . '/.staging/*' ) );
	}

	public function test_the_skip_filter_leaves_an_item_out() {
		$basename = $this->fixtures->install_plugin( 'perfrb-one', '1.0' );
		add_filter( 'perfrollback_skip_item', '__return_true' );
		$result = $this->copier()->copy( 'plugin', $basename );
		$this->assertSame( 'skipped', $result['code'] );
		$this->assertFalse( $this->store->has( 'plugin', $basename ) );
	}

	public function test_our_own_plugin_is_never_copied() {
		$result = $this->copier()->copy( 'plugin', plugin_basename( PERFROLLBACK_FILE ) );
		$this->assertFalse( $result['kept'] );
		$this->assertSame( 'self', $result['code'] );
	}
}
