<?php
/**
 * Issue repository, lifecycle and health score.
 *
 * @package HealthWarden\Tests
 */

namespace HealthWarden\Tests;

use HealthWarden\Health_Score;
use HealthWarden\Issues;

/**
 * @covers \HealthWarden\Issues
 * @covers \HealthWarden\Health_Score
 */
class IssuesTest extends TestCase {

	private function finding( string $severity = 'high', string $key = 'a', array $extra = array() ): array {
		return array_merge(
			array(
				'type'           => 'test_issue',
				'severity'       => $severity,
				'title'          => 'Test ' . $key,
				'description'    => 'Description',
				'recommendation' => 'Do something',
				'key'            => $key,
				'affected_url'   => 'https://example.com/' . $key,
			),
			$extra
		);
	}

	public function test_report_creates_then_updates_same_issue(): void {
		$id1 = Issues::report( 1, 'links', $this->finding( 'high', 'a' ) );
		$id2 = Issues::report( 2, 'links', $this->finding( 'medium', 'a' ) );
		$this->assertSame( $id1, $id2 );
		$issue = Issues::get( $id1 );
		$this->assertSame( 'medium', $issue->severity );
		$this->assertSame( 2, (int) $issue->last_scan_id );
		$this->assertSame( 'open', $issue->status );
	}

	public function test_fingerprint_is_stable_when_type_changes_but_fingerprint_type_is_shared(): void {
		$a = Issues::report( 1, 'links', $this->finding( 'low', 'u', array( 'type' => 'unavailable_link', 'fingerprint_type' => 'link_url' ) ) );
		$b = Issues::report( 2, 'links', $this->finding( 'medium', 'u', array( 'type' => 'broken_link', 'fingerprint_type' => 'link_url' ) ) );
		$this->assertSame( $a, $b );
		$this->assertSame( 'broken_link', Issues::get( $a )->issue_type );
	}

	public function test_manual_status_changes_and_validation(): void {
		$id = Issues::report( 1, 'links', $this->finding() );
		$this->assertSame( 1, Issues::set_status( array( $id ), 'in_progress', 1 ) );
		$this->assertSame( 'in_progress', Issues::get( $id )->status );
		$this->assertSame( 0, Issues::set_status( array( $id ), 'deleted', 1 ), 'Unknown statuses are rejected.' );
		Issues::set_status( array( $id ), 'resolved', 1 );
		$issue = Issues::get( $id );
		$this->assertSame( 'manual', $issue->resolution );
		$this->assertNotEmpty( $issue->resolved_at );
		$this->assertSame( 1, (int) $issue->status_changed_by );
		Issues::set_status( array( $id ), 'open', 1 );
		$this->assertNull( Issues::get( $id )->resolved_at );
	}

	public function test_resolve_unseen_only_touches_active_issues_of_that_scanner(): void {
		$seen    = Issues::report( 5, 'links', $this->finding( 'high', 'seen' ) );
		$unseen  = Issues::report( 4, 'links', $this->finding( 'high', 'unseen' ) );
		$ignored = Issues::report( 4, 'links', $this->finding( 'high', 'ignored' ) );
		$other   = Issues::report( 4, 'images', $this->finding( 'high', 'other' ) );
		Issues::set_status( array( $ignored ), 'ignored', 1 );

		$this->assertSame( 1, Issues::resolve_unseen( 'links', 5 ) );
		$this->assertSame( 'open', Issues::get( $seen )->status );
		$this->assertSame( 'resolved', Issues::get( $unseen )->status );
		$this->assertSame( 'ignored', Issues::get( $ignored )->status );
		$this->assertSame( 'open', Issues::get( $other )->status );
	}

	public function test_query_search_filter_sort_and_paginate(): void {
		for ( $i = 0; $i < 25; $i++ ) {
			Issues::report( 1, 0 === $i % 2 ? 'links' : 'images', $this->finding( 0 === $i % 5 ? 'critical' : 'low', 'k' . $i ) );
		}
		$page1 = Issues::query( array( 'per_page' => 10, 'page' => 1 ) );
		$page3 = Issues::query( array( 'per_page' => 10, 'page' => 3 ) );
		$this->assertSame( 25, $page1['total'] );
		$this->assertCount( 10, $page1['rows'] );
		$this->assertCount( 5, $page3['rows'] );
		$this->assertSame( 'critical', $page1['rows'][0]->severity, 'Default sort: most severe first.' );
		$this->assertSame( 13, Issues::query( array( 'scanner' => 'links' ) )['total'] );
		$this->assertSame( 5, Issues::query( array( 'severity' => 'critical' ) )['total'] );
		$this->assertSame( 1, Issues::query( array( 'search' => 'Test k17' ) )['total'] );
		$asc = Issues::query( array( 'orderby' => 'title', 'order' => 'asc', 'per_page' => 1 ) );
		$this->assertSame( 'Test k0', $asc['rows'][0]->title );
		// SQL injection attempts in sort parameters are ignored.
		$evil = Issues::query( array( 'orderby' => 'title; DROP TABLE wp_users', 'order' => 'asc; --' ) );
		$this->assertSame( 25, $evil['total'] );
	}

	public function test_search_input_is_treated_as_data(): void {
		Issues::report( 1, 'links', $this->finding( 'low', 'x' ) );
		$this->assertSame( 0, Issues::query( array( 'search' => "' OR 1=1 --" ) )['total'] );
		$this->assertSame( 0, Issues::query( array( 'search' => '%' ) )['total'], 'LIKE wildcards are escaped.' );
	}

	public function test_health_score_is_transparent_and_capped(): void {
		$score = Health_Score::calculate(
			array(
				'links'       => array( 'high' => 5 ),      // 50 → capped at 30.
				'plugins'     => array( 'medium' => 2 ),    // 6.
				'images'      => array( 'info' => 100 ),    // 0.
				'performance' => array( 'low' => 3 ),       // 3.
			)
		);
		$this->assertSame( 61, $score['score'] );
		$this->assertTrue( $score['deductions']['links']['capped'] );
		$this->assertSame( 30.0, (float) $score['deductions']['links']['applied'] );
		$this->assertSame( 0.0, (float) $score['deductions']['images']['applied'] );
		$this->assertSame( 'poor', $score['grade'] );
	}

	public function test_score_ignores_resolved_and_ignored_issues(): void {
		$a = Issues::report( 1, 'links', $this->finding( 'critical', 'a' ) );
		$b = Issues::report( 1, 'images', $this->finding( 'critical', 'b' ) );
		$this->assertSame( 50, Health_Score::calculate()['score'] );
		Issues::set_status( array( $a ), 'ignored', 1 );
		Issues::set_status( array( $b ), 'resolved', 1 );
		$this->assertSame( 100, Health_Score::calculate()['score'] );
	}

	public function test_score_never_negative(): void {
		$counts = array();
		foreach ( array_keys( Issues::category_labels() ) as $cat ) {
			$counts[ $cat ] = array( 'critical' => 10 );
		}
		$this->assertSame( 0, Health_Score::calculate( $counts )['score'] );
	}
}
