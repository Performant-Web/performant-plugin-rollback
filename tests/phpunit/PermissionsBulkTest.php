<?php
/**
 * POST /restore-many: capability, confirm and list checks, each leaving everything as it was (SPEC §8 flow 8, §12, §13).
 *
 * @package Performant\PluginRollback
 */

namespace Performant\PluginRollback\Tests;

use Performant\PluginRollback\Copier;
use Performant\PluginRollback\CopyStore;
use Performant\PluginRollback\UpdateLog;
use Performant\PluginRollback\UpdateWatcher;
use Performant\PluginRollback\Tests\Lab\Fixtures;
use Performant\PluginRollback\Tests\Lab\Updates;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * A plugin and a theme are each updated from 1.0 to 1.1. Refused requests must leave both at 1.1 with their copies and the log.
 */
class PermissionsBulkTest extends WP_UnitTestCase {

	const NS     = '/performant-plugin-rollback/v1/restore-many';
	const THEME  = 'perfrb-fixture-theme';
	const PLUGIN = 'perfrb-one';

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
		if ( is_multisite() ) {
			$this->markTestSkipped( 'Single site only: the plugin is not activated on multisite.' );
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
		$this->fixtures->install_theme( self::THEME, '1.0' );
		Updates::theme( self::THEME, $this->fixtures->theme_zip( self::THEME, '1.1' ) );
		add_role(
			'perfrb_plugins_only',
			'Plugins only (test)',
			array(
				'read'           => true,
				'update_plugins' => true,
			)
		);
		unset( $GLOBALS['wp_rest_server'] );
		$this->assertInstanceOf( \WP_REST_Server::class, rest_get_server() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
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
		parent::tear_down();
	}

	/**
	 * A plugin entry for the fixture plugin.
	 *
	 * @return array{type: string, slug: string}
	 */
	private function plugin_item(): array {
		return array(
			'type' => 'plugin',
			'slug' => $this->basename,
		);
	}

	/**
	 * A theme entry for the fixture theme.
	 *
	 * @return array{type: string, slug: string}
	 */
	private function theme_item(): array {
		return array(
			'type' => 'theme',
			'slug' => self::THEME,
		);
	}

	/**
	 * POST /restore-many.
	 *
	 * @param array<string, mixed> $params Body params.
	 */
	private function post( array $params ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', self::NS );
		$request->set_body_params( $params );
		return rest_do_request( $request );
	}

	/**
	 * The error code of a response.
	 *
	 * @param WP_REST_Response $response Response.
	 */
	private function code( WP_REST_Response $response ): string {
		return (string) ( $response->get_data()['code'] ?? '' );
	}

	/**
	 * Everything a refused request must leave alone: both versions, both copies and the log.
	 *
	 * @return array<string, mixed>
	 */
	private function state(): array {
		wp_clean_plugins_cache();
		wp_clean_themes_cache();
		$source = (string) file_get_contents( WP_PLUGIN_DIR . '/' . self::PLUGIN . '/' . self::PLUGIN . '.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Test read.
		return array(
			'plugin' => preg_match( '/Version: (\S+)/', $source, $m ) ? $m[1] : '',
			'theme'  => (string) wp_get_theme( self::THEME )->get( 'Version' ),
			'pcopy'  => $this->store->has( 'plugin', $this->basename ),
			'tcopy'  => $this->store->has( 'theme', self::THEME ),
			'log'    => ( new UpdateLog() )->newest( 50 ),
		);
	}

	/**
	 * Run a request and check it was refused with this status and code, and nothing changed.
	 *
	 * @param array<string, mixed> $params Body params.
	 * @param int                  $status Expected status.
	 * @param string               $code   Expected code.
	 * @param string               $label  Message.
	 */
	private function assert_refused( array $params, int $status, string $code, string $label ): void {
		$before   = $this->state();
		$response = $this->post( $params );
		$this->assertSame( $status, $response->get_status(), $label );
		$this->assertSame( $code, $this->code( $response ), $label );
		$this->assertSame( $before, $this->state(), "$label: nothing may change" );
		$this->assertSame( '1.1', $before['plugin'] );
		$this->assertSame( '1.1', $before['theme'] );
	}

	public function test_editors_subscribers_and_visitors_get_403_for_plugins() {
		foreach ( array( 'editor', 'subscriber', null ) as $role ) {
			wp_set_current_user( null === $role ? 0 : self::factory()->user->create( array( 'role' => $role ) ) );
			$this->assert_refused(
				array(
					'items'   => array( $this->plugin_item() ),
					'confirm' => true,
				),
				null === $role ? 401 : 403,
				'rest_forbidden',
				(string) $role
			);
		}
	}

	public function test_a_user_without_update_themes_gets_403_for_a_plugin_and_a_theme() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'perfrb_plugins_only' ) ) );

		$this->assert_refused(
			array(
				'items'   => array( $this->plugin_item(), $this->theme_item() ),
				'confirm' => true,
			),
			403,
			'rest_forbidden',
			'plugins only'
		);
	}

	public function test_a_user_without_the_capability_gets_403_even_without_confirm() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assert_refused( array( 'items' => array( $this->plugin_item() ) ), 403, 'rest_forbidden', 'no confirm' );
	}

	public function test_an_administrator_without_confirm_gets_400() {
		$this->assert_refused( array( 'items' => array( $this->plugin_item(), $this->theme_item() ) ), 400, 'perfrollback_confirm_required', 'no confirm' );
		$this->assert_refused(
			array(
				'items'   => array( $this->plugin_item() ),
				'confirm' => false,
			),
			400,
			'perfrollback_confirm_required',
			'confirm false'
		);
	}

	public function test_an_unknown_slug_among_known_ones_gets_404() {
		$this->assert_refused(
			array(
				'items'   => array(
					$this->plugin_item(),
					array(
						'type' => 'plugin',
						'slug' => 'nope/nope.php',
					),
				),
				'confirm' => true,
			),
			404,
			'perfrollback_not_installed',
			'unknown slug'
		);
	}

	public function test_zero_21_and_repeated_items_get_400() {
		$many = array();
		for ( $i = 0; $i < 21; $i++ ) {
			$many[] = array(
				'type' => 'plugin',
				'slug' => "perfrb-$i/perfrb-$i.php",
			);
		}
		$lists = array(
			'zero'     => array(),
			'21 items' => $many,
			'repeated' => array( $this->plugin_item(), $this->theme_item(), $this->plugin_item() ),
		);
		foreach ( $lists as $label => $items ) {
			$this->assert_refused(
				array(
					'items'   => $items,
					'confirm' => true,
				),
				400,
				'perfrollback_bad_items',
				$label
			);
		}
	}
}
