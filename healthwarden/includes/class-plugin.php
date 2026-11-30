<?php
/**
 * Plugin bootstrap: wires components to WordPress.
 *
 * @package HealthWarden
 */

namespace HealthWarden;

defined( 'ABSPATH' ) || exit;

/**
 * Main plugin class.
 */
final class Plugin {

	/**
	 * Singleton.
	 *
	 * @var Plugin|null
	 */
	private static ?Plugin $instance = null;

	/**
	 * Boot once.
	 *
	 * @return Plugin
	 */
	public static function instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
			self::$instance->boot();
		}
		return self::$instance;
	}

	/**
	 * Register hooks. Front-end footprint: the 404 logger (one hook) and,
	 * only if enabled and only for administrators, the browser metrics script.
	 */
	private function boot(): void {
		Scheduler::register();
		Notifications::register();

		if ( Database::is_current() ) {
			Not_Found_Monitor::register();
			Web_Vitals::register();
		}

		add_action( 'rest_api_init', array( Rest_Api::class, 'register_routes' ) );
		add_action( 'admin_init', array( $this, 'admin_init' ) );

		if ( is_admin() ) {
			new Admin\Admin();
		}

		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( '\WP_CLI' ) ) {
			\WP_CLI::add_command( 'healthwarden', Cli::class );
		}
	}

	/**
	 * Admin init: upgrade schema if needed, keep cron in sync, resume paused scans.
	 */
	public function admin_init(): void {
		Database::maybe_upgrade();
		if ( false === get_option( Settings::OPTION ) ) {
			// Sites created after a network activation.
			Activator::activate_site();
		}
		Scheduler::sync();

		if ( ! wp_next_scheduled( Scheduler::HOOK_PROCESS ) && Scanner::instance()->active_scan() ) {
			Scheduler::schedule_processing( 0 );
		}

		if ( function_exists( 'wp_add_privacy_policy_content' ) ) {
			wp_add_privacy_policy_content( 'HealthWarden', $this->privacy_text() );
		}
	}

	/**
	 * Suggested privacy policy text.
	 *
	 * @return string
	 */
	private function privacy_text(): string {
		return '<p>' . esc_html__( 'This site uses HealthWarden to monitor its own health. When a visitor requests a page that does not exist, HealthWarden records the requested address, the time and the referring page (without its query string). It does not store IP addresses, user agents or cookies, and the data is deleted automatically after the configured retention period. HealthWarden does not send any data to third parties.', 'healthwarden' ) . '</p>';
	}
}
