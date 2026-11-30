<?php
/**
 * Scan controls and live progress. Works without JavaScript (plain forms);
 * with JavaScript it drives batches from the browser and shows progress.
 *
 * @package HealthWarden
 *
 * @var array<string,mixed> $data Dashboard data.
 */

use HealthWarden\Issues;
use HealthWarden\Settings;

defined( 'ABSPATH' ) || exit;

$healthwarden_active  = $data['active_scan'];
$healthwarden_labels  = Issues::category_labels();
$healthwarden_enabled = (array) Settings::get( 'modules' );
?>
<div class="sp-card sp-scan-panel" data-active-scan="<?php echo esc_attr( $healthwarden_active ? (string) $healthwarden_active['id'] : '' ); ?>">
	<div class="sp-scan-idle"<?php echo $healthwarden_active ? ' hidden' : ''; ?>>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="sp-start-form">
			<?php wp_nonce_field( 'healthwarden_start_scan' ); ?>
			<input type="hidden" name="action" value="healthwarden_start_scan">
			<div class="sp-scan-row">
				<div>
					<h2 class="sp-card-title"><?php esc_html_e( 'Run a scan', 'healthwarden' ); ?></h2>
					<p class="description"><?php esc_html_e( 'Scans run in small batches so they never overload your server. Links to other websites are checked politely, one at a time, and results are cached.', 'healthwarden' ); ?></p>
				</div>
				<button type="submit" class="button button-primary button-hero sp-start-scan"><?php esc_html_e( 'Start full scan', 'healthwarden' ); ?></button>
			</div>
			<details class="sp-modules">
				<summary><?php esc_html_e( 'Choose what to scan', 'healthwarden' ); ?></summary>
				<fieldset>
					<legend class="screen-reader-text"><?php esc_html_e( 'Modules to scan', 'healthwarden' ); ?></legend>
					<?php foreach ( $healthwarden_labels as $healthwarden_id => $healthwarden_label ) : ?>
						<label class="sp-check">
							<input type="checkbox" name="modules[]" value="<?php echo esc_attr( $healthwarden_id ); ?>" <?php checked( in_array( $healthwarden_id, $healthwarden_enabled, true ) ); ?>>
							<?php echo esc_html( $healthwarden_label ); ?>
						</label>
					<?php endforeach; ?>
				</fieldset>
			</details>
		</form>
	</div>

	<div class="sp-scan-running"<?php echo $healthwarden_active ? '' : ' hidden'; ?>>
		<div class="sp-scan-row">
			<div class="sp-progress-wrap">
				<h2 class="sp-card-title"><span class="spinner is-active sp-inline-spinner" aria-hidden="true"></span><?php esc_html_e( 'Scan in progress', 'healthwarden' ); ?></h2>
				<div class="sp-progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?php echo esc_attr( (string) ( $healthwarden_active['percent'] ?? 0 ) ); ?>" aria-label="<?php esc_attr_e( 'Scan progress', 'healthwarden' ); ?>">
					<span class="sp-progress-bar" style="width:<?php echo esc_attr( (string) ( $healthwarden_active['percent'] ?? 0 ) ); ?>%"></span>
				</div>
				<p class="sp-progress-text" aria-live="polite">
					<?php
					if ( $healthwarden_active ) {
						printf(
							/* translators: 1: percent, 2: done tasks, 3: total tasks */
							esc_html__( '%1$d%% · %2$d of %3$d tasks', 'healthwarden' ),
							(int) $healthwarden_active['percent'],
							(int) $healthwarden_active['done'],
							(int) $healthwarden_active['total']
						);
					}
					?>
				</p>
				<p class="description sp-progress-hint"><?php esc_html_e( 'You can leave this page; the scan continues in the background. Keeping it open makes it faster.', 'healthwarden' ); ?></p>
			</div>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="sp-cancel-form">
				<?php wp_nonce_field( 'healthwarden_cancel_scan' ); ?>
				<input type="hidden" name="action" value="healthwarden_cancel_scan">
				<button type="submit" class="button sp-cancel-scan"><?php esc_html_e( 'Cancel scan', 'healthwarden' ); ?></button>
			</form>
		</div>
	</div>
</div>
