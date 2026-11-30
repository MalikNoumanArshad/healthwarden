<?php
/**
 * Integration test bootstrap.
 *
 * Loads a real WordPress installation (path in the WP_ROOT environment variable),
 * pointed at a dedicated test database, installs WordPress if needed and activates
 * HealthWarden. Works with MySQL/MariaDB or the SQLite database drop-in.
 *
 * Environment variables:
 *   WP_ROOT          Absolute path to a WordPress installation (required).
 *   HEALTHWARDEN_TEST_DB_FILE  SQLite only: database file name to use (default .ht.healthwarden-tests.sqlite).
 *
 * WARNING: tests create and delete posts, options and HealthWarden data. Never point
 * WP_ROOT at a production site (with MySQL, use a dedicated test database in wp-config.php).
 *
 * @package HealthWarden\Tests
 */

$wp_root = getenv( 'WP_ROOT' );
if ( ! $wp_root || ! file_exists( rtrim( $wp_root, '/\\' ) . '/wp-load.php' ) ) {
	fwrite( STDERR, "Set WP_ROOT to the path of a WordPress test installation.\n" );
	exit( 1 );
}

// SQLite drop-in: use a separate database file so the dev site's data is untouched.
define( 'DB_FILE', getenv( 'HEALTHWARDEN_TEST_DB_FILE' ) ?: '.ht.healthwarden-tests.sqlite' );
define( 'WP_INSTALLING_TESTS', true );
define( 'HEALTHWARDEN_TESTING', true );

$_SERVER['HTTP_HOST']       = 'healthwarden.test';
$_SERVER['SERVER_NAME']     = 'healthwarden.test';
$_SERVER['REQUEST_URI']     = '/';
$_SERVER['REQUEST_METHOD']  = 'GET';
$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
$_SERVER['REMOTE_ADDR']     = '127.0.0.1';

// Install WordPress into the test database first (needs WP_INSTALLING, so it runs in its own process).
passthru( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __DIR__ . '/install.php' ), $healthwarden_install_status );
if ( 0 !== $healthwarden_install_status ) {
	fwrite( STDERR, "Installing the WordPress test database failed.\n" );
	exit( 1 );
}

// Never send real email from tests.
$GLOBALS['healthwarden_test_mails'] = array();

require rtrim( $wp_root, '/\\' ) . '/wp-load.php';

add_filter(
	'pre_wp_mail',
	static function ( $null, $atts ) {
		$GLOBALS['healthwarden_test_mails'][] = $atts;
		return true;
	},
	10,
	2
);

update_option( 'home', 'http://healthwarden.test' );
update_option( 'siteurl', 'http://healthwarden.test' );
update_option( 'permalink_structure', '' );

// Start from an empty site: remove WordPress's sample content.
foreach ( get_posts(
	array(
		'post_type'   => 'any',
		'post_status' => 'any',
		'numberposts' => -1,
		'fields'      => 'ids',
	)
) as $healthwarden_post_id ) {
	wp_delete_post( $healthwarden_post_id, true );
}

require_once ABSPATH . 'wp-admin/includes/plugin.php';
if ( ! is_plugin_active( 'healthwarden/healthwarden.php' ) ) {
	$result = activate_plugin( 'healthwarden/healthwarden.php' );
	if ( is_wp_error( $result ) ) {
		fwrite( STDERR, 'Could not activate HealthWarden: ' . $result->get_error_message() . "\n" );
		exit( 1 );
	}
}
if ( ! class_exists( '\HealthWarden\Plugin' ) ) {
	require_once WP_PLUGIN_DIR . '/healthwarden/healthwarden.php';
}
\HealthWarden\Plugin::instance();
\HealthWarden\Database::maybe_upgrade();

require __DIR__ . '/integration/class-testcase.php';
