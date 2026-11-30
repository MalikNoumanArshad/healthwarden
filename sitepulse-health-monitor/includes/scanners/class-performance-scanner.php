<?php
/**
 * Lightweight performance checks.
 *
 * @package SitePulse
 */

namespace SitePulse\Scanners;

use SitePulse\Settings;
use SitePulse\Web_Vitals;

defined( 'ABSPATH' ) || exit;

/**
 * Checks server configuration, autoloaded data, cron health and the home page's
 * server response time. Each measurement states its limitations.
 */
class Performance_Scanner extends Check_Scanner {

	public const SNAPSHOT_OPTION = 'sitepulse_performance_snapshot';

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function get_id(): string {
		return 'performance';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function get_label(): string {
		return __( 'Performance', 'sitepulse-health-monitor' );
	}

	/**
	 * Run all performance checks.
	 *
	 * @return array{findings:array<int,array<string,mixed>>,passed:int,checked:int,cost:int}
	 */
	public function run_checks(): array {
		$findings = array();
		$checked  = 0;
		$cost     = 0;
		$snapshot = array( 'measured_at' => time() );

		// PHP memory limit (effective for this request).
		++$checked;
		$php_memory              = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
		$snapshot['php_memory']  = (string) ini_get( 'memory_limit' );
		$snapshot['wp_memory']   = defined( 'WP_MEMORY_LIMIT' ) ? (string) WP_MEMORY_LIMIT : '';
		$snapshot['wp_max_mem']  = defined( 'WP_MAX_MEMORY_LIMIT' ) ? (string) WP_MAX_MEMORY_LIMIT : '';
		if ( $php_memory > 0 && $php_memory < 128 * MB_IN_BYTES ) {
			$findings[] = $this->finding(
				'low_memory_limit',
				$php_memory < 64 * MB_IN_BYTES ? 'high' : 'medium',
				/* translators: %s: memory limit */
				sprintf( __( 'Low PHP memory limit (%s)', 'sitepulse-health-monitor' ), size_format( $php_memory ) ),
				__( 'WordPress with a few plugins commonly needs 128 MB or more. A low limit causes “Allowed memory size exhausted” fatal errors and white screens.', 'sitepulse-health-monitor' ),
				__( 'Ask your hosting provider to raise memory_limit to at least 256M, or define WP_MEMORY_LIMIT in wp-config.php if your host allows it. SitePulse does not modify configuration files.', 'sitepulse-health-monitor' ),
				array( 'key' => 'memory', 'details' => array( 'memory_limit' => $snapshot['php_memory'], 'wp_memory_limit' => $snapshot['wp_memory'] ) )
			);
		}

		// Admin memory (WP_MAX_MEMORY_LIMIT).
		++$checked;
		$max_memory = wp_convert_hr_to_bytes( $snapshot['wp_max_mem'] );
		if ( $max_memory > 0 && $max_memory < 128 * MB_IN_BYTES ) {
			$findings[] = $this->finding(
				'low_admin_memory',
				'low',
				/* translators: %s: memory limit */
				sprintf( __( 'Low memory limit for admin tasks (WP_MAX_MEMORY_LIMIT %s)', 'sitepulse-health-monitor' ), $snapshot['wp_max_mem'] ),
				__( 'Image processing, imports and updates use WP_MAX_MEMORY_LIMIT. Values under 128 MB often cause failures in the admin area.', 'sitepulse-health-monitor' ),
				__( 'Raise WP_MAX_MEMORY_LIMIT in wp-config.php (256M is the WordPress default) or ask your host.', 'sitepulse-health-monitor' ),
				array( 'key' => 'admin_memory' )
			);
		}

		// Execution time.
		++$checked;
		$max_time                       = (int) ini_get( 'max_execution_time' );
		$snapshot['max_execution_time'] = $max_time;
		if ( $max_time > 0 && $max_time < 30 ) {
			$findings[] = $this->finding(
				'low_execution_time',
				'low',
				/* translators: %d: seconds */
				sprintf( __( 'Short PHP execution time limit (%d seconds)', 'sitepulse-health-monitor' ), $max_time ),
				__( 'Updates, imports and backups can be cut off by a short execution time limit. (SitePulse itself works in small batches and is not affected.)', 'sitepulse-health-monitor' ),
				__( 'Ask your host to set max_execution_time to at least 30 seconds (60 is common).', 'sitepulse-health-monitor' ),
				array( 'key' => 'execution_time' )
			);
		}

		// Autoloaded options size.
		++$checked;
		$autoload                   = $this->autoload_size();
		$snapshot['autoload_bytes'] = $autoload;
		if ( $autoload > 800 * KB_IN_BYTES ) {
			$findings[] = $this->finding(
				'large_autoload',
				$autoload > 3 * MB_IN_BYTES ? 'high' : 'medium',
				/* translators: %s: size */
				sprintf( __( 'Large amount of autoloaded data (%s)', 'sitepulse-health-monitor' ), size_format( $autoload, 1 ) ),
				__( 'Autoloaded options are loaded on every single page request. Large amounts slow down the whole site; they are usually left behind by plugins.', 'sitepulse-health-monitor' ),
				__( 'Identify the largest autoloaded options (WP-CLI: wp option list --autoload=on --orderby=size_bytes --order=desc) and remove options of plugins you no longer use. Back up the database first. SitePulse does not delete options.', 'sitepulse-health-monitor' ),
				array( 'key' => 'autoload', 'details' => array( 'bytes' => $autoload ) )
			);
		}

		// Database size (MySQL/MariaDB only).
		$db_size                   = $this->database_size();
		$snapshot['database_size'] = $db_size;
		if ( null !== $db_size ) {
			++$checked;
			if ( $db_size > GB_IN_BYTES ) {
				$findings[] = $this->finding(
					'large_database',
					'low',
					/* translators: %s: size */
					sprintf( __( 'Large database (%s)', 'sitepulse-health-monitor' ), size_format( $db_size, 1 ) ),
					__( 'A large database is not a problem by itself, but it makes backups slower and often contains old revisions, transients or log data.', 'sitepulse-health-monitor' ),
					__( 'Review which tables are largest (phpMyAdmin or your host’s database tool), and clean up post revisions or plugin logs you do not need, after taking a backup.', 'sitepulse-health-monitor' ),
					array( 'key' => 'db_size', 'details' => array( 'bytes' => $db_size ) )
				);
			}
		}

		// Plugin count (informational threshold).
		++$checked;
		$active_count               = count( (array) get_option( 'active_plugins', array() ) ) + ( is_multisite() ? count( (array) get_site_option( 'active_sitewide_plugins', array() ) ) : 0 );
		$snapshot['active_plugins'] = $active_count;
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$snapshot['installed_plugins'] = count( get_plugins() );
		if ( $active_count > 50 ) {
			$findings[] = $this->finding(
				'many_plugins',
				'low',
				/* translators: %d: number of plugins */
				sprintf( __( '%d active plugins', 'sitepulse-health-monitor' ), $active_count ),
				__( 'The number of plugins matters less than what they do, but a very large number increases load time, memory use and the chance of conflicts.', 'sitepulse-health-monitor' ),
				__( 'Review whether every plugin is still needed and whether several can be replaced by one.', 'sitepulse-health-monitor' ),
				array( 'key' => 'plugin_count' )
			);
		}

		// WP-Cron health.
		++$checked;
		$cron                 = $this->cron_status();
		$snapshot['cron']     = $cron;
		if ( $cron['overdue'] > 0 ) {
			$findings[] = $this->finding(
				'cron_overdue',
				$cron['disabled'] ? 'high' : 'medium',
				/* translators: %d: number of tasks */
				sprintf( _n( '%d scheduled task is overdue by more than an hour', '%d scheduled tasks are overdue by more than an hour', $cron['overdue'], 'sitepulse-health-monitor' ), $cron['overdue'] ),
				$cron['disabled']
					? __( 'DISABLE_WP_CRON is set, so WordPress relies on a server cron job to run scheduled tasks, but tasks are not being run. Scheduled posts, update checks, backups and SitePulse scans will not happen.', 'sitepulse-health-monitor' )
					: __( 'WordPress runs scheduled tasks when the site receives visits. Overdue tasks indicate low traffic, a failing loopback request, or a task that keeps crashing.', 'sitepulse-health-monitor' ),
				$cron['disabled']
					? __( 'Ask your host to add a server cron job that runs every 5 minutes, for example: wp cron event run --due-now (WP-CLI) or a request to wp-cron.php.', 'sitepulse-health-monitor' )
					: __( 'Check Tools → Site Health for loopback errors. On low-traffic sites, a server cron job (every 5 minutes) makes scheduled tasks reliable.', 'sitepulse-health-monitor' ),
				array( 'key' => 'cron', 'details' => $cron )
			);
		}

		// Front-end response time (loopback, server-side).
		++$checked;
		$timing                 = $this->measure_response_time();
		$cost                  += $timing['requests'];
		$snapshot['response']   = $timing;
		if ( null === $timing['median_ms'] ) {
			$findings[] = $this->finding(
				'response_unmeasured',
				'info',
				__( 'Home page response time could not be measured', 'sitepulse-health-monitor' ),
				/* translators: %s: error */
				sprintf( __( 'The server could not request its own home page: %s. WordPress uses the same kind of request (a “loopback”) for scheduled tasks and the theme/plugin editor.', 'sitepulse-health-monitor' ), $timing['error'] ),
				__( 'Check Tools → Site Health. Loopback requests are often blocked by security plugins, firewalls or HTTP authentication on staging sites.', 'sitepulse-health-monitor' ),
				array( 'key' => 'response' )
			);
		} elseif ( $timing['median_ms'] > 1800 ) {
			$findings[] = $this->finding(
				'slow_response',
				$timing['median_ms'] > 3000 ? 'high' : 'medium',
				/* translators: %s: seconds */
				sprintf( __( 'Slow home page response (%s s)', 'sitepulse-health-monitor' ), number_format_i18n( $timing['median_ms'] / 1000, 2 ) ),
				__( 'Median of three requests made by the server to its own home page. It measures how long WordPress takes to generate and send the page; it excludes visitors’ network latency and browser rendering, so it is not a Core Web Vitals score.', 'sitepulse-health-monitor' ),
				__( 'Enable page caching (your host’s cache or a caching plugin), check for slow plugins with a profiler such as Query Monitor, and consider a persistent object cache.', 'sitepulse-health-monitor' ),
				array( 'key' => 'response', 'details' => $timing )
			);
		}

		// Browser metrics: only when actually measured.
		if ( Settings::get( 'web_vitals' ) ) {
			$vitals             = Web_Vitals::summary();
			$snapshot['vitals'] = $vitals;
			$labels             = array(
				'lcp' => __( 'Largest Contentful Paint', 'sitepulse-health-monitor' ),
				'cls' => __( 'Cumulative Layout Shift', 'sitepulse-health-monitor' ),
				'inp' => __( 'Interaction to Next Paint (approximate)', 'sitepulse-health-monitor' ),
			);
			foreach ( $vitals as $metric => $data ) {
				++$checked;
				if ( 'good' === $data['rating'] ) {
					continue;
				}
				$value      = 'cls' === $metric ? number_format_i18n( $data['p75'], 3 ) : sprintf( '%s ms', number_format_i18n( $data['p75'] ) );
				$findings[] = $this->finding(
					'web_vital_' . $metric,
					'poor' === $data['rating'] ? 'medium' : 'low',
					/* translators: 1: metric name, 2: value */
					sprintf( __( '%1$s needs attention (75th percentile %2$s)', 'sitepulse-health-monitor' ), $labels[ $metric ], $value ),
					/* translators: %d: number of samples */
					sprintf( __( 'Measured in administrators’ own browsers over %d page views in the last 30 days. This is a small, unrepresentative sample of real visitors (devices, networks and logged-in pages differ).', 'sitepulse-health-monitor' ), $data['samples'] ),
					'lcp' === $metric
						? __( 'Optimise the largest above-the-fold image or text block: compress and correctly size images, avoid lazy-loading the main image, and reduce render-blocking CSS/JS.', 'sitepulse-health-monitor' )
						: ( 'cls' === $metric
							? __( 'Give images, embeds and ads explicit width and height, and avoid inserting content above existing content after the page loads.', 'sitepulse-health-monitor' )
							: __( 'Reduce long JavaScript tasks: remove unnecessary scripts and defer non-critical ones.', 'sitepulse-health-monitor' ) ),
					array( 'key' => $metric, 'details' => $data )
				);
			}
		}

		update_option( self::SNAPSHOT_OPTION, $snapshot, false );

		return array(
			'findings' => $findings,
			'passed'   => $checked - count( array_filter( $findings, static fn( $f ) => 'info' !== $f['severity'] ) ),
			'checked'  => $checked,
			'cost'     => $cost,
		);
	}

	/**
	 * Total size of autoloaded options.
	 *
	 * @return int Bytes.
	 */
	private function autoload_size(): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT SUM(LENGTH(option_value)) FROM %i WHERE autoload IN ('yes','on','auto-on','auto')", $wpdb->options ) );
	}

