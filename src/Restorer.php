<?php
/**
 * Puts one item's copy back, all or nothing (SPEC §9 Restorer, §6.3, flow 3).
 *
 * @package Performant\PluginRollback
 */

namespace Performant\PluginRollback;

use Throwable;

/**
 * Works in `.`-prefixed siblings of the target, which core's plugin and theme lists skip, so a half-done
 * folder is never listed. It makes no outside request and never uses Plugin_Upgrader (SPEC §6.1).
 * The confirm step and the capability check belong to its callers.
 */
final class Restorer {

	private const NEW_PREFIX = '.perfrollback-new-';
	private const OLD_PREFIX = '.perfrollback-old-';

	/**
	 * Where copies live.
	 *
	 * @var CopyStore
	 */
	private CopyStore $store;

	/**
	 * Whether restores can run.
	 *
	 * @var FilesystemCheck
	 */
	private FilesystemCheck $check;

	/**
	 * Whether a copy can be restored.
	 *
	 * @var CopyVerifier
	 */
	private CopyVerifier $verifier;

	/**
	 * The update log.
	 *
	 * @var UpdateLog
	 */
	private UpdateLog $log;

	/**
	 * Defaults are the plugin's own parts; tests pass fixtures.
	 *
	 * @param CopyStore|null       $store    Copy store.
	 * @param FilesystemCheck|null $check    Filesystem check.
	 * @param CopyVerifier|null    $verifier Copy verifier.
	 * @param UpdateLog|null       $log      Update log.
	 */
	public function __construct( ?CopyStore $store = null, ?FilesystemCheck $check = null, ?CopyVerifier $verifier = null, ?UpdateLog $log = null ) {
		$this->store    = $store ?? new CopyStore();
		$this->check    = $check ?? new FilesystemCheck( $this->store );
		$this->log      = $log ?? new UpdateLog();
		$this->verifier = $verifier ?? new CopyVerifier( $this->store, $this->log );
	}

	/**
	 * Restore the item's copy over the installed version.
	 *
	 * @param string $type `plugin` or `theme`.
	 * @param string $slug Plugin basename or theme stylesheet.
	 * @return array{ok: bool, code: string, reason: string, from: string, to: string}
	 */
	public function restore( string $type, string $slug ): array {
		$status = $this->check->status();
		if ( ! $status['restores'] ) {
			return $this->result( false, $status['code'], $status['reason'] );
		}
		if ( 'plugin' === $type && plugin_basename( PERFROLLBACK_FILE ) === $slug ) {
			return $this->result( false, 'self', __( 'This plugin is never restored while it updates itself.', 'performant-plugin-rollback' ) );
		}
		$verdict = $this->verifier->verify( $type, $slug );
		if ( ! $verdict['ok'] ) {
			return $this->result( false, $verdict['code'], $verdict['reason'] );
		}
		$target = $this->target( $type, $slug );
		$from   = $this->installed_version( $type, $slug, $target );
		$name   = $this->name( $type, $slug );
		try {
			$failed = $this->swap( $type, $slug, $target );
		} catch ( Throwable $e ) {
			unset( $e );
			$failed = array( 'restore-failed', __( 'an unexpected error stopped it', 'performant-plugin-rollback' ) );
		}
		if ( null !== $failed ) {
			return $this->failure( $failed, $from, $verdict['version'] );
		}
		$this->finish( $type, $slug, $target, $name, $from, $verdict['version'] );
		return $this->result( true, 'ok', '', $from, $verdict['version'] );
	}

	/**
	 * Swap an unpacked folder in for an installed plugin (F10, SPEC §6.3). The local copy is not read, kept or removed.
	 * The caller has checked the filesystem and the folder.
	 *
	 * @param string $basename Plugin basename, in a folder of its own.
	 * @param string $source   Folder holding the version to put in place.
	 * @return array{0: string, 1: string}|null Null on success, else the failed step's code and cause.
	 */
	public function swap_in( string $basename, string $source ): ?array {
		$target = $this->target( 'plugin', $basename );
		try {
			$failed = $this->swap( 'plugin', $basename, $target, $source );
		} catch ( Throwable $e ) {
			unset( $e );
			$failed = array( 'restore-failed', __( 'an unexpected error stopped it', 'performant-plugin-rollback' ) );
		}
		if ( null === $failed ) {
			$this->refresh( 'plugin', $target );
		}
		return $failed;
	}

