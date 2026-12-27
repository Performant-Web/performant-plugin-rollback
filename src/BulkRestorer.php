<?php
/**
 * Restores several items, each on its own (SPEC §9 v0.2 BulkRestorer, flow 8).
 *
 * @package Performant\PluginRollback
 */

namespace Performant\PluginRollback;

use Throwable;

/**
 * Validates the whole list first, then runs each item through Restorer in the order sent.
 * One item's failure never stops or undoes another. The capability check belongs to its callers.
 */
final class BulkRestorer {

	private const MAX_ITEMS = 20;

	/**
	 * Restores one item.
	 *
	 * @var Restorer
	 */
	private Restorer $restorer;

	/**
	 * Defaults to the plugin's own Restorer; tests pass one.
	 *
	 * @param Restorer|null $restorer Restorer.
	 */
	public function __construct( ?Restorer $restorer = null ) {
		$this->restorer = $restorer ?? new Restorer();
	}

	/**
	 * Whether the list may run.
	 *
	 * @param mixed $items List of array{type: string, slug: string}.
	 * @return array{code: string, reason: string}|null Null when it may run.
	 */
	public function check( $items ): ?array {
		if ( ! $this->well_formed( $items ) ) {
			return array(
				'code'   => 'bad-items',
				'reason' => __( 'Choose between 1 and 20 different items to restore.', 'performant-plugin-rollback' ),
			);
		}
		foreach ( $items as $item ) {
			if ( ! self::installed( $item['type'], $item['slug'] ) ) {
				return array(
					'code'   => 'not-installed',
					'reason' => sprintf(
						/* translators: %s: plugin basename or theme folder name. */
						__( '%s is not installed. Nothing was restored.', 'performant-plugin-rollback' ),
						$item['slug']
					),
				);
			}
		}
		return null;
	}

	/**
	 * Restore every item, one result each, in the order sent.
	 *
	 * @param mixed $items List of array{type: string, slug: string}.
	 * @return array{ok: bool, code: string, reason: string, results: list<array<string,mixed>>}
	 */
	public function restore( $items ): array {
		$refused = $this->check( $items );
		if ( null !== $refused ) {
			return array(
				'ok'      => false,
				'code'    => $refused['code'],
				'reason'  => $refused['reason'],
				'results' => array(),
			);
		}
		$results = array();
		foreach ( $items as $item ) {
			$results[] = $this->restore_one( $item['type'], $item['slug'] );
		}
		return array(
			'ok'      => true,
			'code'    => 'ok',
			'reason'  => '',
			'results' => $results,
		);
	}

	/**
	 * One item's result; nothing thrown here stops the next item.
	 *
	 * @param string $type Item type.
	 * @param string $slug Item slug.
	 * @return array<string,mixed>
	 */
	private function restore_one( string $type, string $slug ): array {
		try {
			$result = $this->restorer->restore( $type, $slug );
		} catch ( Throwable $e ) {
			unset( $e );
			return array(
				'type'     => $type,
				'slug'     => $slug,
				'restored' => false,
				'code'     => 'restore-failed',
				'reason'   => __( 'The restore did not happen: an unexpected error stopped it. Your current version is unchanged.', 'performant-plugin-rollback' ),
			);
		}
		if ( $result['ok'] ) {
			return array(
				'type'     => $type,
				'slug'     => $slug,
				'restored' => true,
				'from'     => $result['from'],
				'to'       => $result['to'],
			);
		}
		$out = array(
			'type'     => $type,
			'slug'     => $slug,
			'restored' => false,
			'code'     => $result['code'],
			'reason'   => $result['reason'],
		);
		if ( 'restore-failed' === $result['code'] || 0 === strpos( $result['code'], 'step-' ) ) {
			$out['code'] = 'restore-failed';
			$out['step'] = $result['code'];
		}
		return $out;
	}

	/**
	 * Whether the input is 1 to 20 distinct `{type, slug}` entries.
	 *
	 * @param mixed $items Input.
	 */
	private function well_formed( $items ): bool {
		if ( ! is_array( $items ) || array_keys( $items ) !== range( 0, count( $items ) - 1 ) || count( $items ) < 1 || count( $items ) > self::MAX_ITEMS ) {
			return false;
		}
		$seen = array();
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) || ! isset( $item['type'], $item['slug'] ) || ! in_array( $item['type'], array( 'plugin', 'theme' ), true ) || ! is_string( $item['slug'] ) || '' === $item['slug'] ) {
				return false;
			}
			$key = $item['type'] . "\n" . $item['slug'];
			if ( isset( $seen[ $key ] ) ) {
				return false;
			}
			$seen[ $key ] = true;
		}
		return true;
	}

	/**
	 * Whether the slug is an installed plugin basename or theme stylesheet; `..` never is.
	 *
	 * @param string $type Item type.
	 * @param string $slug Item slug.
	 */
	private static function installed( string $type, string $slug ): bool {
		if ( false !== strpos( $slug, '..' ) ) {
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
