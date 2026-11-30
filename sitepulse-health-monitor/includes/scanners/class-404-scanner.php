<?php
/**
 * 404 scanner: turns logged 404s into issues.
 *
 * @package SitePulse
 */

namespace SitePulse\Scanners;

use SitePulse\Database;
use SitePulse\Http_Checker;
use SitePulse\Logger;
use SitePulse\Not_Found_Monitor;
use SitePulse\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Reports repeated 404s and 404s reached from the site's own pages.
 */
class Not_Found_Scanner extends Check_Scanner {

	/**
	 * Maximum issues created from 404 logs per scan.
	 */
	private const MAX_FINDINGS = 200;

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function get_id(): string {
		return 'not_found';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function get_label(): string {
		return __( '404 errors', 'sitepulse-health-monitor' );
	}

	/**
	 * Build findings from the 404 log.
	 *
	 * @return array{findings:array<int,array<string,mixed>>,passed:int,checked:int,cost:int}
	 */
	public function run_checks(): array {
		$findings  = array();
		$threshold = (int) Settings::get( 'threshold_404' );
		$since     = Database::now( -DAY_IN_SECONDS * (int) Settings::get( 'retention_404_days' ) );
		$rows      = Logger::query(
			Logger::TYPE_404,
			array(
				'since'    => $since,
				'orderby'  => 'hits',
				'per_page' => 500,
			)
		)['rows'];

		$checked = 0;
		foreach ( $rows as $row ) {
			++$checked;
			$context = json_decode( (string) $row->context, true );
			// The Referer header can be forged by anyone, so "linked from your site" is only
			// trusted when the referring page's content really contains a link to this path.
			$internal = ! empty( $context['internal_referrer'] ) && Not_Found_Monitor::referrer_links_to( (string) $row->referrer, (string) $row->url );
			if ( ! $internal && (int) $row->hits < $threshold ) {
				continue;
			}
			if ( count( $findings ) >= self::MAX_FINDINGS ) {
				break;
			}
			$findings[] = $this->finding_for_row( $row, $internal );
		}

		return array(
			'findings' => $findings,
			'passed'   => $checked - count( $findings ),
			'checked'  => $checked,
			'cost'     => 0,
		);
	}

	/**
	 * Recheck by requesting the URL: if it no longer returns 404 (page restored or a
	 * redirect was added), the issue is resolved and the log entry removed.
	 *
	 * @param object $issue Issue.
	 * @return bool|null
	 */
	public function recheck( object $issue ): ?bool {
		$url = (string) $issue->affected_url;
		if ( '' === $url ) {
			return null;
		}
		$result = ( new Http_Checker() )->check( $url );
		if ( in_array( $result['state'], array( Http_Checker::OK, Http_Checker::REDIRECT ), true ) ) {
			$path = (string) ( $issue->details['path'] ?? '' );
			if ( '' !== $path ) {
				Logger::delete_by_key( Logger::TYPE_404, $path );
			}
			return false;
		}
		if ( Http_Checker::BROKEN === $result['state'] ) {
			return true;
		}
		return null; // Inconclusive (server error, timeout): leave unchanged.
	}

	/**
	 * Finding for one 404 log row.
	 *
	 * @param object $row      Log row.
	 * @param bool   $internal Whether a page on this site linked to it.
	 * @return array<string,mixed>
	 */
	private function finding_for_row( object $row, bool $internal ): array {
		$path       = (string) $row->url;
		$suggestion = Not_Found_Monitor::suggest_target( $path );
		$hits       = (int) $row->hits;

		if ( $suggestion ) {
			/* translators: 1: suggested page title, 2: suggested URL */
			$recommendation = sprintf( __( 'A page with a similar address exists: “%1$s” (%2$s). If that is the intended destination, create a 301 redirect to it with a redirect plugin or your server configuration. SitePulse does not create redirects automatically.', 'sitepulse-health-monitor' ), $suggestion['title'], $suggestion['url'] );
		} elseif ( $internal ) {
			$recommendation = __( 'A page on your own site links to this missing address. Open the referring page, find the link and correct it.', 'sitepulse-health-monitor' );
		} else {
			$recommendation = __( 'If this address used to exist, create a redirect to the most relevant current page. If it never existed (for example automated vulnerability probes), it can be ignored.', 'sitepulse-health-monitor' );
		}

		return $this->finding(
			$internal ? 'broken_internal_404' : 'repeated_404',
			$internal || $hits >= 50 ? 'medium' : 'low',
			$internal
				/* translators: %s: path */
				? sprintf( __( 'Your site links to a missing page: %s', 'sitepulse-health-monitor' ), $path )
				/* translators: %s: path */
				: sprintf( __( 'Repeated 404 errors: %s', 'sitepulse-health-monitor' ), $path ),
			$internal
				/* translators: %d: number of requests */
				? sprintf( _n( 'Visitors reached this missing address from a page on your own site (%d request).', 'Visitors reached this missing address from a page on your own site (%d requests).', $hits, 'sitepulse-health-monitor' ), $hits )
				/* translators: %d: number of requests */
				: sprintf( _n( 'This address returned “page not found” %d time during the retention period.', 'This address returned “page not found” %d times during the retention period.', $hits, 'sitepulse-health-monitor' ), $hits ) . ' ' . __( 'The address was requested by visitors or bots, so treat its wording as untrusted.', 'sitepulse-health-monitor' ),
			$recommendation,
			array(
				'object_type'  => 'url',
				'affected_url' => Not_Found_Monitor::absolute_url( $path ),
				'key'          => $path,
				'fingerprint_type' => 'not_found',
				'details'      => array(
					'path'       => $path,
					'hits'       => $hits,
					'first_seen' => $row->first_seen,
					'last_seen'  => $row->last_seen,
					'referrer'   => (string) $row->referrer,
					'suggestion' => $suggestion,
				),
			)
		);
	}
}
