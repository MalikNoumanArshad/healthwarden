<?php
/**
 * Theme monitoring.
 *
 * @package SitePulse
 */

namespace SitePulse\Scanners;

defined( 'ABSPATH' ) || exit;

/**
 * Reports broken themes, available updates, requirement warnings and unused themes.
 * It never switches, updates or deletes themes.
 */
class Theme_Scanner extends Check_Scanner {

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function get_id(): string {
		return 'themes';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function get_label(): string {
		return __( 'Themes', 'sitepulse-health-monitor' );
	}

	/**
	 * Run all theme checks.
	 *
	 * @return array{findings:array<int,array<string,mixed>>,passed:int,checked:int,cost:int}
	 */
	public function run_checks(): array {
		global $wp_version;
		$refreshed = ! function_exists( 'wp_update_themes' ) || $this->refresh_update_data( 'wp_update_themes' );
		$updates  = get_site_transient( 'update_themes' );
		$active   = wp_get_theme();
		$parent   = $active->parent() ? $active->get_template() : '';
		$findings = array();
		$problems = array();
		$themes   = wp_get_themes( array( 'errors' => null ) );

		// Keep the newest bundled default theme as a recommended fallback.
		// Default theme names do not sort chronologically, so use the newest "Requires at least" header.
		$fallback     = '';
		$fallback_req = '';
		foreach ( $themes as $slug => $theme ) {
			$requires = (string) $theme->get( 'RequiresWP' );
			if ( preg_match( '/^twenty/', (string) $slug ) && ( '' === $fallback || version_compare( $requires, $fallback_req, '>' ) ) ) {
				$fallback     = (string) $slug;
				$fallback_req = $requires;
			}
		}

		foreach ( $themes as $slug => $theme ) {
			$slug      = (string) $slug;
			$name      = (string) $theme->get( 'Name' );
			$is_active = $slug === $active->get_stylesheet();
			$is_parent = $slug === $parent;
			$extra     = array(
				'object_type' => 'theme',
				'object_ref'  => $slug,
				'details'     => array(
					'theme'   => $slug,
					'version' => (string) $theme->get( 'Version' ),
					'active'  => $is_active,
				),
			);

			$errors = $theme->errors();
			if ( is_wp_error( $errors ) ) {
				$findings[]        = $this->finding(
					'theme_broken',
					$is_active ? 'critical' : 'medium',
					/* translators: %s: theme name or folder */
					sprintf( __( 'Theme is broken: %s', 'sitepulse-health-monitor' ), '' !== $name ? $name : $slug ),
					wp_strip_all_tags( $errors->get_error_message() ),
					$is_active
						? __( 'Reinstall the theme (or its parent theme) from its original source. Until then the site may display incorrectly.', 'sitepulse-health-monitor' )
						: __( 'Reinstall or delete the broken theme from Appearance → Themes.', 'sitepulse-health-monitor' ),
					$extra
				);
				$problems[ $slug ] = true;
				continue;
			}

			$update = is_array( $updates->response ?? null ) && isset( $updates->response[ $slug ] ) ? (array) $updates->response[ $slug ] : null;
			if ( $update && ! empty( $update['new_version'] ) && version_compare( (string) $update['new_version'], (string) $theme->get( 'Version' ), '>' ) ) {
				$extra_u                           = $extra;
				$extra_u['details']['new_version'] = (string) $update['new_version'];
				$findings[]                        = $this->finding(
					'theme_update',
					$is_active || $is_parent ? 'medium' : 'low',
					/* translators: 1: theme name, 2: installed version, 3: new version */
					sprintf( __( 'Theme update available: %1$s (%2$s → %3$s)', 'sitepulse-health-monitor' ), $name, $theme->get( 'Version' ), $update['new_version'] ),
					__( 'Theme updates can include security fixes and compatibility improvements.', 'sitepulse-health-monitor' ),
					__( 'Take a backup, then update from Dashboard → Updates. If you edited the theme’s files directly, those edits will be lost; use a child theme for customisations.', 'sitepulse-health-monitor' ),
					$extra_u
				);
				$problems[ $slug ] = true;
			}

			if ( $is_active || $is_parent ) {
				$requires_php = (string) $theme->get( 'RequiresPHP' );
				$requires_wp  = (string) $theme->get( 'RequiresWP' );
				if ( '' !== $requires_php && version_compare( PHP_VERSION, $requires_php, '<' ) ) {
					$findings[]        = $this->finding(
						'theme_requires_php',
						'high',
						/* translators: 1: theme name, 2: PHP version */
						sprintf( __( '%1$s requires PHP %2$s', 'sitepulse-health-monitor' ), $name, $requires_php ),
						/* translators: %s: PHP version */
						sprintf( __( 'This server runs PHP %s, older than the theme’s declared minimum.', 'sitepulse-health-monitor' ), PHP_VERSION ),
						__( 'Ask your hosting provider to upgrade PHP.', 'sitepulse-health-monitor' ),
						$extra
					);
					$problems[ $slug ] = true;
				}
				if ( '' !== $requires_wp && version_compare( (string) $wp_version, $requires_wp, '<' ) ) {
					$findings[]        = $this->finding(
						'theme_requires_wp',
						'high',
						/* translators: 1: theme name, 2: WordPress version */
						sprintf( __( '%1$s requires WordPress %2$s', 'sitepulse-health-monitor' ), $name, $requires_wp ),
						__( 'The installed WordPress version is older than the theme’s declared minimum.', 'sitepulse-health-monitor' ),
						__( 'Update WordPress from Dashboard → Updates (after taking a backup).', 'sitepulse-health-monitor' ),
						$extra
					);
					$problems[ $slug ] = true;
				}
				continue;
			}

			if ( $slug !== $fallback ) {
				$findings[]        = $this->finding(
					'inactive_theme',
					'low',
					/* translators: %s: theme name */
					sprintf( __( 'Unused theme installed: %s', 'sitepulse-health-monitor' ), $name ),
					__( 'Unused themes still need updates and add attack surface. Keeping one default WordPress theme as a fallback is recommended; others can usually be removed.', 'sitepulse-health-monitor' ),
					__( 'If you do not plan to use it, delete it from Appearance → Themes. SitePulse never deletes themes for you.', 'sitepulse-health-monitor' ),
					$extra
				);
				$problems[ $slug ] = true;
			}
		}

		if ( '' === $fallback && ! str_starts_with( $active->get_stylesheet(), 'twenty' ) ) {
			$findings[] = $this->finding(
				'no_fallback_theme',
				'low',
				__( 'No default WordPress theme installed as a fallback', 'sitepulse-health-monitor' ),
				__( 'If the active theme breaks (for example after a failed update), WordPress falls back to a default theme. Without one, the front end can go blank.', 'sitepulse-health-monitor' ),
				__( 'Install a current default theme (such as the latest “Twenty” theme) from Appearance → Themes → Add New, but leave it inactive.', 'sitepulse-health-monitor' ),
				array( 'object_type' => 'theme' )
			);
		}

		if ( ! $refreshed ) {
			$findings[] = $this->update_check_failed_finding( 'themes' );
		}

		return array(
			'findings' => $findings,
			'passed'   => count( $themes ) - count( $problems ),
			'checked'  => count( $themes ),
			'cost'     => 0,
		);
	}
}
