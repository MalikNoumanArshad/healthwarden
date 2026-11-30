<?php
/**
 * Safe URL checking and result classification.
 *
 * @package SitePulse
 */

namespace SitePulse;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Checks a URL with HEAD (falling back to GET), following redirects manually
 * so every hop is re-validated against the SSRF policy.
 */
final class Http_Checker {

	public const OK        = 'ok';
	public const REDIRECT  = 'redirect';
	public const BROKEN    = 'broken';
	public const TEMPORARY = 'temporary';
	public const BLOCKED   = 'blocked';
	public const MALFORMED = 'malformed';
	public const UNSAFE    = 'unsafe';

	/**
	 * Maximum redirects followed.
	 */
	private const MAX_REDIRECTS = 5;

	/**
	 * Request timeout in seconds.
	 *
	 * @var int
	 */
	private int $timeout;

	/**
	 * Constructor.
	 *
	 * @param int|null $timeout Timeout (defaults to the setting).
	 */
	public function __construct( ?int $timeout = null ) {
		$this->timeout = $timeout ?? (int) Settings::get( 'request_timeout' );
	}

	/**
	 * Check a URL.
	 *
	 * @param string $url Absolute URL.
	 * @return array{state:string,http_code:int|null,final_url:string|null,error_code:string|null,error_message:string|null,response_ms:int,redirects:array<int,array{url:string,code:int}>,requests:int}
	 */
	public function check( string $url ): array {
		$result = array(
			'state'         => self::OK,
			'http_code'     => null,
			'final_url'     => null,
			'error_code'    => null,
			'error_message' => null,
			'response_ms'   => 0,
			'redirects'     => array(),
			'requests'      => 0,
			'content_type'  => null,
		);

		$current  = $url;
		$start    = microtime( true );
		$deadline = $start + self::total_budget( $this->timeout );

		for ( $hop = 0; $hop <= self::MAX_REDIRECTS; $hop++ ) {
			$target = Security::validate_request_url( $current );
			if ( is_wp_error( $target ) ) {
				return $this->finish( $result, $this->state_for_validation_error( $target, $hop > 0 ), null, $target, $start );
			}
			if ( '' !== $target['ip'] && ! self::can_pin_dns() ) {
				// Without cURL the connection cannot be pinned to the validated address (DNS rebinding).
				return $this->finish( $result, self::BLOCKED, null, new WP_Error( 'sitepulse_no_curl', __( 'External links are only checked when the PHP cURL extension is available, so connections can be pinned to a verified public address.', 'sitepulse-health-monitor' ) ), $start );
			}
			// Request exactly the normalised host that was validated and pinned (e.g. without a trailing dot).
			$current = self::with_host( $current, $target['host'] );

			if ( microtime( true ) >= $deadline ) {
				return $this->finish( $result, self::TEMPORARY, null, new WP_Error( 'sitepulse_deadline', __( 'The check took too long (slow server or long redirect chain).', 'sitepulse-health-monitor' ) ), $start );
			}
			$response = $this->request( $current, 'HEAD', $target, $deadline );
			++$result['requests'];
			$code = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );

			// Many servers mishandle HEAD: confirm anything that is not a clear success/redirect with GET.
			$head_ok = $code >= 200 && $code < 400;
			if ( ! $head_ok && ! ( is_wp_error( $response ) && $this->is_dns_error( $response ) ) ) {
				$response = $this->request( $current, 'GET', $target, $deadline );
				++$result['requests'];
				$code = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
			}

			if ( is_wp_error( $response ) ) {
				return $this->finish( $result, $this->state_for_transport_error( $response ), null, $response, $start );
			}

			if ( $code >= 300 && $code < 400 ) {
				$location = wp_remote_retrieve_header( $response, 'location' );
				$location = is_array( $location ) ? (string) end( $location ) : (string) $location;
				if ( '' === $location ) {
					return $this->finish( $result, self::BLOCKED, $code, new WP_Error( 'sitepulse_redirect_no_location', __( 'The server sent a redirect without a destination.', 'sitepulse-health-monitor' ) ), $start );
				}
				$next                  = \WP_Http::make_absolute_url( $location, $current );
				$result['redirects'][] = array(
					'url'  => $next,
					'code' => $code,
				);
				$current               = $next;
				continue;
			}

			$result['final_url']    = $hop > 0 ? $current : null;
			$type                   = wp_remote_retrieve_header( $response, 'content-type' );
			$result['content_type'] = '' !== $type ? mb_substr( strtolower( is_array( $type ) ? (string) end( $type ) : (string) $type ), 0, 100 ) : null;
			return $this->finish( $result, $this->state_for_code( $code, $hop > 0 ), $code, null, $start );
		}

