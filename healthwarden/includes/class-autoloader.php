<?php
/**
 * Class map autoloader.
 *
 * @package HealthWarden
 */

namespace HealthWarden;

defined( 'ABSPATH' ) || exit;

/**
 * Loads HealthWarden classes from an explicit class map.
 */
final class Autoloader {

	/**
	 * Class name (without namespace prefix) => path relative to the plugin directory.
	 *
	 * @var array<string,string>
	 */
	private const MAP = array(
		'Plugin'                              => 'includes/class-plugin.php',
		'Activator'                           => 'includes/class-activator.php',
		'Deactivator'                         => 'includes/class-deactivator.php',
		'Database'                            => 'includes/class-database.php',
		'Settings'                            => 'includes/class-settings.php',
		'Security'                            => 'includes/class-security.php',
		'Lock'                                => 'includes/class-lock.php',
		'Queue'                               => 'includes/class-queue.php',
		'Scanner'                             => 'includes/class-scanner.php',
		'Scheduler'                           => 'includes/class-scheduler.php',
		'Issues'                              => 'includes/class-issues.php',
		'Health_Score'                        => 'includes/class-health-score.php',
		'Http_Checker'                        => 'includes/class-http-checker.php',
		'Url_Store'                           => 'includes/class-url-store.php',
		'Content_Parser'                      => 'includes/class-content-parser.php',
		'Logger'                              => 'includes/class-logger.php',
		'Not_Found_Monitor'                   => 'includes/class-not-found-monitor.php',
		'Error_Monitor'                       => 'includes/class-error-monitor.php',
		'Web_Vitals'                          => 'includes/class-web-vitals.php',
		'Notifications'                       => 'includes/class-notifications.php',
		'Reports'                             => 'includes/class-reports.php',
		'Rest_Api'                            => 'includes/class-rest-api.php',
		'Cli'                                 => 'includes/class-cli.php',
		'Scanners\\Scanner_Interface'         => 'includes/scanners/interface-scanner.php',
		'Scanners\\Content_Analyzer'          => 'includes/scanners/interface-content-analyzer.php',
		'Scanners\\Base_Scanner'              => 'includes/scanners/class-base-scanner.php',
		'Scanners\\Url_Scanner'               => 'includes/scanners/class-url-scanner.php',
		'Scanners\\Deferred_Task'             => 'includes/scanners/class-deferred-task.php',
		'Scanners\\Check_Scanner'             =>'includes/scanners/class-check-scanner.php',
		'Scanners\\Link_Scanner'              => 'includes/scanners/class-link-scanner.php',
		'Scanners\\Image_Scanner'             => 'includes/scanners/class-image-scanner.php',
		'Scanners\\Not_Found_Scanner'         => 'includes/scanners/class-404-scanner.php',
		'Scanners\\Plugin_Scanner'            => 'includes/scanners/class-plugin-scanner.php',
		'Scanners\\Theme_Scanner'             => 'includes/scanners/class-theme-scanner.php',
		'Scanners\\Performance_Scanner'       => 'includes/scanners/class-performance-scanner.php',
		'Scanners\\Php_Error_Scanner'         => 'includes/scanners/class-php-error-scanner.php',
		'Scanners\\Wordpress_Health_Scanner'  => 'includes/scanners/class-wordpress-health-scanner.php',
		'Admin\\Admin'                        => 'admin/class-admin.php',
		'Admin\\Issues_List_Table'            => 'admin/class-issues-list-table.php',
		'Admin\\View_Helpers'                 => 'admin/class-view-helpers.php',
	);

	/**
	 * Register the autoloader.
	 */
	public static function register(): void {
		spl_autoload_register( array( __CLASS__, 'load' ) );
	}

	/**
	 * Load a class if it belongs to HealthWarden.
	 *
	 * @param string $class_name Fully qualified class name.
	 */
	public static function load( string $class_name ): void {
		$prefix = 'HealthWarden\\';
		if ( 0 !== strpos( $class_name, $prefix ) ) {
			return;
		}
		$relative = substr( $class_name, strlen( $prefix ) );
		if ( isset( self::MAP[ $relative ] ) ) {
			require_once HEALTHWARDEN_DIR . self::MAP[ $relative ];
		}
	}
}
