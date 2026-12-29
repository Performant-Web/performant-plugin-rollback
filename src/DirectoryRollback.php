<?php
/**
 * Rolls a plugin back to an earlier version the WordPress.org directory lists (SPEC F10, v0.3).
 *
 * @package Performant\PluginRollback
 */

namespace Performant\PluginRollback;

use Throwable;

/**
 * Downloads with core's own upgrader steps (signature check included), checks the package, and swaps it in
 * through Restorer, so §6.3 holds. It makes no copy of the current version and leaves a local copy alone.
 * Nothing is requested until the owner has confirmed (§6.2).
 */
final class DirectoryRollback {

	/**
	 * Versions the directory lists.
	 *
	 * @var DirectoryVersions
	 */
	private DirectoryVersions $versions;

	/**
	 * The swap.
	 *
	 * @var Restorer
	 */
	private Restorer $restorer;

	/**
	 * The update log.
	 *
	 * @var UpdateLog
	 */
	private UpdateLog $log;

	/**
	 * Defaults are the plugin's own parts; tests pass fixtures.
	 *
	 * @param DirectoryVersions|null $versions Directory versions.
	 * @param Restorer|null          $restorer Restorer.
	 * @param UpdateLog|null         $log      Update log.
	 */
	public function __construct( ?DirectoryVersions $versions = null, ?Restorer $restorer = null, ?UpdateLog $log = null ) {
		$this->versions = $versions ?? new DirectoryVersions();
		$this->restorer = $restorer ?? new Restorer();
		$this->log      = $log ?? new UpdateLog();
	}

	/**
	 * Roll the plugin back to a version the directory lists.
	 *
	 * @param string $basename Plugin basename.
	 * @param string $version  The version to install.
	 * @param bool   $confirm  Whether the owner confirmed the warning.
	 * @return array{ok: bool, code: string, step?: string, reason: string, from: string, to: string}
	 */
	public function rollback( string $basename, string $version, bool $confirm ): array {
		if ( ! current_user_can( 'update_plugins' ) ) {
			return $this->result( false, 'forbidden', __( 'You are not allowed to update plugins.', 'performant-plugin-rollback' ) );
		}
		if ( ! $confirm ) {
			return $this->result( false, 'confirm_required', __( 'Confirm the warning first. Nothing was requested.', 'performant-plugin-rollback' ) );
		}
		$listed = $this->versions->versions( $basename );
		if ( ! $listed['ok'] ) {
			return $this->result( false, $listed['code'], $listed['reason'], $listed['installed'] );
		}
		$from = $listed['installed'];
		$url  = '';
		foreach ( $listed['versions'] as $entry ) {
			if ( $entry['version'] === $version ) {
				$url = $entry['url'];
			}
		}
		if ( '' === $url ) {
			return $this->result(
				false,
				'version_not_listed',
				/* translators: %s: version number. */
				sprintf( __( 'WordPress.org does not list version %s of this plugin as earlier than the installed one.', 'performant-plugin-rollback' ), $version ),
				$from
			);
		}
		return $this->install( $basename, $version, $url, $from );
	}

