<?php
/**
 * Where copies live, the access guard, one copy per item, safe paths (SPEC §9 Copies, §13).
 *
 * @package Performant\PluginRollback
 */

namespace Performant\PluginRollback;

use InvalidArgumentException;

/**
 * Owns the copy folder. Every path it hands out or touches is checked to be inside the root.
 */
final class CopyStore {

	private const STAGING = '.staging';

	/**
	 * Option holding this install's random folder name part (not autoloaded; removed on uninstall).
	 */
	public const KEY_OPTION = 'perfrollback_store_key';

	/**
	 * The copy folder: outside plugins, themes and uploads. Its name carries a random key, so a visitor
	 * cannot guess the path to a copy on a server that ignores the guard files (SPEC §15.1).
	 */
	public function root(): string {
		return wp_normalize_path( WP_CONTENT_DIR . '/perfrollback-copies-' . $this->key() );
	}

	/**
	 * This install's random key, made once and kept. Two installs never share a folder name.
	 */
	public function key(): string {
		$key = get_option( self::KEY_OPTION, '' );
		if ( ! is_string( $key ) || '' === $key ) {
			add_option( self::KEY_OPTION, wp_generate_password( 16, false ), '', false );
			// Another request may have written the key first; keep whichever one is stored.
			$key = get_option( self::KEY_OPTION, '' );
		}
		return is_string( $key ) ? $key : '';
	}

	/**
	 * Create the root and its guard files; rewrites any that are missing. Safe to repeat.
	 *
	 * @return bool False when something could not be written.
	 */
	public function ensure(): bool {
		$fs = $this->fs();
		if ( ! $fs ) {
			return false;
		}
		$root = $this->root();
		$ok   = true;
		foreach ( array( $root, "$root/plugins", "$root/themes" ) as $dir ) {
			if ( ! $fs->is_dir( $dir ) && ! $fs->mkdir( $dir ) ) {
				$ok = false;
			}
		}
		$guards = array(
			"$root/index.php"         => "<?php // Silence is golden.\n",
			"$root/plugins/index.php" => "<?php // Silence is golden.\n",
			"$root/themes/index.php"  => "<?php // Silence is golden.\n",
			"$root/.htaccess"         => "Require all denied\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n",
		);
		foreach ( $guards as $file => $contents ) {
			if ( ! $fs->exists( $file ) && ! $fs->put_contents( $file, $contents ) ) {
				$ok = false;
			}
		}
		return $ok;
	}

	/**
	 * Folder of an item's copy.
	 *
	 * @param string $type `plugin` or `theme`.
	 * @param string $slug Plugin basename or theme stylesheet.
	 * @throws InvalidArgumentException When the item is not an installed, safe, other item.
	 */
	public function path( string $type, string $slug ): string {
		if ( 'plugin' === $type ) {
			$folder = $this->plugin_folder( $slug );
			$base   = $this->root() . '/plugins';
		} elseif ( 'theme' === $type ) {
			$folder = $slug;
			$base   = $this->root() . '/themes';
			if ( ! $this->safe_name( $slug ) || ! wp_get_theme( $slug )->exists() ) {
				throw new InvalidArgumentException( 'Unknown theme.' );
			}
		} else {
			throw new InvalidArgumentException( 'Unknown item type.' );
		}
		return $this->inside( "$base/$folder" );
	}

	/**
	 * Whether the item has a copy.
	 *
	 * @param string $type `plugin` or `theme`.
	 * @param string $slug Plugin basename or theme stylesheet.
	 */
	public function has( string $type, string $slug ): bool {
		$fs = $this->fs();
		return $fs && $fs->is_dir( $this->path( $type, $slug ) );
	}

	/**
	 * A new empty folder to build a copy in.
	 *
	 * @throws InvalidArgumentException When it cannot be created.
	 */
	public function staging(): string {
		$fs  = $this->fs();
		$dir = $this->root() . '/' . self::STAGING;
		$new = $this->inside( $dir . '/' . wp_generate_password( 12, false ) );
		if ( ! $fs || ( ! $fs->is_dir( $dir ) && ! $fs->mkdir( $dir ) ) || ! $fs->mkdir( $new ) ) {
			throw new InvalidArgumentException( 'Cannot create the staging folder.' );
		}
		return $new;
	}

	/**
	 * Move a finished staged copy into place. The older copy goes only after the move worked.
	 *
	 * @param string $type   `plugin` or `theme`.
	 * @param string $slug   Plugin basename or theme stylesheet.
	 * @param string $staged Folder from staging().
	 * @return bool False when the move failed; the older copy is then still in place.
	 */
	public function replace( string $type, string $slug, string $staged ): bool {
		$fs = $this->fs();
		if ( ! $fs ) {
			return false;
		}
		$dest   = $this->path( $type, $slug );
		$staged = $this->inside( $staged );
		if ( ! $fs->is_dir( $staged ) ) {
			return false;
		}
		if ( ! $fs->exists( $dest ) ) {
			return $fs->move( $staged, $dest );
		}
		$aside = $this->inside( $this->root() . '/' . self::STAGING . '/old-' . wp_generate_password( 12, false ) );
		if ( ! $fs->move( $dest, $aside ) ) {
			return false;
		}
		if ( ! $fs->move( $staged, $dest ) ) {
			$fs->move( $aside, $dest );
			return false;
		}
		$fs->delete( $aside, true );
		return true;
	}

