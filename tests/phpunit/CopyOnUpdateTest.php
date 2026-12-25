<?php
/**
 * CopyOnUpdate: a copy and one log row for every kind of update (SPEC F1, F3, flows 1 and 2).
 *
 * @package Performant\PluginRollback
 */

namespace Performant\PluginRollback\Tests;

use Performant\PluginRollback\Copier;
use Performant\PluginRollback\CopyStore;
use Performant\PluginRollback\FilesystemCheck;
use Performant\PluginRollback\UpdateLog;
use Performant\PluginRollback\UpdateWatcher;
use Performant\PluginRollback\Tests\Lab\Fixtures;
use Performant\PluginRollback\Tests\Lab\Updates;
use WP_UnitTestCase;

/**
 * Covers UpdateWatcher with the lab's real upgraders.
 */
class CopyOnUpdateTest extends WP_UnitTestCase {

	/**
	 * Fixtures.
	 *
	 * @var Fixtures
	 */
	protected Fixtures $fixtures;

	/**
	 * Store.
	 *
	 * @var CopyStore
	 */
	protected CopyStore $store;

	/**
	 * Watcher under test.
	 *
	 * @var UpdateWatcher
	 */
	protected UpdateWatcher $watcher;

	public function set_up() {
		parent::set_up();
		$this->fixtures = new Fixtures();
		$this->store    = new CopyStore();
		$this->wipe();
		delete_option( 'perfrollback_log' );
		delete_option( 'perfrollback_pending' );
		$this->watcher = $this->make_watcher();
		$this->watcher->hook();
	}

	public function tear_down() {
		$this->watcher->unhook();
		$this->wipe();
		delete_option( 'perfrollback_log' );
		delete_option( 'perfrollback_pending' );
		$this->fixtures->cleanup();
		parent::tear_down();
	}

	/**
	 * The watcher; tests override to change how copies are made.
	 */
	protected function make_watcher(): UpdateWatcher {
		return new UpdateWatcher( new Copier( $this->store ), new UpdateLog() );
	}

