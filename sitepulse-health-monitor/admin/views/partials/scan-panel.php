<?php
/**
 * Scan controls and live progress. Works without JavaScript (plain forms);
 * with JavaScript it drives batches from the browser and shows progress.
 *
 * @package SitePulse
 *
 * @var array<string,mixed> $data Dashboard data.
 */

use SitePulse\Issues;
use SitePulse\Settings;

defined( 'ABSPATH' ) || exit;

$sitepulse_active  = $data['active_scan'];
$sitepulse_labels  = Issues::category_labels();
$sitepulse_enabled = (array) Settings::get( 'modules' );
?>
<div class="sp-card sp-scan-panel" data-active-scan="<?php echo esc_attr( $sitepulse_active ? (string) $sitepulse_active['id'] : '' ); ?>">
	<div class="sp-scan-idle"<?php echo $sitepulse_active ? ' hidden' : ''; ?>>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="sp-start-form">
			<?php wp_nonce_field( 'sitepulse_start_scan' ); ?>
			<input type="hidden" name="action" value="sitepulse_start_scan">
			<div class="sp-scan-row">
				<div>
					<h2 class="sp-card-title"><?php esc_html_e( 'Run a scan', 'sitepulse-health-monitor' ); ?></h2>
					<p class="description"><?php esc_html_e( 'Scans run in small batches so they never overload your server. Links to other websites are checked politely, one at a time, and results are cached.', 'sitepulse-health-monitor' ); ?></p>
				</div>
				<button type="submit" class="button button-primary button-hero sp-start-scan"><?php esc_html_e( 'Start full scan', 'sitepulse-health-monitor' ); ?></button>
			</div>
			<details class="sp-modules">
				<summary><?php esc_html_e( 'Choose what to scan', 'sitepulse-health-monitor' ); ?></summary>
				<fieldset>
					<legend class="screen-reader-text"><?php esc_html_e( 'Modules to scan', 'sitepulse-health-monitor' ); ?></legend>
					<?php foreach ( $sitepulse_labels as $sitepulse_id => $sitepulse_label ) : ?>
						<label class="sp-check">
							<input type="checkbox" name="modules[]" value="<?php echo esc_attr( $sitepulse_id ); ?>" <?php checked( in_array( $sitepulse_id, $sitepulse_enabled, true ) ); ?>>
							<?php echo esc_html( $sitepulse_label ); ?>
						</label>
					<?php endforeach; ?>
				</fieldset>
			</details>
		</form>
	</div>

	<div class="sp-scan-running"<?php echo $sitepulse_active ? '' : ' hidden'; ?>>
		<div class="sp-scan-row">
			<div class="sp-progress-wrap">
				<h2 class="sp-card-title"><span class="spinner is-active sp-inline-spinner" aria-hidden="true"></span><?php esc_html_e( 'Scan in progress', 'sitepulse-health-monitor' ); ?></h2>
				<div class="sp-progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?php echo esc_attr( (string) ( $sitepulse_active['percent'] ?? 0 ) ); ?>" aria-label="<?php esc_attr_e( 'Scan progress', 'sitepulse-health-monitor' ); ?>">
					<span class="sp-progress-bar" style="width:<?php echo esc_attr( (string) ( $sitepulse_active['percent'] ?? 0 ) ); ?>%"></span>
				</div>
				<p class="sp-progress-text" aria-live="polite">
					<?php
					if ( $sitepulse_active ) {
						printf(
							/* translators: 1: percent, 2: done tasks, 3: total tasks */
							esc_html__( '%1$d%% · %2$d of %3$d tasks', 'sitepulse-health-monitor' ),
							(int) $sitepulse_active['percent'],
							(int) $sitepulse_active['done'],
							(int) $sitepulse_active['total']
						);
					}
					?>
				</p>
				<p class="description sp-progress-hint"><?php esc_html_e( 'You can leave this page; the scan continues in the background. Keeping it open makes it faster.', 'sitepulse-health-monitor' ); ?></p>
			</div>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="sp-cancel-form">
				<?php wp_nonce_field( 'sitepulse_cancel_scan' ); ?>
				<input type="hidden" name="action" value="sitepulse_cancel_scan">
				<button type="submit" class="button sp-cancel-scan"><?php esc_html_e( 'Cancel scan', 'sitepulse-health-monitor' ); ?></button>
			</form>
		</div>
	</div>
</div>
