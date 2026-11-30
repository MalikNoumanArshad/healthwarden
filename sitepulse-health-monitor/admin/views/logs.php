<?php
/**
 * Logs view: 404s, PHP errors, debug.log and activity.
 *
 * @package SitePulse
 */

use SitePulse\Admin\Admin;
use SitePulse\Error_Monitor;
use SitePulse\Logger;
use SitePulse\Not_Found_Monitor;
use SitePulse\Reports;
use SitePulse\Settings;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only view parameters.
$sitepulse_tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'not_found';
$sitepulse_page = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
$sitepulse_q    = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
$sitepulse_sort = isset( $_GET['orderby'] ) && 'hits' === $_GET['orderby'] ? 'hits' : 'last_seen';
// phpcs:enable
$sitepulse_tabs = array(
	'not_found' => __( '404 requests', 'sitepulse-health-monitor' ),
	'php'       => __( 'PHP errors', 'sitepulse-health-monitor' ),
	'debug'     => __( 'debug.log', 'sitepulse-health-monitor' ),
	'activity'  => __( 'SitePulse activity', 'sitepulse-health-monitor' ),
);
if ( ! isset( $sitepulse_tabs[ $sitepulse_tab ] ) ) {
	$sitepulse_tab = 'not_found';
}
$sitepulse_base = admin_url( 'admin.php?page=' . Admin::PAGES['logs'] );
$sitepulse_type = array(
	'not_found' => Logger::TYPE_404,
	'php'       => Logger::TYPE_PHP,
	'activity'  => Logger::TYPE_EVENT,
);

/**
 * Render a "clear log" button.
 *
 * @param string $tool  Tool id.
 * @param string $label Button label.
 * @param string $confirm Confirmation text.
 */
