<?php
/**
 * Capabilities, nonces and REST permission checks.
 *
 * @package HealthWarden\Tests
 */

namespace HealthWarden\Tests;

use HealthWarden\Admin\Admin;
use HealthWarden\Issues;
use HealthWarden\Settings;

/**
 * @covers \HealthWarden\Rest_Api
 * @covers \HealthWarden\Admin\Admin
 */
class PermissionsTest extends TestCase {

	/**
	 * Subscriber user id.
	 *
	 * @var int
	 */
	private static int $subscriber = 0;

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		$existing         = get_user_by( 'login', 'healthwarden_subscriber' );
		self::$subscriber = $existing ? (int) $existing->ID : (int) wp_insert_user(
			array(
				'user_login' => 'healthwarden_subscriber',
				'user_pass'  => wp_generate_password(),
				'user_email' => 'subscriber@example.test',
				'role'       => 'subscriber',
			)
		);
		do_action( 'rest_api_init', rest_get_server() );
	}

	private function rest( string $method, string $route, array $params = array() ): \WP_REST_Response {
		$request = new \WP_REST_Request( $method, '/healthwarden/v1' . $route );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		return rest_do_request( $request );
	}

	/**
	 * @dataProvider routes
	 */
	public function test_rest_routes_reject_anonymous_and_subscribers( string $method, string $route, array $params = array() ): void {
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->rest( $method, $route, $params )->get_status() );
		wp_set_current_user( self::$subscriber );
		$this->assertSame( 403, $this->rest( $method, $route, $params )->get_status() );
	}

	public function routes(): array {
		return array(
			array( 'GET', '/status' ),
			array( 'POST', '/scans' ),
			array( 'POST', '/scans/process' ),
			array( 'POST', '/scans/1/cancel' ),
			array( 'POST', '/issues/1/recheck' ),
			array( 'POST', '/issues/status', array( 'ids' => array( 1 ), 'status' => 'resolved' ) ),
			array( 'POST', '/vitals', array( 'path' => '/' ) ),
		);
	}

	public function test_administrator_can_use_rest_api(): void {
		$status = $this->rest( 'GET', '/status' );
		$this->assertSame( 200, $status->get_status() );
		$this->assertArrayHasKey( 'score', $status->get_data() );

		$id     = Issues::report( 1, 'links', array( 'type' => 'x', 'severity' => 'low', 'title' => 'T' ) );
		$update = $this->rest( 'POST', '/issues/status', array( 'ids' => array( $id ), 'status' => 'ignored' ) );
		$this->assertSame( 200, $update->get_status() );
		$this->assertSame( 'ignored', Issues::get( $id )->status );
	}

	public function test_rest_input_is_validated(): void {
		$this->assertSame( 400, $this->rest( 'POST', '/issues/status', array( 'ids' => array( 1 ), 'status' => 'pwned' ) )->get_status() );
		$this->assertSame( 400, $this->rest( 'POST', '/scans', array( 'modules' => array( '../../etc' ) ) )->get_status() );
	}

	public function test_capability_is_filterable(): void {
		$this->add_hook( 'healthwarden_capability', static fn() => 'read' );
		wp_set_current_user( self::$subscriber );
		$this->assertSame( 200, $this->rest( 'GET', '/status' )->get_status() );
	}

	public function test_vitals_endpoint_is_disabled_unless_opted_in_and_validates_values(): void {
		$this->assertSame( 403, $this->rest( 'POST', '/vitals', array( 'path' => '/', 'lcp' => 1200 ) )->get_status() );
		Settings::update( array( 'web_vitals' => true ) );
		$this->assertTrue( $this->rest( 'POST', '/vitals', array( 'path' => '/', 'lcp' => 1200, 'cls' => 0.05 ) )->get_data()['stored'] );
		$this->assertFalse( $this->rest( 'POST', '/vitals', array( 'path' => '/', 'lcp' => -5, 'cls' => 999 ) )->get_data()['stored'], 'Out-of-range values are rejected.' );
	}

	/**
	 * @dataProvider admin_handlers
	 */
	public function test_admin_post_handlers_require_valid_nonce( string $handler, string $action ): void {
		$this->intercept_die_and_redirect();
		$admin = new Admin();

		// Missing nonce.
		$_REQUEST = array();
		$_POST    = array( 'tool' => 'delete_all_data' );
		try {
			$admin->{$handler}();
			$this->fail( 'Handler ran without a nonce.' );
		} catch ( Die_Exception $e ) {
			$this->assertTrue( true );
		}

		// Valid nonce but insufficient capability.
		wp_set_current_user( self::$subscriber );
		$_REQUEST['_wpnonce'] = wp_create_nonce( $action );
		try {
			$admin->{$handler}();
			$this->fail( 'Handler ran for a subscriber.' );
		} catch ( Die_Exception $e ) {
			$this->assertStringContainsString( 'not allowed', $e->getMessage() );
		}
		$_REQUEST = array();
		$_POST    = array();
	}

	public function admin_handlers(): array {
		return array(
			array( 'handle_tools', 'healthwarden_tools' ),
			array( 'handle_export_csv', 'healthwarden_export_csv' ),
			array( 'handle_report', 'healthwarden_report' ),
			array( 'handle_recheck', 'healthwarden_recheck' ),
			array( 'handle_issue_status', 'healthwarden_issue_status' ),
			array( 'handle_start_scan', 'healthwarden_start_scan' ),
			array( 'handle_cancel_scan', 'healthwarden_cancel_scan' ),
			array( 'handle_delete_log', 'healthwarden_delete_log' ),
		);
	}

	public function test_admin_handler_runs_with_valid_nonce_and_redirects_safely(): void {
		$this->intercept_die_and_redirect();
		$id                   = Issues::report( 1, 'links', array( 'type' => 'x', 'severity' => 'low', 'title' => 'T' ) );
		$_POST                = array(
			'issue'  => (string) $id,
			'status' => 'in_progress',
		);
		$_REQUEST             = $_POST;
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'healthwarden_issue_status' );
		try {
			( new Admin() )->handle_issue_status();
			$this->fail( 'Expected redirect.' );
		} catch ( Redirect_Exception $e ) {
			$this->assertStringContainsString( 'page=healthwarden-issues', $e->getMessage() );
			$this->assertStringStartsWith( admin_url(), $e->getMessage() );
		}
		$this->assertSame( 'in_progress', Issues::get( $id )->status );
		$_REQUEST = array();
		$_POST    = array();
	}

	public function test_settings_are_sanitized(): void {
		$clean = Settings::sanitize(
			array(
				'schedule'        => 'hourly; DROP TABLE',
				'batch_size'      => '9999',
				'request_timeout' => '-1',
				'modules'         => array( 'links', '<script>' ),
				'post_types'      => array( 'post', 'nonexistent_type', 'attachment' ),
				'notify_email'    => 'not-an-email',
				'excluded_urls'   => "good.com\n<script>alert(1)</script>\n\n" . str_repeat( 'x', 600 ),
				'unknown_key'     => 'dropped',
			)
		);
		$this->assertSame( 'manual', $clean['schedule'] );
		$this->assertSame( 50, $clean['batch_size'] );
		$this->assertSame( 3, $clean['request_timeout'] );
		$this->assertSame( array( 'links' ), $clean['modules'] );
		$this->assertSame( array( 'post' ), $clean['post_types'] );
		$this->assertSame( '', $clean['notify_email'] );
		$this->assertStringNotContainsString( '<script>', $clean['excluded_urls'] );
		$this->assertStringNotContainsString( str_repeat( 'x', 600 ), $clean['excluded_urls'] );
		$this->assertArrayNotHasKey( 'unknown_key', $clean );
	}
}
