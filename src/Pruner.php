<?php
/**
 * Removes copies that are no longer needed (SPEC §6.5, §9 Pruner).
 *
 * @package Performant\PluginRollback
 */

namespace Performant\PluginRollback;

use Throwable;

/**
 * Copies of deleted plugins and themes, and copies left by a failed update. Never throws.
 */
final class Pruner {

	/**
	 * Copy store.
	 *
	 * @var CopyStore
	 */
	private CopyStore $store;

	/**
	 * Constructor.
	 *
	 * @param CopyStore|null $store Copy store.
	 */
	public function __construct( ?CopyStore $store = null ) {
		$this->store = $store ?? new CopyStore();
	}

	/**
	 * A plugin was deleted: drop its copy and pending entry. Log rows stay.
	 *
	 * @param string $plugin_file Plugin basename.
	 * @param bool   $deleted     Whether the delete worked.
	 */
	public function plugin_deleted( string $plugin_file, bool $deleted ): bool {
		return $deleted && $this->forget( 'plugin', $plugin_file );
	}

	/**
	 * A theme was deleted: drop its copy and pending entry. Log rows stay.
	 *
	 * @param string $stylesheet Theme folder.
	 * @param bool   $deleted    Whether the delete worked.
	 */
	public function theme_deleted( string $stylesheet, bool $deleted ): bool {
		return $deleted && $this->forget( 'theme', $stylesheet );
	}

	/**
	 * Remove copies whose version equals the installed one (the update failed), and pending entries
	 * with nothing left to keep. One read and at most one write of the pending option.
	 *
	 * @return int Number of copies removed.
	 */
	public function discard_stale(): int {
		try {
			$pending = get_option( UpdateWatcher::PENDING_OPTION, array() );
			if ( ! is_array( $pending ) ) {
				return 0;
			}
			$removed = 0;
			$changed = false;
			foreach ( $pending as $key => $entry ) {
				if ( ! is_array( $entry ) || 'kept' !== ( $entry['copy'] ?? '' ) ) {
					continue;
				}
				$result = $this->check( (string) $key );
				if ( 'keep' === $result ) {
					continue;
				}
				if ( 'discard' === $result ) {
					list( $type, $slug ) = explode( ':', (string) $key, 2 );
					if ( ! $this->store->remove( $type, $slug ) ) {
						continue; // Could not be removed: leave it and its entry.
					}
					++$removed;
				}
				unset( $pending[ $key ] );
				$changed = true;
			}
			if ( $changed ) {
				update_option( UpdateWatcher::PENDING_OPTION, $pending, false );
			}
			return $removed;
		} catch ( Throwable $e ) {
			return 0;
		}
	}

	/**
	 * What to do with a pending entry: `keep`, `drop` (nothing to keep) or `discard` (stale copy).
	 *
	 * @param string $key `type:slug`.
	 */
	private function check( string $key ): string {
		$parts = explode( ':', $key, 2 );
		if ( 2 !== count( $parts ) ) {
			return 'drop';
		}
		list( $type, $slug ) = $parts;
		try {
			if ( 'plugin' === $type ) {
				$installed = Versions::plugin( WP_PLUGIN_DIR . '/' . $slug );
				$copy      = Versions::plugin( $this->store->path( 'plugin', $slug ) . '/' . basename( $slug ) );
			} elseif ( 'theme' === $type ) {
				$installed = Versions::theme( get_theme_root( $slug ) . '/' . $slug );
				$copy      = Versions::theme( $this->store->path( 'theme', $slug ) );
			} else {
				return 'drop';
			}
		} catch ( \InvalidArgumentException $e ) {
			return 'drop'; // No longer installed (or unsafe).
		}
		if ( '' === $copy ) {
			return 'drop'; // The copy is gone.
		}
		return '' !== $installed && $installed === $copy ? 'discard' : 'keep';
	}

	/**
	 * Remove an item's copy and pending entry.
	 *
	 * @param string $type `plugin` or `theme`.
	 * @param string $slug Basename or stylesheet.
	 */
	private function forget( string $type, string $slug ): bool {
		try {
			$ok      = $this->store->remove_deleted( $type, $slug );
			$pending = get_option( UpdateWatcher::PENDING_OPTION, array() );
			if ( is_array( $pending ) && isset( $pending[ "$type:$slug" ] ) ) {
				unset( $pending[ "$type:$slug" ] );
				update_option( UpdateWatcher::PENDING_OPTION, $pending, false );
			}
			return $ok;
		} catch ( Throwable $e ) {
			return false;
		}
	}
}
