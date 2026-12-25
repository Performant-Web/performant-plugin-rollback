<?php
/**
 * Test-only: the leftover scan of QUALITY §3.1 for tests/e2e/org/lifecycle.spec.ts. Run with
 * `wp eval-file <this file>`, with the plugin inactive or uninstalled: it uses no plugin code.
 *
 * Prints a JSON list of what still carries our prefix, each as `<where>:<name>`: options and network
 * options, user and post meta keys, cron hooks on any site, Action Scheduler groups, tables, and an
 * uploads folder.
 *
 * @package Performant\PluginRollback
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.NamingConventions.PrefixAllGlobals -- a test-only scan.

global $wpdb;
$perfrollback_like  = '%' . $wpdb->esc_like( 'perfrollback' ) . '%';
$perfrollback_found = array();
$perfrollback_scan  = static function ( string $where, string $sql ) use ( $wpdb, &$perfrollback_found ) {
	foreach ( (array) $wpdb->get_col( $sql ) as $name ) {
		$perfrollback_found[] = $where . ':' . $name;
	}
};

$perfrollback_sites = is_multisite() ? get_sites(
	array(
		'fields' => 'ids',
		'number' => 0,
	)
) : array( get_current_blog_id() );
foreach ( $perfrollback_sites as $perfrollback_site ) {
	if ( is_multisite() ) {
		switch_to_blog( (int) $perfrollback_site );
	}
	$perfrollback_scan( 'option', $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $perfrollback_like ) );
	$perfrollback_scan( 'postmeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $perfrollback_like ) );
	wp_cache_delete( 'cron', 'options' );
	foreach ( (array) _get_cron_array() as $perfrollback_hooks ) {
		foreach ( array_keys( (array) $perfrollback_hooks ) as $perfrollback_hook ) {
			if ( false !== strpos( (string) $perfrollback_hook, 'perfrollback' ) ) {
				$perfrollback_found[] = 'cron:' . $perfrollback_hook;
			}
		}
	}
	// Tables named with this site's prefix: the database also holds other installs' (Plugin Check's `wp_pc_`).
	$perfrollback_scan( 'table', $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'perfrollback' ) . '%' ) );
	$perfrollback_groups = $wpdb->prefix . 'actionscheduler_groups';
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $perfrollback_groups ) ) ) ) {
		$perfrollback_scan( 'actionscheduler_group', $wpdb->prepare( "SELECT slug FROM {$perfrollback_groups} WHERE slug LIKE %s", $perfrollback_like ) );
	}
	if ( is_multisite() ) {
		restore_current_blog();
	}
}
if ( is_multisite() ) {
	$perfrollback_scan( 'sitemeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s", $perfrollback_like ) );
}
$perfrollback_scan( 'usermeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $perfrollback_like ) );
foreach ( (array) glob( wp_upload_dir( null, false )['basedir'] . '/*perfrollback*' ) as $perfrollback_path ) {
	$perfrollback_found[] = 'uploads:' . basename( (string) $perfrollback_path );
}

$perfrollback_found = array_values( array_unique( $perfrollback_found ) );
sort( $perfrollback_found );
echo wp_json_encode( $perfrollback_found );
