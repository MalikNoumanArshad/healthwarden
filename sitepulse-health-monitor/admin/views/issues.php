<?php
/**
 * Issues list view.
 *
 * @package SitePulse
 *
 * @var \SitePulse\Admin\Issues_List_Table $table List table.
 */

use SitePulse\Admin\Admin;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only filters passed through to the export link.
$sitepulse_export = wp_nonce_url(
	add_query_arg(
		array(
			'action'   => 'sitepulse_export_csv',
			'status'   => isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : 'active',
			'severity' => isset( $_GET['severity'] ) ? sanitize_key( wp_unslash( $_GET['severity'] ) ) : '',
			'scanner'  => isset( $_GET['scanner'] ) ? sanitize_key( wp_unslash( $_GET['scanner'] ) ) : '',
			's'        => isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '',
		),
		admin_url( 'admin-post.php' )
	),
	'sitepulse_export_csv'
);
// phpcs:enable
?>
<div class="sp-toolbar">
	<p class="description"><?php esc_html_e( 'Issues are only marked resolved when a completed scan or a recheck verifies the problem is gone, or when you change the status yourself.', 'sitepulse-health-monitor' ); ?></p>
	<a class="button" href="<?php echo esc_url( $sitepulse_export ); ?>"><?php esc_html_e( 'Export these issues (CSV)', 'sitepulse-health-monitor' ); ?></a>
</div>
<?php $table->views(); ?>
<form method="get">
	<input type="hidden" name="page" value="<?php echo esc_attr( Admin::PAGES['issues'] ); ?>">
	<?php if ( isset( $_GET['status'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
		<input type="hidden" name="status" value="<?php echo esc_attr( sanitize_key( wp_unslash( $_GET['status'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>">
	<?php endif; ?>
	<?php $table->search_box( __( 'Search issues', 'sitepulse-health-monitor' ), 'sitepulse-issue' ); ?>
	<?php $table->display(); ?>
</form>
