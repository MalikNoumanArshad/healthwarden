<?php
/**
 * Reports view.
 *
 * @package HealthWarden
 *
 * @var array<string,mixed> $data Dashboard data.
 */

use HealthWarden\Reports;

defined( 'ABSPATH' ) || exit;

$healthwarden_report_url = wp_nonce_url( admin_url( 'admin-post.php?action=healthwarden_report' ), 'healthwarden_report' );
$healthwarden_download   = wp_nonce_url( admin_url( 'admin-post.php?action=healthwarden_report&download=1' ), 'healthwarden_report' );
$healthwarden_csv_active = wp_nonce_url( admin_url( 'admin-post.php?action=healthwarden_export_csv&status=active' ), 'healthwarden_export_csv' );
$healthwarden_csv_all    = wp_nonce_url( admin_url( 'admin-post.php?action=healthwarden_export_csv&status=all' ), 'healthwarden_export_csv' );
$healthwarden_csv_res    = wp_nonce_url( admin_url( 'admin-post.php?action=healthwarden_export_csv&status=resolved' ), 'healthwarden_export_csv' );
?>
<div class="sp-grid sp-three">
	<section class="sp-card sp-report-card">
		<h2 class="sp-card-title"><?php esc_html_e( 'Health report', 'healthwarden' ); ?></h2>
		<p><?php esc_html_e( 'A complete, printable report: health summary and score breakdown, all open issues with recommendations, issues resolved in the last 30 days, scan history and a configuration summary.', 'healthwarden' ); ?></p>
		<p>
			<a class="button button-primary" href="<?php echo esc_url( $healthwarden_report_url ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Open printable report', 'healthwarden' ); ?><span class="screen-reader-text"> <?php esc_html_e( '(opens in a new tab)', 'healthwarden' ); ?></span></a>
			<a class="button" href="<?php echo esc_url( $healthwarden_download ); ?>"><?php esc_html_e( 'Download HTML', 'healthwarden' ); ?></a>
		</p>
		<p class="description"><?php esc_html_e( 'PDF: open the printable report and choose “Save as PDF” in your browser’s print dialog. This works in all modern browsers without any external service.', 'healthwarden' ); ?></p>
	</section>
	<section class="sp-card sp-report-card">
		<h2 class="sp-card-title"><?php esc_html_e( 'Export issues (CSV)', 'healthwarden' ); ?></h2>
		<p><?php esc_html_e( 'Spreadsheet-friendly export for tracking work or sharing with your developer. Use the Issues screen to export a filtered selection.', 'healthwarden' ); ?></p>
		<ul class="sp-link-list">
			<li><a href="<?php echo esc_url( $healthwarden_csv_active ); ?>"><?php esc_html_e( 'Open issues', 'healthwarden' ); ?></a></li>
			<li><a href="<?php echo esc_url( $healthwarden_csv_res ); ?>"><?php esc_html_e( 'Resolved issues', 'healthwarden' ); ?></a></li>
			<li><a href="<?php echo esc_url( $healthwarden_csv_all ); ?>"><?php esc_html_e( 'All issues', 'healthwarden' ); ?></a></li>
		</ul>
	</section>
	<section class="sp-card sp-report-card">
		<h2 class="sp-card-title"><?php esc_html_e( 'At a glance', 'healthwarden' ); ?></h2>
		<?php if ( $data['has_scanned'] ) : ?>
			<p class="sp-big-number"><?php echo esc_html( (string) $data['score']['score'] ); ?><span>/100</span></p>
			<p>
				<?php
				printf(
					/* translators: 1: critical, 2: high, 3: medium, 4: low */
					esc_html__( '%1$d critical, %2$d high, %3$d medium and %4$d low severity issues open.', 'healthwarden' ),
					(int) $data['summary']['critical'],
					(int) $data['summary']['high'],
					(int) $data['summary']['medium'],
					(int) $data['summary']['low']
				);
				?>
			</p>
			<p class="description"><?php echo esc_html( sprintf( /* translators: %s: date */ __( 'Last completed scan: %s', 'healthwarden' ), $data['last_scan']['finished'] ) ); ?></p>
		<?php else : ?>
			<p><?php esc_html_e( 'Run a scan first to generate meaningful reports.', 'healthwarden' ); ?></p>
		<?php endif; ?>
	</section>
</div>

<section class="sp-card" aria-labelledby="sp-config-title">
	<h2 class="sp-card-title" id="sp-config-title"><?php esc_html_e( 'Website configuration summary', 'healthwarden' ); ?></h2>
	<table class="widefat striped sp-kv">
		<tbody>
		<?php foreach ( Reports::configuration_summary() as $healthwarden_label => $healthwarden_value ) : ?>
			<tr><th scope="row"><?php echo esc_html( $healthwarden_label ); ?></th><td><?php echo esc_html( $healthwarden_value ); ?></td></tr>
		<?php endforeach; ?>
		</tbody>
	</table>
</section>
