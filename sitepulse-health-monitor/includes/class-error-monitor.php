<?php
/**
 * Opt-in PHP error capture.
 *
 * @package SitePulse
 */

namespace SitePulse;

defined( 'ABSPATH' ) || exit;

/**
 * Captures PHP errors into the SitePulse log without changing how PHP handles them:
 * - the previously registered handler is always called and its return value honoured;
 * - when there is no previous handler, PHP's standard handler still runs (display and
 *   logging settings are untouched);
 * - nothing is ever printed;
 * - messages are redacted and server paths shortened before storage.
 */
final class Error_Monitor {

	/**
	 * Max distinct errors stored per request (protects against error floods).
	 */
	private const MAX_PER_REQUEST = 25;

	/**
	 * Maximum distinct errors kept in the log. Repeated errors still increment their
	 * counters when the log is full, but no new rows are added (protects against floods
	 * of unique messages, e.g. warnings that echo request input).
	 */
	public const MAX_ROWS = 2000;

	/**
	 * Singleton (only exists when monitoring is enabled).
	 *
	 * @var Error_Monitor|null
	 */
	private static ?Error_Monitor $instance = null;

	/**
	 * Previously registered handler.
	 *
	 * @var callable|null
	 */
	private $previous = null;

	/**
	 * Errors captured during this request, keyed by hash.
	 *
	 * @var array<string,array<string,mixed>>
	 */
	private array $buffer = array();

	/**
	 * Re-entrancy guard.
	 *
	 * @var bool
	 */
	private bool $busy = false;

	/**
	 * Level mask to capture.
	 *
	 * @var int
	 */
	private int $mask;

	/**
	 * Register when the setting is on. Called while the plugin file loads, before plugins_loaded.
	 */
	public static function maybe_register_early(): void {
		$settings = get_option( Settings::OPTION, array() );
		if ( ! is_array( $settings ) || empty( $settings['monitor_php_errors'] ) || null !== self::$instance ) {
			return;
		}
		self::$instance = new self( (string) ( $settings['php_error_levels'] ?? 'errors_warnings' ) );
		self::$instance->register();
	}

	/**
	 * Whether the monitor is active in this request.
	 *
	 * @return bool
	 */
	public static function is_active(): bool {
		return null !== self::$instance;
	}

	/**
	 * Constructor.
	 *
	 * @param string $levels errors|errors_warnings|all.
	 */
	private function __construct( string $levels ) {
		$errors  = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR;
		$warning = E_WARNING | E_CORE_WARNING | E_COMPILE_WARNING | E_USER_WARNING;
		switch ( $levels ) {
			case 'errors':
				$this->mask = $errors;
				break;
			case 'all':
				$this->mask = E_ALL;
				break;
			default:
				$this->mask = $errors | $warning;
		}
	}

	/**
	 * Install the handler (chained) and the shutdown hook.
	 */
	private function register(): void {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Chained handler, previous handler is preserved.
		$this->previous = set_error_handler( array( $this, 'handle' ) );
		register_shutdown_function( array( $this, 'shutdown' ) );
	}

