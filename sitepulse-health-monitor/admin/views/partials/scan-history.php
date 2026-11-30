<?php
/**
 * Scan history table.
 *
 * @package SitePulse
 *
 * @var array<string,mixed> $data Dashboard data.
 */

use SitePulse\Issues;
use SitePulse\Reports;

defined( 'ABSPATH' ) || exit;

$sitepulse_cat_labels = Issues::category_labels();
?>
<?php if ( empty( $data['history'] ) ) : ?>
	<p class="sp-empty"><?php esc_html_e( 'No scans yet.', 'sitepulse-health-monitor' ); ?></p>
<?php else : ?>
	<div class="sp-table-scroll">
	<table class="widefat striped sp-compact">
		<thead>
			<tr>
				<th scope="col">#</th>
				<th scope="col"><?php esc_html_e( 'Started', 'sitepulse-health-monitor' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Trigger', 'sitepulse-health-monitor' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Status', 'sitepulse-health-monitor' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Duration', 'sitepulse-health-monitor' ); ?></th>
				<th scope="col"><?php esc_html_e( 'URL requests', 'sitepulse-health-monitor' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Score', 'sitepulse-health-monitor' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Modules', 'sitepulse-health-monitor' ); ?></th>
			</tr>
		</thead>
		<tbody>
		<?php foreach ( $data['history'] as $sitepulse_scan ) : ?>
			<tr>
				<td><?php echo esc_html( (string) $sitepulse_scan['id'] ); ?></td>
				<td><?php echo esc_html( $sitepulse_scan['started'] ); ?></td>
				<td><?php echo esc_html( array( 'manual' => __( 'Manual', 'sitepulse-health-monitor' ), 'scheduled' => __( 'Scheduled', 'sitepulse-health-monitor' ), 'cli' => 'WP-CLI' )[ $sitepulse_scan['trigger'] ] ?? $sitepulse_scan['trigger'] ); ?></td>
				<td><span class="sp-scan-status sp-scan-<?php echo esc_attr( $sitepulse_scan['status'] ); ?>"><?php echo esc_html( Reports::scan_status_label( $sitepulse_scan['status'] ) ); ?></span></td>
				<td><?php echo esc_html( $sitepulse_scan['duration'] ?: '–' ); ?></td>
				<td><?php echo esc_html( number_format_i18n( $sitepulse_scan['requests'] ) ); ?></td>
				<td><?php echo null === $sitepulse_scan['score'] ? '–' : esc_html( (string) $sitepulse_scan['score'] ); ?></td>
				<td class="sp-modules-cell"><?php echo esc_html( count( $sitepulse_scan['modules'] ) === count( $sitepulse_cat_labels ) ? __( 'All', 'sitepulse-health-monitor' ) : implode( ', ', array_map( static fn( $m ) => $sitepulse_cat_labels[ $m ] ?? $m, $sitepulse_scan['modules'] ) ) ); ?></td>
			</tr>
		<?php endforeach; ?>
		</tbody>
	</table>
	</div>
<?php endif; ?>
