<?php
/**
 * Scans view.
 *
 * @package SitePulse
 *
 * @var array<string,mixed>                                  $data     Dashboard data.
 * @var array<int,object>                                    $scans    Recent scans.
 * @var array<string,\SitePulse\Scanners\Scanner_Interface> $scanners Scanners.
 */

use SitePulse\Reports;

defined( 'ABSPATH' ) || exit;

$sitepulse_history = array();
foreach ( $scans as $sitepulse_scan ) {
	$sitepulse_history[] = array(
		'id'       => (int) $sitepulse_scan->id,
		'status'   => (string) $sitepulse_scan->status,
		'trigger'  => (string) $sitepulse_scan->trigger_type,
		'started'  => Reports::format_date( $sitepulse_scan->started_at ),
		'duration' => $sitepulse_scan->finished_at ? human_time_diff( strtotime( $sitepulse_scan->started_at . ' UTC' ), strtotime( $sitepulse_scan->finished_at . ' UTC' ) ) : '',
		'score'    => null === $sitepulse_scan->health_score ? null : (int) $sitepulse_scan->health_score,
		'requests' => (int) ( $sitepulse_scan->stats['requests'] ?? 0 ),
		'modules'  => $sitepulse_scan->modules,
	);
}
$data             = array_merge( $data, array( 'history' => $sitepulse_history ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- View-scoped variable passed in by Admin::view(), not a global.
$sitepulse_failed = array_filter( $scans, static fn( $s ) => in_array( $s->status, array( 'failed' ), true ) || ! empty( $s->stats['skipped_resolution'] ) );
?>
<?php require __DIR__ . '/partials/scan-panel.php'; ?>

<?php if ( $data['active_scan'] ) : ?>
<div class="sp-card">
	<h2 class="sp-card-title"><?php esc_html_e( 'Scan not progressing?', 'sitepulse-health-monitor' ); ?></h2>
	<p class="description"><?php esc_html_e( 'If WP-Cron does not run on your site, you can process the next batch manually. Each batch is short and safe to repeat.', 'sitepulse-health-monitor' ); ?></p>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<?php wp_nonce_field( 'sitepulse_tools' ); ?>
		<input type="hidden" name="action" value="sitepulse_tools">
		<input type="hidden" name="tool" value="run_batch">
		<button type="submit" class="button"><?php esc_html_e( 'Process next batch now', 'sitepulse-health-monitor' ); ?></button>
	</form>
</div>
<?php endif; ?>

<section class="sp-card" aria-labelledby="sp-scan-history-title">
	<h2 class="sp-card-title" id="sp-scan-history-title"><?php esc_html_e( 'Scan history', 'sitepulse-health-monitor' ); ?></h2>
	<?php require __DIR__ . '/partials/scan-history.php'; ?>
	<?php foreach ( $sitepulse_failed as $sitepulse_scan ) : ?>
		<?php if ( 'failed' === $sitepulse_scan->status ) : ?>
			<p class="sp-warning-text">
				<?php
				printf(
					/* translators: 1: scan id, 2: reason */
					esc_html__( 'Scan #%1$d failed: %2$s', 'sitepulse-health-monitor' ),
					(int) $sitepulse_scan->id,
					esc_html( (string) $sitepulse_scan->error_message )
				);
				?>
			</p>
		<?php else : ?>
			<p class="description">
				<?php
				printf(
					/* translators: 1: scan id, 2: list of modules */
					esc_html__( 'Scan #%1$d: some tasks of these modules failed, so their existing issues were left unchanged instead of being marked resolved: %2$s', 'sitepulse-health-monitor' ),
					(int) $sitepulse_scan->id,
					esc_html( implode( ', ', (array) $sitepulse_scan->stats['skipped_resolution'] ) )
				);
				?>
			</p>
		<?php endif; ?>
	<?php endforeach; ?>
</section>

<section class="sp-card" aria-labelledby="sp-modules-title">
	<h2 class="sp-card-title" id="sp-modules-title"><?php esc_html_e( 'What each module checks', 'sitepulse-health-monitor' ); ?></h2>
	<dl class="sp-module-list">
		<dt><?php esc_html_e( 'Broken links', 'sitepulse-health-monitor' ); ?></dt>
		<dd><?php esc_html_e( 'Links in published posts and pages. Results distinguish confirmed broken (404/410, unknown domain), redirected, temporarily unavailable (server errors, timeouts – retried) and blocked or inconclusive (the other site refuses automated checks). Private network addresses are never requested.', 'sitepulse-health-monitor' ); ?></dd>
		<dt><?php esc_html_e( 'Images & media', 'sitepulse-health-monitor' ); ?></dt>
		<dd><?php esc_html_e( 'Image files missing from the uploads folder, broken external images, missing or empty alt text, deleted media items, featured images, and Media Library entries whose file is gone.', 'sitepulse-health-monitor' ); ?></dd>
		<dt><?php esc_html_e( '404 errors', 'sitepulse-health-monitor' ); ?></dt>
		<dd><?php esc_html_e( 'Turns the 404 log into issues: addresses requested repeatedly, and missing pages linked from your own site.', 'sitepulse-health-monitor' ); ?></dd>
		<dt><?php esc_html_e( 'Plugins and themes', 'sitepulse-health-monitor' ); ?></dt>
		<dd><?php esc_html_e( 'Available updates, inactive or unused items, PHP/WordPress version requirements, and plugins not tested with recent WordPress versions. Plugin conflicts cannot be proven by inspecting files; see Tools for a safe diagnosis process.', 'sitepulse-health-monitor' ); ?></dd>
		<dt><?php esc_html_e( 'Performance', 'sitepulse-health-monitor' ); ?></dt>
		<dd><?php esc_html_e( 'Memory and execution limits, autoloaded data, database size, number of plugins, WP-Cron health and the home page’s server response time (median of three requests from the server itself – not a Core Web Vitals score).', 'sitepulse-health-monitor' ); ?></dd>
		<dt><?php esc_html_e( 'PHP errors', 'sitepulse-health-monitor' ); ?></dt>
		<dd><?php esc_html_e( 'Errors captured by the optional PHP error monitor (Settings → PHP errors).', 'sitepulse-health-monitor' ); ?></dd>
		<dt><?php esc_html_e( 'WordPress health', 'sitepulse-health-monitor' ); ?></dt>
		<dd><?php esc_html_e( 'WordPress’s own Site Health tests plus checks for errors shown to visitors, a publicly downloadable debug log, search engine visibility, risky registration settings and the file editor.', 'sitepulse-health-monitor' ); ?></dd>
	</dl>
</section>
