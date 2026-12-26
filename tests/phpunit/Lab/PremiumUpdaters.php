<?php
/**
 * Lab: the two premium-updater patterns, simulated (no premium code is downloaded).
 *
 * @package Performant\PluginRollback
 */

namespace Performant\PluginRollback\Tests\Lab;

use Automatic_Upgrader_Skin;
use Plugin_Upgrader;

require_once ABSPATH . 'wp-admin/includes/file.php';
require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

/**
 * Pattern 1 goes through core's Plugin_Upgrader; pattern 2 unzips over the folder.
 */
final class PremiumUpdaters {

	/**
	 * Transient updater (EDD_SL_Plugin_Updater style): offers the package through
	 * pre_set_site_transient_update_plugins, and core installs it.
	 *
	 * @param string $basename Plugin basename.
	 * @param string $zip      Local zip path served as the package.
	 */
	public static function transient( string $basename, string $zip ): void {
		add_filter( 'filesystem_method', $direct = static fn() => 'direct' ); // phpcs:ignore Squiz.PHP.DisallowMultipleAssignments
		WP_Filesystem();
		$offer = static function ( $value ) use ( $basename, $zip ) {
			$value                        = is_object( $value ) ? $value : new \stdClass();
			$value->response              = (array) ( $value->response ?? array() );
			$value->response[ $basename ] = (object) array(
				'slug'        => dirname( $basename ),
				'plugin'      => $basename,
				// Core only needs a version newer than the installed one to offer the package; the zip's header sets the installed version.
				'new_version' => '99',
				'package'     => $zip,
			);
			return $value;
		};
		add_filter( 'pre_set_site_transient_update_plugins', $offer );
		set_site_transient( 'update_plugins', new \stdClass() ); // Runs the filter above, as a real update check does.
		remove_filter( 'pre_set_site_transient_update_plugins', $offer );
		$refresh = array( 'wp_version_check', 'wp_update_plugins', 'wp_update_themes' );
		foreach ( $refresh as $callback ) {
			remove_action( 'upgrader_process_complete', $callback, 10 );
		}
		try {
			( new Plugin_Upgrader( new Automatic_Upgrader_Skin() ) )->upgrade( $basename );
		} finally {
			foreach ( $refresh as $callback ) {
				add_action( 'upgrader_process_complete', $callback, 10, 0 );
			}
			delete_site_transient( 'update_plugins' );
			remove_filter( 'filesystem_method', $direct );
		}
	}

	/**
	 * Direct updater: unzips the new version over the plugin's folder, no upgrader.
	 *
	 * @param string $basename Plugin basename.
	 * @param string $zip      Local zip path.
	 */
	public static function direct( string $basename, string $zip ): void {
		add_filter( 'filesystem_method', $direct = static fn() => 'direct' ); // phpcs:ignore Squiz.PHP.DisallowMultipleAssignments
		try {
			WP_Filesystem();
			unzip_file( $zip, WP_PLUGIN_DIR );
			wp_clean_plugins_cache();
		} finally {
			remove_filter( 'filesystem_method', $direct );
		}
	}
}
