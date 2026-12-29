<?php
/**
 * Tools → Plugin Rollback: the status line and the update log (SPEC §9, F3, F5, flows 2, 3, 4, 7).
 *
 * @package Performant\PluginRollback
 */

namespace Performant\PluginRollback\Admin;

use Performant\PluginRollback\ChangeDetector;
use Performant\PluginRollback\CopyVerifier;
use Performant\PluginRollback\Diagnostics;
use Performant\PluginRollback\FilesystemCheck;
use Performant\PluginRollback\Pruner;
use Performant\PluginRollback\UpdateLog;

/**
 * Server-rendered, no JavaScript and no assets. Restore links lead to the confirm page; nothing is changed here.
 */
final class RollbackScreen {

	const SLUG = 'performant-plugin-rollback';

	/**
	 * Capability to see the screen: editors and administrators (SPEC §9 roles).
	 */
	const CAPABILITY = 'edit_others_posts';

	/**
	 * The confirm page and its POST handler.
	 *
	 * @var ConfirmRestore
	 */
	private ConfirmRestore $confirm;

	/**
	 * The confirm page for several items and its POST handler.
	 *
	 * @var ConfirmBulkRestore
	 */
	private ConfirmBulkRestore $confirm_many;

	/**
	 * The earlier-version section and the version list (F10).
	 *
	 * @var DirectoryPicker
	 */
	private DirectoryPicker $picker;

	/**
	 * The directory-version confirm page and its POST handler (F10).
	 *
	 * @var ConfirmDirectoryRollback
	 */
	private ConfirmDirectoryRollback $confirm_directory;

	/**
	 * Constructor.
	 *
	 * @param ConfirmRestore|null     $confirm      Confirm page; the default when null.
	 * @param ConfirmBulkRestore|null $confirm_many Confirm page for several items; the default when null.
	 */
	public function __construct( ?ConfirmRestore $confirm = null, ?ConfirmBulkRestore $confirm_many = null ) {
		$this->confirm           = $confirm ?? new ConfirmRestore();
		$this->confirm_many      = $confirm_many ?? new ConfirmBulkRestore();
		$this->picker            = new DirectoryPicker();
		$this->confirm_directory = new ConfirmDirectoryRollback();
	}

