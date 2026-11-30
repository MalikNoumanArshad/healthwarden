<?php
/**
 * Regression tests for the findings of the pre-release security review
 * (see docs/security-review.md, finding ids in brackets).
 *
 * @package HealthWarden\Tests
 */

namespace HealthWarden\Tests;

use HealthWarden\Http_Checker;
use HealthWarden\Logger;
use HealthWarden\Not_Found_Monitor;
use HealthWarden\Reports;
use HealthWarden\Security;
use HealthWarden\Settings;

/**
 * @covers \HealthWarden\Security
 * @covers \HealthWarden\Http_Checker
 * @covers \HealthWarden\Not_Found_Monitor
 */
class SecurityReviewTest extends TestCase {

	/** [C1] Other ports on the site's own host are not reachable through the internal shortcut. */
	public function test_internal_host_on_other_port_is_refused(): void {
		foreach ( array( 'http://healthwarden.test:6379/', 'http://healthwarden.test:9200/_cat', 'http://healthwarden.test:2375/containers/json' ) as $url ) {
			$result = Security::validate_request_url( $url );
			$this->assertInstanceOf( \WP_Error::class, $result, $url );
		}
		$this->assertIsArray( Security::validate_request_url( 'http://healthwarden.test/page/' ) );
		$this->assertIsArray( Security::validate_request_url( 'https://healthwarden.test/page/' ), 'http ↔ https on default ports is still the site itself.' );
	}

	/** [C1] An external page cannot redirect the checker into a service on the site's host. */
	public function test_external_redirect_into_internal_port_is_not_followed(): void {
		$this->routes['https://example.com/r'] = $this->response( 302, array( 'location' => 'http://healthwarden.test:6379/' ) );
		$result                                = ( new Http_Checker( 5 ) )->check( 'https://example.com/r' );
		$this->assertSame( Http_Checker::BLOCKED, $result['state'] );
		$this->assertSame( 0, $this->request_count( 'http://healthwarden.test:6379/' ) );
	}

	/** [S2] IPv4 addresses embedded in IPv6 are checked as IPv4. */
	public function test_ipv6_encodings_of_private_ipv4_are_not_public(): void {
		foreach ( array( '::ffff:7f00:1', '::ffff:a9fe:a9fe', '::7f00:1', '64:ff9b::a9fe:a9fe', '2002:7f00:1::', '2002:c0a8:101::1', '::ffff:10.0.0.1' ) as $ip ) {
			$this->assertFalse( Security::is_public_ip( $ip ), $ip );
		}
		$this->assertTrue( Security::is_public_ip( '64:ff9b::5db8:d822' ), 'NAT64 of a public IPv4 is public.' );
		$this->assertSame( '127.0.0.1', Security::embedded_ipv4( '::ffff:7f00:1' ) );
	}

	/** [S3a] Without cURL (no DNS pinning) external URLs are not requested. */
	public function test_external_checks_require_dns_pinning(): void {
		$this->add_hook( 'healthwarden_can_pin_dns', '__return_false' );
		$this->routes['https://example.com/x']   = $this->response( 200 );
		$this->routes['http://healthwarden.test/x'] = $this->response( 200 );
		$external                                = ( new Http_Checker( 5 ) )->check( 'https://example.com/x' );
		$this->assertSame( Http_Checker::BLOCKED, $external['state'] );
		$this->assertSame( 'healthwarden_no_curl', $external['error_code'] );
		$this->assertSame( 0, $this->request_count( 'https://example.com/x' ) );
		$this->assertSame( Http_Checker::OK, ( new Http_Checker( 5 ) )->check( 'http://healthwarden.test/x' )['state'], 'Internal URLs need no pinning.' );
	}

	/** [S3b] The request goes to the normalised host that was validated and pinned. */
	public function test_trailing_dot_host_is_normalised_before_requesting(): void {
		$this->routes['https://example.com/dot'] = $this->response( 200 );
		$result                                  = ( new Http_Checker( 5 ) )->check( 'https://example.com./dot' );
		$this->assertSame( Http_Checker::OK, $result['state'] );
		$this->assertSame( 1, $this->request_count( 'https://example.com/dot' ) );
	}

	/** Port 8443 links are checked instead of being misreported as unsafe. */
	public function test_port_8443_is_checked(): void {
		$this->routes['https://example.com:8443/app'] = $this->response( 200 );
		$this->assertSame( Http_Checker::OK, ( new Http_Checker( 5 ) )->check( 'https://example.com:8443/app' )['state'] );
	}

	/** [C6] A check never runs past its overall deadline, however long the redirect chain. */
	public function test_redirect_chain_respects_overall_deadline(): void {
		$slow_redirect = function ( $next ) {
			return function () use ( $next ) {
				usleep( 5600000 ); // 5.6 s per hop; the budget for timeout 5 is 10 s.
				return $this->response( 302, array( 'location' => $next ) );
			};
		};
		$this->routes['https://example.com/hop1'] = $slow_redirect( 'https://example.com/hop2' );
		$this->routes['https://example.com/hop2'] = $slow_redirect( 'https://example.com/hop3' );
		$this->routes['https://example.com/hop3'] = $this->response( 200 );
		$this->assertSame( 10, Http_Checker::total_budget( 5 ) );
		$result = ( new Http_Checker( 5 ) )->check( 'https://example.com/hop1' );
		$this->assertSame( Http_Checker::TEMPORARY, $result['state'] );
		$this->assertSame( 'healthwarden_deadline', $result['error_code'] );
		$this->assertSame( 0, $this->request_count( 'https://example.com/hop3' ) );
	}

