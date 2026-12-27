<?php
/**
 * Cli: restore of several items with exit codes (SPEC §9 v0.2, flow 8).
 *
 * @package Performant\PluginRollback
 */

namespace Performant\PluginRollback\Tests;

use Performant\PluginRollback\Cli;
use Performant\PluginRollback\Copier;
use Performant\PluginRollback\CopyStore;
use Performant\PluginRollback\UpdateLog;
use Performant\PluginRollback\UpdateWatcher;
use Performant\PluginRollback\Tests\Lab\Fixtures;
use Performant\PluginRollback\Tests\Lab\Updates;
use WP_UnitTestCase;

/**
 * Drives run_restore_many() with real updates from the lab.
 */
class CliBulkTest extends WP_UnitTestCase {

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
	 * Watcher.
	 *
	 * @var UpdateWatcher
	 */
	private UpdateWatcher $watcher;

	/**
	 * Plugin A's basename.
	 *
	 * @var string
	 */
	private string $basename;

	/**
	 * HTTP requests that reached pre_http_request.
	 *
	 * @var int
	 */
	private int $requests = 0;

	public function set_up() {
		parent::set_up();
		if ( is_multisite() ) {
			$this->markTestSkipped( 'Single site only: the plugin is not activated on multisite.' );
		}
		add_filter( 'filesystem_method', fn() => 'direct' ); // As root, WordPress would pick FTP.
		add_filter(
			'pre_http_request',
			function () {
				++$this->requests;
				return new \WP_Error( 'blocked', 'No outside request is allowed.' );
			}
		);
		$this->fixtures = new Fixtures();
		$this->store    = new CopyStore();
		delete_option( 'perfrollback_log' );
		delete_option( 'perfrollback_pending' );
		$this->watcher = new UpdateWatcher( new Copier( $this->store ), new UpdateLog() );
		$this->watcher->hook();
	}

	public function tear_down() {
		if ( isset( $this->watcher ) ) {
			$this->watcher->unhook();
		}
		foreach ( array( 'perfrb-fixture-theme', 'perfrb-one' ) as $stylesheet ) {
			$this->store->remove_deleted( 'theme', $stylesheet );
		}
		if ( isset( $this->basename ) ) {
			$this->store->remove( 'plugin', $this->basename );
		}
		if ( '' !== $this->basename_b ) {
			$this->store->remove( 'plugin', $this->basename_b );
		}
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
		$direct = new \WP_Filesystem_Direct( null );
		foreach ( array( get_theme_root() . '/perfrb-one', get_theme_root() . '/perfrb-fixture-theme', WP_PLUGIN_DIR . '/perfrb-one', WP_PLUGIN_DIR . '/perfrb-two' ) as $path ) {
			$direct->delete( $path, true ); // Installed fixtures are not removed by Fixtures::cleanup().
		}
		wp_clean_themes_cache();
		delete_option( 'perfrollback_log' );
		delete_option( 'perfrollback_pending' );
		$this->fixtures->cleanup();
		parent::tear_down();
	}

	/**
	 * Update plugin A, then theme T if asked.
	 *
	 * @param bool $with_theme Also update theme T.
	 */
	private function update( bool $with_theme = true ): void {
		$this->basename = $this->fixtures->install_plugin( 'perfrb-one', '1.0' );
		Updates::plugin( $this->basename, $this->fixtures->plugin_zip( 'perfrb-one', '1.1' ) );
		if ( $with_theme ) {
			$this->fixtures->install_theme( 'perfrb-fixture-theme', '1.0' );
			Updates::theme( 'perfrb-fixture-theme', $this->fixtures->theme_zip( 'perfrb-fixture-theme', '1.1' ) );
		}
	}