	/**
	 * Hook the menu entry.
	 */
	public function hook(): void {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Add the one submenu, under Tools.
	 */
	public function add_menu(): void {
		$suffix = add_management_page(
			__( 'Plugin Rollback', 'performant-plugin-rollback' ),
			__( 'Plugin Rollback', 'performant-plugin-rollback' ),
			self::CAPABILITY,
			self::SLUG,
			array( $this, 'render' )
		);
		if ( $suffix ) {
			add_action( 'load-' . $suffix, array( $this, 'on_load' ) );
		}
	}

	/**
	 * Drop copies that no longer belong to anything before the screen shows them.
	 */
	public function on_load(): void {
		$this->confirm->handle_post();
		$this->confirm_many->handle_post();
		$this->confirm_directory->handle_post();
		( new Pruner() )->discard_stale();
		// F9 writes only here: for those who may see the screen, and not on the confirm page (SPEC §9 v0.2).
		if ( current_user_can( self::CAPABILITY ) && ! $this->on_subpage() ) {
			( new ChangeDetector() )->detect();
		}
	}

	/**
	 * Whether this request is one of the confirm or list pages rather than the log.
	 */
	private function on_subpage(): bool {
		return ConfirmRestore::requested() || ConfirmBulkRestore::requested() || DirectoryPicker::requested() || ConfirmDirectoryRollback::requested();
	}

	/**
	 * Print the screen.
	 */
	public function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'performant-plugin-rollback' ), 403 );
		}
		if ( ConfirmRestore::requested() ) {
			echo '<div class="wrap"><h1>' . esc_html__( 'Plugin Rollback', 'performant-plugin-rollback' ) . '</h1>';
			$this->confirm->render();
			echo '</div>';
			return;
		}
		if ( ConfirmBulkRestore::requested() ) {
			echo '<div class="wrap"><h1>' . esc_html__( 'Plugin Rollback', 'performant-plugin-rollback' ) . '</h1>';
			$this->confirm_many->render();
			echo '</div>';
			return;
		}
		if ( DirectoryPicker::requested() ) {
			echo '<div class="wrap"><h1>' . esc_html__( 'Plugin Rollback', 'performant-plugin-rollback' ) . '</h1>';
			$this->picker->render();
			echo '</div>';
			return;
		}
		if ( ConfirmDirectoryRollback::requested() ) {
			echo '<div class="wrap"><h1>' . esc_html__( 'Plugin Rollback', 'performant-plugin-rollback' ) . '</h1>';
			$this->confirm_directory->render();
			echo '</div>';
			return;
		}
		$status = ( new FilesystemCheck() )->status();
		$rows   = ( new UpdateLog() )->newest( UpdateLog::CAP );

		echo '<div class="wrap"><h1>' . esc_html__( 'Plugin Rollback', 'performant-plugin-rollback' ) . '</h1>';
		// Servers that ignore .htaccess (nginx) need this rule to keep copies unreadable by visitors (SPEC §15.1).
		echo '<p class="description">' . esc_html__( 'On nginx, add this rule to the server block so visitors cannot read the copies:', 'performant-plugin-rollback' ) . ' <code>' . esc_html( 'location ~ /wp-content/perfrollback-copies- { deny all; }' ) . '</code></p>';
		$this->confirm->render_notice();
		$this->confirm_many->render_notice();
		$this->confirm_directory->render_notice();
		$this->render_status( $status );
		if ( ! $rows ) {
			echo '<p>' . esc_html__( 'No updates yet. The next time a plugin or theme updates, a copy of the version before it is kept here, and you can put it back in one click.', 'performant-plugin-rollback' ) . '</p>';
		} else {
			$this->render_table( $rows, $status );
		}
		$this->picker->render_section();
		echo '<p>' . esc_html__( 'Uninstalling this plugin removes all copies and the update log. Deactivating keeps them; restores are available while the plugin is active.', 'performant-plugin-rollback' ) . '</p>';
		$this->render_diagnostics();
		echo '</div>';
	}

	/**
	 * Load core's clipboard script on our screen only.
	 *
	 * @param string $hook_suffix Current admin page.
	 */
	public function enqueue( $hook_suffix ): void {
		if ( 'tools_page_' . self::SLUG !== $hook_suffix || $this->on_subpage() || ! current_user_can( 'update_plugins' ) ) {
			return;
		}
		wp_enqueue_script( 'clipboard' );
		// Restore selected stays disabled until a box is ticked; without JavaScript each row's Restore link still works.
		wp_add_inline_script(
			'clipboard',
			"document.addEventListener('DOMContentLoaded',function(){var f=document.getElementById('perfrollback-log-form');if(!f){return;}var b=document.getElementById('perfrollback-restore-selected');var s=function(){b.disabled=!f.querySelector('input[name=\"items[]\"]:checked');};f.addEventListener('change',s);s();});"
		);
		wp_add_inline_script(
			'clipboard',
			"document.addEventListener('DOMContentLoaded',function(){var b=document.getElementById('perfrollback-copy');if(!b||typeof ClipboardJS==='undefined'){return;}new ClipboardJS(b).on('success',function(){document.getElementById('perfrollback-copied').textContent=" . wp_json_encode( __( 'Copied.', 'performant-plugin-rollback' ) ) . ';});});'
		);
	}

	/**
	 * The Copy diagnostics section, for users who can update plugins. Select-all works without JavaScript.
	 */
	private function render_diagnostics(): void {
		if ( ! current_user_can( 'update_plugins' ) ) {
			return;
		}
		$text = ( new Diagnostics() )->text();
		echo '<h2>' . esc_html__( 'Copy diagnostics', 'performant-plugin-rollback' ) . '</h2>';
		echo '<p>' . esc_html__( 'If you ask for help, paste this. It holds no passwords, user names, emails or file paths, and nothing is sent anywhere.', 'performant-plugin-rollback' ) . '</p>';
		echo '<p><label for="perfrollback-diagnostics" class="screen-reader-text">' . esc_html__( 'Diagnostics', 'performant-plugin-rollback' ) . '</label>';
		echo '<textarea id="perfrollback-diagnostics" class="large-text code" rows="12" readonly="readonly">' . esc_textarea( $text ) . '</textarea></p>';
		echo '<p><button type="button" class="button" id="perfrollback-copy" data-clipboard-target="#perfrollback-diagnostics">' . esc_html__( 'Copy diagnostics', 'performant-plugin-rollback' ) . '</button> ';
		echo '<span class="screen-reader-text" id="perfrollback-copied" role="status" aria-live="polite"></span></p>';
	}

	/**
	 * The top line.
	 *
	 * @param array{copies: bool, restores: bool, reason: string, code: string} $status Filesystem status.
	 */
	private function render_status( array $status ): void {
		if ( 'ok' === $status['code'] ) {
			echo '<p>' . esc_html__( 'Copies are being kept: each plugin and theme is copied just before it updates.', 'performant-plugin-rollback' ) . '</p>';
			return;
		}
		echo '<div class="notice notice-warning inline"><p>' . esc_html( $status['reason'] ) . '</p></div>';
	}

	/**
	 * The log table.
	 *
	 * @param list<array<string, mixed>>                                        $rows   Newest first.
	 * @param array{copies: bool, restores: bool, reason: string, code: string} $status Filesystem status.
	 */
	private function render_table( array $rows, array $status ): void {
		$verifier = new CopyVerifier();
		$seen     = array();
		$format   = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );

		echo '<form method="get" action="' . esc_url( admin_url( 'tools.php' ) ) . '" id="perfrollback-log-form">'
			. '<input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '" /><input type="hidden" name="action" value="confirm-many" />';
		echo '<table class="widefat striped"><thead><tr><th scope="col"><span class="screen-reader-text">' . esc_html__( 'Select', 'performant-plugin-rollback' ) . '</span></th>';
		foreach ( array( __( 'Item', 'performant-plugin-rollback' ), __( 'Type', 'performant-plugin-rollback' ), __( 'Version', 'performant-plugin-rollback' ), __( 'When', 'performant-plugin-rollback' ), __( 'How', 'performant-plugin-rollback' ), __( 'Copy', 'performant-plugin-rollback' ), __( 'Action', 'performant-plugin-rollback' ) ) as $label ) {
			echo '<th scope="col">' . esc_html( $label ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		// Rows arrive newest first by time; the newest update of an item is the one with the highest id.
		$newest = array();
		foreach ( $rows as $row ) {
			if ( 'update' === ( $row['event'] ?? '' ) ) {
				$key            = $row['type'] . "\0" . $row['slug'];
				$newest[ $key ] = max( $newest[ $key ] ?? 0, (int) $row['id'] );
			}
		}
		$ticks = 0;
		foreach ( $rows as $row ) {
			$key    = $row['type'] . "\0" . $row['slug'];
			$latest = 'update' === ( $row['event'] ?? '' ) && (int) $row['id'] === $newest[ $key ] && empty( $seen[ $key ] );
			if ( $latest ) {
				$seen[ $key ] = true;
			}
			$action = $latest ? $this->action_cell( $row, $status, $verifier ) : '';
			if ( 'outside' === ( $row['event'] ?? '' ) ) {
				$action = esc_html__( "Changed without WordPress's updater (FTP, a file manager, a deploy or the item's own updater), so no copy could be kept. The time is when Plugin Rollback noticed the change.", 'performant-plugin-rollback' );
			}
			$tick   = false !== strpos( $action, 'action=confirm' ) ? $this->tick_box( $row ) : '';
			$ticks += '' === $tick ? 0 : 1;
			echo '<tr><td>' . $tick . '</td><td>' . esc_html( (string) ( $row['name'] ?? $row['slug'] ) ) . '</td>' // phpcs:ignore WordPress.Security.EscapeOutput -- $tick is built and escaped by tick_box().
				. '<td>' . esc_html( 'theme' === $row['type'] ? __( 'Theme', 'performant-plugin-rollback' ) : __( 'Plugin', 'performant-plugin-rollback' ) ) . '</td>'
				. '<td>' . esc_html( $row['from'] . ' → ' . $row['to'] ) . '</td>'
				. '<td>' . esc_html( (string) wp_date( $format, (int) $row['time'] ) ) . '</td>'
				. '<td>' . esc_html( $this->how( $row ) ) . '</td>'
				. '<td>' . esc_html( $this->copy_text( $row ) ) . '</td>'
				. '<td>' . $action . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput -- $tick and $action are built and escaped by tick_box() and action_cell().
		}
		echo '</tbody></table>';
		if ( $ticks > 0 ) {
			echo '<p><button type="submit" class="button" id="perfrollback-restore-selected" disabled="disabled">' . esc_html__( 'Restore selected', 'performant-plugin-rollback' ) . '</button></p>';
		}
		echo '</form>';
	}

	/**
	 * The tick box of a row that has a Restore link, as escaped HTML.
	 *
	 * @param array<string, mixed> $row Log row.
	 */
	private function tick_box( array $row ): string {
		/* translators: %s: item name. */
		$label = sprintf( __( 'Select %s', 'performant-plugin-rollback' ), (string) ( $row['name'] ?? $row['slug'] ) );
		return '<input type="checkbox" name="items[]" value="' . esc_attr( $row['type'] . '|' . $row['slug'] ) . '" aria-label="' . esc_attr( $label ) . '" />';
	}

	/**
	 * Automatic, Manual or Restore.
	 *
	 * @param array<string, mixed> $row Log row.
	 */
	private function how( array $row ): string {
		if ( 'restore' === ( $row['event'] ?? '' ) ) {
			return 'directory' === ( $row['source'] ?? '' ) ? __( 'Restored from WordPress.org', 'performant-plugin-rollback' ) : __( 'Restore', 'performant-plugin-rollback' );
		}
		if ( 'outside' === ( $row['event'] ?? '' ) ) {
			return __( 'Changed outside an update', 'performant-plugin-rollback' );
		}
		return ! empty( $row['auto'] ) ? __( 'Automatic', 'performant-plugin-rollback' ) : __( 'Manual', 'performant-plugin-rollback' );
	}

	/**
	 * The Copy column.
	 *
	 * @param array<string, mixed> $row Log row.
	 */
	private function copy_text( array $row ): string {
		if ( 'restore' === ( $row['event'] ?? '' ) ) {
			return '—';
		}
		if ( 'kept' === ( $row['copy'] ?? '' ) ) {
			return __( 'Kept', 'performant-plugin-rollback' );
		}
		/* translators: %s: why no copy was kept. */
		return sprintf( __( 'No copy kept: %s', 'performant-plugin-rollback' ), (string) ( $row['reason'] ?? '' ) );
	}

	/**
	 * The action cell of an item's newest update row, as escaped HTML.
	 *
	 * @param array<string, mixed>                                              $row      Log row.
	 * @param array{copies: bool, restores: bool, reason: string, code: string} $status   Filesystem status.
	 * @param CopyVerifier                                                      $verifier Verifier.
	 */
	private function action_cell( array $row, array $status, CopyVerifier $verifier ): string {
		$type = (string) $row['type'];
		if ( ! current_user_can( 'theme' === $type ? 'update_themes' : 'update_plugins' ) ) {
			return '';
		}
		$nothing = esc_html__( 'Nothing to restore', 'performant-plugin-rollback' );
		if ( $row['from'] === $row['to'] ) {
			return $nothing;
		}
		if ( ! $status['restores'] ) {
			return '';
		}
		$verdict = $verifier->verify( $type, (string) $row['slug'] );
		if ( $verdict['ok'] ) {
			$url = add_query_arg(
				array(
					'page'   => self::SLUG,
					'action' => 'confirm',
					'type'   => rawurlencode( $type ),
					'slug'   => rawurlencode( (string) $row['slug'] ),
				),
				admin_url( 'tools.php' )
			);
			return '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Restore', 'performant-plugin-rollback' ) . '</a>';
		}
		if ( 'same-version' === $verdict['code'] ) {
			return $nothing;
		}
		return 'no-copy' === $verdict['code'] ? '' : esc_html( $verdict['reason'] );
	}
}
