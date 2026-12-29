<?php
/**
 * Rest: GET /log and POST /restore, through rest_do_request() (SPEC §9 Rest, §6.2, §13, flows 3, 4 and 7).
 *
 * @package Performant\PluginRollback
 */

namespace Performant\PluginRollback\Tests;

use Performant\PluginRollback\Copier;
use Performant\PluginRollback\CopyStore;
use Performant\PluginRollback\UpdateLog;
use Performant\PluginRollback\UpdateWatcher;
use Performant\PluginRollback\Tests\Lab\FailingFilesystem;
use Performant\PluginRollback\Tests\Lab\Fixtures;
use Performant\PluginRollback\Tests\Lab\Updates;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WP_UnitTestCase;

/**
 * The lab updates fixture plugin A from 1.0 to 1.1; the routes see it as the site would.
 */
class RestTest extends WP_UnitTestCase {

	const NS = '/performant-plugin-rollback/v1';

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
	 * Plugin A's basename.
	 *
	 * @var string
	 */
	private string $basename;

	/**
	 * Whether an outside request reached pre_http_request.
	 *
	 * @var bool
	 */
	private bool $http = false;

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
		$this->basename = $this->fixtures->install_plugin( 'perfrb-one', '1.0' );
		Updates::plugin( $this->basename, $this->fixtures->plugin_zip( 'perfrb-one', '1.1' ) );
		update_option( 'active_plugins', array( $this->basename ) );

