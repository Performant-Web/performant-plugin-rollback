<?php
/**
 * CopyFailure: a copy that cannot be made never stops the update (SPEC F2, §6.4, flow 2).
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
 * Covers UpdateWatcher when copying fails.
 */
class CopyFailureTest extends WP_UnitTestCase {

	/**
	 * Free space the check reports; null reads the disk.
	 *
	 * @var int|null
	 */
	private ?int $free = null;

	/**
	 * Whether the filesystem method reads as ftpext, only while a copy is made.
	 *
	 * @var bool
	 */
	private bool $ftp = false;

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

	protected function make_watcher(): UpdateWatcher {
		$check = new FilesystemCheck( $this->store, fn() => $this->free ?? disk_free_space( $this->store->root() ) );
		return new UpdateWatcher( new Copier( $this->store, $check ), new UpdateLog() );
	}

	public function test_low_space_still_updates_and_keeps_the_older_copy() {
		$basename = $this->fixtures->install_plugin( 'perfrb-one', '1.0' );
		Updates::plugin( $basename, $this->fixtures->plugin_zip( 'perfrb-one', '1.1' ) );
		$this->assertSame( '1.0', $this->copy_version( $basename ) );

		$this->free = 1;
		Updates::plugin( $basename, $this->fixtures->plugin_zip( 'perfrb-one', '1.2' ) );

		$this->assertSame( '1.2', \Performant\PluginRollback\Versions::plugin( WP_PLUGIN_DIR . '/' . $basename ) );
		$this->assertSame( '1.0', $this->copy_version( $basename ) );
		$row = $this->rows()[1];
		$this->assertSame( 'none', $row['copy'] );
		$this->assertStringContainsString( 'not enough disk space', $row['reason'] );
	}

	public function test_an_ftp_filesystem_still_updates_with_no_copy() {
		$basename = $this->fixtures->install_plugin( 'perfrb-one', '1.0' );
		add_filter(
			'upgrader_pre_install',
			function ( $value ) {
				$this->ftp = true;
				return $value;
			},
			5
		);
		add_filter(
			'upgrader_pre_install',
			function ( $value ) {
				$this->ftp = false;
				return $value;
			},
			11
		);
		add_filter( 'filesystem_method', fn( $method ) => $this->ftp ? 'ftpext' : $method, 99 );

		Updates::plugin( $basename, $this->fixtures->plugin_zip( 'perfrb-one', '1.1' ) );

		$this->assertSame( '1.1', \Performant\PluginRollback\Versions::plugin( WP_PLUGIN_DIR . '/' . $basename ) );
		$this->assertSame( '', $this->copy_version( $basename ), wp_json_encode( $this->rows() ) );
		$rows = $this->rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'none', $rows[0]['copy'] );
		$this->assertSame( 'not-direct', $rows[0]['code'] );
	}
}
