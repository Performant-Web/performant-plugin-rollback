<?php
/**
 * CopyVerifier: refuses a copy that is altered, incomplete, unknown or already installed (SPEC §9, flow 3).
 *
 * @package Performant\PluginRollback
 */

namespace Performant\PluginRollback\Tests;

use Performant\PluginRollback\Copier;
use Performant\PluginRollback\CopyStore;
use Performant\PluginRollback\CopyVerifier;
use Performant\PluginRollback\UpdateLog;
use Performant\PluginRollback\UpdateWatcher;
use Performant\PluginRollback\Tests\Lab\Fixtures;
use Performant\PluginRollback\Tests\Lab\Updates;
use WP_UnitTestCase;

/**
 * Covers CopyVerifier with copies made by UpdateWatcher through the lab's real upgraders.
 */
class CopyVerifierTest extends WP_UnitTestCase {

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

	public function set_up() {
		parent::set_up();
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
		delete_option( 'perfrollback_log' );
		delete_option( 'perfrollback_pending' );
		$this->fixtures->cleanup();
		parent::tear_down();
	}

	/**
	 * Install a plugin, remember it for cleanup, and return its basename.
	 *
	 * @param string $slug    Folder name.
	 * @param string $version Version.
	 */
	private function plugin( string $slug, string $version ): string {
		$basename      = $this->fixtures->install_plugin( $slug, $version );
		$this->items[] = array( 'plugin', $basename );
		return $basename;
	}

	/**
	 * Path of the copy's main file.
	 *
	 * @param string $basename Plugin basename.
	 */
	private function copy_main( string $basename ): string {
		return $this->store->path( 'plugin', $basename ) . '/' . basename( $basename );
	}

	public function test_a_copy_of_the_version_before_the_update_is_ok() {
		$basename = $this->plugin( 'perfrb-one', '1.0' );
		Updates::plugin( $basename, $this->fixtures->plugin_zip( 'perfrb-one', '1.1' ) );

		$result = ( new CopyVerifier( $this->store, new UpdateLog() ) )->verify( 'plugin', $basename );

		$this->assertSame(
			array(
				'ok'      => true,
				'code'    => 'ok',
				'reason'  => '',
				'version' => '1.0',
			),
			$result
		);
	}

	public function test_a_theme_copy_of_the_version_before_the_update_is_ok() {
		$this->fixtures->install_theme( 'perfrb-fixture-theme', '1.0' );
		$this->items[] = array( 'theme', 'perfrb-fixture-theme' );
		Updates::theme( 'perfrb-fixture-theme', $this->fixtures->theme_zip( 'perfrb-fixture-theme', '1.1' ) );

		$result = ( new CopyVerifier( $this->store, new UpdateLog() ) )->verify( 'theme', 'perfrb-fixture-theme' );

		$this->assertTrue( $result['ok'] );
		$this->assertSame( '1.0', $result['version'] );
	}

	public function test_a_single_file_plugin_copy_of_the_version_before_the_update_is_ok() {
		$basename = $this->plugin( 'perfrb-single.php', '1.0' );
		Updates::plugin( $basename, $this->fixtures->plugin_zip( 'perfrb-single.php', '1.1' ) );
		// The lab's upgrader does not leave a single-file plugin in place, so put the updated file back as the installed version.
		$this->fixtures->install_plugin( 'perfrb-single.php', '1.1' );

		$result = ( new CopyVerifier( $this->store, new UpdateLog() ) )->verify( 'plugin', $basename );

		$this->assertSame(
			array(
				'ok'      => true,
				'code'    => 'ok',
				'reason'  => '',
				'version' => '1.0',
			),
			$result
		);
	}

	public function test_a_newer_update_whose_copy_was_not_kept_is_ignored() {
		$basename = $this->plugin( 'perfrb-one', '1.0' );
		Updates::plugin( $basename, $this->fixtures->plugin_zip( 'perfrb-one', '1.1' ) );
		// A later update whose copy was not kept must not replace the version recorded for the kept copy.
		( new UpdateLog() )->add(
			array(
				'event' => 'update',
				'type'  => 'plugin',
				'slug'  => $basename,
				'from'  => '1.1',
				'to'    => '1.2',
				'copy'  => 'none',
				'time'  => time(),
			)
		);

		$result = ( new CopyVerifier( $this->store, new UpdateLog() ) )->verify( 'plugin', $basename );

		$this->assertTrue( $result['ok'] );
		$this->assertSame( '1.0', $result['version'] );
	}

