<?php
/**
 * The restore confirm page, its Confirm handler and the result (SPEC §9, F4, §6.2, flows 3 and 7).
 *
 * @package Performant\PluginRollback
 */

namespace Performant\PluginRollback\Admin;

use Performant\PluginRollback\CopyVerifier;
use Performant\PluginRollback\FilesystemCheck;
use Performant\PluginRollback\Restorer;

/**
 * One item at a time. The GET page changes nothing; the POST needs the nonce and `confirm=1`.
 * The result is shown in the same response, above the log, so nothing extra is stored.
 */
final class ConfirmRestore {

	/**
	 * The result of a POST: a notice class and text, or null.
	 *
	 * @var array{0: string, 1: string}|null
	 */
	private ?array $notice = null;

	/**
	 * Nonce action for an item.
	 *
	 * @param string $type Item type.
	 * @param string $slug Item slug.
	 */
	public static function nonce_action( string $type, string $slug ): string {
		return 'perfrollback_restore_' . $type . '|' . $slug;
	}

	/**
	 * Run a Confirm POST, if this request is one. Called on the screen's load hook, before any output.
	 */
	public function handle_post(): void {
		// phpcs:ignore WordPress.Security.NonceVerification -- Checked below, once the item is known.
		if ( ! self::is_post() || ! isset( $_POST['type'], $_POST['slug'] ) ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification
		$type = sanitize_key( wp_unslash( (string) $_POST['type'] ) );
		$slug = sanitize_text_field( wp_unslash( (string) $_POST['slug'] ) );
		$sure = isset( $_POST['confirm'] ) && '1' === sanitize_text_field( wp_unslash( (string) $_POST['confirm'] ) );
		// phpcs:enable WordPress.Security.NonceVerification
		// Capability and nonce come before the installed check, so an unauthorised request learns nothing about what is installed.
		$this->require_capability( $type );
		check_admin_referer( self::nonce_action( $type, $slug ) );
		if ( ! $this->installed( $type, $slug ) ) {
			$this->notice = array( 'notice-error', __( 'This item is not installed.', 'performant-plugin-rollback' ) );
			return;
		}
		if ( ! $sure ) {
			return;
		}
		$result = ( new Restorer() )->restore( $type, $slug );
		if ( $result['ok'] ) {
			$this->notice = array(
				'notice-success',
				sprintf(
					/* translators: 1: item name, 2: the version restored. */
					__( 'Restored %1$s %2$s. The copy has been removed.', 'performant-plugin-rollback' ),
					$this->name( $type, $slug ),
					$result['to']
				),
			);
			return;
		}
		$this->notice = array( 'notice-error', $result['reason'] );
	}

	/**
	 * Whether this request asks for the confirm page.
	 */
	public static function requested(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification -- A read-only page.
		return 'confirm' === sanitize_key( wp_unslash( (string) ( $_GET['action'] ?? '' ) ) ) && ! self::is_post();
	}

	/**
	 * Whether this request is a POST.
	 */
	private static function is_post(): bool {
		return 'POST' === sanitize_text_field( wp_unslash( (string) ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) );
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
	 * Print the confirm page inside the screen's wrap (GET; changes nothing).
	 */
	public function render(): void {
		// phpcs:disable WordPress.Security.NonceVerification -- A read-only page.
		$type = sanitize_key( wp_unslash( (string) ( $_GET['type'] ?? '' ) ) );
		$slug = sanitize_text_field( wp_unslash( (string) ( $_GET['slug'] ?? '' ) ) );
		// phpcs:enable WordPress.Security.NonceVerification
		if ( ! $this->installed( $type, $slug ) ) {
			$this->back_notice( __( 'This item is not installed.', 'performant-plugin-rollback' ) );
			return;
		}
		$this->require_capability( $type );
		$name   = $this->name( $type, $slug );
		$status = ( new FilesystemCheck() )->status();
		if ( ! $status['restores'] ) {
			$this->back_notice( $status['reason'] );
			return;
		}
		$verdict = ( new CopyVerifier() )->verify( $type, $slug );
		if ( ! $verdict['ok'] ) {
			$this->back_notice( $verdict['reason'] );
			return;
		}
		$this->render_form( $type, $slug, $name, $verdict['version'] );
	}

	/**
	 * The warning, the form and the Cancel link.
	 *
	 * @param string $type    Item type.
	 * @param string $slug    Item slug.
	 * @param string $name    Display name.
	 * @param string $version The copy's version.
	 */
	private function render_form( string $type, string $slug, string $name, string $version ): void {
		echo '<h2>' . esc_html( sprintf( /* translators: %s: item name. */ __( 'Restore %s?', 'performant-plugin-rollback' ), $name ) ) . '</h2>';
		echo '<p>' . esc_html(
			sprintf(
				/* translators: 1: item name, 2: the copy's version, 3: the installed version. */
				__( 'This puts %1$s %2$s back in place of %3$s.', 'performant-plugin-rollback' ),
				$name,
				$version,
				$this->installed_version( $type, $slug )
			)
		) . '</p>';
		echo '<div class="notice notice-warning inline"><p>' . esc_html(
			sprintf(
				/* translators: %s: item name. */
				__( 'Database changes made by the newer version are not undone. If %s changed its data when it updated, the older version may not work with that data.', 'performant-plugin-rollback' ),
				$name
			)
		) . '</p></div>';
		echo '<form method="post" action="' . esc_url( $this->log_url() ) . '">';
		wp_nonce_field( self::nonce_action( $type, $slug ) );
		echo '<input type="hidden" name="type" value="' . esc_attr( $type ) . '" />'
			. '<input type="hidden" name="slug" value="' . esc_attr( $slug ) . '" />'
			. '<input type="hidden" name="confirm" value="1" />';
		echo '<p><button type="submit" class="button button-primary">' . esc_html(
			sprintf(
				/* translators: %s: the version to restore. */
				__( 'Restore %s', 'performant-plugin-rollback' ),
				$version
			)
		) . '</button> <a href="' . esc_url( $this->log_url() ) . '">' . esc_html__( 'Cancel', 'performant-plugin-rollback' ) . '</a></p></form>';
	}

	/**
	 * A reason and a way back, with no form.
	 *
	 * @param string $reason Why there is nothing to confirm.
	 */
	private function back_notice( string $reason ): void {
		echo '<div class="notice notice-error inline"><p>' . esc_html( $reason ) . '</p></div>'
			. '<p><a href="' . esc_url( $this->log_url() ) . '">' . esc_html__( 'Back to the update log', 'performant-plugin-rollback' ) . '</a></p>';
	}

	/**
	 * The screen's own URL.
	 */
	private function log_url(): string {
		return add_query_arg( 'page', RollbackScreen::SLUG, admin_url( 'tools.php' ) );
	}

	/**
	 * The item must be installed; `..` never is.
	 *
	 * @param string $type Item type.
	 * @param string $slug Item slug.
	 */
	private function installed( string $type, string $slug ): bool {
		if ( '' === $slug || false !== strpos( $slug, '..' ) ) {
			return false;
		}
		if ( 'plugin' === $type ) {
			return array_key_exists( $slug, $this->plugins() );
		}
		return 'theme' === $type && wp_get_theme( $slug )->exists();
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

	/**
	 * Stop without the capability for this type. A type that is neither plugin nor theme has no capability, so it stops too.
	 *
	 * @param string $type Item type.
	 */
	private function require_capability( string $type ): void {
		$capability = array(
			'plugin' => 'update_plugins',
			'theme'  => 'update_themes',
		)[ $type ] ?? '';
		if ( '' === $capability || ! current_user_can( $capability ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to restore this item.', 'performant-plugin-rollback' ), 403 );
		}
	}

	/**
	 * Display name.
	 *
	 * @param string $type Item type.
	 * @param string $slug Item slug.
	 */
	private function name( string $type, string $slug ): string {
		$name = 'theme' === $type ? (string) wp_get_theme( $slug )->get( 'Name' ) : (string) ( $this->plugins()[ $slug ]['Name'] ?? '' );
		return '' !== $name ? $name : $slug;
	}

	/**
	 * Installed version.
	 *
	 * @param string $type Item type.
	 * @param string $slug Item slug.
	 */
	private function installed_version( string $type, string $slug ): string {
		return 'theme' === $type ? (string) wp_get_theme( $slug )->get( 'Version' ) : (string) ( $this->plugins()[ $slug ]['Version'] ?? '' );
	}
}
