<?php
/**
 * Base test case: resets HealthWarden state and provides HTTP/DNS mocks.
 *
 * @package HealthWarden\Tests
 */

namespace HealthWarden\Tests;

use PHPUnit\Framework\TestCase as PHPUnitTestCase;
use HealthWarden\Database;
use HealthWarden\Scanner;
use HealthWarden\Settings;

/**
 * Thrown instead of wp_die() during tests.
 */
class Die_Exception extends \RuntimeException {}

/**
 * Thrown instead of redirecting during tests.
 */
class Redirect_Exception extends \RuntimeException {}

/**
 * Shared fixtures.
 */
abstract class TestCase extends PHPUnitTestCase {

	/**
	 * Mocked routes: URL => response array, WP_Error or callable( $url, $args ).
	 *
	 * @var array<string,mixed>
	 */
	protected array $routes = array();

	/**
	 * Requests made: list of [method, url].
	 *
	 * @var array<int,array{0:string,1:string}>
	 */
	protected array $requests = array();

	/**
	 * Posts created by the test.
	 *
	 * @var int[]
	 */
	protected array $posts = array();

	/**
	 * Hook callbacks to remove after the test.
	 *
	 * @var array<int,array{0:string,1:callable,2:int}>
	 */
	private array $hooks = array();

	/**
	 * Reset state before each test.
	 */
	protected function setUp(): void {
		parent::setUp();
		Database::maybe_upgrade();
		Database::truncate_all();
		delete_option( Settings::OPTION );
		add_option( Settings::OPTION, Settings::defaults() );
		Settings::flush();
		\HealthWarden\Lock::clear( 'batch' );
		\HealthWarden\Lock::clear( 'scan_start' );
		foreach ( array( \HealthWarden\Logger::TYPE_404, \HealthWarden\Logger::TYPE_PHP, \HealthWarden\Logger::TYPE_VITALS ) as $healthwarden_type ) {
			\HealthWarden\Logger::forget_count( $healthwarden_type );
		}
		$GLOBALS['healthwarden_test_mails'] = array();
		$this->routes                    = array();
		$this->requests                  = array();

		$this->add_hook( 'pre_http_request', array( $this, 'mock_request' ), 10, 3 );
		$this->add_hook(
			'healthwarden_pre_resolve_host',
			static function ( $pre, $host ) {
				return 'no-such-host.example' === $host || str_contains( $host, 'nxdomain' ) ? array() : array( '93.184.216.34' );
			},
			10,
			2
		);
		$this->add_hook( 'healthwarden_retry_delay', static fn() => 0 );
		wp_set_current_user( 1 );
	}

	/**
	 * Clean up posts and hooks.
	 */
	protected function tearDown(): void {
		foreach ( $this->posts as $id ) {
			wp_delete_post( $id, true );
		}
		$this->posts = array();
		foreach ( $this->hooks as $hook ) {
			remove_filter( $hook[0], $hook[1], $hook[2] );
		}
		$this->hooks = array();
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	/**
	 * Add a filter that is removed after the test.
	 *
	 * @param string   $hook     Hook.
	 * @param callable $callback Callback.
	 * @param int      $priority Priority.
	 * @param int      $args     Accepted args.
	 */
	protected function add_hook( string $hook, callable $callback, int $priority = 10, int $args = 1 ): void {
		add_filter( $hook, $callback, $priority, $args );
		$this->hooks[] = array( $hook, $callback, $priority );
	}

	/**
	 * pre_http_request handler.
	 *
	 * @param mixed  $pre  Default.
	 * @param array  $args Args.
	 * @param string $url  URL.
	 * @return mixed
	 */
	public function mock_request( $pre, $args, $url ) {
		if ( false !== $pre ) {
			return $pre; // An earlier (test-specific) filter already answered.
		}
		$this->requests[] = array( (string) ( $args['method'] ?? 'GET' ), $url );
		if ( array_key_exists( $url, $this->routes ) ) {
			$route = $this->routes[ $url ];
			if ( is_callable( $route ) && ! is_array( $route ) ) {
				return $route( $url, $args );
			}
			return $route;
		}
		// Unmocked hosts behave like a dead domain; WordPress.org API calls fail quietly.
		return new \WP_Error( 'http_request_failed', 'cURL error 6: Could not resolve host: ' . wp_parse_url( $url, PHP_URL_HOST ) );
	}

	/**
	 * Build a mocked HTTP response.
	 *
	 * @param int                  $code    Status.
	 * @param array<string,string> $headers Headers (lower-case keys).
	 * @return array<string,mixed>
	 */
	protected function response( int $code, array $headers = array() ): array {
		return array(
			'headers'  => array_merge( array( 'content-type' => 'text/html; charset=utf-8' ), $headers ),
			'body'     => '',
			'response' => array(
				'code'    => $code,
				'message' => get_status_header_desc( $code ),
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * Requests made to a URL.
	 *
	 * @param string $url URL.
	 * @return int
	 */
	protected function request_count( string $url ): int {
		return count( array_filter( $this->requests, static fn( $r ) => $r[1] === $url ) );
	}

	/**
	 * Create a published post.
	 *
	 * @param string $content Content.
	 * @param string $type    Post type.
	 * @param string $title   Title.
	 * @return int
	 */
	protected function create_post( string $content, string $type = 'post', string $title = 'Test post' ): int {
		$id = wp_insert_post(
			array(
				'post_type'    => $type,
				'post_status'  => 'publish',
				'post_title'   => $title,
				'post_content' => $content,
			)
		);
		$this->posts[] = $id;
		return $id;
	}

	/**
	 * Start a scan with the given modules and process it to completion.
	 *
	 * @param string[] $modules Modules.
	 * @param int      $max_batches Safety limit.
	 * @return int Scan id.
	 */
	protected function run_scan( array $modules, int $max_batches = 500 ): int {
		$scan_id = Scanner::instance()->start( 'manual', $modules );
		$this->assertIsInt( $scan_id, is_wp_error( $scan_id ) ? $scan_id->get_error_message() : '' );
		for ( $i = 0; $i < $max_batches; $i++ ) {
			$result = Scanner::instance()->process_batch( 30 );
			if ( 'running' !== ( $result['scan']['status'] ?? '' ) ) {
				break;
			}
		}
		return $scan_id;
	}

	/**
	 * Active issues of a scanner, keyed by issue type => list.
	 *
	 * @param string $scanner Scanner.
	 * @return array<string,array<int,object>>
	 */
	protected function issues_by_type( string $scanner, string $status = 'active' ): array {
		$out = array();
		foreach ( \HealthWarden\Issues::query(
			array(
				'scanner'  => $scanner,
				'status'   => $status,
				'per_page' => 1000,
			)
		)['rows'] as $issue ) {
			$out[ $issue->issue_type ][] = $issue;
		}
		return $out;
	}

	/**
	 * Make wp_die() and redirects throw so handlers can be tested.
	 */
	protected function intercept_die_and_redirect(): void {
		$this->add_hook(
			'wp_die_handler',
			static function () {
				return static function ( $message ) {
					throw new Die_Exception( is_string( $message ) ? $message : 'died' );
				};
			}
		);
		$this->add_hook(
			'wp_redirect',
			static function ( $location ) {
				throw new Redirect_Exception( (string) $location );
			}
		);
	}
}
