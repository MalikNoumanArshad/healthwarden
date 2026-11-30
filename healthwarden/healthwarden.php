<?php
/**
 * Plugin Name:       HealthWarden
 * Description:       Monitor broken links, missing images, 404s, plugin and theme updates, performance and PHP errors from one dashboard. Free, private and safe: it never changes your site automatically.
 * Version:           1.0.0
 * Requires at least: 6.5
 * Requires PHP:      8.0
 * Author:            Malik Nouman Arshad
 * Author URI:        https://github.com/MalikNoumanArshad
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       healthwarden
 * Domain Path:       /languages
 *
 * @package HealthWarden
 */

// This file must stay parseable by old PHP versions so the requirement notice can be shown.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'HEALTHWARDEN_VERSION', '1.0.0' );
define( 'HEALTHWARDEN_DB_VERSION', '1.0.0' );
define( 'HEALTHWARDEN_FILE', __FILE__ );
define( 'HEALTHWARDEN_DIR', plugin_dir_path( __FILE__ ) );
define( 'HEALTHWARDEN_URL', plugin_dir_url( __FILE__ ) );
define( 'HEALTHWARDEN_MIN_PHP', '8.0' );
define( 'HEALTHWARDEN_MIN_WP', '6.5' );

/**
 * Whether the current environment satisfies the plugin requirements.
 *
 * @return bool
 */
function healthwarden_requirements_met() {
	global $wp_version;
	return version_compare( PHP_VERSION, HEALTHWARDEN_MIN_PHP, '>=' ) && version_compare( $wp_version, HEALTHWARDEN_MIN_WP, '>=' );
}

/**
 * Admin notice shown when requirements are not met.
 */
function healthwarden_requirements_notice() {
	global $wp_version;
	if ( ! current_user_can( 'activate_plugins' ) ) {
		return;
	}
	$message = sprintf(
		/* translators: 1: required PHP version, 2: required WordPress version, 3: current PHP version, 4: current WordPress version */
		__( 'HealthWarden requires PHP %1$s+ and WordPress %2$s+. This site runs PHP %3$s and WordPress %4$s. HealthWarden is inactive until the requirements are met.', 'healthwarden' ),
		HEALTHWARDEN_MIN_PHP,
		HEALTHWARDEN_MIN_WP,
		PHP_VERSION,
		$wp_version
	);
	echo '<div class="notice notice-error"><p>' . esc_html( $message ) . '</p></div>';
}

if ( ! healthwarden_requirements_met() ) {
	add_action( 'admin_notices', 'healthwarden_requirements_notice' );
	return;
}

require_once HEALTHWARDEN_DIR . 'includes/class-autoloader.php';
\HealthWarden\Autoloader::register();

register_activation_hook( __FILE__, array( '\HealthWarden\Activator', 'activate' ) );
register_deactivation_hook( __FILE__, array( '\HealthWarden\Deactivator', 'deactivate' ) );

// The PHP error monitor must register as early as possible, before other code runs.
\HealthWarden\Error_Monitor::maybe_register_early();

add_action( 'plugins_loaded', array( '\HealthWarden\Plugin', 'instance' ) );
