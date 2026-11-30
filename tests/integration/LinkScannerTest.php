<?php
/**
 * Broken link scanning end to end.
 *
 * @package HealthWarden\Tests
 */

namespace HealthWarden\Tests;

use HealthWarden\Issues;
use HealthWarden\Settings;

/**
 * @covers \HealthWarden\Scanners\Link_Scanner
 * @covers \HealthWarden\Scanners\Url_Scanner
 * @covers \HealthWarden\Scanner
 */
class LinkScannerTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		$this->routes['https://example.com/ok']      = $this->response( 200 );
		$this->routes['https://example.com/gone']    = $this->response( 404 );
		$this->routes['http://example.com/moved']    = $this->response( 301, array( 'location' => 'https://example.com/ok' ) );
		$this->routes['https://example.com/blocked'] = $this->response( 403 );
		$this->routes['https://example.com/down']    = $this->response( 503 );
		$this->routes['http://healthwarden.test/?p=987654'] = $this->response( 404 );
	}

	private function content(): string {
		return '<a href="https://example.com/ok">ok</a> <a href="https://example.com/gone">gone</a> <a href="http://example.com/moved">moved</a>'
			. ' <a href="https://example.com/blocked">blocked</a> <a href="https://example.com/down">down</a> <a href="/?p=987654">internal missing</a>'
			. ' <a href="http://10.0.0.1/router">router</a> <a href="htp://typo.example.com">typo</a> <a href="mailto:x@y.z">mail</a>';
	}

	public function test_detects_and_classifies_link_problems(): void {
		$post = $this->create_post( $this->content(), 'post', 'Links' );
		$this->run_scan( array( 'links' ) );

		$issues = $this->issues_by_type( 'links' );
		$this->assertCount( 2, $issues['broken_link'] );
		$this->assertCount( 1, $issues['redirected_link'] );
		$this->assertCount( 1, $issues['inconclusive_link'] );
		$this->assertCount( 1, $issues['unavailable_link'] );
		$this->assertCount( 1, $issues['private_link'] );
		$this->assertCount( 1, $issues['malformed_link'] );

		$by_url = array();
		foreach ( $issues['broken_link'] as $issue ) {
			$by_url[ $issue->affected_url ] = $issue;
		}
		$internal = $by_url['http://healthwarden.test/?p=987654'];
		$this->assertSame( 'high', $internal->severity, 'Broken internal links are high severity.' );
		$this->assertSame( 'medium', $by_url['https://example.com/gone']->severity );
		$this->assertSame( $post, (int) $internal->object_id, 'Source post is recorded.' );
		$this->assertSame( 404, $internal->details['http_code'] );
		$this->assertSame( 'internal missing', $internal->details['anchor'] );
		$this->assertNotEmpty( $internal->last_checked );
		$this->assertSame( 'info', $issues['inconclusive_link'][0]->severity, 'Blocked responses must not be reported as broken.' );
		$this->assertSame( 0, $this->request_count( 'http://10.0.0.1/router' ), 'Private addresses are never requested.' );
	}

	public function test_temporary_failure_is_retried_once_within_the_scan(): void {
		$this->create_post( '<a href="https://example.com/down">down</a>' );
		$this->run_scan( array( 'links' ) );
		$this->assertSame( 4, $this->request_count( 'https://example.com/down' ), 'HEAD+GET, then HEAD+GET again on the retry.' );
	}

	public function test_same_url_is_checked_once_and_reported_per_post(): void {
		$a = $this->create_post( '<a href="https://example.com/gone">a</a>' );
		$b = $this->create_post( '<a href="https://example.com/gone">b</a> <a href="https://example.com/gone">again</a>' );
		$this->run_scan( array( 'links' ) );

		$this->assertSame( 2, $this->request_count( 'https://example.com/gone' ), 'One check (HEAD + confirming GET) for all occurrences.' );
		$issues = $this->issues_by_type( 'links' )['broken_link'];
		$this->assertEqualsCanonicalizing( array( $a, $b ), array_map( static fn( $i ) => (int) $i->object_id, $issues ) );
	}

	public function test_cached_results_are_reused_by_the_next_scan(): void {
		$this->create_post( '<a href="https://example.com/ok">ok</a>' );
		$this->run_scan( array( 'links' ) );
		$this->requests = array();
		$this->run_scan( array( 'links' ) );
		$this->assertSame( 0, $this->request_count( 'https://example.com/ok' ) );
	}

	public function test_fixed_link_is_resolved_by_next_completed_scan(): void {
		$post = $this->create_post( '<a href="https://example.com/gone">gone</a>' );
		$this->run_scan( array( 'links' ) );
		$this->assertCount( 1, $this->issues_by_type( 'links' )['broken_link'] );

		wp_update_post(
			array(
				'ID'           => $post,
				'post_content' => '<a href="https://example.com/ok">fixed</a>',
			)
		);
		$this->run_scan( array( 'links' ) );

		$resolved = $this->issues_by_type( 'links', 'resolved' )['broken_link'];
		$this->assertCount( 1, $resolved );
		$this->assertSame( 'not_detected', $resolved[0]->resolution );
		$this->assertArrayNotHasKey( 'broken_link', $this->issues_by_type( 'links' ) );
	}

	public function test_cancelled_scan_does_not_resolve_issues(): void {
		$post = $this->create_post( '<a href="https://example.com/gone">gone</a>' );
		$this->run_scan( array( 'links' ) );
		wp_update_post(
			array(
				'ID'           => $post,
				'post_content' => 'no links',
			)
		);
		$scan_id = \HealthWarden\Scanner::instance()->start( 'manual', array( 'links' ) );
		\HealthWarden\Scanner::instance()->cancel( $scan_id );
		$this->assertCount( 1, $this->issues_by_type( 'links' )['broken_link'] );
	}

	public function test_failed_check_never_resolves_an_issue(): void {
		$this->create_post( '<a href="https://example.com/gone">gone</a>' );
		$this->run_scan( array( 'links' ) );
		\HealthWarden\Url_Store::reset_cache();

		// Every check now crashes inside HealthWarden (simulating an unexpected failure).
		$this->add_hook(
			'healthwarden_http_user_agent',
			static function () {
				throw new \RuntimeException( 'simulated failure' );
			}
		);
		$this->run_scan( array( 'links' ) );
		$this->assertCount( 1, $this->issues_by_type( 'links' )['broken_link'], 'The issue stays open when the URL could not be checked.' );
	}

	public function test_resolved_issue_reopens_and_ignored_issue_stays_ignored(): void {
		$this->create_post( '<a href="https://example.com/gone">gone</a> <a href="https://example.com/blocked">b</a>' );
		$this->run_scan( array( 'links' ) );
		$issues  = $this->issues_by_type( 'links' );
		$broken  = $issues['broken_link'][0];
		$blocked = $issues['inconclusive_link'][0];

		Issues::set_status( array( (int) $broken->id ), 'resolved', 1 );
		Issues::set_status( array( (int) $blocked->id ), 'ignored', 1 );
		\HealthWarden\Url_Store::reset_cache();
		$this->run_scan( array( 'links' ) );

		$this->assertSame( 'open', Issues::get( (int) $broken->id )->status, 'Still broken: re-opened.' );
		$this->assertSame( 'ignored', Issues::get( (int) $blocked->id )->status, 'Ignored issues stay ignored.' );
	}

	public function test_excluded_urls_are_not_requested_and_issues_are_ignored(): void {
		$this->create_post( '<a href="https://example.com/gone">gone</a>' );
		$this->run_scan( array( 'links' ) );
		Settings::update( array( 'excluded_urls' => 'example.com/gone' ) );
		$this->requests = array();
		$this->run_scan( array( 'links' ) );
		$this->assertSame( 0, $this->request_count( 'https://example.com/gone' ) );
		$this->assertCount( 1, $this->issues_by_type( 'links', 'ignored' )['broken_link'] );
	}

	public function test_disabling_external_checks_leaves_external_issues_untouched(): void {
		$this->create_post( '<a href="https://example.com/gone">gone</a>' );
		$this->run_scan( array( 'links' ) );
		Settings::update( array( 'check_external' => false ) );
		$this->requests = array();
		$this->run_scan( array( 'links' ) );
		$this->assertSame( array(), $this->requests );
		$this->assertCount( 1, $this->issues_by_type( 'links' )['broken_link'], 'Not verified, so not resolved.' );
	}

	public function test_recheck_resolves_only_when_verified(): void {
		$this->create_post( '<a href="https://example.com/gone">gone</a>' );
		$this->run_scan( array( 'links' ) );
		$issue = $this->issues_by_type( 'links' )['broken_link'][0];

		$result = \HealthWarden\Scanner::instance()->recheck_issue( (int) $issue->id );
		$this->assertSame( 'present', $result['result'] );
		$this->assertSame( 'open', Issues::get( (int) $issue->id )->status );

		$this->routes['https://example.com/gone'] = $this->response( 200 );
		$result                                   = \HealthWarden\Scanner::instance()->recheck_issue( (int) $issue->id );
		$this->assertSame( 'resolved', $result['result'] );
		$this->assertSame( 'recheck', Issues::get( (int) $issue->id )->resolution );
	}

	public function test_scan_only_reads_published_content_of_selected_types(): void {
		$draft = wp_insert_post(
			array(
				'post_status'  => 'draft',
				'post_title'   => 'Draft',
				'post_content' => '<a href="https://example.com/gone">x</a>',
			)
		);
		$this->posts[] = $draft;
		$this->create_post( '<a href="https://example.com/gone">x</a>', 'page' );
		Settings::update( array( 'post_types' => array( 'post' ) ) );
		$this->run_scan( array( 'links' ) );
		$this->assertSame( array(), $this->issues_by_type( 'links' ) );
	}

	public function test_empty_site_scan_completes(): void {
		$scan_id = $this->run_scan( array( 'links', 'images' ) );
		$scan    = \HealthWarden\Scanner::instance()->get_scan( $scan_id );
		$this->assertSame( 'completed', $scan->status );
		$this->assertSame( 100, (int) $scan->health_score );
	}
}
