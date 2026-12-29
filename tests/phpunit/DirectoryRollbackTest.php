<?php
/**
 * DirectoryRollback: download, check and swap in an earlier directory version (SPEC F10, §6.1 to §6.3).
 *
 * @package Performant\PluginRollback
 */

namespace Performant\PluginRollback\Tests;

use Performant\PluginRollback\ChangeDetector;
use Performant\PluginRollback\DirectoryRollback;
use Performant\PluginRollback\UpdateLog;
use Performant\PluginRollback\Tests\Lab\FailingFilesystem;
use Performant\PluginRollback\Tests\Lab\Fixtures;
use WP_Error;
use WP_UnitTestCase;

/**
 * Covers DirectoryRollback. plugins_api is answered by its filter; the zip is served through upgrader_pre_download.
 */
class DirectoryRollbackTest extends WP_UnitTestCase {

	const URL = 'https://downloads.wordpress.org/plugin/dr-plugin.1.0.zip';

	/**
	 * Fixtures.
	 *
	 * @var Fixtures
	 */
	private Fixtures $fixtures;

	/**
	 * What the download filter serves: a zip path, a WP_Error, or null for a counted pass-through.
	 *
	 * @var mixed
	 */
	public static $served;

	/**
	 * Versions plugins_api lists.
	 *
	 * @var array<string,string>
	 */
	public static array $listed = array();

	/**
	 * Calls to plugins_api and to the download step.
	 *
	 * @var array{api: int, download: int}
	 */
	public static array $calls = array(
		'api'      => 0,
		'download' => 0,
	);

	/**
	 * Failing filesystem in use, if any.
	 *
	 * @var FailingFilesystem|null
	 */
	private ?FailingFilesystem $fs = null;

	public function set_up() {
		parent::set_up();
		$this->fixtures = new Fixtures();
		self::$served   = null;
		self::$listed   = array( '1.0' => self::URL );
		self::$calls    = array(
			'api'      => 0,
			'download' => 0,
		);
		delete_option( 'perfrollback_log' );
		add_filter( 'plugins_api', array( self::class, 'api' ), 10, 2 );
		add_filter( 'upgrader_pre_download', array( self::class, 'download' ), 10, 1 );
		add_filter( 'filesystem_method', fn() => 'direct' ); // As root, WordPress would pick FTP.
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		is_multisite() && grant_super_admin( $admin ); // Only a super admin updates plugins there.
		wp_set_current_user( $admin );
	}

	public function tear_down() {
		if ( $this->fs ) {
			$this->fs->restore();
		}
		$this->fixtures->cleanup();
		delete_site_transient( 'update_plugins' );
		delete_option( 'perfrollback_log' );
		parent::tear_down();
	}

	/**
	 * Filter callback: answers plugins_api.
	 *
	 * @param mixed  $result Result so far.
	 * @param string $action Action.
	 */
	public static function api( $result, $action ) {
		if ( 'plugin_information' !== $action ) {
			return $result;
		}
		++self::$calls['api'];
		return (object) array( 'versions' => self::$listed );
	}

	/**
	 * Filter callback: serves the fixture zip (a copy, as unpacking deletes the file).
	 *
	 * @param mixed $reply Reply so far.
	 */
	public static function download( $reply ) {
		++self::$calls['download'];
		if ( is_string( self::$served ) ) {
			$copy = wp_tempnam( 'perfrb-dr.zip' );
			copy( self::$served, $copy );
			return $copy;
		}
		return self::$served ?? $reply;
	}

	/**
	 * Install version 2.0 of dr-plugin as a directory plugin, active, with core's record of it.
	 *
	 * @param string $slug Folder.
	 * @return string Basename.
	 */
	private function install( string $slug = 'dr-plugin' ): string {
		$base = $this->fixtures->install_plugin( $slug, '2.0' );
		set_site_transient(
			'update_plugins',
			(object) array(
				'response'  => array(),
				'no_update' => array(
					$base => (object) array(
						'id'   => 'w.org/plugins/' . $slug,
						'slug' => $slug,
					),
				),
			)
		);
		update_option( 'active_plugins', array( $base ) );
		return $base;
	}

	/**
	 * A hash of every file in the installed folder.
	 *
	 * @param string $slug Folder.
	 */
	private function snapshot( string $slug ): string {
		$out = array();
		foreach ( (array) glob( WP_PLUGIN_DIR . '/' . $slug . '/*' ) as $file ) {
			$out[ basename( $file ) ] = md5_file( $file );
		}
		ksort( $out );
		return wp_json_encode( $out );
	}

