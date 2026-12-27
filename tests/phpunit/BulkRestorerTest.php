<?php
/**
 * BulkRestorer: each item on its own, one result per item (SPEC §8 flow 8, §9 v0.2, §10 v0.2).
 *
 * @package Performant\PluginRollback
 */

namespace Performant\PluginRollback\Tests;

use Performant\PluginRollback\BulkRestorer;
use Performant\PluginRollback\Copier;
use Performant\PluginRollback\CopyStore;
use Performant\PluginRollback\Restorer;
use Performant\PluginRollback\UpdateLog;
use Performant\PluginRollback\UpdateWatcher;
use Performant\PluginRollback\Tests\Lab\FailingFilesystem;
use Performant\PluginRollback\Tests\Lab\Fixtures;
use Performant\PluginRollback\Tests\Lab\Updates;
use WP_UnitTestCase;

/**
 * Copies are made by UpdateWatcher through the lab's real upgraders, as in RestorerTest.
 */
class BulkRestorerTest extends WP_UnitTestCase {

	private const THEME = 'perfrb-fixture-theme';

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
	 * Watcher that makes the copies.
	 *
	 * @var UpdateWatcher
	 */
	private UpdateWatcher $watcher;

	/**
	 * Items whose copies are removed in tear_down.
	 *
	 * @var list<array{0: string, 1: string}>
	 */
	private array $items = array();

	/**
	 * Theme folders the test installed itself, removed in tear_down even if an assertion fails first.
	 *
	 * @var list<string>
	 */
	private array $themes = array();

	/**
	 * Failing filesystem in use, if any.
	 *
	 * @var FailingFilesystem|null
	 */
	private ?FailingFilesystem $fs = null;

	public function set_up() {
		parent::set_up();
		add_filter( 'filesystem_method', fn() => 'direct' ); // As root, WordPress would pick FTP.
		$this->fixtures = new Fixtures();
		$this->store    = new CopyStore();
		delete_option( 'perfrollback_log' );
		delete_option( 'perfrollback_pending' );
		$this->watcher = new UpdateWatcher( new Copier( $this->store ), new UpdateLog() );
		$this->watcher->hook();
	}

	public function tear_down() {
		$this->watcher->unhook();
		if ( $this->fs ) {
			$this->fs->restore();
		}
		foreach ( $this->items as $item ) {
			$this->store->remove( $item[0], $item[1] );
		}
		foreach ( $this->themes as $stylesheet ) {
			$this->fixtures->remove_theme( $stylesheet );
		}
		delete_option( 'perfrollback_log' );
		delete_option( 'perfrollback_pending' );
		$this->fixtures->cleanup();
		parent::tear_down();
	}

	/**
	 * Install 1.0 of a plugin, update it to 1.1 (which makes the copy) and return its basename.
	 *
	 * @param string $slug Folder name.
	 * @param string $from Version installed first.
	 * @param string $to   Version updated to.
	 */
	private function updated_plugin( string $slug, string $from, string $to ): string {
		$basename      = $this->fixtures->install_plugin( $slug, $from );
		$this->items[] = array( 'plugin', $basename );
		Updates::plugin( $basename, $this->fixtures->plugin_zip( $slug, $to ) );
		return $basename;
	}

	/**
	 * Install and update the fixture theme.
	 */
	private function updated_theme(): void {
		$this->fixtures->install_theme( self::THEME, '3.0' );
		$this->items[] = array( 'theme', self::THEME );
		Updates::theme( self::THEME, $this->fixtures->theme_zip( self::THEME, '3.1' ) );
	}

	/**
	 * Three updated items: plugins A and B and the theme T.
	 *
	 * @return array{0: string, 1: string, 2: list<array{type: string, slug: string}>}
	 */
	private function three(): array {
		$a = $this->updated_plugin( 'perfrb-a', '1.0', '1.1' );
		$b = $this->updated_plugin( 'perfrb-b', '2.0', '2.1' );
		$this->updated_theme();
		return array(
			$a,
			$b,
			array(
				array(
					'type' => 'plugin',
					'slug' => $a,
				),
				array(
					'type' => 'plugin',
					'slug' => $b,
				),
				array(
					'type' => 'theme',
					'slug' => self::THEME,
				),
			),
		);
	}

