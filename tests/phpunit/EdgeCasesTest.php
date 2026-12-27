<?php
/**
 * Edge cases from SPEC §12, end to end: update, then restore.
 *
 * @package Performant\PluginRollback
 */

namespace Performant\PluginRollback\Tests;

use Performant\PluginRollback\Copier;
use Performant\PluginRollback\CopyStore;
use Performant\PluginRollback\Restorer;
use Performant\PluginRollback\UpdateLog;
use Performant\PluginRollback\UpdateWatcher;
use Performant\PluginRollback\Tests\Lab\Fixtures;
use Performant\PluginRollback\Tests\Lab\Updates;
use WP_UnitTestCase;

/**
 * An active parent theme, unusual folder names, two updates in one request, a 50 MB theme.
 */
class EdgeCasesTest extends WP_UnitTestCase {

	private const PARENT = 'perfrb-fixture-theme';
	private const CHILD  = 'perfrb-fixture-theme-child';

	/**
	 * Fixtures.
	 *
	 * @var Fixtures
	 */
	private Fixtures $fixtures;

	/**
	 * Store.
	 *
	 * @var CopyStore
	 */
	private CopyStore $store;

	/**
	 * Watcher that makes the copies.
	 *
	 * @var UpdateWatcher
	 */
	private UpdateWatcher $watcher;

	/**
	 * Items whose copies are removed in tear_down.
	 *
	 * @var list<array{0: string, 1: string}>
	 */
	private array $items = array();

	/**
	 * Theme folders removed in tear_down.
	 *
	 * @var list<string>
	 */
	private array $themes = array();

	public function set_up() {
		parent::set_up();
		add_filter( 'filesystem_method', fn() => 'direct' ); // As root, WordPress would pick FTP.
		$this->fixtures = new Fixtures();
		$this->store    = new CopyStore();
		delete_option( 'perfrollback_log' );
		delete_option( 'perfrollback_pending' );
		$this->watcher = new UpdateWatcher( new Copier( $this->store ), new UpdateLog() );
		$this->watcher->hook();
	}

	public function tear_down() {
		$this->watcher->unhook();
		foreach ( $this->items as $item ) {
			$this->store->remove( $item[0], $item[1] );
		}
		foreach ( $this->themes as $theme ) {
			$this->fixtures->remove_theme( $theme );
		}
		foreach ( array( 'perfrb-upper', 'perfrb.dots_and-dash', 'perfrb-one' ) as $folder ) {
			$this->remove_plugin_folder( $folder );
		}
		$this->remove_plugin_folder( 'PerfRB-Upper' );
		delete_option( 'perfrollback_log' );
		delete_option( 'perfrollback_pending' );
		$this->fixtures->cleanup();
		parent::tear_down();
	}

	/**
	 * Delete a folder of the plugins folder.
	 *
	 * @param string $folder Folder name.
	 */
	private function remove_plugin_folder( string $folder ): void {
		$dir = WP_PLUGIN_DIR . '/' . $folder;
		if ( is_dir( $dir ) ) {
			global $wp_filesystem;
			WP_Filesystem();
			$wp_filesystem->delete( $dir, true );
		}
	}