	/**
	 * The sentence for a failed swap.
	 *
	 * @param string $cause Why, from the failed step.
	 */
	public static function failure_reason( string $cause ): string {
		return sprintf(
			/* translators: 1: why it failed, such as "the plugin folder could not be renamed". */
			__( 'The restore did not happen: %1$s. Your current version is unchanged.', 'performant-plugin-rollback' ),
			$cause
		);
	}

	/**
	 * The four steps. Returns null on success, else the failed step's code and cause.
	 *
	 * @param string      $type   Item type.
	 * @param string      $slug   Item slug.
	 * @param string      $target Installed path of the item.
	 * @param string|null $source Folder to copy from; the stored copy when null.
	 * @return array{0: string, 1: string}|null
	 */
	private function swap( string $type, string $slug, string $target, ?string $source = null ): ?array {
		$fs    = $this->fs();
		$fresh = $this->sibling( $target, self::NEW_PREFIX );
		$old   = $this->sibling( $target, self::OLD_PREFIX );
		// A leftover of an earlier restore, whose last step failed.
		$fs->delete( $old, true );
		$fs->delete( $fresh, true );

		if ( ! $this->copy_to( $type, $slug, $fresh, $source ) ) {
			$fs->delete( $fresh, true );
			return array( 'step-copy', $this->step_text( 'copy', $type ) );
		}
		if ( ! $fs->move( $target, $old ) ) {
			$fs->delete( $fresh, true );
			return array( 'step-rename-current', $this->step_text( 'rename', $type ) );
		}
		if ( ! $fs->move( $fresh, $target ) ) {
			$fs->move( $old, $target );
			$fs->delete( $fresh, true );
			return array( 'step-move-in', $this->step_text( 'move', $type ) );
		}
		$fs->delete( $old, true ); // A failure here still counts as restored; the next restore removes it.
		return null;
	}

	/**
	 * Step 1: copy the stored copy to the new sibling.
	 *
	 * @param string      $type   Item type.
	 * @param string      $slug   Item slug.
	 * @param string      $fresh  Path of the new sibling.
	 * @param string|null $source Folder to copy from; the stored copy when null.
	 */
	private function copy_to( string $type, string $slug, string $fresh, ?string $source = null ): bool {
		$stored = $source ?? $this->store->path( $type, $slug );
		if ( 'plugin' === $type && '.' === dirname( $slug ) ) {
			return $this->fs()->copy( Versions::main_file( $stored, $slug ), $fresh );
		}
		try {
			return ! is_wp_error( copy_dir( $stored, $fresh ) );
		} catch ( Throwable $e ) {
			unset( $e ); // The caller deletes what was written.
			return false;
		}
	}

	/**
	 * What happens after a swap that worked.
	 *
	 * @param string $type   Item type.
	 * @param string $slug   Item slug.
	 * @param string $target Installed path.
	 * @param string $name   Display name.
	 * @param string $from   Version that was installed.
	 * @param string $to     Version restored.
	 */
	private function finish( string $type, string $slug, string $target, string $name, string $from, string $to ): void {
		$this->refresh( $type, $target );
		$this->store->remove( $type, $slug );
		$this->log->add(
			array(
				'time'   => time(),
				'event'  => 'restore',
				'type'   => $type,
				'slug'   => $slug,
				'name'   => $name,
				'from'   => $from,
				'to'     => $to,
				'auto'   => false,
				'copy'   => 'none',
				'code'   => 'ok',
				'reason' => '',
			)
		);
		do_action( 'perfrollback_restored', $type, $slug, $from, $to );
	}

	/**
	 * Drop what PHP and WordPress cached about the old files.
	 *
	 * @param string $type   Item type.
	 * @param string $target Installed path.
	 */
	private function refresh( string $type, string $target ): void {
		if ( is_dir( $target ) && function_exists( 'wp_opcache_invalidate_directory' ) ) {
			wp_opcache_invalidate_directory( $target );
		} elseif ( function_exists( 'wp_opcache_invalidate' ) ) {
			wp_opcache_invalidate( $target, true );
		}
		if ( 'plugin' === $type ) {
			wp_clean_plugins_cache();
		} else {
			wp_clean_themes_cache();
		}
	}