	/** [C3] A forged Referer does not turn a visitor's 404 into a "your site links here" issue. */
	public function test_spoofed_internal_referrer_is_not_trusted(): void {
		Settings::update( array( 'threshold_404' => 5 ) );
		Not_Found_Monitor::record( '/Site-hacked-call-evil-support', home_url( '/' ) );
		$this->run_scan( array( 'not_found' ) );
		$this->assertSame( array(), $this->issues_by_type( 'not_found' ), 'One forged request below the threshold creates no issue.' );
	}

	/** [C3] A real internal link (verified in the referring post) is still reported immediately. */
	public function test_verified_internal_referrer_is_reported(): void {
		Settings::update( array( 'threshold_404' => 5 ) );
		$post = $this->create_post( '<a href="/old-pricing/">Pricing</a>', 'post', 'Linker' );
		Not_Found_Monitor::record( '/old-pricing/', (string) get_permalink( $post ) );
		$this->assertTrue( Not_Found_Monitor::referrer_links_to( (string) get_permalink( $post ), '/old-pricing/' ) );
		$this->run_scan( array( 'not_found' ) );
		$this->assertCount( 1, $this->issues_by_type( 'not_found' )['broken_internal_404'] );
	}

	/** [C4] Saving settings through options.php uses the HealthWarden capability. */
	public function test_settings_page_uses_healthwarden_capability(): void {
		new \HealthWarden\Admin\Admin(); // Registers the filter (normally loaded on admin requests).
		$this->add_hook( 'healthwarden_capability', static fn() => 'manage_network_options' );
		$this->assertSame( 'manage_network_options', apply_filters( 'option_page_capability_healthwarden_settings_group', 'manage_options' ) );
	}

	/** [S1] When a log is full, new entries are refused but existing ones keep counting. */
	public function test_full_log_only_updates_existing_rows(): void {
		$this->assertSame( Logger::INSERTED, Logger::hit( Logger::TYPE_PHP, 'a', array( 'message' => 'a' ) ) );
		$this->assertSame( Logger::NOT_STORED, Logger::hit( Logger::TYPE_PHP, 'b', array( 'message' => 'b' ), 1, false ) );
		$this->assertSame( Logger::UPDATED, Logger::hit( Logger::TYPE_PHP, 'a', array( 'message' => 'a' ), 1, false ) );
		$this->assertSame( 1, Logger::count( Logger::TYPE_PHP ) );
		$this->assertFalse( Logger::has_room( Logger::TYPE_PHP, 1 ) );
	}

	/** Redaction covers password hashes, encoded emails, tokens in 404 paths and non-WordPress paths. */
	public function test_extended_redaction(): void {
		$out = Security::redact( 'Login hash $P$BxyzABCDEFGHijklmnopqrstu1234567 for user%40example.com in /home/alice/private/sessions/sess_abc.tmp' );
		$this->assertStringNotContainsString( '$P$Bxyz', $out );
		$this->assertStringNotContainsString( 'example.com', $out );
		$this->assertStringNotContainsString( '/home/alice', $out );
		$this->assertStringContainsString( 'sessions/sess_abc.tmp', $out );

		$this->assertSame( '/unsubscribe/redacted-token/', Not_Found_Monitor::clean_request_path( '/unsubscribe/a8f5f167f44f4964e6c998dee827110c4a1b2c3d/' ) );
		$this->assertSame( '/user/redacted-email', Not_Found_Monitor::clean_request_path( '/user/bob@example.com' ) );
		$this->assertSame( '/blog/2019/spring-sale/', Not_Found_Monitor::clean_request_path( '/blog/2019/spring-sale/' ), 'Ordinary paths are untouched.' );
		$this->assertSame( '/how-to-fix-broken-links-in-wordpress-2024-guide/', Not_Found_Monitor::clean_request_path( '/how-to-fix-broken-links-in-wordpress-2024-guide/' ), 'Long slugs are not mistaken for tokens.' );
		$this->assertSame( '/reset/redacted-token', Not_Found_Monitor::clean_request_path( '/reset/aZ3kP9qR7sT1uV5wX8yB2cD4eF6gH0jK' ), 'Mixed-case tokens are redacted.' );
	}

	/** Report: no inline event handlers; the only script is allowed by its CSP hash. */
	public function test_report_csp_uses_script_hash(): void {
		$html = Reports::render_html( Reports::report_data() );
		$csp  = Reports::report_csp();
		$this->assertStringNotContainsString( 'onclick', $html );
		$this->assertStringNotContainsString( 'unsafe-inline\'; img', str_replace( "style-src 'unsafe-inline'", '', $csp ) );
		$this->assertStringContainsString( "'sha256-" . base64_encode( hash( 'sha256', Reports::PRINT_SCRIPT, true ) ) . "'", $csp );
		$this->assertStringContainsString( '<script>' . Reports::PRINT_SCRIPT . '</script>', $html );
	}

	/** CSV: formulas preceded by whitespace are neutralised too. */
	public function test_csv_formula_after_whitespace(): void {
		$this->assertStringStartsWith( "'", Reports::csv_safe( ' =cmd|"/c calc"!A1' ) );
		$this->assertStringStartsWith( "'", Reports::csv_safe( "\n+1" ) );
		$this->assertSame( 'Normal text', Reports::csv_safe( 'Normal text' ) );
	}
}
