<?php
/**
 * Test-only mu-plugin for tests/e2e/restore.spec.ts: offers fixture plugin perfrb-e2e 1.1 from a local zip.
 * Core's WP_Upgrader::download_package() uses a local file as is, so nothing is downloaded.
 *
 * @package Performant\PluginRollback
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- A test-only fixture.

add_filter(
	'site_transient_update_plugins',
	static function ( $value ) {
		$zip = WP_CONTENT_DIR . '/perfrb-e2e-1.1.zip';
		if ( ! is_file( $zip ) ) {
			return $value;
		}
		if ( ! is_object( $value ) ) {
			$value = new stdClass();
		}
		$value->response['perfrb-e2e/perfrb-e2e.php'] = (object) array(
			'id'          => 'perfrb-e2e',
			'slug'        => 'perfrb-e2e',
			'plugin'      => 'perfrb-e2e/perfrb-e2e.php',
			'new_version' => '1.1',
			'package'     => $zip,
		);
		return $value;
	}
);
