<?php
/**
 * Settings view. One form; sections are shown as tabs when JavaScript is available.
 *
 * @package HealthWarden
 *
 * @var array<string,mixed> $settings Current settings.
 */

use HealthWarden\Admin\View_Helpers;
use HealthWarden\Issues;
use HealthWarden\Settings;

defined( 'ABSPATH' ) || exit;

$healthwarden_name   = Settings::OPTION;
$healthwarden_types  = get_post_types( array( 'public' => true ), 'objects' );
unset( $healthwarden_types['attachment'] );
$healthwarden_labels = Issues::category_labels();

/**
 * Field name helper.
 *
 * @param string $key Setting key.
 * @return string
 */
$healthwarden_field = static fn( string $key ): string => $healthwarden_name . '[' . $key . ']';

$healthwarden_sections = array(
	'scanning'      => __( 'Scanning', 'healthwarden' ),
	'links'         => __( 'Links & images', 'healthwarden' ),
	'not_found'     => __( '404 monitoring', 'healthwarden' ),
	'php'           => __( 'PHP errors', 'healthwarden' ),
	'performance'   => __( 'Performance', 'healthwarden' ),
	'notifications' => __( 'Notifications', 'healthwarden' ),
	'data'          => __( 'Data & privacy', 'healthwarden' ),
);
?>
<form method="post" action="options.php" class="sp-settings" novalidate>
	<?php settings_fields( 'healthwarden_settings_group' ); ?>

	<div class="sp-tabs" role="tablist" aria-label="<?php esc_attr_e( 'Settings sections', 'healthwarden' ); ?>" hidden>
		<?php foreach ( $healthwarden_sections as $healthwarden_id => $healthwarden_title ) : ?>
			<button type="button" role="tab" class="sp-tab" id="sp-tab-<?php echo esc_attr( $healthwarden_id ); ?>" aria-controls="sp-section-<?php echo esc_attr( $healthwarden_id ); ?>" aria-selected="false"><?php echo esc_html( $healthwarden_title ); ?></button>
		<?php endforeach; ?>
	</div>

	<section class="sp-card sp-section" id="sp-section-scanning" role="tabpanel" aria-labelledby="sp-tab-scanning">
		<h2><?php echo esc_html( $healthwarden_sections['scanning'] ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Scan frequency', 'healthwarden' ); ?></th>
				<td>
					<fieldset>
						<legend class="screen-reader-text"><?php esc_html_e( 'Scan frequency', 'healthwarden' ); ?></legend>
						<?php
						foreach ( array(
							'manual' => __( 'Manual only', 'healthwarden' ),
							'daily'  => __( 'Daily', 'healthwarden' ),
							'weekly' => __( 'Weekly', 'healthwarden' ),
						) as $healthwarden_value => $healthwarden_label ) :
							?>
							<label class="sp-radio"><input type="radio" name="<?php echo esc_attr( $healthwarden_field( 'schedule' ) ); ?>" value="<?php echo esc_attr( $healthwarden_value ); ?>" <?php checked( $settings['schedule'], $healthwarden_value ); ?>> <?php echo esc_html( $healthwarden_label ); ?></label>
						<?php endforeach; ?>
						<p class="description"><?php esc_html_e( 'Scheduled scans start at about 03:00 (site time) using WP-Cron, and run in small background batches. WP-Cron depends on site visits; see Tools if your host disables it.', 'healthwarden' ); ?></p>
					</fieldset>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Scan scope', 'healthwarden' ); ?></th>
				<td>
					<fieldset>
						<legend class="screen-reader-text"><?php esc_html_e( 'Modules included in scans', 'healthwarden' ); ?></legend>
						<?php foreach ( $healthwarden_labels as $healthwarden_id => $healthwarden_label ) : ?>
							<label class="sp-check"><input type="checkbox" name="<?php echo esc_attr( $healthwarden_field( 'modules' ) ); ?>[]" value="<?php echo esc_attr( $healthwarden_id ); ?>" <?php checked( in_array( $healthwarden_id, (array) $settings['modules'], true ) ); ?>> <?php echo esc_html( $healthwarden_label ); ?></label>
						<?php endforeach; ?>
					</fieldset>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Content to scan', 'healthwarden' ); ?></th>
				<td>
					<fieldset>
						<legend class="screen-reader-text"><?php esc_html_e( 'Post types to scan', 'healthwarden' ); ?></legend>
						<?php foreach ( $healthwarden_types as $healthwarden_type ) : ?>
							<label class="sp-check"><input type="checkbox" name="<?php echo esc_attr( $healthwarden_field( 'post_types' ) ); ?>[]" value="<?php echo esc_attr( $healthwarden_type->name ); ?>" <?php checked( in_array( $healthwarden_type->name, (array) $settings['post_types'], true ) ); ?>> <?php echo esc_html( $healthwarden_type->labels->name ); ?> <code><?php echo esc_html( $healthwarden_type->name ); ?></code></label>
						<?php endforeach; ?>
						<p class="description"><?php esc_html_e( 'Published content of these types is checked for broken links and images. Content generated dynamically (shortcodes, page builders storing data elsewhere) is not rendered during scans.', 'healthwarden' ); ?></p>
					</fieldset>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="sp-batch-size"><?php esc_html_e( 'Maximum URLs per batch', 'healthwarden' ); ?></label></th>
				<td>
					<input type="number" id="sp-batch-size" class="small-text" min="1" max="50" name="<?php echo esc_attr( $healthwarden_field( 'batch_size' ) ); ?>" value="<?php echo esc_attr( (string) $settings['batch_size'] ); ?>">
					<p class="description"><?php esc_html_e( 'How many web requests one batch may make (1–50). Lower values are gentler on small servers; batches also stop after about 20 seconds.', 'healthwarden' ); ?></p>
				</td>
			</tr>
		</table>
	</section>

	<section class="sp-card sp-section" id="sp-section-links" role="tabpanel" aria-labelledby="sp-tab-links">
		<h2><?php echo esc_html( $healthwarden_sections['links'] ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Links to check', 'healthwarden' ); ?></th>
				<td>
					<label class="sp-check"><input type="checkbox" name="<?php echo esc_attr( $healthwarden_field( 'check_internal' ) ); ?>" value="1" <?php checked( $settings['check_internal'] ); ?>> <?php esc_html_e( 'Internal links (to this site)', 'healthwarden' ); ?></label>
					<label class="sp-check"><input type="checkbox" name="<?php echo esc_attr( $healthwarden_field( 'check_external' ) ); ?>" value="1" <?php checked( $settings['check_external'] ); ?>> <?php esc_html_e( 'External links (to other websites)', 'healthwarden' ); ?></label>
					<p class="description"><?php esc_html_e( 'External checks send one request per distinct URL to the linked website. Private network addresses are never requested.', 'healthwarden' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Image checks', 'healthwarden' ); ?></th>
				<td>
					<label class="sp-check"><input type="checkbox" name="<?php echo esc_attr( $healthwarden_field( 'check_alt_text' ) ); ?>" value="1" <?php checked( $settings['check_alt_text'] ); ?>> <?php esc_html_e( 'Report images without alternative text', 'healthwarden' ); ?></label>
					<fieldset class="sp-nested">
						<legend><?php esc_html_e( 'Report missing featured images for:', 'healthwarden' ); ?></legend>
						<?php foreach ( $healthwarden_types as $healthwarden_type ) : ?>
							<?php
							if ( ! post_type_supports( $healthwarden_type->name, 'thumbnail' ) ) {
								continue;
							}
							?>
							<label class="sp-check"><input type="checkbox" name="<?php echo esc_attr( $healthwarden_field( 'featured_image_post_types' ) ); ?>[]" value="<?php echo esc_attr( $healthwarden_type->name ); ?>" <?php checked( in_array( $healthwarden_type->name, (array) $settings['featured_image_post_types'], true ) ); ?>> <?php echo esc_html( $healthwarden_type->labels->name ); ?></label>
						<?php endforeach; ?>
						<p class="description"><?php esc_html_e( 'Only for post types that are also scanned. Leave empty if your theme does not use featured images.', 'healthwarden' ); ?></p>
					</fieldset>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="sp-timeout"><?php esc_html_e( 'Request timeout', 'healthwarden' ); ?></label></th>
				<td>
					<input type="number" id="sp-timeout" class="small-text" min="3" max="30" name="<?php echo esc_attr( $healthwarden_field( 'request_timeout' ) ); ?>" value="<?php echo esc_attr( (string) $settings['request_timeout'] ); ?>"> <?php esc_html_e( 'seconds', 'healthwarden' ); ?>
					<p class="description"><?php esc_html_e( 'How long to wait for a website to answer (3–30). Slow responses are reported as temporarily unavailable, not broken.', 'healthwarden' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="sp-cache"><?php esc_html_e( 'Re-check working URLs after', 'healthwarden' ); ?></label></th>
				<td>
					<input type="number" id="sp-cache" class="small-text" min="1" max="168" name="<?php echo esc_attr( $healthwarden_field( 'cache_hours' ) ); ?>" value="<?php echo esc_attr( (string) $settings['cache_hours'] ); ?>"> <?php esc_html_e( 'hours', 'healthwarden' ); ?>
					<p class="description"><?php esc_html_e( 'A URL used on many pages is checked once; its result is reused until it is older than this (1–168). Problem URLs are re-verified sooner.', 'healthwarden' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="sp-excluded"><?php esc_html_e( 'Excluded URLs', 'healthwarden' ); ?></label></th>
				<td>
					<textarea id="sp-excluded" class="large-text code" rows="5" name="<?php echo esc_attr( $healthwarden_field( 'excluded_urls' ) ); ?>" placeholder="linkedin.com&#10;https://example.com/private/*"><?php echo esc_textarea( (string) $settings['excluded_urls'] ); ?></textarea>
					<p class="description"><?php esc_html_e( 'One per line. A URL is skipped if it contains the text; use * as a wildcard. Open issues for excluded URLs are set to “Ignored”.', 'healthwarden' ); ?></p>
				</td>
			</tr>
		</table>
	</section>

	<section class="sp-card sp-section" id="sp-section-not_found" role="tabpanel" aria-labelledby="sp-tab-not_found">
		<h2><?php echo esc_html( $healthwarden_sections['not_found'] ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( '404 monitoring', 'healthwarden' ); ?></th>
				<td>
					<label class="sp-check"><input type="checkbox" name="<?php echo esc_attr( $healthwarden_field( 'monitor_404' ) ); ?>" value="1" <?php checked( $settings['monitor_404'] ); ?>> <?php esc_html_e( 'Record front-end “page not found” requests', 'healthwarden' ); ?></label>
					<p class="description"><?php esc_html_e( 'Stores the requested path, time and referring page only. No IP addresses or user agents. Admin, REST API, AJAX and cron requests are never logged.', 'healthwarden' ); ?></p>
					<label class="sp-check"><input type="checkbox" name="<?php echo esc_attr( $healthwarden_field( 'store_query_strings' ) ); ?>" value="1" <?php checked( $settings['store_query_strings'] ); ?>> <?php esc_html_e( 'Also store query strings (sensitive parameters such as tokens, emails and passwords are always removed)', 'healthwarden' ); ?></label>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="sp-404-threshold"><?php esc_html_e( 'Report a 404 as an issue after', 'healthwarden' ); ?></label></th>
				<td>
					<input type="number" id="sp-404-threshold" class="small-text" min="1" max="1000" name="<?php echo esc_attr( $healthwarden_field( 'threshold_404' ) ); ?>" value="<?php echo esc_attr( (string) $settings['threshold_404'] ); ?>"> <?php esc_html_e( 'requests', 'healthwarden' ); ?>
					<p class="description"><?php esc_html_e( 'Missing pages linked from your own site are always reported.', 'healthwarden' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="sp-404-retention"><?php esc_html_e( 'Keep 404 log for', 'healthwarden' ); ?></label></th>
				<td><input type="number" id="sp-404-retention" class="small-text" min="1" max="365" name="<?php echo esc_attr( $healthwarden_field( 'retention_404_days' ) ); ?>" value="<?php echo esc_attr( (string) $settings['retention_404_days'] ); ?>"> <?php esc_html_e( 'days', 'healthwarden' ); ?></td>
			</tr>
			<tr>
				<th scope="row"><label for="sp-404-max"><?php esc_html_e( 'Maximum distinct 404 URLs stored', 'healthwarden' ); ?></label></th>
				<td>
					<input type="number" id="sp-404-max" class="small-text" min="100" max="50000" name="<?php echo esc_attr( $healthwarden_field( 'max_404_rows' ) ); ?>" value="<?php echo esc_attr( (string) $settings['max_404_rows'] ); ?>">
					<p class="description"><?php esc_html_e( 'Protects the database from bots that request thousands of random URLs.', 'healthwarden' ); ?></p>
				</td>
			</tr>
		</table>
	</section>

	<section class="sp-card sp-section" id="sp-section-php" role="tabpanel" aria-labelledby="sp-tab-php">
		<h2><?php echo esc_html( $healthwarden_sections['php'] ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'PHP error monitor', 'healthwarden' ); ?></th>
				<td>
					<label class="sp-check"><input type="checkbox" name="<?php echo esc_attr( $healthwarden_field( 'monitor_php_errors' ) ); ?>" value="1" <?php checked( $settings['monitor_php_errors'] ); ?>> <?php esc_html_e( 'Capture PHP errors into the HealthWarden log', 'healthwarden' ); ?></label>
					<p class="description"><?php esc_html_e( 'Adds an error handler that records errors and then passes them on unchanged to any existing handler and to PHP itself, so your current logging and display settings keep working. Nothing is ever shown to visitors. Messages are stored with shortened paths and with passwords, tokens, cookies and emails removed. Errors that happen before HealthWarden loads are not captured; enable WP_DEBUG_LOG for complete logs.', 'healthwarden' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="sp-php-levels"><?php esc_html_e( 'Error levels', 'healthwarden' ); ?></label></th>
				<td>
					<select id="sp-php-levels" name="<?php echo esc_attr( $healthwarden_field( 'php_error_levels' ) ); ?>">
						<option value="errors" <?php selected( $settings['php_error_levels'], 'errors' ); ?>><?php esc_html_e( 'Fatal errors only', 'healthwarden' ); ?></option>
						<option value="errors_warnings" <?php selected( $settings['php_error_levels'], 'errors_warnings' ); ?>><?php esc_html_e( 'Errors and warnings (recommended)', 'healthwarden' ); ?></option>
						<option value="all" <?php selected( $settings['php_error_levels'], 'all' ); ?>><?php esc_html_e( 'Everything, including notices and deprecations', 'healthwarden' ); ?></option>
					</select>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="sp-php-retention"><?php esc_html_e( 'Keep PHP errors for', 'healthwarden' ); ?></label></th>
				<td><input type="number" id="sp-php-retention" class="small-text" min="1" max="90" name="<?php echo esc_attr( $healthwarden_field( 'retention_php_days' ) ); ?>" value="<?php echo esc_attr( (string) $settings['retention_php_days'] ); ?>"> <?php esc_html_e( 'days', 'healthwarden' ); ?></td>
			</tr>
		</table>
	</section>

	<section class="sp-card sp-section" id="sp-section-performance" role="tabpanel" aria-labelledby="sp-tab-performance">
		<h2><?php echo esc_html( $healthwarden_sections['performance'] ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Core Web Vitals (optional)', 'healthwarden' ); ?> <?php echo View_Helpers::tip( __( 'LCP: loading speed of the main content. CLS: visual stability. INP: responsiveness to clicks and taps.', 'healthwarden' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></th>
				<td>
					<label class="sp-check"><input type="checkbox" name="<?php echo esc_attr( $healthwarden_field( 'web_vitals' ) ); ?>" value="1" <?php checked( $settings['web_vitals'] ); ?>> <?php esc_html_e( 'Measure LCP, CLS and INP while I browse the front end', 'healthwarden' ); ?></label>
					<p class="description"><?php esc_html_e( 'Loads a small script only for logged-in HealthWarden administrators. It uses your browser’s built-in performance API and sends results to this site only – visitors are never measured. Results appear after at least 5 page views and reflect your own device and connection, not your visitors’.', 'healthwarden' ); ?></p>
				</td>
			</tr>
		</table>
	</section>

	<section class="sp-card sp-section" id="sp-section-notifications" role="tabpanel" aria-labelledby="sp-tab-notifications">
		<h2><?php echo esc_html( $healthwarden_sections['notifications'] ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Email notifications', 'healthwarden' ); ?></th>
				<td>
					<label class="sp-check"><input type="checkbox" name="<?php echo esc_attr( $healthwarden_field( 'notify_enabled' ) ); ?>" value="1" <?php checked( $settings['notify_enabled'] ); ?>> <?php esc_html_e( 'Send email notifications', 'healthwarden' ); ?></label>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="sp-email"><?php esc_html_e( 'Send to', 'healthwarden' ); ?></label></th>
				<td>
					<input type="email" id="sp-email" class="regular-text" name="<?php echo esc_attr( $healthwarden_field( 'notify_email' ) ); ?>" value="<?php echo esc_attr( (string) $settings['notify_email'] ); ?>" placeholder="<?php echo esc_attr( (string) get_option( 'admin_email' ) ); ?>">
					<p class="description"><?php esc_html_e( 'Leave empty to use the site administration email address.', 'healthwarden' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Send me', 'healthwarden' ); ?></th>
				<td>
					<label class="sp-check"><input type="checkbox" name="<?php echo esc_attr( $healthwarden_field( 'notify_critical' ) ); ?>" value="1" <?php checked( $settings['notify_critical'] ); ?>> <?php esc_html_e( 'Alerts for new critical issues (each issue is emailed once)', 'healthwarden' ); ?></label>
					<label class="sp-check"><input type="checkbox" name="<?php echo esc_attr( $healthwarden_field( 'notify_weekly' ) ); ?>" value="1" <?php checked( $settings['notify_weekly'] ); ?>> <?php esc_html_e( 'A weekly health summary', 'healthwarden' ); ?></label>
					<label class="sp-check"><input type="checkbox" name="<?php echo esc_attr( $healthwarden_field( 'notify_scan_complete' ) ); ?>" value="1" <?php checked( $settings['notify_scan_complete'] ); ?>> <?php esc_html_e( 'A message when each scan completes', 'healthwarden' ); ?></label>
					<p class="description"><?php esc_html_e( 'Emails are sent with wp_mail(). If you do not receive them, your site may need an SMTP plugin. Save your settings, then use the test button below.', 'healthwarden' ); ?></p>
				</td>
			</tr>
		</table>
	</section>

	<section class="sp-card sp-section" id="sp-section-data" role="tabpanel" aria-labelledby="sp-tab-data">
		<h2><?php echo esc_html( $healthwarden_sections['data'] ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'When HealthWarden is deleted', 'healthwarden' ); ?></th>
				<td>
					<fieldset>
						<legend class="screen-reader-text"><?php esc_html_e( 'Data on uninstall', 'healthwarden' ); ?></legend>
						<label class="sp-radio"><input type="radio" name="<?php echo esc_attr( $healthwarden_field( 'delete_data_on_uninstall' ) ); ?>" value="0" <?php checked( ! $settings['delete_data_on_uninstall'] ); ?>> <?php esc_html_e( 'Keep HealthWarden data (issues, scan history, logs and settings) so a reinstall continues where it left off', 'healthwarden' ); ?></label>
						<label class="sp-radio"><input type="radio" name="<?php echo esc_attr( $healthwarden_field( 'delete_data_on_uninstall' ) ); ?>" value="1" <?php checked( $settings['delete_data_on_uninstall'] ); ?>> <?php esc_html_e( 'Delete all HealthWarden data and database tables', 'healthwarden' ); ?></label>
						<p class="description"><?php esc_html_e( 'Deactivating the plugin never deletes data. This choice only applies when you delete the plugin from the Plugins screen.', 'healthwarden' ); ?></p>
					</fieldset>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Automatic cleanup', 'healthwarden' ); ?></th>
				<td><p class="description"><?php esc_html_e( 'Every day HealthWarden deletes 404 and PHP error entries older than their retention period, browser metrics older than 30 days, activity entries older than 90 days, resolved issues older than a year, scan history beyond the latest 100 scans, and cached results for URLs no longer used.', 'healthwarden' ); ?></p></td>
			</tr>
		</table>
	</section>

	<?php submit_button( __( 'Save settings', 'healthwarden' ) ); ?>
</form>

<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="sp-card sp-test-email">
	<?php wp_nonce_field( 'healthwarden_tools' ); ?>
	<input type="hidden" name="action" value="healthwarden_tools">
	<input type="hidden" name="tool" value="test_email">
	<p>
		<?php
		printf(
			/* translators: %s: email address */
			esc_html__( 'Send a test email to %s to confirm your site can deliver notifications.', 'healthwarden' ),
			'<strong>' . esc_html( Settings::notification_email() ) . '</strong>'
		);
		?>
		<button type="submit" class="button"><?php esc_html_e( 'Send test email', 'healthwarden' ); ?></button>
	</p>
</form>
