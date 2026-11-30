<?php
/**
 * SSRF protection, redaction and URL cleaning.
 *
 * @package HealthWarden\Tests
 */

namespace HealthWarden\Tests;

use HealthWarden\Security;

/**
 * @covers \HealthWarden\Security
 */
class SecurityTest extends TestCase {

	/**
	 * @dataProvider private_ips
	 */
	public function test_private_and_reserved_ips_are_not_public( string $ip ): void {
		$this->assertFalse( Security::is_public_ip( $ip ), $ip );
	}

	public function private_ips(): array {
		return array_map(
			static fn( $ip ) => array( $ip ),
			array( '127.0.0.1', '10.0.0.5', '172.16.3.4', '192.168.1.1', '169.254.169.254', '0.0.0.0', '100.64.1.1', '198.18.0.1', '::1', '::', 'fc00::1', 'fd12:3456::1', 'fe80::1', '::ffff:127.0.0.1', '::ffff:10.0.0.1', '224.0.0.1', '255.255.255.255' )
		);
	}

	public function test_public_ips(): void {
		$this->assertTrue( Security::is_public_ip( '93.184.216.34' ) );
		$this->assertTrue( Security::is_public_ip( '2606:2800:220:1:248:1893:25c8:1946' ) );
	}

	/**
	 * @dataProvider unsafe_urls
	 */
	public function test_unsafe_urls_are_rejected( string $url, string $code ): void {
		$result = Security::validate_request_url( $url );
		$this->assertWPError( $result, $url );
		$this->assertSame( $code, $result->get_error_code(), $url );
	}

	public function unsafe_urls(): array {
		return array(
			'loopback ip'      => array( 'http://127.0.0.1/', 'healthwarden_unsafe' ),
			'metadata service' => array( 'http://169.254.169.254/latest/meta-data/', 'healthwarden_unsafe' ),
			'private ip'       => array( 'http://10.1.2.3/admin', 'healthwarden_unsafe' ),
			'ipv6 loopback'    => array( 'http://[::1]/', 'healthwarden_unsafe' ),
			'localhost'        => array( 'http://localhost/', 'healthwarden_unsafe' ),
			'dot local'        => array( 'http://printer.local/', 'healthwarden_unsafe' ),
			'single label'     => array( 'http://intranet/', 'healthwarden_unsafe' ),
			'credentials'      => array( 'https://user:pass@example.com/', 'healthwarden_unsafe' ),
			'ssh port'         => array( 'http://example.com:22/', 'healthwarden_unsafe' ),
			'redis port'       => array( 'http://example.com:6379/', 'healthwarden_unsafe' ),
			'ftp scheme'       => array( 'ftp://example.com/file', 'healthwarden_malformed' ),
			'file scheme'      => array( 'file:///etc/passwd', 'healthwarden_malformed' ),
			'gopher'           => array( 'gopher://example.com/', 'healthwarden_malformed' ),
			'no host'          => array( 'http:///path', 'healthwarden_malformed' ),
			'dns failure'      => array( 'https://no-such-host.example/', 'healthwarden_dns' ),
		);
	}

	public function test_hostname_resolving_to_private_ip_is_rejected(): void {
		$this->add_hook( 'healthwarden_pre_resolve_host', static fn( $pre, $host ) => 'rebind.example.com' === $host ? array( '93.184.216.34', '192.168.0.10' ) : $pre, 20, 2 );
		$result = Security::validate_request_url( 'https://rebind.example.com/' );
		$this->assertWPError( $result );
		$this->assertSame( 'healthwarden_unsafe', $result->get_error_code() );
	}

	public function test_public_url_returns_pinned_ip(): void {
		$result = Security::validate_request_url( 'https://example.com/page' );
		$this->assertIsArray( $result );
		$this->assertSame( '93.184.216.34', $result['ip'] );
		$this->assertSame( 443, $result['port'] );
	}

	public function test_own_site_is_allowed_even_if_private(): void {
		$result = Security::validate_request_url( home_url( '/some-page/' ) );
		$this->assertIsArray( $result );
		$this->assertSame( '', $result['ip'], 'Internal URLs are not pinned (the site may live on a private network).' );
	}

	public function test_redact_removes_secrets(): void {
		$text = 'Login failed for password=hunter2&token=abc123 user bob@example.com Authorization: Bearer eyJhbGciOiJIUzI1NiJ9.payload.sig key: 0123456789abcdef0123456789abcdef0123456789abcdef';
		$out  = Security::redact( $text );
		$this->assertStringNotContainsString( 'hunter2', $out );
		$this->assertStringNotContainsString( 'abc123', $out );
		$this->assertStringNotContainsString( 'bob@example.com', $out );
		$this->assertStringNotContainsString( 'eyJhbGciOiJIUzI1NiJ9', $out );
		$this->assertStringNotContainsString( '0123456789abcdef0123456789abcdef', $out );
	}

	public function test_strip_paths_hides_server_paths(): void {
		$message = 'Error in ' . WP_CONTENT_DIR . '/plugins/foo/foo.php on line 3 (' . ABSPATH . 'wp-includes/load.php)';
		$out     = Security::strip_paths( $message );
		$this->assertStringNotContainsString( wp_normalize_path( ABSPATH ), wp_normalize_path( $out ) );
		$this->assertStringContainsString( 'wp-content/plugins/foo/foo.php', $out );
	}

	public function test_clean_url_drops_query_by_default_and_filters_sensitive_params(): void {
		$this->assertSame( '/missing', Security::clean_url( '/missing?token=1&page=2#frag' ) );
		$this->assertSame( '/missing?page=2', Security::clean_url( '/missing?token=1&page=2&email=a@b.c&reset_key=x', true ) );
	}

	/**
	 * Assert WP_Error.
	 *
	 * @param mixed  $value   Value.
	 * @param string $message Message.
	 */
	private function assertWPError( $value, string $message = '' ): void {
		$this->assertInstanceOf( \WP_Error::class, $value, $message );
	}
}
