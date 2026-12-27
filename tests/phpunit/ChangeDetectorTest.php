<?php
/**
 * ChangeDetector: logs a row when an item's version changed outside an update (SPEC §9 v0.2, flow 9).
 *
 * @package Performant\PluginRollback
 */

namespace Performant\PluginRollback\Tests;

use Performant\PluginRollback\Admin\RollbackScreen;
use Performant\PluginRollback\ChangeDetector;
use Performant\PluginRollback\Copier;
use Performant\PluginRollback\CopyStore;
use Performant\PluginRollback\CopyVerifier;
use Performant\PluginRollback\UpdateLog;
use Performant\PluginRollback\Versions;
use Performant\PluginRollback\Tests\Lab\Fixtures;
use WP_UnitTestCase;

/**
 * Covers ChangeDetector with plugins and themes written by the lab's fixtures.
 */
class ChangeDetectorTest extends WP_UnitTestCase {

	/**
	 * Fixtures.
	 *
	 * @var Fixtures
	 */
	private Fixtures $fixtures;

	public function set_up() {
		parent::set_up();
		add_filter( 'filesystem_method', fn() => 'direct' ); // As root, WordPress would pick FTP.
		$this->fixtures = new Fixtures();
		delete_option( 'perfrollback_log' );
	}

	public function tear_down() {
		delete_option( 'perfrollback_log' );
		$this->fixtures->cleanup();
		parent::tear_down();
	}

	/**
	 * A log row for an update to a version.
	 *
	 * @param string $type Type.
	 * @param string $slug Slug.
	 * @param string $to   Version.
	 * @return array<string, mixed>
	 */
	private function row( string $type, string $slug, string $to ): array {
		return array(
			'time'   => time() - 100,
			'event'  => 'update',
			'type'   => $type,
			'slug'   => $slug,
			'name'   => $slug,
			'from'   => '1.0',
			'to'     => $to,
			'auto'   => false,
			'copy'   => 'none',
			'code'   => 'no-copy',
			'reason' => 'x',
		);
	}

