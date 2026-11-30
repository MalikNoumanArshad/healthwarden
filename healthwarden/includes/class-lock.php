<?php
/**
 * Expiring mutex built on the options table.
 *
 * @package HealthWarden
 */

namespace HealthWarden;

defined( 'ABSPATH' ) || exit;

/**
 * A simple lock. add_option() relies on the unique option_name index,
 * so only one process can create the row. Expired locks are taken over.
 */
final class Lock {

	/**
	 * Option name.
	 *
	 * @var string
	 */
	private string $option;

	/**
	 * Lifetime in seconds.
	 *
	 * @var int
	 */
	private int $ttl;

	/**
	 * Token identifying this owner.
	 *
	 * @var string
	 */
	private string $token;

	/**
	 * Constructor.
	 *
	 * @param string $name Lock name.
	 * @param int    $ttl  Seconds before the lock is considered abandoned.
	 */
	public function __construct( string $name, int $ttl ) {
		$this->option = 'healthwarden_lock_' . $name;
		$this->ttl    = max( 1, $ttl );
		$this->token  = wp_generate_password( 12, false );
	}

	/**
	 * Try to acquire the lock.
	 *
	 * @return bool
	 */
	public function acquire(): bool {
		global $wpdb;
		$value = ( time() + $this->ttl ) . '|' . $this->token;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic insert is the point of the lock.
		$inserted = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'off')",
				$wpdb->options,
				$this->option,
				$value
			)
		);
		if ( $inserted ) {
			wp_cache_delete( $this->option, 'options' );
			return true;
		}

		// Existing lock: take it over only if it expired.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Must bypass caches.
		$current = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, $this->option ) );
		$expires = (int) strtok( $current, '|' );
		if ( $expires > time() ) {
			return false;
		}
		// Compare-and-swap so two processes cannot both take over.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$updated = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET option_value = %s WHERE option_name = %s AND option_value = %s',
				$wpdb->options,
				$value,
				$this->option,
				$current
			)
		);
		wp_cache_delete( $this->option, 'options' );
		return (bool) $updated;
	}

	/**
	 * Release the lock if we still own it.
	 */
	public function release(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE option_name = %s AND option_value LIKE %s',
				$wpdb->options,
				$this->option,
				'%|' . $wpdb->esc_like( $this->token )
			)
		);
		wp_cache_delete( $this->option, 'options' );
	}

	/**
	 * Whether a lock with this name is currently held by anyone.
	 *
	 * @param string $name Lock name.
	 * @return bool
	 */
	public static function is_held( string $name ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$current = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, 'healthwarden_lock_' . $name ) );
		return '' !== $current && (int) strtok( $current, '|' ) > time();
	}

	/**
	 * Force-remove a lock (used on deactivation/uninstall).
	 *
	 * @param string $name Lock name.
	 */
	public static function clear( string $name ): void {
		delete_option( 'healthwarden_lock_' . $name );
	}
}
