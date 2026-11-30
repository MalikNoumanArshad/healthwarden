<?php
/**
 * Common page footer.
 *
 * @package SitePulse
 */

defined( 'ABSPATH' ) || exit;
?>
	<p class="sp-footer">
		<?php
		printf(
			/* translators: %s: version */
			esc_html__( 'SitePulse %s · Free and open source (GPL-2.0-or-later) · No tracking, no external services. SitePulse never changes your site automatically.', 'sitepulse-health-monitor' ),
			esc_html( SITEPULSE_VERSION )
		);
		?>
	</p>
	<dialog class="sp-dialog" id="sp-confirm-dialog" aria-labelledby="sp-confirm-title">
		<form method="dialog">
			<h2 id="sp-confirm-title"><?php esc_html_e( 'Please confirm', 'sitepulse-health-monitor' ); ?></h2>
			<p class="sp-dialog-message"></p>
			<div class="sp-dialog-actions">
				<button value="cancel" class="button"><?php esc_html_e( 'Cancel', 'sitepulse-health-monitor' ); ?></button>
				<button value="confirm" class="button button-primary sp-dialog-confirm"><?php esc_html_e( 'Confirm', 'sitepulse-health-monitor' ); ?></button>
			</div>
		</form>
	</dialog>
</div>
