<?php
/**
 * Security helpers: capability, SSRF protection and data redaction.
 *
 * @package HealthWarden
 */

namespace HealthWarden;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Security utilities used across the plugin.
 */
final class Security {

	/**
	 * Ports allowed for external URLs.
	 */
	public const ALLOWED_PORTS = array( 80, 443, 8080, 8443 );

	/**
	 * Capability required to use HealthWarden.
	 *
	 * @return string
	 */
	public static function capability(): string {
		/**
		 * Filters the capability required to access HealthWarden.
		 *
		 * @param string $capability Default 'manage_options'.
		 */
		return (string) apply_filters( 'healthwarden_capability', 'manage_options' );
	}

	/**
	 * Whether the current user may use HealthWarden.
	 *
	 * @return bool
	 */
	public static function current_user_can(): bool {
		return current_user_can( self::capability() );
	}

	/**
	 * Host of the site front end, lower-case.
	 *
	 * @return string
	 */
	public static function site_host(): string {
		return strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
	}

	/**
	 * Whether a URL points to this site.
	 *
	 * @param string $url Absolute URL.
	 * @return bool
	 */
	public static function is_internal_url( string $url ): bool {
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		if ( '' === $host ) {
			return false;
		}
		$site_hosts = array_unique(
			array(
				self::site_host(),
				strtolower( (string) wp_parse_url( site_url(), PHP_URL_HOST ) ),
			)
		);
		return in_array( $host, $site_hosts, true );
	}

