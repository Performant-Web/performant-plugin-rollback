<?php
/**
 * No outside request is made by the plugin (SPEC §6.1).
 *
 * @package Performant\PluginRollback
 */

namespace Performant\PluginRollback\Tests;

use Performant\PluginRollback\ChangeDetector;
use Performant\PluginRollback\Copier;
use Performant\PluginRollback\CopyStore;
use Performant\PluginRollback\Tests\Lab\FailingFilesystem;
use Performant\PluginRollback\Tests\Lab\Fixtures;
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
		$reached = false;
		add_filter(
			'pre_http_request',
			static function () use ( &$reached ) {
				$reached = true;
				return new \WP_Error( 'blocked', 'No outside request is allowed.' );
			}
		);
		( new ChangeDetector() )->detect();
		$this->assertFalse( $reached, 'detect() made an HTTP request.' );
	}
}
