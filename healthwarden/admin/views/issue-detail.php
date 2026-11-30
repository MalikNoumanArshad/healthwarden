<?php
/**
 * Single issue view.
 *
 * @package HealthWarden
 *
 * @var object|null $issue Issue.
 */

use HealthWarden\Admin\Admin;
use HealthWarden\Admin\View_Helpers;
use HealthWarden\Http_Checker;
use HealthWarden\Issues;
use HealthWarden\Reports;

defined( 'ABSPATH' ) || exit;

$healthwarden_back = admin_url( 'admin.php?page=' . Admin::PAGES['issues'] );
?>
<p><a href="<?php echo esc_url( $healthwarden_back ); ?>">&larr; <?php esc_html_e( 'Back to all issues', 'healthwarden' ); ?></a></p>

<?php if ( ! $issue ) : ?>
	<div class="sp-card sp-empty-state"><p><?php esc_html_e( 'This issue does not exist. It may have been deleted by the data cleanup.', 'healthwarden' ); ?></p></div>
	<?php
	return;
endif;

$healthwarden_d          = $issue->details;
$healthwarden_categories = Issues::category_labels();
$healthwarden_fixes      = View_Helpers::fix_links( $issue );
?>
<div class="sp-detail">
	<div class="sp-card sp-detail-main">
		<div class="sp-detail-badges">
			<?php echo View_Helpers::severity_badge( (string) $issue->severity ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			<?php echo View_Helpers::status_badge( (string) $issue->status ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			<span class="sp-category"><?php echo esc_html( $healthwarden_categories[ $issue->scanner ] ?? $issue->scanner ); ?></span>
		</div>
		<h2 class="sp-detail-title"><?php echo esc_html( $issue->title ); ?></h2>

		<h3><?php esc_html_e( 'What is wrong', 'healthwarden' ); ?></h3>
		<p><?php echo esc_html( $issue->description ); ?></p>

		<h3><?php esc_html_e( 'Recommended action', 'healthwarden' ); ?></h3>
		<p><?php echo esc_html( $issue->recommendation ); ?></p>

		<?php if ( $healthwarden_fixes ) : ?>
			<div class="sp-fix-links">
				<?php foreach ( $healthwarden_fixes as $healthwarden_i => $healthwarden_link ) : ?>
					<a class="button<?php echo 0 === $healthwarden_i ? ' button-primary' : ''; ?>" href="<?php echo esc_url( $healthwarden_link['url'] ); ?>"<?php echo ! empty( $healthwarden_link['external'] ) ? ' target="_blank" rel="noopener noreferrer"' : ''; ?>>
						<?php echo esc_html( $healthwarden_link['label'] ); ?>
						<?php if ( ! empty( $healthwarden_link['external'] ) ) : ?><span class="screen-reader-text"><?php esc_html_e( '(opens in a new tab)', 'healthwarden' ); ?></span><?php endif; ?>
					</a>
				<?php endforeach; ?>
			</div>
			<p class="description"><?php esc_html_e( 'These buttons only open the relevant WordPress screen. HealthWarden never edits content, media, plugins or settings for you.', 'healthwarden' ); ?></p>
		<?php endif; ?>

		<h3><?php esc_html_e( 'Details', 'healthwarden' ); ?></h3>
		<table class="widefat striped sp-kv">
			<tbody>
			<?php if ( $issue->affected_url ) : ?>
				<tr><th scope="row"><?php esc_html_e( 'Affected URL', 'healthwarden' ); ?></th><td class="sp-url"><?php echo esc_html( $issue->affected_url ); ?></td></tr>
			<?php endif; ?>
			<tr><th scope="row"><?php esc_html_e( 'Found in', 'healthwarden' ); ?></th><td><?php echo View_Helpers::source_html( $issue ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></td></tr>
			<?php if ( ! empty( $healthwarden_d['anchor'] ) ) : ?>
				<tr><th scope="row"><?php esc_html_e( 'Link text', 'healthwarden' ); ?></th><td><?php echo esc_html( (string) $healthwarden_d['anchor'] ); ?></td></tr>
			<?php endif; ?>
			<?php if ( isset( $healthwarden_d['state'] ) ) : ?>
				<tr><th scope="row"><?php esc_html_e( 'Check result', 'healthwarden' ); ?></th><td><?php echo esc_html( Http_Checker::state_label( (string) $healthwarden_d['state'] ) ); ?></td></tr>
			<?php endif; ?>
			<?php if ( ! empty( $healthwarden_d['http_code'] ) ) : ?>
				<tr><th scope="row"><?php esc_html_e( 'HTTP status', 'healthwarden' ); ?></th><td><?php echo esc_html( (string) $healthwarden_d['http_code'] ); ?></td></tr>
			<?php endif; ?>
			<?php if ( ! empty( $healthwarden_d['final_url'] ) ) : ?>
				<tr><th scope="row"><?php esc_html_e( 'Redirects to', 'healthwarden' ); ?></th><td class="sp-url"><?php echo esc_html( (string) $healthwarden_d['final_url'] ); ?></td></tr>
			<?php endif; ?>
			<?php if ( ! empty( $healthwarden_d['error'] ) ) : ?>
				<tr><th scope="row"><?php esc_html_e( 'Error', 'healthwarden' ); ?></th><td><?php echo esc_html( (string) $healthwarden_d['error'] ); ?></td></tr>
			<?php endif; ?>
			<?php if ( ! empty( $healthwarden_d['fail_count'] ) ) : ?>
				<tr><th scope="row"><?php esc_html_e( 'Consecutive failed checks', 'healthwarden' ); ?></th><td><?php echo esc_html( (string) $healthwarden_d['fail_count'] ); ?></td></tr>
			<?php endif; ?>
			<?php if ( ! empty( $healthwarden_d['attachment_title'] ) ) : ?>
				<tr><th scope="row"><?php esc_html_e( 'Media item', 'healthwarden' ); ?></th><td><?php echo esc_html( (string) $healthwarden_d['attachment_title'] . ' (#' . (int) $healthwarden_d['attachment_id'] . ')' ); ?></td></tr>
			<?php endif; ?>
			<?php if ( ! empty( $healthwarden_d['file'] ) ) : ?>
				<tr><th scope="row"><?php esc_html_e( 'File', 'healthwarden' ); ?></th><td><code><?php echo esc_html( (string) $healthwarden_d['file'] . ( ! empty( $healthwarden_d['line'] ) ? ':' . (int) $healthwarden_d['line'] : '' ) ); ?></code></td></tr>
			<?php endif; ?>
			<?php if ( ! empty( $healthwarden_d['hits'] ) ) : ?>
				<tr><th scope="row"><?php esc_html_e( 'Occurrences', 'healthwarden' ); ?></th><td><?php echo esc_html( number_format_i18n( (int) $healthwarden_d['hits'] ) ); ?></td></tr>
			<?php endif; ?>
			<?php if ( ! empty( $healthwarden_d['referrer'] ) ) : ?>
				<tr><th scope="row"><?php esc_html_e( 'Last referrer', 'healthwarden' ); ?></th><td class="sp-url"><?php echo esc_html( (string) $healthwarden_d['referrer'] ); ?></td></tr>
			<?php endif; ?>
			<?php if ( ! empty( $healthwarden_d['request'] ) ) : ?>
				<tr><th scope="row"><?php esc_html_e( 'Request', 'healthwarden' ); ?></th><td class="sp-url"><?php echo esc_html( (string) $healthwarden_d['request'] ); ?></td></tr>
			<?php endif; ?>
			<?php if ( ! empty( $healthwarden_d['new_version'] ) ) : ?>
				<tr><th scope="row"><?php esc_html_e( 'Versions', 'healthwarden' ); ?></th><td><?php echo esc_html( (string) $healthwarden_d['version'] . ' → ' . (string) $healthwarden_d['new_version'] ); ?></td></tr>
			<?php endif; ?>
			<tr><th scope="row"><?php esc_html_e( 'First detected', 'healthwarden' ); ?></th><td><?php echo esc_html( Reports::format_date( $issue->first_detected ) ); ?></td></tr>
			<tr><th scope="row"><?php esc_html_e( 'Last detected', 'healthwarden' ); ?></th><td><?php echo esc_html( Reports::format_date( $issue->last_detected ) ); ?></td></tr>
			<tr><th scope="row"><?php esc_html_e( 'Last checked', 'healthwarden' ); ?></th><td class="sp-last-checked"><?php echo esc_html( Reports::format_date( $issue->last_checked ) ); ?></td></tr>
			<?php if ( 'resolved' === $issue->status ) : ?>
				<tr><th scope="row"><?php esc_html_e( 'Resolved', 'healthwarden' ); ?></th><td><?php echo esc_html( Reports::format_date( $issue->resolved_at ) . ' – ' . Issues::resolution_label( $issue->resolution ) ); ?></td></tr>
			<?php endif; ?>
			</tbody>
		</table>
	</div>

	<aside class="sp-detail-side">
		<div class="sp-card">
			<h3><?php esc_html_e( 'Verify', 'healthwarden' ); ?></h3>
			<p class="description"><?php esc_html_e( 'Fixed it? Recheck to confirm. The issue is marked resolved only if the problem is really gone.', 'healthwarden' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="sp-recheck-form">
				<?php wp_nonce_field( 'healthwarden_recheck' ); ?>
				<input type="hidden" name="action" value="healthwarden_recheck">
				<input type="hidden" name="issue" value="<?php echo esc_attr( (string) $issue->id ); ?>">
				<button type="submit" class="button button-secondary sp-recheck" data-issue="<?php echo esc_attr( (string) $issue->id ); ?>" data-reload="1"><?php esc_html_e( 'Recheck now', 'healthwarden' ); ?></button>
				<div class="sp-recheck-result" aria-live="polite"></div>
			</form>
		</div>
		<div class="sp-card">
			<h3><?php esc_html_e( 'Status', 'healthwarden' ); ?></h3>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'healthwarden_issue_status' ); ?>
				<input type="hidden" name="action" value="healthwarden_issue_status">
				<input type="hidden" name="issue" value="<?php echo esc_attr( (string) $issue->id ); ?>">
				<label for="sp-status-select" class="screen-reader-text"><?php esc_html_e( 'Status', 'healthwarden' ); ?></label>
				<select id="sp-status-select" name="status">
					<?php foreach ( Issues::status_labels() as $healthwarden_key => $healthwarden_label ) : ?>
						<option value="<?php echo esc_attr( $healthwarden_key ); ?>" <?php selected( $issue->status, $healthwarden_key ); ?>><?php echo esc_html( $healthwarden_label ); ?></option>
					<?php endforeach; ?>
				</select>
				<button type="submit" class="button"><?php esc_html_e( 'Update status', 'healthwarden' ); ?></button>
			</form>
			<p class="description"><?php esc_html_e( '“Ignored” issues stay ignored even if they are detected again, and do not affect the health score.', 'healthwarden' ); ?></p>
		</div>
	</aside>
</div>
