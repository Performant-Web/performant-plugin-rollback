<?php
/**
 * ConfirmBulkRestore: the list, the warning once, Confirm and the result per item (SPEC §9 v0.2, F8, flow 8).
 *
 * @package Performant\PluginRollback
 */

namespace Performant\PluginRollback\Tests;

use Performant\PluginRollback\Admin\ConfirmBulkRestore;
use Performant\PluginRollback\Admin\RollbackScreen;
use Performant\PluginRollback\Copier;
use Performant\PluginRollback\CopyStore;
use Performant\PluginRollback\UpdateLog;
use Performant\PluginRollback\UpdateWatcher;
use Performant\PluginRollback\Tests\Lab\Fixtures;
use Performant\PluginRollback\Tests\Lab\Updates;
use WP_UnitTestCase;

/**
 * Drives the screen with real updates from the lab: plugins A and B and the theme T.
 */
class ConfirmBulkRestoreTest extends WP_UnitTestCase {

	private const THEME = 'perfrb-fixture-theme';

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
	 * Plugin A, plugin B and theme T as sent by the form.
	 *
	 * @var list<string>
	 */
	private array $values = array();

	public function set_up() {
		parent::set_up();
		if ( is_multisite() ) {
			$this->markTestSkipped( 'Single site only: the plugin is not activated on multisite.' );
		}
		add_filter( 'filesystem_method', fn() => 'direct' ); // As root, WordPress would pick FTP.
		$this->fixtures = new Fixtures();
		$this->store    = new CopyStore();
		delete_option( 'perfrollback_log' );
		delete_option( 'perfrollback_pending' );
		$this->watcher = new UpdateWatcher( new Copier( $this->store ), new UpdateLog() );
		$this->watcher->hook();
		$a = $this->fixtures->install_plugin( 'perfrb-a', '1.0' );
		Updates::plugin( $a, $this->fixtures->plugin_zip( 'perfrb-a', '1.1' ) );
		$b = $this->fixtures->install_plugin( 'perfrb-b', '2.0' );
		Updates::plugin( $b, $this->fixtures->plugin_zip( 'perfrb-b', '2.1' ) );
		$this->fixtures->install_theme( self::THEME, '3.0' );
		Updates::theme( self::THEME, $this->fixtures->theme_zip( self::THEME, '3.1' ) );
		$this->values = array( "plugin|$a", "plugin|$b", 'theme|' . self::THEME );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		$_GET                      = array();
		$_POST                     = array();
		$_REQUEST                  = array();
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$this->watcher->unhook();
		foreach ( $this->values as $value ) {
			try {
				$this->store->remove( ...explode( '|', $value, 2 ) );
			} catch ( \InvalidArgumentException $e ) {
				unset( $e ); // The item was deleted by the test.
			}
		}
		delete_option( 'perfrollback_log' );
		delete_option( 'perfrollback_pending' );
		$this->fixtures->cleanup();
		parent::tear_down();
	}

