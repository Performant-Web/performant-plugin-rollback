<?php
/**
 * Uninstall: the copy folder, the log and the pending list are removed (SPEC §9 data table, §14, flow 6).
 *
 * @package Performant\PluginRollback
 */

namespace Performant\PluginRollback\Tests;

use Performant\PluginRollback\Copier;
use Performant\PluginRollback\CopyStore;
use Performant\PluginRollback\UpdateLog;
use Performant\PluginRollback\UpdateWatcher;
use Performant\PluginRollback\Tests\Lab\Fixtures;
use Performant\PluginRollback\Tests\Lab\Updates;
use WP_UnitTestCase;

/**
 * Each test defines WP_UNINSTALL_PLUGIN, so each runs in its own process.
 */
class UninstallTest extends WP_UnitTestCase {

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

	public function set_up() {
		parent::set_up();
		$this->fixtures = new Fixtures();
		$this->store    = new CopyStore();
	}

	public function tear_down() {
		foreach ( array( WP_PLUGIN_DIR . '/perfrb-one', WP_PLUGIN_DIR . '/.perfrollback-old-perfrb-one', $this->store->root() ) as $dir ) {
			$this->remove_dir( $dir );
		}
		$this->fixtures->cleanup();
		parent::tear_down();
	}

	/**
	 * Run uninstall.php as WordPress does.
	 */
	private function uninstall(): void {
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'performant-plugin-rollback/performant-plugin-rollback.php' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress's own constant.
		}
		include dirname( __DIR__, 2 ) . '/uninstall.php';
	}

	/**
	 * Delete a folder and what is in it, if it is there.
	 *
	 * @param string $dir Folder.
	 */
	private function remove_dir( string $dir ): void {
		if ( ! is_dir( $dir ) ) {
			return;
		}
		$items = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $items as $item ) {
			$item->isDir() ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Test cleanup.
		}
		rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Test cleanup.
	}

	/**
	 * After a real update, everything we stored goes and nothing else does.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_uninstall_removes_the_copies_the_log_and_the_leftovers() {
		add_filter( 'filesystem_method', fn() => 'direct' ); // As root, WordPress would pick FTP.
		$watcher = new UpdateWatcher( new Copier( $this->store ), new UpdateLog() );
		$watcher->hook();
		$basename = $this->fixtures->install_plugin( 'perfrb-one', '1.0' );
		Updates::plugin( $basename, $this->fixtures->plugin_zip( 'perfrb-one', '1.1' ) );
		$watcher->unhook();
		update_option( 'perfrollback_pending', array( 'plugin' => array() ), false );
		wp_mkdir_p( WP_PLUGIN_DIR . '/.perfrollback-old-perfrb-one' );
		file_put_contents( WP_PLUGIN_DIR . '/.perfrollback-old-perfrb-one/perfrb-one.php', '<?php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Planting a leftover.

		$this->assertTrue( $this->store->has( 'plugin', $basename ), 'The lab update kept a copy.' );
		$this->assertNotFalse( get_option( 'perfrollback_log' ) );

		$this->uninstall();

		$this->assertDirectoryDoesNotExist( $this->store->root() );
		$this->assertFalse( get_option( 'perfrollback_log' ) );
		$this->assertFalse( get_option( 'perfrollback_pending' ) );
		$this->assertDirectoryDoesNotExist( WP_PLUGIN_DIR . '/.perfrollback-old-perfrb-one' );
		$this->assertDirectoryExists( WP_PLUGIN_DIR );
		$this->assertSame( '1.1', get_file_data( WP_PLUGIN_DIR . '/' . $basename, array( 'Version' => 'Version' ) )['Version'] );
	}

	/**
	 * Without the direct method the folder is left, nothing fails and the options still go.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_uninstall_without_the_direct_method_still_removes_the_options() {
		add_filter( 'filesystem_method', fn() => 'ftpext' );
		( new UpdateLog() )->add(
			array(
				'type' => 'plugin',
				'slug' => 'perfrb-x/perfrb-x.php',
				'from' => '1.0',
				'to'   => '1.1',
			)
		);
		update_option( 'perfrollback_pending', array( 'plugin' => array() ), false );
		$warnings = array();
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Catch any warning from uninstall.
		set_error_handler(
			static function ( $errno, $errstr ) use ( &$warnings ) {
				$warnings[] = $errstr;
				return true;
			}
		);

		$this->uninstall();
		restore_error_handler();

		$this->assertSame( array(), $warnings );
		$this->assertFalse( get_option( 'perfrollback_log' ) );
		$this->assertFalse( get_option( 'perfrollback_pending' ) );
	}
}
