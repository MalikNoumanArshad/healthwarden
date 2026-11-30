<?php
/**
 * Dashboard view.
 *
 * @package SitePulse
 *
 * @var array<string,mixed> $data       Dashboard data.
 * @var bool                $onboarding Show onboarding.
 */

use SitePulse\Admin\Admin;
use SitePulse\Admin\View_Helpers;
use SitePulse\Issues;

defined( 'ABSPATH' ) || exit;

$sitepulse_score    = $data['score'];
$sitepulse_summary  = $data['summary'];
$sitepulse_issues   = admin_url( 'admin.php?page=' . Admin::PAGES['issues'] );
$sitepulse_settings = admin_url( 'admin.php?page=' . Admin::PAGES['settings'] );
$sitepulse_sev      = Issues::severity_labels();
?>

<?php if ( $onboarding ) : ?>
<section class="sp-card sp-onboarding" aria-labelledby="sp-welcome-title">
	<div class="sp-onboarding-text">
		<h2 id="sp-welcome-title"><?php esc_html_e( 'Welcome to SitePulse', 'sitepulse-health-monitor' ); ?></h2>
		<p><?php esc_html_e( 'SitePulse checks your website for broken links, missing images, 404 errors, outdated plugins and themes, performance and configuration problems, and explains how to fix them. It never changes your site on its own.', 'sitepulse-health-monitor' ); ?></p>
		<ol class="sp-steps">
			<li><strong><?php esc_html_e( 'Run your first scan', 'sitepulse-health-monitor' ); ?></strong> — <?php esc_html_e( 'use the button below. Large sites can take a while; the scan runs in small batches.', 'sitepulse-health-monitor' ); ?></li>
			<li><strong><?php esc_html_e( 'Review issues', 'sitepulse-health-monitor' ); ?></strong> — <?php esc_html_e( 'start with critical and high severity. Each issue explains its impact and the safest fix.', 'sitepulse-health-monitor' ); ?></li>
			<li><strong><?php esc_html_e( 'Schedule scans', 'sitepulse-health-monitor' ); ?></strong> — <?php printf( /* translators: %s: settings link */ esc_html__( 'turn on daily or weekly scans and optional email alerts in %s.', 'sitepulse-health-monitor' ), '<a href="' . esc_url( $sitepulse_settings ) . '">' . esc_html__( 'Settings', 'sitepulse-health-monitor' ) . '</a>' ); ?></li>
		</ol>
		<p class="description"><?php esc_html_e( 'Privacy: no data leaves your site except the link checks themselves. No account, no tracking.', 'sitepulse-health-monitor' ); ?></p>
	</div>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<?php wp_nonce_field( 'sitepulse_dismiss_onboarding' ); ?>
		<input type="hidden" name="action" value="sitepulse_dismiss_onboarding">
		<button type="submit" class="button-link sp-dismiss"><?php esc_html_e( 'Dismiss', 'sitepulse-health-monitor' ); ?></button>
	</form>
</section>
<?php endif; ?>

<?php if ( $data['schedule']['overdue'] || ( $data['active_scan'] && $data['active_scan']['stalled'] ) ) : ?>
<div class="notice notice-warning inline">
	<p>
		<?php esc_html_e( 'Background processing (WP-Cron) does not seem to be running on this site, so scheduled scans may be delayed. Keep this page open to run scans from your browser, or ask your host to set up a server cron job (see Tools → Background processing).', 'sitepulse-health-monitor' ); ?>
	</p>
</div>
<?php endif; ?>

<?php require __DIR__ . '/partials/scan-panel.php'; ?>

