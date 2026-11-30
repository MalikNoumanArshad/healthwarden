<?php
/**
 * Logs view: 404s, PHP errors, debug.log and activity.
 *
 * @package HealthWarden
 */

use HealthWarden\Admin\Admin;
use HealthWarden\Error_Monitor;
use HealthWarden\Logger;
use HealthWarden\Not_Found_Monitor;
use HealthWarden\Reports;
use HealthWarden\Settings;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only view parameters.
$healthwarden_tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'not_found';
$healthwarden_page = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
$healthwarden_q    = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
$healthwarden_sort = isset( $_GET['orderby'] ) && 'hits' === sanitize_key( wp_unslash( $_GET['orderby'] ) ) ? 'hits' : 'last_seen';
// phpcs:enable
$healthwarden_tabs = array(
	'not_found' => __( '404 requests', 'healthwarden' ),
	'php'       => __( 'PHP errors', 'healthwarden' ),
	'debug'     => __( 'debug.log', 'healthwarden' ),
	'activity'  => __( 'HealthWarden activity', 'healthwarden' ),
);
if ( ! isset( $healthwarden_tabs[ $healthwarden_tab ] ) ) {
	$healthwarden_tab = 'not_found';
}
$healthwarden_base = admin_url( 'admin.php?page=' . Admin::PAGES['logs'] );
$healthwarden_type = array(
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
$healthwarden_clear_button = static function ( string $tool, string $label, string $confirm ): void {
	?>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="sp-inline-form" data-sp-confirm="<?php echo esc_attr( $confirm ); ?>">
		<?php wp_nonce_field( 'healthwarden_tools' ); ?>
		<input type="hidden" name="action" value="healthwarden_tools">
		<input type="hidden" name="tool" value="<?php echo esc_attr( $tool ); ?>">
		<button type="submit" class="button button-link-delete"><?php echo esc_html( $label ); ?></button>
	</form>
	<?php
};
?>
<nav class="sp-subnav" aria-label="<?php esc_attr_e( 'Log type', 'healthwarden' ); ?>">
	<ul class="subsubsub">
		<?php
		$healthwarden_links = array();
		foreach ( $healthwarden_tabs as $healthwarden_key => $healthwarden_label ) {
			$healthwarden_links[] = sprintf( '<li><a href="%s"%s>%s</a></li>', esc_url( add_query_arg( 'tab', $healthwarden_key, $healthwarden_base ) ), $healthwarden_tab === $healthwarden_key ? ' class="current" aria-current="page"' : '', esc_html( $healthwarden_label ) );
		}
		echo implode( ' | ', $healthwarden_links ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
		?>
	</ul>
</nav>
<div class="clear"></div>

<?php if ( 'debug' === $healthwarden_tab ) : ?>
	<?php
	// On multisite, debug.log is shared by every site in the network: only super admins may read it.
	$healthwarden_log = is_multisite() && ! is_super_admin()
		? array(
			'available' => false,
			'lines'     => array(),
			'size'      => 0,
			'reason'    => __( 'On a multisite network the debug log contains errors from every site, so only network (super) administrators can view it.', 'healthwarden' ),
		)
		: Error_Monitor::read_debug_log_tail();
	?>
	<div class="sp-card">
		<h2 class="sp-card-title"><?php esc_html_e( 'WordPress debug log (last 200 lines)', 'healthwarden' ); ?></h2>
		<?php if ( ! $healthwarden_log['available'] ) : ?>
			<p><?php echo esc_html( $healthwarden_log['reason'] ); ?></p>
			<p class="description"><?php esc_html_e( 'To let WordPress write errors to a log file, a developer or your host can add these lines to wp-config.php (above “That’s all, stop editing!”). HealthWarden never edits wp-config.php itself:', 'healthwarden' ); ?></p>
			<pre class="sp-code">define( 'WP_DEBUG', true );
define( 'WP_DEBUG_LOG', true );
define( 'WP_DEBUG_DISPLAY', false );</pre>
		<?php else : ?>
			<p class="description">
				<?php
				printf(
					/* translators: %s: file size */
					esc_html__( 'File size: %s. Server paths are shortened and secrets such as passwords and tokens are hidden.', 'healthwarden' ),
					esc_html( size_format( $healthwarden_log['size'] ) )
				);
				?>
			</p>
			<pre class="sp-code sp-log"><?php echo esc_html( implode( "\n", $healthwarden_log['lines'] ) ); ?></pre>
		<?php endif; ?>
	</div>
	<?php
	return;
endif;

$healthwarden_result = Logger::query(
	$healthwarden_type[ $healthwarden_tab ],
	array(
		'page'     => $healthwarden_page,
		'per_page' => 50,
		'search'   => $healthwarden_q,
		'orderby'  => $healthwarden_sort,
	)
);
$healthwarden_pages  = (int) ceil( $healthwarden_result['total'] / 50 );
?>
<div class="sp-card">
	<div class="sp-toolbar">
		<?php if ( 'not_found' === $healthwarden_tab ) : ?>
			<p class="description">
				<?php
				echo esc_html(
					Settings::get( 'monitor_404' )
						/* translators: %d: days */
						? sprintf( __( '404 monitoring is on. Only the path and the referring page are stored (no IP addresses), for %d days.', 'healthwarden' ), (int) Settings::get( 'retention_404_days' ) )
						: __( '404 monitoring is off. Enable it in Settings.', 'healthwarden' )
				);
				?>
			</p>
			<?php $healthwarden_clear_button( 'clear_404', __( 'Clear 404 log', 'healthwarden' ), __( 'Delete all recorded 404 requests? This cannot be undone.', 'healthwarden' ) ); ?>
		<?php elseif ( 'php' === $healthwarden_tab ) : ?>
			<p class="description">
				<?php
				if ( ! Settings::get( 'monitor_php_errors' ) ) {
					esc_html_e( 'The PHP error monitor is off. Enable it in Settings → PHP errors, or use the debug.log tab if WP_DEBUG_LOG is enabled.', 'healthwarden' );
				} else {
					printf(
						/* translators: %d: days */
						esc_html__( 'The PHP error monitor is on. Identical errors are grouped; entries are kept for %d days. Errors raised before HealthWarden loads (for example in plugins that load earlier) cannot be captured – use debug.log for those.', 'healthwarden' ),
						(int) Settings::get( 'retention_php_days' )
					);
				}
				?>
			</p>
			<?php $healthwarden_clear_button( 'clear_php', __( 'Clear PHP error log', 'healthwarden' ), __( 'Delete all recorded PHP errors? Related issues will be resolved by the next scan if the errors do not occur again.', 'healthwarden' ) ); ?>
		<?php else : ?>
			<p class="description"><?php esc_html_e( 'Scan events and warnings recorded by HealthWarden, kept for 90 days.', 'healthwarden' ); ?></p>
			<?php $healthwarden_clear_button( 'clear_events', __( 'Clear activity log', 'healthwarden' ), __( 'Delete the HealthWarden activity log?', 'healthwarden' ) ); ?>
		<?php endif; ?>
	</div>

	<form method="get" class="sp-log-search">
		<input type="hidden" name="page" value="<?php echo esc_attr( Admin::PAGES['logs'] ); ?>">
		<input type="hidden" name="tab" value="<?php echo esc_attr( $healthwarden_tab ); ?>">
		<label class="screen-reader-text" for="sp-log-search"><?php esc_html_e( 'Search log', 'healthwarden' ); ?></label>
		<input type="search" id="sp-log-search" name="s" value="<?php echo esc_attr( $healthwarden_q ); ?>">
		<?php if ( 'activity' !== $healthwarden_tab ) : ?>
			<label for="sp-log-sort"><?php esc_html_e( 'Sort by', 'healthwarden' ); ?></label>
			<select id="sp-log-sort" name="orderby">
				<option value="last_seen" <?php selected( $healthwarden_sort, 'last_seen' ); ?>><?php esc_html_e( 'Most recent', 'healthwarden' ); ?></option>
				<option value="hits" <?php selected( $healthwarden_sort, 'hits' ); ?>><?php esc_html_e( 'Most frequent', 'healthwarden' ); ?></option>
			</select>
		<?php endif; ?>
		<button type="submit" class="button"><?php esc_html_e( 'Search', 'healthwarden' ); ?></button>
	</form>

	<?php if ( empty( $healthwarden_result['rows'] ) ) : ?>
		<div class="sp-empty-state"><p><?php echo '' !== $healthwarden_q ? esc_html__( 'No entries match your search.', 'healthwarden' ) : esc_html__( 'No entries recorded yet.', 'healthwarden' ); ?></p></div>
	<?php elseif ( 'not_found' === $healthwarden_tab ) : ?>
		<table class="widefat striped sp-compact">
			<thead><tr>
				<th scope="col"><?php esc_html_e( 'Requested path', 'healthwarden' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Hits', 'healthwarden' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Last referrer', 'healthwarden' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Last seen', 'healthwarden' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Suggested redirect target', 'healthwarden' ); ?></th>
				<th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'healthwarden' ); ?></span></th>
			</tr></thead>
			<tbody>
			<?php foreach ( $healthwarden_result['rows'] as $healthwarden_row ) : ?>
				<?php
				$healthwarden_ctx  = json_decode( (string) $healthwarden_row->context, true );
				$healthwarden_sugg = Not_Found_Monitor::suggest_target( (string) $healthwarden_row->url );
				?>
				<tr>
					<td class="sp-url"><?php echo esc_html( (string) $healthwarden_row->url ); ?>
						<?php if ( ! empty( $healthwarden_ctx['internal_referrer'] ) && Not_Found_Monitor::referrer_links_to( (string) $healthwarden_row->referrer, (string) $healthwarden_row->url ) ) : ?><br><span class="sp-badge sp-sev-medium"><?php esc_html_e( 'Linked from your site', 'healthwarden' ); ?></span><?php endif; ?>
					</td>
					<td><?php echo esc_html( number_format_i18n( (int) $healthwarden_row->hits ) ); ?></td>
					<td class="sp-url"><?php echo esc_html( (string) $healthwarden_row->referrer ?: '–' ); ?></td>
					<td><?php echo esc_html( Reports::human_ago( $healthwarden_row->last_seen ) ); ?></td>
					<td><?php echo $healthwarden_sugg ? '<a href="' . esc_url( $healthwarden_sugg['url'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $healthwarden_sugg['title'] ) . '</a>' : '–'; ?></td>
					<td>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<?php wp_nonce_field( 'healthwarden_delete_log' ); ?>
							<input type="hidden" name="action" value="healthwarden_delete_log">
							<input type="hidden" name="tab" value="not_found">
							<input type="hidden" name="log" value="<?php echo esc_attr( (string) $healthwarden_row->id ); ?>">
							<button type="submit" class="button-link button-link-delete"><?php esc_html_e( 'Delete', 'healthwarden' ); ?></button>
						</form>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<p class="description"><?php esc_html_e( 'Suggestions are based on pages with a similar address. HealthWarden does not create redirects; use a redirect plugin or your server configuration if you want one.', 'healthwarden' ); ?></p>
	<?php elseif ( 'php' === $healthwarden_tab ) : ?>
		<table class="widefat striped sp-compact">
			<thead><tr>
				<th scope="col"><?php esc_html_e( 'Type', 'healthwarden' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Message', 'healthwarden' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Location', 'healthwarden' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Count', 'healthwarden' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Last seen', 'healthwarden' ); ?></th>
			</tr></thead>
			<tbody>
			<?php foreach ( $healthwarden_result['rows'] as $healthwarden_row ) : ?>
				<?php $healthwarden_ctx = json_decode( (string) $healthwarden_row->context, true ); ?>
				<tr>
					<td><span class="sp-badge sp-php-<?php echo esc_attr( (string) $healthwarden_row->level ); ?>"><?php echo esc_html( (string) $healthwarden_row->level ); ?></span></td>
					<td class="sp-message"><?php echo esc_html( (string) $healthwarden_row->message ); ?></td>
					<td><code><?php echo esc_html( (string) ( $healthwarden_ctx['file'] ?? '' ) . ':' . (int) ( $healthwarden_ctx['line'] ?? 0 ) ); ?></code><br><span class="description"><?php echo esc_html( (string) $healthwarden_row->source ); ?></span></td>
					<td><?php echo esc_html( number_format_i18n( (int) $healthwarden_row->hits ) ); ?></td>
					<td title="<?php echo esc_attr( Reports::format_date( $healthwarden_row->last_seen ) ); ?>"><?php echo esc_html( Reports::human_ago( $healthwarden_row->last_seen ) ); ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
	<?php else : ?>
		<table class="widefat striped sp-compact">
			<thead><tr>
				<th scope="col"><?php esc_html_e( 'Time', 'healthwarden' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Level', 'healthwarden' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Event', 'healthwarden' ); ?></th>
			</tr></thead>
			<tbody>
			<?php foreach ( $healthwarden_result['rows'] as $healthwarden_row ) : ?>
				<tr>
					<td><?php echo esc_html( Reports::format_date( $healthwarden_row->last_seen ) ); ?></td>
					<td><?php echo esc_html( (string) $healthwarden_row->level ); ?></td>
					<td class="sp-message"><?php echo esc_html( (string) $healthwarden_row->message ); ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
	<?php endif; ?>

	<?php if ( $healthwarden_pages > 1 ) : ?>
		<div class="tablenav"><div class="tablenav-pages">
			<?php
			echo wp_kses_post(
				paginate_links(
					array(
						'base'    => add_query_arg( 'paged', '%#%' ),
						'format'  => '',
						'current' => $healthwarden_page,
						'total'   => $healthwarden_pages,
					)
				)
			);
			?>
		</div></div>
	<?php endif; ?>
</div>
