<?php
/**
 * Plugin, theme, performance, WordPress health and PHP error scanners.
 *
 * @package SitePulse\Tests
 */

namespace SitePulse\Tests;

use SitePulse\Error_Monitor;
use SitePulse\Logger;
use SitePulse\Settings;
use SitePulse\Web_Vitals;

/**
 * @covers \SitePulse\Scanners\Plugin_Scanner
 * @covers \SitePulse\Scanners\Theme_Scanner
 * @covers \SitePulse\Scanners\Performance_Scanner
 * @covers \SitePulse\Scanners\Wordpress_Health_Scanner
 * @covers \SitePulse\Scanners\Php_Error_Scanner
 * @covers \SitePulse\Error_Monitor
 * @covers \SitePulse\Web_Vitals
 */
class ConfigScannersTest extends TestCase {

	/**
	 * Fixture plugin path.
	 *
	 * @var string
	 */
	private string $fixture = '';

	protected function tearDown(): void {
		if ( $this->fixture && file_exists( $this->fixture ) ) {
			unlink( $this->fixture );
			wp_clean_plugins_cache();
		}
		delete_site_transient( 'update_plugins' );
		update_option( 'users_can_register', 0 );
		update_option( 'default_role', 'subscriber' );
		update_option( 'blog_public', 1 );
		parent::tearDown();
	}

