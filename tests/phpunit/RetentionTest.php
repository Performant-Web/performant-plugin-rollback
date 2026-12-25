<?php
/**
 * Retention: the update log keeps the newest 200 rows (SPEC §6.5, flow 4, §12).
 *
 * @package Performant\PluginRollback
 */

namespace Performant\PluginRollback\Tests;

use Performant\PluginRollback\UpdateLog;
use WP_UnitTestCase;

/**
 * Covers the log cap.
 */
class RetentionTest extends WP_UnitTestCase {

	private const OPTION = 'perfrollback_log';

	public function set_up() {
		parent::set_up();
		delete_option( self::OPTION );
	}

	public function tear_down() {
		delete_option( self::OPTION );
		parent::tear_down();
	}

	public function test_the_log_keeps_only_the_newest_200_rows() {
		$log = new UpdateLog();

		for ( $i = 1; $i <= 250; $i++ ) {
			$log->add(
				array(
					'time'   => 1000 + $i,
					'event'  => 'update',
					'type'   => 'plugin',
					'slug'   => 'a/a.php',
					'name'   => 'A',
					'from'   => '1.0',
					'to'     => '1.1',
					'auto'   => false,
					'copy'   => 'kept',
					'reason' => '',
				)
			);
		}

		$rows = $log->newest( 1000 );
		$ids  = array_column( $rows, 'id' );

		$this->assertCount( 200, $rows );
		$this->assertSame( range( 250, 51 ), $ids, 'Ids 51 to 250, newest first.' );
	}
}