	/**
	 * The version A's file reads now.
	 */
	private function version(): string {
		$source = (string) file_get_contents( WP_PLUGIN_DIR . '/perfrb-one/perfrb-one.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Test read.
		return preg_match( '/Version: (\S+)/', $source, $m ) ? $m[1] : '';
	}

	/**
	 * Basename of the second plugin.
	 *
	 * @var string
	 */
	private string $basename_b = '';

	/**
	 * Update plugin B as well as A.
	 */
	private function update_both(): void {
		$this->update( false );
		$this->basename_b = $this->fixtures->install_plugin( 'perfrb-two', '2.0' );
		Updates::plugin( $this->basename_b, $this->fixtures->plugin_zip( 'perfrb-two', '2.1' ) );
	}

	/**
	 * The version a plugin's file reads now.
	 *
	 * @param string $folder Plugin folder.
	 */
	private function version_of( string $folder ): string {
		$source = (string) file_get_contents( WP_PLUGIN_DIR . '/' . $folder . '/' . $folder . '.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Test read.
		return preg_match( '/Version: (\S+)/', $source, $m ) ? $m[1] : '';
	}

	public function test_two_items_with_yes_restore_both() {
		$this->update_both();
		$result = ( new Cli() )->run_restore_many( array( 'perfrb-one', 'perfrb-two' ), array( 'yes' => true ) );
		$this->assertSame( 0, $result['exit'] );
		$this->assertCount( 2, $result['lines'] );
		$this->assertStringStartsWith( 'Restored ', $result['lines'][0] );
		$this->assertStringStartsWith( 'Restored ', $result['lines'][1] );
		$this->assertSame( '1.0', $this->version_of( 'perfrb-one' ) );
		$this->assertSame( '2.0', $this->version_of( 'perfrb-two' ) );
	}

	public function test_a_refused_item_does_not_stop_the_others() {
		$this->update_both();
		// Make B's copy not match what was logged: remove its main file.
		$this->store->remove( 'plugin', $this->basename_b );
		$result = ( new Cli() )->run_restore_many( array( 'perfrb-one', 'perfrb-two' ), array( 'yes' => true ) );
		$this->assertSame( 1, $result['exit'] );
		$this->assertStringStartsWith( 'Restored ', $result['lines'][0] );
		$this->assertStringStartsWith( 'Not restored: ', $result['lines'][1] );
		$this->assertSame( '1 of 2 items were not restored.', $result['error'] );
		$this->assertSame( '1.0', $this->version_of( 'perfrb-one' ) );
		$this->assertSame( '2.1', $this->version_of( 'perfrb-two' ) );
	}

	public function test_without_yes_warns_once_and_changes_nothing() {
		$this->update_both();
		$result = ( new Cli() )->run_restore_many( array( 'perfrb-one', 'perfrb-two' ) );
		$this->assertSame( 1, $result['exit'] );
		$this->assertCount( 1, $result['lines'] );
		$this->assertStringContainsString( 'Database changes made by the newer versions are not undone. Run again with --yes to restore', $result['lines'][0] );
		$this->assertSame( 1, substr_count( $result['lines'][0], 'not undone' ) );
		$this->assertSame( '1.1', $this->version_of( 'perfrb-one' ) );
		$this->assertSame( '2.1', $this->version_of( 'perfrb-two' ) );
	}

	public function test_bad_lists_refuse_before_any_change() {
		$this->update_both();
		$many = array();
		for ( $i = 1; $i <= 21; $i++ ) {
			$many[] = 'perfrb-many-' . $i;
			$this->fixtures->install_plugin( 'perfrb-many-' . $i, '1.0' );
		}
		$limit = 'Choose between 1 and 20 different items to restore.';
		$lists = array(
			'unknown'  => array( array( 'perfrb-one', 'nope' ), 'No installed plugin or theme is called nope.' ),
			'repeated' => array( array( 'perfrb-one', 'perfrb-two', 'perfrb-one' ), $limit ),
			'21 names' => array( $many, $limit ),
		);
		foreach ( $lists as $label => $case ) {
			$result = ( new Cli() )->run_restore_many( $case[0], array( 'yes' => true ) );
			$this->assertSame( 1, $result['exit'], $label );
			$this->assertArrayNotHasKey( 'error', $result, $label );
			$this->assertCount( 1, $result['lines'], $label );
			$this->assertSame( $case[1], $result['lines'][0], $label );
			$this->assertSame( '1.1', $this->version_of( 'perfrb-one' ), $label );
			$this->assertSame( '2.1', $this->version_of( 'perfrb-two' ), $label );
		}
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
		$direct = new \WP_Filesystem_Direct( null );
		foreach ( $many as $folder ) {
			$direct->delete( WP_PLUGIN_DIR . '/' . $folder, true );
		}
	}
}
