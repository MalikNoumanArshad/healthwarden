<?php
/**
 * Scan manager: starts, processes, cancels and finalizes scans.
 *
 * @package SitePulse
 */

namespace SitePulse;

use SitePulse\Scanners\Content_Analyzer;
use SitePulse\Scanners\Scanner_Interface;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Orchestrates scanners through the resumable queue.
 */
final class Scanner {

	/**
	 * Pseudo-scanner id for the shared post collector.
	 */
	public const COLLECTOR = 'content';

	/**
	 * Posts analysed per collection task.
	 */
	public const POSTS_PER_TASK = 25;

	/**
	 * Scans older than this are abandoned.
	 */
	private const MAX_SCAN_AGE = 2 * DAY_IN_SECONDS;

	/**
	 * Singleton.
	 *
	 * @var Scanner|null
	 */
	private static ?Scanner $instance = null;

	/**
	 * Registered scanners keyed by id.
	 *
	 * @var array<string,Scanner_Interface>|null
	 */
	private ?array $scanners = null;

	/**
	 * Instance.
	 *
	 * @return Scanner
	 */
	public static function instance(): Scanner {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * All registered scanners.
	 *
	 * @return array<string,Scanner_Interface>
	 */
	public function scanners(): array {
		if ( null === $this->scanners ) {
			$defaults = array(
				new Scanners\Link_Scanner(),
				new Scanners\Image_Scanner(),
				new Scanners\Not_Found_Scanner(),
				new Scanners\Plugin_Scanner(),
				new Scanners\Theme_Scanner(),
				new Scanners\Performance_Scanner(),
				new Scanners\Php_Error_Scanner(),
				new Scanners\Wordpress_Health_Scanner(),
			);
			/**
			 * Filters the scanner instances.
			 *
			 * @param Scanner_Interface[] $scanners Scanners.
			 */
			$list           = (array) apply_filters( 'sitepulse_scanners', $defaults );
			$this->scanners = array();
			foreach ( $list as $scanner ) {
				if ( $scanner instanceof Scanner_Interface ) {
					$this->scanners[ $scanner->get_id() ] = $scanner;
				}
			}
		}
		return $this->scanners;
	}

	/**
	 * A scanner by id.
	 *
	 * @param string $id Scanner id.
	 * @return Scanner_Interface|null
	 */
	public function get_scanner( string $id ): ?Scanner_Interface {
		return $this->scanners()[ $id ] ?? null;
	}

	/**
	 * The running scan, if any.
	 *
	 * @return object|null
	 */
	public function active_scan(): ?object {
		global $wpdb;
		$table = Database::table( 'scans' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( "SELECT * FROM {$table} WHERE status = 'running' ORDER BY id DESC LIMIT 1" );
		return $row ? $this->hydrate( $row ) : null;
	}

	/**
	 * A scan by id.
	 *
	 * @param int $scan_id Scan id.
	 * @return object|null
	 */
	public function get_scan( int $scan_id ): ?object {
		global $wpdb;
		$table = Database::table( 'scans' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $scan_id ) );
		return $row ? $this->hydrate( $row ) : null;
	}

	/**
	 * Most recent scans.
	 *
	 * @param int    $limit  Max rows.
	 * @param string $status Optional status filter.
	 * @return array<int,object>
	 */
	public function recent_scans( int $limit = 10, string $status = '' ): array {
		global $wpdb;
		$table = Database::table( 'scans' );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = '' === $status
			? $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} ORDER BY id DESC LIMIT %d", $limit ) )
			: $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE status = %s ORDER BY id DESC LIMIT %d", $status, $limit ) );
		// phpcs:enable
		return array_map( array( $this, 'hydrate' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Decode JSON columns.
	 *
	 * @param object $row Scan row.
	 * @return object
	 */
	private function hydrate( object $row ): object {
		$modules      = json_decode( (string) $row->modules, true );
		$stats        = json_decode( (string) $row->stats, true );
		$row->modules = is_array( $modules ) ? $modules : array();
		$row->stats   = is_array( $stats ) ? $stats : array();
		return $row;
	}

	/**
	 * Start a scan.
	 *
	 * @param string        $trigger manual|scheduled|cli.
	 * @param string[]|null $modules Modules to run (null = all enabled in settings).
	 * @return int|WP_Error Scan id.
	 */
	public function start( string $trigger = 'manual', ?array $modules = null ) {
		global $wpdb;
		Database::maybe_upgrade();

		$lock = new Lock( 'scan_start', 30 );
		if ( ! $lock->acquire() ) {
			return new WP_Error( 'sitepulse_busy', __( 'Another scan is being started. Please try again in a moment.', 'sitepulse-health-monitor' ) );
		}
		try {
			if ( $this->active_scan() ) {
				return new WP_Error( 'sitepulse_scan_running', __( 'A scan is already running. Wait for it to finish or cancel it first.', 'sitepulse-health-monitor' ) );
			}

			$available = array_keys( $this->scanners() );
			$modules   = null === $modules ? (array) Settings::get( 'modules' ) : $modules;
			$modules   = array_values( array_intersect( $available, array_map( 'sanitize_key', $modules ) ) );
			if ( empty( $modules ) ) {
				return new WP_Error( 'sitepulse_no_modules', __( 'No scan modules are enabled. Enable at least one module in SitePulse settings.', 'sitepulse-health-monitor' ) );
			}

			$now = Database::now();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->insert(
				Database::table( 'scans' ),
				array(
					'trigger_type' => in_array( $trigger, array( 'manual', 'scheduled', 'cli' ), true ) ? $trigger : 'manual',
					'status'       => 'running',
					'modules'      => wp_json_encode( $modules ),
					'started_at'   => $now,
					'updated_at'   => $now,
					'stats'        => wp_json_encode( array() ),
				)
			);
			$scan_id = (int) $wpdb->insert_id;
			if ( ! $scan_id ) {
				return new WP_Error( 'sitepulse_db', __( 'The scan could not be created. Check that the SitePulse database tables exist (Tools → Repair database tables).', 'sitepulse-health-monitor' ) );
			}

			$needs_content = false;
			foreach ( $modules as $module ) {
				$scanner = $this->get_scanner( $module );
				if ( ! $scanner ) {
					continue;
				}
				$scanner->seed( $scan_id );
				if ( $scanner instanceof Content_Analyzer ) {
					$needs_content = true;
				}
			}
			if ( $needs_content ) {
				foreach ( (array) Settings::get( 'post_types' ) as $post_type ) {
					Queue::push( $scan_id, self::COLLECTOR, 'collect', array( 'post_type' => $post_type, 'after_id' => 0 ), 'collect:' . $post_type . ':0', 20 );
				}
			}

			Logger::event( sprintf( 'Scan #%d started (%s): %s', $scan_id, $trigger, implode( ', ', $modules ) ) );
			Scheduler::schedule_processing( 0 );
			return $scan_id;
		} finally {
			$lock->release();
		}
	}

	/**
	 * Cancel a running scan. Issues are not resolved by a cancelled scan.
	 *
	 * @param int $scan_id Scan id.
	 * @return bool
	 */
	public function cancel( int $scan_id ): bool {
		global $wpdb;
		$scan = $this->get_scan( $scan_id );
		if ( ! $scan || 'running' !== $scan->status ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			Database::table( 'scans' ),
			array(
				'status'      => 'cancelled',
				'finished_at' => Database::now(),
				'updated_at'  => Database::now(),
			),
			array( 'id' => $scan_id )
		);
		Queue::purge( $scan_id );
		Logger::event( sprintf( 'Scan #%d cancelled.', $scan_id ) );
		return true;
	}

	/**
	 * Default time budget for one batch, in seconds.
	 *
	 * @return int
	 */
	public static function default_time_budget(): int {
		$max = (int) ini_get( 'max_execution_time' );
		if ( $max <= 0 ) {
			return 20; // Unlimited (CLI) – still keep batches short and resumable.
		}
		return (int) max( 5, min( 20, floor( $max / 2 ) ) );
	}

	/**
	 * Process one batch of the running scan.
	 *
	 * @param int|null $time_budget Seconds to spend (null = default).
	 * @return array{state:string,scan:array<string,mixed>|null}
	 */
	public function process_batch( ?int $time_budget = null ): array {
		$scan = $this->active_scan();
		if ( ! $scan ) {
			return array(
				'state' => 'idle',
				'scan'  => null,
			);
		}

		$budget = $time_budget ?? self::default_time_budget();
		$lock   = new Lock( 'batch', $budget + 60 );
		if ( ! $lock->acquire() ) {
			return array(
				'state' => 'busy',
				'scan'  => $this->progress( $scan ),
			);
		}

		$deadline  = microtime( true ) + $budget;
		$max_cost  = (int) Settings::get( 'batch_size' );
		$cost      = 0;
		$stats     = $scan->stats;
		$completed = false;

		try {
			if ( strtotime( $scan->started_at . ' UTC' ) < time() - self::MAX_SCAN_AGE ) {
				$this->fail_scan( (int) $scan->id, __( 'The scan did not finish within 48 hours and was stopped. Background processing (WP-Cron) may not be running; see SitePulse → Tools.', 'sitepulse-health-monitor' ) );
				return array(
					'state' => 'failed',
					'scan'  => $this->progress( $this->get_scan( (int) $scan->id ) ),
				);
			}

			Queue::release_stale( (int) $scan->id );
			if ( function_exists( 'wp_raise_memory_limit' ) ) {
				wp_raise_memory_limit( 'admin' );
			}

			while ( microtime( true ) < $deadline && $cost < $max_cost ) {
				$task = Queue::claim( (int) $scan->id );
				if ( ! $task ) {
					break;
				}
				try {
					$result = $this->run_task( $task, (int) $scan->id );
					Queue::complete( (int) $task->id );
					$cost += (int) $result['cost'];
					$this->accumulate( $stats, (string) $task->scanner, $result );
				} catch ( Scanners\Deferred_Task $deferred ) {
					$cost += $deferred->cost; // Task re-queued itself for a later retry.
				} catch ( \Throwable $e ) {
					$retry = Queue::fail( $task );
					Logger::event(
						sprintf( 'Task %s/%s failed (attempt %d%s): %s', $task->scanner, $task->task, $task->attempts, $retry ? ', will retry' : ', giving up', $e->getMessage() ),
						'error'
					);
				}
				// Stop early if this scan was cancelled meanwhile.
				if ( 'running' !== (string) $this->scan_status( (int) $scan->id ) ) {
					break;
				}
			}

			$counts = Queue::counts( (int) $scan->id );
			$this->save_progress( (int) $scan->id, $counts, $stats );

			if ( 'running' === $this->scan_status( (int) $scan->id ) && 0 === $counts['pending'] && 0 === $counts['processing'] ) {
				$this->finalize( (int) $scan->id, $stats );
				$completed = true;
			}
		} finally {
			$lock->release();
		}

		if ( ! $completed && 'running' === $this->scan_status( (int) $scan->id ) ) {
			$next = Queue::next_available( (int) $scan->id );
			Scheduler::schedule_processing( $next ? max( 0, $next - time() ) : 0 );
		}

		$fresh = $this->get_scan( (int) $scan->id );
		return array(
			'state' => $completed ? 'completed' : (string) ( $fresh->status ?? 'idle' ),
			'scan'  => $fresh ? $this->progress( $fresh ) : null,
		);
	}

	/**
	 * Current status of a scan, read directly from the database.
	 *
	 * @param int $scan_id Scan id.
	 * @return string|null
	 */
	private function scan_status( int $scan_id ): ?string {
		global $wpdb;
		$table = Database::table( 'scans' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$status = $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$table} WHERE id = %d", $scan_id ) );
		return null === $status ? null : (string) $status;
	}

	/**
	 * Dispatch a task to its scanner (or the shared collector).
	 *
	 * @param object $task    Task.
	 * @param int    $scan_id Scan id.
	 * @return array{cost:int,passed:int,checked:int}
	 */
	private function run_task( object $task, int $scan_id ): array {
		if ( self::COLLECTOR === $task->scanner ) {
			return $this->collect( $task, $scan_id );
		}
		$scanner = $this->get_scanner( (string) $task->scanner );
		if ( ! $scanner ) {
			return array(
				'cost'    => 0,
				'passed'  => 0,
				'checked' => 0,
			);
		}
		return $scanner->handle_task( $task, $scan_id );
	}

	/**
	 * Collect one page of posts and hand each to the content analyzers.
	 *
	 * @param object $task    Task.
	 * @param int    $scan_id Scan id.
	 * @return array{cost:int,passed:int,checked:int}
	 */
	private function collect( object $task, int $scan_id ): array {
		global $wpdb;
		$post_type = sanitize_key( (string) ( $task->data['post_type'] ?? '' ) );
		$after_id  = (int) ( $task->data['after_id'] ?? 0 );
		$scan      = $this->get_scan( $scan_id );
		$analyzers = array();
		foreach ( $scan ? $scan->modules : array() as $module ) {
			$scanner = $this->get_scanner( $module );
			if ( $scanner instanceof Content_Analyzer ) {
				$analyzers[] = $scanner;
			}
		}
		if ( '' === $post_type || empty( $analyzers ) ) {
			return array(
				'cost'    => 0,
				'passed'  => 0,
				'checked' => 0,
			);
		}

		// Keyset pagination keeps every page equally cheap on very large sites.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_status = 'publish' AND ID > %d ORDER BY ID ASC LIMIT %d",
				$post_type,
				$after_id,
				self::POSTS_PER_TASK
			)
		);

		foreach ( $ids as $id ) {
			$post = get_post( (int) $id );
			if ( ! $post ) {
				continue;
			}
			$parsed = Content_Parser::parse( (string) $post->post_content, (string) get_permalink( $post ) );
			foreach ( $analyzers as $analyzer ) {
				$findings = $analyzer->analyze_post( $post, $parsed, $scan_id );
				foreach ( $findings as $finding ) {
					Issues::report( $scan_id, $analyzer->get_id(), $finding );
				}
			}
			Url_Store::remove_stale_refs( (int) $post->ID, $scan_id );
			clean_post_cache( (int) $post->ID ); // Keep memory flat on large sites.
		}

		if ( count( $ids ) === self::POSTS_PER_TASK ) {
			$last = (int) end( $ids );
			Queue::push( $scan_id, self::COLLECTOR, 'collect', array( 'post_type' => $post_type, 'after_id' => $last ), 'collect:' . $post_type . ':' . $last, 20 );
		}

		return array(
			'cost'    => 0,
			'passed'  => 0,
			'checked' => 0,
		);
	}

	/**
	 * Add a task result to the scan statistics.
	 *
	 * @param array<string,mixed>              $stats   Stats (by reference).
	 * @param string                           $scanner Scanner id.
	 * @param array{cost:int,passed:int,checked:int} $result Result.
	 */
	private function accumulate( array &$stats, string $scanner, array $result ): void {
		$stats['requests'] = (int) ( $stats['requests'] ?? 0 ) + (int) $result['cost'];
		$stats['passed']   = (int) ( $stats['passed'] ?? 0 ) + (int) $result['passed'];
		$stats['checked']  = (int) ( $stats['checked'] ?? 0 ) + (int) $result['checked'];
		if ( self::COLLECTOR === $scanner ) {
			$stats['posts_batches'] = (int) ( $stats['posts_batches'] ?? 0 ) + 1;
			return;
		}
		$stats['scanners'][ $scanner ]['passed']  = (int) ( $stats['scanners'][ $scanner ]['passed'] ?? 0 ) + (int) $result['passed'];
		$stats['scanners'][ $scanner ]['checked'] = (int) ( $stats['scanners'][ $scanner ]['checked'] ?? 0 ) + (int) $result['checked'];
	}

	/**
	 * Persist progress.
	 *
	 * @param int                 $scan_id Scan id.
	 * @param array<string,int>   $counts  Queue counts.
	 * @param array<string,mixed> $stats   Stats.
	 */
	private function save_progress( int $scan_id, array $counts, array $stats ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			Database::table( 'scans' ),
			array(
				'total_tasks' => $counts['total'],
				'done_tasks'  => $counts['done'] + $counts['failed'],
				'stats'       => wp_json_encode( $stats ),
				'updated_at'  => Database::now(),
			),
			array(
				'id'     => $scan_id,
				'status' => 'running',
			)
		);
	}

