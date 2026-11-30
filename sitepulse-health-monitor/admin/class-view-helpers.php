<?php
/**
 * Small rendering helpers shared by admin views.
 *
 * @package SitePulse
 */

namespace SitePulse\Admin;

use SitePulse\Issues;

defined( 'ABSPATH' ) || exit;

/**
 * All methods return escaped HTML.
 */
final class View_Helpers {

	/**
	 * Severity badge.
	 *
	 * @param string $severity Severity.
	 * @return string
	 */
	public static function severity_badge( string $severity ): string {
		$labels = Issues::severity_labels();
		return '<span class="sp-badge sp-sev-' . esc_attr( $severity ) . '">' . esc_html( $labels[ $severity ] ?? $severity ) . '</span>';
	}

	/**
	 * Status badge.
	 *
	 * @param string $status Status.
	 * @return string
	 */
	public static function status_badge( string $status ): string {
		$labels = Issues::status_labels();
		return '<span class="sp-status sp-status-' . esc_attr( $status ) . '">' . esc_html( $labels[ $status ] ?? $status ) . '</span>';
	}

	/**
	 * Accessible tooltip trigger.
	 *
	 * @param string $text Help text.
	 * @return string
	 */
	public static function tip( string $text ): string {
		return '<span class="sp-tip" tabindex="0" role="img" aria-label="' . esc_attr( $text ) . '" data-tip="' . esc_attr( $text ) . '"><span aria-hidden="true">?</span></span>';
	}

	/**
	 * Where the issue was found.
	 *
	 * @param object $issue Issue.
	 * @return string
	 */
	public static function source_html( object $issue ): string {
		$details = is_array( $issue->details ) ? $issue->details : array();
		switch ( $issue->object_type ) {
			case 'post':
				$title = (string) ( $details['source_title'] ?? get_the_title( (int) $issue->object_id ) );
				$edit  = get_edit_post_link( (int) $issue->object_id );
				$label = '' !== $title ? $title : '#' . (int) $issue->object_id;
				return $edit ? '<a href="' . esc_url( $edit ) . '">' . esc_html( $label ) . '</a>' : esc_html( $label );
			case 'attachment':
				$edit = get_edit_post_link( (int) $issue->object_id );
				$text = __( 'Media item', 'sitepulse-health-monitor' ) . ' #' . (int) $issue->object_id;
				return $edit ? '<a href="' . esc_url( $edit ) . '">' . esc_html( $text ) . '</a>' : esc_html( $text );
			case 'plugin':
				return esc_html__( 'Plugin', 'sitepulse-health-monitor' ) . ': <code>' . esc_html( dirname( (string) $issue->object_ref ) !== '.' ? dirname( (string) $issue->object_ref ) : (string) $issue->object_ref ) . '</code>';
			case 'theme':
				return $issue->object_ref ? esc_html__( 'Theme', 'sitepulse-health-monitor' ) . ': <code>' . esc_html( (string) $issue->object_ref ) . '</code>' : esc_html__( 'Themes', 'sitepulse-health-monitor' );
			case 'url':
				return esc_html__( 'Visitor requests', 'sitepulse-health-monitor' );
			case 'log':
				return esc_html( (string) ( $details['component'] ?? $issue->object_ref ) );
			default:
				return esc_html__( 'Site configuration', 'sitepulse-health-monitor' );
		}
	}

