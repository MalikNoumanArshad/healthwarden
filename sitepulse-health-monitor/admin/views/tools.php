<?php
/**
 * Tools view.
 *
 * @package SitePulse
 */

use SitePulse\Database;
use SitePulse\Error_Monitor;
use SitePulse\Reports;
use SitePulse\Scheduler;
use SitePulse\Url_Store;

defined( 'ABSPATH' ) || exit;

$sitepulse_cron   = Scheduler::status();
$sitepulse_urls   = Url_Store::state_counts();
$sitepulse_tables = Database::tables_exist();

/**
 * Render a tool form.
 *
 * @param string $tool    Tool id.
 * @param string $label   Button label.
 * @param string $confirm Confirmation text ('' for none).
 * @param string $class   Button class.
 */
$sitepulse_tool = static function ( string $tool, string $label, string $confirm = '', string $class = 'button' ): void {
	?>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="sp-inline-form"<?php echo '' !== $confirm ? ' data-sp-confirm="' . esc_attr( $confirm ) . '"' : ''; ?>>
		<?php wp_nonce_field( 'sitepulse_tools' ); ?>
		<input type="hidden" name="action" value="sitepulse_tools">
		<input type="hidden" name="tool" value="<?php echo esc_attr( $tool ); ?>">
		<button type="submit" class="<?php echo esc_attr( $class ); ?>"><?php echo esc_html( $label ); ?></button>
	</form>
	<?php
};
?>
<div class="sp-grid sp-two">
	<section class="sp-card" id="sp-cron" aria-labelledby="sp-cron-title">
		<h2 class="sp-card-title" id="sp-cron-title"><?php esc_html_e( 'Background processing', 'sitepulse-health-monitor' ); ?></h2>
		<ul class="sp-checklist">
			<li class="<?php echo $sitepulse_cron['cron_disabled'] ? 'sp-warn' : 'sp-ok'; ?>">
				<?php echo $sitepulse_cron['cron_disabled'] ? esc_html__( 'WP-Cron is disabled (DISABLE_WP_CRON). A server cron job must run scheduled tasks.', 'sitepulse-health-monitor' ) : esc_html__( 'WP-Cron is enabled.', 'sitepulse-health-monitor' ); ?>
			</li>
			<li class="<?php echo $sitepulse_cron['overdue'] ? 'sp-warn' : 'sp-ok'; ?>">
				<?php echo $sitepulse_cron['overdue'] ? esc_html__( 'The scheduled scan is overdue: scheduled tasks are not running reliably.', 'sitepulse-health-monitor' ) : esc_html__( 'No overdue SitePulse tasks.', 'sitepulse-health-monitor' ); ?>
			</li>
		</ul>
		<p><?php esc_html_e( 'Scans never depend on a single long request. If WP-Cron is unreliable, any of these keeps scans moving:', 'sitepulse-health-monitor' ); ?></p>
		<ol>
			<li><?php esc_html_e( 'Keep the SitePulse dashboard open while a scan runs – your browser processes the batches.', 'sitepulse-health-monitor' ); ?></li>
			<li><?php esc_html_e( 'Ask your host for a server cron job every 5 minutes that runs WP-Cron:', 'sitepulse-health-monitor' ); ?><br><code>*/5 * * * * wget -q -O - <?php echo esc_html( site_url( 'wp-cron.php?doing_wp_cron' ) ); ?> &gt;/dev/null 2&gt;&amp;1</code></li>
			<li><?php esc_html_e( 'With WP-CLI (if available):', 'sitepulse-health-monitor' ); ?> <code>wp sitepulse scan</code> <?php esc_html_e( 'runs a complete scan;', 'sitepulse-health-monitor' ); ?> <code>wp sitepulse process</code> <?php esc_html_e( 'continues a running one.', 'sitepulse-health-monitor' ); ?></li>
		</ol>
	</section>

	<section class="sp-card" aria-labelledby="sp-maint-title">
		<h2 class="sp-card-title" id="sp-maint-title"><?php esc_html_e( 'Maintenance', 'sitepulse-health-monitor' ); ?></h2>
		<table class="widefat striped sp-compact">
			<tbody>
				<tr>
					<td>
						<strong><?php esc_html_e( 'Link check cache', 'sitepulse-health-monitor' ); ?></strong><br>
						<span class="description">
							<?php
							printf(
								/* translators: %s: number of URLs */
								esc_html__( '%s distinct URLs known. Clear to force every URL to be re-checked on the next scan.', 'sitepulse-health-monitor' ),
								esc_html( number_format_i18n( array_sum( $sitepulse_urls ) ) )
							);
							?>
						</span>
					</td>
					<td><?php $sitepulse_tool( 'reset_url_cache', __( 'Clear cache', 'sitepulse-health-monitor' ) ); ?></td>
				</tr>
				<tr>
					<td>
						<strong><?php esc_html_e( 'Database tables', 'sitepulse-health-monitor' ); ?></strong><br>
						<span class="description">
							<?php
							echo $sitepulse_tables
								/* translators: %s: version */
								? esc_html( sprintf( __( 'All tables present (schema version %s).', 'sitepulse-health-monitor' ), (string) get_option( Database::VERSION_OPTION ) ) )
								: esc_html__( 'Some tables are missing. Use Repair to recreate them.', 'sitepulse-health-monitor' );
							?>
						</span>
					</td>
					<td><?php $sitepulse_tool( 'repair_tables', __( 'Repair', 'sitepulse-health-monitor' ) ); ?></td>
				</tr>
				<tr>
					<td>
						<strong><?php esc_html_e( 'Browser metrics', 'sitepulse-health-monitor' ); ?></strong><br>
						<span class="description"><?php esc_html_e( 'Delete collected Core Web Vitals samples.', 'sitepulse-health-monitor' ); ?></span>
					</td>
					<td><?php $sitepulse_tool( 'clear_vitals', __( 'Delete samples', 'sitepulse-health-monitor' ), __( 'Delete all collected browser metric samples?', 'sitepulse-health-monitor' ) ); ?></td>
				</tr>
				<tr>
					<td>
						<strong><?php esc_html_e( 'Delete all SitePulse data now', 'sitepulse-health-monitor' ); ?></strong><br>
						<span class="description"><?php esc_html_e( 'Deletes all issues, scan history, logs and caches. Settings are kept. Your website content is not touched.', 'sitepulse-health-monitor' ); ?></span>
					</td>
					<td><?php $sitepulse_tool( 'delete_all_data', __( 'Delete data', 'sitepulse-health-monitor' ), __( 'Permanently delete all SitePulse issues, scan history, logs and caches? This cannot be undone.', 'sitepulse-health-monitor' ), 'button button-link-delete' ); ?></td>
				</tr>
			</tbody>
		</table>
	</section>
