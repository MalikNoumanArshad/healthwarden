<?php
/**
 * Plugin monitoring.
 *
 * @package SitePulse
 */

namespace SitePulse\Scanners;

defined( 'ABSPATH' ) || exit;

/**
 * Reports available updates, inactive plugins and requirement/compatibility warnings.
 * It never activates, deactivates, updates or deletes anything.
 */
class Plugin_Scanner extends Check_Scanner {

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function get_id(): string {
		return 'plugins';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function get_label(): string {
		return __( 'Plugins', 'sitepulse-health-monitor' );
	}

	/**
	 * Run all plugin checks.
	 *
	 * @return array{findings:array<int,array<string,mixed>>,passed:int,checked:int,cost:int}
	 */
	public function run_checks(): array {
		global $wp_version;
		require_once ABSPATH . 'wp-admin/includes/plugin.php';

		// Uses WordPress core's own update check; it only contacts WordPress.org when core's cache expired.
		$refreshed = ! function_exists( 'wp_update_plugins' ) || $this->refresh_update_data( 'wp_update_plugins' );
		$updates   = get_site_transient( 'update_plugins' );
		$plugins   = get_plugins();
		$active    = (array) get_option( 'active_plugins', array() );
		$network   = is_multisite() ? array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) : array();
		$findings  = array();
		$checked   = 0;
		$problems  = array();
		$wp_branch = $this->branch( (string) $wp_version );

		foreach ( $plugins as $file => $data ) {
			++$checked;
			$name      = (string) $data['Name'];
			$is_active = in_array( $file, $active, true ) || in_array( $file, $network, true );
			$extra     = array(
				'object_type' => 'plugin',
				'object_ref'  => $file,
				'details'     => array(
					'plugin'  => $file,
					'version' => (string) $data['Version'],
					'active'  => $is_active,
				),
			);

			// Update available.
			$update = is_object( $updates ) && isset( $updates->response[ $file ] ) ? $updates->response[ $file ] : null;
			if ( $update && ! empty( $update->new_version ) && version_compare( (string) $update->new_version, (string) $data['Version'], '>' ) ) {
				$extra_u                          = $extra;
				$extra_u['details']['new_version'] = (string) $update->new_version;
				$note                             = '';
				if ( ! empty( $update->requires_php ) && version_compare( PHP_VERSION, (string) $update->requires_php, '<' ) ) {
					/* translators: %s: PHP version */
					$note = ' ' . sprintf( __( 'Note: the new version requires PHP %s, which is newer than this server’s PHP version, so the update cannot be installed until PHP is upgraded.', 'sitepulse-health-monitor' ), (string) $update->requires_php );
				}
				$findings[]        = $this->finding(
					'plugin_update',
					$is_active ? 'medium' : 'low',
					/* translators: 1: plugin name, 2: installed version, 3: new version */
					sprintf( __( 'Update available: %1$s (%2$s → %3$s)', 'sitepulse-health-monitor' ), $name, $data['Version'], $update->new_version ),
					__( 'Updates often contain security and bug fixes. Outdated plugins are one of the most common causes of hacked WordPress sites.', 'sitepulse-health-monitor' ) . $note,
					__( 'Take a backup, then update the plugin from Dashboard → Updates. Read the plugin changelog first for major version changes, and test on a staging site if possible.', 'sitepulse-health-monitor' ),
					$extra_u
				);
				$problems[ $file ] = true;
			}

			// Requirements of the installed version.
			if ( ! empty( $data['RequiresPHP'] ) && version_compare( PHP_VERSION, (string) $data['RequiresPHP'], '<' ) ) {
				$findings[]        = $this->finding(
					'plugin_requires_php',
					$is_active ? 'high' : 'low',
					/* translators: 1: plugin name, 2: PHP version */
					sprintf( __( '%1$s requires PHP %2$s', 'sitepulse-health-monitor' ), $name, $data['RequiresPHP'] ),
					/* translators: %s: current PHP version */
					sprintf( __( 'This server runs PHP %s, which is older than the plugin’s declared minimum. The plugin may malfunction or cause errors.', 'sitepulse-health-monitor' ), PHP_VERSION ),
					__( 'Ask your hosting provider to upgrade PHP, or replace the plugin with an alternative that supports your PHP version.', 'sitepulse-health-monitor' ),
					$extra
				);
				$problems[ $file ] = true;
			}
			if ( ! empty( $data['RequiresWP'] ) && version_compare( (string) $wp_version, (string) $data['RequiresWP'], '<' ) ) {
				$findings[]        = $this->finding(
					'plugin_requires_wp',
					$is_active ? 'high' : 'low',
					/* translators: 1: plugin name, 2: WordPress version */
					sprintf( __( '%1$s requires WordPress %2$s', 'sitepulse-health-monitor' ), $name, $data['RequiresWP'] ),
					__( 'The installed WordPress version is older than the plugin’s declared minimum. The plugin may not work correctly.', 'sitepulse-health-monitor' ),
					__( 'Update WordPress from Dashboard → Updates (after taking a backup).', 'sitepulse-health-monitor' ),
					$extra
				);
				$problems[ $file ] = true;
			}

			// "Tested up to" far behind the running WordPress version (WordPress.org data or the plugin's readme).
			$tested = $this->tested_up_to( $file, $updates );
			if ( $is_active && '' !== $tested && $wp_branch - $this->branch( $tested ) > 3 ) {
				$extra_t                     = $extra;
				$extra_t['details']['tested'] = $tested;
				$findings[]                  = $this->finding(
					'plugin_not_tested',
					'low',
					/* translators: 1: plugin name, 2: WordPress version */
					sprintf( __( '%1$s has not been tested with recent WordPress versions (tested up to %2$s)', 'sitepulse-health-monitor' ), $name, $tested ),
					__( 'The plugin author has not confirmed compatibility with recent WordPress releases. This is not proof of a problem, but plugins that are no longer maintained stop receiving security fixes.', 'sitepulse-health-monitor' ),
					__( 'Check the plugin’s page for recent updates and support activity. If it looks abandoned, plan to replace it with a maintained alternative.', 'sitepulse-health-monitor' ),
					$extra_t
				);
				$problems[ $file ] = true;
			}

			// Inactive plugins.
			if ( ! $is_active ) {
				$findings[]        = $this->finding(
					'inactive_plugin',
					'low',
					/* translators: %s: plugin name */
					sprintf( __( 'Inactive plugin: %s', 'sitepulse-health-monitor' ), $name ),
					__( 'Inactive plugins do not run, but their files remain on the server. If they contain a vulnerability, it can sometimes still be exploited, and they need to be kept updated.', 'sitepulse-health-monitor' ),
					__( 'If you no longer need it, delete it from the Plugins screen. SitePulse never deletes or deactivates plugins for you.', 'sitepulse-health-monitor' ),
					$extra
				);
				$problems[ $file ] = true;
			}
		}

		if ( ! $refreshed ) {
			$findings[] = $this->update_check_failed_finding( 'plugins' );
		}

		return array(
			'findings' => $findings,
			'passed'   => $checked - count( $problems ),
			'checked'  => $checked,
			'cost'     => 0,
		);
	}

