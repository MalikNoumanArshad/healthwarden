<?php
/**
 * Lightweight front-end 404 logging.
 *
 * @package SitePulse
 */

namespace SitePulse;

defined( 'ABSPATH' ) || exit;

/**
 * Logs genuine front-end 404 responses. No IP addresses or user agents are stored.
 */
final class Not_Found_Monitor {

	/**
	 * Register hooks.
	 */
	public static function register(): void {
		if ( Settings::get( 'monitor_404' ) ) {
			// Late priority: other plugins (redirect managers) get the chance to handle the request first.
			add_action( 'template_redirect', array( __CLASS__, 'maybe_log' ), PHP_INT_MAX );
		}
	}

	/**
	 * Whether the current request should be logged.
	 *
	 * @return bool
	 */
	public static function should_log(): bool {
		if ( ! is_404() || is_admin() || wp_doing_ajax() || wp_doing_cron() ) {
			return false;
		}
		if ( ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'WP_CLI' ) && WP_CLI ) || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) ) {
			return false;
		}
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		if ( 'GET' !== $method ) {
			return false;
		}
		/**
		 * Filters whether the current 404 is logged.
		 *
		 * @param bool $log Whether to log.
		 */
		return (bool) apply_filters( 'sitepulse_log_404', true );
	}

	/**
	 * Log the current 404.
	 */
	public static function maybe_log(): void {
		if ( ! self::should_log() ) {
			return;
		}
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitised by clean_request_path().
		$ref = isset( $_SERVER['HTTP_REFERER'] ) ? wp_unslash( $_SERVER['HTTP_REFERER'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitised by clean_referrer().
		self::record( (string) $uri, (string) $ref );
	}

	/**
	 * Store a 404 hit.
	 *
	 * @param string $request_uri Raw request URI.
	 * @param string $referrer    Raw referrer.
	 * @return bool Whether it was stored.
	 */
	public static function record( string $request_uri, string $referrer ): bool {
		$path = self::clean_request_path( $request_uri );
		if ( '' === $path ) {
			return false;
		}
		$clean_ref = self::clean_referrer( $referrer );
		// The Referer header is visitor-controlled: it is stored as a hint only. Scans verify that
		// the referring page really links here before treating it as a broken internal link.
		$context = '' !== $clean_ref && Security::is_internal_url( $clean_ref ) ? array( 'internal_referrer' => true ) : null;

		// Protect the table from floods: once the cap is reached, only existing entries are counted.
		$has_room = Logger::has_room( Logger::TYPE_404, (int) Settings::get( 'max_404_rows' ) );
		$result   = Logger::hit(
			Logger::TYPE_404,
			$path,
			array(
				'url'      => $path,
				'referrer' => '' !== $clean_ref ? $clean_ref : null,
				'context'  => $context,
			),
			1,
			$has_room
		);
		if ( Logger::INSERTED === $result ) {
			Logger::count_inserted( Logger::TYPE_404 );
		}
		return Logger::NOT_STORED !== $result;
	}

	/**
	 * Whether a published page on this site really links to a path (verifies a visitor-supplied Referer).
	 *
	 * Links in menus, widgets or theme templates cannot be verified this way; such 404s are
	 * still reported once they reach the configured hit threshold.
	 *
	 * @param string $referrer Referrer URL (already cleaned).
	 * @param string $path     Requested path.
	 * @return bool
	 */
	public static function referrer_links_to( string $referrer, string $path ): bool {
		if ( '' === $referrer || ! Security::is_internal_url( $referrer ) ) {
			return false;
		}
		$post_id = url_to_postid( $referrer );
		$post    = $post_id ? get_post( $post_id ) : null;
		if ( ! $post || 'publish' !== $post->post_status ) {
			return false;
		}
		$target = (string) wp_parse_url( $path, PHP_URL_PATH );
		if ( '' === $target || '/' === $target ) {
			return false;
		}
		$content = (string) $post->post_content;
		return false !== strpos( $content, $target ) || false !== strpos( $content, esc_attr( $target ) );
	}

	/**
	 * Normalise a request URI to a path (plus non-sensitive query args only if enabled).
	 *
	 * @param string $uri Raw request URI.
	 * @return string
	 */
	public static function clean_request_path( string $uri ): string {
		$uri = trim( $uri );
		if ( '' === $uri ) {
			return '';
		}
		$uri = Security::clean_url( $uri, (bool) Settings::get( 'store_query_strings' ) );
		// Only keep printable characters; cap the length.
		$uri = (string) preg_replace( '/[^\x21-\x7E]/', '', $uri );
		$uri = '/' . ltrim( $uri, '/' );
		// Paths can carry personal data or secrets (e.g. /unsubscribe/<token>, /user/<email>).
		$uri = Security::redact_identifiers( $uri );
		return mb_substr( esc_url_raw( $uri ) ? $uri : '', 0, 1000 );
	}

	/**
	 * Keep only scheme, host and path of the referrer (no query string, no fragment).
	 *
	 * @param string $referrer Raw referrer.
	 * @return string
	 */
	public static function clean_referrer( string $referrer ): string {
		$parts = wp_parse_url( trim( $referrer ) );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || ! in_array( strtolower( $parts['scheme'] ?? '' ), array( 'http', 'https' ), true ) ) {
			return '';
		}
		$url = strtolower( $parts['scheme'] ) . '://' . strtolower( $parts['host'] ) . ( isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '' ) . ( $parts['path'] ?? '/' );
		// Pages of this site keep non-sensitive query arguments (plain permalinks such as /?p=123
		// are needed to verify the link); other sites' referrers never keep their query string.
		if ( ! empty( $parts['query'] ) && Security::is_internal_url( $url ) ) {
			$url = Security::clean_url( $url . '?' . $parts['query'], true );
		}
		return mb_substr( esc_url_raw( $url ), 0, 500 );
	}

	/**
	 * Absolute URL for a logged request path (the path already includes any sub-directory).
	 *
	 * @param string $path Request path.
	 * @return string
	 */
	public static function absolute_url( string $path ): string {
		$home = wp_parse_url( home_url() );
		$port = isset( $home['port'] ) ? ':' . (int) $home['port'] : '';
		return ( $home['scheme'] ?? 'https' ) . '://' . ( $home['host'] ?? '' ) . $port . $path;
	}

	/**
	 * Suggest an existing page for a missing URL (for manual redirect recommendations).
	 *
	 * @param string $path Missing path.
	 * @return array{id:int,url:string,title:string}|null
	 */
	public static function suggest_target( string $path ): ?array {
		$path = (string) wp_parse_url( $path, PHP_URL_PATH );
		// Strip legacy file extensions before sanitize_title() turns the dot into a dash.
		$base = (string) preg_replace( '/\.(html?|php|aspx?)$/i', '', wp_basename( untrailingslashit( $path ) ) );
		$slug = sanitize_title( $base );
		if ( strlen( $slug ) < 3 ) {
			return null;
		}
		$public = array_values( array_diff( get_post_types( array( 'public' => true ) ), array( 'attachment' ) ) );
		$posts  = get_posts(
			array(
				'name'                   => $slug,
				'post_type'              => $public,
				'post_status'            => 'publish',
				'posts_per_page'         => 1,
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
			)
		);
		if ( empty( $posts ) ) {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM %i WHERE post_status = 'publish' AND post_type IN (" . implode( ',', array_fill( 0, count( $public ), '%s' ) ) . ') AND post_name LIKE %s ORDER BY post_date DESC LIMIT 1', array_merge( array( $wpdb->posts ), $public, array( $wpdb->esc_like( $slug ) . '%' ) ) ) );
			$posts = $id ? array( get_post( $id ) ) : array();
		}
		if ( empty( $posts ) || ! $posts[0] ) {
			return null;
		}
		$url = (string) get_permalink( $posts[0] );
		if ( (string) wp_parse_url( $url, PHP_URL_PATH ) === $path ) {
			return null;
		}
		return array(
			'id'    => (int) $posts[0]->ID,
			'url'   => $url,
			'title' => get_the_title( $posts[0] ),
		);
	}
}
