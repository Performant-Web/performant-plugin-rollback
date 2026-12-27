<?php
/**
 * RollbackScreen: Tools → Plugin Rollback, the status line and the log (SPEC §9, F3, F5, flows 2, 3, 4, 7).
 *
 * @package Performant\PluginRollback
 */

namespace Performant\PluginRollback\Tests;

use Performant\PluginRollback\Admin\RollbackScreen;
use Performant\PluginRollback\Copier;
use Performant\PluginRollback\CopyStore;
use Performant\PluginRollback\UpdateLog;
use Performant\PluginRollback\UpdateWatcher;
use Performant\PluginRollback\Tests\Lab\Fixtures;
use Performant\PluginRollback\Tests\Lab\Updates;
use WP_UnitTestCase;

/**
 * Renders the screen with real updates from the lab.
 */
class RollbackScreenTest extends WP_UnitTestCase {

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

	public function set_up() {
		parent::set_up();
		if ( is_multisite() ) {
			$this->markTestSkipped( 'Single site only: the plugin is not activated on multisite.' );
		}
		$this->fixtures = new Fixtures();
		$this->store    = new CopyStore();
		delete_option( 'perfrollback_log' );
		delete_option( 'perfrollback_pending' );
		$this->watcher = new UpdateWatcher( new Copier( $this->store ), new UpdateLog() );
		$this->watcher->hook();
		add_filter( 'filesystem_method', fn() => 'direct' ); // As root, WordPress would pick FTP.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		if ( isset( $this->watcher ) ) {
			$this->watcher->unhook();
		}
		delete_option( 'perfrollback_log' );
		delete_option( 'perfrollback_pending' );
		$this->fixtures->cleanup();
		parent::tear_down();
	}

	/**
	 * The screen's output.
	 */
	private function render(): string {
		ob_start();
		( new RollbackScreen() )->render();
		return (string) ob_get_clean();
	}

	/**
	 * Update a plugin through the lab.
	 *
	 * @param string $slug Fixture slug.
	 * @param string $from Version installed.
	 * @param string $to   Version to update to.
	 */
	private function update_plugin( string $slug, string $from, string $to ): string {
		$basename = $this->fixtures->install_plugin( $slug, $from );
		Updates::plugin( $basename, $this->fixtures->plugin_zip( $slug, $to ) );
		return $basename;
	}

	public function test_a_manual_update_shows_a_row_with_a_restore_link() {
		$basename = $this->update_plugin( 'perfrb-one', '1.0', '1.1' );
		$html     = $this->render();

		$this->assertStringContainsString( 'Copies are being kept', $html );
		$this->assertStringContainsString( '1.0 → 1.1', $html );
		$this->assertStringContainsString( 'Manual', $html );
		$this->assertStringContainsString( 'Kept', $html );
		$this->assertSame( 1, substr_count( $html, 'action=confirm' ) );
		$this->assertStringContainsString( 'type=plugin', $html );
		$this->assertStringContainsString( 'slug=' . rawurlencode( $basename ), $html );
	}

	public function test_only_rows_with_a_restore_link_have_a_tick_box() {
		$basename = $this->update_plugin( 'perfrb-one', '1.0', '1.1' );
		$this->fixtures->install_plugin( 'perfrb-two', '2.0' );
		( new UpdateLog() )->add( $this->row( 'perfrb-x/perfrb-x.php', '1.0', 1, '1.0' ) ); // Nothing to restore.
		( new UpdateLog() )->add( $this->row( 'perfrb-y/perfrb-y.php', '1.0', 2, '1.1' ) ); // No copy.
		( new UpdateLog() )->add(
			array_merge(
				$this->row( 'perfrb-two/perfrb-two.php', '2.0', 3, '2.1' ),
				array( 'event' => 'outside' )
			)
		);
		$html = $this->render();

		$this->assertSame( 1, substr_count( $html, 'name="items[]"' ) );
		$this->assertStringContainsString( 'value="plugin|' . $basename . '"', $html );
		$this->assertStringContainsString( 'aria-label="Select perfrb-one"', $html );
		$this->assertStringContainsString( 'name="action" value="confirm-many"', $html );
		$this->assertMatchesRegularExpression( '/<button type="submit" class="button" id="perfrollback-restore-selected" disabled="disabled">Restore selected<\/button>/', $html );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$html = $this->render();
		$this->assertStringNotContainsString( 'name="items[]"', $html );
		$this->assertStringNotContainsString( 'Restore selected', $html );
	}

	public function test_only_the_newest_row_of_an_item_has_the_link() {
		$basename = $this->update_plugin( 'perfrb-one', '1.0', '1.1' );
		Updates::plugin( $basename, $this->fixtures->plugin_zip( 'perfrb-one', '1.2' ) );
		$html = $this->render();

		$this->assertSame( 2, substr_count( $html, '<tr><td>' ) );
		$this->assertSame( 1, substr_count( $html, 'action=confirm' ) );
		$this->assertLessThan( strpos( $html, '1.0 → 1.1' ), strpos( $html, 'action=confirm' ), 'The link is on the newer row.' );
	}

	public function test_the_table_has_the_newest_200_rows() {
		$log = new UpdateLog();
		$ids = array();
		for ( $i = 1; $i <= 250; $i++ ) {
			$log->add( $this->row( 'perfrb-x/perfrb-x.php', "1.$i", $i ) );
		}
		$html = $this->render();

		$this->assertSame( 200, substr_count( $html, '<tr><td>' ) );
		$this->assertLessThan( strpos( $html, '1.249 → ' ), (int) strpos( $html, '1.250 → ' ) );
	}

	public function test_an_empty_log_shows_the_empty_state() {
		$this->assertStringContainsString( 'No updates yet. The next time a plugin or theme updates', $this->render() );
	}

	public function test_the_screen_says_what_uninstall_removes() {
		$sentence = 'Uninstalling this plugin removes all copies and the update log. Deactivating keeps them; restores are available while the plugin is active.';
		$this->assertStringContainsString( $sentence, $this->render() );

		$this->update_plugin( 'perfrb-one', '1.0', '1.1' );
		$html = $this->render();
		$this->assertStringContainsString( $sentence, $html );
		$this->assertLessThan( strpos( $html, $sentence ), strpos( $html, '</table>' ), 'The sentence is under the log table.' );
	}

	public function test_a_filesystem_that_cannot_be_written_gives_the_reason() {
		$this->update_plugin( 'perfrb-one', '1.0', '1.1' );
		add_filter( 'filesystem_method', fn() => 'ftpext' );
		$html = $this->render();

		$this->assertStringContainsString( 'notice-warning', $html );
		$this->assertStringContainsString( 'ftpext', $html );
		$this->assertStringNotContainsString( 'action=confirm', $html );
	}

	/**
	 * DISALLOW_FILE_MODS is a constant, so this runs in its own process.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_disallowed_file_mods_say_restores_are_off() {
		$this->update_plugin( 'perfrb-one', '1.0', '1.1' );
		define( 'DISALLOW_FILE_MODS', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound
		$html = $this->render();

		$this->assertStringContainsString( 'restores are off', $html );
		$this->assertStringNotContainsString( 'action=confirm', $html );
	}

	public function test_a_failed_update_says_nothing_to_restore() {
		( new UpdateLog() )->add( $this->row( 'perfrb-x/perfrb-x.php', '1.0', 1, '1.0' ) );
		$html = $this->render();

		$this->assertStringContainsString( 'Nothing to restore', $html );
		$this->assertStringNotContainsString( 'action=confirm', $html );
	}

	public function test_an_editor_sees_the_table_without_restore_links() {
		$this->update_plugin( 'perfrb-one', '1.0', '1.1' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$html = $this->render();

		$this->assertStringContainsString( '1.0 → 1.1', $html );
		$this->assertStringNotContainsString( 'action=confirm', $html );
	}

	public function test_a_subscriber_gets_no_menu_entry() {
		global $submenu;
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$submenu = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		( new RollbackScreen() )->add_menu();
		$this->assertArrayNotHasKey( 'tools.php', $submenu );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		( new RollbackScreen() )->add_menu();
		$this->assertSame( 'performant-plugin-rollback', $submenu['tools.php'][0][2] );
	}

	public function test_rendering_stays_within_the_query_budget_and_sends_nothing() {
		$this->update_plugin( 'perfrb-one', '1.0', '1.1' );
		$this->update_plugin( 'perfrb-two', '1.0', '1.1' );
		$count    = 0;
		$requests = 0;
		add_filter(
			'query',
			static function ( $sql ) use ( &$count ) {
				if ( ! preg_match( '/^\s*(SAVEPOINT|ROLLBACK|START|COMMIT)/i', $sql ) ) {
					++$count;
				}
				return $sql;
			}
		);
		add_filter(
			'pre_http_request',
			static function () use ( &$requests ) {
				++$requests;
				return new \WP_Error( 'blocked', 'No outside request is allowed.' );
			}
		);
		$screen = new RollbackScreen();
		$screen->on_load();
		$this->render();

		$this->assertLessThanOrEqual( 5, $count );
		$this->assertSame( 0, $requests );
	}

	public function test_three_changed_items_stay_within_the_query_budget() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		foreach ( array( 'perfrb-one', 'perfrb-two', 'perfrb-three' ) as $slug ) {
			$this->update_plugin( $slug, '1.0', '1.1' );
			$this->fixtures->install_plugin( $slug, '1.3' );
		}
		$count = 0;
		add_filter(
			'query',
			static function ( $sql ) use ( &$count ) {
				if ( ! preg_match( '/^\s*(SAVEPOINT|ROLLBACK|START|COMMIT)/i', $sql ) ) {
					++$count;
				}
				return $sql;
			}
		);
		( new RollbackScreen() )->on_load();
		$html = $this->render();

		$this->assertSame( 3, substr_count( $html, 'Changed outside an update</td>' ) );
		$this->assertLessThanOrEqual( 5, $count );
	}

	/**
	 * A log row.
	 *
	 * @param string $slug Plugin basename.
	 * @param string $from Version before.
	 * @param int    $time Time.
	 * @param string $to   Version after; defaults to $from . '.1'.
	 * @return array<string, mixed>
	 */
	private function row( string $slug, string $from, int $time, string $to = '' ): array {
		return array(
			'time'   => $time,
			'event'  => 'update',
			'type'   => 'plugin',
			'slug'   => $slug,
			'name'   => 'Fixture',
			'from'   => $from,
			'to'     => '' !== $to ? $to : $from . '.1',
			'auto'   => false,
			'copy'   => 'kept',
			'reason' => '',
		);
	}
}
