<?php
/**
 * FilesystemCheck: whether copies and restores can run, why not, and whether there is space (SPEC §6.4, §6.8).
 *
 * @package Performant\PluginRollback
 */

namespace Performant\PluginRollback\Tests;

use Performant\PluginRollback\CopyStore;
use Performant\PluginRollback\FilesystemCheck;
use Performant\PluginRollback\Tests\Lab\FailingFilesystem;
use Performant\PluginRollback\Tests\Lab\Fixtures;
use WP_UnitTestCase;

/**
 * Covers FilesystemCheck.
 */
class FilesystemCheckTest extends WP_UnitTestCase {

	const MB = 1048576;

	/**
	 * Fixtures.
	 *
	 * @var Fixtures
	 */
	private Fixtures $fixtures;

	/**
	 * Direct filesystem standing in as the global one.
	 *
	 * @var FailingFilesystem
	 */
	private FailingFilesystem $lab;

	public function set_up() {
		parent::set_up();
		$this->fixtures = new Fixtures();
		$this->lab      = ( new FailingFilesystem() )->install();
		// As root, WordPress would pick FTP; the lab is the direct method, so say so.
		add_filter( 'filesystem_method', array( self::class, 'method_direct' ) );
		$this->wipe();
	}

	/**
	 * Filter callback: the direct method. Named, not a closure, so a failure in a separate process can be serialized.
	 */
	public static function method_direct(): string {
		return 'direct';
	}

	/**
	 * Filter callback: a method that is not direct.
	 */
	public static function method_ftpext(): string {
		return 'ftpext';
	}

	public function tear_down() {
		$this->wipe();
		$this->fixtures->cleanup();
		$this->lab->restore();
		parent::tear_down();
	}

	/**
	 * Delete the copy folder, if any.
	 */
	private function wipe(): void {
		$root = ( new CopyStore() )->root();
		if ( is_dir( $root ) ) {
			$this->lab->delete( $root, true );
		}
	}

	public function test_default_site_copies_and_restores() {
		$status = ( new FilesystemCheck() )->status();
		$this->assertTrue( $status['copies'] );
		$this->assertTrue( $status['restores'] );
		$this->assertSame( 'ok', $status['code'] );
	}

	public function test_a_method_other_than_direct_turns_both_off() {
		add_filter( 'filesystem_method', array( self::class, 'method_ftpext' ) );
		$status = ( new FilesystemCheck() )->status();
		$this->assertFalse( $status['copies'] );
		$this->assertFalse( $status['restores'] );
		$this->assertSame( 'not-direct', $status['code'] );
		$this->assertStringContainsString( 'ftpext', $status['reason'] );
	}

	public function test_an_unwritable_copy_folder_turns_both_off() {
		$this->lab->fail_on( 'mkdir', 1 );
		$status = ( new FilesystemCheck() )->status();
		$this->assertFalse( $status['copies'] );
		$this->assertFalse( $status['restores'] );
		$this->assertSame( 'not-writable', $status['code'] );
		$this->assertStringContainsString( 'perfrollback-copies', $status['reason'] );
		$this->assertStringNotContainsString( WP_CONTENT_DIR, $status['reason'] );
	}

	/**
	 * DISALLOW_FILE_MODS is a constant, so this runs in its own process; it wins over the method check.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_disallow_file_mods_is_checked_first() {
		// A failure here is serialized back to the parent; keep closures in trace arguments out of it.
		ini_set( 'zend.exception_ignore_args', '1' ); // phpcs:ignore WordPress.PHP.IniSet.Risky
		define( 'DISALLOW_FILE_MODS', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound
		add_filter( 'filesystem_method', array( self::class, 'method_ftpext' ) );
		$status = ( new FilesystemCheck() )->status();
		$this->assertFalse( $status['copies'] );
		$this->assertFalse( $status['restores'] );
		$this->assertSame( 'file-mods-disallowed', $status['code'] );
		$this->assertStringContainsString( 'DISALLOW_FILE_MODS', $status['reason'] );
	}

	public function test_has_space_keeps_a_ten_megabyte_margin() {
		$check = new FilesystemCheck( null, fn() => 20 * self::MB );
		$this->assertFalse( $check->has_space( 15 * self::MB ) );
		$this->assertTrue( ( new FilesystemCheck( null, fn() => 30 * self::MB ) )->has_space( 15 * self::MB ) );
	}

	public function test_free_bytes_returns_what_the_reader_returns() {
		$this->assertSame( 5 * self::MB, ( new FilesystemCheck( null, fn() => 5 * self::MB ) )->free_bytes() );
		$this->assertFalse( ( new FilesystemCheck( null, fn() => false ) )->free_bytes() );
	}

	public function test_has_space_assumes_room_when_free_space_is_unknown() {
		$check = new FilesystemCheck( null, fn() => false );
		$this->assertTrue( $check->has_space( 500 * self::MB ) );
	}

	public function test_folder_size_adds_up_the_files() {
		$basename = $this->fixtures->install_plugin( 'perfrb-one', '1.0.0' );
		$expected = 0;
		foreach ( $this->fixtures->plugin_files( 'perfrb-one', '1.0.0' ) as $contents ) {
			$expected += strlen( $contents );
		}
		$check = new FilesystemCheck();
		$this->assertSame( $expected, $check->folder_size( WP_PLUGIN_DIR . '/perfrb-one' ) );
		$this->assertSame( strlen( $this->fixtures->plugin_files( 'perfrb-one', '1.0.0' )[ $basename ] ), $check->folder_size( WP_PLUGIN_DIR . '/' . $basename ) );
	}
}