		// After the lab update: only requests from the routes count.
		add_filter(
			'pre_http_request',
			function () {
				$this->http = true;
				return new \WP_Error( 'blocked', 'No outside request is allowed.' );
			}
		);
		// A fresh server: rest_get_server() builds it and fires rest_api_init, so the plugin's routes register.
		unset( $GLOBALS['wp_rest_server'] );
		$this->assertInstanceOf( WP_REST_Server::class, rest_get_server() );
		$this->as_role( 'administrator' );
	}

	public function tear_down() {
		unset( $GLOBALS['wp_rest_server'] );
		if ( isset( $this->watcher ) ) {
			$this->watcher->unhook();
		}
		if ( isset( $this->basename ) ) {
			$this->store->remove( 'plugin', $this->basename );
		}
		delete_option( 'perfrollback_log' );
		delete_option( 'perfrollback_pending' );
		if ( isset( $this->fixtures ) ) {
			$this->fixtures->cleanup();
		}
		parent::tear_down();
	}

	/**
	 * Log in as a new user with this role.
	 *
	 * @param string $role Role.
	 */
	private function as_role( string $role ): \WP_User {
		$user = self::factory()->user->create_and_get( array( 'role' => $role ) );
		wp_set_current_user( $user->ID );
		return $user;
	}

	/**
	 * The version A's file reads now.
	 */
	private function version(): string {
		$source = (string) file_get_contents( WP_PLUGIN_DIR . '/perfrb-one/perfrb-one.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Test read.
		return preg_match( '/Version: (\S+)/', $source, $m ) ? $m[1] : '';
	}

	/**
	 * GET /log.
	 */
	private function get_log(): WP_REST_Response {
		return rest_do_request( new WP_REST_Request( 'GET', self::NS . '/log' ) );
	}

	/**
	 * POST /restore with these params.
	 *
	 * @param array<string, mixed> $params Body params.
	 */
	private function post_restore( array $params ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', self::NS . '/restore' );
		$request->set_body_params( $params );
		return rest_do_request( $request );
	}

	/**
	 * A's restore request, confirmed unless told otherwise.
	 *
	 * @param array<string, mixed> $overrides Params to change.
	 */
	private function restore_a( array $overrides = array() ): WP_REST_Response {
		return $this->post_restore(
			array_merge(
				array(
					'type'    => 'plugin',
					'slug'    => $this->basename,
					'confirm' => true,
				),
				$overrides
			)
		);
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
	 * A log row with this time and slug.
	 *
	 * @param array<string, mixed> $row  Base row.
	 * @param int                  $time Time.
	 * @param string               $slug Slug.
	 * @return array<string, mixed>
	 */
	private function row_at( array $row, int $time, string $slug ): array {
		$row['time'] = $time;
		$row['slug'] = $slug;
		return $row;
	}

	public function test_restore_many_is_registered() {
		$this->assertArrayHasKey( self::NS . '/restore-many', rest_get_server()->get_routes() );
	}

	/**
	 * POST /restore-many, confirmed, for these plugin basenames.
	 *
	 * @param string[] $slugs Plugin basenames.
	 */
	private function post_many( array $slugs ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', self::NS . '/restore-many' );
		$request->set_body_params(
			array(
				'items'   => array_map(
					static fn( $slug ) => array(
						'type' => 'plugin',
						'slug' => $slug,
					),
					$slugs
				),
				'confirm' => true,
			)
		);
		return rest_do_request( $request );
	}

	public function test_restore_many_answers_a_result_per_item_in_order() {
		$b = $this->fixtures->install_plugin( 'perfrb-two', '2.0' );
		Updates::plugin( $b, $this->fixtures->plugin_zip( 'perfrb-two', '2.1' ) );
		$main = $this->store->path( 'plugin', $b ) . '/perfrb-two.php';
		file_put_contents( $main, str_replace( 'Version: 2.0', 'Version: 2.0.1', (string) file_get_contents( $main ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Test edit of a copy.

		$response = $this->post_many( array( $this->basename, $b ) );
		$results  = $response->get_data()['results'];

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $this->basename, $results[0]['slug'] );
		$this->assertTrue( $results[0]['restored'] );
		$this->assertSame( '1.1', $results[0]['from'] );
		$this->assertSame( '1.0', $results[0]['to'] );
		$this->assertSame( $b, $results[1]['slug'] );
		$this->assertFalse( $results[1]['restored'] );
		$this->assertSame( 'perfrollback_mismatch', $results[1]['code'] );
		$this->assertSame( '1.0', $this->version() );
		$this->store->remove( 'plugin', $b );
	}

	public function test_restore_many_reports_a_failed_step() {
		$fs = ( new FailingFilesystem() )->fail_on( 'move', 1 )->install();

		$response = $this->post_many( array( $this->basename ) );
		$fs->restore();
		$result = $response->get_data()['results'][0];

		$this->assertSame( 200, $response->get_status() );
		$this->assertFalse( $result['restored'] );
		$this->assertSame( 'perfrollback_restore_failed', $result['code'] );
		$this->assertNotSame( '', $result['step'] );
		$this->assertSame( '1.1', $this->version() );
	}

	public function test_both_routes_are_registered() {
		$routes = rest_get_server()->get_routes();
		$this->assertArrayHasKey( self::NS . '/log', $routes );
		$this->assertArrayHasKey( self::NS . '/restore', $routes );
	}

	public function test_the_log_for_an_administrator_offers_the_restore() {
		$response = $this->get_log();
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'ok', $data['status']['code'] );
		$this->assertTrue( $data['status']['restores'] );
		$this->assertSame( $this->basename, $data['rows'][0]['slug'] );
		$this->assertSame( 'update', $data['rows'][0]['event'] );
		$this->assertSame( '1.0', $data['rows'][0]['from'] );
		$this->assertSame( '1.1', $data['rows'][0]['to'] );
		$this->assertIsInt( $data['rows'][0]['time'] );
		$this->assertSame( 'ok', $data['rows'][0]['restore']['code'] );
		$this->assertFalse( $this->http );
	}

	public function test_the_log_marks_outside_rows_with_a_source_and_adds_none() {
		$this->fixtures->install_plugin( 'perfrb-one', '1.4' );
		( new \Performant\PluginRollback\ChangeDetector() )->detect();
		$count = count( ( new UpdateLog() )->newest() );

		$rows = $this->get_log()->get_data()['rows'];
		$this->assertSame( 'outside', $rows[0]['event'] );
		$this->assertSame( 'outside', $rows[0]['source'] );
		$this->assertNull( $rows[0]['restore'] );
		$this->assertNull( $rows[1]['source'] );
		$this->assertCount( $count, ( new UpdateLog() )->newest() );
	}

	public function test_the_log_answers_source_directory_for_a_directory_rollback() {
		( new UpdateLog() )->add(
			array(
				'time'   => time(),
				'event'  => 'restore',
				'source' => 'directory',
				'type'   => 'plugin',
				'slug'   => 'perfrb-x/perfrb-x.php',
				'name'   => 'perfrb-x',
				'from'   => '1.1',
				'to'     => '1.0',
				'auto'   => false,
				'copy'   => 'none',
				'code'   => 'ok',
				'reason' => '',
			)
		);
		$rows = $this->get_log()->get_data()['rows'];
		$this->assertSame( 'directory', $rows[0]['source'] );
	}

	public function test_the_log_lists_rows_by_id_highest_first() {
		$log = new UpdateLog();
		$row = array(
			'event' => 'update',
			'type'  => 'plugin',
			'from'  => '1.0',
			'to'    => '1.1',
		);
		$log->add( $this->row_at( $row, time() + 100, 'perfrb-x/perfrb-x.php' ) );
		$id = $log->add( $this->row_at( $row, time() - 100, 'perfrb-y/perfrb-y.php' ) );

		$ids = array_column( $this->get_log()->get_data()['rows'], 'id' );

		$this->assertSame( $id, $ids[0] );
		$sorted = $ids;
		rsort( $sorted );
		$this->assertSame( $sorted, $ids );
	}

	public function test_the_log_for_an_editor_has_no_restore() {
		$this->as_role( 'editor' );
		$response = $this->get_log();

		$this->assertSame( 200, $response->get_status() );
		$this->assertNull( $response->get_data()['rows'][0]['restore'] );
	}

	public function test_an_empty_log_has_no_rows() {
		delete_option( 'perfrollback_log' );
		$this->assertSame( array(), $this->get_log()->get_data()['rows'] );
	}

	public function test_the_log_refuses_a_subscriber_and_a_visitor() {
		$this->as_role( 'subscriber' );
		$this->assertSame( 403, $this->get_log()->get_status() );
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->get_log()->get_status() );
	}

	public function test_a_confirmed_restore_puts_1_0_back() {
		$response = $this->restore_a();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			array(
				'restored' => true,
				'type'     => 'plugin',
				'slug'     => $this->basename,
				'from'     => '1.1',
				'to'       => '1.0',
			),
			$response->get_data()
		);
		$this->assertSame( '1.0', $this->version() );
		$this->assertFalse( $this->http );
	}

	public function test_a_restore_without_confirm_changes_nothing() {
		$missing = $this->post_restore(
			array(
				'type' => 'plugin',
				'slug' => $this->basename,
			)
		);
		$false   = $this->restore_a( array( 'confirm' => false ) );

		foreach ( array( $missing, $false ) as $response ) {
			$this->assertSame( 400, $response->get_status() );
			$this->assertSame( 'perfrollback_confirm_required', $this->code( $response ) );
			$this->assertStringContainsString( 'database changes made by the newer version are not undone', $response->get_data()['message'] );
		}
		$this->assertSame( '1.1', $this->version() );
	}

	public function test_an_unknown_or_traversing_slug_is_not_found() {
		foreach ( array( 'nope/nope.php', '../perfrb-one/perfrb-one.php', 'perfrb-one/../perfrb-one/perfrb-one.php' ) as $slug ) {
			$response = $this->restore_a( array( 'slug' => $slug ) );
			$this->assertSame( 404, $response->get_status(), $slug );
			$this->assertSame( 'perfrollback_not_installed', $this->code( $response ) );
		}
		$this->assertSame( '1.1', $this->version() );
		$this->assertTrue( $this->store->has( 'plugin', $this->basename ) );
	}

	public function test_restore_refuses_editors_subscribers_and_visitors() {
		foreach ( array( 'editor', 'subscriber' ) as $role ) {
			$this->as_role( $role );
			$response = $this->restore_a();
			$this->assertSame( 403, $response->get_status(), $role );
			$this->assertSame( 'rest_forbidden', $this->code( $response ) );
		}
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->restore_a()->get_status() );
		$this->assertSame( '1.1', $this->version() );
	}

	public function test_a_theme_restore_needs_update_themes() {
		$user = $this->as_role( 'administrator' );
		$user->add_cap( 'update_themes', false );
		wp_set_current_user( 0 ); // Reload the current user with the change: the same ID returns the cached user.
		wp_set_current_user( $user->ID );
		$this->assertTrue( current_user_can( 'update_plugins' ) );

		$response = $this->post_restore(
			array(
				'type'    => 'theme',
				'slug'    => get_stylesheet(),
				'confirm' => true,
			)
		);

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'rest_forbidden', $this->code( $response ) );
	}

	public function test_a_refusal_is_a_409_with_its_code() {
		$this->assertSame( 200, $this->restore_a()->get_status() );

		$again = $this->restore_a(); // The copy was removed by the first restore.

		$this->assertSame( 409, $again->get_status() );
		$this->assertSame( 'perfrollback_no-copy', $this->code( $again ) );
	}

	/**
	 * DISALLOW_FILE_MODS is a constant, so this runs in its own process.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_file_mods_disallowed_is_a_409() {
		define( 'DISALLOW_FILE_MODS', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound

		$response = $this->restore_a();

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'perfrollback_file-mods-disallowed', $this->code( $response ) );
		$this->assertSame( 'file-mods-disallowed', $this->get_log()->get_data()['rows'][0]['restore']['code'] );
		$this->assertSame( '1.1', $this->version() );
		$this->assertFalse( $this->http );
	}
}
