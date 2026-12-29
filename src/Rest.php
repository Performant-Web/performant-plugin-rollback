<?php
/**
 * The REST routes: GET /log and POST /restore and POST /restore-many (SPEC §9 Rest, §6.2, §13, flows 3, 4 and 7).
 *
 * @package Performant\PluginRollback
 */

namespace Performant\PluginRollback;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Core's cookie authentication and the `wp_rest` nonce apply to both routes; neither skips them.
 * The slug is checked against the installed plugins and themes before any path is built.
 */
final class Rest {

	const NAMESPACE = 'performant-plugin-rollback/v1';

	/**
	 * Capability to read the log: editors and administrators, as on the screen (SPEC §9 roles).
	 */
	const LOG_CAPABILITY = 'edit_others_posts';

	/**
	 * Register both routes. Hooked on rest_api_init.
	 */
	public function register(): void {
		register_rest_route(
			self::NAMESPACE,
			'/log',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'log' ),
				'permission_callback' => static fn() => current_user_can( self::LOG_CAPABILITY ),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/restore',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'restore' ),
				'permission_callback' => array( $this, 'can_restore' ),
				'args'                => array(
					'type'    => array(
						'type'     => 'string',
						'enum'     => array( 'plugin', 'theme' ),
						'required' => true,
					),
					'slug'    => array(
						'type'     => 'string',
						'required' => true,
					),
					// Not core-required, so a missing confirm gets the same answer and warning as `false`.
					'confirm' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/restore-many',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'restore_many' ),
				'permission_callback' => array( $this, 'can_restore_many' ),
				'args'                => array(
					// No count, uniqueness or item schema: BulkRestorer::check() answers those as perfrollback_bad_items.
					'items'   => array(
						'type'     => 'array',
						'required' => true,
					),
					'confirm' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);
	}

	/**
	 * The status and the newest rows, highest id first.
	 */
	public function log(): WP_REST_Response {
		( new Pruner() )->discard_stale();
		$status = ( new FilesystemCheck() )->status();
		$rows   = ( new UpdateLog() )->newest( UpdateLog::CAP );
		usort( $rows, static fn( array $a, array $b ): int => (int) $b['id'] <=> (int) $a['id'] );

		$verifier = new CopyVerifier();
		$seen     = array();
		$out      = array();
		foreach ( $rows as $row ) {
			$restore = null;
			$key     = $row['type'] . "\0" . $row['slug'];
			// Highest id first, so the first update row of an item is its newest.
			if ( 'update' === ( $row['event'] ?? '' ) && empty( $seen[ $key ] ) ) {
				$seen[ $key ] = true;
				$restore      = $this->restore_state( (string) $row['type'], (string) $row['slug'], $status, $verifier );
			}
			$out[] = $this->row( $row, $restore );
		}
		return new WP_REST_Response(
			array(
				'status' => array(
					'copies'   => (bool) $status['copies'],
					'restores' => (bool) $status['restores'],
					'code'     => (string) $status['code'],
					'reason'   => (string) $status['reason'],
				),
				'rows'   => $out,
			),
			200
		);
	}

	/**
	 * Permission for POST /restore: the capability for the item's type.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function can_restore( WP_REST_Request $request ) {
		if ( self::user_can_update( (string) $request->get_param( 'type' ) ) ) {
			return true;
		}
		return new WP_Error(
			'rest_forbidden',
			__( 'Sorry, you are not allowed to restore this item.', 'performant-plugin-rollback' ),
			array( 'status' => rest_authorization_required_code() )
		);
	}

	/**
	 * Permission for POST /restore-many: the capability for every item's type (SPEC §9 v0.2).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function can_restore_many( WP_REST_Request $request ) {
		$items = $request->get_param( 'items' );
		$types = array();
		foreach ( is_array( $items ) ? $items : array() as $item ) {
			if ( is_array( $item ) && isset( $item['type'] ) && in_array( $item['type'], array( 'plugin', 'theme' ), true ) ) {
				$types[ $item['type'] ] = true;
			}
		}
		// Nothing typed to check (the list is refused later): any update capability will do.
		$allowed = $types ? true : ( self::user_can_update( 'plugin' ) || self::user_can_update( 'theme' ) );
		foreach ( array_keys( $types ) as $type ) {
			$allowed = $allowed && self::user_can_update( $type );
		}
		if ( $allowed ) {
			return true;
		}
		return new WP_Error(
			'rest_forbidden',
			__( 'Sorry, you are not allowed to restore these items.', 'performant-plugin-rollback' ),
			array( 'status' => rest_authorization_required_code() )
		);
	}

	/**
	 * Restore several items after one explicit confirm, a result per item (SPEC §9 v0.2, flow 8).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function restore_many( WP_REST_Request $request ) {
		if ( true !== $request->get_param( 'confirm' ) ) {
			return new WP_Error(
				'perfrollback_confirm_required',
				__( 'Confirm the restore: database changes made by the newer version are not undone.', 'performant-plugin-rollback' ),
				array( 'status' => 400 )
			);
		}
		$result = ( new BulkRestorer() )->restore( $request->get_param( 'items' ) );
		if ( ! $result['ok'] ) {
			$bad = 'bad-items' === $result['code'];
			return new WP_Error( $bad ? 'perfrollback_bad_items' : 'perfrollback_not_installed', $result['reason'], array( 'status' => $bad ? 400 : 404 ) );
		}
		$results = array();
		foreach ( $result['results'] as $one ) {
			if ( isset( $one['code'] ) ) {
				// A failed step is `perfrollback_restore_failed` as in v0.1's 500; refusals keep their code.
				$one['code'] = 'perfrollback_' . ( 'restore-failed' === $one['code'] ? 'restore_failed' : $one['code'] );
			}
			$results[] = $one;
		}
		return new WP_REST_Response( array( 'results' => $results ), 200 );
	}

	/**
	 * Restore one item, after the explicit confirm (SPEC §6.2).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function restore( WP_REST_Request $request ) {
		$type = (string) $request->get_param( 'type' );
		$slug = (string) $request->get_param( 'slug' );
		if ( true !== $request->get_param( 'confirm' ) ) {
			return new WP_Error(
				'perfrollback_confirm_required',
				__( 'Confirm the restore: database changes made by the newer version are not undone.', 'performant-plugin-rollback' ),
				array( 'status' => 400 )
			);
		}
		if ( ! self::installed( $type, $slug ) ) {
			return new WP_Error( 'perfrollback_not_installed', __( 'This item is not installed.', 'performant-plugin-rollback' ), array( 'status' => 404 ) );
		}
		$result = ( new Restorer() )->restore( $type, $slug );
		if ( $result['ok'] ) {
			return new WP_REST_Response(
				array(
					'restored' => true,
					'type'     => $type,
					'slug'     => $slug,
					'from'     => $result['from'],
					'to'       => $result['to'],
				),
				200
			);
		}
		if ( 'restore-failed' === $result['code'] || 0 === strpos( $result['code'], 'step-' ) ) {
			return new WP_Error(
				'perfrollback_restore_failed',
				$result['reason'],
				array(
					'status' => 500,
					'step'   => $result['code'],
				)
			);
		}
		return new WP_Error( 'perfrollback_' . $result['code'], $result['reason'], array( 'status' => 409 ) );
	}

	/**
	 * Whether the current user may restore this type. With DISALLOW_FILE_MODS core maps the capability
	 * to nobody; a user whose role holds it is let through so Restorer can answer why restores are off.
	 *
	 * @param string $type `plugin` or `theme`.
	 */
	public static function user_can_update( string $type ): bool {
		$cap = 'theme' === $type ? 'update_themes' : 'update_plugins';
		if ( current_user_can( $cap ) ) {
			return true;
		}
		return ! wp_is_file_mod_allowed( 'perfrollback_restore' ) && is_user_logged_in() && ! empty( wp_get_current_user()->allcaps[ $cap ] );
	}

	/**
	 * The `restore` field of an item's newest update row, or null for a user without the capability.
	 *
	 * @param string                                                            $type     Item type.
	 * @param string                                                            $slug     Item slug.
	 * @param array{copies: bool, restores: bool, reason: string, code: string} $status   Filesystem status.
	 * @param CopyVerifier                                                      $verifier Verifier.
	 * @return array{code: string, reason: string}|null
	 */
	private function restore_state( string $type, string $slug, array $status, CopyVerifier $verifier ): ?array {
		if ( ! self::user_can_update( $type ) ) {
			return null;
		}
		if ( ! $status['restores'] ) {
			return array(
				'code'   => (string) $status['code'],
				'reason' => (string) $status['reason'],
			);
		}
		$verdict = $verifier->verify( $type, $slug );
		return array(
			'code'   => $verdict['code'],
			'reason' => $verdict['reason'],
		);
	}

	/**
	 * One row as the route returns it.
	 *
	 * @param array<string, mixed>                     $row     Stored row.
	 * @param array{code: string, reason: string}|null $restore Restore state.
	 * @return array<string, mixed>
	 */
	private function row( array $row, ?array $restore ): array {
		return array(
			'id'      => (int) $row['id'],
			'time'    => (int) ( $row['time'] ?? 0 ),
			'event'   => (string) ( $row['event'] ?? '' ),
			'type'    => (string) ( $row['type'] ?? '' ),
			'slug'    => (string) ( $row['slug'] ?? '' ),
			'name'    => (string) ( $row['name'] ?? '' ),
			'from'    => (string) ( $row['from'] ?? '' ),
			'to'      => (string) ( $row['to'] ?? '' ),
			'auto'    => (bool) ( $row['auto'] ?? false ),
			'copy'    => (string) ( $row['copy'] ?? '' ),
			'code'    => (string) ( $row['code'] ?? '' ),
			'reason'  => (string) ( $row['reason'] ?? '' ),
			'restore' => $restore,
			'source'  => $this->source( $row ),
		);
	}

	/**
	 * Where a log row came from: `outside`, `directory` (F10), or null.
	 *
	 * @param array<string,mixed> $row Log row.
	 */
	private function source( array $row ): ?string {
		if ( 'outside' === ( $row['event'] ?? '' ) ) {
			return 'outside';
		}
		return 'directory' === ( $row['source'] ?? '' ) ? 'directory' : null;
	}

	/**
	 * Whether the slug is an installed plugin basename or theme stylesheet; `..` never is.
	 *
	 * @param string $type Item type.
	 * @param string $slug Item slug.
	 */
	private static function installed( string $type, string $slug ): bool {
		if ( '' === $slug || false !== strpos( $slug, '..' ) ) {
			return false;
		}
		if ( 'theme' === $type ) {
			return wp_get_theme( $slug )->exists();
		}
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		return array_key_exists( $slug, get_plugins() );
	}
}
