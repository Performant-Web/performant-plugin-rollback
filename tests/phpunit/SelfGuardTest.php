<?php
/**
 * SelfGuard: our own update is never copied (SPEC §6.7); the restore part arrives with Restorer.
 *
 * @package Performant\PluginRollback
 */

namespace Performant\PluginRollback\Tests;

use Performant\PluginRollback\Copier;
use Performant\PluginRollback\CopyStore;
use Performant\PluginRollback\FilesystemCheck;
use Performant\PluginRollback\UpdateLog;
use Performant\PluginRollback\UpdateWatcher;
use Performant\PluginRollback\Tests\Lab\Fixtures;
use Performant\PluginRollback\Tests\Lab\Updates;
use WP_UnitTestCase;

/**
 * Covers UpdateWatcher's copy part of the self guard.
 */
class SelfGuardTest extends WP_UnitTestCase {

	/**
	 * Fixtures.
	 *
	 * @var Fixtures
	 */
	protected Fixtures $fixtures;

	/**
	 * Store.
	 *
	 * @var CopyStore
	 */
	protected CopyStore $store;

	/**
	 * Watcher under test.
	 *
	 * @var UpdateWatcher
	 */
	protected UpdateWatcher $watcher;

	public function set_up() {
		parent::set_up();
		$this->fixtures = new Fixtures();
		$this->store    = new CopyStore();
		$this->wipe();
		delete_option( 'perfrollback_log' );
		delete_option( 'perfrollback_pending' );
		$this->watcher = $this->make_watcher();
		$this->watcher->hook();
	}

	public function tear_down() {
		$this->watcher->unhook();
		$this->wipe();
		delete_option( 'perfrollback_log' );
		delete_option( 'perfrollback_pending' );
		$this->fixtures->cleanup();
		parent::tear_down();
	}

	/**
	 * The watcher; tests override to change how copies are made.
	 */
	protected function make_watcher(): UpdateWatcher {
		return new UpdateWatcher( new Copier( $this->store ), new UpdateLog() );
	}

	/**
	 * Delete the copy folder.
	 */
	protected function wipe(): void {
		$root = $this->store->root();
		if ( ! is_dir( $root ) ) {
			return;
		}
		$items = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $items as $item ) {
			$item->isDir() ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Test cleanup.
		}
	}

	/**
	 * Version in the copy of a plugin, '' when there is none.
	 *
	 * @param string $basename Plugin basename.
	 */
	protected function copy_version( string $basename ): string {
		$file = $this->store->path( 'plugin', $basename ) . '/' . basename( $basename );
		if ( ! is_readable( $file ) ) {
			return '';
		}
		return (string) get_file_data( $file, array( 'Version' => 'Version' ) )['Version'];
	}

	/**
	 * Rows of the log, oldest first.
	 *
	 * @return list<array<string, mixed>>
	 */
	protected function rows(): array {
		return array_reverse( ( new UpdateLog() )->newest() );
	}

	public function test_updating_our_own_basename_makes_no_copy() {
		// The hooks are called directly: a real upgrade here would replace the plugin the tests run from.
		$extra = array(
			'action' => 'update',
			'type'   => 'plugin',
			'plugin' => plugin_basename( PERFROLLBACK_FILE ),
		);
		$this->assertTrue( $this->watcher->before_install( true, $extra ) );
		$this->watcher->after_update( null, $extra + array( 'plugins' => array( $extra['plugin'] ) ) );

		$this->assertEmpty( glob( $this->store->root() . '/plugins/*' ) );
		$this->assertSame( array(), $this->rows() );
		$this->assertFalse( get_option( 'perfrollback_pending' ) );
	}
}
