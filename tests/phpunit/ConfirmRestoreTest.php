<?php
/**
 * ConfirmRestore: the warning, Confirm, and the result (SPEC §9, F4, §6.2, flow 3).
 *
 * @package Performant\PluginRollback
 */

namespace Performant\PluginRollback\Tests;

use Performant\PluginRollback\Admin\ConfirmRestore;
use Performant\PluginRollback\Admin\RollbackScreen;
use Performant\PluginRollback\Copier;
use Performant\PluginRollback\CopyStore;
use Performant\PluginRollback\UpdateLog;
use Performant\PluginRollback\UpdateWatcher;
use Performant\PluginRollback\Tests\Lab\FailingFilesystem;
use Performant\PluginRollback\Tests\Lab\Fixtures;
use Performant\PluginRollback\Tests\Lab\Updates;
use WP_UnitTestCase;

/**
 * Drives the screen with real updates from the lab.
 */
class ConfirmRestoreTest extends WP_UnitTestCase {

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
	 * Failing filesystem in use, if any.
	 *
	 * @var FailingFilesystem|null
	 */
	private ?FailingFilesystem $fs = null;

	/**
	 * Installed plugin A (1.1, with a copy of 1.0).
	 *
	 * @var string
	 */
	private string $basename;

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
		$this->basename = $this->fixtures->install_plugin( 'perfrb-one', '1.0' );
		Updates::plugin( $this->basename, $this->fixtures->plugin_zip( 'perfrb-one', '1.1' ) );
		update_option( 'active_plugins', array( $this->basename ) ); // The upgrader deactivates it; core's screens reactivate.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		$_GET                      = array();
		$_POST                     = array();
		$_REQUEST                  = array();
		$_SERVER['REQUEST_METHOD'] = 'GET';
		if ( isset( $this->watcher ) ) {
			$this->watcher->unhook();
		}
		if ( $this->fs ) {
			$this->fs->restore();
		}
		if ( isset( $this->basename ) ) {
			$this->store->remove( 'plugin', $this->basename );
		}
		delete_option( 'perfrollback_log' );
		delete_option( 'perfrollback_pending' );
		$this->fixtures->cleanup();
		parent::tear_down();
	}

	/**
	 * The version A's file reads now.
	 */
	private function version(): string {
		$source = (string) file_get_contents( WP_PLUGIN_DIR . '/perfrb-one/perfrb-one.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Test read.
		return preg_match( '/Version: (\S+)/', $source, $m ) ? $m[1] : '';
	}

	/**
	 * Request the confirm page and return its HTML.
	 *
	 * @param string $slug Slug to ask for.
	 * @param string $type Type to ask for.
	 */
	private function get_page( string $slug, string $type = 'plugin' ): string {
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_GET                      = array(
			'page'   => RollbackScreen::SLUG,
			'action' => 'confirm',
			'type'   => $type,
			'slug'   => $slug,
		);
		ob_start();
		( new RollbackScreen() )->render();
		return (string) ob_get_clean();
	}

	/**
	 * Post a Confirm and return the screen's HTML.
	 *
	 * @param array<string, string> $overrides Fields to change or add.
	 * @param string|null           $slug      Slug; A when null.
	 */
	private function post( array $overrides = array(), ?string $slug = null ): string {
		$slug                      = $slug ?? $this->basename;
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = array_merge(
			array(
				'type'     => 'plugin',
				'slug'     => $slug,
				'confirm'  => '1',
				'_wpnonce' => wp_create_nonce( ConfirmRestore::nonce_action( 'plugin', $slug ) ),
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

	public function test_the_confirm_page_warns_and_changes_nothing() {
		$html = $this->get_page( $this->basename );

		$this->assertStringContainsString( 'Database changes made by the newer version are not undone.', $html );
		$this->assertStringContainsString( 'notice-warning', $html );
		$this->assertStringContainsString( '<form method="post"', $html );
		$this->assertStringContainsString( 'Restore 1.0', $html );
		$this->assertStringContainsString( 'Cancel', $html );
		$this->assertSame( '1.1', $this->version() );
	}

	public function test_a_confirmed_post_restores_and_keeps_the_plugin_active() {
		$html = $this->post();

		$this->assertSame( '1.0', $this->version() );
		$this->assertContains( $this->basename, (array) get_option( 'active_plugins' ) );
		$this->assertStringContainsString( 'notice-success', $html );
		$this->assertStringContainsString( 'The copy has been removed.', $html );
	}

	public function test_a_wrong_nonce_changes_nothing() {
		try {
			$this->post( array( '_wpnonce' => 'wrong' ) );
		} catch ( \WPDieException $e ) {
			unset( $e );
		}
		$this->assertSame( '1.1', $this->version() );
	}

	public function test_a_missing_nonce_changes_nothing() {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Deliberately sent without one.
		$_POST = array(
			'type'    => 'plugin',
			'slug'    => $this->basename,
			'confirm' => '1',
		);
		try {
			( new RollbackScreen() )->on_load();
		} catch ( \WPDieException $e ) {
			unset( $e );
		}
		$this->assertSame( '1.1', $this->version() );
	}

	public function test_a_post_without_confirm_changes_nothing() {
		$this->post( array( 'confirm' => '0' ) );
		$this->assertSame( '1.1', $this->version() );
	}

	public function test_an_editor_cannot_restore() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->expectException( \WPDieException::class );
		try {
			$this->post();
		} finally {
			$this->assertSame( '1.1', $this->version() );
		}
	}

	public function test_an_unknown_or_traversing_slug_is_not_installed() {
		foreach ( array( 'nope/nope.php', '../perfrb-one/perfrb-one.php' ) as $slug ) {
			$this->assertStringContainsString( 'This item is not installed.', $this->get_page( $slug ) );
			$this->assertStringContainsString( 'This item is not installed.', $this->post( array(), $slug ) );
		}
		$this->assertSame( '1.1', $this->version() );
	}

	public function test_an_editor_is_refused_for_a_missing_item_before_the_not_installed_answer() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$_SERVER['REQUEST_METHOD'] = 'POST';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Deliberately sent without one.
		$_POST = array(
			'type'    => 'plugin',
			'slug'    => 'nope/nope.php',
			'confirm' => '1',
		);

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Test setup: core reads the nonce from $_REQUEST.
		$_REQUEST = $_POST;
		$this->expectException( \WPDieException::class );
		( new RollbackScreen() )->on_load();
	}

	public function test_an_editor_with_a_valid_nonce_is_refused_for_a_missing_item() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->expectException( \WPDieException::class );
		$this->post( array(), 'nope/nope.php' );
	}

	public function test_an_unknown_type_is_refused_before_the_not_installed_answer() {
		$this->expectException( \WPDieException::class );
		$this->post(
			array(
				'type'     => 'bogus',
				'_wpnonce' => wp_create_nonce( ConfirmRestore::nonce_action( 'bogus', $this->basename ) ),
			)
		);
	}

	public function test_a_failing_move_shows_the_reason_and_keeps_1_1() {
		$this->fs = ( new FailingFilesystem() )->fail_on( 'move', 1 )->install();
		$html     = $this->post();

		$this->assertStringContainsString( 'notice-error', $html );
		$this->assertStringContainsString( 'The restore did not happen: ', $html );
		$this->assertSame( '1.1', $this->version() );
	}
}
