<?php
/**
 * URL result cache and post references.
 *
 * @package SitePulse
 */

namespace SitePulse;

defined( 'ABSPATH' ) || exit;

/**
 * Stores each distinct URL once, with its last check result, and records which posts use it.
 */
final class Url_Store {

	/**
	 * Get (or create) the row id for a URL.
	 *
	 * @param string $url URL.
	 * @return int
	 */
	public static function ensure( string $url ): int {
		global $wpdb;
		$table = Database::table( 'urls' );
		$hash  = md5( $url );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE url_hash = %s", $hash ) );
		if ( $id ) {
			return $id;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$table} (url_hash, url, host, is_internal, state, fail_count) VALUES (%s, %s, %s, %d, 'unchecked', 0)",
				$hash,
				$url,
				mb_substr( strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ), 0, 191 ),
				Security::is_internal_url( $url ) ? 1 : 0
			)
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE url_hash = %s", $hash ) );
	}

	/**
	 * Record that a post references a URL during a scan.
	 *
	 * @param int    $url_id  URL id.
	 * @param int    $post_id Post id.
	 * @param string $type    link|image.
	 * @param string $anchor  Link text or image alt (truncated).
	 * @param int    $scan_id Scan id.
	 */
	public static function add_ref( int $url_id, int $post_id, string $type, string $anchor, int $scan_id ): void {
		global $wpdb;
		$table  = Database::table( 'url_refs' );
		$anchor = mb_substr( wp_strip_all_tags( $anchor ), 0, 190 );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$updated = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET scan_id = %d, anchor = %s WHERE url_id = %d AND post_id = %d AND ref_type = %s", $scan_id, $anchor, $url_id, $post_id, $type ) );
		if ( ! $updated ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$table} (url_id, post_id, ref_type, anchor, scan_id) VALUES (%d, %d, %s, %s, %d)", $url_id, $post_id, $type, $anchor, $scan_id ) );
		}
	}

	/**
	 * Remove a post's references that were not seen in this scan (content changed).
	 *
	 * @param int $post_id Post id.
	 * @param int $scan_id Scan id.
	 */
	public static function remove_stale_refs( int $post_id, int $scan_id ): void {
		global $wpdb;
		$table = Database::table( 'url_refs' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE post_id = %d AND scan_id <> %d", $post_id, $scan_id ) );
	}

	/**
	 * A URL row.
	 *
	 * @param int $url_id URL id.
	 * @return object|null
	 */
	public static function get( int $url_id ): ?object {
		global $wpdb;
		$table = Database::table( 'urls' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $url_id ) );
		return $row ?: null;
	}

	/**
	 * References to a URL (optionally only those seen in a given scan).
	 *
	 * @param int      $url_id  URL id.
	 * @param int|null $scan_id Scan id.
	 * @return array<int,object>
	 */
	public static function refs( int $url_id, ?int $scan_id = null ): array {
		global $wpdb;
		$table = Database::table( 'url_refs' );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = null === $scan_id
			? $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE url_id = %d", $url_id ) )
			: $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE url_id = %d AND scan_id = %d", $url_id, $scan_id ) );
		// phpcs:enable
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Whether a cached result is fresh enough to reuse.
	 *
	 * @param object $row URL row.
	 * @return bool
	 */
	public static function is_fresh( object $row ): bool {
		if ( empty( $row->last_checked ) || 'unchecked' === $row->state ) {
			return false;
		}
		// Problems are re-verified sooner than healthy URLs.
		$hours = (int) Settings::get( 'cache_hours' );
		if ( in_array( $row->state, array( Http_Checker::TEMPORARY, Http_Checker::BLOCKED ), true ) ) {
			$hours = min( $hours, 6 );
		}
		return strtotime( $row->last_checked . ' UTC' ) > time() - $hours * HOUR_IN_SECONDS;
	}

	/**
	 * Store a check result.
	 *
	 * @param int                 $url_id URL id.
	 * @param array<string,mixed> $result Result from Http_Checker::check().
	 * @return object Updated row.
	 */
	public static function save_result( int $url_id, array $result ): object {
		global $wpdb;
		$row      = self::get( $url_id );
		$healthy  = in_array( $result['state'], array( Http_Checker::OK, Http_Checker::REDIRECT ), true );
		$failures = $healthy ? 0 : ( $row ? (int) $row->fail_count : 0 ) + 1;
		$now      = Database::now();
		$data     = array(
			'state'         => $result['state'],
			'http_code'     => $result['http_code'],
			'final_url'     => $result['final_url'],
			'error_code'    => $result['error_code'],
			'error_message' => $result['error_message'],
			'response_ms'   => $result['response_ms'],
			'content_type'  => $result['content_type'] ?? null,
			'fail_count'    => min( 65000, $failures ),
			'last_checked'  => $now,
		);
		if ( $healthy ) {
			$data['last_ok'] = $now;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update( Database::table( 'urls' ), $data, array( 'id' => $url_id ) );
		return self::get( $url_id ) ?? (object) $data;
	}

	/**
	 * Delete URL rows no longer referenced by any post, and orphaned references.
	 *
	 * @return int Rows deleted.
	 */
	public static function prune(): int {
		global $wpdb;
		$urls  = Database::table( 'urls' );
		$refs  = Database::table( 'url_refs' );
		$posts = $wpdb->posts;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$deleted  = (int) $wpdb->query( "DELETE FROM {$refs} WHERE post_id NOT IN (SELECT ID FROM {$posts})" );
		$deleted += (int) $wpdb->query( "DELETE FROM {$urls} WHERE id NOT IN (SELECT url_id FROM {$refs})" );
		// phpcs:enable
		return $deleted;
	}

	/**
	 * Forget all cached results so the next scan re-checks every URL.
	 */
	public static function reset_cache(): void {
		global $wpdb;
		$table = Database::table( 'urls' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "UPDATE {$table} SET last_checked = NULL, state = 'unchecked'" );
	}

	/**
	 * Count URLs by state (for reports).
	 *
	 * @return array<string,int>
	 */
	public static function state_counts(): array {
		global $wpdb;
		$table = Database::table( 'urls' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( "SELECT state, COUNT(*) AS c FROM {$table} GROUP BY state" );
		$out  = array();
		foreach ( (array) $rows as $row ) {
			$out[ $row->state ] = (int) $row->c;
		}
		return $out;
	}
}
