<?php
/**
 * Makes one item's copy from the files on the server (SPEC §9 Copier, F1, F2).
 *
 * @package Performant\PluginRollback
 */

namespace Performant\PluginRollback;

use Throwable;

/**
 * Never throws and never returns a WP_Error: it runs inside upgrader hooks, where a failure
 * would block the update (SPEC §6.4). It makes no outside request (SPEC §6.1).
 */
final class Copier {

	/**
	 * Where copies live.
	 *
	 * @var CopyStore
	 */
	private CopyStore $store;

	/**
	 * Filesystem and space checks.
	 *
	 * @var FilesystemCheck
	 */
	private FilesystemCheck $check;

	/**
	 * Constructor.
	 *
	 * @param CopyStore|null       $store Copy store; the default one when null.
	 * @param FilesystemCheck|null $check Filesystem check; built on the store when null.
	 */
	public function __construct( ?CopyStore $store = null, ?FilesystemCheck $check = null ) {
		$this->store = $store ?? new CopyStore();
		$this->check = $check ?? new FilesystemCheck( $this->store );
	}

	/**
	 * Copy an item's current files, replacing its older copy.
	 *
	 * @param string $type `plugin` or `theme`.
	 * @param string $slug Plugin basename or theme stylesheet.
	 * @return array{kept: bool, code: string, reason: string, version: string}
	 */
	public function copy( string $type, string $slug ): array {
		$staged = '';
		try {
			return $this->run( $type, $slug, $staged );
		} catch ( Throwable $e ) {
			$this->discard( $staged );
			return $this->fail( 'copy-failed', $e->getMessage() );
		}
	}

	/**
	 * The steps, in order.
	 *
	 * @param string $type   Item type.
	 * @param string $slug   Item slug.
	 * @param string $staged Set to the staging folder once made, so a failure can clean it.
	 * @throws \RuntimeException When copying or moving fails; copy() turns it into a result.
	 * @return array{kept: bool, code: string, reason: string, version: string}
	 */
	private function run( string $type, string $slug, string &$staged ): array {
		$status = $this->check->status();
		if ( ! $status['copies'] ) {
			return $this->fail( $status['code'], $status['reason'] );
		}
		if ( 'plugin' === $type && plugin_basename( PERFROLLBACK_FILE ) === $slug ) {
			return $this->fail( 'self', __( 'This plugin is never copied while it updates itself.', 'performant-plugin-rollback' ) );
		}
		if ( apply_filters( 'perfrollback_skip_item', false, $type, $slug ) ) {
			return $this->fail( 'skipped', __( 'Left out by a filter', 'performant-plugin-rollback' ) );
		}
		$this->store->path( $type, $slug ); // Refuses unsafe or unknown items.
		$source = $this->source( $type, $slug );
		if ( ! file_exists( $source ) ) {
			return $this->fail( 'copy-failed', __( 'the files to copy were not found', 'performant-plugin-rollback' ) );
		}
		if ( ! $this->check->has_space( $this->check->folder_size( $source ) ) ) {
			return $this->fail( 'no-space', __( 'not enough disk space', 'performant-plugin-rollback' ) );
		}
		$staged = $this->store->staging();
		$this->copy_files( $source, $staged );
		$version = $this->staged_version( $type, $slug, $staged );
		if ( '' === $version ) {
			throw new \RuntimeException( esc_html__( 'the copy has no readable main file', 'performant-plugin-rollback' ) );
		}
		if ( ! $this->store->replace( $type, $slug, $staged ) ) {
			throw new \RuntimeException( esc_html__( 'the copy could not be moved into place', 'performant-plugin-rollback' ) );
		}
		$staged = '';
		return array(
			'kept'    => true,
			'code'    => 'ok',
			'reason'  => '',
			'version' => $version,
		);
	}

	/**
	 * Where the item's files are now.
	 *
	 * @param string $type Item type.
	 * @param string $slug Item slug.
	 */
	private function source( string $type, string $slug ): string {
		if ( 'theme' === $type ) {
			return wp_normalize_path( get_theme_root( $slug ) . '/' . $slug );
		}
		$dir = dirname( $slug );
		return wp_normalize_path( WP_PLUGIN_DIR . '/' . ( '.' === $dir ? $slug : $dir ) );
	}

	/**
	 * Copy a folder, or a single file, into the staging folder.
	 *
	 * @param string $source Folder or file.
	 * @param string $staged Staging folder.
	 * @throws \RuntimeException When the copy fails.
	 */
	private function copy_files( string $source, string $staged ): void {
		global $wp_filesystem;
		if ( is_dir( $source ) ) {
			$result = copy_dir( $source, $staged );
			if ( is_wp_error( $result ) ) {
				throw new \RuntimeException( esc_html( $result->get_error_message() ) );
			}
			return;
		}
		if ( ! $wp_filesystem->copy( $source, $staged . '/' . basename( $source ) ) ) {
			throw new \RuntimeException( esc_html__( 'a file could not be copied', 'performant-plugin-rollback' ) );
		}
	}

	/**
	 * The version read from the staged copy; '' when the main file is missing or has none.
	 *
	 * @param string $type   Item type.
	 * @param string $slug   Item slug.
	 * @param string $staged Staging folder.
	 */
	private function staged_version( string $type, string $slug, string $staged ): string {
		if ( 'theme' === $type ) {
			return Versions::theme( $staged );
		}
		return Versions::plugin( Versions::main_file( $staged, $slug ) );
	}

	/**
	 * Delete a staging folder, quietly.
	 *
	 * @param string $staged Staging folder, or ''.
	 */
	private function discard( string $staged ): void {
		global $wp_filesystem;
		if ( '' !== $staged && ! empty( $wp_filesystem ) ) {
			$wp_filesystem->delete( $staged, true );
		}
	}

	/**
	 * A not-kept result.
	 *
	 * @param string $code   Short code.
	 * @param string $reason Why, in words.
	 * @return array{kept: bool, code: string, reason: string, version: string}
	 */
	private function fail( string $code, string $reason ): array {
		return array(
			'kept'    => false,
			'code'    => $code,
			'reason'  => $reason,
			'version' => '',
		);
	}
}
