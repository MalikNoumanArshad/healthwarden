<?php
/**
 * Uninstall SitePulse.
 *
 * Data is only deleted if the administrator chose "Delete all SitePulse data when
 * the plugin is deleted" in SitePulse → Settings → Data. Otherwise tables and
 * settings are kept so a reinstall continues where it left off. Scheduled events
 * are always removed.
 *
 * @package SitePulse
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Uninstall for the current site.
 */
function sitepulse_uninstall_site() {
	global $wpdb;

	foreach ( array( 'sitepulse_scheduled_scan', 'sitepulse_process_queue', 'sitepulse_daily_maintenance', 'sitepulse_weekly_summary' ) as $hook ) {
		wp_clear_scheduled_hook( $hook );
	}

	$settings = get_option( 'sitepulse_settings', array() );
	if ( ! is_array( $settings ) || empty( $settings['delete_data_on_uninstall'] ) ) {
		return; // The administrator chose to keep the data.
	}

	foreach ( array( 'scans', 'queue', 'issues', 'logs', 'urls', 'url_refs' ) as $name ) {
		$table = $wpdb->prefix . 'sitepulse_' . $name;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed internal table names.
		$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
	}

	foreach ( array( 'sitepulse_settings', 'sitepulse_db_version', 'sitepulse_installed_at', 'sitepulse_last_completed_scan', 'sitepulse_performance_snapshot' ) as $option ) {
		delete_option( $option );
	}
	// Locks and transients.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( 'sitepulse_lock_' ) . '%', $wpdb->esc_like( '_transient_sitepulse_' ) . '%', $wpdb->esc_like( '_transient_timeout_sitepulse_' ) . '%' ) );
	// Per-user UI preferences.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $wpdb->esc_like( 'sitepulse_' ) . '%' ) );
}

if ( is_multisite() ) {
	$sitepulse_site_ids = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);
	foreach ( $sitepulse_site_ids as $sitepulse_site_id ) {
		switch_to_blog( (int) $sitepulse_site_id );
		sitepulse_uninstall_site();
		restore_current_blog();
	}
} else {
	sitepulse_uninstall_site();
}
