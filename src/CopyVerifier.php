<?php
/**
 * Whether one item's copy can be restored, and why not (SPEC §9 CopyVerifier, flow 3).
 *
 * @package Performant\PluginRollback
 */

namespace Performant\PluginRollback;

use InvalidArgumentException;

/**
 * Reads only: no write, no outside request, never throws. The first failing check wins.
 */
final class CopyVerifier {

	/**
	 * Where copies live.
	 *
	 * @var CopyStore
	 */
	private CopyStore $store;

	/**
	 * The update log, for the version recorded before the update.
	 *
	 * @var UpdateLog
	 */
	private UpdateLog $log;

	/**
	 * Defaults are the plugin's own store and log; tests pass fixtures.
	 *
	 * @param CopyStore|null $store Where copies live.
	 * @param UpdateLog|null $log   The update log.
	 */
	public function __construct( ?CopyStore $store = null, ?UpdateLog $log = null ) {
		$this->store = $store ?? new CopyStore();
		$this->log   = $log ?? new UpdateLog();
	}

	/**
	 * Whether the item's copy can be restored.
	 *
	 * @param string $type `plugin` or `theme`.
	 * @param string $slug Plugin basename or theme stylesheet.
	 * @return array{ok: bool, code: string, reason: string, version: string}
	 */
	public function verify( string $type, string $slug ): array {
		if ( ! $this->has_copy( $type, $slug ) ) {
			return $this->refused( 'no-copy', 'There is no copy of this item to restore.' );
		}
		// Headers are cached by the stat cache: clear it so an edited or removed file is seen as it is now.
		clearstatcache();
		$copy_dir = $this->store->path( $type, $slug );
		$main     = 'plugin' === $type ? Versions::main_file( $copy_dir, $slug ) : $copy_dir . '/style.css';
		if ( ! is_readable( $main ) ) {
			return $this->refused( 'main-file-missing', 'The copy is incomplete: its main file is missing.' );
		}
		$copy_version = 'plugin' === $type ? Versions::plugin( $main ) : Versions::theme( $copy_dir );
		$recorded     = $this->recorded_version( $type, $slug );
		if ( null === $recorded ) {
			// Refused rather than guessed: without the log, the copy's origin is unknown (SPEC §6.3).
			return $this->refused( 'mismatch', 'No update is recorded for this copy, so its version cannot be checked.', $copy_version );
		}
		if ( $copy_version !== $recorded ) {
			return $this->refused(
				'mismatch',
				sprintf( "The copy's version (%1\$s) is not the one recorded before the update (%2\$s).", $copy_version, $recorded ),
				$copy_version
			);
		}
		if ( $copy_version === $this->installed_version( $type, $slug ) ) {
			return $this->refused( 'same-version', 'Nothing to restore: this version is already installed.', $copy_version );
		}
		return array(
			'ok'      => true,
			'code'    => 'ok',
			'reason'  => '',
			'version' => $copy_version,
		);
	}

	/**
	 * Whether a copy exists. An item that is not installed cannot have one.
	 *
	 * @param string $type `plugin` or `theme`.
	 * @param string $slug Plugin basename or theme stylesheet.
	 */
	private function has_copy( string $type, string $slug ): bool {
		try {
			return $this->store->has( $type, $slug );
		} catch ( InvalidArgumentException $e ) {
			unset( $e );
			return false;
		}
	}

	/**
	 * The version before the newest kept update of the item, or null when the log has none.
	 *
	 * @param string $type `plugin` or `theme`.
	 * @param string $slug Plugin basename or theme stylesheet.
	 */
	private function recorded_version( string $type, string $slug ): ?string {
		$newest = null;
		foreach ( $this->log->newest( UpdateLog::CAP ) as $row ) {
			$matches = 'update' === ( $row['event'] ?? '' ) && 'kept' === ( $row['copy'] ?? '' )
				&& $type === $row['type'] && $slug === $row['slug'];
			if ( $matches && ( null === $newest || $row['id'] > $newest['id'] ) ) {
				$newest = $row;
			}
		}
		return null === $newest ? null : (string) $newest['from'];
	}

	/**
	 * The version of the item as installed now.
	 *
	 * @param string $type `plugin` or `theme`.
	 * @param string $slug Plugin basename or theme stylesheet.
	 */
	private function installed_version( string $type, string $slug ): string {
		if ( 'plugin' === $type ) {
			return Versions::plugin( WP_PLUGIN_DIR . '/' . $slug );
		}
		return Versions::theme( get_theme_root() . '/' . $slug );
	}

	/**
	 * A refused result.
	 *
	 * @param string $code    Machine code.
	 * @param string $reason  Sentence for the screen.
	 * @param string $version The copy's version, '' when unknown.
	 * @return array{ok: bool, code: string, reason: string, version: string}
	 */
	private function refused( string $code, string $reason, string $version = '' ): array {
		return array(
			'ok'      => false,
			'code'    => $code,
			'reason'  => $reason,
			'version' => $version,
		);
	}
}
