<?php
/**
 * Extracts links and images from post content.
 *
 * @package HealthWarden
 */

namespace HealthWarden;

defined( 'ABSPATH' ) || exit;

/**
 * Uses WP_HTML_Tag_Processor (a spec-compliant tokenizer in core) instead of regular expressions.
 */
final class Content_Parser {

	/**
	 * Schemes that are valid but not checkable over HTTP.
	 */
	private const IGNORED_SCHEMES = array( 'mailto', 'tel', 'sms', 'javascript', 'data', 'ftp', 'sftp', 'skype', 'whatsapp', 'callto', 'geo', 'webcal', 'fax', 'irc', 'magnet', 'file', 'blob', 'about', 'chrome', 'intent', 'market', 'viber', 'tg', 'facetime' );

	/**
	 * Parse HTML.
	 *
	 * @param string $html     Post content.
	 * @param string $base_url URL used to resolve relative references (the post permalink).
	 * @return array{links:array<int,array<string,mixed>>,images:array<int,array<string,mixed>>}
	 */
	public static function parse( string $html, string $base_url ): array {
		$out = array(
			'links'  => array(),
			'images' => array(),
		);
		if ( '' === trim( $html ) || ( false === stripos( $html, '<a' ) && false === stripos( $html, '<img' ) ) ) {
			return $out;
		}

		$processor   = new \WP_HTML_Tag_Processor( $html );
		$anchor_text = null;
		$link_index  = null;
		$depth_guard = 0;

		while ( $processor->next_token() ) {
			if ( ++$depth_guard > 200000 ) {
				break; // Pathological content.
			}
			$type = $processor->get_token_type();

			if ( '#text' === $type && null !== $link_index ) {
				$anchor_text .= $processor->get_modifiable_text();
				continue;
			}
			if ( '#tag' !== $type ) {
				continue;
			}
			$tag = $processor->get_tag();

			if ( 'A' === $tag ) {
				if ( $processor->is_tag_closer() ) {
					if ( null !== $link_index ) {
						$out['links'][ $link_index ]['text'] = self::clean_text( (string) $anchor_text );
					}
					$link_index  = null;
					$anchor_text = null;
					continue;
				}
				$href = $processor->get_attribute( 'href' );
				if ( ! is_string( $href ) ) {
					continue;
				}
				$normalized = self::normalize( $href, $base_url );
				if ( null === $normalized ) {
					continue;
				}
				$out['links'][] = array_merge( $normalized, array( 'text' => '' ) );
				$link_index     = count( $out['links'] ) - 1;
				$anchor_text    = '';
				continue;
			}

			if ( 'IMG' === $tag ) {
				$src = $processor->get_attribute( 'src' );
				if ( ! is_string( $src ) || '' === trim( $src ) ) {
					continue;
				}
				$normalized = self::normalize( $src, $base_url );
				if ( null === $normalized ) {
					continue;
				}
				$alt   = $processor->get_attribute( 'alt' );
				$class = (string) $processor->get_attribute( 'class' );
				$role  = (string) $processor->get_attribute( 'role' );
				$aria  = $processor->get_attribute( 'aria-hidden' );

				$attachment_id = 0;
				if ( preg_match( '/\bwp-image-(\d+)\b/', $class, $m ) ) {
					$attachment_id = (int) $m[1];
				}
				$out['images'][] = array_merge(
					$normalized,
					array(
						'alt_present'   => null !== $alt,
						'alt'           => is_string( $alt ) ? trim( $alt ) : '',
						'decorative'    => 'presentation' === $role || 'none' === $role || 'true' === $aria,
						'attachment_id' => $attachment_id,
						'in_link'       => null !== $link_index,
					)
				);
				if ( null !== $link_index && is_string( $alt ) && '' !== trim( $alt ) ) {
					$anchor_text .= ' ' . $alt;
				}
			}
		}

		// Unclosed anchor at end of content.
		if ( null !== $link_index ) {
			$out['links'][ $link_index ]['text'] = self::clean_text( (string) $anchor_text );
		}

		return $out;
	}

