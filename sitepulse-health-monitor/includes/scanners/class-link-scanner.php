<?php
/**
 * Broken link scanner.
 *
 * @package SitePulse
 */

namespace SitePulse\Scanners;

use SitePulse\Http_Checker;

defined( 'ABSPATH' ) || exit;

/**
 * Finds broken, redirected, unavailable, inconclusive and malformed links in post content.
 */
class Link_Scanner extends Url_Scanner {

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function get_id(): string {
		return 'links';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function get_label(): string {
		return __( 'Broken links', 'sitepulse-health-monitor' );
	}

	/**
	 * Reference type.
	 *
	 * @return string
	 */
	protected function ref_type(): string {
		return 'link';
	}

	/**
	 * Analyse a post's links.
	 *
	 * @param \WP_Post                         $post    Post.
	 * @param array<string,array<int,mixed>>   $parsed  Parsed content.
	 * @param int                              $scan_id Scan id.
	 * @param bool                             $dry     Dry run.
	 * @return array<int,array<string,mixed>>
	 */
	public function analyze_post( \WP_Post $post, array $parsed, int $scan_id, bool $dry = false ): array {
		$findings = array();
		$seen     = array();
		foreach ( $parsed['links'] as $link ) {
			if ( isset( $seen[ $link['url'] ] ) ) {
				continue;
			}
			$seen[ $link['url'] ] = true;

			if ( $link['malformed'] ) {
				$findings[] = $this->malformed_finding( $post, $link );
				continue;
			}
			if ( ! $dry ) {
				$this->queue_url( $link, (int) $post->ID, (string) $link['text'], $scan_id );
			}
		}
		return $findings;
	}

	/**
	 * Finding for a malformed href.
	 *
	 * @param \WP_Post            $post Post.
	 * @param array<string,mixed> $link Link.
	 * @return array<string,mixed>
	 */
	private function malformed_finding( \WP_Post $post, array $link ): array {
		return array(
			'type'           => 'malformed_link',
			'severity'       => 'medium',
			/* translators: %s: post title */
			'title'          => sprintf( __( 'Malformed link in “%s”', 'sitepulse-health-monitor' ), get_the_title( $post ) ),
			'description'    => __( 'This link is not a valid web address (for example a missing “//” or a mistyped “http”), so visitors who click it will not reach the intended page.', 'sitepulse-health-monitor' ),
			'recommendation' => __( 'Edit the post and correct the link address. Copy the destination URL directly from the browser address bar to avoid typos.', 'sitepulse-health-monitor' ),
			'affected_url'   => (string) $link['url'],
			'object_type'    => 'post',
			'object_id'      => (int) $post->ID,
			'object_ref'     => 'malformed',
			'details'        => array(
				'anchor'       => (string) $link['text'],
				'source_title' => get_the_title( $post ),
				'source_edit'  => $this->edit_link( (int) $post->ID ),
				'source_url'   => (string) get_permalink( $post ),
			),
		);
	}

	/**
	 * Finding for a checked URL.
	 *
	 * @param object $url_row URL row.
	 * @param object $ref     Reference.
	 * @return array<string,mixed>|null
	 */
	protected function finding_for_url( object $url_row, object $ref ): ?array {
		$internal = (bool) $url_row->is_internal;
		$title    = get_the_title( (int) $ref->post_id );
		$base     = $this->url_finding_base( $url_row, $ref );
		$outcome  = $this->outcome_text( $url_row );

		switch ( $url_row->state ) {
			case Http_Checker::OK:
			case 'unchecked':
				return null;

			case Http_Checker::BROKEN:
				return array_merge(
					$base,
					array(
						'type'           => 'broken_link',
						'severity'       => $internal ? 'high' : 'medium',
						'title'          => $internal
							/* translators: %s: post title */
							? sprintf( __( 'Broken internal link in “%s”', 'sitepulse-health-monitor' ), $title )
							/* translators: %s: post title */
							: sprintf( __( 'Broken external link in “%s”', 'sitepulse-health-monitor' ), $title ),
						'description'    => trim( __( 'The linked page could not be found, so visitors and search engines hit a dead end.', 'sitepulse-health-monitor' ) . ' ' . $outcome ),
						'recommendation' => $internal
							? __( 'Edit the source post and update the link to the page’s current address, or remove the link. If the page moved, consider adding a redirect with a redirect plugin.', 'sitepulse-health-monitor' )
							: __( 'Edit the source post and replace the link with a working page (search the destination site for the new address), link to an archived copy, or remove the link.', 'sitepulse-health-monitor' ),
					)
				);

			case Http_Checker::REDIRECT:
				return array_merge(
					$base,
					array(
						'type'           => 'redirected_link',
						'severity'       => 'low',
						/* translators: %s: post title */
						'title'          => sprintf( __( 'Redirected link in “%s”', 'sitepulse-health-monitor' ), $title ),
						/* translators: %s: final URL */
						'description'    => sprintf( __( 'The link works but redirects to %s. Each redirect adds a little loading time.', 'sitepulse-health-monitor' ), (string) $url_row->final_url ),
						'recommendation' => __( 'Optional: edit the source post and point the link directly at the final address.', 'sitepulse-health-monitor' ),
					)
				);

			case Http_Checker::TEMPORARY:
				$repeated = (int) $url_row->fail_count >= 3;
				return array_merge(
					$base,
					array(
						'type'           => 'unavailable_link',
						'severity'       => $repeated ? 'medium' : 'low',
						/* translators: %s: post title */
						'title'          => sprintf( __( 'Temporarily unavailable link in “%s”', 'sitepulse-health-monitor' ), $title ),
						'description'    => trim(
							( $repeated
								/* translators: %d: number of consecutive failed checks */
								? sprintf( __( 'The destination has failed %d consecutive checks.', 'sitepulse-health-monitor' ), (int) $url_row->fail_count )
								: __( 'The destination did not respond correctly, which may be temporary (server error or timeout). It was retried once during the scan.', 'sitepulse-health-monitor' ) ) . ' ' . $outcome
						),
						'recommendation' => $repeated
							? __( 'Open the link in your browser. If it still fails, replace or remove it.', 'sitepulse-health-monitor' )
							: __( 'No action needed yet. SitePulse will check again on the next scan; use “Recheck” to test it now.', 'sitepulse-health-monitor' ),
					)
				);

			case Http_Checker::BLOCKED:
				return array_merge(
					$base,
					array(
						'type'           => 'inconclusive_link',
						'severity'       => 'info',
						/* translators: %s: post title */
						'title'          => sprintf( __( 'Link could not be verified in “%s”', 'sitepulse-health-monitor' ), $title ),
						'description'    => trim( __( 'The destination refused or limited automated checks (for example login required, bot protection or rate limiting). This does not mean the link is broken.', 'sitepulse-health-monitor' ) . ' ' . $outcome ),
						'recommendation' => __( 'Open the link in your browser to confirm it works. If it does, you can ignore this issue or add the address to the excluded URLs in settings.', 'sitepulse-health-monitor' ),
					)
				);

			case Http_Checker::MALFORMED:
				return array_merge(
					$base,
					array(
						'type'           => 'malformed_link',
						'severity'       => 'medium',
						/* translators: %s: post title */
						'title'          => sprintf( __( 'Malformed link in “%s”', 'sitepulse-health-monitor' ), $title ),
						'description'    => trim( __( 'The link address is not valid.', 'sitepulse-health-monitor' ) . ' ' . $outcome ),
						'recommendation' => __( 'Edit the post and correct the link address.', 'sitepulse-health-monitor' ),
					)
				);

			case Http_Checker::UNSAFE:
				return array_merge(
					$base,
					array(
						'type'           => 'private_link',
						'severity'       => 'info',
						/* translators: %s: post title */
						'title'          => sprintf( __( 'Link to a private or local address in “%s”', 'sitepulse-health-monitor' ), $title ),
						'description'    => __( 'The link points to a local network or reserved address. SitePulse never requests such addresses for security reasons. Visitors outside your network will not be able to open it.', 'sitepulse-health-monitor' ),
						'recommendation' => __( 'If the link was copied from a staging or local site, replace it with the public address.', 'sitepulse-health-monitor' ),
					)
				);
		}
		return null;
	}
}
