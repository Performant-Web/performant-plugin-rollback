<?php
/**
 * Activation and deactivation.
 *
 * @package Performant\PluginRollback
 */

namespace Performant\PluginRollback;

/**
 * Refuses multisite on activation; deactivation changes nothing (SPEC §11, §14).
 */
final class Lifecycle {

	/**
	 * Activation hook. On a network, stop: plugin and theme files are shared by every site.
	 *
	 * @param bool $network_wide Whether activated for the whole network.
	 */
	public static function activate( bool $network_wide ): void {
		if ( ! is_multisite() ) {
			// False (a folder we can't write) is reported on the screen through FilesystemCheck; activation goes on.
			( new CopyStore() )->ensure();
			return;
		}

		deactivate_plugins( plugin_basename( PERFROLLBACK_FILE ), false, $network_wide );

		wp_die(
			esc_html__( 'Performant Plugin Rollback does not support multisite yet. Plugin and theme files are shared by every site in a network, so a restore on one site would change them all.', 'performant-plugin-rollback' ),
			'',
			array( 'back_link' => true )
		);
	}

	/**
	 * Deactivation hook. There is no scheduled work, and copies and the log stay.
	 */
	public static function deactivate(): void {}
}
