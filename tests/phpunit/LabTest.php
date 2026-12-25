<?php
/**
 * The update lab works.
 *
 * @package Performant\PluginRollback
 */

namespace Performant\PluginRollback\Tests;

use Performant\PluginRollback\Tests\Lab\FailingFilesystem;
use Performant\PluginRollback\Tests\Lab\Fixtures;
use Performant\PluginRollback\Tests\Lab\Updates;
use WP_UnitTestCase;

/**
 * Covers the lab: fixtures, real upgraders with no download, a failing filesystem.
 */
class LabTest extends WP_UnitTestCase {

	/**
	 * The fixtures.
	 *
	 * @var Fixtures
	 */
	private Fixtures $fixtures;

	/**
	 * Calls that reached pre_http_request.
	 *
	 * @var int
	 */
	private int $http_calls = 0;

	public function set_up() {
		parent::set_up();
		$this->fixtures = new Fixtures();
		add_filter(
			'pre_http_request',
			function ( $pre ) {
				++$this->http_calls;
				return $pre;
			}
		);
	}

	public function tear_down() {
		$this->fixtures->cleanup();
		parent::tear_down();
	}

	private function plugin_version( string $basename ): string {
		wp_clean_plugins_cache();
		return get_plugins()[ $basename ]['Version'];
	}

	public function test_plugin_update_runs_with_no_http_call() {
		$basename = $this->fixtures->install_plugin( 'perfrb-fixture', '1.0' );
		$this->assertSame( '1.0', $this->plugin_version( $basename ) );

		$result = Updates::plugin( $basename, $this->fixtures->plugin_zip( 'perfrb-fixture', '1.1' ) );

		$this->assertTrue( (bool) $result, wp_json_encode( Updates::$last_skin->get_upgrade_messages() ) );
		$this->assertSame( '1.1', $this->plugin_version( $basename ) );
		$this->assertSame( 0, $this->http_calls );
	}

	public function test_auto_mode_fires_pre_auto_update() {
		$basename = $this->fixtures->install_plugin( 'perfrb-fixture', '1.0' );
		Updates::plugin( $basename, $this->fixtures->plugin_zip( 'perfrb-fixture', '1.2' ), 'auto' );
		$this->assertSame( 1, did_action( 'pre_auto_update' ) );
		$this->assertSame( '1.2', $this->plugin_version( $basename ) );
	}

	public function test_bulk_updates_three_plugins() {
		$map = array();
		foreach ( array( 'perfrb-fixture', 'perfrb-other-a', 'perfrb-other-b' ) as $slug ) {
			$map[ $this->fixtures->install_plugin( $slug, '1.0' ) ] = $this->fixtures->plugin_zip( $slug, '1.1' );
		}
		Updates::bulk_plugins( $map );
		foreach ( array_keys( $map ) as $basename ) {
			$this->assertSame( '1.1', $this->plugin_version( $basename ) );
		}
		$this->assertSame( 0, $this->http_calls );
	}

	public function test_theme_update_moves_to_the_new_version() {
		$this->fixtures->install_theme( 'perfrb-fixture-theme', '1.0' );
		$this->assertSame( '1.0', wp_get_theme( 'perfrb-fixture-theme' )->get( 'Version' ) );

		Updates::theme( 'perfrb-fixture-theme', $this->fixtures->theme_zip( 'perfrb-fixture-theme', '1.1' ) );

		wp_clean_themes_cache();
		$this->assertSame( '1.1', wp_get_theme( 'perfrb-fixture-theme' )->get( 'Version' ) );
		$this->assertSame( 0, $this->http_calls );
	}

	public function test_failing_filesystem_fails_the_named_move() {
		$fs = ( new FailingFilesystem() )->fail_on( 'move', 2 )->install();
		try {
			$base = get_temp_dir();
			file_put_contents( $base . 'perfrb-a', 'x' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Fixture.
			file_put_contents( $base . 'perfrb-b', 'x' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Fixture.
			$this->assertTrue( $fs->move( $base . 'perfrb-a', $base . 'perfrb-a2', true ) );
			$this->assertFalse( $fs->move( $base . 'perfrb-b', $base . 'perfrb-b2', true ) );
			$this->assertFileExists( $base . 'perfrb-b' );
		} finally {
			$fs->restore();
			wp_delete_file( get_temp_dir() . 'perfrb-a2' );
			wp_delete_file( get_temp_dir() . 'perfrb-b' );
		}
	}
}
