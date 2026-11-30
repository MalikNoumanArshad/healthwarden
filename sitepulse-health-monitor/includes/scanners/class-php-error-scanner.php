<?php
/**
 * Turns captured PHP errors into issues.
 *
 * @package SitePulse
 */

namespace SitePulse\Scanners;

use SitePulse\Database;
use SitePulse\Logger;
use SitePulse\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Reports PHP errors recorded by the opt-in error monitor during the retention period.
 */
class Php_Error_Scanner extends Check_Scanner {

	/**
	 * Max issues created per scan.
	 */
	private const MAX_FINDINGS = 100;

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function get_id(): string {
		return 'php_errors';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function get_label(): string {
		return __( 'PHP errors', 'sitepulse-health-monitor' );
	}

	/**
	 * Build findings from the error log.
	 *
	 * @return array{findings:array<int,array<string,mixed>>,passed:int,checked:int,cost:int}
	 */
	public function run_checks(): array {
		$rows     = Logger::query(
			Logger::TYPE_PHP,
			array(
				'since'    => Database::now( -DAY_IN_SECONDS * (int) Settings::get( 'retention_php_days' ) ),
				'orderby'  => 'hits',
				'per_page' => self::MAX_FINDINGS,
			)
		)['rows'];
		$findings = array();
		foreach ( $rows as $row ) {
			$findings[] = $this->finding_for_row( $row );
		}
		return array(
			'findings' => $findings,
			'passed'   => empty( $findings ) ? 1 : 0,
			'checked'  => 1,
			'cost'     => 0,
		);
	}

	/**
	 * Finding for one log row.
	 *
	 * @param object $row Log row.
	 * @return array<string,mixed>
	 */
	private function finding_for_row( object $row ): array {
		$context = json_decode( (string) $row->context, true );
		$level   = (string) $row->level;
		$fatal   = in_array( $level, array( 'fatal', 'parse' ), true );
		$recent  = strtotime( $row->last_seen . ' UTC' ) > time() - 7 * DAY_IN_SECONDS;
		$source  = (string) $row->source;

		if ( $fatal ) {
			$severity = $recent ? 'critical' : 'high';
		} elseif ( 'warning' === $level ) {
			$severity = 'medium';
		} else {
			$severity = 'low';
		}

		$component = $this->component_label( $source );
		/* translators: 1: error level, 2: component */
		$title = sprintf( __( 'PHP %1$s in %2$s', 'sitepulse-health-monitor' ), $level, $component );

		return $this->finding(
			'php_' . $level,
			$severity,
			$title,
			(string) $row->message,
			$this->recommendation( $fatal, $source ),
			array(
				'object_type'      => 'log',
				'object_ref'       => $source,
				'key'              => (string) $row->log_hash,
				'fingerprint_type' => 'php_error',
				'details'          => array(
					'level'      => $level,
					'file'       => (string) ( $context['file'] ?? '' ),
					'line'       => (int) ( $context['line'] ?? 0 ),
					'component'  => $component,
					'hits'       => (int) $row->hits,
					'first_seen' => $row->first_seen,
					'last_seen'  => $row->last_seen,
					'request'    => (string) $row->url,
				),
			)
		);
	}

	/**
	 * Readable component label.
	 *
	 * @param string $source e.g. plugin:slug.
	 * @return string
	 */
	private function component_label( string $source ): string {
		list( $type, $slug ) = array_pad( explode( ':', $source, 2 ), 2, '' );
		switch ( $type ) {
			case 'plugin':
			case 'mu-plugin':
				/* translators: %s: plugin folder */
				return sprintf( __( 'plugin “%s”', 'sitepulse-health-monitor' ), $slug );
			case 'theme':
				/* translators: %s: theme folder */
				return sprintf( __( 'theme “%s”', 'sitepulse-health-monitor' ), $slug );
			case 'core':
				return __( 'WordPress core files', 'sitepulse-health-monitor' );
			default:
				return __( 'other code', 'sitepulse-health-monitor' );
		}
	}

	/**
	 * Troubleshooting guidance.
	 *
	 * @param bool   $fatal  Fatal error.
	 * @param string $source Component.
	 * @return string
	 */
	private function recommendation( bool $fatal, string $source ): string {
		$base = 0 === strpos( $source, 'core' )
			? __( 'Errors reported in core files are usually caused by a plugin or theme passing unexpected data. Look at the request path and use the conflict-diagnosis steps under SitePulse → Tools.', 'sitepulse-health-monitor' )
			: __( 'Update the component to its latest version. If the error persists, report it to its developer with the message above, and test on a staging copy by temporarily switching it off (SitePulse → Tools explains a safe conflict-diagnosis process).', 'sitepulse-health-monitor' );
		if ( $fatal ) {
			return __( 'Fatal errors stop the page from loading.', 'sitepulse-health-monitor' ) . ' ' . $base;
		}
		return $base . ' ' . __( 'Warnings and notices do not stop the page, but they often reveal bugs and fill up log files.', 'sitepulse-health-monitor' );
	}

	/**
	 * A logged error cannot be re-tested on demand (it depends on the request that triggered it).
	 * It is resolved by a scan once it is no longer in the log (after clearing the log or after
	 * the retention period without new occurrences).
	 *
	 * @param object $issue Issue.
	 * @return bool|null
	 */
	public function recheck( object $issue ): ?bool {
		return null;
	}
}