	/**
	 * Delete an item's copy.
	 *
	 * @param string $type `plugin` or `theme`.
	 * @param string $slug Plugin basename or theme stylesheet.
	 * @return bool True when no copy is left.
	 */
	public function remove( string $type, string $slug ): bool {
		$fs   = $this->fs();
		$path = $this->path( $type, $slug );
		if ( ! $fs ) {
			return false;
		}
		return ! $fs->exists( $path ) || $fs->delete( $path, true );
	}

	/**
	 * Delete the copy of an item that is no longer installed (it was just deleted).
	 *
	 * Builds the same folder name as path() with the same safety checks, but does not need the item
	 * to be installed.
	 *
	 * @param string $type `plugin` or `theme`.
	 * @param string $slug Plugin basename or theme stylesheet.
	 * @return bool True when no copy is left.
	 */
	public function remove_deleted( string $type, string $slug ): bool {
		try {
			if ( 'plugin' === $type ) {
				$dir    = dirname( $slug );
				$folder = '.' === $dir ? pathinfo( $slug, PATHINFO_FILENAME ) : $dir;
				if ( ! $this->safe_name( $folder ) || ( '.' !== $dir && ! $this->safe_name( basename( $slug ) ) ) || plugin_basename( PERFROLLBACK_FILE ) === $slug ) {
					return false;
				}
				$path = $this->inside( $this->root() . "/plugins/$folder" );
			} elseif ( 'theme' === $type && $this->safe_name( $slug ) ) {
				$path = $this->inside( $this->root() . "/themes/$slug" );
			} else {
				return false;
			}
		} catch ( InvalidArgumentException $e ) {
			return false;
		}
		$fs = $this->fs();
		if ( ! $fs ) {
			return false;
		}
		return ! $fs->exists( $path ) || $fs->delete( $path, true );
	}

	/**
	 * Folder name of an installed plugin, after the safety checks.
	 *
	 * @param string $basename Plugin basename.
	 * @throws InvalidArgumentException When refused.
	 */
	private function plugin_folder( string $basename ): string {
		$dir    = dirname( $basename );
		$folder = '.' === $dir ? pathinfo( $basename, PATHINFO_FILENAME ) : $dir;
		if ( ! $this->safe_name( $folder ) || ( '.' !== $dir && ! $this->safe_name( basename( $basename ) ) ) ) {
			throw new InvalidArgumentException( 'Unsafe plugin name.' );
		}
		if ( plugin_basename( PERFROLLBACK_FILE ) === $basename ) {
			throw new InvalidArgumentException( 'This plugin is never copied or restored.' );
		}
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		if ( ! array_key_exists( $basename, get_plugins() ) ) {
			throw new InvalidArgumentException( 'Plugin is not installed.' );
		}
		return $folder;
	}

	/**
	 * A single path part: letters, digits, dot, dash, underscore; not . or ..
	 *
	 * @param string $name Name.
	 */
	private function safe_name( string $name ): bool {
		return 1 === preg_match( '/^[A-Za-z0-9._-]+$/', $name ) && '.' !== $name && '..' !== $name;
	}

	/**
	 * The path, after checking it is inside the root (symlinks resolved on the part that exists).
	 *
	 * @param string $path Path.
	 * @throws InvalidArgumentException When outside.
	 */
	private function inside( string $path ): string {
		$path = wp_normalize_path( $path );
		if ( str_contains( '/' . $path . '/', '/../' ) || 0 !== strpos( $this->resolve( $path ) . '/', $this->resolve( $this->root() ) . '/' ) ) {
			throw new InvalidArgumentException( 'Path outside the copy folder.' );
		}
		return $path;
	}

	/**
	 * The real path of the part that exists, plus the part that does not yet.
	 *
	 * @param string $path Normalized path.
	 */
	private function resolve( string $path ): string {
		$rest = '';
		while ( '/' !== $path && '' !== $path && false === realpath( $path ) ) {
			$rest = '/' . basename( $path ) . $rest;
			$path = dirname( $path );
		}
		$real = realpath( $path );
		return ( false === $real ? '' : wp_normalize_path( $real ) ) . $rest;
	}

	/**
	 * The filesystem; null when it is not the direct method (FilesystemCheck reports that).
	 *
	 * @return \WP_Filesystem_Base|null
	 */
	private function fs() {
		global $wp_filesystem;
		if ( empty( $wp_filesystem ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			WP_Filesystem();
		}
		return empty( $wp_filesystem ) ? null : $wp_filesystem;
	}
}
