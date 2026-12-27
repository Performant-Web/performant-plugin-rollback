<?php
/**
 * WP-CLI: `wp performant-rollback list` and `restore` (SPEC §9, F6, flow 5).
 *
 * @package Performant\PluginRollback
 */

namespace Performant\PluginRollback;

/**
 * The logic sits in run_list() and run_restore(), which return the lines and the exit code; the command
 * methods only print them. No capability check: a shell user can already change the files, as with `wp plugin update`.
 */
final class Cli {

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
	 * @param CopyStore|null $store Copy store.
	 * @param UpdateLog|null $log   Update log.
	 */
	public function __construct( ?CopyStore $store = null, ?UpdateLog $log = null ) {
		$this->store = $store ?? new CopyStore();
		$this->log   = $log ?? new UpdateLog();
	}

	/**
	 * List the items that have a copy, most recently updated first.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table, csv or json. Default table.
	 *
	 * @param array<int, string>    $args  Positional arguments (none).
	 * @param array<string, string> $assoc Named arguments.
	 */
	public function list( $args = array(), $assoc = array() ): void {
		unset( $args );
		$result = $this->run_list( (array) $assoc );
		if ( isset( $result['items'] ) ) {
			\WP_CLI\Utils\format_items( (string) ( $assoc['format'] ?? 'table' ), $result['items'], array( 'type', 'slug', 'name', 'copy_version', 'installed_version', 'status' ) );
			return;
		}
		$this->finish( $result );
	}

	/**
	 * Restore an item from its copy.
	 *
	 * ## OPTIONS
	 *
	 * <slug>
	 * : Plugin basename, plugin folder, single-file plugin name, or theme stylesheet.
	 *
	 * [--type=<type>]
	 * : plugin or theme, when a plugin and a theme share the name.
	 *
	 * [--yes]
	 * : Confirm that database changes are not undone.
	 *
	 * @param array<int, string>         $args  Positional arguments.
	 * @param array<string, string|bool> $assoc Named arguments.
	 */
	public function restore( $args = array(), $assoc = array() ): void {
		$args = array_values( (array) $args );
		if ( count( $args ) > 1 ) {
			$this->finish( $this->run_restore_many( array_map( 'strval', $args ), (array) $assoc ) );
			return;
		}
		$this->finish( $this->run_restore( (string) ( $args[0] ?? '' ), (array) $assoc ) );
	}

	/**
	 * The list command's result.
	 *
	 * @param array<string, mixed> $assoc Named arguments.
	 * @return array{exit: int, lines: list<string>, items?: list<array<string, string>>}
	 */
	public function run_list( array $assoc = array() ): array {
		unset( $assoc );
		// F9: the script user is the one most likely to change files outside an update.
		( new ChangeDetector( $this->log ) )->detect();
		( new Pruner( $this->store ) )->discard_stale();
		$verifier = new CopyVerifier( $this->store, $this->log );
		$items    = array();
		$seen     = array();
		$rows     = $this->log->newest( UpdateLog::CAP );
		usort( $rows, static fn( $a, $b ) => (int) $b['id'] <=> (int) $a['id'] );
		foreach ( $rows as $row ) {
			$type = (string) $row['type'];
			$slug = (string) $row['slug'];
			if ( 'update' !== ( $row['event'] ?? '' ) || isset( $seen[ $type . "\0" . $slug ] ) || ! $this->has_copy( $type, $slug ) ) {
				continue;
			}
			$seen[ $type . "\0" . $slug ] = true;
			$verdict                      = $verifier->verify( $type, $slug );
			$items[]                      = array(
				'type'              => $type,
				'slug'              => $slug,
				'name'              => (string) ( $row['name'] ?? $slug ),
				'copy_version'      => '' !== $verdict['version'] ? $verdict['version'] : (string) $row['from'],
				'installed_version' => $this->installed_version( $type, $slug ),
				'status'            => $verdict['ok'] ? 'ok' : $verdict['code'],
			);
		}
		if ( ! $items ) {
			return array(
				'exit'  => 0,
				'lines' => array( __( 'No copies kept yet.', 'performant-plugin-rollback' ) ),
			);
		}
		return array(
			'exit'  => 0,
			'lines' => array(),
			'items' => $items,
		);
	}

	/**
	 * The restore command's result.
	 *
	 * @param string               $slug  Name given.
	 * @param array<string, mixed> $assoc Named arguments.
	 * @return array{exit: int, lines: list<string>}
	 */
	public function run_restore( string $slug, array $assoc = array() ): array {
		$type_wanted = isset( $assoc['type'] ) ? (string) $assoc['type'] : '';
		$matches     = $this->find( $slug, $type_wanted );
		if ( ! $matches ) {
			/* translators: %s: name given on the command line. */
			return $this->fail( sprintf( __( 'No installed plugin or theme is called %s.', 'performant-plugin-rollback' ), $slug ) );
		}
		if ( count( $matches ) > 1 ) {
			/* translators: %s: name given on the command line. */
			return $this->fail( sprintf( __( 'Both a plugin and a theme are called %s; add --type=plugin or --type=theme.', 'performant-plugin-rollback' ), $slug ) );
		}
		$type     = key( $matches );
		$resolved = current( $matches );
		$verdict  = ( new CopyVerifier( $this->store, $this->log ) )->verify( $type, $resolved['slug'] );
		$version  = '' !== $verdict['version'] ? $verdict['version'] : '';
		if ( empty( $assoc['yes'] ) ) {
			/* translators: 1: item name, 2: version of the copy. */
			$line = sprintf( __( 'Database changes made by the newer version are not undone. Run again with --yes to restore %1$s %2$s.', 'performant-plugin-rollback' ), $resolved['name'], $version );
			return $this->fail( trim( $line ) );
		}
		$result = ( new Restorer( $this->store ) )->restore( $type, $resolved['slug'] );
		if ( ! $result['ok'] ) {
			return $this->fail( $result['reason'] );
		}
		return array(
			'exit'  => 0,
			/* translators: 1: item name, 2: version restored. */
			'lines' => array( sprintf( __( 'Restored %1$s %2$s.', 'performant-plugin-rollback' ), $resolved['name'], $result['to'] ) ),
		);
	}