	/**
	 * Normalise a raw href/src.
	 *
	 * @param string $raw      Raw attribute value (already entity-decoded by the tag processor).
	 * @param string $base_url Base URL for relative references.
	 * @return array{url:string,raw:string,malformed:bool,internal:bool}|null Null when the reference should be ignored.
	 */
	public static function normalize( string $raw, string $base_url ): ?array {
		$value = trim( $raw );
		if ( '' === $value || '#' === $value[0] ) {
			return null;
		}
		// Template placeholders (e.g. {{url}}, [shortcode]) are not real URLs.
		if ( preg_match( '/^(\{\{|\[|%%|<\?)/', $value ) ) {
			return null;
		}

		if ( preg_match( '/^([a-z][a-z0-9+.\-]*):/i', $value, $m ) ) {
			$scheme = strtolower( $m[1] );
			if ( in_array( $scheme, self::IGNORED_SCHEMES, true ) ) {
				return null;
			}
			if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
				// Unknown scheme such as "htp:" — most likely a typo.
				return self::malformed( $value );
			}
			if ( ! preg_match( '#^https?://[^/?\#\s]#i', $value ) ) {
				// "http:/example.com", "http:example.com", "http:///".
				return self::malformed( $value );
			}
		}

		$absolute = \WP_Http::make_absolute_url( $value, $base_url );
		$absolute = (string) strtok( $absolute, '#' );

		// Encode spaces (common in pasted URLs); other control characters mean the URL is broken.
		$absolute = str_replace( ' ', '%20', $absolute );
		if ( preg_match( '/[\x00-\x1F\x7F]/', $absolute ) ) {
			return self::malformed( $value );
		}

		$parts = wp_parse_url( $absolute );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || empty( $parts['scheme'] ) ) {
			return self::malformed( $value );
		}
		if ( ! preg_match( '/^(\[[0-9a-f:.]+\]|[a-z0-9.\-_~%]+)$/i', $parts['host'] ) || false !== strpos( $parts['host'], '..' ) ) {
			return self::malformed( $value );
		}

		return array(
			'url'       => mb_substr( $absolute, 0, 2048 ),
			'raw'       => mb_substr( $raw, 0, 500 ),
			'malformed' => false,
			'internal'  => Security::is_internal_url( $absolute ),
		);
	}

	/**
	 * A malformed reference.
	 *
	 * @param string $value Raw value.
	 * @return array{url:string,raw:string,malformed:bool,internal:bool}
	 */
	private static function malformed( string $value ): array {
		return array(
			'url'       => mb_substr( $value, 0, 2048 ),
			'raw'       => mb_substr( $value, 0, 500 ),
			'malformed' => true,
			'internal'  => false,
		);
	}

	/**
	 * Collapse whitespace in anchor text.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function clean_text( string $text ): string {
		return mb_substr( trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $text ) ) ), 0, 190 );
	}

	/**
	 * Whether a URL matches the user's exclusion patterns.
	 *
	 * Patterns: plain text matches as a substring; "*" is a wildcard.
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	public static function is_excluded( string $url ): bool {
		$excluded = false;
		foreach ( Settings::excluded_patterns() as $pattern ) {
			if ( false === strpos( $pattern, '*' ) ) {
				if ( false !== stripos( $url, $pattern ) ) {
					$excluded = true;
					break;
				}
				continue;
			}
			$regex = '#' . str_replace( '\*', '.*', preg_quote( $pattern, '#' ) ) . '#i';
			if ( preg_match( $regex, $url ) ) {
				$excluded = true;
				break;
			}
		}
		/**
		 * Filters whether a URL is excluded from checks.
		 *
		 * @param bool   $excluded Whether excluded.
		 * @param string $url      URL.
		 */
		return (bool) apply_filters( 'healthwarden_is_url_excluded', $excluded, $url );
	}
}
