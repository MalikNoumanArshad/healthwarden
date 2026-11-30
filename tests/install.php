<?php
/**
 * Installs WordPress into the test database (run in a separate process by the bootstrap).
 *
 * @package SitePulse\Tests
 */

define( 'WP_INSTALLING', true );
define( 'DB_FILE', getenv( 'SITEPULSE_TEST_DB_FILE' ) ?: '.ht.sitepulse-tests.sqlite' );
$_SERVER['HTTP_HOST']   = 'sitepulse.test';
$_SERVER['SERVER_NAME'] = 'sitepulse.test';
$_SERVER['REQUEST_URI'] = '/';

require rtrim( (string) getenv( 'WP_ROOT' ), '/\\' ) . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/upgrade.php';

if ( ! is_blog_installed() ) {
	wp_install( 'SitePulse Tests', 'admin', 'admin@example.test', true, '', 'password' );
	echo "WordPress test database installed.\n";
}
