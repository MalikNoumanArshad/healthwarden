<?php
/**
 * Queue, batching, overlap protection, resume and large sites.
 *
 * @package HealthWarden\Tests
 */

namespace HealthWarden\Tests;

use HealthWarden\Database;
use HealthWarden\Lock;
use HealthWarden\Queue;
use HealthWarden\Scanner;
use HealthWarden\Settings;

/**
 * @covers \HealthWarden\Scanner
 * @covers \HealthWarden\Queue
 * @covers \HealthWarden\Lock
 */
class ScanEngineTest extends TestCase {

	public function test_queue_deduplicates_and_orders_by_priority(): void {
		$this->assertTrue( Queue::push( 1, 'links', 'check', array( 'url_id' => 5 ), 'url:5', 40 ) );
		$this->assertFalse( Queue::push( 1, 'links', 'check', array( 'url_id' => 5 ), 'url:5', 40 ), 'Duplicate ignored.' );
		Queue::push( 1, 'plugins', 'run_checks', array(), 'run', 10 );
		$this->assertSame( 'plugins', Queue::claim( 1 )->scanner );
		$this->assertSame( 'links', Queue::claim( 1 )->scanner );
		$this->assertNull( Queue::claim( 1 ) );
	}

	public function test_failed_task_is_retried_then_marked_failed(): void {
		Queue::push( 7, 'links', 'check', array(), 'x' );
		for ( $i = 1; $i <= Queue::MAX_ATTEMPTS; $i++ ) {
			$task = Queue::claim( 7 );
			$this->assertNotNull( $task, "Attempt $i" );
			Queue::fail( $task, 0 );
		}
		$this->assertNull( Queue::claim( 7 ) );
		$this->assertSame( 1, Queue::counts( 7 )['failed'] );
	}

	public function test_abandoned_task_is_resumed_after_lease_expires(): void {
		global $wpdb;
		Queue::push( 9, 'links', 'check', array(), 'y' );
		$task = Queue::claim( 9 );
		$this->assertNull( Queue::claim( 9 ), 'Claimed tasks are not handed out twice.' );
		// Simulate a worker that died mid-task (PHP timeout).
		$wpdb->update( Database::table( 'queue' ), array( 'locked_until' => Database::now( -10 ) ), array( 'id' => $task->id ) ); // phpcs:ignore WordPress.DB
		$this->assertSame( 1, Queue::release_stale( 9 ) );
		$this->assertSame( (int) $task->id, (int) Queue::claim( 9 )->id );
	}

	public function test_overlapping_scans_are_rejected(): void {
		$first  = Scanner::instance()->start( 'manual', array( 'plugins' ) );
		$second = Scanner::instance()->start( 'scheduled', array( 'plugins' ) );
		$this->assertIsInt( $first );
		$this->assertInstanceOf( \WP_Error::class, $second );
		$this->assertSame( 'healthwarden_scan_running', $second->get_error_code() );
		Scanner::instance()->cancel( $first );
	}

	public function test_scan_with_no_modules_is_rejected(): void {
		$result = Scanner::instance()->start( 'manual', array( 'nonexistent' ) );
		$this->assertInstanceOf( \WP_Error::class, $result );
	}

	public function test_concurrent_batch_is_refused_while_lock_is_held(): void {
		$scan = Scanner::instance()->start( 'manual', array( 'plugins' ) );
		$lock = new Lock( 'batch', 60 );
		$this->assertTrue( $lock->acquire() );
		$this->assertSame( 'busy', Scanner::instance()->process_batch( 5 )['state'] );
		$lock->release();
		$this->assertSame( 'completed', Scanner::instance()->process_batch( 5 )['state'] );
		$this->assertSame( 'completed', Scanner::instance()->get_scan( $scan )->status );
	}

	public function test_expired_lock_is_taken_over(): void {
		update_option( 'healthwarden_lock_batch', ( time() - 5 ) . '|stale', false );
		$lock = new Lock( 'batch', 60 );
		$this->assertTrue( $lock->acquire() );
		$lock->release();
		$this->assertFalse( Lock::is_held( 'batch' ) );
	}

	public function test_batch_respects_max_urls_per_batch(): void {
		Settings::update( array( 'batch_size' => 3 ) );
		$html = '';
		for ( $i = 0; $i < 10; $i++ ) {
			$url                  = 'https://example.com/page-' . $i;
			$this->routes[ $url ] = $this->response( 200 );
			$html                .= '<a href="' . $url . '">' . $i . '</a>';
		}
		$this->create_post( $html );
		Scanner::instance()->start( 'manual', array( 'links' ) );
		Scanner::instance()->process_batch( 30 ); // Collects the post and starts checking.
		$this->assertLessThanOrEqual( 3, count( $this->requests ) );
		$batches = 1;
		do {
			++$batches;
			$status = Scanner::instance()->process_batch( 30 )['scan']['status'] ?? '';
		} while ( 'running' === $status );
		$this->assertGreaterThanOrEqual( 4, $batches, '10 URLs at 3 per batch need several batches.' );
	}

