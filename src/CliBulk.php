<?php
/**
 * WP-CLI: `wp performant-rollback restore a b --yes` (SPEC §9 v0.2, flow 8).
 *
 * @package Performant\PluginRollback
 */

namespace Performant\PluginRollback;

/**
 * The multi-name restore: resolve, check, warn, restore, one line per item. Returns the lines and the exit code; `Cli` prints them.
 */
final class CliBulk {

	/**
	 * Copy store.
	 *
	 * @var CopyStore
	 */
	private CopyStore $store;

	/**
	 * Update log.
	 *
	 * @var UpdateLog
	 */
	private UpdateLog $log;

	/**
	 * Constructor.
	 *
	 * @param CopyStore $store Copy store.
	 * @param UpdateLog $log   Update log.
	 */
	public function __construct( CopyStore $store, UpdateLog $log ) {
		$this->store = $store;
		$this->log   = $log;
	}

	/**
	 * The result for two or more names.
	 *
	 * @param array<int, string>   $names Names given.
	 * @param array<string, mixed> $assoc Named arguments.
	 * @return array{exit: int, lines: list<string>, error?: string}
	 */
	public function run( array $names, array $assoc = array() ): array {
		$resolved = $this->resolve( $names, isset( $assoc['type'] ) ? (string) $assoc['type'] : '' );
		if ( isset( $resolved['refusal'] ) ) {
			return $this->fail( $resolved['refusal'] );
		}
		$bulk    = new BulkRestorer( new Restorer( $this->store ) );
		$refused = $bulk->check( $resolved['items'] );
		if ( null !== $refused ) {
			return $this->fail( $refused['reason'] );
		}
		if ( empty( $assoc['yes'] ) ) {
			/* translators: %s: the items and the version of each copy, comma separated. */
			return $this->fail( sprintf( __( 'Database changes made by the newer versions are not undone. Run again with --yes to restore %s.', 'performant-plugin-rollback' ), implode( ', ', $resolved['versions'] ) ) );
		}
		$done = $bulk->restore( $resolved['items'] );
		if ( ! $done['ok'] ) {
			return $this->fail( $done['reason'] );
		}
		return $this->to_lines( $done['results'], $resolved['labels'], count( $resolved['items'] ) );
	}

	/**
	 * Installed items the name could mean, keyed by type.
	 *
	 * @param string $name Name given.
	 * @param string $type `plugin`, `theme` or '' for either.
	 * @return array<string, array{slug: string, name: string}>
	 */
	public function find( string $name, string $type ): array {
		$found = array();
		if ( '' === $name ) {
			return $found;
		}
		if ( '' === $type || 'plugin' === $type ) {
			if ( ! function_exists( 'get_plugins' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			foreach ( get_plugins() as $basename => $data ) {
				$folder = dirname( $basename );
				if ( $basename === $name || ( '.' !== $folder && $folder === $name ) || ( '.' === $folder && $basename === $name . '.php' ) ) {
					$found['plugin'] = array(
						'slug' => $basename,
						'name' => '' !== $data['Name'] ? $data['Name'] : $basename,
					);
					break;
				}
			}
		}
		if ( '' === $type || 'theme' === $type ) {
			$theme = wp_get_theme( $name );
			if ( $theme->exists() && $theme->get_stylesheet() === $name ) {
				$found['theme'] = array(
					'slug' => $name,
					'name' => (string) $theme->get( 'Name' ),
				);
			}
		}
		return $found;
	}

	/**
	 * Each name to an item, its label and the version of its copy; or the first refusal.
	 *
	 * @param array<int, string> $names Names given.
	 * @param string             $type  `--type` or ''.
	 * @return array{refusal: string}|array{items: list<array{type: string, slug: string}>, labels: array<string, string>, versions: list<string>}
	 */
	private function resolve( array $names, string $type ): array {
		$items    = array();
		$labels   = array();
		$versions = array();
		$verifier = new CopyVerifier( $this->store, $this->log );
		foreach ( $names as $name ) {
			$matches = $this->find( $name, $type );
			if ( ! $matches ) {
				/* translators: %s: name given on the command line. */
				return array( 'refusal' => sprintf( __( 'No installed plugin or theme is called %s.', 'performant-plugin-rollback' ), $name ) );
			}
			if ( count( $matches ) > 1 ) {
				/* translators: %s: name given on the command line. */
				return array( 'refusal' => sprintf( __( 'Both a plugin and a theme are called %s; add --type=plugin or --type=theme.', 'performant-plugin-rollback' ), $name ) );
			}
			$kind     = (string) key( $matches );
			$resolved = current( $matches );
			$verdict  = $verifier->verify( $kind, $resolved['slug'] );
			$items[]  = array(
				'type' => $kind,
				'slug' => $resolved['slug'],
			);

			$labels[ $kind . "\0" . $resolved['slug'] ] = $resolved['name'];

			$versions[] = trim( $resolved['name'] . ' ' . $verdict['version'] );
		}
		return array(
			'items'    => $items,
			'labels'   => $labels,
			'versions' => $versions,
		);
	}

	/**
	 * One line per item, in the order given; exit 1 and an error if any was not restored.
	 *
	 * @param list<array<string, mixed>> $results Per-item results from BulkRestorer.
	 * @param array<string, string>      $labels  Item names by type and slug.
	 * @param int                        $total   Items asked for.
	 * @return array{exit: int, lines: list<string>, error?: string}
	 */
	private function to_lines( array $results, array $labels, int $total ): array {
		$lines  = array();
		$failed = 0;
		foreach ( $results as $result ) {
			$name = $labels[ $result['type'] . "\0" . $result['slug'] ];
			if ( $result['restored'] ) {
				/* translators: 1: item name, 2: version restored. */
				$lines[] = sprintf( __( 'Restored %1$s %2$s.', 'performant-plugin-rollback' ), $name, $result['to'] );
				continue;
			}
			++$failed;
			/* translators: 1: item name, 2: reason. */
			$lines[] = sprintf( __( 'Not restored: %1$s: %2$s', 'performant-plugin-rollback' ), $name, $result['reason'] );
		}
		if ( 0 === $failed ) {
			return array(
				'exit'  => 0,
				'lines' => $lines,
			);
		}
		return array(
			'exit'  => 1,
			'lines' => $lines,
			/* translators: 1: number not restored, 2: number asked for. */
			'error' => sprintf( __( '%1$d of %2$d items were not restored.', 'performant-plugin-rollback' ), $failed, $total ),
		);
	}

	/**
	 * A refusal.
	 *
	 * @param string $line Reason.
	 * @return array{exit: int, lines: list<string>}
	 */
	private function fail( string $line ): array {
		return array(
			'exit'  => 1,
			'lines' => array( $line ),
		);
	}
}