	/**
	 * Contents of a file.
	 *
	 * @param string $path File path.
	 */
	private function read( string $path ): string {
		return (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Test read.
	}

	public function test_restoring_the_parent_of_the_active_child_theme_keeps_the_child_active() {
		$this->themes  = array( self::PARENT, self::CHILD );
		$this->items[] = array( 'theme', self::PARENT );
		$this->fixtures->install_theme( self::PARENT, '1.0' );
		$this->fixtures->install_theme( self::CHILD, '1.0' );
		switch_theme( self::CHILD );
		$this->assertSame( self::PARENT, get_template() );

		Updates::theme( self::PARENT, $this->fixtures->theme_zip( self::PARENT, '1.1' ) );
		$this->assertSame( '1.1', wp_get_theme( self::PARENT )->get( 'Version' ) );

		$result = ( new Restorer( $this->store ) )->restore( 'theme', self::PARENT );

		$this->assertTrue( $result['ok'], $result['reason'] );
		wp_clean_themes_cache();
		$this->assertSame( '1.0', wp_get_theme( self::PARENT )->get( 'Version' ) );
		$this->assertSame( self::CHILD, get_stylesheet() );
		$this->assertSame( self::PARENT, get_template() );
	}

	/**
	 * Unusual plugin folder names.
	 *
	 * @return array<string, array{0: string}>
	 */
	public function unusual_names(): array {
		return array(
			'uppercase'              => array( 'PerfRB-Upper' ),
			'dots, underscore, dash' => array( 'perfrb.dots_and-dash' ),
		);
	}

	/**
	 * A plugin with an unusual folder name goes through update and restore.
	 *
	 * @dataProvider unusual_names
	 *
	 * @param string $slug Plugin folder.
	 */
	public function test_a_plugin_with_an_unusual_folder_name_updates_and_restores( string $slug ) {
		$basename      = $this->fixtures->install_plugin( $slug, '1.0' );
		$this->items[] = array( 'plugin', $basename );

		Updates::plugin( $basename, $this->fixtures->plugin_zip( $slug, '1.1' ) );
		$this->assertTrue( $this->store->has( 'plugin', $basename ) );
		$this->assertStringContainsString( 'Version: 1.1', $this->read( WP_PLUGIN_DIR . '/' . $basename ) );

		$result = ( new Restorer( $this->store ) )->restore( 'plugin', $basename );

		$this->assertTrue( $result['ok'], $result['reason'] );
		$this->assertSame( '1.0', $result['to'] );
		$this->assertStringContainsString( 'Version: 1.0', $this->read( WP_PLUGIN_DIR . '/' . $basename ) );
		$this->assertFalse( $this->store->has( 'plugin', $basename ) );
	}

	public function test_two_updates_in_one_request_keep_one_copy_and_two_ordered_rows() {
		$basename      = $this->fixtures->install_plugin( 'perfrb-one', '1.0' );
		$this->items[] = array( 'plugin', $basename );

		Updates::plugin( $basename, $this->fixtures->plugin_zip( 'perfrb-one', '1.1' ) );
		Updates::plugin( $basename, $this->fixtures->plugin_zip( 'perfrb-one', '1.2' ) );

		$this->assertStringContainsString( 'Version: 1.1', $this->read( $this->store->path( 'plugin', $basename ) . '/perfrb-one.php' ) );
		$this->assertCount( 1, glob( $this->store->root() . '/plugins/*', GLOB_ONLYDIR ) );
		// newest() is newest first (time, then id): the 1.1→1.2 row comes before the 1.0→1.1 row.
		$rows = ( new UpdateLog() )->newest();
		$this->assertCount( 2, $rows );
		$this->assertSame( array( '1.1', '1.2' ), array( $rows[0]['from'], $rows[0]['to'] ) );
		$this->assertSame( array( '1.0', '1.1' ), array( $rows[1]['from'], $rows[1]['to'] ) );
		$this->assertGreaterThan( $rows[1]['id'], $rows[0]['id'] );
	}

	/**
	 * A 50 MB theme goes through update and restore; times are recorded, not asserted.
	 *
	 * @group large
	 */
	public function test_a_50_mb_theme_updates_and_restores() {
		$this->themes[] = self::PARENT;
		$this->items[]  = array( 'theme', self::PARENT );
		$this->fixtures->install_large_theme( self::PARENT, '1.0', 50 );
		$zip = $this->fixtures->large_theme_zip( self::PARENT, '1.1', 50 );

		$start = microtime( true );
		Updates::theme( self::PARENT, $zip );
		$update = microtime( true ) - $start;
		$this->assertTrue( $this->store->has( 'theme', self::PARENT ) );

		$start  = microtime( true );
		$result = ( new Restorer( $this->store ) )->restore( 'theme', self::PARENT );
		$back   = microtime( true ) - $start;

		$this->assertTrue( $result['ok'], $result['reason'] );
		wp_clean_themes_cache();
		$this->assertSame( '1.0', wp_get_theme( self::PARENT )->get( 'Version' ) );
		$this->assertFileExists( get_theme_root() . '/' . self::PARENT . '/assets/blob-4.bin' );
		// SPEC §10: recorded, not gated.
		fwrite( STDERR, sprintf( "\n50 MB theme: update with copy %.2fs, restore %.2fs\n", $update, $back ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
	}
}