	/**
	 * Safe "fix" links for an issue: they only open the right WordPress screen.
	 *
	 * @param object $issue Issue.
	 * @return array<int,array{url:string,label:string,external?:bool}>
	 */
	public static function fix_links( object $issue ): array {
		$links   = array();
		$details = is_array( $issue->details ) ? $issue->details : array();
		$type    = (string) $issue->issue_type;

		if ( 'post' === $issue->object_type && $issue->object_id ) {
			$edit = get_edit_post_link( (int) $issue->object_id, 'raw' );
			if ( $edit ) {
				$links[] = array(
					'url'   => $edit,
					'label' => __( 'Edit the source post', 'sitepulse-health-monitor' ),
				);
			}
			$view = get_permalink( (int) $issue->object_id );
			if ( $view ) {
				$links[] = array(
					'url'      => $view,
					'label'    => __( 'View the source post', 'sitepulse-health-monitor' ),
					'external' => true,
				);
			}
		}
		$attachment = (int) ( $details['attachment_id'] ?? 0 );
		if ( $attachment && get_post( $attachment ) ) {
			$links[] = array(
				'url'   => (string) get_edit_post_link( $attachment, 'raw' ),
				'label' => __( 'Open the media item', 'sitepulse-health-monitor' ),
			);
		} elseif ( 'attachment' === $issue->object_type && $issue->object_id ) {
			$links[] = array(
				'url'   => (string) get_edit_post_link( (int) $issue->object_id, 'raw' ),
				'label' => __( 'Open the media item', 'sitepulse-health-monitor' ),
			);
		}

		if ( in_array( $type, array( 'plugin_update', 'theme_update' ), true ) && current_user_can( 'update_plugins' ) ) {
			$links[] = array(
				'url'   => admin_url( 'update-core.php' ),
				'label' => __( 'Go to Dashboard → Updates', 'sitepulse-health-monitor' ),
			);
		}
		if ( 'plugin' === $issue->object_type && current_user_can( 'activate_plugins' ) ) {
			$links[] = array(
				'url'   => admin_url( 'inactive_plugin' === $type ? 'plugins.php?plugin_status=inactive' : 'plugins.php' ),
				'label' => __( 'Open the Plugins screen', 'sitepulse-health-monitor' ),
			);
		}
		if ( 'theme' === $issue->object_type && current_user_can( 'switch_themes' ) ) {
			$links[] = array(
				'url'   => admin_url( 'themes.php' ),
				'label' => __( 'Open Appearance → Themes', 'sitepulse-health-monitor' ),
			);
		}
		if ( 0 === strpos( $type, 'site_health_' ) ) {
			$links[] = array(
				'url'   => admin_url( 'site-health.php' ),
				'label' => __( 'Open Site Health', 'sitepulse-health-monitor' ),
			);
		}
		if ( in_array( $type, array( 'search_engines_discouraged', 'privileged_registration' ), true ) && $issue->affected_url ) {
			$links[] = array(
				'url'   => (string) $issue->affected_url,
				'label' => __( 'Open the related settings screen', 'sitepulse-health-monitor' ),
			);
		}
		if ( 'not_found' === $issue->scanner ) {
			if ( ! empty( $details['suggestion']['url'] ) ) {
				$links[] = array(
					'url'      => (string) $details['suggestion']['url'],
					'label'    => __( 'View the suggested redirect target', 'sitepulse-health-monitor' ),
					'external' => true,
				);
			}
			if ( ! empty( $details['referrer'] ) && \SitePulse\Security::is_internal_url( (string) $details['referrer'] ) ) {
				$links[] = array(
					'url'      => (string) $details['referrer'],
					'label'    => __( 'Open the page that links here', 'sitepulse-health-monitor' ),
					'external' => true,
				);
			}
		}
		if ( 'php_errors' === $issue->scanner ) {
			$links[] = array(
				'url'   => admin_url( 'admin.php?page=' . Admin::PAGES['logs'] . '&tab=php' ),
				'label' => __( 'View the PHP error log', 'sitepulse-health-monitor' ),
			);
			$links[] = array(
				'url'   => admin_url( 'admin.php?page=' . Admin::PAGES['tools'] . '#sp-conflicts' ),
				'label' => __( 'Conflict diagnosis guide', 'sitepulse-health-monitor' ),
			);
		}
		return $links;
	}

	/**
	 * The most useful fix link (for row actions).
	 *
	 * @param object $issue Issue.
	 * @return array{url:string,label:string}|null
	 */
	public static function primary_fix_link( object $issue ): ?array {
		$links = self::fix_links( $issue );
		foreach ( $links as $link ) {
			if ( empty( $link['external'] ) ) {
				return $link;
			}
		}
		return null;
	}

	/**
	 * Circular score gauge (SVG).
	 *
	 * @param int    $score Score 0-100.
	 * @param string $grade good|fair|poor.
	 * @return string
	 */
	public static function score_ring( int $score, string $grade ): string {
		$radius = 52;
		$circ   = 2 * M_PI * $radius;
		$offset = $circ * ( 1 - max( 0, min( 100, $score ) ) / 100 );
		/* translators: %d: score */
		$label = sprintf( __( 'Health score %d out of 100', 'sitepulse-health-monitor' ), $score );
		return sprintf(
			'<svg class="sp-ring sp-grade-%1$s" viewBox="0 0 120 120" role="img" aria-label="%2$s"><circle class="sp-ring-track" cx="60" cy="60" r="%3$d"/><circle class="sp-ring-value" cx="60" cy="60" r="%3$d" stroke-dasharray="%4$.2f" stroke-dashoffset="%5$.2f" transform="rotate(-90 60 60)"/><text x="60" y="58" class="sp-ring-score">%6$d</text><text x="60" y="78" class="sp-ring-max">/ 100</text></svg>',
			esc_attr( $grade ),
			esc_attr( $label ),
			$radius,
			$circ,
			$offset,
			$score
		);
	}

