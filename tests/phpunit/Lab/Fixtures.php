<?php
/**
 * Lab: fixture plugins and themes, built as zips at test time.
 *
 * @package Performant\PluginRollback
 */

namespace Performant\PluginRollback\Tests\Lab;

use ZipArchive;

/**
 * Builds zip packages in a temporary folder (nothing binary is committed) and puts versions in place.
 */
final class Fixtures {

	/**
	 * Folder holding the built zips.
	 *
	 * @var string
	 */
	private string $dir;

	public function __construct() {
		$this->dir = trailingslashit( get_temp_dir() ) . 'perfrb-lab-' . wp_generate_password( 8, false );
		wp_mkdir_p( $this->dir );
	}

	/**
	 * Delete the built zips.
	 */
	public function cleanup(): void {
		foreach ( (array) glob( $this->dir . '/*' ) as $file ) {
			wp_delete_file( $file );
		}
		rmdir( $this->dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Test temp folder.
	}

	/**
	 * Files of a plugin version, relative to the plugins folder.
	 *
	 * @param string $slug    Folder name, or a file name ending in .php for a single-file plugin.
	 * @param string $version Version.
	 * @return array<string,string> Path => contents.
	 */
	public function plugin_files( string $slug, string $version ): array {
		if ( str_ends_with( $slug, '.php' ) ) {
			return array( $slug => $this->plugin_header( $slug, $version ) );
		}
		$main = 'PerfRB-Upper' === $slug ? 'perfrb-upper' : $slug; // Main file name differs in case from the folder.
		return array(
			"$slug/$main.php"  => $this->plugin_header( $slug, $version ),
			"$slug/readme.txt" => "Version $version\n",
		);
	}

	/**
	 * Zip of a plugin version; returns its path.
	 *
	 * @param string $slug    Folder name, or a .php file name.
	 * @param string $version Version.
	 */
	public function plugin_zip( string $slug, string $version ): string {
		return $this->zip( "plugin-$slug-$version", $this->plugin_files( $slug, $version ) );
	}

	/**
	 * Put a plugin version in place in the plugins folder.
	 *
	 * @param string $slug    Folder name, or a .php file name.
	 * @param string $version Version.
	 * @return string Plugin basename.
	 */
	public function install_plugin( string $slug, string $version ): string {
		$this->write_all( WP_PLUGIN_DIR, $this->plugin_files( $slug, $version ), str_ends_with( $slug, '.php' ) ? null : $slug );
		wp_clean_plugins_cache();
		$files = array_keys( $this->plugin_files( $slug, $version ) );
		return $files[0];
	}

	/**
	 * Files of a theme version.
	 *
	 * @param string $stylesheet Theme folder.
	 * @param string $version    Version.
	 * @return array<string,string> Path => contents.
	 */
	public function theme_files( string $stylesheet, string $version ): array {
		$css = "/*\nTheme Name: $stylesheet\nVersion: $version\n";
		if ( str_ends_with( $stylesheet, '-child' ) ) {
			$css .= "Template: perfrb-fixture-theme\n";
		}
		return array(
			"$stylesheet/style.css" => $css . "*/\n",
			"$stylesheet/index.php" => "<?php\n// Fixture theme $version.\n",
		);
	}

	/**
	 * Zip of a theme version; returns its path.
	 *
	 * @param string $stylesheet Theme folder.
	 * @param string $version    Version.
	 */
	public function theme_zip( string $stylesheet, string $version ): string {
		return $this->zip( "theme-$stylesheet-$version", $this->theme_files( $stylesheet, $version ) );
	}

	/**
	 * Put a theme version in place in the themes folder.
	 *
	 * @param string $stylesheet Theme folder.
	 * @param string $version    Version.
	 */
	public function install_theme( string $stylesheet, string $version ): void {
		$this->write_all( get_theme_root(), $this->theme_files( $stylesheet, $version ), $stylesheet );
		wp_clean_themes_cache();
	}

	/**
	 * Files of a large theme version: the usual two, plus incompressible files.
	 *
	 * @param string $stylesheet Theme folder.
	 * @param string $version    Version.
	 * @param int    $megabytes  Total size of the extra files, in 10 MB files.
	 * @return array<string,string> Path => contents.
	 */
	public function large_theme_files( string $stylesheet, string $version, int $megabytes ): array {
		$files = $this->theme_files( $stylesheet, $version );
		$blobs = intdiv( $megabytes, 10 );
		for ( $i = 0; $i < $blobs; $i++ ) {
			$files[ "$stylesheet/assets/blob-$i.bin" ] = $this->incompressible( "perfrb-blob-$i", 10 * 1024 * 1024 );
		}
		return $files;
	}

	/**
	 * Bytes that do not compress and are the same on every run: chained SHA-256 blocks from a seed.
	 *
	 * @param string $seed  Seed; different seeds give different bytes.
	 * @param int    $bytes Length.
	 */
	private function incompressible( string $seed, int $bytes ): string {
		$blocks = array();
		$block  = $seed;
		for ( $length = 0; $length < $bytes; $length += 32 ) {
			$block    = hash( 'sha256', $block, true );
			$blocks[] = $block;
		}
		return substr( implode( '', $blocks ), 0, $bytes );
	}

	/**
	 * Zip of a large theme version; returns its path.
	 *
	 * @param string $stylesheet Theme folder.
	 * @param string $version    Version.
	 * @param int    $megabytes  Size of the extra files.
	 */
	public function large_theme_zip( string $stylesheet, string $version, int $megabytes ): string {
		return $this->zip( "theme-$stylesheet-$version", $this->large_theme_files( $stylesheet, $version, $megabytes ) );
	}

	/**
	 * Put a large theme version in place.
	 *
	 * @param string $stylesheet Theme folder.
	 * @param string $version    Version.
	 * @param int    $megabytes  Size of the extra files.
	 */
	public function install_large_theme( string $stylesheet, string $version, int $megabytes ): void {
		$this->write_all( get_theme_root(), $this->large_theme_files( $stylesheet, $version, $megabytes ), $stylesheet );
		wp_clean_themes_cache();
	}

	/**
	 * Delete a theme folder, with its subfolders.
	 *
	 * @param string $stylesheet Theme folder.
	 */
	public function remove_theme( string $stylesheet ): void {
		$dir = get_theme_root() . '/' . $stylesheet;
		if ( is_dir( $dir ) ) {
			global $wp_filesystem;
			WP_Filesystem();
			$wp_filesystem->delete( $dir, true );
		}
		wp_clean_themes_cache();
	}

	/**
	 * Write files under a root, replacing a previous version of the folder.
	 *
	 * @param string      $root   Root folder.
	 * @param array       $files  Path => contents.
	 * @param string|null $folder Folder to clear first, if any.
	 */
	private function write_all( string $root, array $files, ?string $folder ): void {
		if ( null !== $folder && is_dir( "$root/$folder" ) ) {
			foreach ( (array) glob( "$root/$folder/*" ) as $old ) {
				wp_delete_file( $old );
			}
		}
		foreach ( $files as $path => $contents ) {
			wp_mkdir_p( dirname( "$root/$path" ) );
			file_put_contents( "$root/$path", $contents ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.
		}
	}

	/**
	 * Build a zip.
	 *
	 * @param string $name  File name stem.
	 * @param array  $files Path => contents.
	 */
	private function zip( string $name, array $files ): string {
		$path = "{$this->dir}/$name.zip";
		$zip  = new ZipArchive();
		$zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE );
		foreach ( $files as $file => $contents ) {
			$zip->addFromString( $file, $contents );
		}
		$zip->close();
		return $path;
	}

	/**
	 * Plugin main file contents.
	 *
	 * @param string $slug    Slug, for the name.
	 * @param string $version Version.
	 */
	private function plugin_header( string $slug, string $version ): string {
		return "<?php\n/**\n * Plugin Name: $slug\n * Version: $version\n */\n";
	}
}