	/**
	 * The version a file reads now.
	 *
	 * @param string $path Path.
	 */
	private function version( string $path ): string {
		$source = (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Test read.
		return preg_match( '/Version: (\S+)/', $source, $m ) ? $m[1] : '';
	}

	/**
	 * The three versions now: A, B, T.
	 *
	 * @return list<string>
	 */
	private function versions(): array {
		return array(
			$this->version( WP_PLUGIN_DIR . '/perfrb-a/perfrb-a.php' ),
			$this->version( WP_PLUGIN_DIR . '/perfrb-b/perfrb-b.php' ),
			$this->version( get_theme_root() . '/' . self::THEME . '/style.css' ),
		);
	}

	/**
	 * Request the confirm page.
	 *
	 * @param mixed $items The `items` query value.
	 */
	private function get_page( $items ): string {
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_GET                      = array(
			'page'   => RollbackScreen::SLUG,
			'action' => 'confirm-many',
		);
		if ( null !== $items ) {
			$_GET['items'] = $items;
		}
		ob_start();
		( new RollbackScreen() )->render();
		return (string) ob_get_clean();
	}

	/**
	 * Post a Confirm and return the screen's HTML.
	 *
	 * @param array<string, mixed> $overrides Fields to change or add.
	 */
	private function post( array $overrides = array() ): string {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = array_merge(
			array(
				'items'    => $this->values,
				'confirm'  => '1',
				'_wpnonce' => wp_create_nonce( ConfirmBulkRestore::NONCE_ACTION ),
			),
			$overrides
		);
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Test setup: core reads the nonce from $_REQUEST.
		$_REQUEST = $_POST;
		$screen   = new RollbackScreen();
		$screen->on_load();
		ob_start();
		$screen->render();
		return (string) ob_get_clean();
	}

	public function test_the_confirm_page_lists_the_items_warns_once_and_changes_nothing() {
		$html = $this->get_page( $this->values );

		$this->assertStringContainsString( 'Restore 3 items?', $html );
		$this->assertStringContainsString( '1.1 → 1.0', $html );
		$this->assertStringContainsString( '2.1 → 2.0', $html );
		$this->assertStringContainsString( '3.1 → 3.0', $html );
		$this->assertSame( 1, substr_count( $html, 'Database changes made by the newer versions are not undone. If any of these items changed its data when it updated, its older version may not work with that data.' ) );
		$this->assertSame( 1, substr_count( $html, 'type="submit"' ) );
		$this->assertStringContainsString( 'Restore 3 items</button>', $html );
		$this->assertSame( 3, substr_count( $html, 'name="items[]"' ) );
		$this->assertSame( array( '1.1', '2.1', '3.1' ), $this->versions() );
	}

	public function test_no_items_says_nothing_selected() {
		foreach ( array( null, array() ) as $items ) {
			$html = $this->get_page( $items );
			$this->assertStringContainsString( 'Nothing selected. Tick the items to restore.', $html );
			$this->assertStringNotContainsString( '<form', $html );
		}
	}

	public function test_twenty_one_items_or_a_repeat_give_the_reason_and_no_form() {
		$many = array_fill( 0, 21, $this->values[0] );
		$rep  = array( $this->values[0], $this->values[0] );
		foreach ( array( $many, $rep, array( 'nonsense' ) ) as $items ) {
			$html = $this->get_page( $items );
			$this->assertStringContainsString( 'Choose between 1 and 20 different items to restore.', $html );
			$this->assertStringNotContainsString( '<form', $html );
		}
		$html = $this->get_page( array( 'plugin|nope/nope.php' ) );
		$this->assertStringContainsString( 'nope/nope.php is not installed. Nothing was restored.', $html );
	}

	public function test_a_confirmed_post_restores_all_and_lists_each() {
		$html = $this->post();

		$this->assertSame( array( '1.0', '2.0', '3.0' ), $this->versions() );
		$this->assertStringContainsString( 'notice-success', $html );
		$this->assertStringContainsString( 'Restored perfrb-a 1.0.', $html );
		$this->assertStringContainsString( 'Restored perfrb-b 2.0.', $html );
		$this->assertStringContainsString( 'Restored ' . self::THEME . ' 3.0.', $html );
	}

	public function test_one_refused_item_is_listed_and_the_others_go_ahead() {
		$main = $this->store->path( 'plugin', explode( '|', $this->values[1], 2 )[1] ) . '/perfrb-b.php';
		file_put_contents( $main, str_replace( 'Version: 2.0', 'Version: 2.0.1', (string) file_get_contents( $main ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Test edit of a copy.

		$html = $this->post();

		$this->assertStringContainsString( 'notice-warning', $html );
		$this->assertStringContainsString( 'Restored perfrb-a 1.0.', $html );
		$this->assertStringContainsString( 'Not restored: perfrb-b: ', $html );
		$this->assertStringContainsString( 'Restored ' . self::THEME . ' 3.0.', $html );
		$this->assertSame( array( '1.0', '2.1', '3.0' ), $this->versions() );
	}

	public function test_nothing_restored_is_an_error_notice() {
		foreach ( array( 'perfrb-a', 'perfrb-b' ) as $slug ) {
			wp_delete_file( $this->store->path( 'plugin', "$slug/$slug.php" ) . "/$slug.php" );
		}
		$html = $this->post( array( 'items' => array_slice( $this->values, 0, 2 ) ) );

		$this->assertStringContainsString( 'notice-error', $html );
		$this->assertSame( 2, substr_count( $html, 'Not restored: ' ) );
	}

	public function test_a_missing_or_wrong_nonce_dies_and_changes_nothing() {
		foreach ( array( 'wrong', '' ) as $nonce ) {
			try {
				$this->post( array( '_wpnonce' => $nonce ) );
				$this->fail( 'Expected the request to die.' );
			} catch ( \WPDieException $e ) {
				unset( $e );
			}
		}
		$this->assertSame( array( '1.1', '2.1', '3.1' ), $this->versions() );
	}

	public function test_the_same_item_confirmed_in_two_tabs_is_restored_once() {
		$only = array( $this->values[0] );
		$this->post( array( 'items' => $only ) );
		$this->assertSame( array( '1.0', '2.1', '3.1' ), $this->versions() );
		$log = get_option( 'perfrollback_log' );

		$html = $this->post( array( 'items' => $only ) );

		$this->assertStringContainsString( 'Not restored: perfrb-a: There is no copy of this item to restore.', $html );
		$this->assertStringNotContainsString( 'Restored perfrb-a', $html );
		$this->assertSame( array( '1.0', '2.1', '3.1' ), $this->versions() );
		$this->assertSame( $log, get_option( 'perfrollback_log' ) );
	}

	public function test_an_item_deleted_after_the_confirm_page_refuses_everything() {
		$pair = array_slice( $this->values, 0, 2 );
		$this->assertStringContainsString( 'Restore 2 items?', $this->get_page( $pair ) );
		$path = WP_PLUGIN_DIR . '/perfrb-b';
		foreach ( (array) glob( $path . '/*' ) as $file ) {
			wp_delete_file( $file );
		}
		rmdir( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Test setup.
		wp_clean_plugins_cache();
		$log = get_option( 'perfrollback_log' );

		$html = $this->post( array( 'items' => $pair ) );

		$this->assertStringContainsString( 'perfrb-b/perfrb-b.php is not installed. Nothing was restored.', $html );
		$this->assertStringNotContainsString( 'Restored perfrb-a', $html );
		$this->assertSame( '1.1', $this->version( WP_PLUGIN_DIR . '/perfrb-a/perfrb-a.php' ) );
		$this->assertSame( $log, get_option( 'perfrollback_log' ) );
	}

	public function test_a_post_without_confirm_changes_nothing() {
		$this->post( array( 'confirm' => '0' ) );
		$this->assertSame( array( '1.1', '2.1', '3.1' ), $this->versions() );
	}

	public function test_a_user_with_plugin_rights_only_cannot_send_a_theme() {
		$user = self::factory()->user->create( array( 'role' => 'editor' ) );
		get_user_by( 'id', $user )->add_cap( 'update_plugins' );
		wp_set_current_user( $user );

		foreach ( array( 'get', 'post' ) as $how ) {
			try {
				'get' === $how ? $this->get_page( $this->values ) : $this->post();
				$this->fail( 'Expected a 403.' );
			} catch ( \WPDieException $e ) {
				unset( $e );
			}
		}
		$this->assertSame( array( '1.1', '2.1', '3.1' ), $this->versions() );
	}
}
