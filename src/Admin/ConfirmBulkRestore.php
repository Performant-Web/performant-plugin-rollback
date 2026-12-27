<?php
/**
 * The confirm page for several items, its Confirm handler and the result per item (SPEC §9 v0.2, F8, §6.2, flow 8).
 *
 * @package Performant\PluginRollback
 */

namespace Performant\PluginRollback\Admin;

use Performant\PluginRollback\BulkRestorer;
use Performant\PluginRollback\CopyVerifier;
use Performant\PluginRollback\FilesystemCheck;

/**
 * Shaped like ConfirmRestore: the GET page changes nothing; the POST needs the nonce and `confirm=1`.
 * BulkRestorer stays the one place that decides which items are restored.
 */
final class ConfirmBulkRestore {

	const NONCE_ACTION = 'perfrollback_restore_many';

	/**
	 * The result of a POST: a notice class and its lines, or null.
	 *
	 * @var array{0: string, 1: list<string>}|null
	 */
	private ?array $notice = null;

	/**
	 * Whether this request asks for the confirm page.
	 */
	public static function requested(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification -- A read-only page.
		return 'confirm-many' === sanitize_key( wp_unslash( (string) ( $_GET['action'] ?? '' ) ) ) && ! self::is_post();
	}

	/**
	 * Whether this request is a POST.
	 */
	private static function is_post(): bool {
		return 'POST' === sanitize_text_field( wp_unslash( (string) ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) );
	}

	/**
	 * Run a Confirm POST, if this request is one. Called on the screen's load hook, before any output.
	 */
	public function handle_post(): void {
		// phpcs:ignore WordPress.Security.NonceVerification -- Checked below, once the items are known.
		if ( ! self::is_post() || ! isset( $_POST['items'] ) ) {
			return;
		}
		$items = $this->items( 'POST' );
		$this->require_capabilities( $items );
		check_admin_referer( self::NONCE_ACTION );
		// phpcs:ignore WordPress.Security.NonceVerification -- Checked just above.
		if ( ! isset( $_POST['confirm'] ) || '1' !== sanitize_text_field( wp_unslash( (string) $_POST['confirm'] ) ) ) {
			return;
		}
		$refusal = $this->refusal( $items );
		if ( null !== $refusal ) {
			$this->notice = array( 'notice-error', array( $refusal ) );
			return;
		}
		$outcome = ( new BulkRestorer() )->restore( $items );
		if ( ! $outcome['ok'] ) {
			$this->notice = array( 'notice-error', array( $outcome['reason'] ) );
			return;
		}
		$lines = array();
		$done  = 0;
		foreach ( $outcome['results'] as $result ) {
			$name = $this->name( $result['type'], $result['slug'] );
			if ( $result['restored'] ) {
				++$done;
				/* translators: 1: item name, 2: the version restored. */
				$lines[] = sprintf( __( 'Restored %1$s %2$s.', 'performant-plugin-rollback' ), $name, $result['to'] );
			} else {
				/* translators: 1: item name, 2: why it was not restored. */
				$lines[] = sprintf( __( 'Not restored: %1$s: %2$s', 'performant-plugin-rollback' ), $name, $result['reason'] );
			}
		}
		$class        = count( $lines ) === $done ? 'notice-success' : ( $done > 0 ? 'notice-warning' : 'notice-error' );
		$this->notice = array( $class, $lines );
	}

	/**
	 * Print the result of a POST, if there was one.
	 */
	public function render_notice(): void {
		if ( ! $this->notice ) {
			return;
		}
		echo '<div class="notice ' . esc_attr( $this->notice[0] ) . ' inline">';
		foreach ( $this->notice[1] as $line ) {
			echo '<p>' . esc_html( $line ) . '</p>';
		}
		echo '</div>';
	}

	/**
	 * Print the confirm page inside the screen's wrap (GET; changes nothing).
	 */
	public function render(): void {
		$items = $this->items( 'GET' );
		if ( ! $items ) {
			$this->back_notice( __( 'Nothing selected. Tick the items to restore.', 'performant-plugin-rollback' ) );
			return;
		}
		$checked = ( new BulkRestorer() )->check( $items );
		if ( null !== $checked ) {
			$this->back_notice( $checked['reason'] );
			return;
		}
		$this->require_capabilities( $items );
		$refusal = $this->refusal( $items );
		if ( null !== $refusal ) {
			$this->back_notice( $refusal );
			return;
		}
		$this->render_form( $items );
	}