	/**
	 * A failed-restore result, in plain words.
	 *
	 * @param array{0: string, 1: string} $failed Code and cause.
	 * @param string                      $from   Installed version.
	 * @param string                      $to     Copy's version.
	 * @return array{ok: bool, code: string, reason: string, from: string, to: string}
	 */
	private function failure( array $failed, string $from, string $to ): array {
		return $this->result( false, $failed[0], self::failure_reason( $failed[1] ), $from, $to );
	}

	/**
	 * The cause of a failed step.
	 *
	 * @param string $step `copy`, `rename` or `move`.
	 * @param string $type Item type.
	 */
	private function step_text( string $step, string $type ): string {
		$plugin = 'plugin' === $type;
		if ( 'copy' === $step ) {
			return $plugin ? __( 'the copy of the plugin could not be read into a temporary folder', 'performant-plugin-rollback' ) : __( 'the copy of the theme could not be read into a temporary folder', 'performant-plugin-rollback' );
		}
		if ( 'rename' === $step ) {
			return $plugin ? __( 'the plugin folder could not be renamed', 'performant-plugin-rollback' ) : __( 'the theme folder could not be renamed', 'performant-plugin-rollback' );
		}
		return $plugin ? __( 'the restored plugin could not be moved into place', 'performant-plugin-rollback' ) : __( 'the restored theme could not be moved into place', 'performant-plugin-rollback' );
	}

	/**
	 * Where the item is installed: its folder, or its file for a single-file plugin.
	 *
	 * @param string $type Item type.
	 * @param string $slug Item slug.
	 */
	private function target( string $type, string $slug ): string {
		if ( 'theme' === $type ) {
			return wp_normalize_path( get_theme_root( $slug ) . '/' . $slug );
		}
		$dir = dirname( $slug );
		return wp_normalize_path( WP_PLUGIN_DIR . '/' . ( '.' === $dir ? $slug : $dir ) );
	}

	/**
	 * A `.`-prefixed sibling of the target.
	 *
	 * @param string $target Installed path.
	 * @param string $prefix Name prefix.
	 */
	private function sibling( string $target, string $prefix ): string {
		return dirname( $target ) . '/' . $prefix . basename( $target );
	}

	/**
	 * The installed version.
	 *
	 * @param string $type   Item type.
	 * @param string $slug   Item slug.
	 * @param string $target Installed path.
	 */
	private function installed_version( string $type, string $slug, string $target ): string {
		if ( 'theme' === $type ) {
			return Versions::theme( $target );
		}
		return Versions::plugin( is_dir( $target ) ? Versions::main_file( $target, $slug ) : $target );
	}

	/**
	 * Display name for the log row.
	 *
	 * @param string $type Item type.
	 * @param string $slug Item slug.
	 */
	private function name( string $type, string $slug ): string {
		if ( 'theme' === $type ) {
			$name = (string) wp_get_theme( $slug )->get( 'Name' );
		} else {
			$plugins = get_plugins();
			$name    = (string) ( $plugins[ $slug ]['Name'] ?? '' );
		}
		return '' !== $name ? $name : $slug;
	}

	/**
	 * The WordPress filesystem (direct, as status() has checked).
	 *
	 * @return \WP_Filesystem_Base
	 */
	private function fs() {
		global $wp_filesystem;
		return $wp_filesystem;
	}

	/**
	 * A result.
	 *
	 * @param bool   $ok     Whether it was restored.
	 * @param string $code   Machine code.
	 * @param string $reason Sentence for the screen.
	 * @param string $from   Version installed before.
	 * @param string $to     Version restored.
	 * @return array{ok: bool, code: string, reason: string, from: string, to: string}
	 */
	private function result( bool $ok, string $code, string $reason, string $from = '', string $to = '' ): array {
		return array(
			'ok'     => $ok,
			'code'   => $code,
			'reason' => $reason,
			'from'   => $from,
			'to'     => $to,
		);
	}
}
