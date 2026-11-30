<?php
/**
 * Uninstall HealthWarden.
 *
 * Data is only deleted if the administrator chose "Delete all HealthWarden data when
 * the plugin is deleted" in HealthWarden → Settings → Data. Otherwise tables and
 * settings are kept so a reinstall continues where it left off. Scheduled events
 * are always removed.
 *
 * @package HealthWarden
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Uninstall for the current site.
 */
function healthwarden_uninstall_site() {
	global $wpdb;

	foreach ( array( 'healthwarden_scheduled_scan', 'healthwarden_process_queue', 'healthwarden_daily_maintenance', 'healthwarden_weekly_summary' ) as $hook ) {
		wp_clear_scheduled_hook( $hook );
	}

	$settings = get_option( 'healthwarden_settings', array() );
	if ( ! is_array( $settings ) || empty( $settings['delete_data_on_uninstall'] ) ) {
		return; // The administrator chose to keep the data.
	}

	foreach ( array( 'scans', 'queue', 'issues', 'logs', 'urls', 'url_refs' ) as $name ) {
		$table = $wpdb->prefix . 'healthwarden_' . $name;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Fixed internal table names.
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
	}

	foreach ( array( 'healthwarden_settings', 'healthwarden_db_version', 'healthwarden_installed_at', 'healthwarden_last_completed_scan', 'healthwarden_performance_snapshot' ) as $option ) {
		delete_option( $option );
	}
	// Locks and transients.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s', $wpdb->options, $wpdb->esc_like( 'healthwarden_lock_' ) . '%', $wpdb->esc_like( '_transient_healthwarden_' ) . '%', $wpdb->esc_like( '_transient_timeout_healthwarden_' ) . '%' ) );
	// Per-user UI preferences.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE meta_key LIKE %s', $wpdb->usermeta, $wpdb->esc_like( 'healthwarden_' ) . '%' ) );
}

if ( is_multisite() ) {
	$healthwarden_site_ids = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);
	foreach ( $healthwarden_site_ids as $healthwarden_site_id ) {
		switch_to_blog( (int) $healthwarden_site_id );
		healthwarden_uninstall_site();
		restore_current_blog();
	}
} else {
	healthwarden_uninstall_site();
}
