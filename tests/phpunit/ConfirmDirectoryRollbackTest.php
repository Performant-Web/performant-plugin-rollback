<?php
/**
 * ConfirmDirectoryRollback: the warning, Confirm and the result (SPEC F10, §6.2, flow 10).
 *
 * @package Performant\PluginRollback
 */

namespace Performant\PluginRollback\Tests;

use Performant\PluginRollback\Admin\ConfirmDirectoryRollback;
use Performant\PluginRollback\Admin\RollbackScreen;
use Performant\PluginRollback\Versions;
use Performant\PluginRollback\Tests\Lab\Fixtures;
use WP_UnitTestCase;

/**
 * Same stand-ins as DirectoryRollbackTest: plugins_api by filter, the zip through upgrader_pre_download.
 */
class ConfirmDirectoryRollbackTest extends WP_UnitTestCase {

	/**
	 * Fixtures.
	 *
	 * @var Fixtures
	 */
	private Fixtures $fixtures;

	/**
	 * Zip the download filter serves.
	 *
	 * @var string
	 */
	public static string $zip = '';

	/**
	 * Calls to plugins_api and to the download step.
	 *
	 * @var array{api: int, download: int}
	 */
	public static array $calls = array(
		'api'      => 0,
		'download' => 0,
	);

	public function set_up() {
		parent::set_up();
		$this->fixtures = new Fixtures();
		self::$zip      = '';
		self::$calls    = array(
			'api'      => 0,
			'download' => 0,
		);
		delete_option( 'perfrollback_log' );
		add_filter( 'plugins_api', array( self::class, 'api' ), 10, 2 );
		add_filter( 'upgrader_pre_download', array( self::class, 'download' ), 10, 1 );
		add_filter( 'filesystem_method', fn() => 'direct' );
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		is_multisite() && grant_super_admin( $admin );
		wp_set_current_user( $admin );
	}

	public function tear_down() {
		$_GET                      = array();
		$_POST                     = array();
		$_REQUEST                  = array();
		$_SERVER['REQUEST_METHOD'] = 'GET';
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
		return (object) array( 'versions' => array( '1.0' => 'https://downloads.wordpress.org/plugin/dc-plugin.1.0.zip' ) );
	}

	/**
	 * Filter callback: serves a copy of the fixture zip.
	 *
	 * @param mixed $reply Reply so far.
	 */
	public static function download( $reply ) {
		++self::$calls['download'];
		$copy = wp_tempnam( 'perfrb-dc.zip' );
		copy( self::$zip, $copy );
		return $copy;
	}

	/**
	 * Install dc-plugin 2.0 as a directory plugin.
	 *
	 * @return string Basename.
	 */
	private function install(): string {
		$base = $this->fixtures->install_plugin( 'dc-plugin', '2.0' );
		set_site_transient(
			'update_plugins',
			(object) array(
				'response'  => array(),
				'no_update' => array(
					$base => (object) array(
						'id'   => 'w.org/plugins/dc-plugin',
						'slug' => 'dc-plugin',
					),
				),
			)
		);
		update_option( 'active_plugins', array( $base ) );
		self::$zip = $this->fixtures->plugin_zip( 'dc-plugin', '1.0' );
		return $base;
	}

	/**
	 * Run a request through the screen.
	 *
	 * @param string                $method Method.
	 * @param array<string, string> $params Query or body.
	 */
	private function request( string $method, array $params ): string {
		// phpcs:disable WordPress.Security.NonceVerification -- A test harness building a request.
		$_SERVER['REQUEST_METHOD'] = $method;
		if ( 'POST' === $method ) {
			$_POST = $params;
			$_GET  = array( 'page' => RollbackScreen::SLUG );
		} else {
			$_GET = array_merge( array( 'page' => RollbackScreen::SLUG ), $params );
		}
		$_REQUEST = array_merge( $_GET, $_POST );
		$screen   = new RollbackScreen();
		$screen->on_load();
		ob_start();
		$screen->render();
		return (string) ob_get_clean();
		// phpcs:enable WordPress.Security.NonceVerification
	}

	/**
	 * POST fields for a Confirm.
	 *
	 * @param string $base  Basename.
	 * @param string $nonce Nonce override.
	 */
	private function fields( string $base, string $nonce = '' ): array {
		return array(
			'directory_plugin'  => $base,
			'directory_version' => '1.0',
			'confirm'           => '1',
			'_wpnonce'          => '' !== $nonce ? $nonce : wp_create_nonce( ConfirmDirectoryRollback::nonce_action( $base, '1.0' ) ),
		);
	}

	public function test_confirm_page_warns_and_changes_nothing() {
		$base = $this->install();
		$html = $this->request(
			'GET',
			array(
				'action'  => 'confirm-version',
				'plugin'  => $base,
				'version' => '1.0',
			)
		);
		$this->assertStringContainsString( 'Database changes made by the newer version are not undone.', $html );
		$this->assertStringContainsString( 'The chosen version is downloaded from WordPress.org when you click Confirm.', $html );
		$this->assertSame( '2.0', Versions::plugin( WP_PLUGIN_DIR . '/' . $base ) );
		$this->assertSame( array( 'api' => 0, 'download' => 0 ), self::$calls ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
	}

	public function test_post_without_capability_is_refused_before_any_request() {
		$base = $this->install();
		$post = $this->fields( $base );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		try {
			$this->request( 'POST', $post );
			$this->fail( 'Expected wp_die.' );
		} catch ( \WPDieException $e ) {
			$this->assertSame( 403, $e->getCode() );
		}
		$this->assertSame( array( 'api' => 0, 'download' => 0 ), self::$calls ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
	}

	public function test_post_with_a_bad_nonce_is_refused_before_any_request() {
		$base = $this->install();
		$this->expectException( \WPDieException::class );
		try {
			$this->request( 'POST', $this->fields( $base, 'bad' ) );
		} finally {
			$this->assertSame( array( 'api' => 0, 'download' => 0 ), self::$calls ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
		}
	}

	public function test_good_post_rolls_back_and_shows_the_notice() {
		$base = $this->install();
		$html = $this->request( 'POST', $this->fields( $base ) );
		$this->assertSame( '1.0', Versions::plugin( WP_PLUGIN_DIR . '/' . $base ) );
		$this->assertStringContainsString( 'notice-success', $html );
		$this->assertStringContainsString( 'is now version 1.0.', $html );
		$this->assertStringContainsString( 'Restored from WordPress.org', $html );
	}
}
