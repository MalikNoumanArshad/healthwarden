<?php
/**
 * Plugin Name:       SitePulse – Site Health & Fix Monitor
 * Plugin URI:        https://wordpress.org/plugins/sitepulse-health-monitor/
 * Description:       Monitor broken links, missing images, 404s, plugin and theme updates, performance and PHP errors from one dashboard. Free, private and safe: it never changes your site automatically.
 * Version:           1.0.0
 * Requires at least: 6.5
 * Requires PHP:      8.0
 * Author:            Malik Nouman Arshad
 * Author URI:        https://github.com/MalikNoumanArshad
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       sitepulse-health-monitor
 * Domain Path:       /languages
 *
 * @package SitePulse
 */

// This file must stay parseable by old PHP versions so the requirement notice can be shown.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SITEPULSE_VERSION', '1.0.0' );
define( 'SITEPULSE_DB_VERSION', '1.0.0' );
define( 'SITEPULSE_FILE', __FILE__ );
define( 'SITEPULSE_DIR', plugin_dir_path( __FILE__ ) );
define( 'SITEPULSE_URL', plugin_dir_url( __FILE__ ) );
define( 'SITEPULSE_MIN_PHP', '8.0' );
define( 'SITEPULSE_MIN_WP', '6.5' );

/**
 * Whether the current environment satisfies the plugin requirements.
 *
 * @return bool
 */
function sitepulse_requirements_met() {
	global $wp_version;
	return version_compare( PHP_VERSION, SITEPULSE_MIN_PHP, '>=' ) && version_compare( $wp_version, SITEPULSE_MIN_WP, '>=' );
}

/**
 * Admin notice shown when requirements are not met.
 */
function sitepulse_requirements_notice() {
	global $wp_version;
	if ( ! current_user_can( 'activate_plugins' ) ) {
		return;
	}
	$message = sprintf(
		/* translators: 1: required PHP version, 2: required WordPress version, 3: current PHP version, 4: current WordPress version */
		__( 'SitePulse requires PHP %1$s+ and WordPress %2$s+. This site runs PHP %3$s and WordPress %4$s. SitePulse is inactive until the requirements are met.', 'sitepulse-health-monitor' ),
		SITEPULSE_MIN_PHP,
		SITEPULSE_MIN_WP,
		PHP_VERSION,
		$wp_version
	);
	echo '<div class="notice notice-error"><p>' . esc_html( $message ) . '</p></div>';
}

if ( ! sitepulse_requirements_met() ) {
	add_action( 'admin_notices', 'sitepulse_requirements_notice' );
	return;
}

require_once SITEPULSE_DIR . 'includes/class-autoloader.php';
\SitePulse\Autoloader::register();

register_activation_hook( __FILE__, array( '\SitePulse\Activator', 'activate' ) );
register_deactivation_hook( __FILE__, array( '\SitePulse\Deactivator', 'deactivate' ) );

// The PHP error monitor must register as early as possible, before other code runs.
\SitePulse\Error_Monitor::maybe_register_early();

add_action( 'plugins_loaded', array( '\SitePulse\Plugin', 'instance' ) );
