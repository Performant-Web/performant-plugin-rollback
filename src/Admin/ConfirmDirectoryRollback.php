<?php
/**
 * The directory-version confirm page, its Confirm handler and the result (SPEC §9, F10, §6.2, flow 10, v0.3).
 *
 * @package Performant\PluginRollback
 */

namespace Performant\PluginRollback\Admin;

use Performant\PluginRollback\DirectoryRollback;

/**
 * The GET page changes nothing and makes no outside request; the POST needs the capability, the nonce and `confirm=1`.
 */
final class ConfirmDirectoryRollback {

	/**
	 * The result of a POST: a notice class and text, or null.
	 *
	 * @var array{0: string, 1: string}|null
	 */
	private ?array $notice = null;

	/**
	 * Nonce action for a plugin and version.
	 *
	 * @param string $basename Plugin basename.
	 * @param string $version  Version.
	 */
	public static function nonce_action( string $basename, string $version ): string {
		return 'perfrollback_directory_' . $basename . '_' . $version;
	}

	/**
	 * Whether this request is a POST.
	 */
	private static function is_post(): bool {
		return 'POST' === sanitize_text_field( wp_unslash( (string) ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) );
	}

	/**
	 * Whether this request asks for the confirm page.
	 */
	public static function requested(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification -- A read-only page.
		return 'confirm-version' === sanitize_key( wp_unslash( (string) ( $_GET['action'] ?? '' ) ) ) && ! self::is_post();
	}

	/**
	 * Run a Confirm POST, if this request is one. Called on the screen's load hook, before any output.
	 */
	public function handle_post(): void {
		// phpcs:ignore WordPress.Security.NonceVerification -- Checked below.
		if ( ! self::is_post() || ! isset( $_POST['directory_plugin'], $_POST['directory_version'] ) ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification
		$basename = sanitize_text_field( wp_unslash( (string) $_POST['directory_plugin'] ) );
		$version  = sanitize_text_field( wp_unslash( (string) $_POST['directory_version'] ) );
		$sure     = isset( $_POST['confirm'] ) && '1' === sanitize_text_field( wp_unslash( (string) $_POST['confirm'] ) );
		// phpcs:enable WordPress.Security.NonceVerification
		if ( ! current_user_can( 'update_plugins' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to restore this item.', 'performant-plugin-rollback' ), 403 );
		}
		check_admin_referer( self::nonce_action( $basename, $version ) );
		$result = ( new DirectoryRollback() )->rollback( $basename, $version, $sure );
		if ( $result['ok'] ) {
			$this->notice = array(
				'notice-success',
				sprintf(
					/* translators: 1: plugin name, 2: the version now installed. */
					__( '%1$s is now version %2$s.', 'performant-plugin-rollback' ),
					$this->name( $basename ),
					$result['to']
				),
			);
			return;
		}
		$this->notice = array( 'notice-error', $result['reason'] );
	}

	/**
	 * Print the result of a POST, if there was one.
	 */
	public function render_notice(): void {
		if ( $this->notice ) {
			echo '<div class="notice ' . esc_attr( $this->notice[0] ) . ' inline"><p>' . esc_html( $this->notice[1] ) . '</p></div>';
		}
	}

	/**
	 * Print the confirm page inside the screen's wrap (GET; changes nothing, requests nothing).
	 */
	public function render(): void {
		if ( ! current_user_can( 'update_plugins' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to restore this item.', 'performant-plugin-rollback' ), 403 );
		}
		// phpcs:disable WordPress.Security.NonceVerification -- A read-only page.
		$basename = sanitize_text_field( wp_unslash( (string) ( $_GET['plugin'] ?? '' ) ) );
		$version  = sanitize_text_field( wp_unslash( (string) ( $_GET['version'] ?? '' ) ) );
		// phpcs:enable WordPress.Security.NonceVerification
		$plugins = $this->plugins();
		if ( ! isset( $plugins[ $basename ] ) || '' === $version ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'This plugin is not installed.', 'performant-plugin-rollback' ) . '</p></div>'
				. '<p><a href="' . esc_url( DirectoryPicker::log_url() ) . '">' . esc_html__( 'Back to the update log', 'performant-plugin-rollback' ) . '</a></p>';
			return;
		}
		$name = $this->name( $basename );
		echo '<h2>' . esc_html( sprintf( /* translators: %s: plugin name. */ __( 'Roll back %s?', 'performant-plugin-rollback' ), $name ) ) . '</h2>';
		echo '<p>' . esc_html(
			sprintf(
				/* translators: 1: plugin name, 2: the version to install, 3: the installed version. */
				__( 'This puts %1$s %2$s in place of %3$s.', 'performant-plugin-rollback' ),
				$name,
				$version,
				(string) $plugins[ $basename ]['Version']
			)
		) . '</p>';
		echo '<div class="notice notice-warning inline"><p>' . esc_html(
			sprintf(
				/* translators: %s: item name. */
				__( 'Database changes made by the newer version are not undone. If %s changed its data when it updated, the older version may not work with that data.', 'performant-plugin-rollback' ),
				$name
			)
		) . '</p></div>';
		echo '<p>' . esc_html__( 'The chosen version is downloaded from WordPress.org when you click Confirm.', 'performant-plugin-rollback' ) . '</p>';
		echo '<form method="post" action="' . esc_url( DirectoryPicker::log_url() ) . '">';
		wp_nonce_field( self::nonce_action( $basename, $version ) );
		echo '<input type="hidden" name="directory_plugin" value="' . esc_attr( $basename ) . '" />'
			. '<input type="hidden" name="directory_version" value="' . esc_attr( $version ) . '" />'
			. '<input type="hidden" name="confirm" value="1" />';
		echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Confirm', 'performant-plugin-rollback' ) . '</button> '
			. '<a href="' . esc_url( DirectoryPicker::log_url() ) . '">' . esc_html__( 'Cancel', 'performant-plugin-rollback' ) . '</a></p></form>';
	}

	/**
	 * Display name.
	 *
	 * @param string $basename Plugin basename.
	 */
	private function name( string $basename ): string {
		$name = (string) ( $this->plugins()[ $basename ]['Name'] ?? '' );
		return '' !== $name ? $name : $basename;
	}

	/**
	 * Installed plugins.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function plugins(): array {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		return get_plugins();
	}
}