	/**
	 * Validate that a URL is safe to request (SSRF protection).
	 *
	 * Internal URLs (this site's host) are allowed even on private networks,
	 * because that is where the site itself lives. Every other host must
	 * resolve exclusively to public IP addresses.
	 *
	 * @param string $url URL to validate.
	 * @return array{host:string,port:int,ip:string}|WP_Error Resolved target or error.
	 */
	public static function validate_request_url( string $url ) {
		if ( strlen( $url ) > 2048 ) {
			return new WP_Error( 'healthwarden_malformed', __( 'The URL is too long.', 'healthwarden' ) );
		}
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return new WP_Error( 'healthwarden_malformed', __( 'The URL is not valid.', 'healthwarden' ) );
		}
		$scheme = strtolower( $parts['scheme'] );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
			return new WP_Error( 'healthwarden_malformed', __( 'Only http and https URLs can be checked.', 'healthwarden' ) );
		}
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return new WP_Error( 'healthwarden_unsafe', __( 'URLs containing credentials are not requested.', 'healthwarden' ) );
		}
		$host = strtolower( rtrim( $parts['host'], '.' ) );
		if ( ! preg_match( '/^(\[[0-9a-f:.]+\]|[a-z0-9._-]+)$/i', $host ) ) {
			return new WP_Error( 'healthwarden_malformed', __( 'The URL host name contains invalid characters.', 'healthwarden' ) );
		}
		$port = isset( $parts['port'] ) ? (int) $parts['port'] : ( 'https' === $scheme ? 443 : 80 );

		// The site's own address may live on a private network, so it skips the IP checks, but only
		// on the exact scheme and port the site itself uses. Any other port on the site's host
		// (6379, 9200, …) is treated like an external URL and therefore refused.
		if ( self::is_internal_url( $url ) && in_array( $scheme . ':' . $port, self::site_origins(), true ) ) {
			return array(
				'host' => $host,
				'port' => $port,
				'ip'   => '',
			);
		}

		if ( ! in_array( $port, self::ALLOWED_PORTS, true ) ) {
			return new WP_Error( 'healthwarden_unsafe', __( 'Requests to non-standard ports are not allowed.', 'healthwarden' ) );
		}

		$bare_host = trim( $host, '[]' );
		if ( filter_var( $bare_host, FILTER_VALIDATE_IP ) ) {
			if ( ! self::is_public_ip( $bare_host ) ) {
				return new WP_Error( 'healthwarden_unsafe', __( 'The URL points to a private or reserved network address.', 'healthwarden' ) );
			}
			return array(
				'host' => $host,
				'port' => $port,
				'ip'   => $bare_host,
			);
		}

		if ( 'localhost' === $host || false === strpos( $host, '.' ) || preg_match( '/\.(localhost|local|internal|localdomain|home\.arpa|lan|intranet|corp)$/', $host ) ) {
			return new WP_Error( 'healthwarden_unsafe', __( 'The URL points to a local or internal host name.', 'healthwarden' ) );
		}

		$ips = self::resolve( $host );
		if ( empty( $ips ) ) {
			return new WP_Error( 'healthwarden_dns', __( 'The host name could not be resolved (DNS lookup failed).', 'healthwarden' ) );
		}
		foreach ( $ips as $ip ) {
			if ( ! self::is_public_ip( $ip ) ) {
				return new WP_Error( 'healthwarden_unsafe', __( 'The host name resolves to a private or reserved network address.', 'healthwarden' ) );
			}
		}

		return array(
			'host' => $host,
			'port' => $port,
			'ip'   => $ips[0],
		);
	}

	/**
	 * Scheme:port pairs the site itself is served on (home and site URL).
	 *
	 * @return string[] e.g. array( 'https:443' ).
	 */
	public static function site_origins(): array {
		$origins = array();
		foreach ( array( home_url(), site_url() ) as $site_url ) {
			$parts = wp_parse_url( $site_url );
			if ( ! is_array( $parts ) || empty( $parts['scheme'] ) ) {
				continue;
			}
			$scheme = strtolower( $parts['scheme'] );
			$port   = isset( $parts['port'] ) ? (int) $parts['port'] : ( 'https' === $scheme ? 443 : 80 );
			// The same host over the other default scheme (http ↔ https redirects) is also the site itself.
			$origins[] = $scheme . ':' . $port;
			if ( ! isset( $parts['port'] ) ) {
				$origins[] = 'https' === $scheme ? 'http:80' : 'https:443';
			}
		}
		return array_values( array_unique( $origins ) );
	}

	/**
	 * Resolve a host name to IPv4 (and IPv6 where available) addresses.
	 *
	 * @param string $host Host name.
	 * @return string[]
	 */
	public static function resolve( string $host ): array {
		/**
		 * Short-circuit DNS resolution (used by tests and special environments).
		 *
		 * @param string[]|null $ips  Resolved addresses or null to resolve normally.
		 * @param string        $host Host name.
		 */
		$pre = apply_filters( 'healthwarden_pre_resolve_host', null, $host );
		if ( is_array( $pre ) ) {
			return array_values( array_filter( $pre, static fn( $ip ) => (bool) filter_var( $ip, FILTER_VALIDATE_IP ) ) );
		}
		$ips = gethostbynamel( $host );
		$ips = is_array( $ips ) ? $ips : array();
		if ( function_exists( 'dns_get_record' ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- dns_get_record warns on lookup failure.
			$records = @dns_get_record( $host, DNS_AAAA );
			if ( is_array( $records ) ) {
				foreach ( $records as $record ) {
					if ( ! empty( $record['ipv6'] ) ) {
						$ips[] = $record['ipv6'];
					}
				}
			}
		}
		return array_values( array_unique( $ips ) );
	}

	/**
	 * Whether an IP address is publicly routable.
	 *
	 * @param string $ip IPv4 or IPv6 address.
	 * @return bool
	 */
	public static function is_public_ip( string $ip ): bool {
		if ( ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
			return false;
		}
		// PHP 8.2+ knows the full IANA special-purpose registry.
		if ( defined( 'FILTER_FLAG_GLOBAL_RANGE' ) && ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE ) ) {
			return false;
		}
		if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			$embedded = self::embedded_ipv4( $ip );
			if ( null !== $embedded ) {
				// IPv4 hidden inside IPv6 (mapped, compatible, NAT64, 6to4) must itself be public.
				return self::is_public_ip( $embedded );
			}
		}
		if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			$long = ip2long( $ip );
			// Ranges not covered by PHP's filters on every version.
			$blocked = array(
				array( '100.64.0.0', 10 ), // Carrier-grade NAT.
				array( '192.0.0.0', 24 ),  // IETF protocol assignments.
				array( '198.18.0.0', 15 ), // Benchmarking.
				array( '0.0.0.0', 8 ),
				array( '127.0.0.0', 8 ),
				array( '169.254.0.0', 16 ),
				array( '224.0.0.0', 4 ),   // Multicast.
				array( '240.0.0.0', 4 ),   // Reserved and broadcast.
			);
			foreach ( $blocked as list( $net, $bits ) ) {
				$mask = -1 << ( 32 - $bits );
				if ( ( $long & $mask ) === ( ip2long( $net ) & $mask ) ) {
					return false;
				}
			}
			return true;
		}
		$lower = strtolower( $ip );
		// Unique local (fc00::/7), link local (fe80::/10), multicast (ff00::/8), loopback, unspecified.
		if ( '::1' === $lower || '::' === $lower || preg_match( '/^(f[cd]|fe[89ab]|ff)/', $lower ) ) {
			return false;
		}
		return true;
	}

	/**
	 * IPv4 address embedded in an IPv6 address, in any common encoding.
	 *
	 * Covers ::ffff:0:0/96 (mapped), ::/96 (compatible), 64:ff9b::/96 (NAT64) and 2002::/16 (6to4),
	 * regardless of whether the address is written in dotted or hexadecimal form.
	 *
	 * @param string $ip IPv6 address.
	 * @return string|null Dotted IPv4 address or null.
	 */
	public static function embedded_ipv4( string $ip ): ?string {
		$packed = inet_pton( $ip );
		if ( false === $packed || 16 !== strlen( $packed ) ) {
			return null;
		}
		$zero10 = str_repeat( "\0", 10 );
		$tail   = substr( $packed, 12, 4 );
		if ( 0 === strncmp( $packed, $zero10 . "\xff\xff", 12 ) ) {
			return inet_ntop( $tail ); // ::ffff:a.b.c.d.
		}
		if ( 0 === strncmp( $packed, $zero10 . "\0\0", 12 ) && "\0\0\0\0" !== $tail && "\0\0\0\1" !== $tail ) {
			return inet_ntop( $tail ); // ::a.b.c.d (excluding :: and ::1, handled elsewhere).
		}
		if ( 0 === strncmp( $packed, "\x00\x64\xff\x9b" . str_repeat( "\0", 8 ), 12 ) ) {
			return inet_ntop( $tail ); // 64:ff9b::a.b.c.d.
		}
		if ( 0 === strncmp( $packed, "\x20\x02", 2 ) ) {
			return inet_ntop( substr( $packed, 2, 4 ) ); // 2002:aabb:ccdd::/48.
		}
		return null;
	}

	/**
	 * Remove sensitive values from a free-form string (error messages, URLs).
	 *
	 * @param string $text Text to clean.
	 * @param int    $max  Maximum length.
	 * @return string
	 */
	public static function redact( string $text, int $max = 1000 ): string {
		$text = self::strip_paths( $text );
		// Bearer tokens and JWTs first, so the key/value rule below cannot consume only the "Bearer" scheme.
		$text = (string) preg_replace( '/\bBearer\s+[A-Za-z0-9\-._~+\/]+=*/i', 'Bearer [redacted]', $text );
		$text = (string) preg_replace( '/\beyJ[A-Za-z0-9_\-]+\.[A-Za-z0-9_\-]+\.[A-Za-z0-9_\-]*/', '[redacted]', $text );
		// key=value / key: value pairs with sensitive names.
		$text = (string) preg_replace( '/\b(pass(word|wd)?|pwd|token|secret|api[_-]?key|auth[a-z_]*|cookie|session[a-z_]*|nonce|signature|sig|key)(["\']?\s*[=:]\s*)("[^"]*"|\'[^\']*\'|[^\s&,;]+)/i', '$1$3[redacted]', $text );
		// Password hashes (phpass, bcrypt, argon2) contain "$", "." and "/" and are not caught below.
		$text = (string) preg_replace( '/\$(P|H|2[abxy]?|argon2i?d?)\$[^\s\'"]{8,}/', '[redacted]', $text );
		$text = self::redact_identifiers( $text );
		$text = self::shorten_paths( $text );
		if ( strlen( $text ) > $max ) {
			$text = substr( $text, 0, $max ) . '…';
		}
		return $text;
	}

	/**
	 * Replace email addresses and long opaque tokens (hashes, keys, JWT parts).
	 * Safe for URL paths: ordinary slugs are left intact.
	 *
	 * @param string $text     Text.
	 * @param bool   $url_safe Use markers that survive URL sanitization (for stored URL paths).
	 * @return string
	 */
	public static function redact_identifiers( string $text, bool $url_safe = false ): string {
		$email_marker = $url_safe ? 'redacted-email' : '[email]';
		$token_marker = $url_safe ? 'redacted-token' : '[redacted]';
		// Plain and URL-encoded (%40) email addresses.
		$text = (string) preg_replace( '/[A-Z0-9._%+-]+(?:@|%40)[A-Z0-9.-]+\.[A-Z]{2,}/i', $email_marker, $text );
		// Long opaque tokens: hex hashes, or base64-like strings mixing upper case, lower case and digits.
		// Lower-case hyphenated slugs ("how-to-fix-broken-links-in-wordpress-2024") are left alone.
		return (string) preg_replace_callback(
			'/(?<![A-Za-z0-9_\-])[A-Za-z0-9_\-]{32,}(?![A-Za-z0-9_\-])/',
			static function ( array $m ) use ( $token_marker ): string {
				$token = $m[0];
				$hex   = (bool) preg_match( '/^[A-Fa-f0-9]+$/', $token );
				$mixed = preg_match( '/[A-Z]/', $token ) && preg_match( '/[a-z]/', $token ) && preg_match( '/\d/', $token );
				return $hex || $mixed ? $token_marker : $token;
			},
			$text
		);
	}

	/**
	 * Shorten absolute file system paths outside WordPress (home directories, temp and
	 * session paths) to their last two segments, after strip_paths() handled WordPress paths.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function shorten_paths( string $text ): string {
		$segment = '[^\s\/\\\\:\'"<>|()]+';
		$pattern = '#(?<![\w.:/\\\\])(?:[A-Za-z]:)?[\/\\\\](?:' . $segment . '[\/\\\\]){2,}(' . $segment . '[\/\\\\]' . $segment . ')#';
		return (string) preg_replace( $pattern, '…/$1', $text );
	}

	/**
	 * Replace absolute server paths with short, non-revealing labels.
	 *
	 * @param string $text Text possibly containing paths.
	 * @return string
	 */
	public static function strip_paths( string $text ): string {
		$replacements = array();
		$candidates   = array(
			WP_CONTENT_DIR => 'wp-content',
			ABSPATH        => '',
		);
		foreach ( $candidates as $path => $label ) {
			$normal                  = rtrim( wp_normalize_path( (string) $path ), '/' );
			$replacements[ $normal ] = $label;
			$windows                 = str_replace( '/', '\\', $normal );
			$replacements[ $windows ] = $label;
		}
		foreach ( $replacements as $path => $label ) {
			if ( '' === $path ) {
				continue;
			}
			$text = str_ireplace( array( $path . '/', $path . '\\' ), '' === $label ? '' : $label . '/', $text );
			$text = str_ireplace( $path, '' === $label ? '.' : $label, $text );
		}
		return $text;
	}

	/**
	 * Remove sensitive query parameters from a URL or path.
	 *
	 * @param string $url        URL or path with optional query string.
	 * @param bool   $keep_query Keep non-sensitive parameters (otherwise drop the query entirely).
	 * @return string
	 */
	public static function clean_url( string $url, bool $keep_query = false ): string {
		$url = (string) strtok( $url, '#' );
		$pos = strpos( $url, '?' );
		if ( false === $pos ) {
			return $url;
		}
		$base = substr( $url, 0, $pos );
		if ( ! $keep_query ) {
			return $base;
		}
		parse_str( substr( $url, $pos + 1 ), $params );
		$sensitive = '/(pass|pwd|token|secret|key|auth|session|sid|nonce|code|sig|email|mail|user|login|hash|otp|card|phone)/i';
		$kept      = array();
		foreach ( $params as $name => $value ) {
			if ( preg_match( $sensitive, (string) $name ) || ! is_scalar( $value ) ) {
				continue;
			}
			$kept[ $name ] = substr( (string) $value, 0, 100 );
		}
		return empty( $kept ) ? $base : $base . '?' . http_build_query( $kept );
	}
}