	/**
	 * Remove a plugin folder.
	 *
	 * @param string $folder Folder name under the plugins folder.
	 */
	private function remove_plugin( string $folder ): void {
		$path = WP_PLUGIN_DIR . '/' . $folder;
		foreach ( (array) glob( $path . '/*' ) as $file ) {
			wp_delete_file( $file );
		}
		rmdir( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Test cleanup.
		wp_clean_plugins_cache();
	}

	public function test_a_hand_changed_plugin_gets_one_outside_row_once() {
		$a = $this->fixtures->install_plugin( 'perfrb-one', '1.1' );
		( new UpdateLog() )->add( $this->row( 'plugin', $a, '1.1' ) );
		$this->fixtures->install_plugin( 'perfrb-one', '1.3' );

		$this->assertSame( 1, ( new ChangeDetector() )->detect() );
		$newest = ( new UpdateLog() )->latest_for( 'plugin', $a );
		$this->assertSame( 'outside', $newest['event'] );
		$this->assertSame( '1.1', $newest['from'] );
		$this->assertSame( '1.3', $newest['to'] );
		$this->assertSame( 'none', $newest['copy'] );
		$this->assertSame( 'change made outside an update', $newest['reason'] );
		$this->assertFalse( $newest['auto'] );

		$this->assertSame( 0, ( new ChangeDetector() )->detect() );
		$this->assertCount( 2, ( new UpdateLog() )->newest() );
		$this->remove_plugin( 'perfrb-one' );
	}

	public function test_a_hand_changed_theme_gets_an_outside_row() {
		$this->fixtures->install_theme( 'perfrb-fixture-theme', '1.3' );
		( new UpdateLog() )->add( $this->row( 'theme', 'perfrb-fixture-theme', '1.1' ) );

		$this->assertSame( 1, ( new ChangeDetector() )->detect() );
		$this->assertSame( '1.3', ( new UpdateLog() )->latest_for( 'theme', 'perfrb-fixture-theme' )['to'] );
		$this->fixtures->remove_theme( 'perfrb-fixture-theme' );
	}

	public function test_nothing_is_added_for_skipped_items() {
		$log = new UpdateLog();
		$this->fixtures->install_plugin( 'perfrb-same', '1.0' );
		$log->add( $this->row( 'plugin', 'perfrb-same/perfrb-same.php', '1.0' ) );
		$log->add( $this->row( 'plugin', 'perfrb-gone/perfrb-gone.php', '1.0' ) );
		$log->add( $this->row( 'theme', 'perfrb-gone-theme', '1.0' ) );
		// Installed but never logged.
		$this->fixtures->install_plugin( 'perfrb-unseen', '2.0' );
		// Main file unreadable.
		$bad = $this->fixtures->install_plugin( 'perfrb-bad', '1.0' );
		$log->add( $this->row( 'plugin', $bad, '0.9' ) );
		chmod( WP_PLUGIN_DIR . '/' . $bad, 0000 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Test.
		$readable = is_readable( WP_PLUGIN_DIR . '/' . $bad );

		$added = ( new ChangeDetector() )->detect();

		chmod( WP_PLUGIN_DIR . '/' . $bad, 0644 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Test.
		if ( $readable ) {
			$this->assertSame( 1, $added, 'Running as root: the unreadable file is still read.' );
		} else {
			$this->assertSame( 0, $added );
		}
		$this->assertCount( 4 + ( $readable ? 1 : 0 ), $log->newest() );
		$this->remove_plugin( 'perfrb-same' );
		$this->remove_plugin( 'perfrb-unseen' );
		$this->remove_plugin( 'perfrb-bad' );
	}

	public function test_a_version_changed_by_hand_to_an_older_one_is_logged_and_has_nothing_to_restore() {
		$store = new CopyStore();
		$log   = new UpdateLog();
		$a     = $this->fixtures->install_plugin( 'perfrb-one', '1.0' );
		$kept  = ( new Copier( $store ) )->copy( 'plugin', $a );
		$this->assertTrue( $kept['kept'], $kept['reason'] );
		$log->add( array_merge( $this->row( 'plugin', $a, '1.1' ), array( 'copy' => 'kept' ) ) );
		$this->fixtures->install_plugin( 'perfrb-one', '1.1' );
		$this->fixtures->install_plugin( 'perfrb-one', '1.0' );

		$this->assertSame( 1, ( new ChangeDetector( $log ) )->detect() );

		$newest = $log->latest_for( 'plugin', $a );
		$this->assertSame( 'outside', $newest['event'] );
		$this->assertSame( '1.1', $newest['from'] );
		$this->assertSame( '1.0', $newest['to'] );
		$this->assertSame( 'same-version', ( new CopyVerifier( $store, $log ) )->verify( 'plugin', $a )['code'] );
		$store->remove( 'plugin', $a );
		$this->remove_plugin( 'perfrb-one' );
	}

	public function test_an_unreadable_header_adds_no_row_until_it_reads_again() {
		$a = $this->fixtures->install_plugin( 'perfrb-one', '1.1' );
		( new UpdateLog() )->add( $this->row( 'plugin', $a, '1.1' ) );
		$main = WP_PLUGIN_DIR . '/' . $a;
		file_put_contents( $main, "<?php\n// Header lost by a hand change.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Test edit.
		wp_clean_plugins_cache();
		clearstatcache();
		$this->assertSame( '', Versions::plugin( $main ) );

		$this->assertSame( 0, ( new ChangeDetector() )->detect() );
		$this->assertCount( 1, ( new UpdateLog() )->newest() );

		$this->fixtures->install_plugin( 'perfrb-one', '1.3' );
		clearstatcache();
		$this->assertSame( 1, ( new ChangeDetector() )->detect() );
		$this->assertSame( '1.3', ( new UpdateLog() )->latest_for( 'plugin', $a )['to'] );
		$this->assertCount( 2, ( new UpdateLog() )->newest() );
		$this->remove_plugin( 'perfrb-one' );
	}

	public function test_the_cap_holds_and_the_log_is_read_and_written_once() {
		global $wpdb;
		$log  = new UpdateLog();
		$rows = array();
		for ( $i = 1; $i <= 3; $i++ ) {
			$this->fixtures->install_plugin( "perfrb-n$i", '1.0' );
			$rows[] = $this->row( 'plugin', "perfrb-n$i/perfrb-n$i.php", '0.9' );
		}
		for ( $i = 0; $i < 196; $i++ ) {
			$rows[] = $this->row( 'plugin', "perfrb-filler$i/perfrb-filler$i.php", '1.0' );
		}
		$log->add_many( $rows );
		$this->assertCount( 199, $log->newest() );
		$first = 1;

		$before = $wpdb->num_queries;
		$added  = ( new ChangeDetector() )->detect();
		$used   = $wpdb->num_queries - $before;

		$this->assertSame( 3, $added );
		$this->assertCount( 200, $log->newest() );
		$ids = array_column( $log->newest(), 'id' );
		$this->assertNotContains( $first, $ids );
		$this->assertNotContains( 2, $ids );
		$this->assertLessThanOrEqual( 2, $used );
		foreach ( array( 1, 2, 3 ) as $i ) {
			$this->remove_plugin( "perfrb-n$i" );
		}
	}

	public function test_an_outside_row_does_not_change_the_copy_verdict() {
		$basename = $this->fixtures->install_plugin( 'perfrb-one', '1.0' );
		$log      = new UpdateLog();
		$store    = new CopyStore();
		$log->add( $this->row( 'plugin', $basename, '1.0' ) );
		$verifier = new CopyVerifier( $store, $log );
		$this->fixtures->install_plugin( 'perfrb-one', '1.2' );
		$before = $verifier->verify( 'plugin', $basename );

		( new ChangeDetector( $log ) )->detect();

		$this->assertSame( $before, $verifier->verify( 'plugin', $basename ) );
		$this->remove_plugin( 'perfrb-one' );
	}

	/**
	 * The screen's output.
	 */
	private function render(): string {
		ob_start();
		( new RollbackScreen() )->render();
		return (string) ob_get_clean();
	}

	public function test_the_screen_marks_the_outside_row_once() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$a = $this->fixtures->install_plugin( 'perfrb-one', '1.1' );
		( new UpdateLog() )->add( $this->row( 'plugin', $a, '1.1' ) );
		$this->fixtures->install_plugin( 'perfrb-one', '1.3' );

		$screen = new RollbackScreen();
		$screen->on_load();
		$html = $this->render();
		$this->assertStringContainsString( '1.1 → 1.3', $html );
		$this->assertStringContainsString( 'Changed outside an update', $html );
		$this->assertStringContainsString( 'No copy kept: change made outside an update', $html );
		$this->assertStringContainsString( 'noticed', $html );
		$this->assertStringNotContainsString( 'action=confirm', $html );
		$screen->on_load();
		$this->assertCount( 2, ( new UpdateLog() )->newest() );
		$this->remove_plugin( 'perfrb-one' );
	}

	public function test_a_subscriber_and_the_confirm_page_write_nothing() {
		$a = $this->fixtures->install_plugin( 'perfrb-one', '1.1' );
		( new UpdateLog() )->add( $this->row( 'plugin', $a, '1.1' ) );
		$this->fixtures->install_plugin( 'perfrb-one', '1.3' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		( new RollbackScreen() )->on_load();
		$this->assertCount( 1, ( new UpdateLog() )->newest() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_GET['action'] = 'confirm';
		( new RollbackScreen() )->on_load();
		unset( $_GET['action'] );
		$this->assertCount( 1, ( new UpdateLog() )->newest() );
		$this->remove_plugin( 'perfrb-one' );
	}
}