	public function test_scan_progress_is_saved_and_survives_between_requests(): void {
		Settings::update( array( 'batch_size' => 1 ) );
		$this->routes['https://example.com/a'] = $this->response( 200 );
		$this->routes['https://example.com/b'] = $this->response( 200 );
		$this->create_post( '<a href="https://example.com/a">a</a><a href="https://example.com/b">b</a>' );
		$id = Scanner::instance()->start( 'manual', array( 'links' ) );
		Scanner::instance()->process_batch( 30 );
		$progress = Scanner::instance()->progress( Scanner::instance()->get_scan( $id ) );
		$this->assertSame( 'running', $progress['status'] );
		$this->assertGreaterThan( 0, $progress['done'] );
		$this->assertLessThan( 100, $progress['percent'] );
	}

	public function test_scan_completes_without_wp_cron(): void {
		$this->routes['https://example.com/a'] = $this->response( 404 );
		$this->create_post( '<a href="https://example.com/a">a</a>' );
		// No cron event is ever executed in this test: only explicit batch calls (browser/CLI path).
		$id = $this->run_scan( array( 'links', 'plugins', 'themes' ) );
		$this->assertFalse( wp_doing_cron(), 'Processed without WP-Cron.' );
		$this->assertSame( 'completed', Scanner::instance()->get_scan( $id )->status );
		$this->assertCount( 1, $this->issues_by_type( 'links' )['broken_link'] );
	}

	public function test_stale_scan_is_failed_after_48_hours(): void {
		global $wpdb;
		$id = Scanner::instance()->start( 'manual', array( 'plugins' ) );
		$wpdb->update( Database::table( 'scans' ), array( 'started_at' => Database::now( -3 * DAY_IN_SECONDS ) ), array( 'id' => $id ) ); // phpcs:ignore WordPress.DB
		$this->assertSame( 'failed', Scanner::instance()->process_batch( 5 )['state'] );
		$this->assertSame( 0, Queue::counts( $id )['total'] );
	}

	public function test_large_site_is_processed_in_bounded_batches(): void {
		global $wpdb;
		$this->routes['https://shared.example.com/'] = $this->response( 200 );
		Settings::update( array( 'batch_size' => 50 ) );

		// 3,000 posts inserted directly for speed; each links to a shared URL and a unique internal URL.
		$now   = current_time( 'mysql', true );
		$total = 3000;
		$first = 0;
		for ( $i = 0; $i < $total; $i++ ) {
			$wpdb->insert( // phpcs:ignore WordPress.DB
				$wpdb->posts,
				array(
					'post_author'       => 1,
					'post_title'        => 'Bulk ' . $i,
					'post_name'         => 'bulk-' . $i,
					'post_content'      => '<a href="https://shared.example.com/">shared</a> <a href="/?p=' . ( 900000 + $i ) . '">old</a>',
					'post_status'       => 'publish',
					'post_type'         => 'post',
					'post_date'         => $now,
					'post_date_gmt'     => $now,
					'post_modified'     => $now,
					'post_modified_gmt' => $now,
					'post_excerpt'      => '',
					'to_ping'           => '',
					'pinged'            => '',
					'post_content_filtered' => '',
				)
			);
			$first = $first ?: (int) $wpdb->insert_id;
		}
		$ids = range( $first, $first + $total - 1 );
		// Internal URLs: every 10th is missing.
		$this->add_hook(
			'pre_http_request',
			function ( $pre, $args, $url ) {
				if ( preg_match( '#^http://healthwarden\.test/\?p=(\d+)$#', $url, $m ) ) {
					return $this->response( 0 === (int) $m[1] % 10 ? 404 : 200 );
				}
				return $pre;
			},
			5,
			3
		);

		try {
			$id         = Scanner::instance()->start( 'manual', array( 'links' ) );
			$max_batch  = 0.0;
			$batches    = 0;
			$peak_start = memory_get_peak_usage();
			do {
				$t0     = microtime( true );
				$result = Scanner::instance()->process_batch( 15 );
				$max_batch = max( $max_batch, microtime( true ) - $t0 );
				++$batches;
			} while ( 'running' === ( $result['scan']['status'] ?? '' ) && $batches < 2000 );

			$scan = Scanner::instance()->get_scan( $id );
			$this->assertSame( 'completed', $scan->status );
			$this->assertGreaterThan( 50, $batches, 'Work was split into many short batches.' );
			$this->assertLessThan( 20, $max_batch, 'No batch ran longer than its time budget.' );
			$this->assertSame( 1, $this->request_count( 'https://shared.example.com/' ), 'A URL used in 3,000 posts is requested once (one successful HEAD).' );
			$broken = \HealthWarden\Issues::query(
				array(
					'scanner'  => 'links',
					'status'   => 'active',
					'per_page' => 1,
				)
			)['total'];
			$this->assertSame( 300, $broken, 'Every 10th internal link is broken.' );
			$this->assertLessThan( 64 * MB_IN_BYTES, memory_get_peak_usage() - $peak_start + 1, 'Memory stays bounded.' );
		} finally {
			foreach ( array_chunk( $ids, 500 ) as $chunk ) {
				$wpdb->query( 'DELETE FROM ' . $wpdb->posts . ' WHERE ID IN (' . implode( ',', array_map( 'intval', $chunk ) ) . ')' ); // phpcs:ignore WordPress.DB
			}
		}
	}
}
