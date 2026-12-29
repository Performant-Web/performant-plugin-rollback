<?php
/**
 * DirectoryVersions: which plugins can go back to a WordPress.org version, and which versions (SPEC F10).
 *
 * @package Performant\PluginRollback
 */

namespace Performant\PluginRollback\Tests;

use Performant\PluginRollback\DirectoryVersions;
use Performant\PluginRollback\FilesystemCheck;
use Performant\PluginRollback\Tests\Lab\Fixtures;
use WP_Error;
use WP_UnitTestCase;

/**
 * Covers DirectoryVersions.
 */
class DirectoryVersionsTest extends WP_UnitTestCase {

	const BASE = 'https://downloads.wordpress.org/plugin/';

	/**
	 * Fixtures.
	 *
	 * @var Fixtures
	 */
	private Fixtures $fixtures;

	/**
	 * What the plugins_api filter answers.
	 *
	 * @var mixed
	 */
	public static $answer;

	/**
	 * How many times plugins_api was asked.
	 *
	 * @var int
	 */
	public static int $api_calls = 0;

	/**
	 * Outside requests reached.
	 *
	 * @var int
	 */
	public static int $http_calls = 0;

	public function set_up() {
		parent::set_up();
		$this->fixtures   = new Fixtures();
		self::$answer     = null;
		self::$api_calls  = 0;
		self::$http_calls = 0;
		add_filter( 'plugins_api', array( self::class, 'answer' ), 10, 3 );
		add_filter( 'pre_http_request', array( self::class, 'http' ) );
		add_filter( 'filesystem_method', array( self::class, 'direct' ) );
	}

	public function tear_down() {
		$this->fixtures->cleanup();
		delete_site_transient( 'update_plugins' );
		parent::tear_down();
	}

	/**
	 * Filter callback: answers plugins_api.
	 *
	 * @param mixed  $result Result so far.
	 * @param string $action Action.
	 */
	public static function answer( $result, $action ) {
		if ( 'plugin_information' === $action ) {
			++self::$api_calls;
			return self::$answer;
		}
		return $result;
	}

	/**
	 * Filter callback: any outside request is a failure.
	 */
	public static function http() {
		++self::$http_calls;
		return new WP_Error( 'blocked', 'No outside request in this test.' );
	}

	/**
	 * Filter callback: the direct method.
	 */
	public static function direct(): string {
		return 'direct';
	}

