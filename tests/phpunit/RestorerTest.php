<?php
/**
 * Restorer: temp folder, swap, put back on failure (SPEC §9, §6.3, flow 3).
 *
 * @package Performant\PluginRollback
 */

namespace Performant\PluginRollback\Tests;

use Performant\PluginRollback\Copier;
use Performant\PluginRollback\CopyStore;
use Performant\PluginRollback\Restorer;
use Performant\PluginRollback\UpdateLog;
use Performant\PluginRollback\UpdateWatcher;
use Performant\PluginRollback\Tests\Lab\FailingFilesystem;
use Performant\PluginRollback\Tests\Lab\Fixtures;
use Performant\PluginRollback\Tests\Lab\Updates;
use WP_UnitTestCase;

/**
 * Covers Restorer with copies made by UpdateWatcher through the lab's real upgraders.
 */
class RestorerTest extends WP_UnitTestCase {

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
	 * Failing filesystem in use, if any.
	 *
	 * @var FailingFilesystem|null
	 */
	private ?FailingFilesystem $fs = null;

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
		if ( $this->fs ) {
			$this->fs->restore();
		}
		foreach ( $this->items as $item ) {
			$this->store->remove( $item[0], $item[1] );
		}
		delete_option( 'perfrollback_log' );
		delete_option( 'perfrollback_pending' );
		$this->fixtures->cleanup();
		parent::tear_down();
	}

	/**
	 * Install 1.0 of a plugin, update it to 1.1 (which makes the copy) and return its basename.
	 *
	 * @param string $slug Folder name, or a .php file name.
	 */
	private function updated_plugin( string $slug ): string {
		$basename      = $this->fixtures->install_plugin( $slug, '1.0' );
		$this->items[] = array( 'plugin', $basename );
		Updates::plugin( $basename, $this->fixtures->plugin_zip( $slug, '1.1' ) );
		return $basename;
	}

	/**
	 * Names of our temporary entries in the plugins folder.
	 *
	 * @return list<string>
	 */
	private function leftovers(): array {
		return array_map( 'basename', (array) glob( WP_PLUGIN_DIR . '/.perfrollback-*' ) );
	}

	/**
	 * Contents of a file.
	 *
	 * @param string $path File path.
	 */
	private function read( string $path ): string {
		return (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Test read.
	}

	public function test_restore_puts_the_old_folder_back() {
		$basename = $this->updated_plugin( 'perfrb-one' );
		update_option( 'active_plugins', array( $basename ) );
		$calls = array();
		add_action(
			'perfrollback_restored',
			static function ( ...$args ) use ( &$calls ) {
				$calls[] = $args;
			},
			10,
			4
		);

		$result = ( new Restorer( $this->store ) )->restore( 'plugin', $basename );

		$this->assertTrue( $result['ok'], $result['reason'] );
		$this->assertSame( '1.1', $result['from'] );
		$this->assertSame( '1.0', $result['to'] );
		$this->assertStringContainsString( 'Version: 1.0', $this->read( WP_PLUGIN_DIR . '/perfrb-one/perfrb-one.php' ) );
		$this->assertContains( $basename, (array) get_option( 'active_plugins' ) );
		$this->assertFalse( $this->store->has( 'plugin', $basename ) );
		$this->assertSame( array(), $this->leftovers() );
		$row = ( new UpdateLog() )->newest( 1 )[0];
		$this->assertSame( 'restore', $row['event'] );
		$this->assertSame( '1.1', $row['from'] );
		$this->assertSame( '1.0', $row['to'] );
		$this->assertSame( 'none', $row['copy'] );
		$this->assertSame( array( array( 'plugin', $basename, '1.1', '1.0' ) ), $calls );
	}

	/**
	 * Each of the three steps that can fail, with the call that fails it.
	 *
	 * @return array<string, array{0: string, 1: int, 2: string}>
	 */
	public function failing_steps(): array {
		return array(
			'copy'   => array( 'copy', 1, 'step-copy' ),
			'rename' => array( 'move', 1, 'step-rename-current' ),
			'move'   => array( 'move', 2, 'step-move-in' ),
		);
	}

	/**
	 * A failing step puts everything back.
	 *
	 * @dataProvider failing_steps
	 *
	 * @param string $method Filesystem method to fail.
	 * @param int    $call   Call number that fails.
	 * @param string $code   Expected code.
	 */
	public function test_a_failing_step_leaves_the_current_version( string $method, int $call, string $code ) {
		$basename = $this->updated_plugin( 'perfrb-one' );
		$this->fs = ( new FailingFilesystem() )->fail_on( $method, $call )->install();

		$result = ( new Restorer( $this->store ) )->restore( 'plugin', $basename );

		$this->assertFalse( $result['ok'] );
		$this->assertSame( $code, $result['code'], $result['reason'] );
		$this->assertStringStartsWith( 'The restore did not happen: ', $result['reason'] );
		$this->assertStringEndsWith( 'Your current version is unchanged.', $result['reason'] );
		$this->assertStringContainsString( 'Version: 1.1', $this->read( WP_PLUGIN_DIR . '/perfrb-one/perfrb-one.php' ) );
		$this->assertSame( array(), $this->leftovers() );
		$this->assertTrue( $this->store->has( 'plugin', $basename ) );
	}

	public function test_a_theme_restores() {
		$this->fixtures->install_theme( 'perfrb-fixture-theme', '1.0' );
		$this->items[] = array( 'theme', 'perfrb-fixture-theme' );
		Updates::theme( 'perfrb-fixture-theme', $this->fixtures->theme_zip( 'perfrb-fixture-theme', '1.1' ) );

		$result = ( new Restorer( $this->store ) )->restore( 'theme', 'perfrb-fixture-theme' );

		$this->assertTrue( $result['ok'], $result['reason'] );
		$this->assertStringContainsString( 'Version: 1.0', $this->read( get_theme_root() . '/perfrb-fixture-theme/style.css' ) );
		$this->assertSame( array(), (array) glob( get_theme_root() . '/.perfrollback-*' ) );
	}

	public function test_a_single_file_plugin_restores() {
		// Core's upgrader needs a folder in the zip, so the copy and the log row are made directly.
		$basename      = $this->fixtures->install_plugin( 'perfrb-single.php', '1.0' );
		$this->items[] = array( 'plugin', $basename );
		( new Copier( $this->store ) )->copy( 'plugin', $basename );
		$this->fixtures->install_plugin( 'perfrb-single.php', '1.1' );
		( new UpdateLog() )->add(
			array(
				'time'   => time(),
				'event'  => 'update',
				'type'   => 'plugin',
				'slug'   => $basename,
				'name'   => $basename,
				'from'   => '1.0',
				'to'     => '1.1',
				'auto'   => false,
				'copy'   => 'kept',
				'code'   => 'ok',
				'reason' => '',
			)
		);

		$result = ( new Restorer( $this->store ) )->restore( 'plugin', $basename );

		$this->assertTrue( $result['ok'], $result['reason'] );
		$this->assertStringContainsString( 'Version: 1.0', $this->read( WP_PLUGIN_DIR . '/perfrb-single.php' ) );
		$this->assertSame( array(), $this->leftovers() );
		wp_delete_file( WP_PLUGIN_DIR . '/perfrb-single.php' );
	}

	public function test_a_mismatched_copy_is_refused_and_nothing_changes() {
		$basename = $this->updated_plugin( 'perfrb-one' );
		$main     = $this->store->path( 'plugin', $basename ) . '/perfrb-one.php';
		file_put_contents( $main, str_replace( 'Version: 1.0', 'Version: 1.0.1', (string) file_get_contents( $main ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Test edit of a copy.
		$log_before = get_option( 'perfrollback_log' );

		$result = ( new Restorer( $this->store ) )->restore( 'plugin', $basename );

		$this->assertFalse( $result['ok'] );
		$this->assertSame( 'mismatch', $result['code'] );
		$this->assertStringContainsString( 'Version: 1.1', $this->read( WP_PLUGIN_DIR . '/perfrb-one/perfrb-one.php' ) );
		$this->assertTrue( $this->store->has( 'plugin', $basename ) );
		$this->assertSame( $log_before, get_option( 'perfrollback_log' ) );
	}

	public function test_our_own_plugin_is_refused() {
		$result = ( new Restorer( $this->store ) )->restore( 'plugin', plugin_basename( PERFROLLBACK_FILE ) );

		$this->assertFalse( $result['ok'] );
		$this->assertSame( 'self', $result['code'] );
	}

	/**
	 * DISALLOW_FILE_MODS is a constant, so this runs in its own process.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_file_mods_disallowed_refuses_and_changes_nothing() {
		$basename = $this->updated_plugin( 'perfrb-one' );
		define( 'DISALLOW_FILE_MODS', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound

		$result = ( new Restorer( $this->store ) )->restore( 'plugin', $basename );

		$this->assertFalse( $result['ok'] );
		$this->assertSame( 'file-mods-disallowed', $result['code'] );
		$this->assertStringContainsString( 'Version: 1.1', $this->read( WP_PLUGIN_DIR . '/perfrb-one/perfrb-one.php' ) );
		$this->assertTrue( $this->store->has( 'plugin', $basename ) );
	}

	public function test_restore_makes_no_http_request() {
		$basename = $this->updated_plugin( 'perfrb-one' );
		$reached  = false;
		add_filter(
			'pre_http_request',
			static function () use ( &$reached ) {
				$reached = true;
				return new \WP_Error( 'blocked', 'No outside request is allowed.' );
			}
		);

		( new Restorer( $this->store ) )->restore( 'plugin', $basename );

		$this->assertFalse( $reached, 'restore() made an HTTP request.' );
	}
}
