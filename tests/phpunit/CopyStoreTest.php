<?php
/**
 * CopyStore: the folder, guard files, one copy per item, safe paths (SPEC §9, §13).
 *
 * @package Performant\PluginRollback
 */

namespace Performant\PluginRollback\Tests;

use InvalidArgumentException;
use Performant\PluginRollback\CopyStore;
use Performant\PluginRollback\Tests\Lab\FailingFilesystem;
use Performant\PluginRollback\Tests\Lab\Fixtures;
use WP_UnitTestCase;

/**
 * Covers CopyStore.
 */
class CopyStoreTest extends WP_UnitTestCase {

	/**
	 * Fixtures.
	 *
	 * @var Fixtures
	 */
	private Fixtures $fixtures;

	/**
	 * Direct filesystem standing in as the global one.
	 *
	 * @var FailingFilesystem
	 */
	private FailingFilesystem $direct;

	/**
	 * Store under test.
	 *
	 * @var CopyStore
	 */
	private CopyStore $store;

	public function set_up() {
		parent::set_up();
		$this->fixtures = new Fixtures();
		// FilesystemCheck makes the real filesystem the direct method; as root, WordPress would pick FTP here.
		$this->direct = ( new FailingFilesystem() )->install();
		$this->store  = new CopyStore();
		$this->wipe( $this->store->root() );
	}

	public function tear_down() {
		$this->wipe( $this->store->root() );
		$this->fixtures->cleanup();
		$this->direct->restore();
		parent::tear_down();
	}

	/**
	 * Delete a folder tree.
	 *
	 * @param string $dir Folder.
	 */
	private function wipe( string $dir ): void {
		if ( is_dir( $dir ) ) {
			$this->direct->delete( $dir, true );
		}
	}