<div class="sp-grid sp-overview">
	<section class="sp-card sp-score-card" aria-labelledby="sp-score-title">
		<h2 class="sp-card-title" id="sp-score-title"><?php esc_html_e( 'Health score', 'sitepulse-health-monitor' ); ?> <?php echo View_Helpers::tip( __( 'Starts at 100. Each open issue deducts points by severity, with a cap per category. Informational and ignored issues do not count. Details below.', 'sitepulse-health-monitor' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in helper. ?></h2>
		<?php if ( $data['has_scanned'] ) : ?>
			<?php echo View_Helpers::score_ring( (int) $sitepulse_score['score'], (string) $sitepulse_score['grade'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in helper. ?>
			<p class="sp-grade-text sp-grade-<?php echo esc_attr( $sitepulse_score['grade'] ); ?>">
				<?php
				$sitepulse_grades = array(
					'good' => __( 'Good – keep it up', 'sitepulse-health-monitor' ),
					'fair' => __( 'Fair – some issues need attention', 'sitepulse-health-monitor' ),
					'poor' => __( 'Poor – important issues need attention', 'sitepulse-health-monitor' ),
				);
				echo esc_html( $sitepulse_grades[ $sitepulse_score['grade'] ] );
				?>
			</p>
		<?php else : ?>
			<div class="sp-empty-state">
				<p><?php esc_html_e( 'No score yet. Run a scan to calculate your health score.', 'sitepulse-health-monitor' ); ?></p>
			</div>
		<?php endif; ?>
	</section>

	<div class="sp-stat-grid">
		<a class="sp-card sp-stat sp-stat-critical" href="<?php echo esc_url( add_query_arg( 'severity', 'critical', $sitepulse_issues ) ); ?>">
			<span class="sp-stat-label"><?php esc_html_e( 'Critical issues', 'sitepulse-health-monitor' ); ?></span>
			<span class="sp-stat-value"><?php echo esc_html( number_format_i18n( $sitepulse_summary['critical'] ) ); ?></span>
		</a>
		<a class="sp-card sp-stat sp-stat-warning" href="<?php echo esc_url( $sitepulse_issues ); ?>">
			<span class="sp-stat-label"><?php esc_html_e( 'Warnings', 'sitepulse-health-monitor' ); ?> <?php echo View_Helpers::tip( __( 'Open high, medium and low severity issues.', 'sitepulse-health-monitor' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
			<span class="sp-stat-value"><?php echo esc_html( number_format_i18n( $sitepulse_summary['high'] + $sitepulse_summary['medium'] + $sitepulse_summary['low'] ) ); ?></span>
		</a>
		<div class="sp-card sp-stat sp-stat-passed">
			<span class="sp-stat-label"><?php esc_html_e( 'Passed checks', 'sitepulse-health-monitor' ); ?> <?php echo View_Helpers::tip( __( 'Checks without problems in the last completed scan: links and images that work, plugins and themes without warnings, and configuration checks that passed.', 'sitepulse-health-monitor' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
			<span class="sp-stat-value"><?php echo null === $data['passed'] ? '–' : esc_html( number_format_i18n( $data['passed'] ) ); ?></span>
			<?php if ( null !== $data['checked'] ) : ?>
				<span class="sp-stat-sub"><?php printf( /* translators: %s: number */ esc_html__( 'of %s checks', 'sitepulse-health-monitor' ), esc_html( number_format_i18n( $data['checked'] ) ) ); ?></span>
			<?php endif; ?>
		</div>
		<div class="sp-card sp-stat">
			<span class="sp-stat-label"><?php esc_html_e( 'Last scan', 'sitepulse-health-monitor' ); ?></span>
			<span class="sp-stat-value sp-stat-text"><?php echo $data['last_scan'] ? esc_html( $data['last_scan']['ago'] ) : esc_html__( 'Never', 'sitepulse-health-monitor' ); ?></span>
			<?php if ( $data['last_scan'] ) : ?>
				<span class="sp-stat-sub"><?php echo esc_html( $data['last_scan']['finished'] ); ?></span>
			<?php endif; ?>
		</div>
		<div class="sp-card sp-stat">
			<span class="sp-stat-label"><?php esc_html_e( 'Next scheduled scan', 'sitepulse-health-monitor' ); ?></span>
			<?php if ( $data['schedule']['next'] ) : ?>
				<span class="sp-stat-value sp-stat-text"><?php echo esc_html( $data['schedule']['next'] ); ?></span>
				<span class="sp-stat-sub"><?php echo esc_html( 'daily' === $data['schedule']['frequency'] ? __( 'Daily', 'sitepulse-health-monitor' ) : __( 'Weekly', 'sitepulse-health-monitor' ) ); ?></span>
			<?php else : ?>
				<span class="sp-stat-value sp-stat-text"><?php esc_html_e( 'Not scheduled', 'sitepulse-health-monitor' ); ?></span>
				<a class="sp-stat-sub" href="<?php echo esc_url( $sitepulse_settings ); ?>"><?php esc_html_e( 'Enable scheduled scans', 'sitepulse-health-monitor' ); ?></a>
			<?php endif; ?>
		</div>
		<a class="sp-card sp-stat sp-stat-resolved" href="<?php echo esc_url( add_query_arg( 'status', 'resolved', $sitepulse_issues ) ); ?>">
			<span class="sp-stat-label"><?php esc_html_e( 'Resolved (30 days)', 'sitepulse-health-monitor' ); ?></span>
			<span class="sp-stat-value"><?php echo esc_html( number_format_i18n( $data['resolved_30'] ) ); ?></span>
		</a>
	</div>
</div>

<div class="sp-grid sp-two">
	<section class="sp-card" aria-labelledby="sp-severity-title">
		<h2 class="sp-card-title" id="sp-severity-title"><?php esc_html_e( 'Open issues by severity', 'sitepulse-health-monitor' ); ?></h2>
		<?php
		$sitepulse_rows = array();
		foreach ( array( 'critical', 'high', 'medium', 'low', 'info' ) as $sitepulse_s ) {
			$sitepulse_rows[] = array(
				'label' => $sitepulse_sev[ $sitepulse_s ],
				'value' => (int) $sitepulse_summary[ $sitepulse_s ],
				'class' => 'sp-sev-' . $sitepulse_s,
				'url'   => add_query_arg( 'severity', $sitepulse_s, $sitepulse_issues ),
			);
		}
		echo View_Helpers::bars( $sitepulse_rows ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in helper.
		?>
		<p class="description"><?php printf( /* translators: %s: number */ esc_html__( 'Resolved issues in total: %s', 'sitepulse-health-monitor' ), esc_html( number_format_i18n( $sitepulse_summary['resolved'] ) ) ); ?></p>
	</section>

	<section class="sp-card" aria-labelledby="sp-category-title">
		<h2 class="sp-card-title" id="sp-category-title"><?php esc_html_e( 'Open issues by category', 'sitepulse-health-monitor' ); ?></h2>
		<?php
		$sitepulse_rows = array();
		foreach ( $data['categories'] as $sitepulse_cat ) {
			$sitepulse_rows[] = array(
				'label' => $sitepulse_cat['label'] . ( $sitepulse_cat['enabled'] ? '' : ' ' . __( '(disabled)', 'sitepulse-health-monitor' ) ),
				'value' => (int) $sitepulse_cat['total'],
				'class' => 'sp-cat',
				'url'   => add_query_arg( 'scanner', $sitepulse_cat['id'], $sitepulse_issues ),
			);
		}
		echo View_Helpers::bars( $sitepulse_rows ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in helper.
		?>
	</section>
</div>

<div class="sp-grid sp-two">
	<section class="sp-card" aria-labelledby="sp-trend-heading">
		<h2 class="sp-card-title" id="sp-trend-heading"><?php esc_html_e( 'Health score trend', 'sitepulse-health-monitor' ); ?></h2>
		<?php echo View_Helpers::trend_chart( $data['trend'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in helper. ?>
	</section>

	<section class="sp-card" aria-labelledby="sp-breakdown-title">
		<h2 class="sp-card-title" id="sp-breakdown-title"><?php esc_html_e( 'How your score is calculated', 'sitepulse-health-monitor' ); ?></h2>
		<p class="description">
			<?php
			printf(
				/* translators: 1-4: points per severity, 5: category cap */
				esc_html__( 'Score = 100 minus points for each open issue: critical %1$s, high %2$s, medium %3$s, low %4$s, informational 0. A single category can deduct at most %5$s points, so one noisy area cannot hide everything else.', 'sitepulse-health-monitor' ),
				esc_html( (string) $sitepulse_score['weights']['critical'] ),
				esc_html( (string) $sitepulse_score['weights']['high'] ),
				esc_html( (string) $sitepulse_score['weights']['medium'] ),
				esc_html( (string) $sitepulse_score['weights']['low'] ),
				esc_html( (string) $sitepulse_score['cap'] )
			);
			?>
		</p>
		<?php if ( empty( $sitepulse_score['deductions'] ) ) : ?>
			<p class="sp-empty"><?php esc_html_e( 'No open issues are reducing your score.', 'sitepulse-health-monitor' ); ?></p>
		<?php else : ?>
			<div class="sp-table-scroll">
			<table class="widefat striped sp-compact">
				<thead><tr><th scope="col"><?php esc_html_e( 'Category', 'sitepulse-health-monitor' ); ?></th><th scope="col"><?php esc_html_e( 'Open issues', 'sitepulse-health-monitor' ); ?></th><th scope="col"><?php esc_html_e( 'Points', 'sitepulse-health-monitor' ); ?></th></tr></thead>
				<tbody>
				<?php foreach ( $sitepulse_score['deductions'] as $sitepulse_id => $sitepulse_row ) : ?>
					<tr>
						<td><a href="<?php echo esc_url( add_query_arg( 'scanner', $sitepulse_id, $sitepulse_issues ) ); ?>"><?php echo esc_html( $sitepulse_row['label'] ); ?></a></td>
						<td>
							<?php
							$sitepulse_parts = array();
							foreach ( $sitepulse_row['counts'] as $sitepulse_s => $sitepulse_c ) {
								$sitepulse_parts[] = $sitepulse_c . ' ' . strtolower( $sitepulse_sev[ $sitepulse_s ] ?? $sitepulse_s );
							}
							echo esc_html( implode( ', ', $sitepulse_parts ) );
							?>
						</td>
						<td>−<?php echo esc_html( (string) $sitepulse_row['applied'] ); ?><?php echo $sitepulse_row['capped'] ? ' <span class="description">' . esc_html__( '(capped)', 'sitepulse-health-monitor' ) . '</span>' : ''; ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			</div>
		<?php endif; ?>
	</section>
</div>

<section class="sp-card" aria-labelledby="sp-history-title">
	<h2 class="sp-card-title" id="sp-history-title"><?php esc_html_e( 'Recent scans', 'sitepulse-health-monitor' ); ?></h2>
	<?php require __DIR__ . '/partials/scan-history.php'; ?>
</section>
