<?php
/**
 * 404 monitoring and the 404 scanner.
 *
 * @package HealthWarden\Tests
 */

namespace HealthWarden\Tests;

use HealthWarden\Logger;
use HealthWarden\Not_Found_Monitor;
use HealthWarden\Settings;

/**
 * @covers \HealthWarden\Not_Found_Monitor
 * @covers \HealthWarden\Scanners\Not_Found_Scanner
 */
class NotFoundTest extends TestCase {

	private function rows(): array {
		return Logger::query( Logger::TYPE_404, array( 'per_page' => 100 ) )['rows'];
	}

	public function test_records_path_without_query_string_or_ip(): void {
		$this->assertTrue( Not_Found_Monitor::record( '/missing-page/?email=a@b.c&utm=1', 'https://google.com/search?q=secret' ) );
		$row = $this->rows()[0];
		$this->assertSame( '/missing-page/', $row->url );
		$this->assertSame( 'https://google.com/search', $row->referrer, 'Referrer query strings are dropped.' );
		global $wpdb;
		$columns = $wpdb->get_col( 'DESCRIBE ' . \HealthWarden\Database::table( 'logs' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertNotContains( 'ip', $columns );
	}

	public function test_optional_query_strings_never_keep_sensitive_parameters(): void {
		Settings::update( array( 'store_query_strings' => true ) );
		Not_Found_Monitor::record( '/old?page=2&token=abc&password=x&session_id=y', '' );
		$this->assertSame( '/old?page=2', $this->rows()[0]->url );
	}

	public function test_repeated_hits_are_aggregated_and_internal_referrers_flagged(): void {
		Not_Found_Monitor::record( '/gone', '' );
		Not_Found_Monitor::record( '/gone', home_url( '/blog/' ) );
		Not_Found_Monitor::record( '/gone', '' );
		$rows = $this->rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( 3, (int) $rows[0]->hits );
		$this->assertTrue( json_decode( $rows[0]->context, true )['internal_referrer'] );
	}

	public function test_row_cap_limits_new_entries(): void {
		Settings::update( array( 'max_404_rows' => 100 ) );
		for ( $i = 0; $i < 120; $i++ ) {
			Not_Found_Monitor::record( '/bot-probe-' . $i, '' );
		}
		$this->assertSame( 100, Logger::count( Logger::TYPE_404 ), 'The cached counter is incremented on every insert, so a burst cannot overshoot the cap.' );
		Not_Found_Monitor::record( '/bot-probe-1', '' );
		$rows = wp_list_pluck( Logger::query( Logger::TYPE_404, array( 'per_page' => 200 ) )['rows'], 'hits', 'url' );
		$this->assertSame( 2, (int) $rows['/bot-probe-1'], 'Existing entries are still counted when the log is full.' );
	}

	public function test_admin_rest_ajax_and_non_get_requests_are_not_logged(): void {
		global $wp_query;
		$wp_query->is_404 = true;
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$this->assertFalse( Not_Found_Monitor::should_log() );
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$this->assertTrue( Not_Found_Monitor::should_log() );
		$this->add_hook( 'wp_doing_ajax', '__return_true' );
		$this->assertFalse( Not_Found_Monitor::should_log() );
		$wp_query->is_404 = false;
	}

	public function test_scanner_reports_repeated_and_internal_404s_with_suggestion(): void {
		$page = $this->create_post( 'About', 'page', 'About our team' );
		wp_update_post(
			array(
				'ID'        => $page,
				'post_name' => 'about-our-team',
			)
		);
		Settings::update( array( 'threshold_404' => 3 ) );
		for ( $i = 0; $i < 3; $i++ ) {
			Not_Found_Monitor::record( '/old/about-our-team.html', '' );
		}
		Not_Found_Monitor::record( '/once-only', '' );
		$linker = $this->create_post( '<a href="/linked-from-blog">old link</a>', 'post', 'Linker' );
		Not_Found_Monitor::record( '/linked-from-blog', (string) get_permalink( $linker ) );

		$this->run_scan( array( 'not_found' ) );
		$issues = $this->issues_by_type( 'not_found' );
		$this->assertCount( 1, $issues['repeated_404'] );
		$this->assertCount( 1, $issues['broken_internal_404'] );
		$this->assertSame( 'medium', $issues['broken_internal_404'][0]->severity );
		$this->assertSame( $page, $issues['repeated_404'][0]->details['suggestion']['id'] );
		$this->assertStringContainsString( 'does not create redirects', $issues['repeated_404'][0]->recommendation );
	}

	public function test_recheck_resolves_when_url_works_again(): void {
		Settings::update( array( 'threshold_404' => 1 ) );
		Not_Found_Monitor::record( '/restored', '' );
		$this->run_scan( array( 'not_found' ) );
		$issue = $this->issues_by_type( 'not_found' )['repeated_404'][0];

		$this->routes['http://healthwarden.test/restored'] = $this->response( 404 );
		$this->assertSame( 'present', \HealthWarden\Scanner::instance()->recheck_issue( (int) $issue->id )['result'] );

		$this->routes['http://healthwarden.test/restored'] = $this->response( 200 );
		$this->assertSame( 'resolved', \HealthWarden\Scanner::instance()->recheck_issue( (int) $issue->id )['result'] );
		$this->assertSame( 0, Logger::count( Logger::TYPE_404 ) );
	}

	public function test_retention_prunes_old_entries(): void {
		global $wpdb;
		Not_Found_Monitor::record( '/old-entry', '' );
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . \HealthWarden\Database::table( 'logs' ) . ' SET last_seen = %s', gmdate( 'Y-m-d H:i:s', time() - 40 * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB
		Not_Found_Monitor::record( '/new-entry', '' );
		\HealthWarden\Scheduler::run_maintenance();
		$this->assertSame( array( '/new-entry' ), wp_list_pluck( $this->rows(), 'url' ) );
	}
}