$sitepulse_clear_button = static function ( string $tool, string $label, string $confirm ): void {
	?>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="sp-inline-form" data-sp-confirm="<?php echo esc_attr( $confirm ); ?>">
		<?php wp_nonce_field( 'sitepulse_tools' ); ?>
		<input type="hidden" name="action" value="sitepulse_tools">
		<input type="hidden" name="tool" value="<?php echo esc_attr( $tool ); ?>">
		<button type="submit" class="button button-link-delete"><?php echo esc_html( $label ); ?></button>
	</form>
	<?php
};
?>
<nav class="sp-subnav" aria-label="<?php esc_attr_e( 'Log type', 'sitepulse-health-monitor' ); ?>">
	<ul class="subsubsub">
		<?php
		$sitepulse_links = array();
		foreach ( $sitepulse_tabs as $sitepulse_key => $sitepulse_label ) {
			$sitepulse_links[] = sprintf( '<li><a href="%s"%s>%s</a></li>', esc_url( add_query_arg( 'tab', $sitepulse_key, $sitepulse_base ) ), $sitepulse_tab === $sitepulse_key ? ' class="current" aria-current="page"' : '', esc_html( $sitepulse_label ) );
		}
		echo implode( ' | ', $sitepulse_links ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
		?>
	</ul>
</nav>
<div class="clear"></div>

<?php if ( 'debug' === $sitepulse_tab ) : ?>
	<?php
	// On multisite, debug.log is shared by every site in the network: only super admins may read it.
	$sitepulse_log = is_multisite() && ! is_super_admin()
		? array(
			'available' => false,
			'lines'     => array(),
			'size'      => 0,
			'reason'    => __( 'On a multisite network the debug log contains errors from every site, so only network (super) administrators can view it.', 'sitepulse-health-monitor' ),
		)
		: Error_Monitor::read_debug_log_tail();
	?>
	<div class="sp-card">
		<h2 class="sp-card-title"><?php esc_html_e( 'WordPress debug log (last 200 lines)', 'sitepulse-health-monitor' ); ?></h2>
		<?php if ( ! $sitepulse_log['available'] ) : ?>
			<p><?php echo esc_html( $sitepulse_log['reason'] ); ?></p>
			<p class="description"><?php esc_html_e( 'To let WordPress write errors to a log file, a developer or your host can add these lines to wp-config.php (above “That’s all, stop editing!”). SitePulse never edits wp-config.php itself:', 'sitepulse-health-monitor' ); ?></p>
			<pre class="sp-code">define( 'WP_DEBUG', true );
define( 'WP_DEBUG_LOG', true );
define( 'WP_DEBUG_DISPLAY', false );</pre>
		<?php else : ?>
			<p class="description">
				<?php
				printf(
					/* translators: %s: file size */
					esc_html__( 'File size: %s. Server paths are shortened and secrets such as passwords and tokens are hidden.', 'sitepulse-health-monitor' ),
					esc_html( size_format( $sitepulse_log['size'] ) )
				);
				?>
			</p>
			<pre class="sp-code sp-log"><?php echo esc_html( implode( "\n", $sitepulse_log['lines'] ) ); ?></pre>
		<?php endif; ?>
	</div>
	<?php
	return;
endif;

$sitepulse_result = Logger::query(
	$sitepulse_type[ $sitepulse_tab ],
	array(
		'page'     => $sitepulse_page,
		'per_page' => 50,
		'search'   => $sitepulse_q,
		'orderby'  => $sitepulse_sort,
	)
);
$sitepulse_pages  = (int) ceil( $sitepulse_result['total'] / 50 );
?>
<div class="sp-card">
	<div class="sp-toolbar">
		<?php if ( 'not_found' === $sitepulse_tab ) : ?>
			<p class="description">
				<?php
				echo esc_html(
					Settings::get( 'monitor_404' )
						/* translators: %d: days */
						? sprintf( __( '404 monitoring is on. Only the path and the referring page are stored (no IP addresses), for %d days.', 'sitepulse-health-monitor' ), (int) Settings::get( 'retention_404_days' ) )
						: __( '404 monitoring is off. Enable it in Settings.', 'sitepulse-health-monitor' )
				);
				?>
			</p>
			<?php $sitepulse_clear_button( 'clear_404', __( 'Clear 404 log', 'sitepulse-health-monitor' ), __( 'Delete all recorded 404 requests? This cannot be undone.', 'sitepulse-health-monitor' ) ); ?>
		<?php elseif ( 'php' === $sitepulse_tab ) : ?>
			<p class="description">
				<?php
				if ( ! Settings::get( 'monitor_php_errors' ) ) {
					esc_html_e( 'The PHP error monitor is off. Enable it in Settings → PHP errors, or use the debug.log tab if WP_DEBUG_LOG is enabled.', 'sitepulse-health-monitor' );
				} else {
					printf(
						/* translators: %d: days */
						esc_html__( 'The PHP error monitor is on. Identical errors are grouped; entries are kept for %d days. Errors raised before SitePulse loads (for example in plugins that load earlier) cannot be captured – use debug.log for those.', 'sitepulse-health-monitor' ),
						(int) Settings::get( 'retention_php_days' )
					);
				}
				?>
			</p>
			<?php $sitepulse_clear_button( 'clear_php', __( 'Clear PHP error log', 'sitepulse-health-monitor' ), __( 'Delete all recorded PHP errors? Related issues will be resolved by the next scan if the errors do not occur again.', 'sitepulse-health-monitor' ) ); ?>
		<?php else : ?>
			<p class="description"><?php esc_html_e( 'Scan events and warnings recorded by SitePulse, kept for 90 days.', 'sitepulse-health-monitor' ); ?></p>
			<?php $sitepulse_clear_button( 'clear_events', __( 'Clear activity log', 'sitepulse-health-monitor' ), __( 'Delete the SitePulse activity log?', 'sitepulse-health-monitor' ) ); ?>
		<?php endif; ?>
	</div>

	<form method="get" class="sp-log-search">
		<input type="hidden" name="page" value="<?php echo esc_attr( Admin::PAGES['logs'] ); ?>">
		<input type="hidden" name="tab" value="<?php echo esc_attr( $sitepulse_tab ); ?>">
		<label class="screen-reader-text" for="sp-log-search"><?php esc_html_e( 'Search log', 'sitepulse-health-monitor' ); ?></label>
		<input type="search" id="sp-log-search" name="s" value="<?php echo esc_attr( $sitepulse_q ); ?>">
		<?php if ( 'activity' !== $sitepulse_tab ) : ?>
			<label for="sp-log-sort"><?php esc_html_e( 'Sort by', 'sitepulse-health-monitor' ); ?></label>
			<select id="sp-log-sort" name="orderby">
				<option value="last_seen" <?php selected( $sitepulse_sort, 'last_seen' ); ?>><?php esc_html_e( 'Most recent', 'sitepulse-health-monitor' ); ?></option>
				<option value="hits" <?php selected( $sitepulse_sort, 'hits' ); ?>><?php esc_html_e( 'Most frequent', 'sitepulse-health-monitor' ); ?></option>
			</select>
		<?php endif; ?>
		<button type="submit" class="button"><?php esc_html_e( 'Search', 'sitepulse-health-monitor' ); ?></button>
	</form>

	<?php if ( empty( $sitepulse_result['rows'] ) ) : ?>
		<div class="sp-empty-state"><p><?php echo '' !== $sitepulse_q ? esc_html__( 'No entries match your search.', 'sitepulse-health-monitor' ) : esc_html__( 'No entries recorded yet.', 'sitepulse-health-monitor' ); ?></p></div>
	<?php elseif ( 'not_found' === $sitepulse_tab ) : ?>
		<table class="widefat striped sp-compact">
			<thead><tr>
				<th scope="col"><?php esc_html_e( 'Requested path', 'sitepulse-health-monitor' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Hits', 'sitepulse-health-monitor' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Last referrer', 'sitepulse-health-monitor' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Last seen', 'sitepulse-health-monitor' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Suggested redirect target', 'sitepulse-health-monitor' ); ?></th>
				<th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'sitepulse-health-monitor' ); ?></span></th>
			</tr></thead>
			<tbody>
			<?php foreach ( $sitepulse_result['rows'] as $sitepulse_row ) : ?>
				<?php
				$sitepulse_ctx  = json_decode( (string) $sitepulse_row->context, true );
				$sitepulse_sugg = Not_Found_Monitor::suggest_target( (string) $sitepulse_row->url );
				?>
				<tr>
					<td class="sp-url"><?php echo esc_html( (string) $sitepulse_row->url ); ?>
						<?php if ( ! empty( $sitepulse_ctx['internal_referrer'] ) && Not_Found_Monitor::referrer_links_to( (string) $sitepulse_row->referrer, (string) $sitepulse_row->url ) ) : ?><br><span class="sp-badge sp-sev-medium"><?php esc_html_e( 'Linked from your site', 'sitepulse-health-monitor' ); ?></span><?php endif; ?>
					</td>
					<td><?php echo esc_html( number_format_i18n( (int) $sitepulse_row->hits ) ); ?></td>
					<td class="sp-url"><?php echo esc_html( (string) $sitepulse_row->referrer ?: '–' ); ?></td>
					<td><?php echo esc_html( Reports::human_ago( $sitepulse_row->last_seen ) ); ?></td>
					<td><?php echo $sitepulse_sugg ? '<a href="' . esc_url( $sitepulse_sugg['url'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $sitepulse_sugg['title'] ) . '</a>' : '–'; ?></td>
					<td>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<?php wp_nonce_field( 'sitepulse_delete_log' ); ?>
							<input type="hidden" name="action" value="sitepulse_delete_log">
							<input type="hidden" name="tab" value="not_found">
							<input type="hidden" name="log" value="<?php echo esc_attr( (string) $sitepulse_row->id ); ?>">
							<button type="submit" class="button-link button-link-delete"><?php esc_html_e( 'Delete', 'sitepulse-health-monitor' ); ?></button>
						</form>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<p class="description"><?php esc_html_e( 'Suggestions are based on pages with a similar address. SitePulse does not create redirects; use a redirect plugin or your server configuration if you want one.', 'sitepulse-health-monitor' ); ?></p>
	<?php elseif ( 'php' === $sitepulse_tab ) : ?>
		<table class="widefat striped sp-compact">
			<thead><tr>
				<th scope="col"><?php esc_html_e( 'Type', 'sitepulse-health-monitor' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Message', 'sitepulse-health-monitor' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Location', 'sitepulse-health-monitor' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Count', 'sitepulse-health-monitor' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Last seen', 'sitepulse-health-monitor' ); ?></th>
			</tr></thead>
			<tbody>
			<?php foreach ( $sitepulse_result['rows'] as $sitepulse_row ) : ?>
				<?php $sitepulse_ctx = json_decode( (string) $sitepulse_row->context, true ); ?>
				<tr>
					<td><span class="sp-badge sp-php-<?php echo esc_attr( (string) $sitepulse_row->level ); ?>"><?php echo esc_html( (string) $sitepulse_row->level ); ?></span></td>
					<td class="sp-message"><?php echo esc_html( (string) $sitepulse_row->message ); ?></td>
					<td><code><?php echo esc_html( (string) ( $sitepulse_ctx['file'] ?? '' ) . ':' . (int) ( $sitepulse_ctx['line'] ?? 0 ) ); ?></code><br><span class="description"><?php echo esc_html( (string) $sitepulse_row->source ); ?></span></td>
					<td><?php echo esc_html( number_format_i18n( (int) $sitepulse_row->hits ) ); ?></td>
					<td title="<?php echo esc_attr( Reports::format_date( $sitepulse_row->last_seen ) ); ?>"><?php echo esc_html( Reports::human_ago( $sitepulse_row->last_seen ) ); ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
	<?php else : ?>
		<table class="widefat striped sp-compact">
			<thead><tr>
				<th scope="col"><?php esc_html_e( 'Time', 'sitepulse-health-monitor' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Level', 'sitepulse-health-monitor' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Event', 'sitepulse-health-monitor' ); ?></th>
			</tr></thead>
			<tbody>
			<?php foreach ( $sitepulse_result['rows'] as $sitepulse_row ) : ?>
				<tr>
					<td><?php echo esc_html( Reports::format_date( $sitepulse_row->last_seen ) ); ?></td>
					<td><?php echo esc_html( (string) $sitepulse_row->level ); ?></td>
					<td class="sp-message"><?php echo esc_html( (string) $sitepulse_row->message ); ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
	<?php endif; ?>

	<?php if ( $sitepulse_pages > 1 ) : ?>
		<div class="tablenav"><div class="tablenav-pages">
			<?php
			echo wp_kses_post(
				paginate_links(
					array(
						'base'    => add_query_arg( 'paged', '%#%' ),
						'format'  => '',
						'current' => $sitepulse_page,
						'total'   => $sitepulse_pages,
					)
				)
			);
			?>
		</div></div>
	<?php endif; ?>
</div>
