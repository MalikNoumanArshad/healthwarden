<?php
/**
 * URL check classification.
 *
 * @package HealthWarden\Tests
 */

namespace HealthWarden\Tests;

use HealthWarden\Http_Checker;

/**
 * @covers \HealthWarden\Http_Checker
 */
class HttpCheckerTest extends TestCase {

	private function check( string $url ): array {
		return ( new Http_Checker( 5 ) )->check( $url );
	}

	public function test_ok(): void {
		$this->routes['https://example.com/ok'] = $this->response( 200 );
		$result                                 = $this->check( 'https://example.com/ok' );
		$this->assertSame( Http_Checker::OK, $result['state'] );
		$this->assertSame( 200, $result['http_code'] );
		$this->assertSame( 1, $result['requests'], 'A successful HEAD needs no GET.' );
	}

	public function test_404_is_confirmed_with_get(): void {
		$this->routes['https://example.com/gone'] = $this->response( 404 );
		$result                                   = $this->check( 'https://example.com/gone' );
		$this->assertSame( Http_Checker::BROKEN, $result['state'] );
		$this->assertSame( array( 'HEAD', 'GET' ), array_column( $this->requests, 0 ) );
	}

	public function test_head_not_allowed_falls_back_to_get(): void {
		$this->routes['https://example.com/nohead'] = static function ( $url, $args ) {
			return array(
				'headers'  => array(),
				'body'     => '',
				'response' => array( 'code' => 'HEAD' === $args['method'] ? 405 : 200 ),
				'cookies'  => array(),
				'filename' => null,
			);
		};
		$this->assertSame( Http_Checker::OK, $this->check( 'https://example.com/nohead' )['state'] );
	}

	public function test_redirect_is_followed_and_reported(): void {
		$this->routes['http://example.com/old'] = $this->response( 301, array( 'location' => 'https://example.com/new' ) );
		$this->routes['https://example.com/new'] = $this->response( 200 );
		$result                                  = $this->check( 'http://example.com/old' );
		$this->assertSame( Http_Checker::REDIRECT, $result['state'] );
		$this->assertSame( 'https://example.com/new', $result['final_url'] );
		$this->assertCount( 1, $result['redirects'] );
	}

	public function test_relative_redirect_to_404_is_broken(): void {
		$this->routes['https://example.com/a'] = $this->response( 302, array( 'location' => '/b' ) );
		$this->routes['https://example.com/b'] = $this->response( 404 );
		$this->assertSame( Http_Checker::BROKEN, $this->check( 'https://example.com/a' )['state'] );
	}

	public function test_redirect_into_private_network_is_not_followed(): void {
		$this->routes['https://example.com/r'] = $this->response( 302, array( 'location' => 'http://169.254.169.254/latest/meta-data/' ) );
		$result                                = $this->check( 'https://example.com/r' );
		$this->assertSame( Http_Checker::BLOCKED, $result['state'] );
		$this->assertSame( 0, $this->request_count( 'http://169.254.169.254/latest/meta-data/' ), 'The private address must never be requested.' );
	}

	public function test_redirect_loop_is_broken(): void {
		$this->routes['https://example.com/loop'] = $this->response( 302, array( 'location' => 'https://example.com/loop' ) );
		$result                                   = $this->check( 'https://example.com/loop' );
		$this->assertSame( Http_Checker::BROKEN, $result['state'] );
		$this->assertSame( 'healthwarden_too_many_redirects', $result['error_code'] );
	}

	/**
	 * @dataProvider code_states
	 */
	public function test_status_classification( int $code, string $state ): void {
		$this->routes['https://example.com/x'] = $this->response( $code );
		$this->assertSame( $state, $this->check( 'https://example.com/x' )['state'] );
	}

	public function code_states(): array {
		return array(
			'410 gone'       => array( 410, Http_Checker::BROKEN ),
			'403 forbidden'  => array( 403, Http_Checker::BLOCKED ),
			'401'            => array( 401, Http_Checker::BLOCKED ),
			'429 rate limit' => array( 429, Http_Checker::BLOCKED ),
			'999 linkedin'   => array( 999, Http_Checker::BLOCKED ),
			'500'            => array( 500, Http_Checker::TEMPORARY ),
			'503'            => array( 503, Http_Checker::TEMPORARY ),
			'400'            => array( 400, Http_Checker::BLOCKED ),
		);
	}

	public function test_timeout_is_temporary(): void {
		$this->routes['https://example.com/slow'] = new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 5001 milliseconds' );
		$this->assertSame( Http_Checker::TEMPORARY, $this->check( 'https://example.com/slow' )['state'] );
	}

	public function test_dns_failure_is_broken(): void {
		$result = $this->check( 'https://no-such-host.example/' );
		$this->assertSame( Http_Checker::BROKEN, $result['state'] );
		$this->assertSame( 'healthwarden_dns', $result['error_code'] );
		$this->assertSame( array(), $this->requests, 'No request is sent when DNS fails.' );
	}

	public function test_ssl_problem_is_inconclusive(): void {
		$this->routes['https://example.com/ssl'] = new \WP_Error( 'http_request_failed', 'cURL error 60: SSL certificate problem: certificate has expired' );
		$this->assertSame( Http_Checker::BLOCKED, $this->check( 'https://example.com/ssl' )['state'] );
	}

	public function test_private_address_is_never_requested(): void {
		$result = $this->check( 'http://192.168.1.1/admin' );
		$this->assertSame( Http_Checker::UNSAFE, $result['state'] );
		$this->assertSame( array(), $this->requests );
	}

	public function test_content_type_is_recorded(): void {
		$this->routes['https://example.com/img.png'] = $this->response( 200, array( 'content-type' => 'image/png' ) );
		$this->assertSame( 'image/png', $this->check( 'https://example.com/img.png' )['content_type'] );
	}
}
