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

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$existing = $wpdb->get_row( $wpdb->prepare( 'SELECT id, status FROM %i WHERE fingerprint = %s', $table, $fingerprint ) );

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
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE fingerprint = %s', $table, $fingerprint ) );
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
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET last_scan_id = %d WHERE scanner = %s AND url_hash IN (' . implode( ',', array_fill( 0, count( $url_hashes ), '%s' ) ) . ')', array_merge( array( $table, $scan_id, $scanner ), $url_hashes ) ) );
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
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET last_scan_id = %d WHERE scanner = %s AND object_type = 'post' AND object_id = %d", $table, $scan_id, $scanner, $post_id ) );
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
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET last_scan_id = %d WHERE scanner = %s AND object_ref = %s', $table, $scan_id, $scanner, $object_ref ) );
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
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'ignored' WHERE scanner = %s AND url_hash = %s AND status IN ('open','in_progress')", $table, $scanner, $url_hash ) );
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
		$table = Database::table( 'issues' );
		if ( null === $types ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			return (int) $wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'resolved', resolved_at = %s, resolution = 'not_detected' WHERE scanner = %s AND status IN ('open','in_progress') AND last_scan_id <> %d", $table, Database::now(), $scanner, $scan_id ) );
		}
		if ( empty( $types ) ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'resolved', resolved_at = %s, resolution = 'not_detected' WHERE scanner = %s AND status IN ('open','in_progress') AND last_scan_id <> %d AND issue_type IN (" . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ')', array_merge( array( $table, Database::now(), $scanner, $scan_id ), array_values( $types ) ) ) );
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
			$sql    = "UPDATE %i SET status = %s, status_changed_by = %d, resolved_at = %s, resolution = %s WHERE id IN ({$placeholders})";
			$params = array_merge( array( $table, $status, $user_id, $resolved_at, $resolution ), $ids );
		} else {
			$sql    = "UPDATE %i SET status = %s, status_changed_by = %d, resolved_at = NULL, resolution = NULL WHERE id IN ({$placeholders})";
			$params = array_merge( array( $table, $status, $user_id ), $ids );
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
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $table, $id ) );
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
		$table = Database::table( 'issues' );

		// Status filter: always exactly four values (unused slots repeat the first), so the SQL is fixed.
		$status = $args['status'] ?? '';
		if ( 'active' === $status ) {
			$status = self::ACTIVE;
		}
		$statuses = array_values( array_intersect( (array) $status, self::STATUSES ) );
		if ( empty( $statuses ) ) {
			$statuses = self::STATUSES;
		}
		$statuses = array_pad( $statuses, 4, $statuses[0] );

		// Optional filters: an empty string disables the condition ("%s = '' OR …").
		$severity = in_array( $args['severity'] ?? '', self::SEVERITIES, true ) ? (string) $args['severity'] : '';
		$scanner  = array_key_exists( (string) ( $args['scanner'] ?? '' ), self::category_labels() ) ? (string) $args['scanner'] : '';
		$search   = (string) ( $args['search'] ?? '' );
		$like     = '' === $search ? '' : '%' . $wpdb->esc_like( $search ) . '%';
		// Datetime columns are never compared with '' (MySQL strict mode rejects it): use a flag and a valid date.
		$since_on = empty( $args['resolved_since'] ) ? 0 : 1;
		$since    = $since_on ? (string) $args['resolved_since'] : '1000-01-01 00:00:00';


		$sortable = array( 'severity', 'title', 'scanner', 'status', 'first_detected', 'last_checked', 'last_detected', 'resolved_at' );
		$orderby  = in_array( $args['orderby'] ?? '', $sortable, true ) ? (string) $args['orderby'] : 'severity';
		$asc      = 'ASC' === strtoupper( (string) ( $args['order'] ?? '' ) );
		$per_page = max( 1, min( 1000, (int) ( $args['per_page'] ?? 20 ) ) );
		$offset   = ( max( 1, (int) ( $args['page'] ?? 1 ) ) - 1 ) * $per_page;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$total = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i WHERE status IN (%s, %s, %s, %s) AND (%s = '' OR severity = %s) AND (%s = '' OR scanner = %s) AND (%s = '' OR title LIKE %s OR affected_url LIKE %s OR description LIKE %s) AND (%d = 0 OR resolved_at >= %s)",
				$table,
				$statuses[0], $statuses[1], $statuses[2], $statuses[3], $severity, $severity, $scanner, $scanner, $like, $like, $like, $like, $since_on, $since
			)
		);

		if ( 'severity' === $orderby ) {
			// Rank × direction (1 = most severe first, -1 = least severe first), always sorted ascending.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM %i WHERE status IN (%s, %s, %s, %s) AND (%s = '' OR severity = %s) AND (%s = '' OR scanner = %s) AND (%s = '' OR title LIKE %s OR affected_url LIKE %s OR description LIKE %s) AND (%d = 0 OR resolved_at >= %s) ORDER BY (CASE severity WHEN 'critical' THEN 1 WHEN 'high' THEN 2 WHEN 'medium' THEN 3 WHEN 'low' THEN 4 ELSE 5 END) * %d ASC, last_detected DESC, id DESC LIMIT %d OFFSET %d",
					$table,
					$statuses[0], $statuses[1], $statuses[2], $statuses[3], $severity, $severity, $scanner, $scanner, $like, $like, $like, $like, $since_on, $since, $asc ? -1 : 1, $per_page, $offset
				)
			);
		} elseif ( $asc ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM %i WHERE status IN (%s, %s, %s, %s) AND (%s = '' OR severity = %s) AND (%s = '' OR scanner = %s) AND (%s = '' OR title LIKE %s OR affected_url LIKE %s OR description LIKE %s) AND (%d = 0 OR resolved_at >= %s) ORDER BY %i ASC, id DESC LIMIT %d OFFSET %d",
					$table,
					$statuses[0], $statuses[1], $statuses[2], $statuses[3], $severity, $severity, $scanner, $scanner, $like, $like, $like, $like, $since_on, $since, $orderby, $per_page, $offset
				)
			);
		} else {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM %i WHERE status IN (%s, %s, %s, %s) AND (%s = '' OR severity = %s) AND (%s = '' OR scanner = %s) AND (%s = '' OR title LIKE %s OR affected_url LIKE %s OR description LIKE %s) AND (%d = 0 OR resolved_at >= %s) ORDER BY %i DESC, id DESC LIMIT %d OFFSET %d",
					$table,
					$statuses[0], $statuses[1], $statuses[2], $statuses[3], $severity, $severity, $scanner, $scanner, $like, $like, $like, $like, $since_on, $since, $orderby, $per_page, $offset
				)
			);
		}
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

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$by_severity = $wpdb->get_results( $wpdb->prepare( "SELECT severity, COUNT(*) AS c FROM %i WHERE status IN ('open','in_progress') GROUP BY severity", $table ) );
		$by_status   = $wpdb->get_results( $wpdb->prepare( 'SELECT status, COUNT(*) AS c FROM %i GROUP BY status', $table ) );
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
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT scanner, severity, COUNT(*) AS c FROM %i WHERE status IN ('open','in_progress') GROUP BY scanner, severity", $table ) );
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
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE status = 'open' AND notified_at IS NULL AND severity IN (" . implode( ',', array_fill( 0, count( $severities ), '%s' ) ) . ') ORDER BY id ASC LIMIT %d', array_merge( array( $table ), $severities, array( $limit ) ) ) );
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
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET notified_at = %s WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( $table, Database::now() ), $ids ) ) );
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
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE status = 'resolved' AND resolved_at < %s", $table, Database::now( -DAY_IN_SECONDS * $days ) ) );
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
