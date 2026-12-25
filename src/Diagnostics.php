<?php
/**
 * The plain-text diagnostics block users paste when they ask for help (SPEC F7, CORE C8, here until the shared core is extracted).
 *
 * @package Performant\PluginRollback
 */

namespace Performant\PluginRollback;

/**
 * Nothing is sent anywhere or stored: the block is built when asked for (SPEC §6.1, §13). It never holds an absolute path,
 * the copy folder's name, a user name, an email, another URL or an option value.
 */
final class Diagnostics {

	/**
	 * Log rows shown.
	 */
	const LOG_ROWS = 20;

	/**
	 * Copy folder and its disk.
	 *
	 * @var CopyStore
	 */
	private CopyStore $store;

	/**
	 * Filesystem checks.
	 *
	 * @var FilesystemCheck
	 */
	private FilesystemCheck $check;

	/**
	 * The log.
	 *
	 * @var UpdateLog
	 */
	private UpdateLog $log;

	/**
	 * Constructor.
	 *
	 * @param CopyStore|null       $store Copy store; the default when null.
	 * @param FilesystemCheck|null $check Filesystem check; the default when null.
	 * @param UpdateLog|null       $log   Update log; the default when null.
	 */
	public function __construct( ?CopyStore $store = null, ?FilesystemCheck $check = null, ?UpdateLog $log = null ) {
		$this->store = $store ?? new CopyStore();
		$this->check = $check ?? new FilesystemCheck( $this->store );
		$this->log   = $log ?? new UpdateLog();
	}

	/**
	 * Hook the Site Health section. Call in admin only.
	 */
	public function hook(): void {
		add_filter( 'debug_information', array( $this, 'add_section' ) );
	}

	/**
	 * Add our section to Site Health → Info.
	 *
	 * @param mixed $info Sections.
	 * @return mixed
	 */
	public function add_section( $info ) {
		if ( ! is_array( $info ) ) {
			return $info;
		}
		$fields = array();
		foreach ( $this->fields() as $index => $field ) {
			$fields[ 'perfrollback_' . $index ] = array(
				'label' => $field[0],
				'value' => $field[1],
			);
		}
		$info['performant-plugin-rollback'] = array(
			'label'  => __( 'Performant Plugin Rollback', 'performant-plugin-rollback' ),
			'fields' => $fields,
		);
		return $info;
	}

	/**
	 * The block: one `Key: value` line each.
	 */
	public function text(): string {
		$lines = array();
		foreach ( $this->fields() as $field ) {
			$lines[] = $field[0] . ': ' . $field[1];
		}
		return implode( "\n", $lines );
	}