	public function test_an_altered_copy_is_a_mismatch() {
		$basename = $this->plugin( 'perfrb-one', '1.0' );
		Updates::plugin( $basename, $this->fixtures->plugin_zip( 'perfrb-one', '1.1' ) );
		$main = $this->copy_main( $basename );
		file_put_contents( $main, str_replace( 'Version: 1.0', 'Version: 1.0.1', (string) file_get_contents( $main ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Test edit of a copy.

		$result = ( new CopyVerifier( $this->store, new UpdateLog() ) )->verify( 'plugin', $basename );

		$this->assertFalse( $result['ok'] );
		$this->assertSame( 'mismatch', $result['code'] );
		$this->assertSame( '1.0.1', $result['version'] );
	}

	public function test_a_copy_without_its_main_file_is_incomplete() {
		$basename = $this->plugin( 'perfrb-one', '1.0' );
		Updates::plugin( $basename, $this->fixtures->plugin_zip( 'perfrb-one', '1.1' ) );
		wp_delete_file( $this->copy_main( $basename ) );

		$result = ( new CopyVerifier( $this->store, new UpdateLog() ) )->verify( 'plugin', $basename );

		$this->assertFalse( $result['ok'] );
		$this->assertSame( 'main-file-missing', $result['code'] );
	}

	public function test_a_copy_of_the_installed_version_is_same_version() {
		$basename = $this->plugin( 'perfrb-one', '1.0' );
		Updates::plugin( $basename, $this->fixtures->plugin_zip( 'perfrb-one', '1.1' ) );
		$this->fixtures->install_plugin( 'perfrb-one', '1.0' );

		$result = ( new CopyVerifier( $this->store, new UpdateLog() ) )->verify( 'plugin', $basename );

		$this->assertFalse( $result['ok'] );
		$this->assertSame( 'same-version', $result['code'] );
		$this->assertSame( 'Nothing to restore: this version is already installed.', $result['reason'] );
	}

	public function test_an_item_without_a_copy_is_no_copy() {
		$basename = $this->plugin( 'perfrb-two', '1.0' );

		$result = ( new CopyVerifier( $this->store, new UpdateLog() ) )->verify( 'plugin', $basename );

		$this->assertFalse( $result['ok'] );
		$this->assertSame( 'no-copy', $result['code'] );
	}

	public function test_an_item_that_is_not_installed_is_no_copy() {
		$result = ( new CopyVerifier( $this->store, new UpdateLog() ) )->verify( 'plugin', 'perfrb-never/perfrb-never.php' );

		$this->assertSame( 'no-copy', $result['code'] );
	}

	public function test_an_emptied_log_makes_the_copy_a_mismatch() {
		$basename = $this->plugin( 'perfrb-one', '1.0' );
		Updates::plugin( $basename, $this->fixtures->plugin_zip( 'perfrb-one', '1.1' ) );
		delete_option( 'perfrollback_log' );

		$result = ( new CopyVerifier( $this->store, new UpdateLog() ) )->verify( 'plugin', $basename );

		$this->assertFalse( $result['ok'] );
		$this->assertSame( 'mismatch', $result['code'] );
	}

	/**
	 * Every path under the copy folder, with its size and checksum for files, so any write or delete shows.
	 *
	 * @return array<string, string|array{0: int, 1: string|false}>
	 */
	private function copy_folder_snapshot(): array {
		$root     = $this->store->root();
		$snapshot = array();
		$entries  = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $entries as $entry ) {
			$relative              = substr( $entry->getPathname(), strlen( $root ) );
			$snapshot[ $relative ] = $entry->isDir() ? 'dir' : array( $entry->getSize(), md5_file( $entry->getPathname() ) );
		}
		ksort( $snapshot );
		return $snapshot;
	}

	public function test_verifying_reads_only() {
		$basename = $this->plugin( 'perfrb-one', '1.0' );
		Updates::plugin( $basename, $this->fixtures->plugin_zip( 'perfrb-one', '1.1' ) );
		$log_before     = get_option( 'perfrollback_log' );
		$pending_before = get_option( 'perfrollback_pending' );
		$copy_before    = $this->copy_folder_snapshot();
		$this->assertNotEmpty( $copy_before );

		$result = ( new CopyVerifier( $this->store, new UpdateLog() ) )->verify( 'plugin', $basename );

		$this->assertTrue( $result['ok'] );
		$this->assertSame( $log_before, get_option( 'perfrollback_log' ) );
		$this->assertSame( $pending_before, get_option( 'perfrollback_pending' ) );
		$this->assertSame( $copy_before, $this->copy_folder_snapshot() );
	}
}
