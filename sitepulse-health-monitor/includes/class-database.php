<?php
/**
 * Database schema, versioning and upgrades.
 *
 * @package SitePulse
 */

namespace SitePulse;

defined( 'ABSPATH' ) || exit;

/**
 * Owns the custom tables.
 */
final class Database {

	public const VERSION_OPTION = 'sitepulse_db_version';

	/**
	 * Logical table names.
	 */
	public const TABLES = array( 'scans', 'queue', 'issues', 'logs', 'urls', 'url_refs' );

	/**
	 * Full table name for a logical name.
	 *
	 * @param string $name Logical table name.
	 * @return string
	 */
	public static function table( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . 'sitepulse_' . $name;
	}

	/**
	 * Whether the installed schema matches the code.
	 *
	 * @return bool
	 */
	public static function is_current(): bool {
		return get_option( self::VERSION_OPTION ) === SITEPULSE_DB_VERSION;
	}

	/**
	 * Install or upgrade the schema when needed. Cheap when already current.
	 */
	public static function maybe_upgrade(): void {
		if ( self::is_current() ) {
			return;
		}
		$lock = new Lock( 'db_upgrade', 60 );
		if ( ! $lock->acquire() ) {
			return;
		}
		$from = (string) get_option( self::VERSION_OPTION, '' );
		self::install();
		self::run_migrations( $from );
		update_option( self::VERSION_OPTION, SITEPULSE_DB_VERSION, true );
		$lock->release();
	}

	/**
	 * Data migrations between versions. dbDelta handles structural changes.
	 *
	 * @param string $from Previously installed version ('' on fresh install).
	 */
	private static function run_migrations( string $from ): void {
		/**
		 * Fires after the schema was installed or upgraded.
		 *
		 * @param string $from Previously installed DB version ('' for fresh installs).
		 * @param string $to   New DB version.
		 */
		do_action( 'sitepulse_db_upgraded', $from, SITEPULSE_DB_VERSION );
	}

	/**
	 * Create or update all tables with dbDelta.
	 */
	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();
		$scans   = self::table( 'scans' );
		$queue   = self::table( 'queue' );
		$issues  = self::table( 'issues' );
		$logs    = self::table( 'logs' );
		$urls    = self::table( 'urls' );
		$refs    = self::table( 'url_refs' );

		$sql = array();

