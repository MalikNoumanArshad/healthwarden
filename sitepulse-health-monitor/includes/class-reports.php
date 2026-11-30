<?php
/**
 * Dashboard data, printable HTML report and CSV export.
 *
 * @package SitePulse
 */

namespace SitePulse;

defined( 'ABSPATH' ) || exit;

/**
 * Builds read-only views of SitePulse data.
 */
final class Reports {

	/**
	 * The report's only script; allowed by a CSP hash instead of 'unsafe-inline'.
	 */
	public const PRINT_SCRIPT = "document.getElementById('sp-print').addEventListener('click',function(){window.print();});";

	/**
	 * Content-Security-Policy for the standalone report.
	 *
	 * @return string
	 */
	public static function report_csp(): string {
		$hash = base64_encode( hash( 'sha256', self::PRINT_SCRIPT, true ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- CSP hash format.
		return "default-src 'none'; style-src 'unsafe-inline'; script-src 'sha256-" . $hash . "'; img-src data:; base-uri 'none'; form-action 'none'";
	}

	/**
	 * Format a UTC MySQL datetime in the site's timezone.
	 *
	 * @param string|null $gmt UTC datetime.
	 * @return string
	 */
	public static function format_date( ?string $gmt ): string {
		if ( empty( $gmt ) ) {
			return '';
		}
		return (string) get_date_from_gmt( $gmt, get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) );
	}

	/**
	 * "5 minutes ago" style label.
	 *
	 * @param string|null $gmt UTC datetime.
	 * @return string
	 */
	public static function human_ago( ?string $gmt ): string {
		if ( empty( $gmt ) ) {
			return '';
		}
		$time = strtotime( $gmt . ' UTC' );
		/* translators: %s: human time difference */
		return sprintf( __( '%s ago', 'sitepulse-health-monitor' ), human_time_diff( $time, time() ) );
	}

	/**
	 * Everything the dashboard needs.
	 *
	 * @return array<string,mixed>
	 */
	public static function dashboard_data(): array {
		$scanner   = Scanner::instance();
		$score     = Health_Score::calculate();
		$summary   = Issues::summary();
		$completed = $scanner->recent_scans( 20, 'completed' );
		$last      = $completed[0] ?? null;
		$active    = $scanner->active_scan();
		$schedule  = Scheduler::status();
		$labels    = Issues::category_labels();
		$by_cat    = Issues::active_by_category();

		$categories = array();
		foreach ( $labels as $id => $label ) {
			$counts       = $by_cat[ $id ] ?? array();
			$categories[] = array(
				'id'      => $id,
				'label'   => $label,
				'counts'  => $counts,
				'total'   => array_sum( $counts ),
				'enabled' => Settings::module_enabled( $id ),
			);
		}

		$trend = array();
		foreach ( array_reverse( $completed ) as $scan ) {
			$trend[] = array(
				'id'    => (int) $scan->id,
				'score' => (int) $scan->health_score,
				'date'  => (string) get_date_from_gmt( $scan->finished_at, get_option( 'date_format' ) ),
			);
		}

		$history = array();
		foreach ( $scanner->recent_scans( 10 ) as $scan ) {
			$history[] = array(
				'id'       => (int) $scan->id,
				'status'   => (string) $scan->status,
				'trigger'  => (string) $scan->trigger_type,
				'started'  => self::format_date( $scan->started_at ),
				'duration' => $scan->finished_at ? human_time_diff( strtotime( $scan->started_at . ' UTC' ), strtotime( $scan->finished_at . ' UTC' ) ) : '',
				'score'    => null === $scan->health_score ? null : (int) $scan->health_score,
				'requests' => (int) ( $scan->stats['requests'] ?? 0 ),
				'modules'  => $scan->modules,
			);
		}

		$resolved_30 = Issues::query(
			array(
				'status'         => 'resolved',
				'resolved_since' => Database::now( -30 * DAY_IN_SECONDS ),
				'per_page'       => 1,
			)
		)['total'];

		return array(
			'score'       => $score,
			'summary'     => $summary,
			'resolved_30' => $resolved_30,
			'categories'  => $categories,
			'passed'      => $last ? (int) ( $last->stats['passed'] ?? 0 ) : null,
			'checked'     => $last ? (int) ( $last->stats['checked'] ?? 0 ) : null,
			'last_scan'   => $last ? array(
				'id'       => (int) $last->id,
				'finished' => self::format_date( $last->finished_at ),
				'ago'      => self::human_ago( $last->finished_at ),
				'score'    => (int) $last->health_score,
			) : null,
			'active_scan' => $scanner->progress( $active ),
			'schedule'    => array(
				'frequency'     => $schedule['schedule'],
				'next'          => $schedule['next_scan'] ? (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $schedule['next_scan'] ) : null,
				'cron_disabled' => $schedule['cron_disabled'],
				'overdue'       => $schedule['overdue'],
			),
			'trend'       => $trend,
			'history'     => $history,
			'has_scanned' => null !== $last,
		);
	}

	/**
	 * Configuration summary (no secrets, no absolute paths).
	 *
	 * @return array<string,string>
	 */
	public static function configuration_summary(): array {
		global $wp_version, $wpdb;
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$theme    = wp_get_theme();
		$snapshot = get_option( Scanners\Performance_Scanner::SNAPSHOT_OPTION, array() );
		$db       = defined( 'DB_ENGINE' ) && 'sqlite' === DB_ENGINE ? 'SQLite' : 'MySQL/MariaDB ' . $wpdb->db_version();
		$yes      = __( 'Yes', 'sitepulse-health-monitor' );
		$no       = __( 'No', 'sitepulse-health-monitor' );

		$summary = array(
			__( 'Site address', 'sitepulse-health-monitor' )        => home_url( '/' ),
			__( 'WordPress version', 'sitepulse-health-monitor' )   => (string) $wp_version,
			__( 'PHP version', 'sitepulse-health-monitor' )         => PHP_VERSION,
			__( 'Database', 'sitepulse-health-monitor' )            => $db,
			__( 'Multisite', 'sitepulse-health-monitor' )           => is_multisite() ? $yes : $no,
			__( 'HTTPS', 'sitepulse-health-monitor' )               => 'https' === wp_parse_url( home_url(), PHP_URL_SCHEME ) ? $yes : $no,
			__( 'Environment type', 'sitepulse-health-monitor' )    => wp_get_environment_type(),
			__( 'Active theme', 'sitepulse-health-monitor' )        => $theme->get( 'Name' ) . ' ' . $theme->get( 'Version' ),
			__( 'Installed plugins', 'sitepulse-health-monitor' )   => (string) count( get_plugins() ),
			__( 'Active plugins', 'sitepulse-health-monitor' )      => (string) count( (array) get_option( 'active_plugins', array() ) ),
			__( 'PHP memory limit', 'sitepulse-health-monitor' )    => (string) ini_get( 'memory_limit' ),
			__( 'Max execution time', 'sitepulse-health-monitor' )  => (string) ini_get( 'max_execution_time' ),
			__( 'Permalink structure', 'sitepulse-health-monitor' ) => (string) get_option( 'permalink_structure' ) ?: __( 'Plain', 'sitepulse-health-monitor' ),
			__( 'WP-Cron', 'sitepulse-health-monitor' )             => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ? __( 'Disabled (server cron expected)', 'sitepulse-health-monitor' ) : __( 'Enabled', 'sitepulse-health-monitor' ),
			__( 'Persistent object cache', 'sitepulse-health-monitor' ) => wp_using_ext_object_cache() ? $yes : $no,
			__( 'Debug mode', 'sitepulse-health-monitor' )          => defined( 'WP_DEBUG' ) && WP_DEBUG ? $yes : $no,
		);
		if ( isset( $snapshot['autoload_bytes'] ) ) {
			$summary[ __( 'Autoloaded options', 'sitepulse-health-monitor' ) ] = size_format( (int) $snapshot['autoload_bytes'], 1 );
		}
		if ( ! empty( $snapshot['database_size'] ) ) {
			$summary[ __( 'Database size', 'sitepulse-health-monitor' ) ] = size_format( (int) $snapshot['database_size'], 1 );
		}
		if ( isset( $snapshot['response']['median_ms'] ) && null !== $snapshot['response']['median_ms'] ) {
			$summary[ __( 'Home page server response (median of 3)', 'sitepulse-health-monitor' ) ] = sprintf( '%s ms', number_format_i18n( (int) $snapshot['response']['median_ms'] ) );
		}
		return $summary;
	}

	/**
	 * Data for the full report.
	 *
	 * @return array<string,mixed>
	 */
	public static function report_data(): array {
		$active   = Issues::query(
			array(
				'status'   => 'active',
				'orderby'  => 'severity',
				'per_page' => 1000,
			)
		);
		$resolved = Issues::query(
			array(
				'status'         => 'resolved',
				'resolved_since' => Database::now( -30 * DAY_IN_SECONDS ),
				'orderby'        => 'resolved_at',
				'per_page'       => 200,
			)
		);
		return array(
			'generated'     => wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ),
			'site_name'     => get_bloginfo( 'name' ),
			'dashboard'     => self::dashboard_data(),
			'active'        => $active,
			'resolved'      => $resolved,
			'configuration' => self::configuration_summary(),
			'scans'         => Scanner::instance()->recent_scans( 20 ),
		);
	}

