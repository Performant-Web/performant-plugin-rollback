<?php
/**
 * Whether a plugin is from the WordPress.org directory, and the earlier versions the directory lists (SPEC F10, v0.3).
 *
 * @package Performant\PluginRollback
 */

namespace Performant\PluginRollback;

/**
 * Callers (the screen, DirectoryRollback) check the update_plugins capability. Nothing here is cached (SPEC §14).
 */
final class DirectoryVersions {

	/**
	 * Whether the filesystem allows restores.
	 *
	 * @var FilesystemCheck
	 */
	private FilesystemCheck $filesystem;

	/**
	 * Constructor.
	 *
	 * @param FilesystemCheck|null $filesystem Filesystem check; the default one when null.
	 */
	public function __construct( ?FilesystemCheck $filesystem = null ) {
		$this->filesystem = $filesystem ?? new FilesystemCheck();
	}

	/**
	 * Whether F10 applies to a plugin. Makes no outside request.
	 *
	 * @param string $basename Plugin basename, such as akismet/akismet.php.
	 * @return array{ok: bool, code: string, reason: string, slug: string}
	 */
	public function eligible( string $basename ): array {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$plugins = get_plugins();
		if ( ! isset( $plugins[ $basename ] ) ) {
			return $this->refuse( 'not_installed', __( 'This plugin is not installed.', 'performant-plugin-rollback' ) );
		}
		if ( plugin_basename( PERFROLLBACK_FILE ) === $basename ) {
			return $this->refuse( 'self', __( 'This plugin cannot roll itself back.', 'performant-plugin-rollback' ) );
		}
		if ( false === strpos( $basename, '/' ) ) {
			return $this->refuse( 'single_file', __( 'Single-file plugins cannot be rolled back to a directory version.', 'performant-plugin-rollback' ) );
		}
		if ( ! $this->update_uri_is_directory( (string) ( $plugins[ $basename ]['UpdateURI'] ?? '' ) ) ) {
			return $this->not_directory();
		}
		$slug = $this->directory_slug( $basename );
		if ( '' === $slug ) {
			return $this->not_directory();
		}
		$status = $this->filesystem->status();
		if ( ! $status['restores'] ) {
			return $this->refuse( $status['code'], $status['reason'] );
		}
		return array(
			'ok'     => true,
			'code'   => 'ok',
			'reason' => '',
			'slug'   => $slug,
		);
	}