</div>

<section class="sp-card" id="sp-conflicts" aria-labelledby="sp-conflicts-title">
	<h2 class="sp-card-title" id="sp-conflicts-title"><?php esc_html_e( 'Diagnosing plugin and theme conflicts', 'sitepulse-health-monitor' ); ?></h2>
	<p><?php esc_html_e( 'A conflict happens when two components work fine alone but break together. This cannot be proven by reading files, so SitePulse does not guess. Use this process instead – it identifies the cause reliably without risking your live site:', 'sitepulse-health-monitor' ); ?></p>
	<ol class="sp-steps">
		<li><strong><?php esc_html_e( 'Back up first.', 'sitepulse-health-monitor' ); ?></strong> <?php esc_html_e( 'Make a full backup (files and database), or better, work on a staging copy of the site.', 'sitepulse-health-monitor' ); ?></li>
		<li><strong><?php esc_html_e( 'Write down how to reproduce the problem.', 'sitepulse-health-monitor' ); ?></strong> <?php esc_html_e( 'Which page, which action, which error message, and whether it happens for visitors, logged-in users or both.', 'sitepulse-health-monitor' ); ?></li>
		<li><strong><?php esc_html_e( 'Check the logs.', 'sitepulse-health-monitor' ); ?></strong> <?php esc_html_e( 'The PHP error and debug.log tabs under Logs often name the plugin or theme folder directly.', 'sitepulse-health-monitor' ); ?></li>
		<li><strong><?php esc_html_e( 'Use troubleshooting mode.', 'sitepulse-health-monitor' ); ?></strong> <?php esc_html_e( 'The free “Health Check & Troubleshooting” plugin from the WordPress.org team disables plugins and switches to a default theme for your browser session only, so visitors are not affected.', 'sitepulse-health-monitor' ); ?></li>
		<li><strong><?php esc_html_e( 'Narrow it down.', 'sitepulse-health-monitor' ); ?></strong> <?php esc_html_e( 'If the problem disappears with everything disabled, re-enable plugins in halves until it comes back. The last group you enabled contains the cause; keep halving. Then test with your normal theme.', 'sitepulse-health-monitor' ); ?></li>
		<li><strong><?php esc_html_e( 'Confirm and report.', 'sitepulse-health-monitor' ); ?></strong> <?php esc_html_e( 'Once you can reproduce the problem with exactly two components, update both, then report it to their developers with the steps and error message.', 'sitepulse-health-monitor' ); ?></li>
	</ol>
	<p class="description"><?php esc_html_e( 'SitePulse never deactivates plugins or switches themes for you.', 'sitepulse-health-monitor' ); ?></p>
