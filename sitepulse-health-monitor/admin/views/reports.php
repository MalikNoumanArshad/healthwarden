<?php
/**
 * Reports view.
 *
 * @package SitePulse
 *
 * @var array<string,mixed> $data Dashboard data.
 */

use SitePulse\Reports;

defined( 'ABSPATH' ) || exit;

$sitepulse_report_url = wp_nonce_url( admin_url( 'admin-post.php?action=sitepulse_report' ), 'sitepulse_report' );
$sitepulse_download   = wp_nonce_url( admin_url( 'admin-post.php?action=sitepulse_report&download=1' ), 'sitepulse_report' );
$sitepulse_csv_active = wp_nonce_url( admin_url( 'admin-post.php?action=sitepulse_export_csv&status=active' ), 'sitepulse_export_csv' );
$sitepulse_csv_all    = wp_nonce_url( admin_url( 'admin-post.php?action=sitepulse_export_csv&status=all' ), 'sitepulse_export_csv' );
$sitepulse_csv_res    = wp_nonce_url( admin_url( 'admin-post.php?action=sitepulse_export_csv&status=resolved' ), 'sitepulse_export_csv' );
?>
<div class="sp-grid sp-three">
	<section class="sp-card sp-report-card">
		<h2 class="sp-card-title"><?php esc_html_e( 'Health report', 'sitepulse-health-monitor' ); ?></h2>
		<p><?php esc_html_e( 'A complete, printable report: health summary and score breakdown, all open issues with recommendations, issues resolved in the last 30 days, scan history and a configuration summary.', 'sitepulse-health-monitor' ); ?></p>
		<p>
			<a class="button button-primary" href="<?php echo esc_url( $sitepulse_report_url ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Open printable report', 'sitepulse-health-monitor' ); ?><span class="screen-reader-text"> <?php esc_html_e( '(opens in a new tab)', 'sitepulse-health-monitor' ); ?></span></a>
			<a class="button" href="<?php echo esc_url( $sitepulse_download ); ?>"><?php esc_html_e( 'Download HTML', 'sitepulse-health-monitor' ); ?></a>
		</p>
		<p class="description"><?php esc_html_e( 'PDF: open the printable report and choose “Save as PDF” in your browser’s print dialog. This works in all modern browsers without any external service.', 'sitepulse-health-monitor' ); ?></p>
	</section>
	<section class="sp-card sp-report-card">
		<h2 class="sp-card-title"><?php esc_html_e( 'Export issues (CSV)', 'sitepulse-health-monitor' ); ?></h2>
		<p><?php esc_html_e( 'Spreadsheet-friendly export for tracking work or sharing with your developer. Use the Issues screen to export a filtered selection.', 'sitepulse-health-monitor' ); ?></p>
		<ul class="sp-link-list">
			<li><a href="<?php echo esc_url( $sitepulse_csv_active ); ?>"><?php esc_html_e( 'Open issues', 'sitepulse-health-monitor' ); ?></a></li>
			<li><a href="<?php echo esc_url( $sitepulse_csv_res ); ?>"><?php esc_html_e( 'Resolved issues', 'sitepulse-health-monitor' ); ?></a></li>
			<li><a href="<?php echo esc_url( $sitepulse_csv_all ); ?>"><?php esc_html_e( 'All issues', 'sitepulse-health-monitor' ); ?></a></li>
		</ul>
	</section>
	<section class="sp-card sp-report-card">
		<h2 class="sp-card-title"><?php esc_html_e( 'At a glance', 'sitepulse-health-monitor' ); ?></h2>
		<?php if ( $data['has_scanned'] ) : ?>
			<p class="sp-big-number"><?php echo esc_html( (string) $data['score']['score'] ); ?><span>/100</span></p>
			<p>
				<?php
				printf(
					/* translators: 1: critical, 2: high, 3: medium, 4: low */
					esc_html__( '%1$d critical, %2$d high, %3$d medium and %4$d low severity issues open.', 'sitepulse-health-monitor' ),
					(int) $data['summary']['critical'],
					(int) $data['summary']['high'],
					(int) $data['summary']['medium'],
					(int) $data['summary']['low']
				);
				?>
			</p>
			<p class="description"><?php echo esc_html( sprintf( /* translators: %s: date */ __( 'Last completed scan: %s', 'sitepulse-health-monitor' ), $data['last_scan']['finished'] ) ); ?></p>
		<?php else : ?>
			<p><?php esc_html_e( 'Run a scan first to generate meaningful reports.', 'sitepulse-health-monitor' ); ?></p>
		<?php endif; ?>
	</section>
</div>

<section class="sp-card" aria-labelledby="sp-config-title">
	<h2 class="sp-card-title" id="sp-config-title"><?php esc_html_e( 'Website configuration summary', 'sitepulse-health-monitor' ); ?></h2>
	<table class="widefat striped sp-kv">
		<tbody>
		<?php foreach ( Reports::configuration_summary() as $sitepulse_label => $sitepulse_value ) : ?>
			<tr><th scope="row"><?php echo esc_html( $sitepulse_label ); ?></th><td><?php echo esc_html( $sitepulse_value ); ?></td></tr>
		<?php endforeach; ?>
		</tbody>
	</table>
</section>
