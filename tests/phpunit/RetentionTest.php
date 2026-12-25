<?php
/**
 * Retention: the update log keeps the newest 200 rows (SPEC §6.5, flow 4, §12).
 *
 * @package Performant\PluginRollback
 */

namespace Performant\PluginRollback\Tests;

use Performant\PluginRollback\CopyStore;
use Performant\PluginRollback\Copier;
use Performant\PluginRollback\Pruner;
use Performant\PluginRollback\UpdateLog;
use Performant\PluginRollback\UpdateWatcher;
use Performant\PluginRollback\Tests\Lab\FailingFilesystem;
use Performant\PluginRollback\Tests\Lab\Fixtures;
use Performant\PluginRollback\Tests\Lab\Updates;
use WP_UnitTestCase;

/**
 * Covers the log cap.
 */
class RetentionTest extends WP_UnitTestCase {

	private const OPTION = 'perfrollback_log';

	/**
	 * Fixtures.
	 *
	 * @var Fixtures
	 */
	private Fixtures $fixtures;
	/**
	 * Direct filesystem.
	 *
	 * @var FailingFilesystem
	 */
	private FailingFilesystem $direct;
	/**
	 * Store.
	 *
	 * @var CopyStore
	 */
	private CopyStore $store;
	/**
	 * Watcher.
	 *
	 * @var UpdateWatcher
	 */
	private UpdateWatcher $watcher;
	/**
	 * Pruner under test.
	 *
	 * @var Pruner
	 */
	private Pruner $pruner;

	public function set_up() {
		parent::set_up();
		delete_option( self::OPTION );
		delete_option( 'perfrollback_pending' );
		$this->fixtures = new Fixtures();
		$this->direct   = ( new FailingFilesystem() )->install();
		$this->store    = new CopyStore();
		$this->pruner   = new Pruner( $this->store );
		$this->wipe();
		$this->watcher = new UpdateWatcher( new Copier( $this->store ), new UpdateLog() );
		$this->watcher->hook();
	}

	public function tear_down() {
		$this->watcher->unhook();
		$this->wipe();
		$this->fixtures->cleanup();
		$this->direct->restore();
		delete_option( self::OPTION );
		delete_option( 'perfrollback_pending' );
		parent::tear_down();
	}

	private function wipe(): void {
		if ( is_dir( $this->store->root() ) ) {
			$this->direct->delete( $this->store->root(), true );
		}
	}

	private function copy_dir( string $type, string $name ): string {
		return $this->store->root() . '/' . $type . 's/' . $name;
	}

	public function test_a_deleted_plugin_loses_its_copy_and_pending_entry_but_keeps_its_log_row() {
		$basename = $this->fixtures->install_plugin( 'perfrb-one', '1.0' );
		Updates::plugin( $basename, $this->fixtures->plugin_zip( 'perfrb-one', '1.1' ) );
		$this->assertDirectoryExists( $this->copy_dir( 'plugin', 'perfrb-one' ) );

		$this->assertTrue( $this->pruner->plugin_deleted( $basename, true ) );

		$this->assertDirectoryDoesNotExist( $this->copy_dir( 'plugin', 'perfrb-one' ) );
		$this->assertArrayNotHasKey( "plugin:$basename", get_option( 'perfrollback_pending' ) );
		$this->assertCount( 1, ( new UpdateLog() )->newest() );
	}

	public function test_a_failed_delete_keeps_the_copy() {
		$basename = $this->fixtures->install_plugin( 'perfrb-one', '1.0' );
		Updates::plugin( $basename, $this->fixtures->plugin_zip( 'perfrb-one', '1.1' ) );
		$this->assertFalse( $this->pruner->plugin_deleted( $basename, false ) );
		$this->assertDirectoryExists( $this->copy_dir( 'plugin', 'perfrb-one' ) );
	}

	public function test_a_deleted_theme_loses_its_copy_and_pending_entry() {
		$this->fixtures->install_theme( 'perfrb-fixture-theme', '1.0' );
		Updates::theme( 'perfrb-fixture-theme', $this->fixtures->theme_zip( 'perfrb-fixture-theme', '1.1' ) );
		$this->assertDirectoryExists( $this->copy_dir( 'theme', 'perfrb-fixture-theme' ) );

		$this->assertTrue( $this->pruner->theme_deleted( 'perfrb-fixture-theme', true ) );

		$this->assertDirectoryDoesNotExist( $this->copy_dir( 'theme', 'perfrb-fixture-theme' ) );
		$this->assertArrayNotHasKey( 'theme:perfrb-fixture-theme', get_option( 'perfrollback_pending' ) );
		$this->assertCount( 1, ( new UpdateLog() )->newest() );
	}

	public function test_a_deleted_single_file_plugin_loses_its_copy() {
		$basename = $this->fixtures->install_plugin( 'perfrb-single.php', '1.0' );
		Updates::plugin( $basename, $this->fixtures->plugin_zip( 'perfrb-single.php', '1.1' ) );
		$this->assertDirectoryExists( $this->copy_dir( 'plugin', 'perfrb-single' ) );

		$this->assertTrue( $this->pruner->plugin_deleted( $basename, true ) );

		$this->assertDirectoryDoesNotExist( $this->copy_dir( 'plugin', 'perfrb-single' ) );
	}

	public function test_a_copy_equal_to_the_installed_version_is_discarded() {
		$basename = $this->fixtures->install_plugin( 'perfrb-one', '1.0' );
		Updates::plugin( $basename, $this->fixtures->plugin_zip( 'perfrb-one', '1.1' ) );

		$this->assertSame( 0, $this->pruner->discard_stale(), 'Copy 1.0, installed 1.1: kept.' );
		$this->assertDirectoryExists( $this->copy_dir( 'plugin', 'perfrb-one' ) );

		// The update failed: the installed version is still 1.0, the copy's version.
		$this->fixtures->install_plugin( 'perfrb-one', '1.0' );
		$this->assertSame( 1, $this->pruner->discard_stale() );
		$this->assertDirectoryDoesNotExist( $this->copy_dir( 'plugin', 'perfrb-one' ) );
		$this->assertArrayNotHasKey( "plugin:$basename", get_option( 'perfrollback_pending' ) );
	}

	public function test_updating_twice_leaves_one_copy() {
		$basename = $this->fixtures->install_plugin( 'perfrb-one', '1.0' );
		Updates::plugin( $basename, $this->fixtures->plugin_zip( 'perfrb-one', '1.1' ) );
		Updates::plugin( $basename, $this->fixtures->plugin_zip( 'perfrb-one', '1.2' ) );

		$this->assertCount( 1, glob( $this->store->root() . '/plugins/*', GLOB_ONLYDIR ) );
		$this->assertStringContainsString( 'Version: 1.1', (string) file_get_contents( $this->copy_dir( 'plugin', 'perfrb-one' ) . '/perfrb-one.php' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	}

	public function test_the_log_keeps_only_the_newest_200_rows() {
		$log = new UpdateLog();

		for ( $i = 1; $i <= 250; $i++ ) {
			$log->add(
				array(
					'time'   => 1000 + $i,
					'event'  => 'update',
					'type'   => 'plugin',
					'slug'   => 'a/a.php',
					'name'   => 'A',
					'from'   => '1.0',
					'to'     => '1.1',
					'auto'   => false,
					'copy'   => 'kept',
					'reason' => '',
				)
			);
		}

		$rows = $log->newest( 1000 );
		$ids  = array_column( $rows, 'id' );

		$this->assertCount( 200, $rows );
		$this->assertSame( range( 250, 51 ), $ids, 'Ids 51 to 250, newest first.' );
	}
}
