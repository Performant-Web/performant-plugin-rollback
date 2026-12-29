<?php
/**
 * Test-only mu-plugin for older-version.spec.ts: a w.org record for perfrb-directory, a plugins_api answer
 * with versions 1.0, 1.1 and 1.2, and a local zip of 1.0 served instead of a download. No real network.
 *
 * @package Performant\PluginRollback
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- A test-only fixture.

const PERFRB_DIRECTORY_URL = 'https://downloads.wordpress.org/plugin/perfrb-directory.%s.zip';

add_filter(
	'site_transient_update_plugins',
	static function ( $value ) {
		if ( ! is_object( $value ) ) {
			$value = new stdClass();
		}
		if ( ! isset( $value->no_update ) || ! is_array( $value->no_update ) ) {
			$value->no_update = array();
		}
		$value->no_update['perfrb-directory/perfrb-directory.php'] = (object) array(
			'id'          => 'w.org/plugins/perfrb-directory',
			'slug'        => 'perfrb-directory',
			'plugin'      => 'perfrb-directory/perfrb-directory.php',
			'new_version' => '1.2',
		);
		return $value;
	}
);

add_filter(
	'plugins_api',
	static function ( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || 'perfrb-directory' !== ( $args->slug ?? '' ) ) {
			return $result;
		}
		return (object) array(
			'name'     => 'PerfRB Directory',
			'slug'     => 'perfrb-directory',
			'versions' => array(
				'1.0' => sprintf( PERFRB_DIRECTORY_URL, '1.0' ),
				'1.1' => sprintf( PERFRB_DIRECTORY_URL, '1.1' ),
				'1.2' => sprintf( PERFRB_DIRECTORY_URL, '1.2' ),
			),
		);
	},
	10,
	3
);

add_filter(
	'upgrader_pre_download',
	static function ( $reply ) {
		$zip = WP_CONTENT_DIR . '/perfrb-directory-1.0.zip';
		if ( ! is_file( $zip ) ) {
			return $reply;
		}
		$copy = wp_tempnam( 'perfrb-directory.zip' ); // Unpacking deletes the file it is given.
		copy( $zip, $copy );
		return $copy;
	}
);