	/**
	 * Leftovers of a rollback: temporary siblings and the unpacked working folders.
	 *
	 * @return list<string>
	 */
	private function leftovers(): array {
		$found = (array) glob( WP_PLUGIN_DIR . '/.perfrollback-*' );
		foreach ( (array) glob( WP_CONTENT_DIR . '/upgrade/*' ) as $path ) {
			if ( 'index.php' !== basename( $path ) ) {
				$found[] = $path;
			}
		}
		return $found;
	}

	public function test_no_confirm_requests_nothing() {
		$base   = $this->install();
		$result = ( new DirectoryRollback() )->rollback( $base, '1.0', false );
		$this->assertFalse( $result['ok'] );
		$this->assertSame( 'confirm_required', $result['code'] );
		$this->assertSame( array( 'api' => 0, 'download' => 0 ), self::$calls ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
	}

	public function test_listed_earlier_version_installs() {
		$base         = $this->install();
		self::$served = $this->fixtures->plugin_zip( 'dr-plugin', '1.0' );
		$copy         = ( new \Performant\PluginRollback\CopyStore() )->path( 'plugin', $base );
		wp_mkdir_p( $copy );
		file_put_contents( $copy . '/keep.txt', 'x' ); // phpcs:ignore WordPress.WP.AlternativeFunctions

		$result = ( new DirectoryRollback() )->rollback( $base, '1.0', true );

		$this->assertTrue( $result['ok'], $result['reason'] );
		$this->assertSame( '1.0', \Performant\PluginRollback\Versions::plugin( WP_PLUGIN_DIR . '/' . $base ) );
		$this->assertContains( $base, get_option( 'active_plugins' ) );
		$this->assertFileExists( $copy . '/keep.txt' );
		$rows = ( new UpdateLog() )->newest();
		$row  = $rows[0];
		$this->assertSame( max( array_column( $rows, 'id' ) ), $row['id'] );
		$this->assertSame( 'restore', $row['event'] );
		$this->assertSame( 'directory', $row['source'] );
		$this->assertSame( '2.0', $row['from'] );
		$this->assertSame( '1.0', $row['to'] );
		$this->assertSame( array(), $this->leftovers() );
		( new \Performant\PluginRollback\CopyStore() )->remove( 'plugin', $base );
	}

	/**
	 * The failure cases.
	 *
	 * @return array<string,array{0: string, 1: string}>
	 */
	public function failures(): array {
		return array(
			'download error' => array( 'download', 'step-download' ),
			'unpack error'   => array( 'garbage', 'step-unpack' ),
			'wrong version'  => array( 'wrong', 'step-check' ),
			'missing main'   => array( 'other', 'step-check' ),
			'failing rename' => array( 'rename', 'step-rename-current' ),
		);
	}

	/**
	 * A failure leaves the installed folder byte-identical and no temporary folder.
	 *
	 * @dataProvider failures
	 *
	 * @param string $kind Case.
	 * @param string $code Expected code.
	 */
	public function test_failure_leaves_installed_folder_alone( string $kind, string $code ) {
		$base = $this->install();
		$ok   = $this->fixtures->plugin_zip( 'dr-plugin', '1.0' );
		switch ( $kind ) {
			case 'download':
				self::$served = new WP_Error( 'down', 'No.' );
				break;
			case 'garbage':
				self::$served = wp_tempnam( 'perfrb-garbage' );
				file_put_contents( self::$served, 'not a zip' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
				break;
			case 'wrong':
				self::$served = $this->fixtures->plugin_zip( 'dr-plugin', '1.5' );
				break;
			case 'other':
				self::$served = $this->fixtures->plugin_zip( 'dr-other', '1.0' );
				break;
			default:
				self::$served = $ok;
				$this->fs     = ( new FailingFilesystem() )->fail_on( 'move', 1 )->install();
		}
		$before = $this->snapshot( 'dr-plugin' );

		$result = ( new DirectoryRollback() )->rollback( $base, '1.0', true );

		$this->assertFalse( $result['ok'] );
		$this->assertSame( $code, $result['code'] );
		$this->assertSame( $code, $result['step'] );
		$this->assertSame( $before, $this->snapshot( 'dr-plugin' ) );
		$this->assertSame( array(), $this->leftovers() );
		$this->assertSame( array(), ( new UpdateLog() )->newest() );
	}

	public function test_unlisted_version_is_refused_before_download() {
		$base   = $this->install();
		$result = ( new DirectoryRollback() )->rollback( $base, '0.5', true );
		$this->assertSame( 'version_not_listed', $result['code'] );
		$this->assertSame( 0, self::$calls['download'] );
	}

	public function test_theme_and_non_directory_plugin_are_refused_before_download() {
		$theme = ( new DirectoryRollback() )->rollback( 'twentytwentyfour', '1.0', true );
		$this->assertFalse( $theme['ok'] );
		$base = $this->fixtures->install_plugin( 'dr-plugin', '2.0' ); // No record from WordPress.org.
		$plug = ( new DirectoryRollback() )->rollback( $base, '1.0', true );
		$this->assertSame( 'not_directory', $plug['code'] );
		$this->assertSame( 0, self::$calls['download'] );
	}

	public function test_a_user_without_the_capability_is_refused() {
		$base = $this->install();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$result = ( new DirectoryRollback() )->rollback( $base, '1.0', true );
		$this->assertSame( 'forbidden', $result['code'] );
		$this->assertSame( 0, self::$calls['api'] );
	}

	/**
	 * Restores off. With file changes off, core removes update_plugins, so the capability check refuses first;
	 * a filesystem WordPress can't write directly reaches FilesystemCheck.
	 *
	 * @return array<string,array{0: string, 1: string}>
	 */
	public function restores_off(): array {
		return array(
			'file changes off' => array( 'file-mods', 'forbidden' ),
			'not direct'       => array( 'ftpext', 'not-direct' ),
		);
	}

	/**
	 * With restores off, a confirmed rollback is refused before any request, and nothing on disk changes.
	 *
	 * @dataProvider restores_off
	 *
	 * @param string $setup Which restores-off condition to simulate.
	 * @param string $code  Expected refusal code.
	 */
	public function test_restores_off_refuses_before_any_request( string $setup, string $code ) {
		$base = $this->install();
		if ( 'file-mods' === $setup ) {
			add_filter( 'file_mod_allowed', '__return_false' ); // What DISALLOW_FILE_MODS does.
		} else {
			remove_all_filters( 'filesystem_method' );
			add_filter( 'filesystem_method', fn() => 'ftpext' );
		}
		self::$served = $this->fixtures->plugin_zip( 'dr-plugin', '1.0' );
		$before       = $this->snapshot( 'dr-plugin' );

		$result = ( new DirectoryRollback() )->rollback( $base, '1.0', true );

		$this->assertFalse( $result['ok'] );
		$this->assertSame( $code, $result['code'] );
		$this->assertNotSame( '', $result['reason'] );
		$this->assertArrayNotHasKey( 'step', $result );
		$this->assertSame( array( 'api' => 0, 'download' => 0 ), self::$calls ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
		$this->assertSame( $before, $this->snapshot( 'dr-plugin' ) );
		$this->assertSame( array(), ( new UpdateLog() )->newest() );
	}

	public function test_a_foreign_host_in_the_list_is_never_requested() {
		$base                = $this->install();
		self::$listed['1.0'] = 'https://example.com/plugin/dr-plugin.1.0.zip';
		$result              = ( new DirectoryRollback() )->rollback( $base, '1.0', true );
		$this->assertSame( 'version_not_listed', $result['code'] );
		$this->assertSame( 0, self::$calls['download'] );
	}

	public function test_change_detector_adds_nothing_after_a_rollback() {
		$base         = $this->install();
		self::$served = $this->fixtures->plugin_zip( 'dr-plugin', '1.0' );
		$this->assertTrue( ( new DirectoryRollback() )->rollback( $base, '1.0', true )['ok'] );
		$this->assertSame( 0, ( new ChangeDetector() )->detect() );
	}

	public function test_at_most_two_queries_of_our_own() {
		$base         = $this->install();
		self::$served = $this->fixtures->plugin_zip( 'dr-plugin', '1.0' );
		$rollback     = new DirectoryRollback();
		get_plugins(); // Warm what core caches.
		( new \Performant\PluginRollback\CopyStore() )->path( 'plugin', $base ); // The copy folder's key is made once, on first use.
		$queries = array();
		$spy     = static function ( $sql ) use ( &$queries ) {
			$queries[] = $sql;
			return $sql;
		};
		add_filter( 'query', $spy );
		$rollback->rollback( $base, '1.0', true );
		remove_filter( 'query', $spy );
		$ours = array_filter( $queries, static fn( string $sql ): bool => false !== strpos( $sql, 'perfrollback_' ) );
		$this->assertLessThanOrEqual( 2, count( $ours ), implode( "\n", $ours ) );
	}
}
