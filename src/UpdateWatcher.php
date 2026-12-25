<?php
/**
 * Copies an item before it updates and logs the update afterwards (SPEC §9 UpdateWatcher, F1, F3).
 *
 * @package Performant\PluginRollback
 */

namespace Performant\PluginRollback;

use Throwable;

/**
 * Two upgrader hooks. Neither may block or fail an update (SPEC §6.4), so every step is guarded.
 */
final class UpdateWatcher {

	/**
	 * Option holding copies made for updates that have not finished yet. Not autoloaded.
	 */
	const PENDING_OPTION = 'perfrollback_pending';

	/**
	 * Makes the copies.
	 *
	 * @var Copier
	 */
	private Copier $copier;

	/**
	 * The log.
	 *
	 * @var UpdateLog
	 */
	private UpdateLog $log;

	/**
	 * Pending entries by `type:slug`, loaded once; null until then.
	 *
	 * @var array<string, array<string, mixed>>|null
	 */
	private ?array $pending = null;

	/**
	 * Items core announced as automatic updates in this request, by `type:slug`.
	 *
	 * @var array<string, true>
	 */
	private array $automatic = array();

	/**
	 * Items whose copy and pending entry were made in this request, by `type:slug`. Only these get a
	 * row: an entry left in the option by an earlier request is stale and must not be logged again.
	 *
	 * @var array<string, true>
	 */
	private array $copied = array();

	/**
	 * Constructor.
	 *
	 * @param Copier|null    $copier Copier; the default one when null.
	 * @param UpdateLog|null $log    Log; the default one when null.
	 */
	public function __construct( ?Copier $copier = null, ?UpdateLog $log = null ) {
		$this->copier = $copier ?? new Copier();
		$this->log    = $log ?? new UpdateLog();
	}