	/**
	 * Steps 3 to 7: download, unpack, check, swap; always clean up.
	 *
	 * @param string $basename Plugin basename.
	 * @param string $version  Version to install.
	 * @param string $url      Download link from the directory's list.
	 * @param string $from     Installed version.
	 * @return array{ok: bool, code: string, step?: string, reason: string, from: string, to: string}
	 */
	private function install( string $basename, string $version, string $url, string $from ): array {
		if ( 'downloads.wordpress.org' !== wp_parse_url( $url, PHP_URL_HOST ) ) {
			return $this->failed( 'step-download', __( 'the download is not from WordPress.org', 'performant-plugin-rollback' ), $from, $version );
		}
		if ( ! class_exists( 'Plugin_Upgrader', false ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		}
		$upgrader = new \Plugin_Upgrader( new \Automatic_Upgrader_Skin() );
		$upgrader->init();
		$file    = '';
		$working = '';
		try {
			$file = $upgrader->download_package( $url, true );
			if ( is_wp_error( $file ) ) {
				$file = '';
				return $this->failed( 'step-download', __( 'the download did not work', 'performant-plugin-rollback' ), $from, $version );
			}
			$working = $upgrader->unpack_package( $file, true );
			if ( is_wp_error( $working ) ) {
				$working = '';
				return $this->failed( 'step-unpack', __( 'the downloaded file could not be unpacked', 'performant-plugin-rollback' ), $from, $version );
			}
			$folder = trailingslashit( $working ) . dirname( $basename );
			if ( Versions::plugin( $folder . '/' . basename( $basename ) ) !== $version ) {
				return $this->result( false, 'step-check', /* translators: %s: version number. */ sprintf( __( 'The downloaded package is not version %s of this plugin.', 'performant-plugin-rollback' ), $version ), $from, $version, 'step-check' );
			}
			$failed = $this->restorer->swap_in( $basename, $folder );
			if ( null !== $failed ) {
				return $this->failed( $failed[0], $failed[1], $from, $version );
			}
			$this->finish( $basename, $from, $version );
			return $this->result( true, 'ok', '', $from, $version );
		} catch ( Throwable $e ) {
			unset( $e );
			return $this->failed( 'restore-failed', __( 'an unexpected error stopped it', 'performant-plugin-rollback' ), $from, $version );
		} finally {
			$this->clean( $file, $working );
		}
	}

	/**
	 * Delete the downloaded file and the unpacked working folder.
	 *
	 * @param mixed $file    Path of the download, or '' / WP_Error.
	 * @param mixed $working Path of the unpacked folder, or ''.
	 */
	private function clean( $file, $working ): void {
		global $wp_filesystem;
		if ( is_string( $file ) && '' !== $file && file_exists( $file ) ) {
			wp_delete_file( $file );
		}
		if ( is_string( $working ) && '' !== $working && $wp_filesystem ) {
			$wp_filesystem->delete( $working, true );
		}
	}

	/**
	 * Log the rollback and tell other code. No copy is made or removed.
	 *
	 * @param string $basename Plugin basename.
	 * @param string $from     Version that was installed.
	 * @param string $to       Version installed now.
	 */
	private function finish( string $basename, string $from, string $to ): void {
		$plugins = get_plugins();
		$name    = (string) ( $plugins[ $basename ]['Name'] ?? '' );
		$this->log->add(
			array(
				'time'   => time(),
				'event'  => 'restore',
				'source' => 'directory',
				'type'   => 'plugin',
				'slug'   => $basename,
				'name'   => '' !== $name ? $name : $basename,
				'from'   => $from,
				'to'     => $to,
				'auto'   => false,
				'copy'   => 'none',
				'code'   => 'ok',
				'reason' => '',
			)
		);
		do_action( 'perfrollback_restored', 'plugin', $basename, $from, $to );
	}

	/**
	 * A failed step, in plain words.
	 *
	 * @param string $step  Step code, such as step-download.
	 * @param string $cause Why.
	 * @param string $from  Installed version.
	 * @param string $to    Version asked for.
	 * @return array{ok: bool, code: string, step?: string, reason: string, from: string, to: string}
	 */
	private function failed( string $step, string $cause, string $from, string $to ): array {
		return $this->result( false, $step, Restorer::failure_reason( $cause ), $from, $to, $step );
	}

	/**
	 * A result.
	 *
	 * @param bool   $ok     Whether it was rolled back.
	 * @param string $code   Machine code.
	 * @param string $reason Sentence for the screen.
	 * @param string $from   Installed version.
	 * @param string $to     Version asked for.
	 * @param string $step   Failed step, when one failed.
	 * @return array{ok: bool, code: string, step?: string, reason: string, from: string, to: string}
	 */
	private function result( bool $ok, string $code, string $reason, string $from = '', string $to = '', string $step = '' ): array {
		$out = array(
			'ok'     => $ok,
			'code'   => $code,
			'reason' => $reason,
			'from'   => $from,
			'to'     => $to,
		);
		if ( '' !== $step ) {
			$out['step'] = $step;
		}
		return $out;
	}
}
