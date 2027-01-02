<?php
/**
 * Permissions: every entry point, by role and item type, and nothing hooked on multisite (SPEC §12, §11, flow 7, P11).
 *
 * @package Performant\PluginRollback
 */

namespace Performant\PluginRollback\Tests;

use Performant\PluginRollback\Admin\ConfirmRestore;
use Performant\PluginRollback\Admin\RollbackScreen;
use Performant\PluginRollback\Copier;
use Performant\PluginRollback\CopyStore;
use Performant\PluginRollback\Plugin;
use Performant\PluginRollback\UpdateLog;
use Performant\PluginRollback\UpdateWatcher;
use Performant\PluginRollback\Tests\Lab\Fixtures;
use Performant\PluginRollback\Tests\Lab\Updates;
use ReflectionFunction;
use ReflectionMethod;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * A plugin and a theme are each updated from 1.0 to 1.1. Each entry point is tried as each user and each item type.
 * Refused requests must leave both items at 1.1.
 */
class PermissionsTest extends WP_UnitTestCase {

	const NS     = '/performant-plugin-rollback/v1';
	const THEME  = 'perfrb-fixture-theme';
	const PLUGIN = 'perfrb-one';

	/**
	 * Users: role (null for logged out), may see the screen (edit_others_posts), may restore a plugin, may restore a theme.
	 * The last two roles are test roles holding one update capability each, as flow 7 sets it per type.
	 */
	const USERS = array(
		'administrator' => array( 'administrator', true, true, true ),
		'editor'        => array( 'editor', true, false, false ),
		'author'        => array( 'author', false, false, false ),
		'subscriber'    => array( 'subscriber', false, false, false ),
		'logged out'    => array( null, false, false, false ),
		'plugins only'  => array( 'perfrb_plugins_only', true, true, false ),
		'themes only'   => array( 'perfrb_themes_only', true, false, true ),
	);

	/**
	 * Fixtures.
	 *
	 * @var Fixtures
	 */
	private Fixtures $fixtures;

	/**
	 * Store.
	 *
	 * @var CopyStore
	 */
	private CopyStore $store;

	/**
	 * Watcher.
	 *
	 * @var UpdateWatcher
	 */
	private UpdateWatcher $watcher;

	/**
	 * Plugin basename.
	 *
	 * @var string
	 */
	private string $basename = '';

