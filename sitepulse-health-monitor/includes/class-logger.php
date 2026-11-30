<?php
/**
 * Log storage for 404 hits, PHP errors, browser metrics and scan events.
 *
 * @package SitePulse
 */

namespace SitePulse;

defined( 'ABSPATH' ) || exit;

/**
 * Thin repository over the logs table.
 */
final class Logger {

	public const TYPE_404    = 'not_found';
	public const TYPE_PHP    = 'php_error';
	public const TYPE_VITALS = 'vitals';
	public const TYPE_EVENT  = 'event';

	/**
	 * Record an aggregated log entry: identical entries increment a hit counter.
	 *
	 * @param string              $type   Log type.
	 * @param string              $key    String identifying "the same" entry.
	 * @param array<string,mixed> $fields level, message, url, referrer, source, context.
	 * @param int                 $hits   Hits to add.
	 * @return bool
	 */
	public static function hit( string $type, string $key, array $fields, int $hits = 1 ): bool {
		global $wpdb;
		$table   = Database::table( 'logs' );
		$now     = Database::now();
		$context = isset( $fields['context'] ) ? wp_json_encode( $fields['context'] ) : null;
		$hash    = md5( $type . '|' . $key );
		$hits    = max( 1, $hits );

		$set    = 'hits = hits + %d, last_seen = %s';
		$params = array( $hits, $now );
		if ( ! empty( $fields['referrer'] ) ) {
			$set     .= ', referrer = %s';
			$params[] = $fields['referrer'];
		}
		if ( null !== $context ) {
			$set     .= ', context = %s';
			$params[] = $context;
		}
		$params[] = $type;
		$params[] = $hash;

		// Portable upsert: update first, insert when missing, update again if a concurrent insert won.
		for ( $attempt = 0; $attempt < 2; $attempt++ ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom table; SET clause is built from fixed fragments.
			$updated = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET {$set} WHERE log_type = %s AND log_hash = %s", $params ) );
			if ( $updated ) {
				return true;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom table.
			$inserted = $wpdb->query(
				$wpdb->prepare(
					"INSERT IGNORE INTO {$table} (log_type, log_hash, level, message, url, referrer, source, context, hits, first_seen, last_seen) VALUES (%s, %s, %s, %s, %s, %s, %s, %s, %d, %s, %s)",
					$type,
					$hash,
					$fields['level'] ?? null,
					$fields['message'] ?? null,
					$fields['url'] ?? null,
					$fields['referrer'] ?? null,
					$fields['source'] ?? null,
					$context,
					$hits,
					$now,
					$now
				)
			);
			if ( $inserted ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Record a scan/plugin event (unaggregated).
	 *
	 * @param string              $message Message.
	 * @param string              $level   info|warning|error.
	 * @param array<string,mixed> $context Extra data.
	 */
	public static function event( string $message, string $level = 'info', array $context = array() ): void {
		self::hit(
			self::TYPE_EVENT,
			uniqid( '', true ),
			array(
				'level'   => $level,
				'message' => Security::redact( $message, 500 ),
				'context' => $context,
			)
		);
	}

	/**
	 * Query log rows.
	 *
	 * @param string              $type Log type.
	 * @param array<string,mixed> $args per_page, page, orderby (last_seen|hits|first_seen), order, search, since (UTC datetime).
	 * @return array{rows:array<int,object>,total:int}
	 */
	public static function query( string $type, array $args = array() ): array {
		global $wpdb;
		$table    = Database::table( 'logs' );
		$per_page = max( 1, min( 500, (int) ( $args['per_page'] ?? 50 ) ) );
		$page     = max( 1, (int) ( $args['page'] ?? 1 ) );
		$orderby  = in_array( $args['orderby'] ?? '', array( 'last_seen', 'hits', 'first_seen' ), true ) ? $args['orderby'] : 'last_seen';
		$order    = 'ASC' === strtoupper( (string) ( $args['order'] ?? '' ) ) ? 'ASC' : 'DESC';

		$where  = array( 'log_type = %s' );
		$params = array( $type );
		if ( ! empty( $args['search'] ) ) {
			$like     = '%' . $wpdb->esc_like( (string) $args['search'] ) . '%';
			$where[]  = '(message LIKE %s OR url LIKE %s)';
			$params[] = $like;
			$params[] = $like;
		}
		if ( ! empty( $args['since'] ) ) {
			$where[]  = 'last_seen >= %s';
			$params[] = (string) $args['since'];
		}
		if ( isset( $args['min_hits'] ) ) {
			$where[]  = 'hits >= %d';
			$params[] = (int) $args['min_hits'];
		}
		$where_sql = implode( ' AND ', $where );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Identifiers are whitelisted above; values are prepared.
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE {$where_sql}", $params ) );
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE {$where_sql} ORDER BY {$orderby} {$order}, id DESC LIMIT %d OFFSET %d",
				array_merge( $params, array( $per_page, ( $page - 1 ) * $per_page ) )
			)
		);
		// phpcs:enable

		return array(
			'rows'  => is_array( $rows ) ? $rows : array(),
			'total' => $total,
		);
	}

	/**
	 * Number of rows of a type.
	 *
	 * @param string $type Log type.
	 * @return int
	 */
	public static function count( string $type ): int {
		global $wpdb;
		$table = Database::table( 'logs' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE log_type = %s", $type ) );
	}

	/**
	 * Delete all rows of a type.
	 *
	 * @param string $type Log type.
	 * @return int Rows deleted.
	 */
	public static function clear( string $type ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->delete( Database::table( 'logs' ), array( 'log_type' => $type ), array( '%s' ) );
	}

	/**
	 * Delete a single row.
	 *
	 * @param int $id Row id.
	 */
	public static function delete( int $id ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( Database::table( 'logs' ), array( 'id' => $id ), array( '%d' ) );
	}

	/**
	 * Delete the aggregated row for a key.
	 *
	 * @param string $type Log type.
	 * @param string $key  Key passed to hit().
	 */
	public static function delete_by_key( string $type, string $key ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete(
			Database::table( 'logs' ),
			array(
				'log_type' => $type,
				'log_hash' => md5( $type . '|' . $key ),
			),
			array( '%s', '%s' )
		);
	}

	/**
	 * Delete rows older than the retention period.
	 *
	 * @param string $type Log type.
	 * @param int    $days Days to keep.
	 * @return int Rows deleted.
	 */
	public static function prune( string $type, int $days ): int {
		global $wpdb;
		$table = Database::table( 'logs' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE log_type = %s AND last_seen < %s", $type, Database::now( -DAY_IN_SECONDS * max( 1, $days ) ) ) );
	}

	/**
	 * Keep at most $max rows of a type, deleting the least recently seen.
	 *
	 * @param string $type Log type.
	 * @param int    $max  Maximum rows.
	 * @return int Rows deleted.
	 */
	public static function cap( string $type, int $max ): int {
		global $wpdb;
		$table = Database::table( 'logs' );
		$count = self::count( $type );
		if ( $count <= $max ) {
			return 0;
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$cutoff = $wpdb->get_var( $wpdb->prepare( "SELECT last_seen FROM {$table} WHERE log_type = %s ORDER BY last_seen DESC LIMIT 1 OFFSET %d", $type, $max - 1 ) );
		$done   = $cutoff ? (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE log_type = %s AND last_seen < %s", $type, $cutoff ) ) : 0;
		// phpcs:enable
		return $done;
	}
}
