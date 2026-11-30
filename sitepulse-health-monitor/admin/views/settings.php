<?php
/**
 * Settings view. One form; sections are shown as tabs when JavaScript is available.
 *
 * @package SitePulse
 *
 * @var array<string,mixed> $settings Current settings.
 */

use SitePulse\Admin\View_Helpers;
use SitePulse\Issues;
use SitePulse\Settings;

defined( 'ABSPATH' ) || exit;

$sitepulse_name   = Settings::OPTION;
$sitepulse_types  = get_post_types( array( 'public' => true ), 'objects' );
unset( $sitepulse_types['attachment'] );
$sitepulse_labels = Issues::category_labels();

/**
 * Field name helper.
 *
 * @param string $key Setting key.
 * @return string
 */
$sitepulse_field = static fn( string $key ): string => $sitepulse_name . '[' . $key . ']';

$sitepulse_sections = array(
	'scanning'      => __( 'Scanning', 'sitepulse-health-monitor' ),
	'links'         => __( 'Links & images', 'sitepulse-health-monitor' ),
	'not_found'     => __( '404 monitoring', 'sitepulse-health-monitor' ),
	'php'           => __( 'PHP errors', 'sitepulse-health-monitor' ),
	'performance'   => __( 'Performance', 'sitepulse-health-monitor' ),
	'notifications' => __( 'Notifications', 'sitepulse-health-monitor' ),
	'data'          => __( 'Data & privacy', 'sitepulse-health-monitor' ),
);
?>
<form method="post" action="options.php" class="sp-settings" novalidate>
	<?php settings_fields( 'sitepulse_settings_group' ); ?>

	<div class="sp-tabs" role="tablist" aria-label="<?php esc_attr_e( 'Settings sections', 'sitepulse-health-monitor' ); ?>" hidden>
		<?php foreach ( $sitepulse_sections as $sitepulse_id => $sitepulse_title ) : ?>
			<button type="button" role="tab" class="sp-tab" id="sp-tab-<?php echo esc_attr( $sitepulse_id ); ?>" aria-controls="sp-section-<?php echo esc_attr( $sitepulse_id ); ?>" aria-selected="false"><?php echo esc_html( $sitepulse_title ); ?></button>
		<?php endforeach; ?>
	</div>

	<section class="sp-card sp-section" id="sp-section-scanning" role="tabpanel" aria-labelledby="sp-tab-scanning">
		<h2><?php echo esc_html( $sitepulse_sections['scanning'] ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Scan frequency', 'sitepulse-health-monitor' ); ?></th>
				<td>
					<fieldset>
						<legend class="screen-reader-text"><?php esc_html_e( 'Scan frequency', 'sitepulse-health-monitor' ); ?></legend>
						<?php
						foreach ( array(
							'manual' => __( 'Manual only', 'sitepulse-health-monitor' ),
							'daily'  => __( 'Daily', 'sitepulse-health-monitor' ),
							'weekly' => __( 'Weekly', 'sitepulse-health-monitor' ),
						) as $sitepulse_value => $sitepulse_label ) :
							?>
							<label class="sp-radio"><input type="radio" name="<?php echo esc_attr( $sitepulse_field( 'schedule' ) ); ?>" value="<?php echo esc_attr( $sitepulse_value ); ?>" <?php checked( $settings['schedule'], $sitepulse_value ); ?>> <?php echo esc_html( $sitepulse_label ); ?></label>
						<?php endforeach; ?>
						<p class="description"><?php esc_html_e( 'Scheduled scans start at about 03:00 (site time) using WP-Cron, and run in small background batches. WP-Cron depends on site visits; see Tools if your host disables it.', 'sitepulse-health-monitor' ); ?></p>
					</fieldset>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Scan scope', 'sitepulse-health-monitor' ); ?></th>
				<td>
					<fieldset>
						<legend class="screen-reader-text"><?php esc_html_e( 'Modules included in scans', 'sitepulse-health-monitor' ); ?></legend>
						<?php foreach ( $sitepulse_labels as $sitepulse_id => $sitepulse_label ) : ?>
							<label class="sp-check"><input type="checkbox" name="<?php echo esc_attr( $sitepulse_field( 'modules' ) ); ?>[]" value="<?php echo esc_attr( $sitepulse_id ); ?>" <?php checked( in_array( $sitepulse_id, (array) $settings['modules'], true ) ); ?>> <?php echo esc_html( $sitepulse_label ); ?></label>
						<?php endforeach; ?>
					</fieldset>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Content to scan', 'sitepulse-health-monitor' ); ?></th>
				<td>
					<fieldset>
						<legend class="screen-reader-text"><?php esc_html_e( 'Post types to scan', 'sitepulse-health-monitor' ); ?></legend>
						<?php foreach ( $sitepulse_types as $sitepulse_type ) : ?>
							<label class="sp-check"><input type="checkbox" name="<?php echo esc_attr( $sitepulse_field( 'post_types' ) ); ?>[]" value="<?php echo esc_attr( $sitepulse_type->name ); ?>" <?php checked( in_array( $sitepulse_type->name, (array) $settings['post_types'], true ) ); ?>> <?php echo esc_html( $sitepulse_type->labels->name ); ?> <code><?php echo esc_html( $sitepulse_type->name ); ?></code></label>
						<?php endforeach; ?>
						<p class="description"><?php esc_html_e( 'Published content of these types is checked for broken links and images. Content generated dynamically (shortcodes, page builders storing data elsewhere) is not rendered during scans.', 'sitepulse-health-monitor' ); ?></p>
					</fieldset>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="sp-batch-size"><?php esc_html_e( 'Maximum URLs per batch', 'sitepulse-health-monitor' ); ?></label></th>
				<td>
					<input type="number" id="sp-batch-size" class="small-text" min="1" max="50" name="<?php echo esc_attr( $sitepulse_field( 'batch_size' ) ); ?>" value="<?php echo esc_attr( (string) $settings['batch_size'] ); ?>">
					<p class="description"><?php esc_html_e( 'How many web requests one batch may make (1–50). Lower values are gentler on small servers; batches also stop after about 20 seconds.', 'sitepulse-health-monitor' ); ?></p>
				</td>
			</tr>
		</table>
	</section>

	<section class="sp-card sp-section" id="sp-section-links" role="tabpanel" aria-labelledby="sp-tab-links">
		<h2><?php echo esc_html( $sitepulse_sections['links'] ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Links to check', 'sitepulse-health-monitor' ); ?></th>
				<td>
					<label class="sp-check"><input type="checkbox" name="<?php echo esc_attr( $sitepulse_field( 'check_internal' ) ); ?>" value="1" <?php checked( $settings['check_internal'] ); ?>> <?php esc_html_e( 'Internal links (to this site)', 'sitepulse-health-monitor' ); ?></label>
					<label class="sp-check"><input type="checkbox" name="<?php echo esc_attr( $sitepulse_field( 'check_external' ) ); ?>" value="1" <?php checked( $settings['check_external'] ); ?>> <?php esc_html_e( 'External links (to other websites)', 'sitepulse-health-monitor' ); ?></label>
					<p class="description"><?php esc_html_e( 'External checks send one request per distinct URL to the linked website. Private network addresses are never requested.', 'sitepulse-health-monitor' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Image checks', 'sitepulse-health-monitor' ); ?></th>
				<td>
					<label class="sp-check"><input type="checkbox" name="<?php echo esc_attr( $sitepulse_field( 'check_alt_text' ) ); ?>" value="1" <?php checked( $settings['check_alt_text'] ); ?>> <?php esc_html_e( 'Report images without alternative text', 'sitepulse-health-monitor' ); ?></label>
					<fieldset class="sp-nested">
						<legend><?php esc_html_e( 'Report missing featured images for:', 'sitepulse-health-monitor' ); ?></legend>
						<?php foreach ( $sitepulse_types as $sitepulse_type ) : ?>
							<?php
							if ( ! post_type_supports( $sitepulse_type->name, 'thumbnail' ) ) {
								continue;
							}
							?>
							<label class="sp-check"><input type="checkbox" name="<?php echo esc_attr( $sitepulse_field( 'featured_image_post_types' ) ); ?>[]" value="<?php echo esc_attr( $sitepulse_type->name ); ?>" <?php checked( in_array( $sitepulse_type->name, (array) $settings['featured_image_post_types'], true ) ); ?>> <?php echo esc_html( $sitepulse_type->labels->name ); ?></label>
						<?php endforeach; ?>
						<p class="description"><?php esc_html_e( 'Only for post types that are also scanned. Leave empty if your theme does not use featured images.', 'sitepulse-health-monitor' ); ?></p>
					</fieldset>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="sp-timeout"><?php esc_html_e( 'Request timeout', 'sitepulse-health-monitor' ); ?></label></th>
				<td>
					<input type="number" id="sp-timeout" class="small-text" min="3" max="30" name="<?php echo esc_attr( $sitepulse_field( 'request_timeout' ) ); ?>" value="<?php echo esc_attr( (string) $settings['request_timeout'] ); ?>"> <?php esc_html_e( 'seconds', 'sitepulse-health-monitor' ); ?>
					<p class="description"><?php esc_html_e( 'How long to wait for a website to answer (3–30). Slow responses are reported as temporarily unavailable, not broken.', 'sitepulse-health-monitor' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="sp-cache"><?php esc_html_e( 'Re-check working URLs after', 'sitepulse-health-monitor' ); ?></label></th>
				<td>
					<input type="number" id="sp-cache" class="small-text" min="1" max="168" name="<?php echo esc_attr( $sitepulse_field( 'cache_hours' ) ); ?>" value="<?php echo esc_attr( (string) $settings['cache_hours'] ); ?>"> <?php esc_html_e( 'hours', 'sitepulse-health-monitor' ); ?>
					<p class="description"><?php esc_html_e( 'A URL used on many pages is checked once; its result is reused until it is older than this (1–168). Problem URLs are re-verified sooner.', 'sitepulse-health-monitor' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="sp-excluded"><?php esc_html_e( 'Excluded URLs', 'sitepulse-health-monitor' ); ?></label></th>
				<td>
					<textarea id="sp-excluded" class="large-text code" rows="5" name="<?php echo esc_attr( $sitepulse_field( 'excluded_urls' ) ); ?>" placeholder="linkedin.com&#10;https://example.com/private/*"><?php echo esc_textarea( (string) $settings['excluded_urls'] ); ?></textarea>
					<p class="description"><?php esc_html_e( 'One per line. A URL is skipped if it contains the text; use * as a wildcard. Open issues for excluded URLs are set to “Ignored”.', 'sitepulse-health-monitor' ); ?></p>
				</td>
			</tr>
		</table>
	</section>

	<section class="sp-card sp-section" id="sp-section-not_found" role="tabpanel" aria-labelledby="sp-tab-not_found">
		<h2><?php echo esc_html( $sitepulse_sections['not_found'] ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( '404 monitoring', 'sitepulse-health-monitor' ); ?></th>
				<td>
					<label class="sp-check"><input type="checkbox" name="<?php echo esc_attr( $sitepulse_field( 'monitor_404' ) ); ?>" value="1" <?php checked( $settings['monitor_404'] ); ?>> <?php esc_html_e( 'Record front-end “page not found” requests', 'sitepulse-health-monitor' ); ?></label>
					<p class="description"><?php esc_html_e( 'Stores the requested path, time and referring page only. No IP addresses or user agents. Admin, REST API, AJAX and cron requests are never logged.', 'sitepulse-health-monitor' ); ?></p>
					<label class="sp-check"><input type="checkbox" name="<?php echo esc_attr( $sitepulse_field( 'store_query_strings' ) ); ?>" value="1" <?php checked( $settings['store_query_strings'] ); ?>> <?php esc_html_e( 'Also store query strings (sensitive parameters such as tokens, emails and passwords are always removed)', 'sitepulse-health-monitor' ); ?></label>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="sp-404-threshold"><?php esc_html_e( 'Report a 404 as an issue after', 'sitepulse-health-monitor' ); ?></label></th>
				<td>
					<input type="number" id="sp-404-threshold" class="small-text" min="1" max="1000" name="<?php echo esc_attr( $sitepulse_field( 'threshold_404' ) ); ?>" value="<?php echo esc_attr( (string) $settings['threshold_404'] ); ?>"> <?php esc_html_e( 'requests', 'sitepulse-health-monitor' ); ?>
					<p class="description"><?php esc_html_e( 'Missing pages linked from your own site are always reported.', 'sitepulse-health-monitor' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="sp-404-retention"><?php esc_html_e( 'Keep 404 log for', 'sitepulse-health-monitor' ); ?></label></th>
				<td><input type="number" id="sp-404-retention" class="small-text" min="1" max="365" name="<?php echo esc_attr( $sitepulse_field( 'retention_404_days' ) ); ?>" value="<?php echo esc_attr( (string) $settings['retention_404_days'] ); ?>"> <?php esc_html_e( 'days', 'sitepulse-health-monitor' ); ?></td>
			</tr>
			<tr>
				<th scope="row"><label for="sp-404-max"><?php esc_html_e( 'Maximum distinct 404 URLs stored', 'sitepulse-health-monitor' ); ?></label></th>
				<td>
					<input type="number" id="sp-404-max" class="small-text" min="100" max="50000" name="<?php echo esc_attr( $sitepulse_field( 'max_404_rows' ) ); ?>" value="<?php echo esc_attr( (string) $settings['max_404_rows'] ); ?>">
					<p class="description"><?php esc_html_e( 'Protects the database from bots that request thousands of random URLs.', 'sitepulse-health-monitor' ); ?></p>
				</td>
			</tr>
		</table>
	</section>

	<section class="sp-card sp-section" id="sp-section-php" role="tabpanel" aria-labelledby="sp-tab-php">
		<h2><?php echo esc_html( $sitepulse_sections['php'] ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'PHP error monitor', 'sitepulse-health-monitor' ); ?></th>
				<td>
					<label class="sp-check"><input type="checkbox" name="<?php echo esc_attr( $sitepulse_field( 'monitor_php_errors' ) ); ?>" value="1" <?php checked( $settings['monitor_php_errors'] ); ?>> <?php esc_html_e( 'Capture PHP errors into the SitePulse log', 'sitepulse-health-monitor' ); ?></label>
					<p class="description"><?php esc_html_e( 'Adds an error handler that records errors and then passes them on unchanged to any existing handler and to PHP itself, so your current logging and display settings keep working. Nothing is ever shown to visitors. Messages are stored with shortened paths and with passwords, tokens, cookies and emails removed. Errors that happen before SitePulse loads are not captured; enable WP_DEBUG_LOG for complete logs.', 'sitepulse-health-monitor' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="sp-php-levels"><?php esc_html_e( 'Error levels', 'sitepulse-health-monitor' ); ?></label></th>
				<td>
					<select id="sp-php-levels" name="<?php echo esc_attr( $sitepulse_field( 'php_error_levels' ) ); ?>">
						<option value="errors" <?php selected( $settings['php_error_levels'], 'errors' ); ?>><?php esc_html_e( 'Fatal errors only', 'sitepulse-health-monitor' ); ?></option>
						<option value="errors_warnings" <?php selected( $settings['php_error_levels'], 'errors_warnings' ); ?>><?php esc_html_e( 'Errors and warnings (recommended)', 'sitepulse-health-monitor' ); ?></option>
						<option value="all" <?php selected( $settings['php_error_levels'], 'all' ); ?>><?php esc_html_e( 'Everything, including notices and deprecations', 'sitepulse-health-monitor' ); ?></option>
					</select>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="sp-php-retention"><?php esc_html_e( 'Keep PHP errors for', 'sitepulse-health-monitor' ); ?></label></th>
				<td><input type="number" id="sp-php-retention" class="small-text" min="1" max="90" name="<?php echo esc_attr( $sitepulse_field( 'retention_php_days' ) ); ?>" value="<?php echo esc_attr( (string) $settings['retention_php_days'] ); ?>"> <?php esc_html_e( 'days', 'sitepulse-health-monitor' ); ?></td>
			</tr>
		</table>
	</section>

	<section class="sp-card sp-section" id="sp-section-performance" role="tabpanel" aria-labelledby="sp-tab-performance">
		<h2><?php echo esc_html( $sitepulse_sections['performance'] ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Core Web Vitals (optional)', 'sitepulse-health-monitor' ); ?> <?php echo View_Helpers::tip( __( 'LCP: loading speed of the main content. CLS: visual stability. INP: responsiveness to clicks and taps.', 'sitepulse-health-monitor' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></th>
				<td>
					<label class="sp-check"><input type="checkbox" name="<?php echo esc_attr( $sitepulse_field( 'web_vitals' ) ); ?>" value="1" <?php checked( $settings['web_vitals'] ); ?>> <?php esc_html_e( 'Measure LCP, CLS and INP while I browse the front end', 'sitepulse-health-monitor' ); ?></label>
					<p class="description"><?php esc_html_e( 'Loads a small script only for logged-in SitePulse administrators. It uses your browser’s built-in performance API and sends results to this site only – visitors are never measured. Results appear after at least 5 page views and reflect your own device and connection, not your visitors’.', 'sitepulse-health-monitor' ); ?></p>
				</td>
			</tr>
		</table>
	</section>

	<section class="sp-card sp-section" id="sp-section-notifications" role="tabpanel" aria-labelledby="sp-tab-notifications">
		<h2><?php echo esc_html( $sitepulse_sections['notifications'] ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Email notifications', 'sitepulse-health-monitor' ); ?></th>
				<td>
					<label class="sp-check"><input type="checkbox" name="<?php echo esc_attr( $sitepulse_field( 'notify_enabled' ) ); ?>" value="1" <?php checked( $settings['notify_enabled'] ); ?>> <?php esc_html_e( 'Send email notifications', 'sitepulse-health-monitor' ); ?></label>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="sp-email"><?php esc_html_e( 'Send to', 'sitepulse-health-monitor' ); ?></label></th>
				<td>
					<input type="email" id="sp-email" class="regular-text" name="<?php echo esc_attr( $sitepulse_field( 'notify_email' ) ); ?>" value="<?php echo esc_attr( (string) $settings['notify_email'] ); ?>" placeholder="<?php echo esc_attr( (string) get_option( 'admin_email' ) ); ?>">
					<p class="description"><?php esc_html_e( 'Leave empty to use the site administration email address.', 'sitepulse-health-monitor' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Send me', 'sitepulse-health-monitor' ); ?></th>
				<td>
					<label class="sp-check"><input type="checkbox" name="<?php echo esc_attr( $sitepulse_field( 'notify_critical' ) ); ?>" value="1" <?php checked( $settings['notify_critical'] ); ?>> <?php esc_html_e( 'Alerts for new critical issues (each issue is emailed once)', 'sitepulse-health-monitor' ); ?></label>
					<label class="sp-check"><input type="checkbox" name="<?php echo esc_attr( $sitepulse_field( 'notify_weekly' ) ); ?>" value="1" <?php checked( $settings['notify_weekly'] ); ?>> <?php esc_html_e( 'A weekly health summary', 'sitepulse-health-monitor' ); ?></label>
					<label class="sp-check"><input type="checkbox" name="<?php echo esc_attr( $sitepulse_field( 'notify_scan_complete' ) ); ?>" value="1" <?php checked( $settings['notify_scan_complete'] ); ?>> <?php esc_html_e( 'A message when each scan completes', 'sitepulse-health-monitor' ); ?></label>
					<p class="description"><?php esc_html_e( 'Emails are sent with wp_mail(). If you do not receive them, your site may need an SMTP plugin. Save your settings, then use the test button below.', 'sitepulse-health-monitor' ); ?></p>
				</td>
			</tr>
		</table>
	</section>

	<section class="sp-card sp-section" id="sp-section-data" role="tabpanel" aria-labelledby="sp-tab-data">
		<h2><?php echo esc_html( $sitepulse_sections['data'] ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'When SitePulse is deleted', 'sitepulse-health-monitor' ); ?></th>
				<td>
					<fieldset>
						<legend class="screen-reader-text"><?php esc_html_e( 'Data on uninstall', 'sitepulse-health-monitor' ); ?></legend>
						<label class="sp-radio"><input type="radio" name="<?php echo esc_attr( $sitepulse_field( 'delete_data_on_uninstall' ) ); ?>" value="0" <?php checked( ! $settings['delete_data_on_uninstall'] ); ?>> <?php esc_html_e( 'Keep SitePulse data (issues, scan history, logs and settings) so a reinstall continues where it left off', 'sitepulse-health-monitor' ); ?></label>
						<label class="sp-radio"><input type="radio" name="<?php echo esc_attr( $sitepulse_field( 'delete_data_on_uninstall' ) ); ?>" value="1" <?php checked( $settings['delete_data_on_uninstall'] ); ?>> <?php esc_html_e( 'Delete all SitePulse data and database tables', 'sitepulse-health-monitor' ); ?></label>
						<p class="description"><?php esc_html_e( 'Deactivating the plugin never deletes data. This choice only applies when you delete the plugin from the Plugins screen.', 'sitepulse-health-monitor' ); ?></p>
					</fieldset>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Automatic cleanup', 'sitepulse-health-monitor' ); ?></th>
				<td><p class="description"><?php esc_html_e( 'Every day SitePulse deletes 404 and PHP error entries older than their retention period, browser metrics older than 30 days, activity entries older than 90 days, resolved issues older than a year, scan history beyond the latest 100 scans, and cached results for URLs no longer used.', 'sitepulse-health-monitor' ); ?></p></td>
			</tr>
		</table>
	</section>

	<?php submit_button( __( 'Save settings', 'sitepulse-health-monitor' ) ); ?>
</form>

<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="sp-card sp-test-email">
	<?php wp_nonce_field( 'sitepulse_tools' ); ?>
	<input type="hidden" name="action" value="sitepulse_tools">
	<input type="hidden" name="tool" value="test_email">
	<p>
		<?php
		printf(
			/* translators: %s: email address */
			esc_html__( 'Send a test email to %s to confirm your site can deliver notifications.', 'sitepulse-health-monitor' ),
			'<strong>' . esc_html( Settings::notification_email() ) . '</strong>'
		);
		?>
		<button type="submit" class="button"><?php esc_html_e( 'Send test email', 'sitepulse-health-monitor' ); ?></button>
	</p>
</form>
