<?php
/**
 * Uninstall: removes the copy folder, restore leftovers, the log and the pending list (SPEC §9 data table, §14).
 *
 * Always, with no keep-data option; the screen says so beforehand. Deactivation keeps everything.
 *
 * @package Performant\PluginRollback
 */

// This file must parse on old PHP, as the bootstrap does: no PHP 8 syntax here.

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// Files first, while anything a folder name might depend on is still stored. On PHP before 8.0
// the plugin never ran, so there are no files: only the options below.
if ( version_compare( PHP_VERSION, '8.0', '>=' ) ) {
	require_once ABSPATH . 'wp-admin/includes/file.php';

	// Only the direct method: anything else would ask for credentials. Copies are not kept then, so there are none.
	if ( 'direct' === get_filesystem_method() && WP_Filesystem() ) {
		global $wp_filesystem;

		if ( ! class_exists( 'Performant\PluginRollback\CopyStore' ) ) {
			require_once __DIR__ . '/src/Autoloader.php';
			Performant\PluginRollback\Autoloader::register( __DIR__ . '/src' );
		}
		$perfrollback_paths = array( ( new Performant\PluginRollback\CopyStore() )->root() );

		// Half-done restores (Restorer's `.`-prefixed work folders) beside plugins and themes.
		foreach ( array( WP_PLUGIN_DIR, get_theme_root() ) as $perfrollback_dir ) {
			foreach ( array( '.perfrollback-new-', '.perfrollback-old-' ) as $perfrollback_prefix ) {
				$perfrollback_paths = array_merge( $perfrollback_paths, (array) glob( $perfrollback_dir . '/' . $perfrollback_prefix . '*' ) );
			}
		}

		foreach ( array_filter( $perfrollback_paths ) as $perfrollback_path ) {
			if ( $wp_filesystem->exists( $perfrollback_path ) ) {
				$wp_filesystem->delete( $perfrollback_path, true );
			}
		}
	}
}

delete_option( 'perfrollback_log' );
delete_option( 'perfrollback_pending' );

// The random key that names the copy folder (CopyStore::KEY_OPTION; SPEC §15.1).
delete_option( 'perfrollback_store_key' );
