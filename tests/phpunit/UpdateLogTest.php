<?php
/**
 * UpdateLog: rows, one write per change, latest per item, odd stored values (SPEC §9, §13).
 *
 * @package Performant\PluginRollback
 */

namespace Performant\PluginRollback\Tests;

use Performant\PluginRollback\UpdateLog;
use WP_UnitTestCase;

/**
 * Covers UpdateLog.
 */
class UpdateLogTest extends WP_UnitTestCase {

	private const OPTION = 'perfrollback_log';

	public function set_up() {
		parent::set_up();
		delete_option( self::OPTION );
	}

	public function tear_down() {
		delete_option( self::OPTION );
		parent::tear_down();
	}

	/**
	 * A row as UpdateWatcher writes it.
	 *
	 * @param array<string, mixed> $overrides Fields to change.
	 * @return array<string, mixed>
	 */
	private function row( array $overrides = array() ): array {
		return array_merge(
			array(
				'time'   => 1000,
				'event'  => 'update',
				'type'   => 'plugin',
				'slug'   => 'a/a.php',
				'name'   => 'A',
				'from'   => '1.0',
				'to'     => '',
				'auto'   => false,
				'copy'   => 'kept',
				'reason' => '',
			),
			$overrides
		);
	}

	public function test_add_returns_the_new_id() {
		$log = new UpdateLog();

		$first  = $log->add( $this->row() );
		$second = $log->add( $this->row() );

		$this->assertSame( 1, $first );
		$this->assertSame( 2, $second );
	}

	public function test_add_many_makes_one_write() {
		$log = new UpdateLog();
		$log->add( $this->row() );

		$writes = 0;
		$count  = static function ( $value ) use ( &$writes ) {
			++$writes;
			return $value;
		};
		add_filter( 'pre_update_option_' . self::OPTION, $count );
		add_filter( 'pre_add_option_' . self::OPTION, $count );

		$ids = $log->add_many( array( $this->row(), $this->row(), $this->row() ) );

		remove_filter( 'pre_update_option_' . self::OPTION, $count );
		remove_filter( 'pre_add_option_' . self::OPTION, $count );

		$this->assertSame( 1, $writes );
		$this->assertSame( array( 2, 3, 4 ), $ids );
		$this->assertCount( 4, $log->newest() );
	}

	public function test_update_changes_only_the_given_fields() {
		$log = new UpdateLog();
		$id  = $log->add( $this->row() );

		$log->update( $id, array( 'to' => '1.1' ) );

		$row = $log->newest()[0];
		$this->assertSame( '1.1', $row['to'] );
		$this->assertSame( '1.0', $row['from'] );
		$this->assertSame( 'A', $row['name'] );
		$this->assertSame( 'kept', $row['copy'] );
		$this->assertSame( $id, $row['id'] );
	}

	public function test_latest_for_returns_the_highest_id_of_that_item() {
		$log = new UpdateLog();
		$log->add(
			$this->row(
				array(
					'slug' => 'x/x.php',
					'from' => '1.0',
				)
			)
		);
		$log->add(
			$this->row(
				array(
					'slug' => 'x/x.php',
					'from' => '1.1',
				)
			)
		);
		$log->add(
			$this->row(
				array(
					'slug' => 'y/y.php',
					'from' => '9.9',
				)
			)
		);

		$latest = $log->latest_for( 'plugin', 'x/x.php' );

		$this->assertSame( '1.1', $latest['from'] );
		$this->assertNull( $log->latest_for( 'theme', 'x/x.php' ) );
		$this->assertNull( $log->latest_for( 'plugin', 'none/none.php' ) );
	}

	public function test_a_non_array_option_reads_as_empty_and_is_replaced() {
		update_option( self::OPTION, 'not an array' );
		$log = new UpdateLog();

		$this->assertSame( array(), $log->newest() );

		$log->add( $this->row() );

		$this->assertCount( 1, $log->newest() );
	}

	public function test_the_option_is_stored_without_autoload() {
		global $wpdb;
		$log = new UpdateLog();

		$log->add( $this->row() );

		// No API exposes the autoload flag, so the one read goes to the database.
		$autoload = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", self::OPTION )
		);
		// WordPress 6.6 and later store "off" for no autoload; older releases store "no".
		$this->assertContains( $autoload, array( 'no', 'off' ) );
	}
}