	/**
	 * Standalone, printable HTML report. All dynamic values are escaped.
	 *
	 * @param array<string,mixed> $data Report data.
	 * @return string
	 */
	public static function render_html( array $data ): string {
		$severity_labels = Issues::severity_labels();
		$category_labels = Issues::category_labels();
		$score           = $data['dashboard']['score'];
		$summary         = $data['dashboard']['summary'];

		ob_start();
		?>
<!DOCTYPE html>
<html lang="<?php echo esc_attr( get_bloginfo( 'language' ) ); ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?php echo esc_html( sprintf( /* translators: %s: site name */ __( 'SitePulse health report – %s', 'sitepulse-health-monitor' ), $data['site_name'] ) ); ?></title>
<style>
:root{--ink:#1d2327;--muted:#50575e;--line:#dcdcde;--crit:#b32d2e;--high:#d63638;--med:#b26200;--low:#2271b1;--ok:#008a20}
*{box-sizing:border-box}body{font:14px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Oxygen-Sans,Ubuntu,Cantarell,"Helvetica Neue",sans-serif;color:var(--ink);background:#fff;margin:0;padding:32px;max-width:1100px;margin:auto}
h1{font-size:24px;margin:0 0 4px}h2{font-size:18px;margin:32px 0 8px;border-bottom:2px solid var(--line);padding-bottom:6px}
.muted{color:var(--muted)}.cards{display:grid;grid-template-columns:repeat(auto-fit,minmax(140px,1fr));gap:12px;margin-top:16px}
.card{border:1px solid var(--line);border-radius:6px;padding:12px}.card b{display:block;font-size:24px}
table{width:100%;border-collapse:collapse;margin-top:8px}th,td{text-align:left;vertical-align:top;padding:6px 8px;border-bottom:1px solid var(--line)}th{background:#f6f7f7}
.sev{font-weight:600;white-space:nowrap}.sev-critical{color:var(--crit)}.sev-high{color:var(--high)}.sev-medium{color:var(--med)}.sev-low{color:var(--low)}.sev-info{color:var(--muted)}
.url{word-break:break-all;font-size:12px;color:var(--muted)}.actions{margin:16px 0}button{font:inherit;padding:6px 14px;cursor:pointer}
@media print{.actions{display:none}body{padding:0}h2{break-after:avoid}tr{break-inside:avoid}}
</style>
</head>
<body>
<div class="actions"><button type="button" id="sp-print"><?php esc_html_e( 'Print or save as PDF', 'sitepulse-health-monitor' ); ?></button></div>
<script><?php echo self::PRINT_SCRIPT; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Constant, allowed by its CSP hash. ?></script>
<h1><?php echo esc_html( sprintf( /* translators: %s: site name */ __( 'Website health report: %s', 'sitepulse-health-monitor' ), $data['site_name'] ) ); ?></h1>
<div class="muted"><?php echo esc_html( sprintf( /* translators: %s: date */ __( 'Generated %s by SitePulse', 'sitepulse-health-monitor' ), $data['generated'] ) ); ?></div>

<h2><?php esc_html_e( 'Current health summary', 'sitepulse-health-monitor' ); ?></h2>
<div class="cards">
	<div class="card"><?php esc_html_e( 'Health score', 'sitepulse-health-monitor' ); ?><b><?php echo esc_html( (string) $score['score'] ); ?>/100</b></div>
	<?php foreach ( array( 'critical', 'high', 'medium', 'low' ) as $sev ) : ?>
	<div class="card"><?php echo esc_html( $severity_labels[ $sev ] ); ?><b class="sev-<?php echo esc_attr( $sev ); ?>"><?php echo esc_html( (string) $summary[ $sev ] ); ?></b></div>
	<?php endforeach; ?>
	<div class="card"><?php esc_html_e( 'Resolved (30 days)', 'sitepulse-health-monitor' ); ?><b class="sev-ok"><?php echo esc_html( (string) $data['dashboard']['resolved_30'] ); ?></b></div>
</div>
<p class="muted"><?php echo esc_html( $data['dashboard']['last_scan'] ? sprintf( /* translators: %s: date */ __( 'Last completed scan: %s', 'sitepulse-health-monitor' ), $data['dashboard']['last_scan']['finished'] ) : __( 'No scan has completed yet.', 'sitepulse-health-monitor' ) ); ?></p>

<h3><?php esc_html_e( 'How the score is calculated', 'sitepulse-health-monitor' ); ?></h3>
<p class="muted"><?php echo esc_html( sprintf( /* translators: 1-4: points, 5: cap */ __( 'The score starts at 100. Each open issue deducts points by severity (critical %1$s, high %2$s, medium %3$s, low %4$s, informational 0). Each category deducts at most %5$s points.', 'sitepulse-health-monitor' ), $score['weights']['critical'], $score['weights']['high'], $score['weights']['medium'], $score['weights']['low'], $score['cap'] ) ); ?></p>
<?php if ( ! empty( $score['deductions'] ) ) : ?>
<table><thead><tr><th><?php esc_html_e( 'Category', 'sitepulse-health-monitor' ); ?></th><th><?php esc_html_e( 'Open issues', 'sitepulse-health-monitor' ); ?></th><th><?php esc_html_e( 'Points deducted', 'sitepulse-health-monitor' ); ?></th></tr></thead><tbody>
	<?php foreach ( $score['deductions'] as $row ) : ?>
<tr><td><?php echo esc_html( $row['label'] ); ?></td><td><?php echo esc_html( (string) array_sum( $row['counts'] ) ); ?></td><td><?php echo esc_html( (string) $row['applied'] . ( $row['capped'] ? ' ' . __( '(capped)', 'sitepulse-health-monitor' ) : '' ) ); ?></td></tr>
	<?php endforeach; ?>
</tbody></table>
<?php endif; ?>

<h2><?php esc_html_e( 'Detected issues and recommendations', 'sitepulse-health-monitor' ); ?></h2>
<?php if ( empty( $data['active']['rows'] ) ) : ?>
<p><?php esc_html_e( 'No open issues.', 'sitepulse-health-monitor' ); ?></p>
<?php else : ?>
<p class="muted"><?php echo esc_html( sprintf( /* translators: %d: count */ _n( '%d open issue, most severe first.', '%d open issues, most severe first.', (int) $data['active']['total'], 'sitepulse-health-monitor' ), (int) $data['active']['total'] ) ); ?></p>
<table><thead><tr><th><?php esc_html_e( 'Severity', 'sitepulse-health-monitor' ); ?></th><th><?php esc_html_e( 'Issue', 'sitepulse-health-monitor' ); ?></th><th><?php esc_html_e( 'Recommended action', 'sitepulse-health-monitor' ); ?></th></tr></thead><tbody>
	<?php foreach ( $data['active']['rows'] as $issue ) : ?>
<tr>
	<td class="sev sev-<?php echo esc_attr( $issue->severity ); ?>"><?php echo esc_html( $severity_labels[ $issue->severity ] ?? $issue->severity ); ?></td>
	<td><strong><?php echo esc_html( $issue->title ); ?></strong><br><span class="muted"><?php echo esc_html( $category_labels[ $issue->scanner ] ?? $issue->scanner ); ?></span>
		<?php if ( $issue->affected_url ) : ?><div class="url"><?php echo esc_html( $issue->affected_url ); ?></div><?php endif; ?></td>
	<td><?php echo esc_html( $issue->recommendation ); ?></td>
</tr>
	<?php endforeach; ?>
</tbody></table>
<?php endif; ?>

<h2><?php esc_html_e( 'Resolved in the last 30 days', 'sitepulse-health-monitor' ); ?></h2>
<?php if ( empty( $data['resolved']['rows'] ) ) : ?>
<p class="muted"><?php esc_html_e( 'No issues were resolved in the last 30 days.', 'sitepulse-health-monitor' ); ?></p>
<?php else : ?>
<table><thead><tr><th><?php esc_html_e( 'Issue', 'sitepulse-health-monitor' ); ?></th><th><?php esc_html_e( 'Resolved', 'sitepulse-health-monitor' ); ?></th><th><?php esc_html_e( 'How', 'sitepulse-health-monitor' ); ?></th></tr></thead><tbody>
	<?php foreach ( $data['resolved']['rows'] as $issue ) : ?>
<tr><td><?php echo esc_html( $issue->title ); ?></td><td><?php echo esc_html( self::format_date( $issue->resolved_at ) ); ?></td><td><?php echo esc_html( Issues::resolution_label( $issue->resolution ) ); ?></td></tr>
	<?php endforeach; ?>
</tbody></table>
<?php endif; ?>

<h2><?php esc_html_e( 'Scan history', 'sitepulse-health-monitor' ); ?></h2>
<table><thead><tr><th>#</th><th><?php esc_html_e( 'Started', 'sitepulse-health-monitor' ); ?></th><th><?php esc_html_e( 'Status', 'sitepulse-health-monitor' ); ?></th><th><?php esc_html_e( 'Score', 'sitepulse-health-monitor' ); ?></th><th><?php esc_html_e( 'URL requests', 'sitepulse-health-monitor' ); ?></th></tr></thead><tbody>
<?php foreach ( $data['scans'] as $scan ) : ?>
<tr><td><?php echo esc_html( (string) $scan->id ); ?></td><td><?php echo esc_html( self::format_date( $scan->started_at ) ); ?></td><td><?php echo esc_html( self::scan_status_label( (string) $scan->status ) ); ?></td><td><?php echo esc_html( null === $scan->health_score ? '–' : (string) $scan->health_score ); ?></td><td><?php echo esc_html( (string) (int) ( $scan->stats['requests'] ?? 0 ) ); ?></td></tr>
<?php endforeach; ?>
</tbody></table>

<h2><?php esc_html_e( 'Website configuration', 'sitepulse-health-monitor' ); ?></h2>
<table><tbody>
<?php foreach ( $data['configuration'] as $label => $value ) : ?>
<tr><th scope="row" style="width:35%"><?php echo esc_html( $label ); ?></th><td><?php echo esc_html( $value ); ?></td></tr>
<?php endforeach; ?>
</tbody></table>
<p class="muted"><?php esc_html_e( 'SitePulse reports and recommends; it never changes your site automatically.', 'sitepulse-health-monitor' ); ?></p>
</body>
</html>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Translated scan status.
	 *
	 * @param string $status Status.
	 * @return string
	 */
	public static function scan_status_label( string $status ): string {
		$labels = array(
			'running'   => __( 'Running', 'sitepulse-health-monitor' ),
			'completed' => __( 'Completed', 'sitepulse-health-monitor' ),
			'cancelled' => __( 'Cancelled', 'sitepulse-health-monitor' ),
			'failed'    => __( 'Failed', 'sitepulse-health-monitor' ),
		);
		return $labels[ $status ] ?? $status;
	}

	/**
	 * Write issues as CSV to a stream.
	 *
	 * @param resource            $stream Output stream.
	 * @param array<string,mixed> $args   Issues::query() filters.
	 * @return int Rows written.
	 */
	public static function write_csv( $stream, array $args ): int {
		$severity = Issues::severity_labels();
		$status   = Issues::status_labels();
		$category = Issues::category_labels();
		$header   = array( 'ID', __( 'Title', 'sitepulse-health-monitor' ), __( 'Category', 'sitepulse-health-monitor' ), __( 'Severity', 'sitepulse-health-monitor' ), __( 'Status', 'sitepulse-health-monitor' ), __( 'Affected URL', 'sitepulse-health-monitor' ), __( 'Source', 'sitepulse-health-monitor' ), __( 'Description', 'sitepulse-health-monitor' ), __( 'Recommended action', 'sitepulse-health-monitor' ), __( 'First detected (UTC)', 'sitepulse-health-monitor' ), __( 'Last checked (UTC)', 'sitepulse-health-monitor' ), __( 'Resolved (UTC)', 'sitepulse-health-monitor' ) );
		fputcsv( $stream, $header, ',', '"', '' );

		$page    = 1;
		$written = 0;
		do {
			$result = Issues::query( array_merge( $args, array( 'per_page' => 500, 'page' => $page ) ) );
			foreach ( $result['rows'] as $issue ) {
				$source = '';
				if ( 'post' === $issue->object_type && $issue->object_id ) {
					$source = (string) ( $issue->details['source_title'] ?? '' ) . ' (#' . (int) $issue->object_id . ')';
				} elseif ( $issue->object_ref ) {
					$source = (string) $issue->object_ref;
				}
				$row = array(
					(int) $issue->id,
					$issue->title,
					$category[ $issue->scanner ] ?? $issue->scanner,
					$severity[ $issue->severity ] ?? $issue->severity,
					$status[ $issue->status ] ?? $issue->status,
					(string) $issue->affected_url,
					$source,
					(string) $issue->description,
					(string) $issue->recommendation,
					(string) $issue->first_detected,
					(string) $issue->last_checked,
					(string) $issue->resolved_at,
				);
				fputcsv( $stream, array_map( array( __CLASS__, 'csv_safe' ), $row ), ',', '"', '' );
				++$written;
			}
			++$page;
		} while ( count( $result['rows'] ) === 500 );
		return $written;
	}

	/**
	 * Neutralise spreadsheet formula injection.
	 *
	 * @param mixed $value Cell value.
	 * @return string
	 */
	public static function csv_safe( $value ): string {
		$value = (string) $value;
		// Spreadsheet apps ignore leading whitespace before a formula, so check the first visible character too.
		$visible = ltrim( $value, " \t\r\n" );
		if ( '' !== $visible && ( in_array( $visible[0], array( '=', '+', '-', '@' ), true ) || in_array( $value[0], array( "\t", "\r" ), true ) ) ) {
			$value = "'" . $value;
		}
		return $value;
	}
}