	public function test_plugin_updates_requirements_and_inactive_plugins(): void {
		$this->fixture = WP_PLUGIN_DIR . '/sitepulse-fixture.php';
		file_put_contents( $this->fixture, "<?php\n/**\n * Plugin Name: SitePulse Fixture\n * Version: 1.0\n * Requires PHP: 99.0\n */\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		wp_clean_plugins_cache();
		$updates = (object) array(
			'last_checked' => time(),
			'checked'      => array(),
			'response'     => array(
				'sitepulse-fixture.php' => (object) array(
					'slug'        => 'sitepulse-fixture',
					'new_version' => '2.0',
					'requires_php' => '99.0',
				),
			),
			'no_update'    => array(),
		);
		set_site_transient( 'update_plugins', $updates );
		$this->add_hook( 'pre_set_site_transient_update_plugins', static fn() => $updates );

		$this->run_scan( array( 'plugins' ) );
		$issues = $this->issues_by_type( 'plugins' );
		$this->assertStringContainsString( '1.0 → 2.0', $issues['plugin_update'][0]->title );
		$this->assertStringContainsString( 'requires PHP 99.0', $issues['plugin_update'][0]->description );
		$this->assertSame( 'low', $issues['plugin_requires_php'][0]->severity, 'Inactive plugin: lower severity.' );
		$this->assertNotEmpty( $issues['inactive_plugin'] );
		$this->assertFileExists( $this->fixture, 'SitePulse never deletes plugins.' );
	}

	public function test_unreachable_wordpress_org_is_reported_not_fatal(): void {
		delete_site_transient( 'update_plugins' );
		$scan = $this->run_scan( array( 'plugins', 'themes' ) );
		$this->assertSame( 'completed', \SitePulse\Scanner::instance()->get_scan( $scan )->status );
		$this->assertArrayHasKey( 'update_check_failed', $this->issues_by_type( 'plugins' ) );
	}

	public function test_theme_scanner_never_flags_the_active_theme_as_unused(): void {
		$this->run_scan( array( 'themes' ) );
		$active = get_stylesheet();
		foreach ( $this->issues_by_type( 'themes' )['inactive_theme'] ?? array() as $issue ) {
			$this->assertNotSame( $active, $issue->object_ref );
		}
	}

	public function test_wordpress_health_security_checks(): void {
		update_option( 'users_can_register', 1 );
		update_option( 'default_role', 'administrator' );
		update_option( 'blog_public', 0 );
		$this->run_scan( array( 'wordpress' ) );
		$issues = $this->issues_by_type( 'wordpress' );
		$this->assertSame( 'critical', $issues['privileged_registration'][0]->severity );
		if ( 'production' === wp_get_environment_type() ) {
			$this->assertArrayHasKey( 'search_engines_discouraged', $issues );
		}

		update_option( 'users_can_register', 0 );
		update_option( 'blog_public', 1 );
		$this->run_scan( array( 'wordpress' ) );
		$this->assertSame( 'not_detected', $this->issues_by_type( 'wordpress', 'resolved' )['privileged_registration'][0]->resolution );
	}

	public function test_performance_scanner_cron_and_response_time(): void {
		wp_schedule_single_event( time() - 2 * HOUR_IN_SECONDS, 'sitepulse_test_overdue_event' );
		$this->routes['http://sitepulse.test/'] = $this->response( 200 );
		$this->run_scan( array( 'performance' ) );
		$issues = $this->issues_by_type( 'performance' );
		$this->assertArrayHasKey( 'cron_overdue', $issues );
		$this->assertSame( 3, $this->request_count( 'http://sitepulse.test/' ), 'Three samples for the median.' );
		$snapshot = get_option( \SitePulse\Scanners\Performance_Scanner::SNAPSHOT_OPTION );
		$this->assertCount( 3, $snapshot['response']['samples'] );
		$this->assertArrayNotHasKey( 'vitals', $snapshot, 'Browser metrics are never reported unless enabled.' );
		wp_clear_scheduled_hook( 'sitepulse_test_overdue_event' );
	}

	public function test_failed_loopback_is_reported_as_informational(): void {
		$this->routes['http://sitepulse.test/'] = new \WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect' );
		$this->run_scan( array( 'performance' ) );
		$this->assertSame( 'info', $this->issues_by_type( 'performance' )['response_unmeasured'][0]->severity );
	}

	public function test_web_vitals_require_enough_real_samples(): void {
		Settings::update( array( 'web_vitals' => true ) );
		for ( $i = 0; $i < 4; $i++ ) {
			Web_Vitals::record( '/', array( 'lcp' => 5000 ) );
		}
		$this->assertSame( array(), Web_Vitals::summary(), 'Fewer than 5 samples: nothing is reported.' );
		Web_Vitals::record( '/', array( 'lcp' => 5000, 'cls' => 0.01 ) );
		$summary = Web_Vitals::summary();
		$this->assertSame( 'poor', $summary['lcp']['rating'] );
		$this->assertSame( 5, $summary['lcp']['samples'] );
		$this->assertArrayNotHasKey( 'cls', $summary );
		$this->assertSame( 'needs-improvement', Web_Vitals::rate( 'inp', 300 ) );
		$this->assertSame( 'good', Web_Vitals::rate( 'cls', 0.05 ) );
	}

	public function test_php_error_monitor_preserves_previous_handler_and_redacts(): void {
		Settings::update( array( 'monitor_php_errors' => true ) );
		$previous_calls = array();
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler
		set_error_handler(
			static function ( $no, $str ) use ( &$previous_calls ) {
				$previous_calls[] = $str;
				return true;
			}
		);
		$reflection = new \ReflectionClass( Error_Monitor::class );
		$instance   = $reflection->getProperty( 'instance' );
		$instance->setAccessible( true );
		$instance->setValue( null, null );
		Error_Monitor::maybe_register_early();
		$this->assertTrue( Error_Monitor::is_active() );

		trigger_error( 'Login failed password=hunter2 in ' . WP_PLUGIN_DIR . '/demo/demo.php', E_USER_WARNING ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_trigger_error
		@trigger_error( 'suppressed notice', E_USER_WARNING ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DevelopmentFunctions.error_log_trigger_error

		$this->assertCount( 2, $previous_calls, 'The previous handler still receives every error.' );
		$instance->getValue()->shutdown();

		$rows = Logger::query( Logger::TYPE_PHP )['rows'];
		$this->assertCount( 1, $rows, '@-suppressed errors are not captured.' );
		$this->assertSame( 'warning', $rows[0]->level );
		$this->assertStringNotContainsString( 'hunter2', $rows[0]->message );
		$this->assertStringNotContainsString( wp_normalize_path( WP_PLUGIN_DIR ), wp_normalize_path( $rows[0]->message ) );

		$this->run_scan( array( 'php_errors' ) );
		$this->assertSame( 'medium', $this->issues_by_type( 'php_errors' )['php_warning'][0]->severity );

		restore_error_handler(); // Error_Monitor.
		restore_error_handler(); // Test handler.
		$instance->setValue( null, null );
	}

	public function test_component_detection(): void {
		$this->assertSame( 'plugin:woocommerce', Error_Monitor::component( WP_PLUGIN_DIR . '/woocommerce/includes/x.php' ) );
		$this->assertSame( 'theme:twentytwentyfive', Error_Monitor::component( get_theme_root() . '/twentytwentyfive/functions.php' ) );
		$this->assertSame( 'core', Error_Monitor::component( ABSPATH . 'wp-includes/post.php' ) );
	}
}