	/**
	 * Complete a scan: let scanners resolve unseen issues, snapshot the score, notify.
	 *
	 * @param int                 $scan_id Scan id.
	 * @param array<string,mixed> $stats   Stats.
	 */
	private function finalize( int $scan_id, array $stats ): void {
		global $wpdb;
		$scan = $this->get_scan( $scan_id );
		if ( ! $scan ) {
			return;
		}

		$collector_failed = ! empty( Queue::failed_tasks( $scan_id, self::COLLECTOR ) );
		$stats['skipped_resolution'] = array();
		$stats['failed_tasks']       = 0;

		foreach ( $scan->modules as $module ) {
			$scanner = $this->get_scanner( $module );
			if ( ! $scanner ) {
				continue;
			}
			$failed                 = Queue::failed_tasks( $scan_id, $module );
			$stats['failed_tasks'] += count( $failed );
			$fatal                  = array_filter( $failed, static fn( $t ) => 'check' !== $t->task );
			// Never resolve issues on the basis of an incomplete pass.
			if ( ! empty( $fatal ) || ( $collector_failed && $scanner instanceof Content_Analyzer ) ) {
				$stats['skipped_resolution'][] = $module;
				Logger::event( sprintf( 'Scan #%d: %s had failed tasks; its existing issues were left unchanged.', $scan_id, $module ), 'warning' );
				continue;
			}
			try {
				$scanner->finalize( $scan_id );
			} catch ( \Throwable $e ) {
				$stats['skipped_resolution'][] = $module;
				Logger::event( sprintf( 'Scan #%d: finalize of %s failed: %s', $scan_id, $module, $e->getMessage() ), 'error' );
			}
		}

		$score             = Health_Score::calculate();
		$stats['summary']  = Issues::summary();
		$stats['by_scanner_active'] = Issues::active_by_category();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			Database::table( 'scans' ),
			array(
				'status'       => 'completed',
				'finished_at'  => Database::now(),
				'updated_at'   => Database::now(),
				'health_score' => $score['score'],
				'stats'        => wp_json_encode( $stats ),
			),
			array( 'id' => $scan_id )
		);
		Queue::purge( $scan_id );
		update_option( 'sitepulse_last_completed_scan', $scan_id, false );
		Logger::event( sprintf( 'Scan #%d completed. Health score %d.', $scan_id, $score['score'] ) );

