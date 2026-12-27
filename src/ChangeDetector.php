<?php
/**
 * Notices items whose version changed outside an update (SPEC §9 v0.2 ChangeDetector, flow 9).
 *
 * @package Performant\PluginRollback
 */

namespace Performant\PluginRollback;

/**
 * Compares each logged item's installed version with its newest row's "to" and logs the difference.
 * Callers check the capability; nothing here runs on a front-end page.
 */
final class ChangeDetector {

	/**
	 * The log.
	 *
	 * @var UpdateLog
	 */
	private UpdateLog $log;

	/**
	 * Constructor.
	 *
	 * @param UpdateLog|null $log The log; a new one by default.
	 */
	public function __construct( ?UpdateLog $log = null ) {
		$this->log = $log ?? new UpdateLog();
	}

	/**
	 * Add one "outside" row for every item whose installed version differs from its newest row's "to".
	 *
	 * @return int Rows added.
	 */
	public function detect(): int {
		$newest = array();
		foreach ( $this->log->newest( UpdateLog::CAP ) as $row ) {
			$key = $row['type'] . ':' . $row['slug'];
			if ( ! isset( $newest[ $key ] ) || (int) $row['id'] > (int) $newest[ $key ]['id'] ) {
				$newest[ $key ] = $row;
			}
		}
		uasort( $newest, static fn( array $a, array $b ): int => (int) $a['id'] <=> (int) $b['id'] );

		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$plugins = get_plugins();
		$added   = array();
		foreach ( $newest as $row ) {
			$new = $this->row_for( $row, $plugins );
			if ( null !== $new ) {
				$added[] = $new;
			}
		}
		if ( $added ) {
			$this->log->add_many( $added );
		}
		return count( $added );
	}

	/**
	 * The row to add for an item's newest row, or null when nothing changed or it cannot be told.
	 *
	 * @param array<string, mixed>                $row     The item's newest row.
	 * @param array<string, array<string, mixed>> $plugins Installed plugins, by basename.
	 * @return array<string, mixed>|null
	 */
	private function row_for( array $row, array $plugins ): ?array {
		$type = (string) $row['type'];
		$slug = (string) $row['slug'];
		$name = '';
		if ( 'plugin' === $type ) {
			if ( ! isset( $plugins[ $slug ] ) ) {
				return null;
			}
			$name    = (string) ( $plugins[ $slug ]['Name'] ?? '' );
			$version = Versions::plugin( WP_PLUGIN_DIR . '/' . $slug );
		} else {
			$theme = wp_get_theme( $slug );
			if ( ! $theme->exists() ) {
				return null;
			}
			$name    = (string) $theme->get( 'Name' );
			$version = Versions::theme( get_theme_root( $slug ) . '/' . $slug );
		}
		if ( '' === $version || $version === (string) $row['to'] ) {
			return null;
		}
		return array(
			'time'   => time(),
			'event'  => 'outside',
			'type'   => $type,
			'slug'   => $slug,
			'name'   => $this->display_name( $name, $row, $slug ),
			'from'   => (string) $row['to'],
			'to'     => $version,
			'auto'   => false,
			'copy'   => 'none',
			'code'   => 'outside',
			'reason' => __( 'change made outside an update', 'performant-plugin-rollback' ),
		);
	}

	/**
	 * The current header name, else the stored name, else the slug.
	 *
	 * @param string               $header Name from the header.
	 * @param array<string, mixed> $row    The newest row.
	 * @param string               $slug   Item slug.
	 */
	private function display_name( string $header, array $row, string $slug ): string {
		foreach ( array( $header, (string) ( $row['name'] ?? '' ) ) as $candidate ) {
			if ( '' !== $candidate ) {
				return $candidate;
			}
		}
		return $slug;
	}
}