	/**
	 * Score trend line chart (SVG) with an accessible data table fallback.
	 *
	 * @param array<int,array{score:int,date:string}> $points Points (oldest first).
	 * @return string
	 */
	public static function trend_chart( array $points ): string {
		if ( count( $points ) < 2 ) {
			return '<p class="sp-empty">' . esc_html__( 'The trend appears after two completed scans.', 'sitepulse-health-monitor' ) . '</p>';
		}
		$w      = 560;
		$h      = 180;
		$pad    = 28;
		$count  = count( $points );
		$step   = ( $w - 2 * $pad ) / max( 1, $count - 1 );
		$coords = array();
		foreach ( array_values( $points ) as $i => $p ) {
			$coords[] = array( $pad + $i * $step, $h - $pad - ( $p['score'] / 100 ) * ( $h - 2 * $pad ) );
		}
		$line = implode( ' ', array_map( static fn( $c ) => sprintf( '%.1f,%.1f', $c[0], $c[1] ), $coords ) );
		$area = sprintf( '%.1f,%d ', $coords[0][0], $h - $pad ) . $line . sprintf( ' %.1f,%d', end( $coords )[0], $h - $pad );

		$svg  = '<svg class="sp-trend" viewBox="0 0 ' . $w . ' ' . $h . '" role="img" aria-labelledby="sp-trend-title"><title id="sp-trend-title">' . esc_html__( 'Health score trend', 'sitepulse-health-monitor' ) . '</title>';
		foreach ( array( 0, 50, 100 ) as $gridline ) {
			$y    = $h - $pad - ( $gridline / 100 ) * ( $h - 2 * $pad );
			$svg .= sprintf( '<line class="sp-gridline" x1="%d" x2="%d" y1="%.1f" y2="%.1f"/><text class="sp-axis" x="%d" y="%.1f">%d</text>', $pad, $w - $pad, $y, $y, 4, $y + 4, $gridline );
		}
		$svg .= '<polygon class="sp-trend-area" points="' . esc_attr( $area ) . '"/>';
		$svg .= '<polyline class="sp-trend-line" points="' . esc_attr( $line ) . '"/>';
		foreach ( $coords as $i => $c ) {
			$p    = array_values( $points )[ $i ];
			$svg .= sprintf( '<circle class="sp-trend-dot" cx="%.1f" cy="%.1f" r="3.5"><title>%s</title></circle>', $c[0], $c[1], esc_html( $p['date'] . ': ' . $p['score'] ) );
		}
		$first = array_values( $points )[0];
		$last  = end( $points );
		$svg  .= sprintf( '<text class="sp-axis" x="%d" y="%d">%s</text>', $pad, $h - 6, esc_html( $first['date'] ) );
		$svg  .= sprintf( '<text class="sp-axis" x="%d" y="%d" text-anchor="end">%s</text>', $w - $pad, $h - 6, esc_html( $last['date'] ) );
		$svg  .= '</svg>';

		$table = '<table class="screen-reader-text"><caption>' . esc_html__( 'Health score by scan', 'sitepulse-health-monitor' ) . '</caption><tr><th>' . esc_html__( 'Date', 'sitepulse-health-monitor' ) . '</th><th>' . esc_html__( 'Score', 'sitepulse-health-monitor' ) . '</th></tr>';
		foreach ( $points as $p ) {
			$table .= '<tr><td>' . esc_html( $p['date'] ) . '</td><td>' . esc_html( (string) $p['score'] ) . '</td></tr>';
		}
		return $svg . $table . '</table>';
	}

	/**
	 * Horizontal bar list (HTML/CSS, accessible).
	 *
	 * @param array<int,array{label:string,value:int,class?:string,url?:string}> $rows Rows.
	 * @return string
	 */
	public static function bars( array $rows ): string {
		$max = max( 1, max( array_map( static fn( $r ) => (int) $r['value'], $rows ?: array( array( 'value' => 0 ) ) ) ) );
		$out = '<ul class="sp-bars">';
		foreach ( $rows as $row ) {
			$pct   = round( (int) $row['value'] / $max * 100, 1 );
			$label = esc_html( $row['label'] );
			if ( ! empty( $row['url'] ) ) {
				$label = '<a href="' . esc_url( $row['url'] ) . '">' . $label . '</a>';
			}
			$out .= sprintf(
				'<li><span class="sp-bar-label">%s</span><span class="sp-bar-track" aria-hidden="true"><span class="sp-bar-fill %s" style="width:%s%%"></span></span><span class="sp-bar-value">%s</span></li>',
				$label,
				esc_attr( $row['class'] ?? '' ),
				esc_attr( (string) $pct ),
				esc_html( number_format_i18n( (int) $row['value'] ) )
			);
		}
		return $out . '</ul>';
	}
}