	/**
	 * The list, the warning once, the form and the Cancel link.
	 *
	 * @param list<array{type: string, slug: string}> $items Items in the order ticked.
	 */
	private function render_form( array $items ): void {
		$verifier = new CopyVerifier();
		$count    = count( $items );
		echo '<h2>' . esc_html( sprintf( /* translators: %d: number of items. */ _n( 'Restore %d item?', 'Restore %d items?', $count, 'performant-plugin-rollback' ), $count ) ) . '</h2><ul>';
		foreach ( $items as $item ) {
			$verdict = $verifier->verify( $item['type'], $item['slug'] );
			$name    = $this->name( $item['type'], $item['slug'] );
			$line    = $verdict['ok']
				/* translators: 1: item name, 2: installed version, 3: the copy's version. */
				? sprintf( __( '%1$s: %2$s → %3$s', 'performant-plugin-rollback' ), $name, $this->installed_version( $item['type'], $item['slug'] ), $verdict['version'] )
				/* translators: 1: item name, 2: why it will not be restored. */
				: sprintf( __( '%1$s: will not be restored: %2$s', 'performant-plugin-rollback' ), $name, $verdict['reason'] );
			echo '<li>' . esc_html( $line ) . '</li>';
		}
		echo '</ul><div class="notice notice-warning inline"><p>' . esc_html__( 'Database changes made by the newer versions are not undone. If any of these items changed its data when it updated, its older version may not work with that data.', 'performant-plugin-rollback' ) . '</p></div>';
		echo '<form method="post" action="' . esc_url( $this->log_url() ) . '" id="perfrollback-restore-many">';
		wp_nonce_field( self::NONCE_ACTION );
		foreach ( $items as $item ) {
			echo '<input type="hidden" name="items[]" value="' . esc_attr( $item['type'] . '|' . $item['slug'] ) . '" />';
		}
		echo '<input type="hidden" name="confirm" value="1" />';
		echo '<p><button type="submit" class="button button-primary" id="perfrollback-confirm-many">' . esc_html( sprintf( /* translators: %d: number of items. */ _n( 'Restore %d item', 'Restore %d items', $count, 'performant-plugin-rollback' ), $count ) ) . '</button> <a href="' . esc_url( $this->log_url() ) . '">' . esc_html__( 'Cancel', 'performant-plugin-rollback' ) . '</a></p></form>';
		// One request restores them all: show that it is working until the result page arrives.
		wp_print_inline_script_tag(
			"document.getElementById('perfrollback-restore-many').addEventListener('submit',function(){var b=document.getElementById('perfrollback-confirm-many');setTimeout(function(){b.disabled=true;b.textContent=" . wp_json_encode( __( 'Restoring…', 'performant-plugin-rollback' ) ) . ';},0);});'
		);
	}

	/**
	 * Why nothing may be restored right now, or null.
	 *
	 * @param list<array{type: string, slug: string}> $items Items.
	 */
	private function refusal( array $items ): ?string {
		if ( ! $items ) {
			return __( 'Nothing selected. Tick the items to restore.', 'performant-plugin-rollback' );
		}
		$checked = ( new BulkRestorer() )->check( $items );
		if ( null !== $checked ) {
			return $checked['reason'];
		}
		$status = ( new FilesystemCheck() )->status();
		return $status['restores'] ? null : $status['reason'];
	}

	/**
	 * Parse `items[]` (`<type>|<slug>`, split at the first `|`).
	 *
	 * @param string $method GET or POST.
	 * @return list<array{type: string, slug: string}>
	 */
	private function items( string $method ): array {
		// phpcs:disable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only for GET; POST is checked by the caller; each value is sanitized below.
		$raw = wp_unslash( 'POST' === $method ? ( $_POST['items'] ?? array() ) : ( $_GET['items'] ?? array() ) );
		// phpcs:enable
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$items = array();
		foreach ( $raw as $value ) {
			$value = is_string( $value ) ? sanitize_text_field( $value ) : '';
			$cut   = strpos( $value, '|' );
			// A malformed entry is kept as an empty slug so BulkRestorer::check() refuses the whole list.
			$items[] = false === $cut
				? array(
					'type' => '',
					'slug' => '',
				)
				: array(
					'type' => substr( $value, 0, $cut ),
					'slug' => substr( $value, $cut + 1 ),
				);
		}
		return $items;
	}

	/**
	 * Stop when the user cannot update one of the types sent.
	 *
	 * @param list<array{type: string, slug: string}> $items Items.
	 */
	private function require_capabilities( array $items ): void {
		foreach ( $items as $item ) {
			if ( ! current_user_can( 'theme' === $item['type'] ? 'update_themes' : 'update_plugins' ) ) {
				wp_die( esc_html__( 'Sorry, you are not allowed to restore this item.', 'performant-plugin-rollback' ), 403 );
			}
		}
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
	 * Display name, or the slug when there is none.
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
