<?php
/**
 * WP-CLI commands.
 *
 * @package HealthWarden
 */

namespace HealthWarden;

use WP_CLI;

defined( 'ABSPATH' ) || exit;

/**
 * Run and inspect HealthWarden scans from the command line. Useful on hosts where
 * WP-Cron is unreliable: add `wp healthwarden process` to a server cron job.
 */
final class Cli {

	/**
	 * Start a scan and process it to completion.
	 *
	 * ## OPTIONS
	 *
	 * [--modules=<modules>]
	 * : Comma-separated modules (links,images,not_found,plugins,themes,performance,php_errors,wordpress). Defaults to the modules enabled in settings.
	 *
	 * [--no-wait]
	 * : Only start the scan; let WP-Cron or `wp healthwarden process` do the work.
	 *
	 * ## EXAMPLES
	 *
	 *     wp healthwarden scan
	 *     wp healthwarden scan --modules=links,images
	 *
	 * @param array<int,string>    $args       Positional args.
	 * @param array<string,string> $assoc_args Options.
	 */
	public function scan( array $args, array $assoc_args ): void {
		Database::maybe_upgrade();
		$modules = isset( $assoc_args['modules'] ) ? array_filter( array_map( 'trim', explode( ',', (string) $assoc_args['modules'] ) ) ) : null;
		$scan_id = Scanner::instance()->start( 'cli', $modules );
		if ( is_wp_error( $scan_id ) ) {
			WP_CLI::error( $scan_id->get_error_message() );
		}
		WP_CLI::log( sprintf( 'Scan #%d started.', $scan_id ) );
		$scan = Scanner::instance()->get_scan( (int) $scan_id );
		if ( $scan && array_intersect( array( 'performance', 'wordpress' ), $scan->modules ) ) {
			WP_CLI::log( 'Note: performance and WordPress health checks describe the command-line PHP (' . PHP_VERSION . ', memory_limit ' . ini_get( 'memory_limit' ) . '), which can differ from your web server\'s PHP.' );
		}
		if ( isset( $assoc_args['no-wait'] ) ) {
			return;
		}
		$this->run_until_done( (int) $scan_id );
	}

	/**
	 * Process batches of the running scan until it completes (or for at most --max-seconds).
	 *
	 * ## OPTIONS
	 *
	 * [--max-seconds=<seconds>]
	 * : Stop after this many seconds (default 240). Suitable for a server cron job every 5 minutes.
	 *
	 * ## EXAMPLES
	 *
	 *     wp healthwarden process --max-seconds=240
	 *
	 * @param array<int,string>    $args       Positional args.
	 * @param array<string,string> $assoc_args Options.
	 */
	public function process( array $args, array $assoc_args ): void {
		$scan = Scanner::instance()->active_scan();
		if ( ! $scan ) {
			WP_CLI::success( 'No scan is running.' );
			return;
		}
		$this->run_until_done( (int) $scan->id, max( 10, (int) ( $assoc_args['max-seconds'] ?? 240 ) ) );
	}

	/**
	 * Show the running or last scan and the issue summary.
	 *
	 * @param array<int,string>    $args       Positional args.
	 * @param array<string,string> $assoc_args Options.
	 */
	public function status( array $args, array $assoc_args ): void {
		$data = Reports::dashboard_data();
		WP_CLI::log( sprintf( 'Health score: %d/100', $data['score']['score'] ) );
		foreach ( array( 'critical', 'high', 'medium', 'low', 'info' ) as $severity ) {
			WP_CLI::log( sprintf( '  %-9s %d', ucfirst( $severity ) . ':', $data['summary'][ $severity ] ) );
		}
		if ( $data['active_scan'] ) {
			WP_CLI::log( sprintf( 'Running scan #%d: %d%% (%d/%d tasks)', $data['active_scan']['id'], $data['active_scan']['percent'], $data['active_scan']['done'], $data['active_scan']['total'] ) );
		} elseif ( $data['last_scan'] ) {
			WP_CLI::log( sprintf( 'Last scan #%d finished %s', $data['last_scan']['id'], $data['last_scan']['finished'] ) );
		} else {
			WP_CLI::log( 'No scan has completed yet.' );
		}
	}

	/**
	 * Cancel the running scan.
	 *
	 * @param array<int,string>    $args       Positional args.
	 * @param array<string,string> $assoc_args Options.
	 */
	public function cancel( array $args, array $assoc_args ): void {
		$scan = Scanner::instance()->active_scan();
		if ( ! $scan ) {
			WP_CLI::warning( 'No scan is running.' );
			return;
		}
		Scanner::instance()->cancel( (int) $scan->id );
		WP_CLI::success( sprintf( 'Scan #%d cancelled.', $scan->id ) );
	}

	/**
	 * Process batches with a progress line.
	 *
	 * @param int $scan_id     Scan id.
	 * @param int $max_seconds Time limit (0 = none).
	 */
	private function run_until_done( int $scan_id, int $max_seconds = 0 ): void {
		$start = time();
		while ( true ) {
			$result = Scanner::instance()->process_batch( 20 );
			$scan   = $result['scan'];
			if ( $scan ) {
				WP_CLI::log( sprintf( '  %3d%%  %d/%d tasks  %s', $scan['percent'], $scan['done'], $scan['total'], $scan['phase'] ) );
			}
			if ( 'completed' === $result['state'] || ( $scan && 'running' !== $scan['status'] ) || 'idle' === $result['state'] ) {
				break;
			}
			if ( $max_seconds && time() - $start >= $max_seconds ) {
				WP_CLI::log( 'Time limit reached; the scan continues in the background.' );
				return;
			}
			if ( 'busy' === $result['state'] ) {
				sleep( 2 ); // Another process holds the batch lock.
				continue;
			}
			$next = Queue::next_available( $scan_id );
			if ( $next && $next > time() && Queue::counts( $scan_id )['processing'] === 0 ) {
				sleep( (int) min( 30, $next - time() ) ); // Waiting for deferred retries.
			}
		}
		$scan = Scanner::instance()->get_scan( $scan_id );
		if ( $scan && 'completed' === $scan->status ) {
			WP_CLI::success( sprintf( 'Scan #%d completed. Health score: %d/100.', $scan_id, $scan->health_score ) );
		} else {
			WP_CLI::warning( sprintf( 'Scan #%d ended with status: %s', $scan_id, $scan ? $scan->status : 'unknown' ) );
		}
	}
}
