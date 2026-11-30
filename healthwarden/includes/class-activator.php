<?php
/**
 * Activation.
 *
 * @package HealthWarden
 */

namespace HealthWarden;

defined( 'ABSPATH' ) || exit;

/**
 * Installs tables and defaults. Never changes anything outside HealthWarden's own data.
 */
final class Activator {

	/**
	 * Activation hook.
	 *
	 * @param bool $network_wide Network activation.
	 */
	public static function activate( $network_wide = false ): void {
		if ( is_multisite() && $network_wide ) {
			// Install for existing sites in small numbers; remaining sites install lazily on first admin visit.
			$sites = get_sites(
				array(
					'fields' => 'ids',
					'number' => 50,
				)
			);
			foreach ( $sites as $site_id ) {
				switch_to_blog( (int) $site_id );
				self::activate_site();
				restore_current_blog();
			}
			return;
		}
		self::activate_site();
	}

	/**
	 * Install for the current site.
	 */
	public static function activate_site(): void {
		Database::maybe_upgrade();
		if ( false === get_option( Settings::OPTION ) ) {
			add_option( Settings::OPTION, Settings::defaults() );
		}
		if ( false === get_option( 'healthwarden_installed_at' ) ) {
			add_option( 'healthwarden_installed_at', time(), '', false );
		}
		Settings::flush();
		Scheduler::sync();
	}
}