	/**
	 * Names of our temporary entries in the plugins folder.
	 *
	 * @return list<string>
	 */
	private function leftovers(): array {
		return array_map( 'basename', (array) glob( WP_PLUGIN_DIR . '/.perfrollback-*' ) );
	}

	/**
	 * Contents of a file.
	 *
	 * @param string $path File path.
	 */
	private function read( string $path ): string {
		return (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Test read.
	}

	/**
	 * Rows of the log with the given event.
	 *
	 * @param string $event Event name.
	 */
	private function log_rows( string $event ): int {
		return count(
			array_filter(
				( new UpdateLog() )->newest( 50 ),
				static fn( $row ) => $event === $row['event']
			)
		);
	}

	public function test_three_items_are_restored_in_order() {
		list( $a, $b, $items ) = $this->three();
		update_option( 'active_plugins', array( $a ) );

		$result = ( new BulkRestorer( new Restorer( $this->store ) ) )->restore( $items );

		$this->assertTrue( $result['ok'] );
		$this->assertSame( 'ok', $result['code'] );
		$this->assertCount( 3, $result['results'] );
		foreach ( $result['results'] as $i => $one ) {
			$this->assertTrue( $one['restored'], $one['reason'] ?? '' );
			$this->assertSame( $items[ $i ]['slug'], $one['slug'] );
			$this->assertSame( $items[ $i ]['type'], $one['type'] );
		}
		$this->assertStringContainsString( 'Version: 1.0', $this->read( WP_PLUGIN_DIR . '/perfrb-a/perfrb-a.php' ) );
		$this->assertStringContainsString( 'Version: 2.0', $this->read( WP_PLUGIN_DIR . '/perfrb-b/perfrb-b.php' ) );
		$this->assertStringContainsString( 'Version: 3.0', $this->read( get_theme_root() . '/' . self::THEME . '/style.css' ) );
		$this->assertSame( array( $a ), (array) get_option( 'active_plugins' ) );
		$this->assertFalse( $this->store->has( 'plugin', $a ) );
		$this->assertFalse( $this->store->has( 'plugin', $b ) );
		$this->assertFalse( $this->store->has( 'theme', self::THEME ) );
		$this->assertSame( 3, $this->log_rows( 'restore' ) );
	}

	public function test_a_theme_and_its_child_ticked_together_each_restore_on_their_own() {
		$child = self::THEME . '-child';
		$this->fixtures->install_theme( self::THEME, '1.0' );
		$this->fixtures->install_theme( $child, '2.0' );
		$this->themes[] = $child;
		$this->items[]  = array( 'theme', self::THEME );
		$this->items[]  = array( 'theme', $child );
		Updates::theme( self::THEME, $this->fixtures->theme_zip( self::THEME, '1.1' ) );
		Updates::theme( $child, $this->fixtures->theme_zip( $child, '2.1' ) );
		switch_theme( $child );

		$result = ( new BulkRestorer( new Restorer( $this->store ) ) )->restore(
			array(
				array(
					'type' => 'theme',
					'slug' => $child,
				),
				array(
					'type' => 'theme',
					'slug' => self::THEME,
				),
			)
		);

		$this->assertCount( 2, $result['results'] );
		$this->assertSame( $child, $result['results'][0]['slug'] );
		$this->assertSame( self::THEME, $result['results'][1]['slug'] );
		$this->assertTrue( $result['results'][0]['restored'], $result['results'][0]['reason'] ?? '' );
		$this->assertTrue( $result['results'][1]['restored'], $result['results'][1]['reason'] ?? '' );
		$this->assertStringContainsString( 'Version: 2.0', $this->read( get_theme_root() . '/' . $child . '/style.css' ) );
		$this->assertStringContainsString( 'Version: 1.0', $this->read( get_theme_root() . '/' . self::THEME . '/style.css' ) );
		$this->assertSame( $child, get_option( 'stylesheet' ) );
		$this->assertSame( self::THEME, get_option( 'template' ) );
		$this->assertSame( 2, $this->log_rows( 'restore' ) );
	}

	public function test_a_failing_rename_does_not_stop_the_others() {
		list( , $b, $items ) = $this->three();
		// A's restore uses move calls 1 and 2; B's rename is call 3.
		$this->fs = ( new FailingFilesystem() )->fail_on( 'move', 3 )->install();

		$result = ( new BulkRestorer( new Restorer( $this->store ) ) )->restore( $items );

		$this->assertTrue( $result['ok'] );
		$this->assertTrue( $result['results'][0]['restored'] );
		$this->assertFalse( $result['results'][1]['restored'] );
		$this->assertSame( 'restore-failed', $result['results'][1]['code'] );
		$this->assertSame( 'step-rename-current', $result['results'][1]['step'] );
		$this->assertStringEndsWith( 'Your current version is unchanged.', $result['results'][1]['reason'] );
		$this->assertTrue( $result['results'][2]['restored'], $result['results'][2]['reason'] ?? '' );
		$this->assertStringContainsString( 'Version: 2.1', $this->read( WP_PLUGIN_DIR . '/perfrb-b/perfrb-b.php' ) );
		$this->assertSame( array(), $this->leftovers() );
		$this->assertTrue( $this->store->has( 'plugin', $b ) );
	}

	public function test_refused_items_carry_their_codes_and_the_others_run() {
		$mismatch = $this->updated_plugin( 'perfrb-a', '1.0', '1.1' );
		$missing  = $this->updated_plugin( 'perfrb-b', '2.0', '2.1' );
		$same     = $this->updated_plugin( 'perfrb-c', '4.0', '4.1' );
		$good     = $this->updated_plugin( 'perfrb-d', '5.0', '5.1' );

		$main = $this->store->path( 'plugin', $mismatch ) . '/perfrb-a.php';
		file_put_contents( $main, str_replace( 'Version: 1.0', 'Version: 1.0.1', $this->read( $main ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Test edit of a copy.
		wp_delete_file( $this->store->path( 'plugin', $missing ) . '/perfrb-b.php' );
		$this->fixtures->install_plugin( 'perfrb-c', '4.0' );

		$items = array();
		foreach ( array( $mismatch, $missing, $same, $good ) as $slug ) {
			$items[] = array(
				'type' => 'plugin',
				'slug' => $slug,
			);
		}
		$result = ( new BulkRestorer( new Restorer( $this->store ) ) )->restore( $items );

		$this->assertSame( 'mismatch', $result['results'][0]['code'] );
		$this->assertSame( 'main-file-missing', $result['results'][1]['code'] );
		$this->assertSame( 'same-version', $result['results'][2]['code'] );
		foreach ( array( 0, 1, 2 ) as $i ) {
			$this->assertFalse( $result['results'][ $i ]['restored'] );
			$this->assertArrayNotHasKey( 'step', $result['results'][ $i ] );
			$this->assertNotSame( '', $result['results'][ $i ]['reason'] );
		}
		$this->assertTrue( $result['results'][3]['restored'] );
	}

	public function test_a_throwable_becomes_that_items_failure() {
		$a    = $this->updated_plugin( 'perfrb-a', '1.0', '1.1' );
		$b    = $this->updated_plugin( 'perfrb-b', '2.0', '2.1' );
		$real = new Restorer( $this->store );
		// Restorer is final, so the throw comes from a hook that runs inside it.
		add_action(
			'perfrollback_restored',
			static function ( $type, $slug ) use ( $a ) {
				if ( $slug === $a ) {
					throw new \RuntimeException( 'boom' );
				}
			},
			10,
			2
		);
		$items = array(
			array(
				'type' => 'plugin',
				'slug' => $a,
			),
			array(
				'type' => 'plugin',
				'slug' => $b,
			),
		);

		$result = ( new BulkRestorer( $real ) )->restore( $items );

		$this->assertFalse( $result['results'][0]['restored'] );
		$this->assertSame( 'restore-failed', $result['results'][0]['code'] );
		$this->assertStringContainsString( 'unexpected error', $result['results'][0]['reason'] );
		$this->assertTrue( $result['results'][1]['restored'] );
	}

	/**
	 * Lists that are refused before anything changes.
	 *
	 * @return array<string, array{0: callable, 1: string}>
	 */
	public function refused_lists(): array {
		$one = array(
			'type' => 'plugin',
			'slug' => 'perfrb-a/perfrb-a.php',
		);
		return array(
			'none'       => array( fn() => array(), 'bad-items' ),
			'not a list' => array( fn() => 'perfrb-a', 'bad-items' ),
			'twenty-one' => array(
				fn() => array_map(
					static fn( $n ) => array(
						'type' => 'plugin',
						'slug' => "perfrb-$n/perfrb-$n.php",
					),
					range( 1, 21 )
				),
				'bad-items',
			),
			'repeated'   => array( fn() => array( $one, $one ), 'bad-items' ),
			'bad type'   => array(
				fn() => array(
					array(
						'type' => 'core',
						'slug' => 'x',
					),
				),
				'bad-items',
			),
			'empty slug' => array(
				fn() => array(
					array(
						'type' => 'plugin',
						'slug' => '',
					),
				),
				'bad-items',
			),
			'unknown'    => array(
				fn() => array(
					$one,
					array(
						'type' => 'plugin',
						'slug' => 'nope/nope.php',
					),
				),
				'not-installed',
			),
			'dot dot'    => array(
				fn() => array(
					array(
						'type' => 'theme',
						'slug' => '../x',
					),
				),
				'not-installed',
			),
		);
	}

	/**
	 * A refused list changes nothing.
	 *
	 * @dataProvider refused_lists
	 *
	 * @param callable $make Builds the list.
	 * @param string   $code Expected code.
	 */
	public function test_a_refused_list_changes_nothing( callable $make, string $code ) {
		$a    = $this->updated_plugin( 'perfrb-a', '1.0', '1.1' );
		$log  = get_option( 'perfrollback_log' );
		$bulk = new BulkRestorer( new Restorer( $this->store ) );
		$list = $make();

		$checked = $bulk->check( $list );
		$result  = $bulk->restore( $list );

		$this->assertSame( $code, $checked['code'] ?? null );
		$this->assertNotSame( '', $checked['reason'] );
		$this->assertFalse( $result['ok'] );
		$this->assertSame( $code, $result['code'] );
		$this->assertSame( array(), $result['results'] );
		$this->assertStringContainsString( 'Version: 1.1', $this->read( WP_PLUGIN_DIR . '/perfrb-a/perfrb-a.php' ) );
		$this->assertTrue( $this->store->has( 'plugin', $a ) );
		$this->assertSame( $log, get_option( 'perfrollback_log' ) );
	}

	public function test_a_good_list_passes_check() {
		list( , , $items ) = $this->three();

		$this->assertNull( ( new BulkRestorer( new Restorer( $this->store ) ) )->check( $items ) );
	}

	public function test_three_items_make_at_most_six_queries() {
		list( , , $items ) = $this->three();
		$bulk              = new BulkRestorer( new Restorer( $this->store ) );
		$bulk->check( $items ); // Warm the plugin and theme caches, which are not our queries.

		// Core's own cache clearing (update transients, theme file patterns) is not ours to count.
		$ours = array();
		add_filter(
			'query',
			static function ( $sql ) use ( &$ours ) {
				if ( false !== strpos( $sql, 'perfrollback_' ) ) {
					$ours[] = substr( $sql, 0, 100 );
				}
				return $sql;
			}
		);
		$result = $bulk->restore( $items );
		$used   = count( $ours );

		$this->assertTrue( $result['results'][0]['restored'] );
		$this->assertLessThanOrEqual( 6, $used, "Restoring three items made $used queries of our own:\n" . implode( "\n", $ours ) );
	}
}