</section>

<section class="sp-card" aria-labelledby="sp-php-help-title">
	<h2 class="sp-card-title" id="sp-php-help-title"><?php esc_html_e( 'PHP error capture', 'sitepulse-health-monitor' ); ?></h2>
	<ul class="sp-checklist">
		<li class="<?php echo Error_Monitor::is_active() ? 'sp-ok' : 'sp-info'; ?>"><?php echo Error_Monitor::is_active() ? esc_html__( 'The SitePulse PHP error monitor is active.', 'sitepulse-health-monitor' ) : esc_html__( 'The SitePulse PHP error monitor is off (Settings → PHP errors).', 'sitepulse-health-monitor' ); ?></li>
		<li class="<?php echo null !== Error_Monitor::debug_log_path() ? 'sp-ok' : 'sp-info'; ?>"><?php echo null !== Error_Monitor::debug_log_path() ? esc_html__( 'WP_DEBUG_LOG is enabled: WordPress writes errors to a log file (viewable under Logs → debug.log).', 'sitepulse-health-monitor' ) : esc_html__( 'WP_DEBUG_LOG is not enabled. For complete error logs (including errors before SitePulse loads), ask your developer or host to enable it in wp-config.php.', 'sitepulse-health-monitor' ); ?></li>
	</ul>
</section>

<?php if ( ! is_multisite() || is_super_admin() ) : ?>
<section class="sp-card" aria-labelledby="sp-sysinfo-title">
	<h2 class="sp-card-title" id="sp-sysinfo-title"><?php esc_html_e( 'System information', 'sitepulse-health-monitor' ); ?></h2>
	<p class="description"><?php esc_html_e( 'Useful when asking for support. It contains no passwords or server paths.', 'sitepulse-health-monitor' ); ?></p>
	<?php
	$sitepulse_info = '';
	foreach ( Reports::configuration_summary() as $sitepulse_label => $sitepulse_value ) {
		$sitepulse_info .= $sitepulse_label . ': ' . $sitepulse_value . "\n";
	}
	$sitepulse_info .= 'SitePulse: ' . SITEPULSE_VERSION . ' (DB ' . (string) get_option( Database::VERSION_OPTION ) . ")\n";
	?>
	<label for="sp-sysinfo" class="screen-reader-text"><?php esc_html_e( 'System information', 'sitepulse-health-monitor' ); ?></label>
	<textarea id="sp-sysinfo" class="large-text code" rows="10" readonly><?php echo esc_textarea( $sitepulse_info ); ?></textarea>
	<p><button type="button" class="button sp-copy" data-target="sp-sysinfo"><?php esc_html_e( 'Copy to clipboard', 'sitepulse-health-monitor' ); ?></button></p>
</section>
<?php endif; ?>