	/**
	 * Label and value pairs, in the order of the block.
	 *
	 * @return list<array{0: string, 1: string}>
	 */
	public function fields(): array {
		global $wpdb;
		$status = $this->check->status();
		$free   = $this->free_mb();
		$items  = $this->copy_folders();

		$fields = array(
			array( 'WordPress', get_bloginfo( 'version' ) ),
			array( 'PHP', PHP_VERSION ),
			array( 'Database', $this->clean( (string) $wpdb->db_server_info() ) ),
			array( 'Web server', isset( $_SERVER['SERVER_SOFTWARE'] ) ? $this->clean( (string) wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : 'unknown' ), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Cleaned by clean().
			array( 'Site', $this->site() ),
			array( 'Plugin version', defined( 'PERFROLLBACK_VERSION' ) ? (string) PERFROLLBACK_VERSION : 'unknown' ),
			array( 'Copies', $status['copies'] ? 'on' : 'off' ),
			array( 'Restores', $status['restores'] ? 'on' : 'off' ),
			array( 'Status code', $status['code'] ),
			array( 'Filesystem method', $this->method() ),
			array( 'Free space', null === $free ? 'unknown' : $free . ' MB' ),
			array( 'Size of all copies', round( $this->check->folder_size( $this->store->root() ) / MB_IN_BYTES ) . ' MB' ),
			array( 'Active plugins', $this->active_plugins() ),
			array( 'Active theme', $this->theme() ),
			array( 'Items with a copy', (string) count( $items ) ),
			array( 'Log rows', (string) count( $this->log->newest( UpdateLog::CAP ) ) ),
		);
		foreach ( $this->log_rows() as $n => $row ) {
			$fields[] = array( 'Log ' . ( $n + 1 ), $row );
		}
		$problems = $this->problems( $status, $free );
		foreach ( $problems as $n => $problem ) {
			$fields[] = array( 'Problem ' . ( $n + 1 ), $problem );
		}
		if ( ! $problems ) {
			$fields[] = array( 'Problems', 'none' );
		}
		return $fields;
	}

	/**
	 * Each failing check with its reason. The copy folder's name is left out of the reason.
	 *
	 * @param array{copies: bool, restores: bool, reason: string, code: string} $status Filesystem status.
	 * @param int|null                                                          $free   Free MB.
	 * @return list<string>
	 */
	private function problems( array $status, ?int $free ): array {
		$problems = array();
		if ( 'ok' !== $status['code'] ) {
			$reason     = 'not-writable' === $status['code'] ? 'The copy folder cannot be written.' : $status['reason'];
			$problems[] = $status['code'] . ': ' . $reason;
		}
		if ( null !== $free && $free * MB_IN_BYTES < FilesystemCheck::MARGIN ) {
			$problems[] = 'low-space: ' . $free . ' MB free on the disk that holds the copies.';
		}
		return $problems;
	}

	/**
	 * The newest rows by id, highest first, one line each.
	 *
	 * @return list<string>
	 */
	private function log_rows(): array {
		$rows = $this->log->newest( UpdateLog::CAP );
		usort( $rows, static fn( array $a, array $b ): int => (int) $b['id'] <=> (int) $a['id'] );
		$lines = array();
		foreach ( array_slice( $rows, 0, self::LOG_ROWS ) as $row ) {
			$lines[] = implode(
				', ',
				array(
					gmdate( 'c', (int) ( $row['time'] ?? 0 ) ),
					(string) ( $row['event'] ?? '' ),
					(string) ( $row['type'] ?? '' ),
					(string) ( $row['slug'] ?? '' ),
					(string) ( $row['from'] ?? '' ),
					(string) ( $row['to'] ?? '' ),
					! empty( $row['auto'] ) ? 'automatic' : 'manual',
					(string) ( $row['copy'] ?? '' ),
					(string) ( $row['code'] ?? '' ),
				)
			);
		}
		return $lines;
	}

	/**
	 * Home URL scheme and host only.
	 */
	private function site(): string {
		$parts = wp_parse_url( home_url() );
		return ( $parts['scheme'] ?? '' ) . '://' . ( $parts['host'] ?? '' );
	}

	/**
	 * The filesystem method WordPress would use.
	 */
	private function method(): string {
		if ( ! function_exists( 'get_filesystem_method' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		return (string) get_filesystem_method();
	}

	/**
	 * Free whole MB on the copy folder's disk; null when unknown.
	 */
	private function free_mb(): ?int {
		$root = $this->store->root();
		$dir  = is_dir( $root ) ? $root : WP_CONTENT_DIR;
		$free = function_exists( 'disk_free_space' ) ? @disk_free_space( $dir ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Unknown space is reported as unknown.
		return false === $free ? null : (int) round( $free / MB_IN_BYTES );
	}

	/**
	 * Per-item folders inside the copy folder.
	 *
	 * @return list<string>
	 */
	private function copy_folders(): array {
		$found = array();
		foreach ( array( 'plugins', 'themes' ) as $type ) {
			$dirs  = glob( $this->store->root() . '/' . $type . '/*', GLOB_ONLYDIR );
			$found = array_merge( $found, $dirs ? $dirs : array() );
		}
		return $found;
	}

	/**
	 * Names and versions of active plugins.
	 */
	private function active_plugins(): string {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$all    = get_plugins();
		$active = array();
		foreach ( (array) get_option( 'active_plugins', array() ) as $file ) {
			if ( isset( $all[ $file ] ) ) {
				$active[] = $all[ $file ]['Name'] . ' ' . $all[ $file ]['Version'];
			}
		}
		return implode( '; ', $active );
	}

	/**
	 * Active theme and its parent, names and versions.
	 */
	private function theme(): string {
		$theme = wp_get_theme();
		$text  = $theme->get( 'Name' ) . ' ' . $theme->get( 'Version' );
		if ( $theme->parent() ) {
			$text .= ' (parent: ' . $theme->parent()->get( 'Name' ) . ' ' . $theme->parent()->get( 'Version' ) . ')';
		}
		return $text;
	}

	/**
	 * One line of plain text.
	 *
	 * @param string $value Raw value.
	 */
	private function clean( string $value ): string {
		return sanitize_text_field( $value );
	}
}