	/**
	 * Database size for MySQL/MariaDB, null when unavailable.
	 *
	 * @return int|null
	 */
	private function database_size(): ?int {
		global $wpdb;
		if ( ( defined( 'DB_ENGINE' ) && 'sqlite' === DB_ENGINE ) || ! defined( 'DB_NAME' ) ) {
			return null;
		}
		$wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$size = $wpdb->get_var( $wpdb->prepare( 'SELECT SUM(data_length + index_length) FROM information_schema.TABLES WHERE table_schema = %s', DB_NAME ) );
		$wpdb->suppress_errors( false );
		return null === $size ? null : (int) $size;
	}

	/**
	 * Cron status.
	 *
	 * @return array{disabled:bool,alternate:bool,events:int,overdue:int,oldest_overdue:int}
	 */
	private function cron_status(): array {
		$crons   = function_exists( '_get_cron_array' ) ? _get_cron_array() : array();
		$crons   = is_array( $crons ) ? $crons : array();
		$events  = 0;
		$overdue = 0;
		$oldest  = 0;
		$cutoff  = time() - HOUR_IN_SECONDS;
		foreach ( $crons as $timestamp => $hooks ) {
			foreach ( (array) $hooks as $instances ) {
				$count   = count( (array) $instances );
				$events += $count;
				if ( (int) $timestamp < $cutoff ) {
					$overdue += $count;
					$oldest   = $oldest ? min( $oldest, (int) $timestamp ) : (int) $timestamp;
				}
			}
		}
		return array(
			'disabled'       => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
			'alternate'      => defined( 'ALTERNATE_WP_CRON' ) && ALTERNATE_WP_CRON,
			'events'         => $events,
			'overdue'        => $overdue,
			'oldest_overdue' => $oldest,
		);
	}

