<?php
/**
 * Single issue view.
 *
 * @package SitePulse
 *
 * @var object|null $issue Issue.
 */

use SitePulse\Admin\Admin;
use SitePulse\Admin\View_Helpers;
use SitePulse\Http_Checker;
use SitePulse\Issues;
use SitePulse\Reports;

defined( 'ABSPATH' ) || exit;

$sitepulse_back = admin_url( 'admin.php?page=' . Admin::PAGES['issues'] );
?>
<p><a href="<?php echo esc_url( $sitepulse_back ); ?>">&larr; <?php esc_html_e( 'Back to all issues', 'sitepulse-health-monitor' ); ?></a></p>

<?php if ( ! $issue ) : ?>
	<div class="sp-card sp-empty-state"><p><?php esc_html_e( 'This issue does not exist. It may have been deleted by the data cleanup.', 'sitepulse-health-monitor' ); ?></p></div>
	<?php
	return;
endif;

$sitepulse_d          = $issue->details;
$sitepulse_categories = Issues::category_labels();
$sitepulse_fixes      = View_Helpers::fix_links( $issue );
?>
<div class="sp-detail">
	<div class="sp-card sp-detail-main">
		<div class="sp-detail-badges">
			<?php echo View_Helpers::severity_badge( (string) $issue->severity ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			<?php echo View_Helpers::status_badge( (string) $issue->status ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			<span class="sp-category"><?php echo esc_html( $sitepulse_categories[ $issue->scanner ] ?? $issue->scanner ); ?></span>
		</div>
		<h2 class="sp-detail-title"><?php echo esc_html( $issue->title ); ?></h2>

		<h3><?php esc_html_e( 'What is wrong', 'sitepulse-health-monitor' ); ?></h3>
		<p><?php echo esc_html( $issue->description ); ?></p>

		<h3><?php esc_html_e( 'Recommended action', 'sitepulse-health-monitor' ); ?></h3>
		<p><?php echo esc_html( $issue->recommendation ); ?></p>

		<?php if ( $sitepulse_fixes ) : ?>
			<div class="sp-fix-links">
				<?php foreach ( $sitepulse_fixes as $sitepulse_i => $sitepulse_link ) : ?>
					<a class="button<?php echo 0 === $sitepulse_i ? ' button-primary' : ''; ?>" href="<?php echo esc_url( $sitepulse_link['url'] ); ?>"<?php echo ! empty( $sitepulse_link['external'] ) ? ' target="_blank" rel="noopener noreferrer"' : ''; ?>>
						<?php echo esc_html( $sitepulse_link['label'] ); ?>
						<?php if ( ! empty( $sitepulse_link['external'] ) ) : ?><span class="screen-reader-text"><?php esc_html_e( '(opens in a new tab)', 'sitepulse-health-monitor' ); ?></span><?php endif; ?>
					</a>
				<?php endforeach; ?>
			</div>
			<p class="description"><?php esc_html_e( 'These buttons only open the relevant WordPress screen. SitePulse never edits content, media, plugins or settings for you.', 'sitepulse-health-monitor' ); ?></p>
		<?php endif; ?>

		<h3><?php esc_html_e( 'Details', 'sitepulse-health-monitor' ); ?></h3>
		<table class="widefat striped sp-kv">
			<tbody>
			<?php if ( $issue->affected_url ) : ?>
				<tr><th scope="row"><?php esc_html_e( 'Affected URL', 'sitepulse-health-monitor' ); ?></th><td class="sp-url"><?php echo esc_html( $issue->affected_url ); ?></td></tr>
			<?php endif; ?>
			<tr><th scope="row"><?php esc_html_e( 'Found in', 'sitepulse-health-monitor' ); ?></th><td><?php echo View_Helpers::source_html( $issue ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></td></tr>
			<?php if ( ! empty( $sitepulse_d['anchor'] ) ) : ?>
				<tr><th scope="row"><?php esc_html_e( 'Link text', 'sitepulse-health-monitor' ); ?></th><td><?php echo esc_html( (string) $sitepulse_d['anchor'] ); ?></td></tr>
			<?php endif; ?>
			<?php if ( isset( $sitepulse_d['state'] ) ) : ?>
				<tr><th scope="row"><?php esc_html_e( 'Check result', 'sitepulse-health-monitor' ); ?></th><td><?php echo esc_html( Http_Checker::state_label( (string) $sitepulse_d['state'] ) ); ?></td></tr>
			<?php endif; ?>
			<?php if ( ! empty( $sitepulse_d['http_code'] ) ) : ?>
				<tr><th scope="row"><?php esc_html_e( 'HTTP status', 'sitepulse-health-monitor' ); ?></th><td><?php echo esc_html( (string) $sitepulse_d['http_code'] ); ?></td></tr>
			<?php endif; ?>
			<?php if ( ! empty( $sitepulse_d['final_url'] ) ) : ?>
				<tr><th scope="row"><?php esc_html_e( 'Redirects to', 'sitepulse-health-monitor' ); ?></th><td class="sp-url"><?php echo esc_html( (string) $sitepulse_d['final_url'] ); ?></td></tr>
			<?php endif; ?>
			<?php if ( ! empty( $sitepulse_d['error'] ) ) : ?>
				<tr><th scope="row"><?php esc_html_e( 'Error', 'sitepulse-health-monitor' ); ?></th><td><?php echo esc_html( (string) $sitepulse_d['error'] ); ?></td></tr>
			<?php endif; ?>
			<?php if ( ! empty( $sitepulse_d['fail_count'] ) ) : ?>
				<tr><th scope="row"><?php esc_html_e( 'Consecutive failed checks', 'sitepulse-health-monitor' ); ?></th><td><?php echo esc_html( (string) $sitepulse_d['fail_count'] ); ?></td></tr>
			<?php endif; ?>
			<?php if ( ! empty( $sitepulse_d['attachment_title'] ) ) : ?>
				<tr><th scope="row"><?php esc_html_e( 'Media item', 'sitepulse-health-monitor' ); ?></th><td><?php echo esc_html( (string) $sitepulse_d['attachment_title'] . ' (#' . (int) $sitepulse_d['attachment_id'] . ')' ); ?></td></tr>
			<?php endif; ?>
			<?php if ( ! empty( $sitepulse_d['file'] ) ) : ?>
				<tr><th scope="row"><?php esc_html_e( 'File', 'sitepulse-health-monitor' ); ?></th><td><code><?php echo esc_html( (string) $sitepulse_d['file'] . ( ! empty( $sitepulse_d['line'] ) ? ':' . (int) $sitepulse_d['line'] : '' ) ); ?></code></td></tr>
			<?php endif; ?>
			<?php if ( ! empty( $sitepulse_d['hits'] ) ) : ?>
				<tr><th scope="row"><?php esc_html_e( 'Occurrences', 'sitepulse-health-monitor' ); ?></th><td><?php echo esc_html( number_format_i18n( (int) $sitepulse_d['hits'] ) ); ?></td></tr>
			<?php endif; ?>
			<?php if ( ! empty( $sitepulse_d['referrer'] ) ) : ?>
				<tr><th scope="row"><?php esc_html_e( 'Last referrer', 'sitepulse-health-monitor' ); ?></th><td class="sp-url"><?php echo esc_html( (string) $sitepulse_d['referrer'] ); ?></td></tr>
			<?php endif; ?>
			<?php if ( ! empty( $sitepulse_d['request'] ) ) : ?>
				<tr><th scope="row"><?php esc_html_e( 'Request', 'sitepulse-health-monitor' ); ?></th><td class="sp-url"><?php echo esc_html( (string) $sitepulse_d['request'] ); ?></td></tr>
			<?php endif; ?>
			<?php if ( ! empty( $sitepulse_d['new_version'] ) ) : ?>
				<tr><th scope="row"><?php esc_html_e( 'Versions', 'sitepulse-health-monitor' ); ?></th><td><?php echo esc_html( (string) $sitepulse_d['version'] . ' → ' . (string) $sitepulse_d['new_version'] ); ?></td></tr>
			<?php endif; ?>
			<tr><th scope="row"><?php esc_html_e( 'First detected', 'sitepulse-health-monitor' ); ?></th><td><?php echo esc_html( Reports::format_date( $issue->first_detected ) ); ?></td></tr>
			<tr><th scope="row"><?php esc_html_e( 'Last detected', 'sitepulse-health-monitor' ); ?></th><td><?php echo esc_html( Reports::format_date( $issue->last_detected ) ); ?></td></tr>
			<tr><th scope="row"><?php esc_html_e( 'Last checked', 'sitepulse-health-monitor' ); ?></th><td class="sp-last-checked"><?php echo esc_html( Reports::format_date( $issue->last_checked ) ); ?></td></tr>
			<?php if ( 'resolved' === $issue->status ) : ?>
				<tr><th scope="row"><?php esc_html_e( 'Resolved', 'sitepulse-health-monitor' ); ?></th><td><?php echo esc_html( Reports::format_date( $issue->resolved_at ) . ' – ' . Issues::resolution_label( $issue->resolution ) ); ?></td></tr>
			<?php endif; ?>
			</tbody>
		</table>
	</div>

	<aside class="sp-detail-side">
		<div class="sp-card">
			<h3><?php esc_html_e( 'Verify', 'sitepulse-health-monitor' ); ?></h3>
			<p class="description"><?php esc_html_e( 'Fixed it? Recheck to confirm. The issue is marked resolved only if the problem is really gone.', 'sitepulse-health-monitor' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="sp-recheck-form">
				<?php wp_nonce_field( 'sitepulse_recheck' ); ?>
				<input type="hidden" name="action" value="sitepulse_recheck">
				<input type="hidden" name="issue" value="<?php echo esc_attr( (string) $issue->id ); ?>">
				<button type="submit" class="button button-secondary sp-recheck" data-issue="<?php echo esc_attr( (string) $issue->id ); ?>" data-reload="1"><?php esc_html_e( 'Recheck now', 'sitepulse-health-monitor' ); ?></button>
				<div class="sp-recheck-result" aria-live="polite"></div>
			</form>
		</div>
		<div class="sp-card">
			<h3><?php esc_html_e( 'Status', 'sitepulse-health-monitor' ); ?></h3>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'sitepulse_issue_status' ); ?>
				<input type="hidden" name="action" value="sitepulse_issue_status">
				<input type="hidden" name="issue" value="<?php echo esc_attr( (string) $issue->id ); ?>">
				<label for="sp-status-select" class="screen-reader-text"><?php esc_html_e( 'Status', 'sitepulse-health-monitor' ); ?></label>
				<select id="sp-status-select" name="status">
					<?php foreach ( Issues::status_labels() as $sitepulse_key => $sitepulse_label ) : ?>
						<option value="<?php echo esc_attr( $sitepulse_key ); ?>" <?php selected( $issue->status, $sitepulse_key ); ?>><?php echo esc_html( $sitepulse_label ); ?></option>
					<?php endforeach; ?>
				</select>
				<button type="submit" class="button"><?php esc_html_e( 'Update status', 'sitepulse-health-monitor' ); ?></button>
			</form>
			<p class="description"><?php esc_html_e( '“Ignored” issues stay ignored even if they are detected again, and do not affect the health score.', 'sitepulse-health-monitor' ); ?></p>
		</div>
	</aside>
</div>