		$sql[] = "CREATE TABLE {$scans} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  trigger_type varchar(20) NOT NULL DEFAULT 'manual',
  status varchar(20) NOT NULL DEFAULT 'running',
  modules text NOT NULL,
  started_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  finished_at datetime DEFAULT NULL,
  total_tasks int(10) unsigned NOT NULL DEFAULT 0,
  done_tasks int(10) unsigned NOT NULL DEFAULT 0,
  health_score tinyint(3) unsigned DEFAULT NULL,
  stats longtext,
  error_message text,
  PRIMARY KEY  (id),
  KEY status (status),
  KEY started_at (started_at)
) {$charset};";

		$sql[] = "CREATE TABLE {$queue} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  scan_id bigint(20) unsigned NOT NULL,
  scanner varchar(32) NOT NULL,
  task varchar(32) NOT NULL,
  item_key char(32) NOT NULL,
  payload longtext,
  priority tinyint(3) unsigned NOT NULL DEFAULT 50,
  status varchar(12) NOT NULL DEFAULT 'pending',
  attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
  available_at datetime NOT NULL,
  locked_until datetime DEFAULT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY scan_item (scan_id,scanner,task,item_key),
  KEY claim (scan_id,status,priority,available_at)
) {$charset};";

		$sql[] = "CREATE TABLE {$issues} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  fingerprint char(32) NOT NULL,
  scanner varchar(32) NOT NULL,
  issue_type varchar(64) NOT NULL,
  severity varchar(16) NOT NULL,
  status varchar(20) NOT NULL DEFAULT 'open',
  title varchar(255) NOT NULL,
  description text,
  recommendation text,
  affected_url text,
  url_hash char(32) DEFAULT NULL,
  object_type varchar(20) DEFAULT NULL,
  object_id bigint(20) unsigned DEFAULT NULL,
  object_ref varchar(191) DEFAULT NULL,
  details longtext,
  first_detected datetime NOT NULL,
  last_detected datetime NOT NULL,
  last_checked datetime NOT NULL,
  resolved_at datetime DEFAULT NULL,
  resolution varchar(32) DEFAULT NULL,
  last_scan_id bigint(20) unsigned NOT NULL DEFAULT 0,
  notified_at datetime DEFAULT NULL,
  status_changed_by bigint(20) unsigned DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY fingerprint (fingerprint),
  KEY status (status),
  KEY scanner_status (scanner,status),
  KEY severity (severity),
  KEY url_hash (url_hash),
  KEY object (object_type,object_id)
) {$charset};";

		$sql[] = "CREATE TABLE {$logs} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  log_type varchar(20) NOT NULL,
  log_hash char(32) NOT NULL,
  level varchar(20) DEFAULT NULL,
  message text,
  url text,
  referrer text,
  source varchar(191) DEFAULT NULL,
  context longtext,
  hits int(10) unsigned NOT NULL DEFAULT 1,
  first_seen datetime NOT NULL,
  last_seen datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY type_hash (log_type,log_hash),
  KEY type_seen (log_type,last_seen)
) {$charset};";

		$sql[] = "CREATE TABLE {$urls} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  url_hash char(32) NOT NULL,
  url text NOT NULL,
  host varchar(191) NOT NULL DEFAULT '',
  is_internal tinyint(1) NOT NULL DEFAULT 0,
  state varchar(20) NOT NULL DEFAULT 'unchecked',
  http_code smallint(5) unsigned DEFAULT NULL,
  final_url text,
  error_code varchar(64) DEFAULT NULL,
  error_message varchar(255) DEFAULT NULL,
  response_ms int(10) unsigned DEFAULT NULL,
  content_type varchar(100) DEFAULT NULL,
  fail_count smallint(5) unsigned NOT NULL DEFAULT 0,
  last_checked datetime DEFAULT NULL,
  last_ok datetime DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY url_hash (url_hash),
  KEY state (state)
) {$charset};";

		$sql[] = "CREATE TABLE {$refs} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  url_id bigint(20) unsigned NOT NULL,
  post_id bigint(20) unsigned NOT NULL,
  ref_type varchar(10) NOT NULL DEFAULT 'link',
  anchor varchar(191) DEFAULT NULL,
  scan_id bigint(20) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  UNIQUE KEY url_post (url_id,post_id,ref_type),
  KEY post_id (post_id),
  KEY scan_id (scan_id)
) {$charset};";

		foreach ( $sql as $statement ) {
			dbDelta( $statement );
		}
	}

	/**
	 * Whether all tables exist.
	 *
	 * @return bool
	 */
	public static function tables_exist(): bool {
		global $wpdb;
		foreach ( self::TABLES as $name ) {
			$table = self::table( $name );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema introspection.
			$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
			if ( $found !== $table ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Drop all SitePulse tables. Only used on explicit data deletion.
	 */
	public static function drop_tables(): void {
		global $wpdb;
		foreach ( self::TABLES as $name ) {
			$table = self::table( $name );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is generated internally.
			$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
		}
		delete_option( self::VERSION_OPTION );
	}

	/**
	 * Delete every row from every table (keeps the schema).
	 */
	public static function truncate_all(): void {
		global $wpdb;
		foreach ( self::TABLES as $name ) {
			$table = self::table( $name );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is generated internally.
			$wpdb->query( "DELETE FROM {$table}" );
		}
	}

	/**
	 * Current UTC time in MySQL format.
	 *
	 * @param int $offset Seconds to add.
	 * @return string
	 */
	public static function now( int $offset = 0 ): string {
		return gmdate( 'Y-m-d H:i:s', time() + $offset );
	}
}
