<?php
/**
 * Issue repository and lifecycle rules.
 *
 * @package SitePulse
 */

namespace SitePulse;

defined( 'ABSPATH' ) || exit;

/**
 * Creates, updates and queries issues.
 */
final class Issues {

	public const STATUSES   = array( 'open', 'in_progress', 'resolved', 'ignored' );
	public const SEVERITIES = array( 'critical', 'high', 'medium', 'low', 'info' );
	public const ACTIVE     = array( 'open', 'in_progress' );

	/**
	 * Translated status labels.
	 *
	 * @return array<string,string>
	 */
	public static function status_labels(): array {
		return array(
			'open'        => __( 'Open', 'sitepulse-health-monitor' ),
			'in_progress' => __( 'In progress', 'sitepulse-health-monitor' ),
			'resolved'    => __( 'Resolved', 'sitepulse-health-monitor' ),
			'ignored'     => __( 'Ignored', 'sitepulse-health-monitor' ),
		);
	}

	/**
	 * Translated severity labels.
	 *
	 * @return array<string,string>
	 */
	public static function severity_labels(): array {
		return array(
			'critical' => __( 'Critical', 'sitepulse-health-monitor' ),
			'high'     => __( 'High', 'sitepulse-health-monitor' ),
			'medium'   => __( 'Medium', 'sitepulse-health-monitor' ),
			'low'      => __( 'Low', 'sitepulse-health-monitor' ),
			'info'     => __( 'Info', 'sitepulse-health-monitor' ),
		);
	}

	/**
	 * Translated category (scanner) labels.
	 *
	 * @return array<string,string>
	 */
	public static function category_labels(): array {
		return array(
			'links'       => __( 'Broken links', 'sitepulse-health-monitor' ),
			'images'      => __( 'Images & media', 'sitepulse-health-monitor' ),
			'not_found'   => __( '404 errors', 'sitepulse-health-monitor' ),
			'plugins'     => __( 'Plugins', 'sitepulse-health-monitor' ),
			'themes'      => __( 'Themes', 'sitepulse-health-monitor' ),
			'performance' => __( 'Performance', 'sitepulse-health-monitor' ),
			'php_errors'  => __( 'PHP errors', 'sitepulse-health-monitor' ),
			'wordpress'   => __( 'WordPress health', 'sitepulse-health-monitor' ),
		);
	}

	/**
	 * Deterministic fingerprint for a finding.
	 *
	 * @param string              $scanner Scanner id.
	 * @param array<string,mixed> $finding Finding.
	 * @return string
	 */
	public static function fingerprint( string $scanner, array $finding ): string {
		return md5(
			implode(
				'|',
				array(
					$scanner,
					$finding['fingerprint_type'] ?? ( $finding['type'] ?? '' ),
					$finding['object_type'] ?? '',
					(string) ( $finding['object_id'] ?? '' ),
					$finding['object_ref'] ?? '',
					$finding['affected_url'] ?? '',
					$finding['key'] ?? '',
				)
			)
		);
	}