	/**
	 * The earlier versions the directory lists, newest first. Asks WordPress.org, so call it only when the owner asks.
	 *
	 * @param string $basename Plugin basename.
	 * @return array{ok: bool, code: string, reason: string, installed: string, versions: list<array{version: string, url: string}>}
	 */
	public function versions( string $basename ): array {
		$eligible = $this->eligible( $basename );
		if ( ! $eligible['ok'] ) {
			return $this->failure( $eligible['code'], $eligible['reason'] );
		}
		$installed = Versions::plugin( WP_PLUGIN_DIR . '/' . $basename );
		if ( ! function_exists( 'plugins_api' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
		}
		$info = plugins_api(
			'plugin_information',
			array(
				'slug'   => $eligible['slug'],
				'fields' => array(
					'versions' => true,
					'sections' => false,
				),
			)
		);
		if ( is_wp_error( $info ) ) {
			return $this->failure(
				'directory_unavailable',
				/* translators: %s: the error message. */
				sprintf( __( 'WordPress.org could not be reached: %s. Nothing was changed.', 'performant-plugin-rollback' ), $info->get_error_message() ),
				$installed
			);
		}
		$listed = is_object( $info ) && isset( $info->versions ) && is_array( $info->versions ) ? $info->versions : null;
		if ( null === $listed ) {
			return $this->failure( 'not_listed', __( 'WordPress.org no longer lists this plugin.', 'performant-plugin-rollback' ), $installed );
		}
		return array(
			'ok'        => true,
			'code'      => 'ok',
			'reason'    => '',
			'installed' => $installed,
			'versions'  => $this->earlier( $listed, $installed ),
		);
	}

	/**
	 * Whether the Update URI header is empty or names wordpress.org, as core treats it.
	 *
	 * @param string $uri Update URI header.
	 */
	private function update_uri_is_directory( string $uri ): bool {
		$uri = strtolower( trim( $uri ) );
		if ( '' === $uri ) {
			return true;
		}
		$host = wp_parse_url( false === strpos( $uri, '://' ) ? 'https://' . $uri : $uri, PHP_URL_HOST );
		return in_array( $host, array( 'wordpress.org', 'w.org' ), true );
	}

	/**
	 * The directory slug from core's own update record; '' when core has none from w.org.
	 *
	 * @param string $basename Plugin basename.
	 */
	private function directory_slug( string $basename ): string {
		$updates = get_site_transient( 'update_plugins' );
		if ( ! is_object( $updates ) ) {
			return '';
		}
		foreach ( array( 'response', 'no_update' ) as $key ) {
			$group = isset( $updates->$key ) && is_array( $updates->$key ) ? $updates->$key : array();
			$entry = $group[ $basename ] ?? null;
			if ( is_object( $entry ) && isset( $entry->id, $entry->slug ) && is_string( $entry->id ) && 0 === strpos( $entry->id, 'w.org/plugins/' ) ) {
				return (string) $entry->slug;
			}
		}
		return '';
	}

	/**
	 * Versions strictly below the installed one with a downloads.wordpress.org link, newest first.
	 *
	 * @param array<mixed> $listed    Version => link, as plugins_api returns it.
	 * @param string       $installed Installed version.
	 * @return list<array{version: string, url: string}>
	 */
	private function earlier( array $listed, string $installed ): array {
		$out = array();
		foreach ( $listed as $version => $url ) {
			$version = (string) $version;
			if ( 'trunk' === $version || ! is_string( $url ) || ! $this->orderable( $version ) || ! version_compare( $version, $installed, '<' ) || ! $this->is_directory_download( $url ) ) {
				continue;
			}
			$out[] = array(
				'version' => $version,
				'url'     => $url,
			);
		}
		usort( $out, static fn( array $a, array $b ): int => version_compare( $b['version'], $a['version'] ) );
		return $out;
	}

	/**
	 * Whether version_compare() can order it: it starts with a digit (it gives no error for text, so look).
	 *
	 * @param string $version Version key.
	 */
	private function orderable( string $version ): bool {
		return 1 === preg_match( '/^\d+(?:[.\-+_]?[0-9A-Za-z]+)*$/', $version );
	}

	/**
	 * Whether a link is https, on downloads.wordpress.org exactly, under /plugin/ (SPEC §6.1).
	 *
	 * @param string $url Download link.
	 */
	private function is_directory_download( string $url ): bool {
		$parts = wp_parse_url( $url );
		return is_array( $parts )
			&& 'https' === ( $parts['scheme'] ?? '' )
			&& 'downloads.wordpress.org' === ( $parts['host'] ?? '' )
			&& ! isset( $parts['user'] )
			&& 0 === strpos( $parts['path'] ?? '', '/plugin/' );
	}

	/**
	 * The "not from the directory" refusal.
	 *
	 * @return array{ok: bool, code: string, reason: string, slug: string}
	 */
	private function not_directory(): array {
		return $this->refuse( 'not_directory', __( 'This plugin is not from the WordPress.org plugin directory, or WordPress has not checked it there yet (Dashboard → Updates). Its local copy, if there is one, can still be restored.', 'performant-plugin-rollback' ) );
	}

	/**
	 * An eligibility refusal.
	 *
	 * @param string $code   Short code.
	 * @param string $reason Why, in words.
	 * @return array{ok: bool, code: string, reason: string, slug: string}
	 */
	private function refuse( string $code, string $reason ): array {
		return array(
			'ok'     => false,
			'code'   => $code,
			'reason' => $reason,
			'slug'   => '',
		);
	}

	/**
	 * A failed version lookup.
	 *
	 * @param string $code      Short code.
	 * @param string $reason    Why, in words.
	 * @param string $installed Installed version, when known.
	 * @return array{ok: bool, code: string, reason: string, installed: string, versions: list<array{version: string, url: string}>}
	 */
	private function failure( string $code, string $reason, string $installed = '' ): array {
		return array(
			'ok'        => false,
			'code'      => $code,
			'reason'    => $reason,
			'installed' => $installed,
			'versions'  => array(),
		);
	}
}