	/**
	 * Files under a folder, relative.
	 *
	 * @param string $dir Folder.
	 * @return string[]
	 */
	private function files( string $dir ): array {
		$out = array();
		$it  = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $file ) {
			$out[] = substr( wp_normalize_path( $file->getPathname() ), strlen( $dir ) + 1 );
		}
		sort( $out );
		return $out;
	}

	public function test_root_name_ends_in_a_random_key_kept_in_an_option() {
		$key = get_option( 'perfrollback_store_key' );
		$this->assertMatchesRegularExpression( '/^[A-Za-z0-9]{16}$/', (string) $key );
		$this->assertSame( 'perfrollback-copies-' . $key, basename( $this->store->root() ) );
		global $wpdb;
		// WordPress stores "off" (6.6+) or "no" (older) for an option that is not autoloaded.
		$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", 'perfrollback_store_key' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertContains( $autoload, array( 'no', 'off' ), true );
	}

	public function test_two_installs_get_different_root_names() {
		delete_option( 'perfrollback_store_key' );
		$first = ( new CopyStore() )->root();
		delete_option( 'perfrollback_store_key' );
		$second = ( new CopyStore() )->root();
		$this->assertNotSame( $first, $second );
	}

	public function test_reactivation_keeps_the_same_root_name() {
		// Activation runs ensure() (SPEC §14); a second activation must not change the name.
		$before = $this->store->root();
		$this->assertTrue( $this->store->ensure() );
		$this->assertSame( $before, ( new CopyStore() )->root() );
	}

	public function test_ensure_creates_guards_and_is_idempotent() {
		$this->assertTrue( $this->store->ensure() );
		$root = $this->store->root();
		$this->assertFileExists( "$root/index.php" );
		$this->assertFileExists( "$root/plugins/index.php" );
		$this->assertFileExists( "$root/themes/index.php" );
		$this->assertStringContainsString( 'Require all denied', (string) file_get_contents( "$root/.htaccess" ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertStringContainsString( 'Deny from all', (string) file_get_contents( "$root/.htaccess" ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$before = $this->files( $root );
		$mtime  = filemtime( "$root/.htaccess" );
		$this->assertTrue( $this->store->ensure() );
		$this->assertSame( $before, $this->files( $root ) );
		$this->assertSame( $mtime, filemtime( "$root/.htaccess" ) );
	}

	public function test_ensure_rewrites_a_missing_guard() {
		$this->store->ensure();
		wp_delete_file( $this->store->root() . '/.htaccess' );
		$this->assertTrue( $this->store->ensure() );
		$this->assertFileExists( $this->store->root() . '/.htaccess' );
	}

	public function test_path_refuses_unsafe_or_unknown_items() {
		$this->fixtures->install_plugin( 'perfrb-one', '1.0.0' );
		$bad = array(
			array( 'plugin', '../x' ),
			array( 'plugin', '../perfrb-one/perfrb-one.php' ),
			array( 'plugin', 'perfrb-nope/perfrb-nope.php' ),
			array( 'plugin', plugin_basename( PERFROLLBACK_FILE ) ),
			array( 'theme', 'perfrb-no-such-theme' ),
			array( 'theme', '../x' ),
			array( 'other', 'x' ),
		);
		foreach ( $bad as $case ) {
			try {
				$this->store->path( $case[0], $case[1] );
				$this->fail( "Accepted {$case[1]}" );
			} catch ( InvalidArgumentException $e ) {
				$this->assertInstanceOf( InvalidArgumentException::class, $e );
			}
		}
	}

	public function test_path_accepts_installed_items_and_keeps_case() {
		$basename = $this->fixtures->install_plugin( 'PerfRB-Upper', '1.0.0' );
		$this->assertSame( $this->store->root() . '/plugins/PerfRB-Upper', $this->store->path( 'plugin', $basename ) );
		$single = $this->fixtures->install_plugin( 'perfrb-single.php', '1.0.0' );
		$this->assertSame( $this->store->root() . '/plugins/perfrb-single', $this->store->path( 'plugin', $single ) );
		$this->fixtures->install_theme( 'perfrb-fixture-theme', '1.0.0' );
		$this->assertSame( $this->store->root() . '/themes/perfrb-fixture-theme', $this->store->path( 'theme', 'perfrb-fixture-theme' ) );
	}

	/**
	 * Build a staged copy holding one file.
	 *
	 * @param string $contents File contents.
	 */
	private function staged( string $contents ): string {
		$dir = $this->store->staging();
		file_put_contents( "$dir/a.txt", $contents ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		return $dir;
	}

	public function test_replace_keeps_one_copy_per_item() {
		$this->store->ensure();
		$basename = $this->fixtures->install_plugin( 'perfrb-one', '1.0.0' );
		$this->assertFalse( $this->store->has( 'plugin', $basename ) );
		$this->assertTrue( $this->store->replace( 'plugin', $basename, $this->staged( 'one' ) ) );
		$this->assertTrue( $this->store->replace( 'plugin', $basename, $this->staged( 'two' ) ) );
		$this->assertTrue( $this->store->has( 'plugin', $basename ) );
		$path = $this->store->path( 'plugin', $basename );
		$this->assertSame( array( 'a.txt' ), $this->files( $path ) );
		$this->assertSame( 'two', file_get_contents( "$path/a.txt" ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertSame( array( 'perfrb-one' ), array_values( array_diff( scandir( $this->store->root() . '/plugins' ), array( '.', '..', 'index.php' ) ) ) );
		$this->assertSame( array(), array_diff( scandir( $this->store->root() . '/.staging' ), array( '.', '..' ) ) );
	}

	public function test_a_failed_move_keeps_the_older_copy() {
		$this->store->ensure();
		$basename = $this->fixtures->install_plugin( 'perfrb-one', '1.0.0' );
		$this->store->replace( 'plugin', $basename, $this->staged( 'old' ) );
		foreach ( array( 1, 2 ) as $call ) {
			$lab = ( new FailingFilesystem() )->fail_on( 'move', $call )->install();
			try {
				$this->assertFalse( $this->store->replace( 'plugin', $basename, $this->staged( 'new' ) ) );
			} finally {
				$lab->restore();
			}
			$this->assertSame( 'old', file_get_contents( $this->store->path( 'plugin', $basename ) . '/a.txt' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		}
	}

	public function test_remove_and_nothing_outside_the_root() {
		$before   = glob( WP_CONTENT_DIR . '/*' );
		$basename = $this->fixtures->install_plugin( 'perfrb-one', '1.0.0' );
		$this->fixtures->install_theme( 'perfrb-fixture-theme', '1.0.0' );
		$this->store->ensure();
		$this->store->replace( 'plugin', $basename, $this->staged( 'x' ) );
		$this->store->replace( 'theme', 'perfrb-fixture-theme', $this->staged( 'y' ) );
		$this->assertTrue( $this->store->remove( 'plugin', $basename ) );
		$this->assertFalse( $this->store->has( 'plugin', $basename ) );
		$this->assertTrue( $this->store->remove( 'plugin', $basename ) );
		$after = array_diff( glob( WP_CONTENT_DIR . '/*' ), $before );
		$this->assertSame( array( $this->store->root() ), array_values( $after ) );
		$this->assertFileExists( WP_PLUGIN_DIR . '/perfrb-one/perfrb-one.php' );
	}

	public function test_staged_folder_outside_the_root_is_refused() {
		$this->store->ensure();
		$basename = $this->fixtures->install_plugin( 'perfrb-one', '1.0.0' );
		$this->expectException( InvalidArgumentException::class );
		$this->store->replace( 'plugin', $basename, WP_PLUGIN_DIR . '/perfrb-one' );
	}

	public function test_remove_deleted_refuses_unsafe_names_and_stays_inside() {
		$this->store->ensure();
		$outside = dirname( $this->store->root() ) . '/perfrb-outside-' . wp_generate_password( 6, false );
		wp_mkdir_p( $outside );
		foreach ( array( '..', '../x', 'a/../..', '/', '', 'bad name/x.php' ) as $slug ) {
			$this->assertFalse( $this->store->remove_deleted( 'plugin', $slug ), $slug );
		}
		foreach ( array( '..', '../x', '/', '', '.' ) as $slug ) {
			$this->assertFalse( $this->store->remove_deleted( 'theme', $slug ), $slug );
		}
		$this->assertFalse( $this->store->remove_deleted( 'other', 'x' ) );
		$this->assertDirectoryExists( $outside );
		$this->assertDirectoryExists( $this->store->root() . '/plugins' );
		$this->direct->delete( $outside, true );
	}

	public function test_remove_deleted_removes_a_copy_of_an_item_that_is_gone() {
		$this->store->ensure();
		wp_mkdir_p( $this->store->root() . '/plugins/perfrb-gone' );
		wp_mkdir_p( $this->store->root() . '/themes/perfrb-gone-theme' );
		$this->assertTrue( $this->store->remove_deleted( 'plugin', 'perfrb-gone/perfrb-gone.php' ) );
		$this->assertTrue( $this->store->remove_deleted( 'theme', 'perfrb-gone-theme' ) );
		$this->assertTrue( $this->store->remove_deleted( 'theme', 'perfrb-gone-theme' ), 'No copy left counts as success.' );
		$this->assertDirectoryDoesNotExist( $this->store->root() . '/plugins/perfrb-gone' );
		$this->assertDirectoryDoesNotExist( $this->store->root() . '/themes/perfrb-gone-theme' );
	}
}
