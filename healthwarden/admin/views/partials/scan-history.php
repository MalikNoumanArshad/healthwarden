<?php
/**
 * Scan history table.
 *
 * @package HealthWarden
 *
 * @var array<string,mixed> $data Dashboard data.
 */

use HealthWarden\Issues;
use HealthWarden\Reports;

defined( 'ABSPATH' ) || exit;

$healthwarden_cat_labels = Issues::category_labels();
?>
<?php if ( empty( $data['history'] ) ) : ?>
	<p class="sp-empty"><?php esc_html_e( 'No scans yet.', 'healthwarden' ); ?></p>
<?php else : ?>
	<div class="sp-table-scroll">
	<table class="widefat striped sp-compact">
		<thead>
			<tr>
				<th scope="col">#</th>
				<th scope="col"><?php esc_html_e( 'Started', 'healthwarden' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Trigger', 'healthwarden' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Status', 'healthwarden' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Duration', 'healthwarden' ); ?></th>
				<th scope="col"><?php esc_html_e( 'URL requests', 'healthwarden' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Score', 'healthwarden' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Modules', 'healthwarden' ); ?></th>
			</tr>
		</thead>
		<tbody>
		<?php foreach ( $data['history'] as $healthwarden_scan ) : ?>
			<tr>
				<td><?php echo esc_html( (string) $healthwarden_scan['id'] ); ?></td>
				<td><?php echo esc_html( $healthwarden_scan['started'] ); ?></td>
				<td><?php echo esc_html( array( 'manual' => __( 'Manual', 'healthwarden' ), 'scheduled' => __( 'Scheduled', 'healthwarden' ), 'cli' => 'WP-CLI' )[ $healthwarden_scan['trigger'] ] ?? $healthwarden_scan['trigger'] ); ?></td>
				<td><span class="sp-scan-status sp-scan-<?php echo esc_attr( $healthwarden_scan['status'] ); ?>"><?php echo esc_html( Reports::scan_status_label( $healthwarden_scan['status'] ) ); ?></span></td>
				<td><?php echo esc_html( $healthwarden_scan['duration'] ?: '–' ); ?></td>
				<td><?php echo esc_html( number_format_i18n( $healthwarden_scan['requests'] ) ); ?></td>
				<td><?php echo null === $healthwarden_scan['score'] ? '–' : esc_html( (string) $healthwarden_scan['score'] ); ?></td>
				<td class="sp-modules-cell"><?php echo esc_html( count( $healthwarden_scan['modules'] ) === count( $healthwarden_cat_labels ) ? __( 'All', 'healthwarden' ) : implode( ', ', array_map( static fn( $m ) => $healthwarden_cat_labels[ $m ] ?? $m, $healthwarden_scan['modules'] ) ) ); ?></td>
			</tr>
		<?php endforeach; ?>
		</tbody>
	</table>
	</div>
<?php endif; ?>