	/**
	 * Error handler.
	 *
	 * @param int    $errno   Level.
	 * @param string $errstr  Message.
	 * @param string $errfile File.
	 * @param int    $errline Line.
	 * @return bool
	 */
	public function handle( int $errno, string $errstr, string $errfile = '', int $errline = 0 ): bool {
		// error_reporting() honours "@" suppression and the site's own error_reporting level.
		// Reads (never changes) the current level, so "@"-suppressed errors and the site's own level are respected.
		if ( ! $this->busy && ( error_reporting() & $errno ) && ( $this->mask & $errno ) ) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting, WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_error_reporting, PluginCheck.CodeAnalysis.PHPErrorReporting.DirectErrorReportingCall
			$this->busy = true;
			try {
				$this->capture( $errno, $errstr, $errfile, $errline );
			} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Never let monitoring break the site.
			}
			$this->busy = false;
		}
		if ( $this->previous ) {
			return (bool) call_user_func( $this->previous, $errno, $errstr, $errfile, $errline );
		}
		return false; // Continue with PHP's standard error handling.
	}

	/**
	 * Capture fatal errors and flush the buffer.
	 */
	public function shutdown(): void {
		$last  = error_get_last();
		$fatal = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR;
		if ( is_array( $last ) && ( $last['type'] & $fatal ) && ( $this->mask & $last['type'] ) ) {
			$this->capture( (int) $last['type'], (string) $last['message'], (string) $last['file'], (int) $last['line'] );
		}
		$this->flush();
	}

	/**
	 * Buffer one error.
	 *
	 * @param int    $errno   Level.
	 * @param string $errstr  Message.
	 * @param string $errfile File.
	 * @param int    $errline Line.
	 */
	private function capture( int $errno, string $errstr, string $errfile, int $errline ): void {
		$file    = Security::shorten_paths( Security::strip_paths( wp_normalize_path( $errfile ) ) );
		$message = Security::redact( $errstr, 1000 );
		$key     = $errno . '|' . $message . '|' . $file . '|' . $errline;
		$hash    = md5( $key );
		if ( isset( $this->buffer[ $hash ] ) ) {
			++$this->buffer[ $hash ]['hits'];
			return;
		}
		if ( count( $this->buffer ) >= self::MAX_PER_REQUEST ) {
			return;
		}
		$this->buffer[ $hash ] = array(
			'key'     => $key,
			'level'   => self::level_name( $errno ),
			'message' => $message,
			'file'    => $file,
			'line'    => $errline,
			'source'  => self::component( $errfile ),
			'hits'    => 1,
			'url'     => self::request_path(),
		);
	}

	/**
	 * Write buffered errors to the database.
	 */
	private function flush(): void {
		if ( empty( $this->buffer ) || ! function_exists( 'get_option' ) || ! Database::is_current() ) {
			return;
		}
		foreach ( $this->buffer as $entry ) {
			$result = Logger::hit(
				Logger::TYPE_PHP,
				$entry['key'],
				array(
					'level'   => $entry['level'],
					'message' => $entry['message'],
					'url'     => $entry['url'],
					'source'  => $entry['source'],
					'context' => array(
						'file' => $entry['file'],
						'line' => $entry['line'],
					),
				),
				$entry['hits'],
				Logger::has_room( Logger::TYPE_PHP, self::MAX_ROWS )
			);
			if ( Logger::INSERTED === $result ) {
				Logger::count_inserted( Logger::TYPE_PHP );
			}
		}
		$this->buffer = array();
	}

	/**
	 * Path of the current request (no query string).
	 *
	 * @return string
	 */
	private static function request_path(): string {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return 'wp-cli';
		}
		if ( wp_doing_cron() ) {
			return 'wp-cron';
		}
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		return mb_substr( Security::clean_url( $uri ), 0, 300 );
	}

	/**
	 * Identify the component (plugin, theme, core) that raised an error.
	 *
	 * @param string $file File path.
	 * @return string e.g. "plugin:woocommerce", "theme:twentytwentyfour", "core", "other".
	 */
	public static function component( string $file ): string {
		$file = wp_normalize_path( $file );
		$map  = array(
			'plugin'    => wp_normalize_path( WP_PLUGIN_DIR ),
			'mu-plugin' => wp_normalize_path( WPMU_PLUGIN_DIR ),
			'theme'     => wp_normalize_path( get_theme_root() ),
		);
		foreach ( $map as $type => $dir ) {
			if ( '' !== $dir && 0 === strpos( $file, trailingslashit( $dir ) ) ) {
				$relative = substr( $file, strlen( trailingslashit( $dir ) ) );
				return $type . ':' . sanitize_key( (string) strtok( $relative, '/' ) );
			}
		}
		$abspath = wp_normalize_path( ABSPATH );
		if ( 0 === strpos( $file, $abspath . 'wp-includes/' ) || 0 === strpos( $file, $abspath . 'wp-admin/' ) ) {
			return 'core';
		}
		return 'other';
	}

	/**
	 * Name for an error level.
	 *
	 * @param int $errno Level.
	 * @return string
	 */
	public static function level_name( int $errno ): string {
		$names = array(
			E_ERROR             => 'fatal',
			E_PARSE             => 'parse',
			E_CORE_ERROR        => 'fatal',
			E_COMPILE_ERROR     => 'fatal',
			E_USER_ERROR        => 'fatal',
			E_RECOVERABLE_ERROR => 'fatal',
			E_WARNING           => 'warning',
			E_CORE_WARNING      => 'warning',
			E_COMPILE_WARNING   => 'warning',
			E_USER_WARNING      => 'warning',
			E_NOTICE            => 'notice',
			E_USER_NOTICE       => 'notice',
			E_DEPRECATED        => 'deprecated',
			E_USER_DEPRECATED   => 'deprecated',
		);
		return $names[ $errno ] ?? 'notice';
	}

	/**
	 * Path of the WordPress debug.log, if WP_DEBUG_LOG is enabled.
	 *
	 * @return string|null
	 */
	public static function debug_log_path(): ?string {
		if ( ! defined( 'WP_DEBUG_LOG' ) || ! WP_DEBUG_LOG ) {
			return null;
		}
		if ( is_string( WP_DEBUG_LOG ) && in_array( strtolower( WP_DEBUG_LOG ), array( 'true', '1' ), true ) ) {
			return WP_CONTENT_DIR . '/debug.log';
		}
		return is_string( WP_DEBUG_LOG ) ? WP_DEBUG_LOG : WP_CONTENT_DIR . '/debug.log';
	}

	/**
	 * The last lines of debug.log, with paths shortened and secrets redacted.
	 *
	 * @param int $max_bytes Bytes to read from the end.
	 * @return array{available:bool,lines:string[],size:int,reason:string}
	 */
	public static function read_debug_log_tail( int $max_bytes = 65536 ): array {
		$path = self::debug_log_path();
		if ( null === $path ) {
			return array(
				'available' => false,
				'lines'     => array(),
				'size'      => 0,
				'reason'    => __( 'WP_DEBUG_LOG is not enabled in wp-config.php.', 'sitepulse-health-monitor' ),
			);
		}
		if ( ! is_readable( $path ) || ! is_file( $path ) ) {
			return array(
				'available' => false,
				'lines'     => array(),
				'size'      => 0,
				'reason'    => __( 'The debug log file does not exist yet (no errors have been logged) or is not readable.', 'sitepulse-health-monitor' ),
			);
		}
		$size = (int) filesize( $path );
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fread, WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Reading only the tail of a potentially huge log file; WP_Filesystem cannot seek.
		$handle = fopen( $path, 'rb' );
		if ( ! $handle ) {
			return array(
				'available' => false,
				'lines'     => array(),
				'size'      => $size,
				'reason'    => __( 'The debug log could not be opened.', 'sitepulse-health-monitor' ),
			);
		}
		$offset = max( 0, $size - $max_bytes );
		fseek( $handle, $offset );
		$data = (string) fread( $handle, $max_bytes );
		fclose( $handle );
		// phpcs:enable
		$lines = preg_split( '/\r\n|\r|\n/', $data );
		if ( $offset > 0 ) {
			array_shift( $lines ); // Partial first line.
		}
		$lines = array_slice( array_filter( (array) $lines, 'strlen' ), -200 );
		return array(
			'available' => true,
			'lines'     => array_map( static fn( $l ) => Security::redact( $l, 2000 ), $lines ),
			'size'      => $size,
			'reason'    => '',
		);
	}
}