	/**
	 * "Tested up to" version for a plugin.
	 *
	 * @param string     $file    Plugin file.
	 * @param mixed      $updates update_plugins transient.
	 * @return string
	 */
	private function tested_up_to( string $file, $updates ): string {
		if ( is_object( $updates ) ) {
			foreach ( array( 'response', 'no_update' ) as $bucket ) {
				if ( isset( $updates->{$bucket}[ $file ] ) && ! empty( $updates->{$bucket}[ $file ]->tested ) ) {
					return (string) $updates->{$bucket}[ $file ]->tested;
				}
			}
		}
		$dir = dirname( WP_PLUGIN_DIR . '/' . $file );
		if ( WP_PLUGIN_DIR === $dir ) {
			return ''; // Single-file plugin, no readme.
		}
		$readme = $dir . '/readme.txt';
		if ( ! is_readable( $readme ) ) {
			return '';
		}
		$headers = get_file_data( $readme, array( 'tested' => 'Tested up to' ) );
		return preg_match( '/^\d+\.\d+/', (string) $headers['tested'], $m ) ? $m[0] : '';
	}

	/**
	 * Numeric release index for a "major.minor" version (6.9 → 69, 7.1 → 71).
	 *
	 * @param string $version Version.
	 * @return int
	 */
	private function branch( string $version ): int {
		$parts = explode( '.', $version );
		return (int) $parts[0] * 10 + (int) ( $parts[1] ?? 0 );
	}
}
