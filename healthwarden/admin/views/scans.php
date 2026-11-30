<?php
/**
 * Scans view.
 *
 * @package HealthWarden
 *
 * @var array<string,mixed>                                  $data     Dashboard data.
 * @var array<int,object>                                    $scans    Recent scans.
 * @var array<string,\HealthWarden\Scanners\Scanner_Interface> $scanners Scanners.
 */

use HealthWarden\Reports;

defined( 'ABSPATH' ) || exit;

$healthwarden_history = array();
foreach ( $scans as $healthwarden_scan ) {
	$healthwarden_history[] = array(
		'id'       => (int) $healthwarden_scan->id,
		'status'   => (string) $healthwarden_scan->status,
		'trigger'  => (string) $healthwarden_scan->trigger_type,
		'started'  => Reports::format_date( $healthwarden_scan->started_at ),
		'duration' => $healthwarden_scan->finished_at ? human_time_diff( strtotime( $healthwarden_scan->started_at . ' UTC' ), strtotime( $healthwarden_scan->finished_at . ' UTC' ) ) : '',
		'score'    => null === $healthwarden_scan->health_score ? null : (int) $healthwarden_scan->health_score,
		'requests' => (int) ( $healthwarden_scan->stats['requests'] ?? 0 ),
		'modules'  => $healthwarden_scan->modules,
	);
}
$data             = array_merge( $data, array( 'history' => $healthwarden_history ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- View-scoped variable passed in by Admin::view(), not a global.
$healthwarden_failed = array_filter( $scans, static fn( $s ) => in_array( $s->status, array( 'failed' ), true ) || ! empty( $s->stats['skipped_resolution'] ) );
?>
<?php require __DIR__ . '/partials/scan-panel.php'; ?>

<?php if ( $data['active_scan'] ) : ?>
<div class="sp-card">
	<h2 class="sp-card-title"><?php esc_html_e( 'Scan not progressing?', 'healthwarden' ); ?></h2>
	<p class="description"><?php esc_html_e( 'If WP-Cron does not run on your site, you can process the next batch manually. Each batch is short and safe to repeat.', 'healthwarden' ); ?></p>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<?php wp_nonce_field( 'healthwarden_tools' ); ?>
		<input type="hidden" name="action" value="healthwarden_tools">
		<input type="hidden" name="tool" value="run_batch">
		<button type="submit" class="button"><?php esc_html_e( 'Process next batch now', 'healthwarden' ); ?></button>
	</form>
</div>
<?php endif; ?>

<section class="sp-card" aria-labelledby="sp-scan-history-title">
	<h2 class="sp-card-title" id="sp-scan-history-title"><?php esc_html_e( 'Scan history', 'healthwarden' ); ?></h2>
	<?php require __DIR__ . '/partials/scan-history.php'; ?>
	<?php foreach ( $healthwarden_failed as $healthwarden_scan ) : ?>
		<?php if ( 'failed' === $healthwarden_scan->status ) : ?>
			<p class="sp-warning-text">
				<?php
				printf(
					/* translators: 1: scan id, 2: reason */
					esc_html__( 'Scan #%1$d failed: %2$s', 'healthwarden' ),
					(int) $healthwarden_scan->id,
					esc_html( (string) $healthwarden_scan->error_message )
				);
				?>
			</p>
		<?php else : ?>
			<p class="description">
				<?php
				printf(
					/* translators: 1: scan id, 2: list of modules */
					esc_html__( 'Scan #%1$d: some tasks of these modules failed, so their existing issues were left unchanged instead of being marked resolved: %2$s', 'healthwarden' ),
					(int) $healthwarden_scan->id,
					esc_html( implode( ', ', (array) $healthwarden_scan->stats['skipped_resolution'] ) )
				);
				?>
			</p>
		<?php endif; ?>
	<?php endforeach; ?>
</section>

<section class="sp-card" aria-labelledby="sp-modules-title">
	<h2 class="sp-card-title" id="sp-modules-title"><?php esc_html_e( 'What each module checks', 'healthwarden' ); ?></h2>
	<dl class="sp-module-list">
		<dt><?php esc_html_e( 'Broken links', 'healthwarden' ); ?></dt>
		<dd><?php esc_html_e( 'Links in published posts and pages. Results distinguish confirmed broken (404/410, unknown domain), redirected, temporarily unavailable (server errors, timeouts – retried) and blocked or inconclusive (the other site refuses automated checks). Private network addresses are never requested.', 'healthwarden' ); ?></dd>
		<dt><?php esc_html_e( 'Images & media', 'healthwarden' ); ?></dt>
		<dd><?php esc_html_e( 'Image files missing from the uploads folder, broken external images, missing or empty alt text, deleted media items, featured images, and Media Library entries whose file is gone.', 'healthwarden' ); ?></dd>
		<dt><?php esc_html_e( '404 errors', 'healthwarden' ); ?></dt>
		<dd><?php esc_html_e( 'Turns the 404 log into issues: addresses requested repeatedly, and missing pages linked from your own site.', 'healthwarden' ); ?></dd>
		<dt><?php esc_html_e( 'Plugins and themes', 'healthwarden' ); ?></dt>
		<dd><?php esc_html_e( 'Available updates, inactive or unused items, PHP/WordPress version requirements, and plugins not tested with recent WordPress versions. Plugin conflicts cannot be proven by inspecting files; see Tools for a safe diagnosis process.', 'healthwarden' ); ?></dd>
		<dt><?php esc_html_e( 'Performance', 'healthwarden' ); ?></dt>
		<dd><?php esc_html_e( 'Memory and execution limits, autoloaded data, database size, number of plugins, WP-Cron health and the home page’s server response time (median of three requests from the server itself – not a Core Web Vitals score).', 'healthwarden' ); ?></dd>
		<dt><?php esc_html_e( 'PHP errors', 'healthwarden' ); ?></dt>
		<dd><?php esc_html_e( 'Errors captured by the optional PHP error monitor (Settings → PHP errors).', 'healthwarden' ); ?></dd>
		<dt><?php esc_html_e( 'WordPress health', 'healthwarden' ); ?></dt>
		<dd><?php esc_html_e( 'WordPress’s own Site Health tests plus checks for errors shown to visitors, a publicly downloadable debug log, search engine visibility, risky registration settings and the file editor.', 'healthwarden' ); ?></dd>
	</dl>
</section>