		/**
		 * Fires after a scan completed.
		 *
		 * @param int                 $scan_id Scan id.
		 * @param array<string,mixed> $stats   Scan statistics.
		 */
		do_action( 'sitepulse_scan_completed', $scan_id, $stats );
	}

	/**
	 * Mark a scan failed.
	 *
	 * @param int    $scan_id Scan id.
	 * @param string $message Reason.
	 */
	private function fail_scan( int $scan_id, string $message ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			Database::table( 'scans' ),
			array(
				'status'        => 'failed',
				'finished_at'   => Database::now(),
				'updated_at'    => Database::now(),
				'error_message' => $message,
			),
			array( 'id' => $scan_id )
		);
		Queue::purge( $scan_id );
		Logger::event( sprintf( 'Scan #%d failed: %s', $scan_id, $message ), 'error' );
	}

	/**
	 * Progress data for the UI.
	 *
	 * @param object|null $scan Scan.
	 * @return array<string,mixed>|null
	 */
	public function progress( ?object $scan ): ?array {
		if ( ! $scan ) {
			return null;
		}
		$total   = (int) $scan->total_tasks;
		$done    = (int) $scan->done_tasks;
		$phase   = '';
		$pending = array();
		if ( 'running' === $scan->status ) {
			$counts  = Queue::counts( (int) $scan->id );
			$total   = $counts['total'];
			$done    = $counts['done'] + $counts['failed'];
			$pending = $this->pending_by_scanner( (int) $scan->id );
			$phase   = isset( $pending[ self::COLLECTOR ] ) ? __( 'Reading posts and pages', 'sitepulse-health-monitor' ) : ( empty( $pending ) ? __( 'Finishing', 'sitepulse-health-monitor' ) : __( 'Checking links, images and settings', 'sitepulse-health-monitor' ) );
		}
		$percent = $total > 0 ? (int) floor( $done / $total * 100 ) : 0;
		if ( 'running' === $scan->status ) {
			$percent = min( 99, $percent );
		} elseif ( 'completed' === $scan->status ) {
			$percent = 100;
		}
		return array(
			'id'           => (int) $scan->id,
			'status'       => (string) $scan->status,
			'trigger'      => (string) $scan->trigger_type,
			'modules'      => $scan->modules,
			'started_at'   => (string) $scan->started_at,
			'updated_at'   => (string) $scan->updated_at,
			'finished_at'  => $scan->finished_at ? (string) $scan->finished_at : null,
			'total'        => $total,
			'done'         => $done,
			'percent'      => $percent,
			'phase'        => $phase,
			'health_score' => null === $scan->health_score ? null : (int) $scan->health_score,
			'stats'        => $scan->stats,
			'error'        => $scan->error_message ? (string) $scan->error_message : null,
			'stalled'      => 'running' === $scan->status && strtotime( $scan->updated_at . ' UTC' ) < time() - 5 * MINUTE_IN_SECONDS,
		);
	}

	/**
	 * Pending task counts by scanner.
	 *
	 * @param int $scan_id Scan id.
	 * @return array<string,int>
	 */
	private function pending_by_scanner( int $scan_id ): array {
		global $wpdb;
		$table = Database::table( 'queue' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT scanner, COUNT(*) AS c FROM {$table} WHERE scan_id = %d AND status IN ('pending','processing') GROUP BY scanner", $scan_id ) );
		$out  = array();
		foreach ( (array) $rows as $row ) {
			$out[ $row->scanner ] = (int) $row->c;
		}
		return $out;
	}

	/**
	 * Re-verify a single issue.
	 *
	 * @param int $issue_id Issue id.
	 * @return array{result:string,message:string} result: resolved|present|unsupported|error.
	 */
	public function recheck_issue( int $issue_id ): array {
		$issue = Issues::get( $issue_id );
		if ( ! $issue ) {
			return array(
				'result'  => 'error',
				'message' => __( 'Issue not found.', 'sitepulse-health-monitor' ),
			);
		}
		$scanner = $this->get_scanner( (string) $issue->scanner );
		if ( ! $scanner ) {
			return array(
				'result'  => 'error',
				'message' => __( 'The scanner for this issue is not available.', 'sitepulse-health-monitor' ),
			);
		}
		try {
			$present = $scanner->recheck( $issue );
		} catch ( \Throwable $e ) {
			Logger::event( sprintf( 'Recheck of issue #%d failed: %s', $issue_id, $e->getMessage() ), 'error' );
			return array(
				'result'  => 'error',
				'message' => __( 'The recheck could not be completed. The issue was left unchanged.', 'sitepulse-health-monitor' ),
			);
		}
		if ( null === $present ) {
			return array(
				'result'  => 'unsupported',
				'message' => __( 'This issue can only be verified by running a full scan.', 'sitepulse-health-monitor' ),
			);
		}
		if ( false === $present ) {
			Issues::resolve( $issue_id, 'recheck' );
			return array(
				'result'  => 'resolved',
				'message' => __( 'Rechecked: the problem is no longer present. The issue was marked resolved.', 'sitepulse-health-monitor' ),
			);
		}
		Issues::mark_checked( $issue_id );
		return array(
			'result'  => 'present',
			'message' => __( 'Rechecked: the problem is still present.', 'sitepulse-health-monitor' ),
		);
	}

	/**
	 * Delete old scan rows, keeping the most recent ones.
	 *
	 * @param int $keep Scans to keep.
	 */
	public static function prune_history( int $keep = 100 ): void {
		global $wpdb;
		$table = Database::table( 'scans' );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$cutoff = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} ORDER BY id DESC LIMIT 1 OFFSET %d", $keep ) );
		if ( $cutoff ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE id <= %d AND status <> 'running'", $cutoff ) );
		}
		// phpcs:enable
	}
}
