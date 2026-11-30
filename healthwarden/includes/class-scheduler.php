<?php
/**
 * WP-Cron scheduling and maintenance.
 *
 * @package HealthWarden
 */

namespace HealthWarden;

defined( 'ABSPATH' ) || exit;

/**
 * Owns all cron events.
 */
final class Scheduler {

	public const HOOK_SCAN        = 'healthwarden_scheduled_scan';
	public const HOOK_PROCESS     = 'healthwarden_process_queue';
	public const HOOK_MAINTENANCE = 'healthwarden_daily_maintenance';
	public const HOOK_WEEKLY      = 'healthwarden_weekly_summary';

	/**
	 * Register hooks.
	 */
	public static function register(): void {
		add_action( self::HOOK_SCAN, array( __CLASS__, 'run_scheduled_scan' ) );
		add_action( self::HOOK_PROCESS, array( __CLASS__, 'run_processing' ) );
		add_action( self::HOOK_MAINTENANCE, array( __CLASS__, 'run_maintenance' ) );
		add_action( self::HOOK_WEEKLY, array( Notifications::class, 'send_weekly_summary' ) );
		add_action( 'update_option_' . Settings::OPTION, array( __CLASS__, 'on_settings_updated' ), 10, 0 );
	}

	/**
	 * Ensure the recurring events match the settings. Cheap; safe to call often.
	 */
	public static function sync(): void {
		$schedule = (string) Settings::get( 'schedule' );
		$current  = wp_get_scheduled_event( self::HOOK_SCAN );
		if ( 'manual' === $schedule ) {
			if ( $current ) {
				wp_clear_scheduled_hook( self::HOOK_SCAN );
			}
		} elseif ( ! $current || $current->schedule !== $schedule ) {
			wp_clear_scheduled_hook( self::HOOK_SCAN );
			// Run at a quiet hour (03:00 site time), starting tomorrow.
			wp_schedule_event( self::next_quiet_time(), $schedule, self::HOOK_SCAN );
		}

		if ( ! wp_next_scheduled( self::HOOK_MAINTENANCE ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::HOOK_MAINTENANCE );
		}

		$weekly = Settings::get( 'notify_enabled' ) && Settings::get( 'notify_weekly' );
		if ( $weekly && ! wp_next_scheduled( self::HOOK_WEEKLY ) ) {
			wp_schedule_event( self::next_quiet_time() + 6 * HOUR_IN_SECONDS, 'weekly', self::HOOK_WEEKLY );
		} elseif ( ! $weekly && wp_next_scheduled( self::HOOK_WEEKLY ) ) {
			wp_clear_scheduled_hook( self::HOOK_WEEKLY );
		}
	}

	/**
	 * Next 03:00 in the site's timezone, as a UTC timestamp.
	 *
	 * @return int
	 */
	private static function next_quiet_time(): int {
		$tz   = wp_timezone();
		$next = new \DateTimeImmutable( 'tomorrow 03:00', $tz );
		return $next->getTimestamp();
	}

	/**
	 * Settings changed.
	 */
	public static function on_settings_updated(): void {
		Settings::flush();
		self::sync();
	}

	/**
	 * Remove every HealthWarden cron event.
	 */
	public static function clear_all(): void {
		foreach ( array( self::HOOK_SCAN, self::HOOK_PROCESS, self::HOOK_MAINTENANCE, self::HOOK_WEEKLY ) as $hook ) {
			wp_clear_scheduled_hook( $hook );
		}
	}

	/**
	 * Schedule a queue-processing event (if one is not already due sooner).
	 *
	 * @param int $delay Seconds from now.
	 */
	public static function schedule_processing( int $delay = 0 ): void {
		$when = time() + max( 0, $delay );
		$next = wp_next_scheduled( self::HOOK_PROCESS );
		if ( $next && $next <= $when + 5 ) {
			return;
		}
		if ( $next ) {
			wp_unschedule_event( $next, self::HOOK_PROCESS );
		}
		wp_schedule_single_event( $when, self::HOOK_PROCESS );
	}

	/**
	 * Cron: start the scheduled scan (skipped if one is already running).
	 */
	public static function run_scheduled_scan(): void {
		Database::maybe_upgrade();
		$result = Scanner::instance()->start( 'scheduled' );
		if ( is_wp_error( $result ) ) {
			Logger::event( 'Scheduled scan not started: ' . $result->get_error_message(), 'warning' );
			return;
		}
		Scanner::instance()->process_batch();
	}

	/**
	 * Cron: process one batch.
	 */
	public static function run_processing(): void {
		Scanner::instance()->process_batch();
	}

	/**
	 * Cron: retention and cleanup.
	 */
	public static function run_maintenance(): void {
		Database::maybe_upgrade();
		Logger::prune( Logger::TYPE_404, (int) Settings::get( 'retention_404_days' ) );
		Logger::cap( Logger::TYPE_404, (int) Settings::get( 'max_404_rows' ) );
		Logger::prune( Logger::TYPE_PHP, (int) Settings::get( 'retention_php_days' ) );
		Logger::cap( Logger::TYPE_PHP, Error_Monitor::MAX_ROWS );
		Logger::prune( Logger::TYPE_VITALS, 30 );
		Logger::cap( Logger::TYPE_VITALS, Web_Vitals::MAX_SAMPLES );
		Logger::prune( Logger::TYPE_EVENT, 90 );
		Logger::cap( Logger::TYPE_EVENT, 2000 );
		Issues::prune_resolved( 365 );
		Scanner::prune_history( 100 );
		if ( ! Scanner::instance()->active_scan() ) {
			Url_Store::prune();
		}
		foreach ( array( Logger::TYPE_404, Logger::TYPE_PHP, Logger::TYPE_VITALS ) as $type ) {
			Logger::forget_count( $type );
		}
	}

	/**
	 * Information about scheduling for the UI.
	 *
	 * @return array{schedule:string,next_scan:int|null,cron_disabled:bool,overdue:bool}
	 */
	public static function status(): array {
		$next = wp_next_scheduled( self::HOOK_SCAN );
		return array(
			'schedule'      => (string) Settings::get( 'schedule' ),
			'next_scan'     => $next ? (int) $next : null,
			'cron_disabled' => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
			'overdue'       => $next && $next < time() - HOUR_IN_SECONDS,
		);
	}
}
