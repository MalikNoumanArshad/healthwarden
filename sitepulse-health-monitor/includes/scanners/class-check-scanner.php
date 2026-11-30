<?php
/**
 * Base for configuration scanners that run a fixed list of checks.
 *
 * @package SitePulse
 */

namespace SitePulse\Scanners;

use SitePulse\Issues;
use SitePulse\Queue;

defined( 'ABSPATH' ) || exit;

/**
 * Runs all checks in one task. Checks are cheap and deterministic, which makes
 * individual rechecks possible: re-run the checks and look for the fingerprint.
 */
abstract class Check_Scanner extends Base_Scanner {

	/**
	 * Run every check.
	 *
	 * @return array{findings:array<int,array<string,mixed>>,passed:int,checked:int,cost:int}
	 */
	abstract public function run_checks(): array;

	/**
	 * Seed a single task.
	 *
	 * @param int $scan_id Scan id.
	 */
	public function seed( int $scan_id ): void {
		Queue::push( $scan_id, $this->get_id(), 'run_checks', array(), 'run_checks', 10 );
	}

	/**
	 * Run the checks and report findings.
	 *
	 * @param object $task    Task.
	 * @param int    $scan_id Scan id.
	 * @return array{cost:int,passed:int,checked:int}
	 */
	public function handle_task( object $task, int $scan_id ): array {
		$run = $this->run_checks();
		foreach ( $run['findings'] as $finding ) {
			$this->report( $scan_id, $finding );
		}
		return $this->result( $run['cost'], $run['passed'], $run['checked'] );
	}

	/**
	 * Recheck by re-running the checks.
	 *
	 * @param object $issue Issue.
	 * @return bool|null
	 */
	public function recheck( object $issue ): ?bool {
		$run = $this->run_checks();
		foreach ( $run['findings'] as $finding ) {
			if ( Issues::fingerprint( $this->get_id(), $finding ) === $issue->fingerprint ) {
				Issues::report( 0, $this->get_id(), $finding );
				return true;
			}
		}
		return false;
	}

	/**
	 * Refresh WordPress core's update data (plugins or themes) without letting a
	 * WordPress.org connection problem break the scan. Core emits a PHP warning when
	 * the API is unreachable; it is contained here and the cached data is used instead.
	 *
	 * @param callable $refresh wp_update_plugins or wp_update_themes.
	 * @return bool Whether the refresh completed without a connection warning.
	 */
	protected function refresh_update_data( callable $refresh ): bool {
		if ( wp_installing() ) {
			return true;
		}
		$failed = false;
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Temporary, restored immediately below.
		set_error_handler(
			static function ( $errno ) use ( &$failed ) {
				if ( E_USER_WARNING === $errno ) {
					$failed = true;
					return true; // Handled: core's "could not establish a secure connection to WordPress.org" warning.
				}
				return false;
			}
		);
		try {
			call_user_func( $refresh );
		} catch ( \Throwable $e ) {
			$failed = true;
		} finally {
			restore_error_handler();
		}
		return ! $failed;
	}

	/**
	 * Informational finding when update data could not be refreshed.
	 *
	 * @param string $what plugins|themes.
	 * @return array<string,mixed>
	 */
	protected function update_check_failed_finding( string $what ): array {
		return $this->finding(
			'update_check_failed',
			'info',
			'plugins' === $what
				? __( 'Plugin update information could not be refreshed', 'sitepulse-health-monitor' )
				: __( 'Theme update information could not be refreshed', 'sitepulse-health-monitor' ),
			__( 'WordPress could not reach WordPress.org to check for updates, so update results may be out of date. This usually means the server blocks outgoing connections or has an SSL/DNS problem.', 'sitepulse-health-monitor' ),
			__( 'Open Dashboard → Updates and click “Check again”. If it keeps failing, ask your host whether outgoing HTTPS requests to api.wordpress.org are allowed.', 'sitepulse-health-monitor' ),
			array( 'key' => 'update_check_' . $what )
		);
	}

	/**
	 * Build a finding array.
	 *
	 * @param string              $type           Issue type.
	 * @param string              $severity       Severity.
	 * @param string              $title          Title.
	 * @param string              $description    Description.
	 * @param string              $recommendation Recommendation.
	 * @param array<string,mixed> $extra          object_type, object_ref, affected_url, details, key.
	 * @return array<string,mixed>
	 */
	protected function finding( string $type, string $severity, string $title, string $description, string $recommendation, array $extra = array() ): array {
		return array_merge(
			array(
				'type'           => $type,
				'severity'       => $severity,
				'title'          => $title,
				'description'    => $description,
				'recommendation' => $recommendation,
				'object_type'    => 'config',
			),
			$extra
		);
	}
}