	/**
	 * Add the hooks. Called only where an update can run (SPEC §6.9).
	 */
	public function hook(): void {
		add_action( 'pre_auto_update', array( $this, 'note_automatic' ), 10, 2 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's hook.
		add_filter( 'upgrader_pre_install', array( $this, 'before_install' ), 10, 2 );
		add_action( 'upgrader_process_complete', array( $this, 'after_update' ), 10, 2 );
	}

	/**
	 * Remove the hooks.
	 */
	public function unhook(): void {
		remove_action( 'pre_auto_update', array( $this, 'note_automatic' ), 10 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's hook.
		remove_filter( 'upgrader_pre_install', array( $this, 'before_install' ), 10 );
		remove_action( 'upgrader_process_complete', array( $this, 'after_update' ), 10 );
	}

	/**
	 * Remember that core is about to update this item automatically.
	 *
	 * @param mixed $type `plugin` or `theme`.
	 * @param mixed $item The update offer.
	 */
	public function note_automatic( $type, $item ): void {
		$item = (array) $item;
		$slug = 'theme' === $type ? ( $item['theme'] ?? '' ) : ( $item['plugin'] ?? '' );
		if ( is_string( $type ) && is_string( $slug ) && '' !== $slug ) {
			$this->automatic[ "$type:$slug" ] = true;
		}
	}

	/**
	 * Copy the item before its files change. Returns its first argument unchanged, always.
	 *
	 * @param mixed $response   Filter value.
	 * @param mixed $hook_extra What is being updated.
	 * @return mixed
	 */
	public function before_install( $response, $hook_extra = array() ) {
		try {
			$this->copy_before( is_array( $hook_extra ) ? $hook_extra : array() );
		} catch ( Throwable $e ) {
			unset( $e ); // Never block an update (SPEC §6.4).
		}
		return $response;
	}

	/**
	 * Write one log row for each updated item that has a pending entry.
	 *
	 * @param mixed $upgrader   Upgrader.
	 * @param mixed $hook_extra What was done.
	 */
	public function after_update( $upgrader, $hook_extra = array() ): void {
		unset( $upgrader );
		try {
			$this->log_updated( is_array( $hook_extra ) ? $hook_extra : array() );
		} catch ( Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * The copy and the pending entry.
	 *
	 * @param array<string, mixed> $extra Hook extra.
	 */
	private function copy_before( array $extra ): void {
		$type = isset( $extra['plugin'] ) ? 'plugin' : ( isset( $extra['theme'] ) ? 'theme' : '' );
		if ( '' === $type || ! is_string( $extra[ $type ] ) ) {
			return; // A first install, or an upload: nothing to copy (SPEC flow 1).
		}
		$slug = $extra[ $type ];
		if ( 'plugin' === $type && plugin_basename( PERFROLLBACK_FILE ) === $slug ) {
			return; // Never copied while it updates itself (SPEC §6.7).
		}
		$from   = 'theme' === $type ? Versions::theme( get_theme_root( $slug ) . '/' . $slug ) : $this->plugin_version( $slug );
		$name   = 'theme' === $type ? (string) wp_get_theme( $slug )->get( 'Name' ) : $this->plugin_name( $slug );
		$result = $this->copier->copy( $type, $slug );

		$pending                  = $this->pending();
		$pending[ "$type:$slug" ] = array(
			'from'   => $from,
			'name'   => '' !== $name ? $name : $slug,
			'auto'   => isset( $this->automatic[ "$type:$slug" ] ),
			'time'   => time(),
			'copy'   => $result['kept'] ? 'kept' : 'none',
			'code'   => $result['code'],
			'reason' => $result['reason'],
		);
		update_option( self::PENDING_OPTION, $pending, false );
		$this->pending                 = $pending;
		$this->copied[ "$type:$slug" ] = true;
	}

	/**
	 * The rows for a finished update.
	 *
	 * @param array<string, mixed> $extra Hook extra.
	 */
	private function log_updated( array $extra ): void {
		if ( 'update' !== ( $extra['action'] ?? '' ) ) {
			return;
		}
		$rows = array();
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			$slugs = (array) ( $extra[ $type . 's' ] ?? ( $extra[ $type ] ?? array() ) );
			foreach ( $slugs as $slug ) {
				$row = is_string( $slug ) ? $this->row( $type, $slug ) : null;
				if ( null !== $row ) {
					$rows[] = $row;
				}
			}
		}
		if ( $rows ) {
			$this->log->add_many( $rows );
		}
	}

	/**
	 * One log row, or null when the item has no pending entry.
	 *
	 * @param string $type Item type.
	 * @param string $slug Item slug.
	 * @return array<string, mixed>|null
	 */
	private function row( string $type, string $slug ): ?array {
		if ( ! isset( $this->copied[ "$type:$slug" ] ) ) {
			return null; // Not updated in this request: the entry is from an earlier one (issue #24).
		}
		$entry = $this->pending()[ "$type:$slug" ] ?? null;
		if ( ! is_array( $entry ) ) {
			return null;
		}
		clearstatcache();
		if ( 'theme' === $type ) {
			wp_clean_themes_cache();
			$to = Versions::theme( get_theme_root( $slug ) . '/' . $slug );
		} else {
			$to = $this->plugin_version( $slug );
		}
		return array(
			'time'   => (int) $entry['time'],
			'event'  => 'update',
			'type'   => $type,
			'slug'   => $slug,
			'name'   => (string) $entry['name'],
			'from'   => (string) $entry['from'],
			'to'     => $to,
			'auto'   => (bool) $entry['auto'],
			'copy'   => (string) $entry['copy'],
			'code'   => (string) $entry['code'],
			'reason' => (string) $entry['reason'],
		);
	}

	/**
	 * Pending entries; read from the option once per request.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function pending(): array {
		if ( null === $this->pending ) {
			$stored        = get_option( self::PENDING_OPTION, array() );
			$this->pending = is_array( $stored ) ? $stored : array();
		}
		return $this->pending;
	}

	/**
	 * Installed version of a plugin.
	 *
	 * @param string $basename Plugin basename.
	 */
	private function plugin_version( string $basename ): string {
		return Versions::plugin( WP_PLUGIN_DIR . '/' . $basename );
	}

	/**
	 * Name of a plugin, from its main file's header.
	 *
	 * @param string $basename Plugin basename.
	 */
	private function plugin_name( string $basename ): string {
		$path = WP_PLUGIN_DIR . '/' . $basename;
		if ( ! is_readable( $path ) ) {
			return '';
		}
		return (string) get_file_data( $path, array( 'Name' => 'Plugin Name' ) )['Name'];
	}
}
