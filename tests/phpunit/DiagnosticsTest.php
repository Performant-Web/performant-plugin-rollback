<?php
/**
 * Diagnostics: the Copy diagnostics block (SPEC F7, CORE C8).
 *
 * @package Performant\PluginRollback
 */

namespace Performant\PluginRollback\Tests;

use Performant\PluginRollback\Copier;
use Performant\PluginRollback\CopyStore;
use Performant\PluginRollback\Admin\RollbackScreen;
use Performant\PluginRollback\Diagnostics;
use Performant\PluginRollback\FilesystemCheck;
use Performant\PluginRollback\Tests\Lab\FailingFilesystem;
use Performant\PluginRollback\UpdateLog;
use Performant\PluginRollback\UpdateWatcher;
use Performant\PluginRollback\Tests\Lab\Fixtures;
use Performant\PluginRollback\Tests\Lab\Updates;
use WP_UnitTestCase;

/**
 * Builds the block from real lab updates.
 */
class DiagnosticsTest extends WP_UnitTestCase {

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

	/**
	 * Requests that reached pre_http_request.
	 *
	 * @var int
	 */
	private int $http = 0;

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
		add_filter( 'filesystem_method', fn() => 'direct' ); // As root, WordPress would pick FTP.
		add_filter(
			'pre_http_request',
			function ( $pre ) {
				++$this->http;
				return $pre;
			}
		);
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

	public function test_the_block_after_an_update() {
		$basename = $this->fixtures->install_plugin( 'perfrb-one', '1.0' );
		Updates::plugin( $basename, $this->fixtures->plugin_zip( 'perfrb-one', '1.1' ) );
		$text = ( new Diagnostics() )->text();

		$this->assertStringContainsString( 'WordPress: ' . get_bloginfo( 'version' ), $text );
		$this->assertStringContainsString( 'PHP: ' . PHP_VERSION, $text );
		$this->assertStringContainsString( 'Plugin version: ' . PERFROLLBACK_VERSION, $text );
		$this->assertStringContainsString( 'Copies: on', $text );
		$this->assertStringContainsString( 'Items with a copy: 1', $text );
		$this->assertMatchesRegularExpression( '/^Log 1: .*, update, plugin, ' . preg_quote( $basename, '/' ) . ', 1\.0, 1\.1, manual, kept/m', $text );
		$this->assertStringContainsString( 'Problems: none', $text );
		$this->assertSame( 0, $this->http );
	}

	public function test_only_the_newest_20_rows_by_id_are_listed() {
		$log = new UpdateLog();
		for ( $i = 1; $i <= 30; $i++ ) {
			$log->add(
				array(
					'time'  => 1000, // Same time: the id decides.
					'event' => 'update',
					'type'  => 'plugin',
					'slug'  => 'perfrb-x/perfrb-x.php',
					'from'  => "1.$i",
					'to'    => '2.0',
					'auto'  => false,
					'copy'  => 'kept',
					'code'  => 'ok',
				)
			);
		}
		$text = ( new Diagnostics() )->text();

		$this->assertSame( 20, preg_match_all( '/^Log \d+: /m', $text ) );
		$this->assertStringContainsString( 'Log rows: 30', $text );
		$this->assertLessThan( strpos( $text, ', 1.29, ' ), strpos( $text, ', 1.30, ' ) );
		$this->assertStringContainsString( ', 1.11, ', $text );
		$this->assertStringNotContainsString( ', 1.10, ', $text );
	}

	public function test_a_filesystem_that_cannot_be_written_is_a_problem() {
		add_filter( 'filesystem_method', fn() => 'ftpext' );
		$text = ( new Diagnostics() )->text();

		$this->assertStringContainsString( 'Copies: off', $text );
		$this->assertMatchesRegularExpression( '/^Problem 1: not-direct: .*ftpext/m', $text );
	}

	public function test_an_unwritable_copy_folder_is_reported_without_its_name() {
		$root = ( new CopyStore() )->root();
		$lab  = ( new FailingFilesystem() )->install();
		if ( is_dir( $root ) ) {
			$lab->delete( $root, true ); // A fresh copy root, so ensure() has to make it.
		}
		$lab->fail_on( 'mkdir', 1 );
		try {
			$text = ( new Diagnostics() )->text();
		} finally {
			$lab->restore();
		}

		$this->assertStringContainsString( 'Copies: off', $text );
		$this->assertStringContainsString( 'Problem 1: not-writable: The copy folder cannot be written.', $text );
		$this->assertStringNotContainsString( basename( $root ), $text );
	}

	public function test_low_free_space_is_a_problem() {
		$low  = new Diagnostics( null, new FilesystemCheck( null, fn() => 5 * MB_IN_BYTES ) );
		$text = $low->text();
		$this->assertStringContainsString( 'Free space: 5 MB', $text );
		$this->assertMatchesRegularExpression( '/^Problem \d+: low-space: 5 MB free/m', $text );

		$ok = ( new Diagnostics( null, new FilesystemCheck( null, fn() => 500 * MB_IN_BYTES ) ) )->text();
		$this->assertStringContainsString( 'Problems: none', $ok );
		$this->assertStringNotContainsString( 'low-space', $ok );
	}

	public function test_the_copy_script_loads_on_our_screen_only() {
		$screen = new RollbackScreen();
		wp_dequeue_script( 'clipboard' );
		$screen->enqueue( 'index.php' );
		$this->assertFalse( wp_script_is( 'clipboard', 'enqueued' ) );

		$screen->enqueue( 'tools_page_' . RollbackScreen::SLUG );
		$this->assertTrue( wp_script_is( 'clipboard', 'enqueued' ) );
		$inline = implode( '', (array) wp_scripts()->get_data( 'clipboard', 'after' ) );
		$this->assertStringContainsString( 'perfrollback-copy', $inline );
	}

	public function test_no_paths_folder_name_or_email() {
		$basename = $this->fixtures->install_plugin( 'perfrb-one', '1.0' );
		Updates::plugin( $basename, $this->fixtures->plugin_zip( 'perfrb-one', '1.1' ) );
		$text = ( new Diagnostics() )->text();

		$this->assertStringNotContainsString( WP_CONTENT_DIR, $text );
		$this->assertStringNotContainsString( untrailingslashit( ABSPATH ), $text );
		$this->assertStringNotContainsString( basename( ( new CopyStore() )->root() ), $text );
		$this->assertStringNotContainsString( wp_get_current_user()->user_email, $text );
		$this->assertStringNotContainsString( wp_get_current_user()->user_login, $text );
	}

	public function test_site_health_gets_the_same_fields() {
		$diagnostics = new Diagnostics();
		$diagnostics->hook();
		$info = apply_filters( 'debug_information', array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- Core's filter.

		$this->assertArrayHasKey( 'performant-plugin-rollback', $info );
		$section = $info['performant-plugin-rollback'];
		$pairs   = array();
		foreach ( $section['fields'] as $field ) {
			$pairs[] = $field['label'] . ': ' . $field['value'];
		}
		$this->assertSame( $diagnostics->text(), implode( "\n", $pairs ) );
		$this->assertSame( 0, $this->http );
	}
}
