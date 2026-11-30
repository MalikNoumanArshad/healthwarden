<?php
/**
 * Email notifications via wp_mail().
 *
 * @package SitePulse
 */

namespace SitePulse;

defined( 'ABSPATH' ) || exit;

/**
 * Off by default. Each critical issue is emailed at most once while it stays unresolved.
 */
final class Notifications {

	/**
	 * Register hooks.
	 */
	public static function register(): void {
		add_action( 'sitepulse_scan_completed', array( __CLASS__, 'on_scan_completed' ), 10, 2 );
	}

	/**
	 * Send alerts after a scan.
	 *
	 * @param int                 $scan_id Scan id.
	 * @param array<string,mixed> $stats   Stats.
	 */
	public static function on_scan_completed( int $scan_id, array $stats ): void {
		if ( ! Settings::get( 'notify_enabled' ) ) {
			return;
		}
		if ( Settings::get( 'notify_critical' ) ) {
			self::send_critical_alert();
		}
		if ( Settings::get( 'notify_scan_complete' ) ) {
			self::send_scan_complete( $scan_id );
		}
	}

	/**
	 * Email new critical issues (each one only once until it is resolved and re-appears).
	 *
	 * @return bool Whether an email was sent.
	 */
	public static function send_critical_alert(): bool {
		$issues = Issues::unnotified( array( 'critical' ), 50 );
		if ( empty( $issues ) ) {
			return false;
		}
		$lines = array();
		foreach ( $issues as $issue ) {
			$lines[] = '• ' . wp_strip_all_tags( $issue->title );
			if ( $issue->affected_url ) {
				$lines[] = '  ' . $issue->affected_url;
			}
			$lines[] = '  ' . wp_strip_all_tags( (string) $issue->recommendation );
			$lines[] = '';
		}
		$subject = sprintf(
			/* translators: 1: site name, 2: number of issues */
			_n( '[%1$s] SitePulse found %2$d critical issue', '[%1$s] SitePulse found %2$d critical issues', count( $issues ), 'sitepulse-health-monitor' ),
			wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			count( $issues )
		);
		$body = __( 'SitePulse detected the following critical problems on your website:', 'sitepulse-health-monitor' ) . "\n\n"
			. implode( "\n", $lines ) . "\n"
			. __( 'Review all issues:', 'sitepulse-health-monitor' ) . ' ' . admin_url( 'admin.php?page=sitepulse-issues&severity=critical' ) . "\n\n"
			. self::footer();

		$sent = self::send( $subject, $body );
		if ( $sent ) {
			Issues::mark_notified( wp_list_pluck( $issues, 'id' ) );
		}
		return $sent;
	}

	/**
	 * Email a scan summary.
	 *
	 * @param int $scan_id Scan id.
	 * @return bool
	 */
	public static function send_scan_complete( int $scan_id ): bool {
		$scan = Scanner::instance()->get_scan( $scan_id );
		if ( ! $scan ) {
			return false;
		}
		$summary = Issues::summary();
		/* translators: 1: site name, 2: health score */
		$subject = sprintf( __( '[%1$s] SitePulse scan complete – health score %2$d', 'sitepulse-health-monitor' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ), (int) $scan->health_score );
		$body    = self::summary_text( $summary, (int) $scan->health_score ) . "\n"
			. __( 'Open the dashboard:', 'sitepulse-health-monitor' ) . ' ' . admin_url( 'admin.php?page=sitepulse' ) . "\n\n"
			. self::footer();
		return self::send( $subject, $body );
	}

	/**
	 * Cron: weekly summary.
	 *
	 * @return bool
	 */
	public static function send_weekly_summary(): bool {
		if ( ! Settings::get( 'notify_enabled' ) || ! Settings::get( 'notify_weekly' ) ) {
			return false;
		}
		$score    = Health_Score::calculate();
		$summary  = Issues::summary();
		$resolved = Issues::query(
			array(
				'status'         => 'resolved',
				'resolved_since' => Database::now( -WEEK_IN_SECONDS ),
				'per_page'       => 1,
			)
		)['total'];
		$last     = Scanner::instance()->recent_scans( 1, 'completed' );

		/* translators: 1: site name, 2: health score */
		$subject = sprintf( __( '[%1$s] Weekly SitePulse summary – health score %2$d', 'sitepulse-health-monitor' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ), $score['score'] );
		$body    = self::summary_text( $summary, $score['score'] )
			/* translators: %d: number of issues */
			. sprintf( __( 'Issues resolved in the last 7 days: %d', 'sitepulse-health-monitor' ), $resolved ) . "\n"
			. ( $last
				/* translators: %s: date */
				? sprintf( __( 'Last completed scan: %s', 'sitepulse-health-monitor' ), get_date_from_gmt( $last[0]->finished_at, get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) )
				: __( 'No scan has completed yet.', 'sitepulse-health-monitor' ) ) . "\n\n"
			. __( 'Open the dashboard:', 'sitepulse-health-monitor' ) . ' ' . admin_url( 'admin.php?page=sitepulse' ) . "\n\n"
			. self::footer();
		return self::send( $subject, $body );
	}

	/**
	 * Plain-text summary block.
	 *
	 * @param array<string,int> $summary Issue summary.
	 * @param int               $score   Score.
	 * @return string
	 */
	private static function summary_text( array $summary, int $score ): string {
		/* translators: %d: score */
		return sprintf( __( 'Health score: %d/100', 'sitepulse-health-monitor' ), $score ) . "\n"
			/* translators: %d: count */
			. sprintf( __( 'Critical: %d', 'sitepulse-health-monitor' ), $summary['critical'] ) . "\n"
			/* translators: %d: count */
			. sprintf( __( 'High: %d', 'sitepulse-health-monitor' ), $summary['high'] ) . "\n"
			/* translators: %d: count */
			. sprintf( __( 'Medium: %d', 'sitepulse-health-monitor' ), $summary['medium'] ) . "\n"
			/* translators: %d: count */
			. sprintf( __( 'Low: %d', 'sitepulse-health-monitor' ), $summary['low'] ) . "\n";
	}

	/**
	 * Email footer explaining why the email was sent.
	 *
	 * @return string
	 */
	private static function footer(): string {
		return __( 'You receive this email because notifications are enabled in SitePulse → Settings on this website. You can change or disable them there.', 'sitepulse-health-monitor' ) . "\n" . home_url( '/' );
	}

	/**
	 * Send an email.
	 *
	 * @param string $subject Subject.
	 * @param string $body    Plain-text body.
	 * @return bool
	 */
	private static function send( string $subject, string $body ): bool {
		$sent = wp_mail( Settings::notification_email(), $subject, $body );
		if ( ! $sent ) {
			Logger::event( 'Notification email could not be sent (wp_mail returned false).', 'warning' );
		}
		return (bool) $sent;
	}
}