	/**
	 * Install a plugin and give core a record of it.
	 *
	 * @param string $slug  Folder or .php file.
	 * @param string $id    The record's id; '' for no record.
	 * @param string $extra Extra header lines.
	 * @return string Basename.
	 */
	private function install( string $slug, string $id = 'w.org/plugins/', string $extra = '' ): string {
		$base = $this->fixtures->install_plugin( $slug, '2.0' );
		if ( '' !== $extra ) {
			$file = WP_PLUGIN_DIR . '/' . $base;
			file_put_contents( $file, str_replace( ' * Version: 2.0', " * Version: 2.0\n * $extra", (string) file_get_contents( $file ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			wp_clean_plugins_cache();
		}
		if ( '' !== $id ) {
			set_site_transient(
				'update_plugins',
				(object) array(
					'response'  => array(),
					'no_update' => array(
						$base => (object) array(
							'id'   => $id . ( 'w.org/plugins/' === $id ? $slug : '' ),
							'slug' => $slug,
						),
					),
				)
			);
		}
		return $base;
	}

	/**
	 * A plugins_api answer.
	 *
	 * @param array<string,string> $versions Version => link.
	 */
	private function listed( array $versions ): void {
		self::$answer = (object) array( 'versions' => $versions );
	}

	public function test_lists_earlier_versions_newest_first() {
		$base = $this->install( 'dv-plugin' );
		$this->listed(
			array(
				'1.0'   => self::BASE . 'dv-plugin.1.0.zip',
				'1.5'   => self::BASE . 'dv-plugin.1.5.zip',
				'2.0'   => self::BASE . 'dv-plugin.2.0.zip',
				'2.1'   => self::BASE . 'dv-plugin.2.1.zip',
				'trunk' => self::BASE . 'dv-plugin.zip',
			)
		);
		$result = ( new DirectoryVersions() )->versions( $base );
		$this->assertTrue( $result['ok'] );
		$this->assertSame( '2.0', $result['installed'] );
		$this->assertSame( array( '1.5', '1.0' ), array_column( $result['versions'], 'version' ) );
		$this->assertSame( 0, self::$http_calls );
	}

	public function test_bad_links_are_left_out() {
		$base = $this->install( 'dv-plugin' );
		$this->listed(
			array(
				'1.1' => 'https://evil.example/plugin/dv-plugin.1.1.zip',
				'1.2' => 'http://downloads.wordpress.org/plugin/dv-plugin.1.2.zip',
				'1.3' => 'https://downloads.wordpress.org/other/dv-plugin.1.3.zip',
				'1.4' => 'https://downloads.wordpress.org.evil.example/plugin/x.zip',
				'1.0' => self::BASE . 'dv-plugin.1.0.zip',
			)
		);
		$result = ( new DirectoryVersions() )->versions( $base );
		$this->assertSame( array( '1.0' ), array_column( $result['versions'], 'version' ) );
	}

	/**
	 * Assert a refusal that never reaches plugins_api.
	 *
	 * @param string $base Basename.
	 * @param string $code Expected code.
	 */
	private function assert_refused( string $base, string $code ): void {
		$this->listed( array( '1.0' => self::BASE . 'x.1.0.zip' ) );
		$subject = new DirectoryVersions();
		$this->assertSame( $code, $subject->eligible( $base )['code'] );
		$result = $subject->versions( $base );
		$this->assertFalse( $result['ok'] );
		$this->assertSame( $code, $result['code'] );
		$this->assertSame( array(), $result['versions'] );
		$this->assertSame( 0, self::$api_calls );
		$this->assertSame( 0, self::$http_calls );
	}

	public function test_no_update_record() {
		$this->assert_refused( $this->install( 'dv-plugin', '' ), 'not_directory' );
	}

	public function test_record_not_from_the_directory() {
		$this->assert_refused( $this->install( 'dv-plugin', 'example.com/dv-plugin' ), 'not_directory' );
	}

	public function test_foreign_update_uri() {
		$this->assert_refused( $this->install( 'dv-plugin', 'w.org/plugins/', 'Update URI: https://example.com/dv' ), 'not_directory' );
	}

	public function test_directory_update_uri_is_fine() {
		$base = $this->install( 'dv-plugin', 'w.org/plugins/', 'Update URI: https://wordpress.org/plugins/dv-plugin/' );
		$this->assertTrue( ( new DirectoryVersions() )->eligible( $base )['ok'] );
	}

	public function test_single_file_plugin() {
		$this->assert_refused( $this->install( 'dv-single.php' ), 'single_file' );
	}

	public function test_this_plugin() {
		$this->assert_refused( plugin_basename( PERFROLLBACK_FILE ), 'self' );
	}

	public function test_theme_stylesheet_is_not_installed() {
		$this->assert_refused( 'twentytwentyfour/style.css', 'not_installed' );
	}

	public function test_file_mods_disallowed() {
		$base = $this->install( 'dv-plugin' );
		add_filter( 'file_mod_allowed', '__return_false' );
		$this->assert_refused( $base, 'file-mods-disallowed' );
	}

	public function test_api_error() {
		$base         = $this->install( 'dv-plugin' );
		self::$answer = new WP_Error( 'api', 'Boom' );
		$result       = ( new DirectoryVersions() )->versions( $base );
		$this->assertFalse( $result['ok'] );
		$this->assertSame( 'directory_unavailable', $result['code'] );
		$this->assertStringContainsString( 'Boom', $result['reason'] );
	}

	public function test_nothing_earlier_is_ok_and_empty() {
		$base = $this->install( 'dv-plugin' );
		$this->listed( array( '2.0' => self::BASE . 'dv-plugin.2.0.zip' ) );
		$result = ( new DirectoryVersions() )->versions( $base );
		$this->assertTrue( $result['ok'] );
		$this->assertSame( array(), $result['versions'] );
	}

	public function test_eligible_makes_no_request() {
		$base   = $this->install( 'dv-plugin' );
		$result = ( new DirectoryVersions( new FilesystemCheck() ) )->eligible( $base );
		$this->assertTrue( $result['ok'] );
		$this->assertSame( 'dv-plugin', $result['slug'] );
		$this->assertSame( 0, self::$api_calls );
		$this->assertSame( 0, self::$http_calls );
	}
}
