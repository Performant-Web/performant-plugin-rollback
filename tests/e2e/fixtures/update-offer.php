<?php
/**
 * Test-only mu-plugin for the e2e restore specs: offers fixture plugins' 1.1 from a local zip.
 * Core's WP_Upgrader::download_package() uses a local file as is, so nothing is downloaded.
 *
 * @package Performant\PluginRollback
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- A test-only fixture.

add_filter(
	'site_transient_update_plugins',
	static function ( $value ) {
		if ( ! is_object( $value ) ) {
			$value = new stdClass();
		}
		// perfrb-e2e is restore.spec.ts's; the others are restore-several.spec.ts's.
		foreach ( array( 'perfrb-e2e', 'perfrb-e2e-a', 'perfrb-e2e-b', 'perfrb-e2e-c' ) as $slug ) {
			$zip = WP_CONTENT_DIR . '/' . $slug . '-1.1.zip';
			if ( ! is_file( $zip ) ) {
				continue;
			}
			$value->response[ $slug . '/' . $slug . '.php' ] = (object) array(
				'id'          => $slug,
				'slug'        => $slug,
				'plugin'      => $slug . '/' . $slug . '.php',
				'new_version' => '1.1',
				'package'     => $zip,
			);
		}
		return $value;
	}
);