	public function set_up() {
		parent::set_up();
		// On multisite there is nothing to set up: the multisite test only checks that nothing is hooked.
		if ( is_multisite() ) {
			return;
		}
		add_filter( 'filesystem_method', fn() => 'direct' ); // As root, WordPress would pick FTP.
		$this->fixtures = new Fixtures();
		$this->store    = new CopyStore();
		delete_option( 'perfrollback_log' );
		delete_option( 'perfrollback_pending' );
		$this->watcher = new UpdateWatcher( new Copier( $this->store ), new UpdateLog() );
		$this->watcher->hook();
		$this->basename = $this->fixtures->install_plugin( self::PLUGIN, '1.0' );
		Updates::plugin( $this->basename, $this->fixtures->plugin_zip( self::PLUGIN, '1.1' ) );
		update_option( 'active_plugins', array( $this->basename ) );
		$this->fixtures->install_theme( self::THEME, '1.0' );
		Updates::theme( self::THEME, $this->fixtures->theme_zip( self::THEME, '1.1' ) );
		$this->add_test_roles();
		unset( $GLOBALS['wp_rest_server'] );
		$this->assertInstanceOf( \WP_REST_Server::class, rest_get_server() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		$_GET                      = array();
		$_POST                     = array();
		$_REQUEST                  = array();
		$_SERVER['REQUEST_METHOD'] = 'GET';
		unset( $GLOBALS['wp_rest_server'] );
		if ( isset( $this->watcher ) ) {
			$this->watcher->unhook();
		}
		if ( '' !== $this->basename ) {
			$this->store->remove( 'plugin', $this->basename );
			$this->store->remove( 'theme', self::THEME );
		}
		delete_option( 'perfrollback_log' );
		delete_option( 'perfrollback_pending' );
		if ( isset( $this->fixtures ) ) {
			$this->fixtures->cleanup();
		}
		remove_role( 'perfrb_plugins_only' );
		remove_role( 'perfrb_themes_only' );
		parent::tear_down();
	}

	/**
	 * The two test roles: editors' screen access, plus one update capability each.
	 */
	private function add_test_roles(): void {
		add_role(
			'perfrb_plugins_only',
			'Plugins only (test)',
			array(
				'read'              => true,
				'edit_others_posts' => true,
				'update_plugins'    => true,
			)
		);
		add_role(
			'perfrb_themes_only',
			'Themes only (test)',
			array(
				'read'              => true,
				'edit_others_posts' => true,
				'update_themes'     => true,
			)
		);
	}

	/**
	 * Log in as a user from USERS.
	 *
	 * @param string $key Key in USERS.
	 */
	private function as_user( string $key ): void {
		$role = self::USERS[ $key ][0];
		if ( null === $role ) {
			wp_set_current_user( 0 );
			return;
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
	}

	/**
	 * Whether the user may see the screen, by USERS column (1 screen, 2 plugins, 3 themes).
	 *
	 * @param string $key    Key in USERS.
	 * @param int    $column Column.
	 */
	private static function may( string $key, int $column ): bool {
		return (bool) self::USERS[ $key ][ $column ];
	}

	/**
	 * Column for an item type: plugins or themes.
	 *
	 * @param string $type Item type.
	 */
	private static function item_column( string $type ): int {
		return 'theme' === $type ? 3 : 2;
	}

	/**
	 * Slug of an item of this type: a plugin basename or a theme folder.
	 *
	 * @param string $type Item type.
	 */
	private function slug( string $type ): string {
		return 'theme' === $type ? self::THEME : $this->basename;
	}

	/**
	 * The version an item reads now.
	 *
	 * @param string $type Item type.
	 */
	private function version( string $type ): string {
		if ( 'theme' === $type ) {
			wp_clean_themes_cache();
			return (string) wp_get_theme( self::THEME )->get( 'Version' );
		}
		wp_clean_plugins_cache();
		$source = (string) file_get_contents( WP_PLUGIN_DIR . '/' . self::PLUGIN . '/' . self::PLUGIN . '.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Test read.
		return preg_match( '/Version: (\S+)/', $source, $m ) ? $m[1] : '';
	}

	/**
	 * Both items are at the version they should be, after this item's restore was allowed or refused.
	 *
	 * @param string $type    Item type that was asked for.
	 * @param bool   $allowed Whether the restore should have happened.
	 */
	private function assert_versions( string $type, bool $allowed ): void {
		$this->assertSame( $allowed ? '1.0' : '1.1', $this->version( $type ), "$type version" );
		$other = 'theme' === $type ? 'plugin' : 'theme';
		$this->assertSame( '1.1', $this->version( $other ), "$other version must not change" );
	}

	/**
	 * Run a callback and return what it printed, or null if WordPress refused with wp_die().
	 *
	 * @param callable $run Callback.
	 */
	private function attempt( callable $run ): ?string {
		ob_start();
		try {
			$run();
			return (string) ob_get_clean();
		} catch ( \WPDieException $e ) {
			ob_end_clean();
			return null;
		}
	}

	/**
	 * GET the screen's confirm page for this item.
	 *
	 * @param string $type Item type.
	 */
	private function confirm_page( string $type ): ?string {
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_GET                      = array(
			'page'   => RollbackScreen::SLUG,
			'action' => 'confirm',
			'type'   => $type,
			'slug'   => $this->slug( $type ),
		);
		return $this->attempt( static fn() => ( new RollbackScreen() )->render() );
	}

	/**
	 * POST a confirmed restore of this item, with a valid nonce for it.
	 *
	 * @param string $type Item type.
	 */
	private function confirm_post( string $type ): ?string {
		$slug                      = $this->slug( $type );
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = array(
			'type'     => $type,
			'slug'     => $slug,
			'confirm'  => '1',
			'_wpnonce' => wp_create_nonce( ConfirmRestore::nonce_action( $type, $slug ) ),
		);
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Test setup: core reads the nonce from $_REQUEST.
		$_REQUEST = $_POST;
		return $this->attempt(
			static function () {
				$screen = new RollbackScreen();
				$screen->on_load();
				$screen->render();
			}
		);
	}

	/**
	 * POST /restore for this item, confirmed.
	 *
	 * @param string $type Item type.
	 */
	private function rest_restore( string $type ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', self::NS . '/restore' );
		$request->set_body_params(
			array(
				'type'    => $type,
				'slug'    => $this->slug( $type ),
				'confirm' => true,
			)
		);
		return rest_do_request( $request );
	}

	/**
	 * GET /log.
	 */
	private function rest_log(): WP_REST_Response {
		return rest_do_request( new WP_REST_Request( 'GET', self::NS . '/log' ) );
	}

	/**
	 * Every user, and both item types, as a data provider.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function cases(): array {
		$cases = array();
		foreach ( array_keys( self::USERS ) as $user ) {
			foreach ( array( 'plugin', 'theme' ) as $type ) {
				$cases[ "$user, $type" ] = array( $user, $type );
			}
		}
		return $cases;
	}

	/**
	 * The screen's menu entry is registered with the screen capability, so each user sees it only if they hold it.
	 */
	public function test_the_menu_entry_needs_the_screen_capability() {
		if ( is_multisite() ) {
			$this->markTestSkipped( 'Single site only: the plugin is not activated on multisite.' );
		}
		global $submenu;
		foreach ( array_keys( self::USERS ) as $user ) {
			$this->as_user( $user );
			$submenu = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			( new RollbackScreen() )->add_menu();
			// WordPress adds the entry only for a user who holds its capability; the entry's capability is the screen's.
			$entries = $submenu['tools.php'] ?? array();
			if ( self::may( $user, 1 ) ) {
				$this->assertSame( RollbackScreen::SLUG, $entries[0][2] ?? '', "menu for $user" );
				$this->assertSame( 'edit_others_posts', $entries[0][1] ?? '', 'menu capability' );
			} else {
				$this->assertSame( array(), $entries, "no menu for $user" );
			}
		}
	}

	/**
	 * The screen lists a Restore link for an item only with that item's capability; without the screen capability it refuses.
	 *
	 * @dataProvider cases
	 * @param string $user User key.
	 * @param string $type Item type.
	 */
	public function test_the_screen_offers_a_restore_link_by_item_type( string $user, string $type ) {
		if ( is_multisite() ) {
			$this->markTestSkipped( 'Single site only: the plugin is not activated on multisite.' );
		}
		$this->as_user( $user );
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_GET                      = array( 'page' => RollbackScreen::SLUG );
		$html                      = $this->attempt( static fn() => ( new RollbackScreen() )->render() );

		if ( ! self::may( $user, 1 ) ) {
			$this->assertNull( $html, 'the screen refuses this user' );
			return;
		}
		$this->assertNotNull( $html );
		preg_match_all( '/href="([^"]*action=confirm[^"]*)"/', $html, $links );
		$offered = array_filter( $links[1], static fn( string $href ) => false !== strpos( $href, 'type=' . $type ) );
		$this->assertSame( self::may( $user, self::item_column( $type ) ) ? 1 : 0, count( $offered ), "$type restore link" );
	}

	/**
	 * The confirm page opens only with the item's capability and the screen's; it changes nothing.
	 *
	 * @dataProvider cases
	 * @param string $user User key.
	 * @param string $type Item type.
	 */
	public function test_the_confirm_page_opens_by_item_type( string $user, string $type ) {
		if ( is_multisite() ) {
			$this->markTestSkipped( 'Single site only: the plugin is not activated on multisite.' );
		}
		$this->as_user( $user );
		$html = $this->confirm_page( $type );

		$allowed = self::may( $user, 1 ) && self::may( $user, self::item_column( $type ) );
		if ( $allowed ) {
			$this->assertNotNull( $html );
			$this->assertStringContainsString( '<form method="post"', $html );
		} else {
			$this->assertNull( $html, 'the confirm page refuses this user' );
		}
		$this->assert_versions( $type, false );
	}

	/**
	 * A confirmed POST restores only with the item's capability. Refused, nothing changes.
	 *
	 * @dataProvider cases
	 * @param string $user User key.
	 * @param string $type Item type.
	 */
	public function test_a_confirmed_post_restores_only_with_the_item_capability( string $user, string $type ) {
		if ( is_multisite() ) {
			$this->markTestSkipped( 'Single site only: the plugin is not activated on multisite.' );
		}
		$this->as_user( $user );
		$allowed = self::may( $user, self::item_column( $type ) );
		$html    = $this->confirm_post( $type );

		if ( $allowed ) {
			$this->assertNotNull( $html );
		} else {
			$this->assertNull( $html, 'the POST is refused' );
		}
		$this->assert_versions( $type, $allowed );
	}

	/**
	 * Every user, once: for routes that do not depend on the item type.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function users(): array {
		return array_map( static fn( string $user ) => array( $user ), array_keys( self::USERS ) );
	}

	/**
	 * GET /log for the screen's capability: 200, 401 logged out, 403 otherwise.
	 *
	 * @dataProvider users
	 * @param string $user User key.
	 */
	public function test_get_log_by_role( string $user ) {
		if ( is_multisite() ) {
			$this->markTestSkipped( 'Single site only: the plugin is not activated on multisite.' );
		}
		$this->as_user( $user );
		$response = $this->rest_log();

		if ( self::may( $user, 1 ) ) {
			$this->assertSame( 200, $response->get_status() );
		} else {
			$this->assertSame( null === self::USERS[ $user ][0] ? 401 : 403, $response->get_status() );
		}
	}

	/**
	 * POST /restore needs the item's update capability. Refused, nothing changes.
	 *
	 * @dataProvider cases
	 * @param string $user User key.
	 * @param string $type Item type.
	 */
	public function test_post_restore_by_item_capability( string $user, string $type ) {
		if ( is_multisite() ) {
			$this->markTestSkipped( 'Single site only: the plugin is not activated on multisite.' );
		}
		$this->as_user( $user );
		$allowed  = self::may( $user, self::item_column( $type ) );
		$response = $this->rest_restore( $type );

		if ( $allowed ) {
			$this->assertSame( 200, $response->get_status() );
		} else {
			$this->assertSame( null === self::USERS[ $user ][0] ? 401 : 403, $response->get_status() );
		}
		$this->assert_versions( $type, $allowed );
	}

	/**
	 * A user with the screen but not the update capability for a type is refused on every entry point for that type.
	 */
	public function test_a_plugins_only_user_is_refused_for_themes() {
		if ( is_multisite() ) {
			$this->markTestSkipped( 'Single site only: the plugin is not activated on multisite.' );
		}
		$this->as_user( 'plugins only' );
		$this->assertNull( $this->confirm_page( 'theme' ) );
		$this->assertNull( $this->confirm_post( 'theme' ) );
		$this->assertSame( 403, $this->rest_restore( 'theme' )->get_status() );
		$this->assert_versions( 'theme', false );
	}

	/**
	 * Positive control: on a single site the plugin hooks its callbacks, so the multisite check below can see them.
	 */
	public function test_on_a_single_site_the_plugin_hooks_its_callbacks() {
		if ( is_multisite() ) {
			$this->markTestSkipped( 'Single site only: the plugin is not activated on multisite.' );
		}
		$this->assertTrue( $this->ours( 'deleted_plugin' ) );
		$this->assertTrue( $this->ours( 'rest_api_init' ) );
	}

	/**
	 * On multisite the plugin boots but hooks nothing: no route, no menu entry, no upgrader or deletion callbacks.
	 */
	public function test_on_multisite_nothing_is_hooked() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite run only.' );
		}
		Plugin::boot();
		foreach ( array( 'admin_menu', 'rest_api_init', 'deleted_plugin', 'deleted_theme', 'upgrader_pre_install', 'upgrader_process_complete', 'pre_auto_update' ) as $hook ) {
			$this->assertFalse( $this->ours( $hook ), "no callback of ours on $hook" );
		}
		unset( $GLOBALS['wp_rest_server'] );
		$this->assertArrayNotHasKey( self::NS . '/log', rest_get_server()->get_routes() );
		$this->assertArrayNotHasKey( self::NS . '/restore', rest_get_server()->get_routes() );
	}

	/**
	 * Whether any callback on this hook is defined in the plugin's src/ folder.
	 *
	 * @param string $hook Hook name.
	 */
	private function ours( string $hook ): bool {
		global $wp_filter;
		if ( empty( $wp_filter[ $hook ] ) ) {
			return false;
		}
		foreach ( $wp_filter[ $hook ]->callbacks as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				if ( $this->defined_in_src( $callback['function'] ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Whether a callable's source file is in the plugin's src/ folder.
	 *
	 * @param callable $callback Callback.
	 */
	private function defined_in_src( $callback ): bool {
		if ( is_array( $callback ) ) {
			$class      = is_object( $callback[0] ) ? get_class( $callback[0] ) : (string) $callback[0];
			$reflection = perfrollback_accessible( new ReflectionMethod( $class, (string) $callback[1] ) );
		} elseif ( is_string( $callback ) && false !== strpos( $callback, '::' ) ) {
			$reflection = perfrollback_accessible( new ReflectionMethod( $callback ) );
		} else {
			$reflection = new ReflectionFunction( $callback );
		}
		return 0 === strpos( (string) $reflection->getFileName(), dirname( __DIR__, 2 ) . '/src/' );
	}
}
