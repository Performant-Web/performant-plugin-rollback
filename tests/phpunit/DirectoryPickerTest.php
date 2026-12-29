<?php
/**
 * DirectoryPicker: the section and the version-list page (SPEC F10, flow 10).
 *
 * @package Performant\PluginRollback
 */

namespace Performant\PluginRollback\Tests;

use Performant\PluginRollback\Admin\RollbackScreen;
use Performant\PluginRollback\Tests\Lab\Fixtures;
use WP_Error;
use WP_UnitTestCase;

/**
 * The plain screen asks nothing; only the version-list page calls plugins_api.
 */
class DirectoryPickerTest extends WP_UnitTestCase {

	/**
	 * Fixtures.
	 *
	 * @var Fixtures
	 */
	private Fixtures $fixtures;

	/**
	 * What plugins_api returns: a list of versions, or a WP_Error.
	 *
	 * @var mixed
	 */
	public static $listed = array();

	/**
	 * Calls to plugins_api and to any outside request.
	 *
	 * @var array{api: int, http: int}
	 */
	public static array $calls = array(
		'api'  => 0,
		'http' => 0,
	);

	/**
	 * Core's w.org records, by basename.
	 *
	 * @var array<string, object>
	 */
	private array $known = array();

	public function set_up() {
		parent::set_up();
		$this->fixtures = new Fixtures();
		self::$listed   = array(
			'1.0' => 'https://downloads.wordpress.org/plugin/dp-zeta.1.0.zip',
			'1.1' => 'https://downloads.wordpress.org/plugin/dp-zeta.1.1.zip',
			'2.0' => 'https://downloads.wordpress.org/plugin/dp-zeta.2.0.zip',
		);
		self::$calls    = array(
			'api'  => 0,
			'http' => 0,
		);
		delete_option( 'perfrollback_log' );
		add_filter( 'plugins_api', array( self::class, 'api' ), 10, 2 );
		add_filter( 'pre_http_request', array( self::class, 'http' ), 10, 1 );
		add_filter( 'filesystem_method', fn() => 'direct' );
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		is_multisite() && grant_super_admin( $admin );
		wp_set_current_user( $admin );
	}

	public function tear_down() {
		$_GET = array();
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
	public static function api( $result, $action ) {
		if ( 'plugin_information' !== $action ) {
			return $result;
		}
		++self::$calls['api'];
		return is_wp_error( self::$listed ) ? self::$listed : (object) array( 'versions' => self::$listed );
	}

	/**
	 * Filter callback: counts outside requests and refuses them.
	 *
	 * @param mixed $pre Pre-empted response.
	 */
	public static function http( $pre ) {
		++self::$calls['http'];
		return new WP_Error( 'blocked', 'blocked' );
	}

	/**
	 * Install a plugin and give core a w.org record of it.
	 *
	 * @param string $slug    Folder.
	 * @param string $version Version.
	 * @param bool   $record  Whether core knows it from w.org.
	 * @return string Basename.
	 */
	private function install( string $slug, string $version, bool $record = true ): string {
		$base = $this->fixtures->install_plugin( $slug, $version );
		if ( $record ) {
			$this->known[ $base ] = (object) array(
				'id'   => 'w.org/plugins/' . $slug,
				'slug' => $slug,
			);
		}
		set_site_transient(
			'update_plugins',
			(object) array(
				'response'  => array(),
				'no_update' => $this->known,
			)
		);
		return $base;
	}

	/**
	 * Render the screen for a request.
	 *
	 * @param array<string, string> $get Query.
	 */
	private function screen( array $get = array() ): string {
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_GET                      = array_merge( array( 'page' => RollbackScreen::SLUG ), $get );
		ob_start();
		( new RollbackScreen() )->render();
		return (string) ob_get_clean();
	}

	public function test_plain_screen_lists_only_eligible_plugins_by_name_and_asks_nothing() {
		$this->install( 'dp-zeta', '2.0' );
		$this->install( 'dp-alpha', '2.0' );
		$this->install( 'dp-premium', '2.0', false );
		$html = $this->screen();
		$this->assertStringContainsString( 'Roll back to an earlier WordPress.org version', $html );
		$this->assertStringContainsString( 'Show earlier versions', $html );
		$this->assertStringContainsString( 'value="dp-zeta/dp-zeta.php"', $html );
		$this->assertStringNotContainsString( 'dp-premium/dp-premium.php', $html );
		$this->assertLessThan( strpos( $html, 'dp-zeta/dp-zeta.php' ), strpos( $html, 'dp-alpha/dp-alpha.php' ) );
		$this->assertSame( array( 'api' => 0, 'http' => 0 ), self::$calls ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
	}

	public function test_no_eligible_plugin_says_so() {
		$this->install( 'dp-premium', '2.0', false );
		$this->assertStringContainsString( 'No plugin here is from the WordPress.org directory', $this->screen() );
	}

	public function test_section_is_absent_without_update_plugins() {
		$this->install( 'dp-zeta', '2.0' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertStringNotContainsString( 'Roll back to an earlier WordPress.org version', $this->screen() );
	}

	public function test_version_list_shows_versions_newest_first() {
		$base = $this->install( 'dp-zeta', '2.0' );
		$html = $this->screen(
			array(
				'action' => 'versions',
				'plugin' => $base,
			)
		);
		$this->assertSame( 1, self::$calls['api'] );
		$this->assertStringContainsString( 'Installed version: 2.0', $html );
		$this->assertLessThan( strpos( $html, 'value="1.0"' ), strpos( $html, 'value="1.1"' ) );
		$this->assertStringNotContainsString( 'value="2.0"', $html );
		$this->assertStringContainsString( 'confirm-version', $html );
	}

	public function test_version_list_with_nothing_earlier() {
		$base = $this->install( 'dp-zeta', '1.0' );
		$html = $this->screen(
			array(
				'action' => 'versions',
				'plugin' => $base,
			)
		);
		$this->assertStringContainsString( 'WordPress.org lists no version of this plugin earlier than 1.0.', $html );
	}

	public function test_version_list_shows_a_refusal() {
		self::$listed = new WP_Error( 'down', 'Timed out' );
		$base         = $this->install( 'dp-zeta', '2.0' );
		$html         = $this->screen(
			array(
				'action' => 'versions',
				'plugin' => $base,
			)
		);
		$this->assertStringContainsString( 'WordPress.org could not be reached', $html );
		$this->assertStringContainsString( 'Back to the update log', $html );
	}

	public function test_section_shows_the_reason_when_restores_are_off() {
		$this->install( 'dp-zeta', '2.0' );
		add_filter( 'filesystem_method', fn() => 'ftpext' );
		$html = $this->screen();
		$this->assertStringContainsString( 'Roll back to an earlier WordPress.org version', $html );
		$this->assertStringContainsString( 'it uses ftpext', $html );
		$this->assertStringNotContainsString( 'perfrollback-directory-plugin', $html );
		$this->assertSame( array( 'api' => 0, 'http' => 0 ), self::$calls ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
	}

	public function test_version_list_refuses_before_asking_when_restores_are_off() {
		$base = $this->install( 'dp-zeta', '2.0' );
		add_filter( 'filesystem_method', fn() => 'ftpext' );
		$html = $this->screen(
			array(
				'action' => 'versions',
				'plugin' => $base,
			)
		);
		$this->assertStringContainsString( 'it uses ftpext', $html );
		$this->assertStringContainsString( 'Back to the update log', $html );
		$this->assertStringNotContainsString( 'value="1.0"', $html );
		$this->assertSame( array( 'api' => 0, 'http' => 0 ), self::$calls ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
	}
}
