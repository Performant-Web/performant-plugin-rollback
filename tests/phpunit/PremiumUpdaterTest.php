<?php
/**
 * Premium updaters: which patterns pass through our hooks (SPEC §15.2).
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
use Performant\PluginRollback\Tests\Lab\PremiumUpdaters;
use Performant\PluginRollback\Tests\Lab\Updates;
use WP_UnitTestCase;

/**
 * Two simulated updaters against the real hooks.
 */
class PremiumUpdaterTest extends WP_UnitTestCase {

	/**
	 * Fixtures.
	 *
	 * @var Fixtures
	 */
	private Fixtures $fixtures;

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
		delete_option( 'perfrollback_log' );
		delete_option( 'perfrollback_pending' );
		$this->watcher = new UpdateWatcher( new Copier( new CopyStore() ), new UpdateLog() );
		$this->watcher->hook();
		add_filter( 'filesystem_method', fn() => 'direct' );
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

	public function test_a_transient_updater_is_covered() {
		$basename = $this->fixtures->install_plugin( 'perfrb-p', '1.0' );
		PremiumUpdaters::transient( $basename, $this->fixtures->plugin_zip( 'perfrb-p', '1.1' ) );

		$row = ( new UpdateLog() )->latest_for( 'plugin', $basename );
		$this->assertNotNull( $row );
		$this->assertSame( array( '1.0', '1.1', 'kept' ), array( $row['from'], $row['to'], $row['copy'] ) );
		$this->assertTrue( ( new CopyStore() )->has( 'plugin', $basename ) );
		$this->assertStringNotContainsString( 'Not covered', $this->render() );
	}

	public function test_a_direct_updater_shows_a_marked_row() {
		$basename = $this->fixtures->install_plugin( 'perfrb-q', '1.0' );
		Updates::plugin( $basename, $this->fixtures->plugin_zip( 'perfrb-q', '1.0' ) ); // Logged earlier at 1.0.
		$log    = new UpdateLog();
		$before = $log->latest_for( 'plugin', $basename );
		PremiumUpdaters::direct( $basename, $this->fixtures->plugin_zip( 'perfrb-q', '1.1' ) );

		$this->assertSame( $before['id'], $log->latest_for( 'plugin', $basename )['id'], 'No new row before the screen opens.' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		( new RollbackScreen() )->on_load();
		$html = $this->render();
		$this->assertStringNotContainsString( 'Not covered', $html );
		$this->assertStringContainsString( 'Changed outside an update', $html );
		$this->assertSame( 'outside', $log->latest_for( 'plugin', $basename )['event'] );
	}

	public function test_a_normal_update_lists_nothing() {
		$basename = $this->fixtures->install_plugin( 'perfrb-r', '1.0' );
		Updates::plugin( $basename, $this->fixtures->plugin_zip( 'perfrb-r', '1.1' ) );

		$this->assertStringNotContainsString( 'Not covered', $this->render() );
	}

	public function test_the_check_keeps_the_screen_within_the_query_budget() {
		$basename = $this->fixtures->install_plugin( 'perfrb-q', '1.0' );
		Updates::plugin( $basename, $this->fixtures->plugin_zip( 'perfrb-q', '1.0' ) );
		PremiumUpdaters::direct( $basename, $this->fixtures->plugin_zip( 'perfrb-q', '1.1' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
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
		$this->assertStringContainsString( 'Changed outside an update', $this->render() );
		$this->assertLessThanOrEqual( 5, $count );
	}
}
