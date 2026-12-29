<?php
/**
 * No outside request is made by the plugin (SPEC §6.1).
 *
 * @package Performant\PluginRollback
 */

namespace Performant\PluginRollback\Tests;

use Performant\PluginRollback\BulkRestorer;
use Performant\PluginRollback\ChangeDetector;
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
 * Covers the copy part; restore, screen and CLI parts are added with those components.
 */
class NoOutsideRequestTest extends WP_UnitTestCase {

	public function test_copy_makes_no_http_request() {
		$fixtures = new Fixtures();
		$fs       = ( new FailingFilesystem() )->install();
		$store    = new CopyStore();
		$basename = $fixtures->install_plugin( 'perfrb-one', '1.0' );
		$reached  = false;
		add_filter( 'filesystem_method', fn() => 'direct' ); // As root, WordPress would pick FTP.
		add_filter(
			'pre_http_request',
			static function () use ( &$reached ) {
				$reached = true;
				return new \WP_Error( 'blocked', 'No outside request is allowed.' );
			}
		);
		$result = ( new Copier( $store ) )->copy( 'plugin', $basename );
		$store->remove( 'plugin', $basename );
		$fs->restore();
		$fixtures->cleanup();
		$this->assertTrue( $result['kept'] );
		$this->assertFalse( $reached, 'copy() made an HTTP request.' );
	}

	public function test_change_detection_makes_no_http_request() {
		$fixtures = new Fixtures();
		delete_option( 'perfrollback_log' );
		add_filter( 'filesystem_method', fn() => 'direct' ); // As root, WordPress would pick FTP.
		$basename = $fixtures->install_plugin( 'perfrb-one', '1.1' );
		// A logged update to 1.0 while 1.1 is installed, so detect() has a change to act on.
		( new UpdateLog() )->add(
			array(
				'time'   => time() - 100,
				'event'  => 'update',
				'type'   => 'plugin',
				'slug'   => $basename,
				'name'   => 'perfrb-one',
				'from'   => '0.9',
				'to'     => '1.0',
				'auto'   => false,
				'copy'   => 'none',
				'code'   => 'no-copy',
				'reason' => 'x',
			)
		);
		$reached = false;
		$block   = static function () use ( &$reached ) {
			$reached = true;
			return new \WP_Error( 'blocked', 'No outside request is allowed.' );
		};
		add_filter( 'pre_http_request', $block );

		$added = ( new ChangeDetector() )->detect();

		remove_filter( 'pre_http_request', $block );
		$this->remove_plugin( 'perfrb-one' );
		delete_option( 'perfrollback_log' );
		$fixtures->cleanup();
		$this->assertSame( 1, $added, 'detect() must see the change, or this test proves nothing.' );
		$this->assertFalse( $reached, 'detect() made an HTTP request.' );
	}

	/**
	 * Remove a plugin folder that a fixture wrote.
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

	public function test_bulk_restore_makes_no_http_request() {
		$fixtures = new Fixtures();
		$store    = new CopyStore();
		delete_option( 'perfrollback_log' );
		add_filter( 'filesystem_method', fn() => 'direct' ); // As root, WordPress would pick FTP.
		$watcher = new UpdateWatcher( new Copier( $store ), new UpdateLog() );
		$watcher->hook();
		$basename = $fixtures->install_plugin( 'perfrb-one', '1.0' );
		Updates::plugin( $basename, $fixtures->plugin_zip( 'perfrb-one', '1.1' ) );
		$watcher->unhook();
		$reached = false;
		add_filter(
			'pre_http_request',
			static function () use ( &$reached ) {
				$reached = true;
				return new \WP_Error( 'blocked', 'No outside request is allowed.' );
			}
		);

		$result = ( new BulkRestorer( new Restorer( $store ) ) )->restore(
			array(
				array(
					'type' => 'plugin',
					'slug' => $basename,
				),
			)
		);

		$store->remove( 'plugin', $basename );
		$fixtures->cleanup();
		delete_option( 'perfrollback_log' );
		$this->assertTrue( $result['results'][0]['restored'], $result['results'][0]['reason'] ?? '' );
		$this->assertFalse( $reached, 'BulkRestorer::restore() made an HTTP request.' );
	}

	public function test_directory_rollback_requests_only_downloads_wordpress_org() {
		$fixtures = new Fixtures();
		delete_option( 'perfrollback_log' );
		add_filter( 'filesystem_method', fn() => 'direct' ); // As root, WordPress would pick FTP.
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		is_multisite() && grant_super_admin( $admin ); // Only a super admin updates plugins there.
		wp_set_current_user( $admin );
		$base = $fixtures->install_plugin( 'perfrb-dir', '2.0' );
		set_site_transient(
			'update_plugins',
			(object) array(
				'response'  => array(),
				'no_update' => array(
					$base => (object) array(
						'id'   => 'w.org/plugins/perfrb-dir',
						'slug' => 'perfrb-dir',
					),
				),
			)
		);
		$list = array( '1.0' => 'https://downloads.wordpress.org/plugin/perfrb-dir.1.0.zip' );
		add_filter(
			'plugins_api',
			static function ( $r, $action ) use ( &$list ) {
				return 'plugin_information' === $action ? (object) array( 'versions' => $list ) : $r;
			},
			10,
			2
		);
		$hosts = array();
		add_filter(
			'pre_http_request',
			static function ( $pre, $args, $url ) use ( &$hosts ) {
				$hosts[] = wp_parse_url( $url, PHP_URL_HOST );
				return new \WP_Error( 'blocked', 'No outside request in this test.' );
			},
			10,
			3
		);

		$result = ( new \Performant\PluginRollback\DirectoryRollback() )->rollback( $base, '1.0', true );
		$this->assertSame( 'step-download', $result['code'] );
		$this->assertSame( array( 'downloads.wordpress.org' ), array_unique( $hosts ) );

		$hosts = array();
		$list  = array( '1.0' => 'https://example.com/plugin/perfrb-dir.1.0.zip' );
		( new \Performant\PluginRollback\DirectoryRollback() )->rollback( $base, '1.0', true );
		$this->assertSame( array(), $hosts, 'A list entry with another host must not be requested.' );

		delete_site_transient( 'update_plugins' );
		$fixtures->cleanup();
	}
}
