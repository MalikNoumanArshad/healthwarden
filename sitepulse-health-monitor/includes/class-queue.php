<?php
/**
 * Resumable task queue.
 *
 * @package SitePulse
 */

namespace SitePulse;

defined( 'ABSPATH' ) || exit;

/**
 * Stores scan tasks in a table so work survives timeouts and restarts.
 */
final class Queue {

	/**
	 * Maximum attempts before a task is marked failed.
	 */
	public const MAX_ATTEMPTS = 3;

	/**
	 * Lease length for a claimed task, in seconds.
	 */
	public const LEASE = 120;

	/**
	 * Add a task. Duplicate (scan, scanner, task, key) combinations are ignored.
	 *
	 * @param int                 $scan_id  Scan id.
	 * @param string              $scanner  Scanner id.
	 * @param string              $task     Task name.
	 * @param array<string,mixed> $payload  Task data.
	 * @param string              $key      De-duplication key (defaults to payload hash).
	 * @param int                 $priority Lower runs first.
	 * @param int                 $delay    Seconds before the task becomes available.
	 * @return bool True when a new task was inserted.
	 */
	public static function push( int $scan_id, string $scanner, string $task, array $payload = array(), string $key = '', int $priority = 50, int $delay = 0 ): bool {
		global $wpdb;
		$table = Database::table( 'queue' );
		$json  = (string) wp_json_encode( $payload );
		$key   = '' === $key ? md5( $json ) : md5( $key );
		$now   = Database::now();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom table.
		$inserted = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$table} (scan_id, scanner, task, item_key, payload, priority, status, attempts, available_at, created_at) VALUES (%d, %s, %s, %s, %s, %d, 'pending', 0, %s, %s)",
				$scan_id,
				$scanner,
				$task,
				$key,
				$json,
				max( 0, min( 255, $priority ) ),
				Database::now( max( 0, $delay ) ),
				$now
			)
		);
		return (bool) $inserted;
	}

	/**
	 * Claim the next available task for a scan.
	 *
	 * @param int $scan_id Scan id.
	 * @return object|null Task row with decoded ->data, or null.
	 */
	public static function claim( int $scan_id ): ?object {
		global $wpdb;
		$table = Database::table( 'queue' );
		$now   = Database::now();

		for ( $try = 0; $try < 5; $try++ ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$task = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE scan_id = %d AND status = 'pending' AND available_at <= %s ORDER BY priority ASC, id ASC LIMIT 1", $scan_id, $now ) );
			if ( ! $task ) {
				return null;
			}
			// Conditional update: only one worker can move it from pending to processing.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$claimed = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'processing', attempts = attempts + 1, locked_until = %s WHERE id = %d AND status = 'pending'", Database::now( self::LEASE ), $task->id ) );
			if ( $claimed ) {
				$task->attempts = (int) $task->attempts + 1;
				$decoded        = json_decode( (string) $task->payload, true );
				$task->data     = is_array( $decoded ) ? $decoded : array();
				return $task;
			}
		}
		return null;
	}

	/**
	 * Mark a task done.
	 *
	 * @param int $task_id Task id.
	 */
	public static function complete( int $task_id ): void {
		self::set_status( $task_id, 'done' );
	}

	/**
	 * Handle a failed attempt: retry later or mark failed.
	 *
	 * @param object $task  Task row.
	 * @param int    $delay Seconds before retry.
	 * @return bool True if the task will be retried.
	 */
	public static function fail( object $task, int $delay = 30 ): bool {
		global $wpdb;
		$table = Database::table( 'queue' );
		if ( (int) $task->attempts >= self::MAX_ATTEMPTS ) {
			self::set_status( (int) $task->id, 'failed' );
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'pending', locked_until = NULL, available_at = %s WHERE id = %d", Database::now( $delay ), $task->id ) );
		return true;
	}

	/**
	 * Re-queue a task without counting the attempt (e.g. deferred retry of a URL).
	 *
	 * @param object              $task    Task row.
	 * @param int                 $delay   Seconds before it becomes available.
	 * @param array<string,mixed> $payload Replacement payload.
	 */
	public static function defer( object $task, int $delay, array $payload ): void {
		global $wpdb;
		$table = Database::table( 'queue' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'pending', locked_until = NULL, attempts = attempts - 1, available_at = %s, payload = %s WHERE id = %d", Database::now( $delay ), wp_json_encode( $payload ), $task->id ) );
	}

	/**
	 * Return tasks whose lease expired (worker died) to the pending state.
	 *
	 * @param int $scan_id Scan id.
	 * @return int Tasks reset.
	 */
	public static function release_stale( int $scan_id ): int {
		global $wpdb;
		$table = Database::table( 'queue' );
		$now   = Database::now();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$failed = (int) $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'failed' WHERE scan_id = %d AND status = 'processing' AND locked_until < %s AND attempts >= %d", $scan_id, $now, self::MAX_ATTEMPTS ) );
		$reset  = (int) $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'pending', locked_until = NULL WHERE scan_id = %d AND status = 'processing' AND locked_until < %s", $scan_id, $now ) );
		// phpcs:enable
		return $failed + $reset;
	}

	/**
	 * Task counts by status for a scan.
	 *
	 * @param int $scan_id Scan id.
	 * @return array{pending:int,processing:int,done:int,failed:int,total:int}
	 */
	public static function counts( int $scan_id ): array {
		global $wpdb;
		$table = Database::table( 'queue' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows   = $wpdb->get_results( $wpdb->prepare( "SELECT status, COUNT(*) AS c FROM {$table} WHERE scan_id = %d GROUP BY status", $scan_id ) );
		$counts = array(
			'pending'    => 0,
			'processing' => 0,
			'done'       => 0,
			'failed'     => 0,
		);
		foreach ( (array) $rows as $row ) {
			if ( isset( $counts[ $row->status ] ) ) {
				$counts[ $row->status ] = (int) $row->c;
			}
		}
		$counts['total'] = array_sum( $counts );
		return $counts;
	}

	/**
	 * Earliest time a pending task becomes available (UTC timestamp), or null.
	 *
	 * @param int $scan_id Scan id.
	 * @return int|null
	 */
	public static function next_available( int $scan_id ): ?int {
		global $wpdb;
		$table = Database::table( 'queue' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$value = $wpdb->get_var( $wpdb->prepare( "SELECT MIN(available_at) FROM {$table} WHERE scan_id = %d AND status = 'pending'", $scan_id ) );
		return $value ? (int) strtotime( $value . ' UTC' ) : null;
	}

	/**
	 * Failed tasks for a scan (for reporting and for keeping issues untouched).
	 *
	 * @param int    $scan_id Scan id.
	 * @param string $scanner Scanner id.
	 * @return array<int,object>
	 */
	public static function failed_tasks( int $scan_id, string $scanner ): array {
		global $wpdb;
		$table = Database::table( 'queue' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE scan_id = %d AND scanner = %s AND status = 'failed'", $scan_id, $scanner ) );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Delete all tasks for a scan.
	 *
	 * @param int $scan_id Scan id.
	 */
	public static function purge( int $scan_id ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( Database::table( 'queue' ), array( 'scan_id' => $scan_id ), array( '%d' ) );
	}

	/**
	 * Set a task status.
	 *
	 * @param int    $task_id Task id.
	 * @param string $status  New status.
	 */
	private static function set_status( int $task_id, string $status ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			Database::table( 'queue' ),
			array(
				'status'       => $status,
				'locked_until' => null,
			),
			array( 'id' => $task_id ),
			array( '%s', '%s' ),
			array( '%d' )
		);
	}
}
