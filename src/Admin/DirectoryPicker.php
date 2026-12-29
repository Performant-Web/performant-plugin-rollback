<?php
/**
 * The "earlier WordPress.org version" section and the version-list page (SPEC §9, F10, flow 10, v0.3).
 *
 * @package Performant\PluginRollback
 */

namespace Performant\PluginRollback\Admin;

use Performant\PluginRollback\DirectoryVersions;
use Performant\PluginRollback\FilesystemCheck;

/**
 * Rendering the section makes no outside request. Only the version-list page does, and that page load is the owner's click.
 */
final class DirectoryPicker {

	/**
	 * Directory versions.
	 *
	 * @var DirectoryVersions
	 */
	private DirectoryVersions $directory;

	/**
	 * Constructor.
	 *
	 * @param DirectoryVersions|null $directory Directory versions; the default when null.
	 */
	public function __construct( ?DirectoryVersions $directory = null ) {
		$this->directory = $directory ?? new DirectoryVersions();
	}

	/**
	 * Whether this request asks for the version list.
	 */
	public static function requested(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification -- A read-only page.
		return 'versions' === sanitize_key( wp_unslash( (string) ( $_GET['action'] ?? '' ) ) );
	}

	/**
	 * The section on the screen: no outside request.
	 */
	public function render_section(): void {
		if ( ! current_user_can( 'update_plugins' ) ) {
			return;
		}
		echo '<h2>' . esc_html__( 'Roll back to an earlier WordPress.org version', 'performant-plugin-rollback' ) . '</h2>';
		$status = ( new FilesystemCheck() )->status();
		if ( ! $status['restores'] ) {
			echo '<p>' . esc_html( $status['reason'] ) . '</p>';
			return;
		}
		$options = $this->options();
		if ( ! $options ) {
			echo '<p>' . esc_html__( 'No plugin here is from the WordPress.org directory, or WordPress has not checked them there yet (Dashboard → Updates).', 'performant-plugin-rollback' ) . '</p>';
			return;
		}
		echo '<form method="get" action="' . esc_url( admin_url( 'tools.php' ) ) . '">'
			. '<input type="hidden" name="page" value="' . esc_attr( RollbackScreen::SLUG ) . '" />'
			. '<input type="hidden" name="action" value="versions" />'
			. '<p><label for="perfrollback-directory-plugin">' . esc_html__( 'Plugin', 'performant-plugin-rollback' ) . '</label> '
			. '<select id="perfrollback-directory-plugin" name="plugin">';
		foreach ( $options as $basename => $name ) {
			echo '<option value="' . esc_attr( $basename ) . '">' . esc_html( $name ) . '</option>';
		}
		echo '</select> <button type="submit" class="button">' . esc_html__( 'Show earlier versions', 'performant-plugin-rollback' ) . '</button></p></form>';
	}

	/**
	 * The version-list page. This is the one place a request to WordPress.org is made.
	 */
	public function render(): void {
		if ( ! current_user_can( 'update_plugins' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to restore this item.', 'performant-plugin-rollback' ), 403 );
		}
		if ( $this->restores_refused() ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification -- A read-only page.
		$basename = sanitize_text_field( wp_unslash( (string) ( $_GET['plugin'] ?? '' ) ) );
		$listed   = $this->directory->versions( $basename );
		if ( ! $listed['ok'] ) {
			$this->back( $listed['reason'] );
			return;
		}
		$name = $this->name( $basename );
		if ( ! $listed['versions'] ) {
			/* translators: %s: installed version. */
			$this->back( sprintf( __( 'WordPress.org lists no version of this plugin earlier than %s.', 'performant-plugin-rollback' ), $listed['installed'] ) );
			return;
		}
		echo '<h2>' . esc_html( $name ) . '</h2>';
		echo '<p>' . esc_html(
			sprintf(
				/* translators: %s: installed version. */
				__( 'Installed version: %s', 'performant-plugin-rollback' ),
				$listed['installed']
			)
		) . '</p>';
		echo '<form method="get" action="' . esc_url( admin_url( 'tools.php' ) ) . '">'
			. '<input type="hidden" name="page" value="' . esc_attr( RollbackScreen::SLUG ) . '" />'
			. '<input type="hidden" name="action" value="confirm-version" />'
			. '<input type="hidden" name="plugin" value="' . esc_attr( $basename ) . '" />'
			. '<p><label for="perfrollback-directory-version">' . esc_html__( 'Earlier version', 'performant-plugin-rollback' ) . '</label> '
			. '<select id="perfrollback-directory-version" name="version">';
		foreach ( $listed['versions'] as $entry ) {
			echo '<option value="' . esc_attr( $entry['version'] ) . '">' . esc_html( $entry['version'] ) . '</option>';
		}
		echo '</select></p><p><button type="submit" class="button button-primary">' . esc_html__( 'Continue', 'performant-plugin-rollback' ) . '</button> '
			. '<a href="' . esc_url( self::log_url() ) . '">' . esc_html__( 'Cancel', 'performant-plugin-rollback' ) . '</a></p></form>';
	}

	/**
	 * The screen's own URL.
	 */
	public static function log_url(): string {
		return add_query_arg( 'page', RollbackScreen::SLUG, admin_url( 'tools.php' ) );
	}

	/**
	 * Refuses the page, with the reason, when restores are off. Checked before any WordPress.org request, so a
	 * refused page makes none (SPEC §6.8: never fail silently on a filesystem we can't write).
	 */
	private function restores_refused(): bool {
		$status = ( new FilesystemCheck() )->status();
		if ( $status['restores'] ) {
			return false;
		}
		$this->back( $status['reason'] );
		return true;
	}

	/**
	 * A reason and a way back.
	 *
	 * @param string $reason Why there is no list.
	 */
	private function back( string $reason ): void {
		echo '<div class="notice notice-error inline"><p>' . esc_html( $reason ) . '</p></div>'
			. '<p><a href="' . esc_url( self::log_url() ) . '">' . esc_html__( 'Back to the update log', 'performant-plugin-rollback' ) . '</a></p>';
	}

	/**
	 * Eligible plugins, by name, case-insensitive.
	 *
	 * @return array<string, string> Basename => name.
	 */
	private function options(): array {
		$out = array();
		foreach ( $this->plugins() as $basename => $data ) {
			if ( $this->directory->eligible( (string) $basename )['ok'] ) {
				$out[ (string) $basename ] = '' !== (string) $data['Name'] ? (string) $data['Name'] : (string) $basename;
			}
		}
		uasort( $out, 'strcasecmp' );
		return $out;
	}

	/**
	 * A plugin's display name.
	 *
	 * @param string $basename Basename.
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
