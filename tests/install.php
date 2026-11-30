<?php
/**
 * Installs WordPress into the test database (run in a separate process by the bootstrap).
 *
 * @package HealthWarden\Tests
 */

define( 'WP_INSTALLING', true );
define( 'DB_FILE', getenv( 'HEALTHWARDEN_TEST_DB_FILE' ) ?: '.ht.healthwarden-tests.sqlite' );
$_SERVER['HTTP_HOST']   = 'healthwarden.test';
$_SERVER['SERVER_NAME'] = 'healthwarden.test';
$_SERVER['REQUEST_URI'] = '/';

require rtrim( (string) getenv( 'WP_ROOT' ), '/\\' ) . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/upgrade.php';

if ( ! is_blog_installed() ) {
	wp_install( 'HealthWarden Tests', 'admin', 'admin@example.test', true, '', 'password' );
	echo "WordPress test database installed.\n";
}
