<?php
/**
 * Activation and deactivation.
 *
 * @package Performant\PluginRollback
 */

namespace Performant\PluginRollback\Tests;

use WP_UnitTestCase;

/**
 * Covers Lifecycle.
 */
class LifecycleTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		deactivate_plugins( plugin_basename( PERFROLLBACK_FILE ), true );
	}

	/**
	 * Activate, returning the wp_die message if activation was refused.
	 *
	 * @param bool $network_wide Network-wide.
	 */
	private function activate( bool $network_wide ): ?string {
		$level = ob_get_level();
		try {
			$result = activate_plugin( plugin_basename( PERFROLLBACK_FILE ), '', $network_wide, false );
			$this->assertNotWPError( $result );
		} catch ( \WPDieException $e ) {
			// activate_plugin() buffers output and the die leaves it open.
			while ( ob_get_level() > $level ) {
				ob_end_clean();
			}
			return $e->getMessage();
		}
		return null;
	}

	public function test_single_site_activation_keeps_the_plugin_active_and_adds_no_option() {
		if ( is_multisite() ) {
			$this->markTestSkipped( 'Single site only.' );
		}
		$before = wp_load_alloptions( true );
		$this->assertNull( $this->activate( false ) );
		$this->assertTrue( is_plugin_active( plugin_basename( PERFROLLBACK_FILE ) ) );
		$new = array_diff_key( wp_load_alloptions( true ), $before, array( 'active_plugins' => 1 ) );
		$this->assertSame( array(), array_filter( array_keys( $new ), static fn( $k ) => str_starts_with( $k, 'perfrollback_' ) ) );
	}

	public function test_single_site_activation_creates_the_empty_copy_folder_with_guards() {
		if ( is_multisite() ) {
			$this->markTestSkipped( 'Single site only.' );
		}
		$root = ( new \Performant\PluginRollback\CopyStore() )->root();
		$lab  = ( new \Performant\PluginRollback\Tests\Lab\FailingFilesystem() )->install();
		$lab->delete( $root, true );
		try {
			$this->assertNull( $this->activate( false ) );
		} finally {
			$lab->restore();
		}
		$this->assertFileExists( "$root/index.php" );
		$this->assertFileExists( "$root/.htaccess" );
		$this->assertDirectoryExists( "$root/plugins" );
		$this->assertDirectoryExists( "$root/themes" );
		$lab->delete( $root, true );
	}

	public function test_deactivation_removes_no_option_or_file() {
		update_option( 'perfrollback_keep', 'yes' );
		$this->assertFileExists( PERFROLLBACK_FILE );
		deactivate_plugins( plugin_basename( PERFROLLBACK_FILE ) );
		$this->assertSame( 'yes', get_option( 'perfrollback_keep' ) );
		$this->assertFileExists( PERFROLLBACK_FILE );
	}

	public function test_multisite_refuses_network_wide_activation() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$message = $this->activate( true );
		$this->assertStringContainsString( 'does not support multisite yet', (string) $message );
		$this->assertFalse( is_plugin_active_for_network( plugin_basename( PERFROLLBACK_FILE ) ) );
		$this->assertFalse( is_plugin_active( plugin_basename( PERFROLLBACK_FILE ) ) );
	}

	public function test_multisite_refuses_per_site_activation() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$message = $this->activate( false );
		$this->assertStringContainsString( 'does not support multisite yet', (string) $message );
		$this->assertFalse( is_plugin_active( plugin_basename( PERFROLLBACK_FILE ) ) );
	}
}