	/**
	 * The restore command's result for two or more names (SPEC flow 8).
	 *
	 * @param array<int, string>   $names Names given.
	 * @param array<string, mixed> $assoc Named arguments.
	 * @return array{exit: int, lines: list<string>, error?: string}
	 */
	public function run_restore_many( array $names, array $assoc = array() ): array {
		$type_wanted = isset( $assoc['type'] ) ? (string) $assoc['type'] : '';
		$items       = array();
		$labels      = array();
		$versions    = array();
		$verifier    = new CopyVerifier( $this->store, $this->log );
		foreach ( $names as $name ) {
			$matches = $this->find( $name, $type_wanted );
			if ( ! $matches ) {
				/* translators: %s: name given on the command line. */
				return $this->fail( sprintf( __( 'No installed plugin or theme is called %s.', 'performant-plugin-rollback' ), $name ) );
			}
			if ( count( $matches ) > 1 ) {
				/* translators: %s: name given on the command line. */
				return $this->fail( sprintf( __( 'Both a plugin and a theme are called %s; add --type=plugin or --type=theme.', 'performant-plugin-rollback' ), $name ) );
			}
			$type     = (string) key( $matches );
			$resolved = current( $matches );
			$verdict  = $verifier->verify( $type, $resolved['slug'] );
			$items[]  = array(
				'type' => $type,
				'slug' => $resolved['slug'],
			);

			$labels[ $type . "\0" . $resolved['slug'] ] = $resolved['name'];

			$versions[] = trim( $resolved['name'] . ' ' . $verdict['version'] );
		}
		$bulk    = new BulkRestorer( new Restorer( $this->store ) );
		$refused = $bulk->check( $items );
		if ( null !== $refused ) {
			return $this->fail( $refused['reason'] );
		}
		if ( empty( $assoc['yes'] ) ) {
			/* translators: %s: the items and the version of each copy, comma separated. */
			return $this->fail( sprintf( __( 'Database changes made by the newer versions are not undone. Run again with --yes to restore %s.', 'performant-plugin-rollback' ), implode( ', ', $versions ) ) );
		}
		$done = $bulk->restore( $items );
		if ( ! $done['ok'] ) {
			return $this->fail( $done['reason'] );
		}
		$lines  = array();
		$failed = 0;
		foreach ( $done['results'] as $result ) {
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
			'error' => sprintf( __( '%1$d of %2$d items were not restored.', 'performant-plugin-rollback' ), $failed, count( $items ) ),
		);
	}

	/**
	 * Installed items the name could mean, keyed by type.
	 *
	 * @param string $name Name given.
	 * @param string $type `plugin`, `theme` or '' for either.
	 * @return array<string, array{slug: string, name: string}>
	 */
	private function find( string $name, string $type ): array {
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
	 * Whether the item has a copy; an item that is no longer installed has none to restore.
	 *
	 * @param string $type `plugin` or `theme`.
	 * @param string $slug Basename or stylesheet.
	 */
	private function has_copy( string $type, string $slug ): bool {
		try {
			return $this->store->has( $type, $slug );
		} catch ( \InvalidArgumentException $e ) {
			unset( $e );
			return false;
		}
	}

	/**
	 * The version installed now, '' when unknown.
	 *
	 * @param string $type `plugin` or `theme`.
	 * @param string $slug Basename or stylesheet.
	 */
	private function installed_version( string $type, string $slug ): string {
		if ( 'theme' === $type ) {
			return (string) wp_get_theme( $slug )->get( 'Version' );
		}
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		return (string) ( get_plugins()[ $slug ]['Version'] ?? '' );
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

	/**
	 * Print lines and exit with the code.
	 *
	 * @param array{exit: int, lines: list<string>, error?: string} $result Result.
	 */
	private function finish( array $result ): void {
		if ( isset( $result['error'] ) ) {
			foreach ( $result['lines'] as $line ) {
				\WP_CLI::log( $line );
			}
			\WP_CLI::error( $result['error'], $result['exit'] );
			return;
		}
		foreach ( $result['lines'] as $line ) {
			if ( 0 === $result['exit'] ) {
				\WP_CLI::success( $line );
			}
		}
		if ( 0 !== $result['exit'] ) {
			\WP_CLI::error( implode( "\n", $result['lines'] ), $result['exit'] );
		}
	}
}
