<?php
/**
 * Reports, CSV export, notifications and scheduling.
 *
 * @package HealthWarden\Tests
 */

namespace HealthWarden\Tests;

use HealthWarden\Issues;
use HealthWarden\Notifications;
use HealthWarden\Reports;
use HealthWarden\Scheduler;
use HealthWarden\Settings;

/**
 * @covers \HealthWarden\Reports
 * @covers \HealthWarden\Notifications
 * @covers \HealthWarden\Scheduler
 */
class ReportsNotificationsTest extends TestCase {

	public function test_html_report_escapes_untrusted_data(): void {
		Issues::report(
			1,
			'links',
			array(
				'type'           => 'x',
				'severity'       => 'critical',
				'title'          => '<script>alert("title")</script>',
				'description'    => '<img src=x onerror=alert(1)>',
				'recommendation' => '"><svg onload=alert(2)>',
				'affected_url'   => 'javascript:alert(3)',
			)
		);
		$html = Reports::render_html( Reports::report_data() );
		$this->assertStringNotContainsString( '<script>alert', $html );
		$this->assertStringNotContainsString( '<img src=x', $html );
		$this->assertStringNotContainsString( '<svg onload', $html );
		$this->assertStringContainsString( '&lt;script&gt;', $html );
		$this->assertStringContainsString( 'Website configuration', $html );
		$this->assertStringNotContainsString( wp_normalize_path( ABSPATH ), wp_normalize_path( $html ), 'No server paths in reports.' );
	}

	public function test_csv_export_neutralises_formulas_and_includes_all_rows(): void {
		for ( $i = 0; $i < 3; $i++ ) {
			Issues::report( 1, 'links', array( 'type' => 'x', 'severity' => 'low', 'title' => '=HYPERLINK("http://evil",' . $i . ')', 'key' => (string) $i ) );
		}
		$stream = fopen( 'php://memory', 'w+' );
		$this->assertSame( 3, Reports::write_csv( $stream, array() ) );
		rewind( $stream );
		$rows = array();
		while ( false !== ( $row = fgetcsv( $stream, 0, ',', '"', '' ) ) ) {
			$rows[] = $row;
		}
		$this->assertCount( 4, $rows );
		$this->assertSame( 'Recommended action', $rows[0][8] );
		$this->assertStringStartsWith( "'=HYPERLINK", $rows[1][1] );
	}

	public function test_dashboard_data_without_scans(): void {
		$data = Reports::dashboard_data();
		$this->assertFalse( $data['has_scanned'] );
		$this->assertNull( $data['last_scan'] );
		$this->assertSame( 100, $data['score']['score'] );
		$this->assertCount( 8, $data['categories'] );
	}

	public function test_notifications_are_off_by_default(): void {
		Issues::report( 1, 'wordpress', array( 'type' => 'x', 'severity' => 'critical', 'title' => 'Bad' ) );
		do_action( 'healthwarden_scan_completed', 1, array() );
		$this->assertSame( array(), $GLOBALS['healthwarden_test_mails'] );
	}

	public function test_critical_alert_is_sent_once_per_unresolved_issue(): void {
		Settings::update( array( 'notify_enabled' => true, 'notify_email' => 'ops@example.test' ) );
		$id = Issues::report( 1, 'wordpress', array( 'type' => 'x', 'severity' => 'critical', 'title' => 'Bad thing' ) );
		Issues::report( 1, 'links', array( 'type' => 'y', 'severity' => 'high', 'title' => 'Not critical' ) );

		do_action( 'healthwarden_scan_completed', 1, array() );
		$this->assertCount( 1, $GLOBALS['healthwarden_test_mails'] );
		$mail = $GLOBALS['healthwarden_test_mails'][0];
		$this->assertSame( 'ops@example.test', $mail['to'] );
		$this->assertStringContainsString( 'Bad thing', $mail['message'] );
		$this->assertStringNotContainsString( 'Not critical', $mail['message'] );

		do_action( 'healthwarden_scan_completed', 2, array() );
		$this->assertCount( 1, $GLOBALS['healthwarden_test_mails'], 'No duplicate alert for the same unresolved issue.' );

		// Resolved, then detected again: alert again.
		Issues::set_status( array( $id ), 'resolved', 1 );
		Issues::report( 3, 'wordpress', array( 'type' => 'x', 'severity' => 'critical', 'title' => 'Bad thing' ) );
		do_action( 'healthwarden_scan_completed', 3, array() );
		$this->assertCount( 2, $GLOBALS['healthwarden_test_mails'] );
	}

	public function test_weekly_summary_and_scan_completion_emails(): void {
		$this->assertFalse( Notifications::send_weekly_summary(), 'Disabled by default.' );
		Settings::update( array( 'notify_enabled' => true, 'notify_weekly' => true, 'notify_critical' => false, 'notify_scan_complete' => true ) );
		$this->assertTrue( Notifications::send_weekly_summary() );
		$this->assertStringContainsString( 'Health score', $GLOBALS['healthwarden_test_mails'][0]['message'] );

		$scan = $this->run_scan( array( 'plugins' ) );
		$this->assertStringContainsString( 'scan complete', end( $GLOBALS['healthwarden_test_mails'] )['subject'] );
		$this->assertIsInt( $scan );
	}

	public function test_schedule_follows_settings(): void {
		Settings::update( array( 'schedule' => 'daily' ) );
		$event = wp_get_scheduled_event( Scheduler::HOOK_SCAN );
		$this->assertSame( 'daily', $event->schedule );
		$this->assertGreaterThan( time(), $event->timestamp );

		Settings::update( array( 'schedule' => 'weekly' ) );
		$this->assertSame( 'weekly', wp_get_scheduled_event( Scheduler::HOOK_SCAN )->schedule );

		Settings::update( array( 'schedule' => 'manual' ) );
		$this->assertFalse( wp_next_scheduled( Scheduler::HOOK_SCAN ) );

		Settings::update( array( 'notify_enabled' => true, 'notify_weekly' => true ) );
		$this->assertNotFalse( wp_next_scheduled( Scheduler::HOOK_WEEKLY ) );
		Settings::update( array( 'notify_weekly' => false ) );
		$this->assertFalse( wp_next_scheduled( Scheduler::HOOK_WEEKLY ) );
	}

	public function test_scheduled_scan_event_starts_and_processes_a_scan(): void {
		Settings::update( array( 'modules' => array( 'plugins' ) ) );
		Scheduler::run_scheduled_scan();
		$scans = \HealthWarden\Scanner::instance()->recent_scans( 1 );
		$this->assertSame( 'scheduled', $scans[0]->trigger_type );
		$this->assertSame( 'completed', $scans[0]->status );
	}

	public function test_processing_event_is_not_duplicated(): void {
		wp_clear_scheduled_hook( Scheduler::HOOK_PROCESS );
		Scheduler::schedule_processing( 0 );
		Scheduler::schedule_processing( 0 );
		Scheduler::schedule_processing( 30 );
		$count = 0;
		foreach ( _get_cron_array() as $hooks ) {
			$count += isset( $hooks[ Scheduler::HOOK_PROCESS ] ) ? count( $hooks[ Scheduler::HOOK_PROCESS ] ) : 0;
		}
		$this->assertSame( 1, $count );
		wp_clear_scheduled_hook( Scheduler::HOOK_PROCESS );
	}
}
