<?php
/**
 * Admin screens, assets and form handlers.
 *
 * @package SitePulse
 */

namespace SitePulse\Admin;

use SitePulse\Database;
use SitePulse\Issues;
use SitePulse\Logger;
use SitePulse\Reports;
use SitePulse\Scanner;
use SitePulse\Security;
use SitePulse\Settings;
use SitePulse\Url_Store;

defined( 'ABSPATH' ) || exit;

/**
 * Admin controller.
 */
final class Admin {

	/**
	 * Page slugs.
	 */
	public const PAGES = array(
		'dashboard' => 'sitepulse',
		'issues'    => 'sitepulse-issues',
		'scans'     => 'sitepulse-scans',
		'logs'      => 'sitepulse-logs',
		'reports'   => 'sitepulse-reports',
		'settings'  => 'sitepulse-settings',
		'tools'     => 'sitepulse-tools',
	);

	/**
	 * Hook suffixes of SitePulse pages.
	 *
	 * @var string[]
	 */
	private array $hooks = array();

	/**
	 * Issues list table (created on load of the issues screen).
	 *
	 * @var Issues_List_Table|null
	 */
	private ?Issues_List_Table $table = null;

	/**
	 * Constructor.
	 */
	public function __construct() {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		// options.php defaults to manage_options; use the SitePulse capability for its settings.
		add_filter( 'option_page_capability_sitepulse_settings_group', array( Security::class, 'capability' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( SITEPULSE_FILE ), array( $this, 'action_links' ) );
		add_filter( 'set-screen-option', array( $this, 'save_screen_option' ), 10, 3 );

		foreach ( array( 'export_csv', 'report', 'tools', 'recheck', 'issue_status', 'dismiss_onboarding', 'start_scan', 'cancel_scan', 'delete_log' ) as $action ) {
			add_action( 'admin_post_sitepulse_' . $action, array( $this, 'handle_' . $action ) );
		}
	}

	/**
	 * Menu and sub-menus.
	 */
	public function register_menu(): void {
		$cap   = Security::capability();
		$count = $this->menu_badge_count();
		$badge = $count ? ' <span class="awaiting-mod count-' . (int) $count . '"><span class="pending-count">' . esc_html( number_format_i18n( $count ) ) . '</span></span>' : '';

		$this->hooks[] = add_menu_page(
			__( 'SitePulse', 'sitepulse-health-monitor' ),
			__( 'SitePulse', 'sitepulse-health-monitor' ) . $badge,
			$cap,
			self::PAGES['dashboard'],
			array( $this, 'render_dashboard' ),
			$this->menu_icon(),
			80
		);
		$pages = array(
			'dashboard' => array( __( 'Dashboard', 'sitepulse-health-monitor' ), 'render_dashboard' ),
			'issues'    => array( __( 'Issues', 'sitepulse-health-monitor' ), 'render_issues' ),
			'scans'     => array( __( 'Scans', 'sitepulse-health-monitor' ), 'render_scans' ),
			'logs'      => array( __( 'Logs', 'sitepulse-health-monitor' ), 'render_logs' ),
			'reports'   => array( __( 'Reports', 'sitepulse-health-monitor' ), 'render_reports' ),
			'settings'  => array( __( 'Settings', 'sitepulse-health-monitor' ), 'render_settings' ),
			'tools'     => array( __( 'Tools', 'sitepulse-health-monitor' ), 'render_tools' ),
		);
		foreach ( $pages as $key => $page ) {
			$hook          = add_submenu_page( self::PAGES['dashboard'], $page[0] . ' ‹ ' . __( 'SitePulse', 'sitepulse-health-monitor' ), $page[0], $cap, self::PAGES[ $key ], array( $this, $page[1] ) );
			$this->hooks[] = $hook;
			if ( 'issues' === $key ) {
				add_action( 'load-' . $hook, array( $this, 'load_issues' ) );
			}
		}
	}

	/**
	 * Count shown in the menu bubble: open critical + high issues.
	 *
	 * @return int
	 */
	private function menu_badge_count(): int {
		if ( ! Database::is_current() ) {
			return 0;
		}
		$summary = Issues::summary();
		return (int) $summary['critical'] + (int) $summary['high'];
	}

	/**
	 * Inline SVG menu icon (data URI, follows admin colour scheme via fill).
	 *
	 * @return string
	 */
	private function menu_icon(): string {
		$svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20"><path fill="black" d="M10 18.3l-1.1-1C4.3 13.1 1.5 10.6 1.5 7.4 1.5 4.9 3.4 3 5.9 3c1.4 0 2.8.7 3.6 1.7L10 5.3l.5-.6C11.3 3.7 12.7 3 14.1 3c2.5 0 4.4 1.9 4.4 4.4 0 .5-.1 1-.2 1.5h-4.1l-1.4-2.8-2.3 5.6-1.6-3.2-.8 1.7H4.6v1.5h4.4l.6-1.2 1.7 3.4 2.2-5.4.8 1.6h3.3c-1.4 2.4-4 4.7-6.6 7.1z"/></svg>';
		return 'data:image/svg+xml;base64,' . base64_encode( $svg ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Data URI for the menu icon.
	}

	/**
	 * Plugin list links.
	 *
	 * @param string[] $links Links.
	 * @return string[]
	 */
	public function action_links( array $links ): array {
		$own = array(
			'<a href="' . esc_url( admin_url( 'admin.php?page=' . self::PAGES['dashboard'] ) ) . '">' . esc_html__( 'Dashboard', 'sitepulse-health-monitor' ) . '</a>',
			'<a href="' . esc_url( admin_url( 'admin.php?page=' . self::PAGES['settings'] ) ) . '">' . esc_html__( 'Settings', 'sitepulse-health-monitor' ) . '</a>',
		);
		return array_merge( $own, $links );
	}

	/**
	 * Settings API registration.
	 */
	public function register_settings(): void {
		register_setting(
			'sitepulse_settings_group',
			Settings::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( Settings::class, 'sanitize' ),
				'default'           => Settings::defaults(),
				'show_in_rest'      => false,
			)
		);
	}

	/**
	 * Whether the current screen is a SitePulse page.
	 *
	 * @param string $hook Hook suffix.
	 * @return bool
	 */
	private function is_own_page( string $hook ): bool {
		return in_array( $hook, $this->hooks, true );
	}

	/**
	 * Enqueue assets on SitePulse pages only.
	 *
	 * @param string $hook Hook suffix.
	 */
	public function enqueue( string $hook ): void {
		if ( ! $this->is_own_page( $hook ) ) {
			return;
		}
		wp_enqueue_style( 'sitepulse-admin', SITEPULSE_URL . 'admin/css/admin.css', array(), SITEPULSE_VERSION );
		wp_enqueue_script( 'sitepulse-admin', SITEPULSE_URL . 'admin/js/admin.js', array( 'wp-api-fetch' ), SITEPULSE_VERSION, true );
		wp_localize_script(
			'sitepulse-admin',
			'sitePulseAdmin',
			array(
				'restPath' => '/' . \SitePulse\Rest_Api::NAMESPACE,
				'i18n'     => array(
					'starting'        => __( 'Starting scan…', 'sitepulse-health-monitor' ),
					'running'         => __( 'Scan in progress', 'sitepulse-health-monitor' ),
					'completed'       => __( 'Scan complete. Refreshing results…', 'sitepulse-health-monitor' ),
					'cancelled'       => __( 'Scan cancelled.', 'sitepulse-health-monitor' ),
					'failed'          => __( 'The scan stopped with an error.', 'sitepulse-health-monitor' ),
					'error'           => __( 'Something went wrong. Please try again.', 'sitepulse-health-monitor' ),
					'busy'            => __( 'Another process is working on this scan; waiting…', 'sitepulse-health-monitor' ),
					'stalled'         => __( 'Background processing seems paused. Keep this page open to continue the scan from your browser.', 'sitepulse-health-monitor' ),
					'rechecking'      => __( 'Rechecking…', 'sitepulse-health-monitor' ),
					'confirmTitle'    => __( 'Please confirm', 'sitepulse-health-monitor' ),
					'confirm'         => __( 'Confirm', 'sitepulse-health-monitor' ),
					'cancel'          => __( 'Cancel', 'sitepulse-health-monitor' ),
					'cancelScan'      => __( 'Cancel the running scan? Results found so far are kept, but no issue will be marked resolved by this scan.', 'sitepulse-health-monitor' ),
					'progress'        => __( '%1$d of %2$d tasks', 'sitepulse-health-monitor' ), // phpcs:ignore WordPress.WP.I18n.MissingTranslatorsComment -- Placeholders explained in the string.
					'copied'          => __( 'Copied to clipboard.', 'sitepulse-health-monitor' ),
				),
			)
		);
	}

	/**
	 * Screen setup for the issues list (screen options + bulk actions with redirect).
	 */
	public function load_issues(): void {
		add_screen_option(
			'per_page',
			array(
				'label'   => __( 'Issues per page', 'sitepulse-health-monitor' ),
				'default' => 20,
				'option'  => 'sitepulse_issues_per_page',
			)
		);
		$this->table = new Issues_List_Table();
		$this->table->process_bulk_action();
	}

	/**
	 * Persist the per-page screen option.
	 *
	 * @param mixed  $status Default.
	 * @param string $option Option name.
	 * @param mixed  $value  Value.
	 * @return mixed
	 */
	public function save_screen_option( $status, $option, $value ) {
		if ( 'sitepulse_issues_per_page' === $option ) {
			return max( 1, min( 200, (int) $value ) );
		}
		return $status;
	}

	/**
	 * Render a view inside the common page frame.
	 *
	 * @param string              $view View name.
	 * @param array<string,mixed> $vars Variables for the view.
	 */
	private function view( string $view, array $vars = array() ): void {
		if ( ! Security::current_user_can() ) {
			wp_die( esc_html__( 'You are not allowed to access this page.', 'sitepulse-health-monitor' ), 403 );
		}
		if ( ! Database::tables_exist() ) {
			Database::maybe_upgrade();
		}
		$current = $view;
		$notice  = $this->notice_from_query();
		extract( $vars, EXTR_SKIP ); // phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Limited, internal view variables.
		require SITEPULSE_DIR . 'admin/views/partials/header.php';
		require SITEPULSE_DIR . 'admin/views/' . $view . '.php';
		require SITEPULSE_DIR . 'admin/views/partials/footer.php';
	}

	/**
	 * Dashboard page.
	 */
	public function render_dashboard(): void {
		$this->view(
			'dashboard',
			array(
				'data'       => Reports::dashboard_data(),
				'onboarding' => ! get_user_meta( get_current_user_id(), 'sitepulse_onboarding_dismissed', true ),
			)
		);
	}

	/**
	 * Issues page (list or single issue).
	 */
	public function render_issues(): void {
		$issue_id = isset( $_GET['issue'] ) ? absint( $_GET['issue'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view parameter.
		if ( $issue_id ) {
			$issue = Issues::get( $issue_id );
			$this->view( 'issue-detail', array( 'issue' => $issue ) );
			return;
		}
		if ( ! $this->table ) {
			$this->table = new Issues_List_Table();
		}
		$this->table->prepare_items();
		$this->view( 'issues', array( 'table' => $this->table ) );
	}

	/**
	 * Scans page.
	 */
	public function render_scans(): void {
		$this->view(
			'scans',
			array(
				'data'     => Reports::dashboard_data(),
				'scans'    => Scanner::instance()->recent_scans( 50 ),
				'scanners' => Scanner::instance()->scanners(),
			)
		);
	}

	/**
	 * Logs page.
	 */
	public function render_logs(): void {
		$this->view( 'logs' );
	}

	/**
	 * Reports page.
	 */
	public function render_reports(): void {
		$this->view( 'reports', array( 'data' => Reports::dashboard_data() ) );
	}

	/**
	 * Settings page.
	 */
	public function render_settings(): void {
		$this->view( 'settings', array( 'settings' => Settings::all() ) );
	}

	/**
	 * Tools page.
	 */
	public function render_tools(): void {
		$this->view( 'tools' );
	}

	/**
	 * Map ?sitepulse_notice=code to a message. Only known codes are shown.
	 *
	 * @return array{type:string,message:string}|null
	 */
	private function notice_from_query(): ?array {
		$code = isset( $_GET['sitepulse_notice'] ) ? sanitize_key( wp_unslash( $_GET['sitepulse_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only.
		$n    = isset( $_GET['n'] ) ? absint( $_GET['n'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only.
		$map  = array(
			/* translators: %d: number of issues */
			'status_updated'   => array( 'success', sprintf( _n( '%d issue updated.', '%d issues updated.', $n, 'sitepulse-health-monitor' ), $n ) ),
			/* translators: %d: number of issues */
			'rechecked'        => array( 'success', sprintf( _n( '%d issue rechecked.', '%d issues rechecked.', $n, 'sitepulse-health-monitor' ), $n ) ),
			'recheck_resolved' => array( 'success', __( 'Rechecked: the problem is no longer present. The issue was marked resolved.', 'sitepulse-health-monitor' ) ),
			'recheck_present'  => array( 'warning', __( 'Rechecked: the problem is still present.', 'sitepulse-health-monitor' ) ),
			'recheck_unsupported' => array( 'info', __( 'This issue can only be verified by running a scan.', 'sitepulse-health-monitor' ) ),
			'recheck_error'    => array( 'error', __( 'The recheck could not be completed. The issue was left unchanged.', 'sitepulse-health-monitor' ) ),
			/* translators: %d: number of rows */
			'log_cleared'      => array( 'success', sprintf( _n( '%d log entry deleted.', '%d log entries deleted.', $n, 'sitepulse-health-monitor' ), $n ) ),
			'cache_reset'      => array( 'success', __( 'Link check cache cleared. The next scan will re-check every URL.', 'sitepulse-health-monitor' ) ),
			'tables_repaired'  => array( 'success', __( 'Database tables checked and repaired.', 'sitepulse-health-monitor' ) ),
			'data_deleted'     => array( 'success', __( 'All SitePulse issues, scans, logs and caches were deleted. Settings were kept.', 'sitepulse-health-monitor' ) ),
			'batch_run'        => array( 'success', __( 'One batch of the running scan was processed.', 'sitepulse-health-monitor' ) ),
			'scan_started'     => array( 'success', __( 'Scan started. It runs in the background in small batches; keep the dashboard open to speed it up.', 'sitepulse-health-monitor' ) ),
			'scan_running'     => array( 'warning', __( 'A scan is already running.', 'sitepulse-health-monitor' ) ),
			'scan_error'       => array( 'error', __( 'The scan could not be started. Check that at least one module is enabled in Settings.', 'sitepulse-health-monitor' ) ),
			'scan_cancelled'   => array( 'success', __( 'Scan cancelled.', 'sitepulse-health-monitor' ) ),
			'test_email_sent'  => array( 'success', __( 'Test email sent. If it does not arrive, check your spam folder and your site’s email configuration (an SMTP plugin is often needed).', 'sitepulse-health-monitor' ) ),
			'test_email_failed' => array( 'error', __( 'WordPress could not send the test email (wp_mail returned an error). Your site may need an SMTP plugin to send email.', 'sitepulse-health-monitor' ) ),
		);
		if ( ! isset( $map[ $code ] ) ) {
			return null;
		}
		return array(
			'type'    => $map[ $code ][0],
			'message' => $map[ $code ][1],
		);
	}

	/**
	 * Verify capability and nonce for a handler.
	 *
	 * @param string $action Nonce action.
	 */
	private function guard( string $action ): void {
		if ( ! Security::current_user_can() ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'sitepulse-health-monitor' ), 403 );
		}
		check_admin_referer( $action );
	}

	/**
	 * Redirect back to a SitePulse page with a notice code.
	 *
	 * @param string              $page   Page key.
	 * @param string              $notice Notice code.
	 * @param array<string,mixed> $args   Extra query args.
	 * @return never
	 */
	private function back( string $page, string $notice = '', array $args = array() ) {
		$url = add_query_arg( array_merge( array( 'page' => self::PAGES[ $page ] ?? self::PAGES['dashboard'] ), $notice ? array( 'sitepulse_notice' => $notice ) : array(), $args ), admin_url( 'admin.php' ) );
		wp_safe_redirect( $url );
		exit;
	}

	// phpcs:disable WordPress.Security.NonceVerification -- Every handler below calls $this->guard(), which verifies the capability and the nonce (check_admin_referer) before any input is read.

	/**
	 * CSV export.
	 */
	public function handle_export_csv(): void {
		$this->guard( 'sitepulse_export_csv' );
		$args = array(
			'status'   => isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '',
			'severity' => isset( $_GET['severity'] ) ? sanitize_key( wp_unslash( $_GET['severity'] ) ) : '',
			'scanner'  => isset( $_GET['scanner'] ) ? sanitize_key( wp_unslash( $_GET['scanner'] ) ) : '',
			'search'   => isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '',
		);
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="sitepulse-issues-' . gmdate( 'Y-m-d' ) . '.csv"' );
		header( 'X-Content-Type-Options: nosniff' );
		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streaming to the response.
		fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- UTF-8 BOM for spreadsheet apps.
		Reports::write_csv( $out, $args );
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		exit;
	}

	/**
	 * Printable / downloadable HTML report.
	 */
	public function handle_report(): void {
		$this->guard( 'sitepulse_report' );
		$html = Reports::render_html( Reports::report_data() );
		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'Content-Security-Policy: ' . Reports::report_csp() );
		if ( ! empty( $_GET['download'] ) ) {
			header( 'Content-Disposition: attachment; filename="sitepulse-report-' . gmdate( 'Y-m-d' ) . '.html"' );
		}
		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Every value is escaped inside Reports::render_html().
		exit;
	}

	/**
	 * Recheck (no-JS fallback and bulk).
	 */
	public function handle_recheck(): void {
		$this->guard( 'sitepulse_recheck' );
		$id     = isset( $_POST['issue'] ) ? absint( $_POST['issue'] ) : 0;
		$result = Scanner::instance()->recheck_issue( $id );
		$this->back( 'issues', 'recheck_' . $result['result'], array( 'issue' => $id ) );
	}

	/**
	 * Status change from the detail page.
	 */
	public function handle_issue_status(): void {
		$this->guard( 'sitepulse_issue_status' );
		$id     = isset( $_POST['issue'] ) ? absint( $_POST['issue'] ) : 0;
		$status = isset( $_POST['status'] ) ? sanitize_key( wp_unslash( $_POST['status'] ) ) : '';
		$n      = Issues::set_status( array( $id ), $status, get_current_user_id() );
		$this->back(
			'issues',
			'status_updated',
			array(
				'issue' => $id,
				'n'     => $n,
			)
		);
	}

	/**
	 * Hide the onboarding panel for this user.
	 */
	public function handle_dismiss_onboarding(): void {
		$this->guard( 'sitepulse_dismiss_onboarding' );
		update_user_meta( get_current_user_id(), 'sitepulse_onboarding_dismissed', 1 );
		$this->back( 'dashboard' );
	}

	/**
	 * Start a scan without JavaScript.
	 */
	public function handle_start_scan(): void {
		$this->guard( 'sitepulse_start_scan' );
		$modules = isset( $_POST['modules'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['modules'] ) ) : null;
		$result  = Scanner::instance()->start( 'manual', $modules ?: null );
		if ( is_wp_error( $result ) ) {
			$this->back( 'scans', 'sitepulse_scan_running' === $result->get_error_code() ? 'scan_running' : 'scan_error' );
		}
		$this->back( 'scans', 'scan_started' );
	}

	/**
	 * Cancel a scan without JavaScript.
	 */
	public function handle_cancel_scan(): void {
		$this->guard( 'sitepulse_cancel_scan' );
		$scan = Scanner::instance()->active_scan();
		if ( $scan ) {
			Scanner::instance()->cancel( (int) $scan->id );
		}
		$this->back( 'scans', 'scan_cancelled' );
	}

	/**
	 * Delete a single log row.
	 */
	public function handle_delete_log(): void {
		$this->guard( 'sitepulse_delete_log' );
		$id  = isset( $_POST['log'] ) ? absint( $_POST['log'] ) : 0;
		$tab = isset( $_POST['tab'] ) ? sanitize_key( wp_unslash( $_POST['tab'] ) ) : 'not_found';
		if ( $id ) {
			Logger::delete( $id );
		}
		$this->back(
			'logs',
			'log_cleared',
			array(
				'tab' => $tab,
				'n'   => $id ? 1 : 0,
			)
		);
	}

	/**
	 * Tools actions.
	 */
	public function handle_tools(): void {
		$this->guard( 'sitepulse_tools' );
		$tool = isset( $_POST['tool'] ) ? sanitize_key( wp_unslash( $_POST['tool'] ) ) : '';
		switch ( $tool ) {
			case 'clear_404':
				$this->back( 'logs', 'log_cleared', array( 'tab' => 'not_found', 'n' => Logger::clear( Logger::TYPE_404 ) ) );
				break;
			case 'clear_php':
				$this->back( 'logs', 'log_cleared', array( 'tab' => 'php', 'n' => Logger::clear( Logger::TYPE_PHP ) ) );
				break;
			case 'clear_vitals':
				$this->back( 'tools', 'log_cleared', array( 'n' => Logger::clear( Logger::TYPE_VITALS ) ) );
				break;
			case 'clear_events':
				$this->back( 'logs', 'log_cleared', array( 'tab' => 'activity', 'n' => Logger::clear( Logger::TYPE_EVENT ) ) );
				break;
			case 'reset_url_cache':
				Url_Store::reset_cache();
				$this->back( 'tools', 'cache_reset' );
				break;
			case 'repair_tables':
				Database::install();
				update_option( Database::VERSION_OPTION, SITEPULSE_DB_VERSION, true );
				$this->back( 'tools', 'tables_repaired' );
				break;
			case 'run_batch':
				Scanner::instance()->process_batch();
				$this->back( 'scans', 'batch_run' );
				break;
			case 'test_email':
				$sent = wp_mail(
					Settings::notification_email(),
					/* translators: %s: site name */
					sprintf( __( '[%s] SitePulse test email', 'sitepulse-health-monitor' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ),
					__( 'This is a test email from SitePulse. Notifications can be configured in SitePulse → Settings.', 'sitepulse-health-monitor' )
				);
				$this->back( 'settings', $sent ? 'test_email_sent' : 'test_email_failed' );
				break;
			case 'delete_all_data':
				$active = Scanner::instance()->active_scan();
				if ( $active ) {
					Scanner::instance()->cancel( (int) $active->id );
				}
				Database::truncate_all();
				delete_option( 'sitepulse_last_completed_scan' );
				delete_option( \SitePulse\Scanners\Performance_Scanner::SNAPSHOT_OPTION );
				$this->back( 'tools', 'data_deleted' );
				break;
		}
		$this->back( 'tools' );
	}
	// phpcs:enable WordPress.Security.NonceVerification
}