	/**
	 * Measure the home page response time with three loopback requests.
	 *
	 * @return array{median_ms:int|null,samples:array<int,int>,status:int|null,error:string,requests:int}
	 */
	private function measure_response_time(): array {
		$samples = array();
		$status  = null;
		$error   = '';
		$url     = home_url( '/' );
		for ( $i = 0; $i < 3; $i++ ) {
			$start    = microtime( true );
			$response = wp_remote_get(
				$url,
				array(
					'timeout'     => (int) Settings::get( 'request_timeout' ),
					'redirection' => 3,
					'user-agent'  => \SitePulse\Http_Checker::user_agent(),
					'sslverify'   => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core filter: same SSL policy as WordPress loopback requests.
				)
			);
			$elapsed = (int) round( ( microtime( true ) - $start ) * 1000 );
			if ( is_wp_error( $response ) ) {
				$error = \SitePulse\Security::redact( $response->get_error_message(), 200 );
				return array(
					'median_ms' => null,
					'samples'   => $samples,
					'status'    => null,
					'error'     => $error,
					'requests'  => $i + 1,
				);
			}
			$status = (int) wp_remote_retrieve_response_code( $response );
			if ( $status >= 400 ) {
				return array(
					'median_ms' => null,
					'samples'   => $samples,
					'status'    => $status,
					/* translators: %d: HTTP status */
					'error'     => sprintf( __( 'HTTP status %d', 'sitepulse-health-monitor' ), $status ),
					'requests'  => $i + 1,
				);
			}
			$samples[] = $elapsed;
		}
		$sorted = $samples;
		sort( $sorted );
		return array(
			'median_ms' => $sorted[1],
			'samples'   => $samples,
			'status'    => $status,
			'error'     => '',
			'requests'  => 3,
		);
	}
}
