<?php
/**
 * Cli: list and restore with exit codes (SPEC §9, F6, flow 5).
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
 * Drives the command logic with real updates from the lab.
 */
class CliTest extends WP_UnitTestCase {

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
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
		$direct = new \WP_Filesystem_Direct( null );
		foreach ( array( get_theme_root() . '/perfrb-one', get_theme_root() . '/perfrb-fixture-theme', WP_PLUGIN_DIR . '/perfrb-one' ) as $path ) {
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

	public function test_list_shows_both_items_newest_update_first() {
		$this->update();
		$result = ( new Cli() )->run_list();
		$this->assertSame( 0, $result['exit'] );
		$this->assertCount( 2, $result['items'] );
		$this->assertSame( 'theme', $result['items'][0]['type'] );
		$this->assertSame( $this->basename, $result['items'][1]['slug'] );
		foreach ( $result['items'] as $item ) {
			$this->assertSame( '1.0', $item['copy_version'] );
			$this->assertSame( '1.1', $item['installed_version'] );
			$this->assertSame( 'ok', $item['status'] );
		}
	}

	public function test_list_with_no_copies() {
		$result = ( new Cli() )->run_list();
		$this->assertSame( 0, $result['exit'] );
		$this->assertSame( array( 'No copies kept yet.' ), $result['lines'] );
	}

	public function test_list_records_a_hand_changed_item_once() {
		$this->update( false );
		$this->fixtures->install_plugin( 'perfrb-one', '1.3' ); // Replaced by hand after the update to 1.1.
		( new Cli() )->run_list();
		$count = count( ( new UpdateLog() )->newest() );
		$this->assertSame( 'outside', ( new UpdateLog() )->latest_for( 'plugin', $this->basename )['event'] );
		( new Cli() )->run_list();
		$this->assertCount( $count, ( new UpdateLog() )->newest() );
	}

	public function test_restore_without_yes_warns_and_changes_nothing() {
		$this->update( false );
		$result = ( new Cli() )->run_restore( 'perfrb-one' );
		$this->assertSame( 1, $result['exit'] );
		$this->assertStringContainsString( 'Database changes made by the newer version are not undone.', $result['lines'][0] );
		$this->assertStringContainsString( '--yes', $result['lines'][0] );
		$this->assertSame( '1.1', $this->version() );
	}

	public function test_restore_with_yes_then_again() {
		$this->update( false );
		$result = ( new Cli() )->run_restore( 'perfrb-one', array( 'yes' => true ) );
		$this->assertSame( 0, $result['exit'] );
		$this->assertSame( '1.0', $this->version() );

		$again = ( new Cli() )->run_restore( 'perfrb-one', array( 'yes' => true ) );
		$this->assertSame( 1, $again['exit'] );
		$this->assertNotEmpty( $again['lines'][0] );
		$verdict = ( new \Performant\PluginRollback\CopyVerifier() )->verify( 'plugin', $this->basename );
		$this->assertSame( 'no-copy', $verdict['code'] );
		$this->assertSame( '1.0', $this->version() );
	}

	public function test_unknown_and_dotdot_slugs_change_nothing() {
		$this->update( false );
		foreach ( array( 'nope', '../perfrb-one', 'perfrb-one/../perfrb-one/perfrb-one.php' ) as $slug ) {
			$result = ( new Cli() )->run_restore( $slug, array( 'yes' => true ) );
			$this->assertSame( 1, $result['exit'], $slug );
			$this->assertStringContainsString( 'No installed plugin or theme is called', $result['lines'][0] );
		}
		$this->assertSame( '1.1', $this->version() );
	}

	public function test_same_name_plugin_and_theme_needs_type() {
		$this->update( false );
		$this->fixtures->install_theme( 'perfrb-one', '1.0' );
		Updates::theme( 'perfrb-one', $this->fixtures->theme_zip( 'perfrb-one', '1.1' ) );

		$result = ( new Cli() )->run_restore( 'perfrb-one', array( 'yes' => true ) );
		$this->assertSame( 1, $result['exit'] );
		$this->assertStringContainsString( '--type=plugin or --type=theme', $result['lines'][0] );
		$this->assertSame( '1.1', $this->version() );

		$result = ( new Cli() )->run_restore(
			'perfrb-one',
			array(
				'yes'  => true,
				'type' => 'theme',
			)
		);
		$this->assertSame( 0, $result['exit'] );
		$this->assertSame( '1.0', (string) wp_get_theme( 'perfrb-one' )->get( 'Version' ) );
		$this->assertSame( '1.1', $this->version() );
		$this->assertSame( 0, $this->requests, 'An HTTP request was made.' );
	}

	public function test_restore_makes_no_http_request() {
		$this->update();
		( new Cli() )->run_list();
		( new Cli() )->run_restore( 'perfrb-one', array( 'yes' => true ) );
		$this->assertSame( 0, $this->requests );
	}
}
