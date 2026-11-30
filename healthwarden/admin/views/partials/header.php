<?php
/**
 * Common page header: title, navigation, notices.
 *
 * @package HealthWarden
 *
 * @var string                                     $current View name.
 * @var array{type:string,message:string}|null     $notice  Notice.
 */

use HealthWarden\Admin\Admin;

defined( 'ABSPATH' ) || exit;

$healthwarden_titles = array(
	'dashboard'    => __( 'Dashboard', 'healthwarden' ),
	'issues'       => __( 'Issues', 'healthwarden' ),
	'issue-detail' => __( 'Issue details', 'healthwarden' ),
	'scans'        => __( 'Scans', 'healthwarden' ),
	'logs'         => __( 'Logs', 'healthwarden' ),
	'reports'      => __( 'Reports', 'healthwarden' ),
	'settings'     => __( 'Settings', 'healthwarden' ),
	'tools'        => __( 'Tools', 'healthwarden' ),
);
$healthwarden_nav    = array(
	'dashboard' => 'dashboard',
	'issues'    => 'issues',
	'scans'     => 'scans',
	'logs'      => 'logs',
	'reports'   => 'reports',
	'settings'  => 'settings',
	'tools'     => 'tools',
);
$healthwarden_active = 'issue-detail' === $current ? 'issues' : $current;
?>
<div class="wrap healthwarden">
	<div class="sp-header">
		<h1 class="sp-title">
			<span class="sp-logo" aria-hidden="true"><svg viewBox="0 0 20 20" width="28" height="28"><path d="M10 18.3l-1.1-1C4.3 13.1 1.5 10.6 1.5 7.4 1.5 4.9 3.4 3 5.9 3c1.4 0 2.8.7 3.6 1.7L10 5.3l.5-.6C11.3 3.7 12.7 3 14.1 3c2.5 0 4.4 1.9 4.4 4.4 0 .5-.1 1-.2 1.5h-4.1l-1.4-2.8-2.3 5.6-1.6-3.2-.8 1.7H4.6v1.5h4.4l.6-1.2 1.7 3.4 2.2-5.4.8 1.6h3.3c-1.4 2.4-4 4.7-6.6 7.1z"/></svg></span>
			<span><?php echo esc_html( 'HealthWarden' ); ?> <span class="sp-title-sep" aria-hidden="true">/</span> <?php echo esc_html( $healthwarden_titles[ $current ] ?? '' ); ?></span>
		</h1>
	</div>
	<nav class="nav-tab-wrapper sp-nav" aria-label="<?php esc_attr_e( 'HealthWarden sections', 'healthwarden' ); ?>">
		<?php foreach ( $healthwarden_nav as $healthwarden_key => $healthwarden_view ) : ?>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . Admin::PAGES[ $healthwarden_key ] ) ); ?>" class="nav-tab<?php echo $healthwarden_active === $healthwarden_view ? ' nav-tab-active' : ''; ?>"<?php echo $healthwarden_active === $healthwarden_view ? ' aria-current="page"' : ''; ?>><?php echo esc_html( $healthwarden_titles[ $healthwarden_view ] ); ?></a>
		<?php endforeach; ?>
	</nav>
	<hr class="wp-header-end">
	<?php
	if ( 'settings' === $current ) {
		settings_errors(); // "Settings saved." and validation messages from options.php.
	}
	?>
	<?php if ( $notice ) : ?>
		<div class="notice notice-<?php echo esc_attr( $notice['type'] ); ?> is-dismissible"><p><?php echo esc_html( $notice['message'] ); ?></p></div>
	<?php endif; ?>
	<div id="sp-live-notices" aria-live="polite"></div>