	/**
	 * Record a finding detected by a scan.
	 *
	 * Re-opens resolved issues, leaves ignored issues ignored.
	 *
	 * @param int                 $scan_id Scan id (0 for rechecks outside a scan).
	 * @param string              $scanner Scanner id.
	 * @param array<string,mixed> $finding type, severity, title, description, recommendation,
	 *                                     affected_url, object_type, object_id, object_ref, details, key.
	 * @return int Issue id.
	 */
	public static function report( int $scan_id, string $scanner, array $finding ): int {
		global $wpdb;
		$table       = Database::table( 'issues' );
		$fingerprint = self::fingerprint( $scanner, $finding );
		$now         = Database::now();
		$severity    = in_array( $finding['severity'] ?? '', self::SEVERITIES, true ) ? $finding['severity'] : 'low';
		$url         = isset( $finding['affected_url'] ) ? (string) $finding['affected_url'] : null;

		$data = array(
			'issue_type'     => (string) ( $finding['type'] ?? 'generic' ),
			'severity'       => $severity,
			'title'          => mb_substr( (string) ( $finding['title'] ?? '' ), 0, 255 ),
			'description'    => (string) ( $finding['description'] ?? '' ),
			'recommendation' => (string) ( $finding['recommendation'] ?? '' ),
			'affected_url'   => $url,
			'url_hash'       => $url ? md5( $url ) : null,
			'object_type'    => $finding['object_type'] ?? null,
			'object_id'      => isset( $finding['object_id'] ) ? (int) $finding['object_id'] : null,
			'object_ref'     => isset( $finding['object_ref'] ) ? mb_substr( (string) $finding['object_ref'], 0, 191 ) : null,
			'details'        => wp_json_encode( $finding['details'] ?? array() ),
			'last_detected'  => $now,
			'last_checked'   => $now,
		);
		if ( $scan_id > 0 ) {
			$data['last_scan_id'] = $scan_id;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$existing = $wpdb->get_row( $wpdb->prepare( "SELECT id, status FROM {$table} WHERE fingerprint = %s", $fingerprint ) );

		if ( $existing ) {
			if ( 'resolved' === $existing->status ) {
				$data['status']      = 'open';
				$data['resolved_at'] = null;
				$data['resolution']  = null;
				$data['notified_at'] = null;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->update( $table, $data, array( 'id' => (int) $existing->id ) );
			return (int) $existing->id;
		}

		$data['fingerprint']    = $fingerprint;
		$data['scanner']        = $scanner;
		$data['status']         = 'open';
		$data['first_detected'] = $now;
		$data['last_scan_id']   = max( 0, $scan_id );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->insert( $table, $data );
		$id = (int) $wpdb->insert_id;
		if ( ! $id ) {
			// A concurrent insert won the unique key race: update that row instead.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE fingerprint = %s", $fingerprint ) );
		}
		return $id;
	}

	/**
	 * Keep issues for the given URL hashes from being auto-resolved by this scan
	 * (used when the URL could not be checked conclusively).
	 *
	 * @param string   $scanner Scanner id.
	 * @param int      $scan_id Scan id.
	 * @param string[] $url_hashes URL hashes.
	 */
	public static function touch_by_url( string $scanner, int $scan_id, array $url_hashes ): void {
		global $wpdb;
		$url_hashes = array_values( array_filter( $url_hashes, static fn( $h ) => (bool) preg_match( '/^[a-f0-9]{32}$/', $h ) ) );
		if ( empty( $url_hashes ) ) {
			return;
		}
		$table        = Database::table( 'issues' );
		$placeholders = implode( ',', array_fill( 0, count( $url_hashes ), '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET last_scan_id = %d WHERE scanner = %s AND url_hash IN ({$placeholders})", array_merge( array( $scan_id, $scanner ), $url_hashes ) ) );
	}

	/**
	 * Keep issues of a source post from being auto-resolved (post could not be analysed).
	 *
	 * @param string $scanner Scanner id.
	 * @param int    $scan_id Scan id.
	 * @param int    $post_id Post id.
	 */
	public static function touch_by_object( string $scanner, int $scan_id, int $post_id ): void {
		global $wpdb;
		$table = Database::table( 'issues' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET last_scan_id = %d WHERE scanner = %s AND object_type = 'post' AND object_id = %d", $scan_id, $scanner, $post_id ) );
	}

	/**
	 * Keep issues with a given object_ref from being auto-resolved (e.g. external links when external checks are off).
	 *
	 * @param string $scanner    Scanner id.
	 * @param int    $scan_id    Scan id.
	 * @param string $object_ref Object reference.
	 */
	public static function touch_by_ref( string $scanner, int $scan_id, string $object_ref ): void {
		global $wpdb;
		$table = Database::table( 'issues' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET last_scan_id = %d WHERE scanner = %s AND object_ref = %s", $scan_id, $scanner, $object_ref ) );
	}

	/**
	 * Ignore active issues for a URL the administrator excluded from checks.
	 *
	 * @param string $scanner  Scanner id.
	 * @param string $url_hash URL hash.
	 */
	public static function ignore_by_url( string $scanner, string $url_hash ): void {
		global $wpdb;
		$table = Database::table( 'issues' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'ignored' WHERE scanner = %s AND url_hash = %s AND status IN ('open','in_progress')", $scanner, $url_hash ) );
	}

	/**
	 * Resolve active issues of a scanner that the given (completed) scan did not detect.
	 *
	 * @param string        $scanner Scanner id.
	 * @param int           $scan_id Scan id.
	 * @param string[]|null $types   Restrict to these issue types (null = all).
	 * @return int Issues resolved.
	 */
	public static function resolve_unseen( string $scanner, int $scan_id, ?array $types = null ): int {
		global $wpdb;
		$table  = Database::table( 'issues' );
		$sql    = "UPDATE {$table} SET status = 'resolved', resolved_at = %s, resolution = 'not_detected' WHERE scanner = %s AND status IN ('open','in_progress') AND last_scan_id <> %d";
		$params = array( Database::now(), $scanner, $scan_id );
		if ( null !== $types ) {
			if ( empty( $types ) ) {
				return 0;
			}
			$sql   .= ' AND issue_type IN (' . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ')';
			$params = array_merge( $params, array_values( $types ) );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		return (int) $wpdb->query( $wpdb->prepare( $sql, $params ) );
	}

	/**
	 * Mark one issue resolved after verification.
	 *
	 * @param int    $id         Issue id.
	 * @param string $resolution Reason code.
	 */
	public static function resolve( int $id, string $resolution ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			Database::table( 'issues' ),
			array(
				'status'       => 'resolved',
				'resolved_at'  => Database::now(),
				'resolution'   => $resolution,
				'last_checked' => Database::now(),
			),
			array( 'id' => $id )
		);
	}

	/**
	 * Record that an issue was checked (still present).
	 *
	 * @param int $id Issue id.
	 */
	public static function mark_checked( int $id ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update( Database::table( 'issues' ), array( 'last_checked' => Database::now() ), array( 'id' => $id ) );
	}

	/**
	 * Change the status of issues by explicit user action.
	 *
	 * @param int[]  $ids     Issue ids.
	 * @param string $status  New status.
	 * @param int    $user_id Acting user.
	 * @return int Issues updated.
	 */
	public static function set_status( array $ids, string $status, int $user_id ): int {
		global $wpdb;
		if ( ! in_array( $status, self::STATUSES, true ) ) {
			return 0;
		}
		$ids = array_values( array_filter( array_map( 'absint', $ids ) ) );
		if ( empty( $ids ) ) {
			return 0;
		}
		$table        = Database::table( 'issues' );
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$resolved_at  = 'resolved' === $status ? Database::now() : null;
		$resolution   = 'resolved' === $status ? 'manual' : null;

		if ( 'resolved' === $status ) {
			$sql    = "UPDATE {$table} SET status = %s, status_changed_by = %d, resolved_at = %s, resolution = %s WHERE id IN ({$placeholders})";
			$params = array_merge( array( $status, $user_id, $resolved_at, $resolution ), $ids );
		} else {
			$sql    = "UPDATE {$table} SET status = %s, status_changed_by = %d, resolved_at = NULL, resolution = NULL WHERE id IN ({$placeholders})";
			$params = array_merge( array( $status, $user_id ), $ids );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		return (int) $wpdb->query( $wpdb->prepare( $sql, $params ) );
	}

	/**
	 * One issue.
	 *
	 * @param int $id Issue id.
	 * @return object|null
	 */
	public static function get( int $id ): ?object {
		global $wpdb;
		$table = Database::table( 'issues' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ) );
		if ( $row ) {
			$decoded      = json_decode( (string) $row->details, true );
			$row->details = is_array( $decoded ) ? $decoded : array();
		}
		return $row ?: null;
	}

	/**
	 * Query issues with filters, sorting and pagination.
	 *
	 * @param array<string,mixed> $args status (string|array|'active'), severity, scanner, search, orderby, order, per_page, page.
	 * @return array{rows:array<int,object>,total:int}
	 */
	public static function query( array $args = array() ): array {
		global $wpdb;
		$table  = Database::table( 'issues' );
		$where  = array( '1=1' );
		$params = array();

		$status = $args['status'] ?? '';
		if ( 'active' === $status ) {
			$status = self::ACTIVE;
		}
		if ( is_string( $status ) && '' !== $status && in_array( $status, self::STATUSES, true ) ) {
			$where[]  = 'status = %s';
			$params[] = $status;
		} elseif ( is_array( $status ) && ! empty( $status ) ) {
			$status   = array_values( array_intersect( $status, self::STATUSES ) );
			$where[]  = 'status IN (' . implode( ',', array_fill( 0, count( $status ), '%s' ) ) . ')';
			$params   = array_merge( $params, $status );
		}
		if ( ! empty( $args['severity'] ) && in_array( $args['severity'], self::SEVERITIES, true ) ) {
			$where[]  = 'severity = %s';
			$params[] = $args['severity'];
		}
		if ( ! empty( $args['scanner'] ) && array_key_exists( $args['scanner'], self::category_labels() ) ) {
			$where[]  = 'scanner = %s';
			$params[] = $args['scanner'];
		}
		if ( ! empty( $args['search'] ) ) {
			$like     = '%' . $wpdb->esc_like( (string) $args['search'] ) . '%';
			$where[]  = '(title LIKE %s OR affected_url LIKE %s OR description LIKE %s)';
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
		}
		if ( ! empty( $args['resolved_since'] ) ) {
			$where[]  = 'resolved_at >= %s';
			$params[] = (string) $args['resolved_since'];
		}

		$sortable = array( 'severity', 'title', 'scanner', 'status', 'first_detected', 'last_checked', 'last_detected', 'resolved_at' );
		$orderby  = in_array( $args['orderby'] ?? '', $sortable, true ) ? $args['orderby'] : 'severity';
		$order    = 'ASC' === strtoupper( (string) ( $args['order'] ?? '' ) ) ? 'ASC' : 'DESC';
		if ( 'severity' === $orderby ) {
			// Severity sorts by rank, most severe first for DESC.
			$order_sql = "CASE severity WHEN 'critical' THEN 5 WHEN 'high' THEN 4 WHEN 'medium' THEN 3 WHEN 'low' THEN 2 ELSE 1 END {$order}, last_detected DESC";
		} else {
			$order_sql = "{$orderby} {$order}";
		}

		$per_page  = max( 1, min( 1000, (int) ( $args['per_page'] ?? 20 ) ) );
		$page      = max( 1, (int) ( $args['page'] ?? 1 ) );
		$where_sql = implode( ' AND ', $where );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Identifiers whitelisted; values prepared.
		$count_sql = "SELECT COUNT(*) FROM {$table} WHERE {$where_sql}";
		$total     = (int) ( empty( $params ) ? $wpdb->get_var( $count_sql ) : $wpdb->get_var( $wpdb->prepare( $count_sql, $params ) ) );
		$rows      = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE {$where_sql} ORDER BY {$order_sql}, id DESC LIMIT %d OFFSET %d",
				array_merge( $params, array( $per_page, ( $page - 1 ) * $per_page ) )
			)
		);
		// phpcs:enable

		foreach ( (array) $rows as $row ) {
			$decoded      = json_decode( (string) $row->details, true );
			$row->details = is_array( $decoded ) ? $decoded : array();
		}
		return array(
			'rows'  => is_array( $rows ) ? $rows : array(),
			'total' => $total,
		);
	}

	/**
	 * Counts of active issues grouped by severity, plus status totals.
	 *
	 * @return array<string,int>
	 */
	public static function summary(): array {
		global $wpdb;
		$table = Database::table( 'issues' );
		$out   = array_fill_keys( array_merge( self::SEVERITIES, self::STATUSES ), 0 );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$by_severity = $wpdb->get_results( "SELECT severity, COUNT(*) AS c FROM {$table} WHERE status IN ('open','in_progress') GROUP BY severity" );
		$by_status   = $wpdb->get_results( "SELECT status, COUNT(*) AS c FROM {$table} GROUP BY status" );
		// phpcs:enable
		foreach ( (array) $by_severity as $row ) {
			if ( isset( $out[ $row->severity ] ) ) {
				$out[ $row->severity ] = (int) $row->c;
			}
		}
		foreach ( (array) $by_status as $row ) {
			if ( isset( $out[ $row->status ] ) ) {
				$out[ $row->status ] = (int) $row->c;
			}
		}
		return $out;
	}

	/**
	 * Active issue counts grouped by scanner and severity.
	 *
	 * @return array<string,array<string,int>>
	 */
	public static function active_by_category(): array {
		global $wpdb;
		$table = Database::table( 'issues' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( "SELECT scanner, severity, COUNT(*) AS c FROM {$table} WHERE status IN ('open','in_progress') GROUP BY scanner, severity" );
		$out  = array();
		foreach ( (array) $rows as $row ) {
			$out[ $row->scanner ][ $row->severity ] = (int) $row->c;
		}
		return $out;
	}

	/**
	 * Active issues that have not been emailed yet.
	 *
	 * @param string[] $severities Severities to include.
	 * @param int      $limit      Max rows.
	 * @return array<int,object>
	 */
	public static function unnotified( array $severities, int $limit = 50 ): array {
		global $wpdb;
		$severities = array_values( array_intersect( $severities, self::SEVERITIES ) );
		if ( empty( $severities ) ) {
			return array();
		}
		$table        = Database::table( 'issues' );
		$placeholders = implode( ',', array_fill( 0, count( $severities ), '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE status = 'open' AND notified_at IS NULL AND severity IN ({$placeholders}) ORDER BY id ASC LIMIT %d", array_merge( $severities, array( $limit ) ) ) );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Mark issues as notified.
	 *
	 * @param int[] $ids Issue ids.
	 */
	public static function mark_notified( array $ids ): void {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'absint', $ids ) ) );
		if ( empty( $ids ) ) {
			return;
		}
		$table        = Database::table( 'issues' );
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET notified_at = %s WHERE id IN ({$placeholders})", array_merge( array( Database::now() ), $ids ) ) );
	}

	/**
	 * Delete resolved issues resolved before the cutoff.
	 *
	 * @param int $days Days to keep.
	 * @return int
	 */
	public static function prune_resolved( int $days ): int {
		global $wpdb;
		$table = Database::table( 'issues' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE status = 'resolved' AND resolved_at < %s", Database::now( -DAY_IN_SECONDS * $days ) ) );
	}

	/**
	 * Human readable label for a resolution code.
	 *
	 * @param string|null $code Resolution code.
	 * @return string
	 */
	public static function resolution_label( ?string $code ): string {
		switch ( $code ) {
			case 'not_detected':
				return __( 'Verified: no longer detected by a completed scan', 'sitepulse-health-monitor' );
			case 'recheck':
				return __( 'Verified by recheck', 'sitepulse-health-monitor' );
			case 'manual':
				return __( 'Marked resolved by an administrator', 'sitepulse-health-monitor' );
			default:
				return '';
		}
	}
}