		return $this->finish( $result, self::BROKEN, null, new WP_Error( 'sitepulse_too_many_redirects', __( 'The URL redirects too many times (possible redirect loop).', 'sitepulse-health-monitor' ) ), $start );
	}

	/**
	 * Perform a single request without following redirects.
	 *
	 * @param string                                 $url    URL.
	 * @param string                                 $method HEAD|GET.
	 * @param array{host:string,port:int,ip:string} $target Validated target.
	 * @return array<string,mixed>|WP_Error
	 */
	private function request( string $url, string $method, array $target, float $deadline ) {
		$args = array(
			'method'              => $method,
			'timeout'             => max( 1, min( $this->timeout, (int) ceil( $deadline - microtime( true ) ) ) ),
			'redirection'         => 0,
			'reject_unsafe_urls'  => '' !== $target['ip'],
			'user-agent'          => self::user_agent(),
			'headers'             => array( 'Accept' => 'text/html,application/xhtml+xml,image/*,*/*;q=0.8' ),
			'limit_response_size' => 32768,
			'sslverify'           => true,
		);

		// Pin the connection to the IP address we validated, closing the DNS-rebinding gap.
		$pin = null;
		if ( '' !== $target['ip'] ) {
			$ip_literal = false !== strpos( $target['ip'], ':' ) ? '[' . $target['ip'] . ']' : $target['ip'];
			$host       = trim( $target['host'], '[]' );
			$port       = $target['port'];
			$pin        = static function ( $handle ) use ( $host, $port, $ip_literal ) {
				if ( defined( 'CURLOPT_RESOLVE' ) ) {
					curl_setopt( $handle, CURLOPT_RESOLVE, array( $host . ':' . $port . ':' . $ip_literal ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- Only way to pin DNS for WP_Http's cURL transport.
				}
			};
			add_action( 'http_api_curl', $pin );
		}

		// WordPress's own safe-URL check only allows ports 80, 443 and 8080; SitePulse has
		// already validated the target, so also allow its own allowlist (8443) for this request.
		$ports = static fn( $allowed ) => array_values( array_unique( array_merge( (array) $allowed, Security::ALLOWED_PORTS ) ) );
		add_filter( 'http_allowed_safe_ports', $ports );

		$response = wp_remote_request( $url, $args );

		remove_filter( 'http_allowed_safe_ports', $ports );
		if ( $pin ) {
			remove_action( 'http_api_curl', $pin );
		}
		return $response;
	}

	/**
	 * Maximum total time for one URL check, across all redirects and retries.
	 * Batches, locks and queue leases are sized from this value.
	 *
	 * @param int $timeout Per-request timeout.
	 * @return int Seconds.
	 */
	public static function total_budget( int $timeout ): int {
		return max( 10, 2 * $timeout );
	}

	/**
	 * Whether WordPress will use cURL, which is required to pin connections to the validated IP.
	 *
	 * @return bool
	 */
	public static function can_pin_dns(): bool {
		/**
		 * Filters whether outbound connections can be pinned to the validated IP address.
		 *
		 * @param bool $can_pin Default: whether cURL with CURLOPT_RESOLVE is available.
		 */
		return (bool) apply_filters( 'sitepulse_can_pin_dns', function_exists( 'curl_init' ) && defined( 'CURLOPT_RESOLVE' ) );
	}

	/**
	 * Replace the host of a URL.
	 *
	 * @param string $url  URL.
	 * @param string $host New host.
	 * @return string
	 */
	private static function with_host( string $url, string $host ): string {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || $parts['host'] === $host ) {
			return $url;
		}
		return (string) preg_replace( '#^([a-z][a-z0-9+.\-]*://)' . preg_quote( $parts['host'], '#' ) . '#i', '${1}' . $host, $url, 1 );
	}

	/**
	 * User agent sent with checks.
	 *
	 * @return string
	 */
	public static function user_agent(): string {
		/**
		 * Filters the user agent used for link checks.
		 *
		 * @param string $user_agent User agent.
		 */
		return (string) apply_filters( 'sitepulse_http_user_agent', 'Mozilla/5.0 (compatible; SitePulse/' . SITEPULSE_VERSION . '; WordPress link checker; +' . home_url( '/' ) . ')' );
	}

	/**
	 * Classify an HTTP status code.
	 *
	 * @param int  $code       Final HTTP status.
	 * @param bool $redirected Whether redirects were followed.
	 * @return string
	 */
	public function state_for_code( int $code, bool $redirected ): string {
		if ( $code >= 200 && $code < 300 ) {
			return $redirected ? self::REDIRECT : self::OK;
		}
		if ( in_array( $code, array( 404, 410 ), true ) ) {
			return self::BROKEN;
		}
		if ( in_array( $code, array( 401, 403, 407, 429, 999 ), true ) ) {
			return self::BLOCKED;
		}
		if ( in_array( $code, array( 408, 425 ), true ) || $code >= 500 ) {
			return self::TEMPORARY;
		}
		// Other 4xx codes (400, 405, 406, 451, …) are inconclusive for a link checker.
		return self::BLOCKED;
	}

	/**
	 * Map a validation error to a state.
	 *
	 * @param WP_Error $error      Error.
	 * @param bool     $after_hop  Whether this happened on a redirect target.
	 * @return string
	 */
	private function state_for_validation_error( WP_Error $error, bool $after_hop ): string {
		switch ( $error->get_error_code() ) {
			case 'sitepulse_dns':
				return self::BROKEN;
			case 'sitepulse_unsafe':
				// A public page redirecting into a private network: report as inconclusive, never request it.
				return $after_hop ? self::BLOCKED : self::UNSAFE;
			default:
				return $after_hop ? self::BROKEN : self::MALFORMED;
		}
	}

	/**
	 * Whether a transport error is a DNS failure.
	 *
	 * @param WP_Error $error Error.
	 * @return bool
	 */
	private function is_dns_error( WP_Error $error ): bool {
		return (bool) preg_match( '/cURL error 6:|Could not resolve host|getaddrinfo|Name or service not known|No such host/i', $error->get_error_message() );
	}

	/**
	 * Map a transport error to a state.
	 *
	 * @param WP_Error $error Error.
	 * @return string
	 */
	private function state_for_transport_error( WP_Error $error ): string {
		$message = $error->get_error_message();
		if ( $this->is_dns_error( $error ) ) {
			return self::BROKEN;
		}
		if ( preg_match( '/cURL error (35|51|58|60|77):|SSL|certificate/i', $message ) ) {
			return self::BLOCKED;
		}
		if ( preg_match( '/A valid URL was not provided/i', $message ) ) {
			return self::UNSAFE;
		}
		// Timeouts, refused connections, resets: may be temporary.
		return self::TEMPORARY;
	}

	/**
	 * Fill in the final result.
	 *
	 * @param array<string,mixed> $result Partial result.
	 * @param string              $state  State.
	 * @param int|null            $code   HTTP status.
	 * @param WP_Error|null       $error  Error.
	 * @param float               $start  Start time.
	 * @return array<string,mixed>
	 */
	private function finish( array $result, string $state, ?int $code, ?WP_Error $error, float $start ): array {
		$result['state']       = $state;
		$result['http_code']   = $code;
		$result['response_ms'] = (int) round( ( microtime( true ) - $start ) * 1000 );
		if ( $error ) {
			$result['error_code']    = (string) $error->get_error_code();
			$result['error_message'] = mb_substr( Security::redact( $error->get_error_message(), 250 ), 0, 255 );
		}
		if ( ! empty( $result['redirects'] ) && null === $result['final_url'] ) {
			$last                = end( $result['redirects'] );
			$result['final_url'] = $last['url'];
		}
		return $result;
	}

	/**
	 * Short human explanation for a state.
	 *
	 * @param string $state State.
	 * @return string
	 */
	public static function state_label( string $state ): string {
		$labels = array(
			self::OK        => __( 'OK', 'sitepulse-health-monitor' ),
			self::REDIRECT  => __( 'Redirected', 'sitepulse-health-monitor' ),
			self::BROKEN    => __( 'Confirmed broken', 'sitepulse-health-monitor' ),
			self::TEMPORARY => __( 'Temporarily unavailable', 'sitepulse-health-monitor' ),
			self::BLOCKED   => __( 'Blocked or inconclusive', 'sitepulse-health-monitor' ),
			self::MALFORMED => __( 'Malformed URL', 'sitepulse-health-monitor' ),
			self::UNSAFE    => __( 'Not checked (private or unsafe address)', 'sitepulse-health-monitor' ),
			'unchecked'     => __( 'Not checked yet', 'sitepulse-health-monitor' ),
		);
		return $labels[ $state ] ?? $state;
	}
}
