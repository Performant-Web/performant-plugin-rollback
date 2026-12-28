<?php
/**
 * Escaping: an item's name and a log reason with markup print as text on the log and confirm pages (QUALITY §9 item 4).
 *
 * @package Performant\PluginRollback
 */

namespace Performant\PluginRollback\Tests;

use Performant\PluginRollback\Admin\ConfirmBulkRestore;
use Performant\PluginRollback\Admin\ConfirmRestore;
use Performant\PluginRollback\Admin\RollbackScreen;
use Performant\PluginRollback\Copier;
use Performant\PluginRollback\CopyStore;
use Performant\PluginRollback\UpdateLog;
use Performant\PluginRollback\UpdateWatcher;
use Performant\PluginRollback\Tests\Lab\Fixtures;
use Performant\PluginRollback\Tests\Lab\Updates;
use WP_UnitTestCase;

/**
 * Hostile names and reasons, as a plugin author could write them in a Name header, render as text.
 */
class EscapingTest extends WP_UnitTestCase {

	/**
	 * A name a plugin author could write.
	 */
	private const HOSTILE = '<img src=x onerror=alert(1)>Evil';

	/**
	 * The same name, escaped for HTML.
	 */
	private const ESCAPED = '&lt;img src=x onerror=alert(1)&gt;Evil';

	/**
	 * A reason with markup.
	 */
	private const REASON = '<b>x</b>';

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
	 * Installed plugin A (1.1, with a copy of 1.0; both headers carry the hostile name).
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
		$this->write_header( '1.0' ); // The copy is taken from this header, so it carries the name too.
		Updates::plugin( $this->basename, $this->fixtures->plugin_zip( 'perfrb-one', '1.1' ) );
		$this->write_header( '1.1' );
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
		if ( isset( $this->basename ) ) {
			$this->store->remove( 'plugin', $this->basename );
		}
		delete_option( 'perfrollback_log' );
		delete_option( 'perfrollback_pending' );
		$this->fixtures->cleanup();
		parent::tear_down();
	}

	/**
	 * Give the installed plugin a hostile Name header and version.
	 *
	 * @param string $version Version to write.
	 */
	private function write_header( string $version ): void {
		$file = WP_PLUGIN_DIR . '/perfrb-one/perfrb-one.php';
		file_put_contents( $file, "<?php\n/**\n * Plugin Name: " . self::HOSTILE . "\n * Version: $version\n */\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.
		wp_clean_plugins_cache();
	}

	/**
	 * The screen's output for a GET of the given query.
	 *
	 * @param array<string, mixed> $query Query arguments after page.
	 */
	private function render( array $query ): string {
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_GET                      = array_merge( array( 'page' => RollbackScreen::SLUG ), $query );
		ob_start();
		( new RollbackScreen() )->render();
		return (string) ob_get_clean();
	}

	/**
	 * Post the single Confirm and return the screen's HTML.
	 */
	private function post_single(): string {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = array(
			'type'     => 'plugin',
			'slug'     => $this->basename,
			'confirm'  => '1',
			'_wpnonce' => wp_create_nonce( ConfirmRestore::nonce_action( 'plugin', $this->basename ) ),
		);
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Test setup: core reads the nonce from $_REQUEST.
		$_REQUEST = $_POST;
		$screen   = new RollbackScreen();
		$screen->on_load();
		ob_start();
		$screen->render();
		return (string) ob_get_clean();
	}

	/**
	 * Post the bulk Confirm and return the screen's HTML.
	 *
	 * @param array<int, string> $items Items, as type|slug.
	 */
	private function post_bulk( array $items ): string {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = array(
			'items'    => $items,
			'confirm'  => '1',
			'_wpnonce' => wp_create_nonce( ConfirmBulkRestore::NONCE_ACTION ),
		);
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Test setup: core reads the nonce from $_REQUEST.
		$_REQUEST = $_POST;
		$screen   = new RollbackScreen();
		$screen->on_load();
		ob_start();
		$screen->render();
		return (string) ob_get_clean();
	}

	public function test_the_log_prints_a_hostile_name_and_reason_as_text() {
		( new UpdateLog() )->add(
			array(
				'time'   => time(),
				'event'  => 'update',
				'type'   => 'plugin',
				'slug'   => 'perfrb-evil/perfrb-evil.php',
				'name'   => self::HOSTILE,
				'from'   => '1.0',
				'to'     => '1.1',
				'auto'   => false,
				'copy'   => 'none',
				'reason' => self::REASON,
			)
		);
		$html = $this->render( array() );

		$this->assertStringContainsString( '<td>' . self::ESCAPED . '</td>', $html, 'The Item cell.' );
		$this->assertStringContainsString( 'No copy kept: &lt;b&gt;x&lt;/b&gt;', $html, 'The Copy column.' );
		$this->assertStringContainsString( 'aria-label="Select ' . self::ESCAPED . '"', $html, 'The tick box of the installed item.' );
		$this->assertStringNotContainsString( '<img src=x', $html );
		$this->assertStringNotContainsString( '<b>x</b>', $html );
	}

	public function test_the_single_confirm_page_prints_the_name_as_text() {
		$html = $this->render(
			array(
				'action' => 'confirm',
				'type'   => 'plugin',
				'slug'   => $this->basename,
			)
		);

		$this->assertStringContainsString( '<h2>Restore ' . self::ESCAPED . '?</h2>', $html );
		$this->assertStringNotContainsString( '<img src=x', $html );
	}

	public function test_the_single_result_notice_prints_the_name_as_text() {
		$html = $this->post_single();

		$this->assertStringContainsString( 'notice-success', $html );
		$this->assertStringContainsString( 'Restored ' . self::ESCAPED . ' 1.0. The copy has been removed.', $html );
		$this->assertStringNotContainsString( '<img src=x', $html );
	}

	public function test_the_bulk_confirm_page_prints_each_name_as_text() {
		$html = $this->render(
			array(
				'action' => 'confirm-many',
				'items'  => array( "plugin|$this->basename" ),
			)
		);

		$this->assertStringContainsString( '<li>' . self::ESCAPED . ': 1.1 → 1.0</li>', $html );
		$this->assertStringNotContainsString( '<img src=x', $html );
	}

	public function test_the_bulk_result_notice_prints_each_name_as_text() {
		$html = $this->post_bulk( array( "plugin|$this->basename" ) );

		$this->assertStringContainsString( 'notice-success', $html );
		$this->assertStringContainsString( '<p>Restored ' . self::ESCAPED . ' 1.0.</p>', $html );
		$this->assertStringNotContainsString( '<img src=x', $html );
	}
}
