<?php
/**
 * Deactivation.
 *
 * @package HealthWarden
 */

namespace HealthWarden;

defined( 'ABSPATH' ) || exit;

/**
 * Stops background work. Data is kept; deletion only happens on uninstall when chosen.
 */
final class Deactivator {

	/**
	 * Deactivation hook.
	 *
	 * @param bool $network_wide Network deactivation.
	 */
	public static function deactivate( $network_wide = false ): void {
		if ( is_multisite() && $network_wide ) {
			$sites = get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			);
			foreach ( $sites as $site_id ) {
				switch_to_blog( (int) $site_id );
				self::deactivate_site();
				restore_current_blog();
			}
			return;
		}
		self::deactivate_site();
	}

	/**
	 * Deactivate for the current site.
	 */
	public static function deactivate_site(): void {
		Scheduler::clear_all();
		Lock::clear( 'batch' );
		Lock::clear( 'scan_start' );
		// A running scan is paused, not lost: it resumes when the plugin is reactivated.
	}
}
