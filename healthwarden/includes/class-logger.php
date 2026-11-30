<?php
/**
 * Log storage for 404 hits, PHP errors, browser metrics and scan events.
 *
 * @package HealthWarden
 */

namespace HealthWarden;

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
	 * Results of hit().
	 */
	public const NOT_STORED = 0;
	public const UPDATED    = 1;
	public const INSERTED   = 2;

	/**
	 * Record an aggregated log entry: identical entries increment a hit counter.
	 *
	 * @param string              $type   Log type.
	 * @param string              $key    String identifying "the same" entry.
	 * @param array<string,mixed> $fields level, message, url, referrer, source, context.
	 * @param int                 $hits   Hits to add.
	 * @param bool                $allow_insert False to only update an existing entry (used when a log is full).
	 * @return int self::INSERTED, self::UPDATED or self::NOT_STORED.
	 */
	public static function hit( string $type, string $key, array $fields, int $hits = 1, bool $allow_insert = true ): int {
		global $wpdb;
		$table   = Database::table( 'logs' );
		$now     = Database::now();
		$context = isset( $fields['context'] ) ? wp_json_encode( $fields['context'] ) : null;
		$hash    = md5( $type . '|' . $key );
		$hits    = max( 1, $hits );

		// Optional fields are passed as '' when absent; NULLIF/COALESCE keep the stored value, so the SQL is fixed.
		$referrer_update = empty( $fields['referrer'] ) ? '' : (string) $fields['referrer'];
		$context_update  = null === $context ? '' : (string) $context;

		// Portable upsert: update first, insert when missing, update again if a concurrent insert won.
		for ( $attempt = 0; $attempt < 2; $attempt++ ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
			$updated = $wpdb->query(
				$wpdb->prepare(
					"UPDATE %i SET hits = hits + %d, last_seen = %s, referrer = COALESCE(NULLIF(%s, ''), referrer), context = COALESCE(NULLIF(%s, ''), context) WHERE log_type = %s AND log_hash = %s",
					$table,
					$hits,
					$now,
					$referrer_update,
					$context_update,
					$type,
					$hash
				)
			);
			if ( $updated ) {
				return self::UPDATED;
			}
			if ( ! $allow_insert ) {
				return self::NOT_STORED;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
			$inserted = $wpdb->query(
				$wpdb->prepare(
					'INSERT IGNORE INTO %i (log_type, log_hash, level, message, url, referrer, source, context, hits, first_seen, last_seen) VALUES (%s, %s, %s, %s, %s, %s, %s, %s, %d, %s, %s)',
					$table,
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
				return self::INSERTED;
			}
		}
		return self::NOT_STORED;
	}

	/**
	 * Whether a log of this type may grow by another row, using a cached, incrementally
	 * maintained counter so the check costs no query on busy sites.
	 *
	 * @param string $type Log type.
	 * @param int    $max  Maximum rows.
	 * @return bool
	 */
	public static function has_room( string $type, int $max ): bool {
		$key   = 'healthwarden_count_' . $type;
		$count = get_transient( $key );
		if ( false === $count ) {
			$count = self::count( $type );
			set_transient( $key, $count, 10 * MINUTE_IN_SECONDS );
		}
		return (int) $count < $max;
	}

	/**
	 * Record that a row was inserted (keeps has_room() accurate between recounts).
	 *
	 * @param string $type Log type.
	 */
	public static function count_inserted( string $type ): void {
		$key   = 'healthwarden_count_' . $type;
		$count = get_transient( $key );
		if ( false !== $count ) {
			set_transient( $key, (int) $count + 1, 10 * MINUTE_IN_SECONDS );
		}
	}

	/**
	 * Forget the cached row count of a type.
	 *
	 * @param string $type Log type.
	 */
	public static function forget_count( string $type ): void {
		delete_transient( 'healthwarden_count_' . $type );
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

		// Optional filters: an empty value / -1 disables the condition, so the SQL is fixed.
		$search   = (string) ( $args['search'] ?? '' );
		$like     = '' === $search ? '' : '%' . $wpdb->esc_like( $search ) . '%';
		// Datetime columns are never compared with '' (MySQL strict mode rejects it): use the earliest valid value.
		$since    = '' === (string) ( $args['since'] ?? '' ) ? '1000-01-01 00:00:00' : (string) $args['since'];
		$min_hits = isset( $args['min_hits'] ) ? (int) $args['min_hits'] : -1;
		$offset   = ( $page - 1 ) * $per_page;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$total = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i WHERE log_type = %s AND (%s = '' OR message LIKE %s OR url LIKE %s) AND last_seen >= %s AND (%d < 0 OR hits >= %d)",
				$table,
				$type, $like, $like, $like, $since, $min_hits, $min_hits
			)
		);
		if ( 'ASC' === $order ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM %i WHERE log_type = %s AND (%s = '' OR message LIKE %s OR url LIKE %s) AND last_seen >= %s AND (%d < 0 OR hits >= %d) ORDER BY %i ASC, id DESC LIMIT %d OFFSET %d",
					$table,
					$type, $like, $like, $like, $since, $min_hits, $min_hits, $orderby, $per_page, $offset
				)
			);
		} else {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM %i WHERE log_type = %s AND (%s = '' OR message LIKE %s OR url LIKE %s) AND last_seen >= %s AND (%d < 0 OR hits >= %d) ORDER BY %i DESC, id DESC LIMIT %d OFFSET %d",
					$table,
					$type, $like, $like, $like, $since, $min_hits, $min_hits, $orderby, $per_page, $offset
				)
			);
		}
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
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE log_type = %s', $table, $type ) );
	}

	/**
	 * Delete all rows of a type.
	 *
	 * @param string $type Log type.
	 * @return int Rows deleted.
	 */
	public static function clear( string $type ): int {
		global $wpdb;
		self::forget_count( $type );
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
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE log_type = %s AND last_seen < %s', $table, $type, Database::now( -DAY_IN_SECONDS * max( 1, $days ) ) ) );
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
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$cutoff = $wpdb->get_var( $wpdb->prepare( 'SELECT last_seen FROM %i WHERE log_type = %s ORDER BY last_seen DESC LIMIT 1 OFFSET %d', $table, $type, $max - 1 ) );
		$done   = $cutoff ? (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE log_type = %s AND last_seen < %s', $table, $type, $cutoff ) ) : 0;
		// phpcs:enable
		return $done;
	}
}
