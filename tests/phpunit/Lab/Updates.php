<?php
/**
 * Lab: run WordPress's real upgraders against local zips.
 *
 * @package Performant\PluginRollback
 */

namespace Performant\PluginRollback\Tests\Lab;

use Automatic_Upgrader_Skin;
use Plugin_Upgrader;
use Theme_Upgrader;

require_once ABSPATH . 'wp-admin/includes/file.php';
require_once ABSPATH . 'wp-admin/includes/misc.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
require_once ABSPATH . 'wp-admin/includes/theme.php';
require_once ABSPATH . 'wp-admin/includes/update.php';
require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

/**
 * Core's download_package() returns a local path as is, so nothing is downloaded.
 */
final class Updates {

	/**
	 * Skin of the last run, for its messages and errors.
	 *
	 * @var \WP_Upgrader_Skin|null
	 */
	public static $last_skin = null;

	/**
	 * Update one plugin from a local zip.
	 *
	 * @param string $basename Plugin basename.
	 * @param string $zip      Zip path.
	 * @param string $mode     'manual' or 'auto'.
	 * @return mixed Result of Plugin_Upgrader::upgrade().
	 */
	public static function plugin( string $basename, string $zip, string $mode = 'manual' ) {
		return self::with_packages( 'plugins', array( $basename => $zip ), $mode, static fn( $skin ) => ( new Plugin_Upgrader( $skin ) )->upgrade( $basename ) );
	}

	/**
	 * Update several plugins in one call.
	 *
	 * @param array<string,string> $basename_to_zip Basename => zip path.
	 * @return mixed Result of Plugin_Upgrader::bulk_upgrade().
	 */
	public static function bulk_plugins( array $basename_to_zip ) {
		return self::with_packages( 'plugins', $basename_to_zip, 'manual', static fn( $skin ) => ( new Plugin_Upgrader( $skin ) )->bulk_upgrade( array_keys( $basename_to_zip ) ) );
	}

	/**
	 * Bulk update where only some of the requested plugins have an update offered, as core does
	 * when a plugin in the list has no update any more (the others are skipped before the install).
	 *
	 * @param array<string,string> $offered   Basename => zip path, for the plugins that have an update.
	 * @param string[]             $requested Basenames the bulk run is asked to update.
	 * @return mixed Result of Plugin_Upgrader::bulk_upgrade().
	 */
	public static function bulk_plugins_requested( array $offered, array $requested ) {
		return self::with_packages( 'plugins', $offered, 'manual', static fn( $skin ) => ( new Plugin_Upgrader( $skin ) )->bulk_upgrade( $requested ) );
	}

	/**
	 * Update one theme from a local zip.
	 *
	 * @param string $stylesheet Theme folder.
	 * @param string $zip        Zip path.
	 * @param string $mode       'manual' or 'auto'.
	 * @return mixed Result of Theme_Upgrader::upgrade().
	 */
	public static function theme( string $stylesheet, string $zip, string $mode = 'manual' ) {
		return self::with_packages( 'themes', array( $stylesheet => $zip ), $mode, static fn( $skin ) => ( new Theme_Upgrader( $skin ) )->upgrade( $stylesheet ) );
	}

	/**
	 * Inject the packages, run the upgrade, remove the injection.
	 *
	 * @param string   $type     'plugins' or 'themes'.
	 * @param array    $packages Key => zip path.
	 * @param string   $mode     'manual' or 'auto'.
	 * @param callable $run      Receives the skin.
	 * @return mixed
	 */
	private static function with_packages( string $type, array $packages, string $mode, callable $run ) {
		// The test run's user may not own wp-content, which would make core ask for FTP credentials.
		$direct = static fn() => 'direct';
		add_filter( 'filesystem_method', $direct );
		WP_Filesystem();

		$response = array();
		foreach ( $packages as $key => $zip ) {
			$item = array(
				'package'     => $zip,
				'new_version' => '99',
			);
			if ( 'plugins' === $type ) {
				$item += array(
					'slug'   => dirname( $key ),
					'plugin' => $key,
				);
				$item  = (object) $item;
			} else {
				$item['theme'] = $key;
			}
			$response[ $key ] = $item;
		}

		$inject = static function ( $value ) use ( $response ) {
			$value           = is_object( $value ) ? $value : new \stdClass();
			$value->response = $response;
			return $value;
		};
		add_filter( "site_transient_update_$type", $inject );

		if ( 'auto' === $mode ) {
			foreach ( $response as $item ) {
				do_action(
					'pre_auto_update', // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's hook.
					rtrim( $type, 's' ),
					$item,
					WP_CONTENT_DIR . '/' . $type
				);
			}
		}
		$skin = new Automatic_Upgrader_Skin();

		self::$last_skin = $skin;
		// After an update core re-checks for updates over HTTP; the lab makes no request.
		$refresh = array( 'wp_version_check', 'wp_update_plugins', 'wp_update_themes' );
		foreach ( $refresh as $callback ) {
			remove_action( 'upgrader_process_complete', $callback, 10 );
		}

		try {
			return $run( $skin );
		} finally {
			remove_filter( "site_transient_update_$type", $inject );
			remove_filter( 'filesystem_method', $direct );
			foreach ( $refresh as $callback ) {
				add_action( 'upgrader_process_complete', $callback, 10, 0 );
			}
		}
	}
}
