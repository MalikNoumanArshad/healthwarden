<?php
/**
 * Settings: defaults, validation and access.
 *
 * @package HealthWarden
 */

namespace HealthWarden;

defined( 'ABSPATH' ) || exit;

/**
 * Stores all settings in a single option.
 */
final class Settings {

	public const OPTION = 'healthwarden_settings';

	/**
	 * Scanner modules that can be enabled.
	 */
	public const MODULES = array( 'links', 'images', 'not_found', 'plugins', 'themes', 'performance', 'php_errors', 'wordpress' );

	/**
	 * Request-scoped cache.
	 *
	 * @var array<string,mixed>|null
	 */
	private static ?array $cache = null;

	/**
	 * Default settings. Conservative: no schedule, no email, no runtime PHP capture.
	 *
	 * @return array<string,mixed>
	 */
	public static function defaults(): array {
		return array(
			'schedule'                  => 'manual',
			'modules'                   => self::MODULES,
			'post_types'                => array( 'post', 'page' ),
			'check_internal'            => true,
			'check_external'            => true,
			'check_alt_text'            => true,
			'featured_image_post_types' => array(),
			'request_timeout'           => 10,
			'batch_size'                => 10,
			'cache_hours'               => 24,
			'excluded_urls'             => '',
			'monitor_404'               => true,
			'store_query_strings'       => false,
			'threshold_404'             => 3,
			'retention_404_days'        => 30,
			'max_404_rows'              => 5000,
			'monitor_php_errors'        => false,
			'php_error_levels'          => 'errors_warnings',
			'retention_php_days'        => 14,
			'web_vitals'                => false,
			'notify_enabled'            => false,
			'notify_email'              => '',
			'notify_critical'           => true,
			'notify_weekly'             => false,
			'notify_scan_complete'      => false,
			'delete_data_on_uninstall'  => false,
		);
	}

	/**
	 * All settings merged with defaults.
	 *
	 * @return array<string,mixed>
	 */
	public static function all(): array {
		if ( null === self::$cache ) {
			$stored      = get_option( self::OPTION, array() );
			self::$cache = array_merge( self::defaults(), is_array( $stored ) ? $stored : array() );
		}
		return self::$cache;
	}

	/**
	 * One setting.
	 *
	 * @param string $key Setting key.
	 * @return mixed
	 */
	public static function get( string $key ) {
		$all = self::all();
		return $all[ $key ] ?? null;
	}

	/**
	 * Whether a scanner module is enabled.
	 *
	 * @param string $module Module id.
	 * @return bool
	 */
	public static function module_enabled( string $module ): bool {
		return in_array( $module, (array) self::get( 'modules' ), true );
	}

	/**
	 * Update settings (validated).
	 *
	 * @param array<string,mixed> $values New values (partial allowed).
	 */
	public static function update( array $values ): void {
		$merged = array_merge( self::all(), $values );
		update_option( self::OPTION, self::sanitize( $merged ) );
		self::flush();
	}

	/**
	 * Clear the request cache.
	 */
	public static function flush(): void {
		self::$cache = null;
	}

	/**
	 * Notification recipient (falls back to the site admin email).
	 *
	 * @return string
	 */
	public static function notification_email(): string {
		$email = (string) self::get( 'notify_email' );
		return is_email( $email ) ? $email : (string) get_option( 'admin_email' );
	}

	/**
	 * Validate and normalise raw input. Unknown keys are dropped.
	 *
	 * @param mixed $input Raw input.
	 * @return array<string,mixed>
	 */
	public static function sanitize( $input ): array {
		$defaults = self::defaults();
		$input    = is_array( $input ) ? $input : array();
		$out      = array();

		$out['schedule'] = in_array( $input['schedule'] ?? '', array( 'manual', 'daily', 'weekly' ), true ) ? $input['schedule'] : $defaults['schedule'];

		$modules        = array_map( 'sanitize_key', (array) ( $input['modules'] ?? array() ) );
		$out['modules'] = array_values( array_intersect( self::MODULES, $modules ) );

		$public_types      = get_post_types( array( 'public' => true ), 'names' );
		$post_types        = array_map( 'sanitize_key', (array) ( $input['post_types'] ?? array() ) );
		$out['post_types'] = array_values( array_intersect( $post_types, array_diff( $public_types, array( 'attachment' ) ) ) );

		$featured                         = array_map( 'sanitize_key', (array) ( $input['featured_image_post_types'] ?? array() ) );
		$out['featured_image_post_types'] = array_values( array_intersect( $featured, $out['post_types'] ) );

		foreach ( array( 'check_internal', 'check_external', 'check_alt_text', 'monitor_404', 'store_query_strings', 'monitor_php_errors', 'web_vitals', 'notify_enabled', 'notify_critical', 'notify_weekly', 'notify_scan_complete', 'delete_data_on_uninstall' ) as $bool ) {
			$out[ $bool ] = ! empty( $input[ $bool ] );
		}

		$ranges = array(
			'request_timeout'    => array( 3, 30 ),
			'batch_size'         => array( 1, 50 ),
			'cache_hours'        => array( 1, 168 ),
			'threshold_404'      => array( 1, 1000 ),
			'retention_404_days' => array( 1, 365 ),
			'max_404_rows'       => array( 100, 50000 ),
			'retention_php_days' => array( 1, 90 ),
		);
		foreach ( $ranges as $key => $range ) {
			$value       = isset( $input[ $key ] ) && is_numeric( $input[ $key ] ) ? (int) $input[ $key ] : $defaults[ $key ];
			$out[ $key ] = min( $range[1], max( $range[0], $value ) );
		}

		$out['php_error_levels'] = in_array( $input['php_error_levels'] ?? '', array( 'errors', 'errors_warnings', 'all' ), true ) ? $input['php_error_levels'] : $defaults['php_error_levels'];

		$email               = sanitize_email( (string) ( $input['notify_email'] ?? '' ) );
		$out['notify_email'] = is_email( $email ) ? $email : '';

		$out['excluded_urls'] = self::sanitize_patterns( (string) ( $input['excluded_urls'] ?? '' ) );

		return $out;
	}

	/**
	 * Clean the excluded URL list: one pattern per line, max 200 lines.
	 *
	 * @param string $raw Raw textarea input.
	 * @return string
	 */
	private static function sanitize_patterns( string $raw ): string {
		$lines = preg_split( '/\r\n|\r|\n/', $raw );
		$clean = array();
		foreach ( (array) $lines as $line ) {
			$line = trim( sanitize_text_field( $line ) );
			if ( '' !== $line && strlen( $line ) <= 500 ) {
				$clean[] = $line;
			}
		}
		return implode( "\n", array_slice( array_unique( $clean ), 0, 200 ) );
	}

	/**
	 * Excluded URL patterns as an array.
	 *
	 * @return string[]
	 */
	public static function excluded_patterns(): array {
		$raw = trim( (string) self::get( 'excluded_urls' ) );
		return '' === $raw ? array() : explode( "\n", $raw );
	}
}
