<?php
/**
 * The capped list of updates and restores, kept in one option (SPEC §9 UpdateLog, F3, §6.5, §13).
 *
 * @package Performant\PluginRollback
 */

namespace Performant\PluginRollback;

/**
 * Rows are plain arrays. No user and no IP address are recorded (SPEC §13).
 */
final class UpdateLog {

	/**
	 * Option holding the rows. Not autoloaded: the log is read only on our own screen and REST routes.
	 */
	const OPTION = 'perfrollback_log';

	/**
	 * Rows kept; older rows are dropped on write (SPEC §6.5).
	 */
	const CAP = 200;

	/**
	 * Add one row.
	 *
	 * @param array<string, mixed> $row The row, without an id.
	 * @return int The new row's id.
	 */
	public function add( array $row ): int {
		return $this->add_many( array( $row ) )[0];
	}

	/**
	 * Add several rows in one write, as a bulk update needs.
	 *
	 * @param list<array<string, mixed>> $rows The rows, without ids.
	 * @return list<int> The new ids, in the order given.
	 */
	public function add_many( array $rows ): array {
		$log  = $this->all();
		$next = $this->highest_id( $log ) + 1;
		$ids  = array();
		foreach ( $rows as $row ) {
			$row['id'] = $next;
			$log[]     = $row;
			$ids[]     = $next;
			++$next;
		}
		$this->save( $log );
		return $ids;
	}

	/**
	 * Change the given fields of one row. Other fields and the id stay as they are.
	 *
	 * @param int                  $id     Row id.
	 * @param array<string, mixed> $fields Fields to set.
	 */
	public function update( int $id, array $fields ): void {
		$log = $this->all();
		foreach ( $log as $index => $row ) {
			if ( $id === $row['id'] ) {
				$log[ $index ] = array_merge( $row, array_diff_key( $fields, array( 'id' => true ) ) );
				$this->save( $log );
				return;
			}
		}
	}

	/**
	 * The newest rows: by time, then by id.
	 *
	 * @param int $limit Most rows to return.
	 * @return list<array<string, mixed>>
	 */
	public function newest( int $limit = self::CAP ): array {
		$log = $this->all();
		usort(
			$log,
			static fn( array $a, array $b ): int => array( $b['time'], $b['id'] ) <=> array( $a['time'], $a['id'] )
		);
		return array_slice( $log, 0, $limit );
	}

	/**
	 * The newest row of one item, by id, or null when it has none.
	 *
	 * @param string $type `plugin` or `theme`.
	 * @param string $slug Plugin basename or theme stylesheet.
	 * @return array<string, mixed>|null
	 */
	public function latest_for( string $type, string $slug ): ?array {
		$latest = null;
		foreach ( $this->all() as $row ) {
			if ( $type === $row['type'] && $slug === $row['slug'] && ( null === $latest || $row['id'] > $latest['id'] ) ) {
				$latest = $row;
			}
		}
		return $latest;
	}

	/**
	 * Every stored row. A stored value that is not a list reads as empty; the next write replaces it.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function all(): array {
		$rows = get_option( self::OPTION, array() );
		if ( ! is_array( $rows ) ) {
			return array();
		}
		return array_values( array_filter( $rows, 'is_array' ) );
	}

	/**
	 * Highest id in the rows, 0 when there are none.
	 *
	 * @param list<array<string, mixed>> $log Rows.
	 */
	private function highest_id( array $log ): int {
		$ids = array_map( static fn( array $row ): int => (int) $row['id'], $log );
		return $ids ? max( $ids ) : 0;
	}

	/**
	 * Drop the oldest rows beyond the cap, then write. Writes with autoload off.
	 *
	 * @param list<array<string, mixed>> $log Rows, oldest first.
	 */
	private function save( array $log ): void {
		usort( $log, static fn( array $a, array $b ): int => $a['id'] <=> $b['id'] );
		$log = array_slice( $log, -self::CAP );
		if ( null === get_option( self::OPTION, null ) ) {
			add_option( self::OPTION, $log, '', false );
			return;
		}
		update_option( self::OPTION, $log, false );
	}
}
