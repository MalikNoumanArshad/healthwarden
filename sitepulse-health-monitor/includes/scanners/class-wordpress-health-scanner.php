<?php
/**
 * WordPress configuration and Site Health checks.
 *
 * @package SitePulse
 */

namespace SitePulse\Scanners;

use SitePulse\Error_Monitor;
use SitePulse\Http_Checker;

defined( 'ABSPATH' ) || exit;

/**
 * Runs WordPress core's own Site Health "direct" tests and a few additional
 * configuration checks that Site Health does not cover.
 */
class Wordpress_Health_Scanner extends Check_Scanner {

	/**
	 * Site Health tests skipped because SitePulse covers them in more detail elsewhere.
	 */
	private const SKIPPED_CORE_TESTS = array( 'plugin_version', 'theme_version' );

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function get_id(): string {
		return 'wordpress';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function get_label(): string {
		return __( 'WordPress health', 'sitepulse-health-monitor' );
	}

	/**
	 * Run the checks.
	 *
	 * @return array{findings:array<int,array<string,mixed>>,passed:int,checked:int,cost:int}
	 */
	public function run_checks(): array {
		$findings = array();
		$checked  = 0;
		$cost     = 0;

		foreach ( $this->site_health_results() as $id => $result ) {
			++$checked;
			if ( 'good' === $result['status'] ) {
				continue;
			}
			$actions    = trim( wp_strip_all_tags( (string) ( $result['actions'] ?? '' ) ) );
			$findings[] = $this->finding(
				'site_health_' . sanitize_key( $id ),
				'critical' === $result['status'] ? 'high' : 'low',
				wp_strip_all_tags( (string) $result['label'] ),
				trim( wp_strip_all_tags( (string) $result['description'] ) ),
				'' !== $actions ? $actions : __( 'See Tools → Site Health for details.', 'sitepulse-health-monitor' ),
				array(
					'key'          => $id,
					'affected_url' => admin_url( 'site-health.php' ),
					'details'      => array(
						'source' => 'site_health',
						'test'   => $id,
						'badge'  => wp_strip_all_tags( (string) ( $result['badge']['label'] ?? '' ) ),
					),
				)
			);
		}

		// Errors shown to visitors.
		++$checked;
		$display = ( defined( 'WP_DEBUG' ) && WP_DEBUG && ( ! defined( 'WP_DEBUG_DISPLAY' ) || WP_DEBUG_DISPLAY ) ) || ( ! ( defined( 'WP_DEBUG' ) && WP_DEBUG ) && in_array( strtolower( (string) ini_get( 'display_errors' ) ), array( '1', 'on', 'true', 'stdout' ), true ) );
		if ( $display && 'production' === wp_get_environment_type() ) {
			$findings[] = $this->finding(
				'errors_displayed',
				'high',
				__( 'PHP errors are displayed to visitors', 'sitepulse-health-monitor' ),
				__( 'Error messages shown on the front end look broken to visitors and can reveal file paths and other details useful to attackers.', 'sitepulse-health-monitor' ),
				__( 'In wp-config.php set WP_DEBUG_DISPLAY to false (and keep WP_DEBUG_LOG on if you need logs), or ask your host to disable display_errors. SitePulse does not edit wp-config.php.', 'sitepulse-health-monitor' ),
				array( 'key' => 'display_errors' )
			);
		}

		// Publicly readable debug.log.
		$log = Error_Monitor::debug_log_path();
		if ( null !== $log && file_exists( $log ) ) {
			$content_dir = wp_normalize_path( WP_CONTENT_DIR );
			$normalized  = wp_normalize_path( $log );
			$abspath     = wp_normalize_path( ABSPATH );
			$public_url  = '';
			if ( 0 === strpos( $normalized, $content_dir . '/' ) ) {
				$public_url = content_url( substr( $normalized, strlen( $content_dir ) + 1 ) );
			} elseif ( 0 === strpos( $normalized, $abspath ) ) {
				$public_url = site_url( substr( $normalized, strlen( $abspath ) ) );
			}
			if ( '' !== $public_url ) {
				++$checked;
				$result = ( new Http_Checker() )->check( $public_url );
				$cost  += $result['requests'];
				if ( Http_Checker::OK === $result['state'] ) {
					$findings[] = $this->finding(
						'debug_log_public',
						'critical',
						__( 'The debug log can be downloaded by anyone', 'sitepulse-health-monitor' ),
						__( 'The WordPress debug.log file is publicly reachable. It can contain file paths, database errors and personal data from requests.', 'sitepulse-health-monitor' ),
						__( 'Set WP_DEBUG_LOG in wp-config.php to a path outside the web root (for example define( \'WP_DEBUG_LOG\', \'/home/user/logs/wp-debug.log\' );), or block access to the file in your server configuration, then delete the existing public file.', 'sitepulse-health-monitor' ),
						array( 'key' => 'debug_log_public', 'affected_url' => $public_url )
					);
				}
			}
		}

		// Search engines discouraged.
		++$checked;
		if ( '0' === (string) get_option( 'blog_public' ) && 'production' === wp_get_environment_type() ) {
			$findings[] = $this->finding(
				'search_engines_discouraged',
				'medium',
				__( 'Search engines are asked not to index this site', 'sitepulse-health-monitor' ),
				__( '“Discourage search engines from indexing this site” is enabled under Settings → Reading. This is normal for staging or development sites, but on a live site it removes you from search results.', 'sitepulse-health-monitor' ),
				__( 'If this is your live site, uncheck the option in Settings → Reading. If it is a staging site, set WP_ENVIRONMENT_TYPE to “staging” in wp-config.php and this check will be skipped.', 'sitepulse-health-monitor' ),
				array( 'key' => 'blog_public', 'affected_url' => admin_url( 'options-reading.php' ) )
			);
		}

		// Open registration with a privileged default role.
		++$checked;
		$default_role = (string) get_option( 'default_role' );
		if ( get_option( 'users_can_register' ) && ! is_multisite() ) {
			$role = get_role( $default_role );
			if ( $role && ( $role->has_cap( 'manage_options' ) || $role->has_cap( 'edit_others_posts' ) || $role->has_cap( 'promote_users' ) ) ) {
				$findings[] = $this->finding(
					'privileged_registration',
					'critical',
					/* translators: %s: role name */
					sprintf( __( 'Anyone can register as “%s”', 'sitepulse-health-monitor' ), $default_role ),
					__( 'Membership is open and new users receive a powerful role. Anyone on the internet can create an account that can change your site. This is a common sign of a compromised site.', 'sitepulse-health-monitor' ),
					__( 'Immediately set “New User Default Role” to Subscriber (or disable “Anyone can register”) in Settings → General, then review recently created users.', 'sitepulse-health-monitor' ),
					array( 'key' => 'registration_role', 'affected_url' => admin_url( 'options-general.php' ) )
				);
			}
		}

		// File editor.
		++$checked;
		if ( ! ( defined( 'DISALLOW_FILE_EDIT' ) && DISALLOW_FILE_EDIT ) && ! ( defined( 'DISALLOW_FILE_MODS' ) && DISALLOW_FILE_MODS ) ) {
			$findings[] = $this->finding(
				'file_editor_enabled',
				'low',
				__( 'The theme and plugin file editor is enabled', 'sitepulse-health-monitor' ),
				__( 'Administrators can edit PHP files from the dashboard. If an administrator account is ever compromised, the editor lets an attacker run any code on the server.', 'sitepulse-health-monitor' ),
				__( 'Add define( \'DISALLOW_FILE_EDIT\', true ); to wp-config.php if you do not use the built-in editor.', 'sitepulse-health-monitor' ),
				array( 'key' => 'file_edit' )
			);
		}

		return array(
			'findings' => $findings,
			'passed'   => $checked - count( array_filter( $findings, static fn( $f ) => 'info' !== $f['severity'] ) ),
			'checked'  => $checked,
			'cost'     => $cost,
		);
	}

	/**
	 * Run Site Health direct tests.
	 *
	 * @return array<string,array<string,mixed>> Test id => result.
	 */
	private function site_health_results(): array {
		if ( ! class_exists( 'WP_Site_Health' ) ) {
			$file = ABSPATH . 'wp-admin/includes/class-wp-site-health.php';
			if ( ! is_readable( $file ) ) {
				return array();
			}
			require_once $file;
		}
		foreach ( array( 'misc.php', 'plugin.php', 'update.php', 'file.php', 'theme.php' ) as $include ) {
			require_once ABSPATH . 'wp-admin/includes/' . $include;
		}

		$health  = \WP_Site_Health::get_instance();
		$tests   = \WP_Site_Health::get_tests();
		$results = array();
		foreach ( (array) ( $tests['direct'] ?? array() ) as $id => $test ) {
			if ( in_array( $id, self::SKIPPED_CORE_TESTS, true ) || empty( $test['test'] ) ) {
				continue;
			}
			try {
				if ( is_string( $test['test'] ) ) {
					$method = 'get_test_' . $test['test'];
					if ( ! method_exists( $health, $method ) || ! is_callable( array( $health, $method ) ) ) {
						continue;
					}
					$result = call_user_func( array( $health, $method ) );
				} elseif ( is_callable( $test['test'] ) ) {
					$result = call_user_func( $test['test'] );
				} else {
					continue;
				}
				/** This filter is documented in wp-admin/includes/class-wp-site-health.php */
				$result = apply_filters( 'site_status_test_result', $result ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core Site Health filter, applied exactly as core does.
			} catch ( \Throwable $e ) {
				continue;
			}
			if ( is_array( $result ) && isset( $result['status'], $result['label'] ) ) {
				$results[ (string) $id ] = $result;
			}
		}
		return $results;
	}
}