	/**
	 * Delete the copy folder.
	 */
	protected function wipe(): void {
		$root = $this->store->root();
		if ( ! is_dir( $root ) ) {
			return;
		}
		$items = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $items as $item ) {
			$item->isDir() ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Test cleanup.
		}
	}

	/**
	 * Version in the copy of a plugin, '' when there is none.
	 *
	 * @param string $basename Plugin basename.
	 */
	protected function copy_version( string $basename ): string {
		$file = $this->store->path( 'plugin', $basename ) . '/' . basename( $basename );
		if ( ! is_readable( $file ) ) {
			return '';
		}
		return (string) get_file_data( $file, array( 'Version' => 'Version' ) )['Version'];
	}

	/**
	 * Rows of the log, oldest first.
	 *
	 * @return list<array<string, mixed>>
	 */
	protected function rows(): array {
		return array_reverse( ( new UpdateLog() )->newest() );
	}

	public function test_a_manual_plugin_update_copies_the_old_version_and_logs_it() {
		$basename = $this->fixtures->install_plugin( 'perfrb-one', '1.0' );
		Updates::plugin( $basename, $this->fixtures->plugin_zip( 'perfrb-one', '1.1' ) );

		$this->assertSame( '1.0', $this->copy_version( $basename ) );
		$rows = $this->rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'plugin', $rows[0]['type'] );
		$this->assertSame( '1.0', $rows[0]['from'] );
		$this->assertSame( '1.1', $rows[0]['to'] );
		$this->assertFalse( $rows[0]['auto'] );
		$this->assertSame( 'kept', $rows[0]['copy'] );
	}

	public function test_a_second_update_replaces_the_copy() {
		$basename = $this->fixtures->install_plugin( 'perfrb-one', '1.0' );
		Updates::plugin( $basename, $this->fixtures->plugin_zip( 'perfrb-one', '1.1' ) );
		Updates::plugin( $basename, $this->fixtures->plugin_zip( 'perfrb-one', '1.2' ) );

		$this->assertSame( '1.1', $this->copy_version( $basename ) );
		$this->assertCount( 1, glob( $this->store->root() . '/plugins/*', GLOB_ONLYDIR ) );
		$this->assertCount( 2, $this->rows() );
	}

	public function test_a_theme_update_gives_one_copy_and_one_row() {
		$this->fixtures->install_theme( 'perfrb-fixture-theme', '1.0' );
		Updates::theme( 'perfrb-fixture-theme', $this->fixtures->theme_zip( 'perfrb-fixture-theme', '1.1' ) );

		$this->assertTrue( $this->store->has( 'theme', 'perfrb-fixture-theme' ) );
		$rows = $this->rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'theme', $rows[0]['type'] );
		$this->assertSame( '1.0', $rows[0]['from'] );
		$this->assertSame( '1.1', $rows[0]['to'] );
	}

	public function test_a_bulk_update_gives_a_copy_and_a_row_each() {
		$zips = array();
		foreach ( array( 'perfrb-a', 'perfrb-b', 'perfrb-c' ) as $slug ) {
			$basename          = $this->fixtures->install_plugin( $slug, '1.0' );
			$zips[ $basename ] = $this->fixtures->plugin_zip( $slug, '2.0' );
		}
		Updates::bulk_plugins( $zips );

		$rows = $this->rows();
		$this->assertCount( 3, $rows );
		foreach ( $rows as $row ) {
			$this->assertSame( '1.0', $row['from'] );
			$this->assertSame( '2.0', $row['to'] );
			$this->assertSame( '1.0', $this->copy_version( $row['slug'] ) );
		}
	}

	public function test_an_automatic_update_is_marked_automatic() {
		$basename = $this->fixtures->install_plugin( 'perfrb-one', '1.0' );
		Updates::plugin( $basename, $this->fixtures->plugin_zip( 'perfrb-one', '1.1' ), 'auto' );

		$rows = $this->rows();
		$this->assertCount( 1, $rows );
		$this->assertTrue( $rows[0]['auto'] );
		$this->assertSame( '1.0', $this->copy_version( $basename ) );
	}

	/**
	 * Rows for one plugin, by slug.
	 *
	 * @param string $basename Plugin basename.
	 * @return list<array<string, mixed>>
	 */
	protected function rows_for( string $basename ): array {
		return array_values( array_filter( $this->rows(), static fn( $row ) => $row['slug'] === $basename ) );
	}

	public function test_a_later_bulk_run_logs_only_the_plugin_it_updated() {
		$a = $this->fixtures->install_plugin( 'perfrb-a', '1.0' );
		$b = $this->fixtures->install_plugin( 'perfrb-b', '1.0' );
		Updates::plugin( $a, $this->fixtures->plugin_zip( 'perfrb-a', '1.1' ) );
		$this->assertCount( 1, $this->rows() );

		// A later request. The option still holds A's entry from the last one; A is listed but has no update offered.
		$this->watcher->unhook();
		$this->watcher = $this->make_watcher();
		$this->watcher->hook();
		Updates::bulk_plugins_requested( array( $b => $this->fixtures->plugin_zip( 'perfrb-b', '2.0' ) ), array( $a, $b ) );

		$this->assertCount( 1, $this->rows_for( $a ), 'A must not get a second row from its earlier update.' );
		$rows_b = $this->rows_for( $b );
		$this->assertCount( 1, $rows_b );
		$this->assertSame( '1.0', $rows_b[0]['from'] );
		$this->assertSame( '2.0', $rows_b[0]['to'] );
		$this->assertCount( 2, $this->rows() );
	}

	public function test_a_bulk_item_whose_install_fails_still_gets_its_row_and_the_others_complete() {
		$a = $this->fixtures->install_plugin( 'perfrb-a', '1.0' );
		$b = $this->fixtures->install_plugin( 'perfrb-b', '1.0' );

		// A's install fails after its pre-install copy was made. A failed move is not enough here:
		// core falls back to copying, so the install would still succeed.
		$fail_a = static function ( $source, $remote_source, $upgrader, $extra ) use ( $a ) {
			unset( $remote_source, $upgrader );
			return ( $extra['plugin'] ?? '' ) === $a ? new \WP_Error( 'perfrb_test', 'The install of A failed.' ) : $source;
		};
		add_filter( 'upgrader_source_selection', $fail_a, 10, 4 );
		$buffers = ob_get_level();
		try {
			Updates::bulk_plugins(
				array(
					$a => $this->fixtures->plugin_zip( 'perfrb-a', '2.0' ),
					$b => $this->fixtures->plugin_zip( 'perfrb-b', '2.0' ),
				)
			);
		} finally {
			remove_filter( 'upgrader_source_selection', $fail_a, 10 );
			while ( ob_get_level() > $buffers ) {
				ob_end_clean(); // A failed install leaves core's output buffer open.
			}
		}

		$this->assertSame( '1.0', $this->plugin_version_on_disk( $a ) );
		$this->assertSame( '2.0', $this->plugin_version_on_disk( $b ) );
		$rows_a = $this->rows_for( $a );
		$this->assertCount( 1, $rows_a );
		$this->assertSame( $rows_a[0]['from'], $rows_a[0]['to'], 'A did not change, so its row says nothing to restore.' );
		$rows_b = $this->rows_for( $b );
		$this->assertCount( 1, $rows_b );
		$this->assertSame( '2.0', $rows_b[0]['to'] );
	}

	/**
	 * Version of an installed plugin as it is on disk now.
	 *
	 * @param string $basename Plugin basename.
	 */
	protected function plugin_version_on_disk( string $basename ): string {
		clearstatcache();
		return (string) get_file_data( WP_PLUGIN_DIR . '/' . $basename, array( 'Version' => 'Version' ) )['Version'];
	}

	public function test_a_first_install_makes_no_copy_and_no_row() {
		$extra = array(
			'type'   => 'plugin',
			'action' => 'install',
		);
		$this->watcher->before_install( true, $extra );
		$this->watcher->after_update( null, $extra );

		$this->assertSame( array(), $this->rows() );
		$this->assertEmpty( glob( $this->store->root() . '/plugins/*' ) );
	}

	public function test_our_callbacks_use_at_most_two_queries_and_no_request() {
		$basename = $this->fixtures->install_plugin( 'perfrb-one', '1.0' );
		$zip      = $this->fixtures->plugin_zip( 'perfrb-one', '1.1' );
		$counts   = array(
			'pre'  => 0,
			'done' => 0,
		);
		$current  = null;
		$queries  = array();
		$requests = 0;
		$mark     = static function ( $which ) use ( &$current ) {
			return static function ( $value = null ) use ( &$current, $which ) {
				$current = $which;
				return $value;
			};
		};
		$end      = static function ( $value = null ) use ( &$current ) {
			$current = null;
			return $value;
		};
		// Wrap our two callbacks so only their own queries are counted.
		$this->watcher->unhook();
		$watcher = $this->watcher;
		add_filter(
			'upgrader_pre_install',
			static function ( $value, $extra ) use ( $watcher, $mark, $end ) {
				$mark( 'pre' )();
				$watcher->before_install( $value, $extra );
				return $end( $value );
			},
			10,
			2
		);
		add_action(
			'upgrader_process_complete',
			static function ( $upgrader, $extra ) use ( $watcher, $mark, $end ) {
				$mark( 'done' )();
				$watcher->after_update( $upgrader, $extra );
				$end();
			},
			10,
			2
		);
		add_filter(
			'query',
			static function ( $sql ) use ( &$current, &$counts, &$queries ) {
				if ( null !== $current && ! preg_match( '/^\s*(SAVEPOINT|ROLLBACK|START|COMMIT)/i', $sql ) ) {
					++$counts[ $current ];
					$queries[] = $current . ': ' . substr( $sql, 0, 120 );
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
		Updates::plugin( $basename, $zip );

		$this->assertLessThanOrEqual( 2, $counts['pre'], wp_json_encode( $queries ) );
		$this->assertLessThanOrEqual( 2, $counts['done'], wp_json_encode( $queries ) );
		$this->assertSame( 0, $requests );
	}
}
