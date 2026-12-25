<?php
/**
 * An item's version, read from its header (SPEC §9).
 *
 * @package Performant\PluginRollback
 */

namespace Performant\PluginRollback;

/**
 * Reads versions the way core does. Missing or unreadable files give '' ("unknown"): this runs inside
 * upgrader hooks, so it must never throw or warn (SPEC §6.4).
 */
final class Versions {

	/**
	 * Version of a plugin, from its main file's header.
	 *
	 * @param string $main_file_path Path to the main file, or a single-file plugin.
	 */
	public static function plugin( string $main_file_path ): string {
		return self::header( $main_file_path );
	}

	/**
	 * Version of a theme, from the Version header of its style.css.
	 *
	 * @param string $theme_dir Path to the theme folder.
	 */
	public static function theme( string $theme_dir ): string {
		return self::header( $theme_dir . '/style.css' );
	}

	/**
	 * Where an item's main file is, given the plugin's folder and basename.
	 *
	 * @param string $folder   Folder the plugin is in (the plugins folder for a single-file plugin).
	 * @param string $basename Plugin basename, such as akismet/akismet.php or hello.php.
	 */
	public static function main_file( string $folder, string $basename ): string {
		return $folder . '/' . basename( $basename );
	}

	/**
	 * The Version header of a file.
	 *
	 * @param string $path File path.
	 */
	private static function header( string $path ): string {
		// get_file_data() opens the file without a guard, so check first: a missing file must not warn.
		if ( ! is_readable( $path ) ) {
			return '';
		}
		$data = get_file_data( $path, array( 'Version' => 'Version' ) );
		return (string) $data['Version'];
	}
}
