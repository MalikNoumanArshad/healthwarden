<?php
/**
 * Shared scanner behaviour.
 *
 * @package HealthWarden
 */

namespace HealthWarden\Scanners;

use HealthWarden\Issues;

defined( 'ABSPATH' ) || exit;

/**
 * Base class with helpers.
 */
abstract class Base_Scanner implements Scanner_Interface {

	/**
	 * Report a finding.
	 *
	 * @param int                 $scan_id Scan id.
	 * @param array<string,mixed> $finding Finding.
	 * @return int Issue id.
	 */
	protected function report( int $scan_id, array $finding ): int {
		return Issues::report( $scan_id, $this->get_id(), $finding );
	}

	/**
	 * Default finalize: resolve issues this scanner no longer detects.
	 *
	 * @param int $scan_id Scan id.
	 */
	public function finalize( int $scan_id ): void {
		Issues::resolve_unseen( $this->get_id(), $scan_id );
	}

	/**
	 * Standard task result.
	 *
	 * @param int $cost    HTTP requests made.
	 * @param int $passed  Checks passed.
	 * @param int $checked Checks performed.
	 * @return array{cost:int,passed:int,checked:int}
	 */
	protected function result( int $cost = 0, int $passed = 0, int $checked = 0 ): array {
		return array(
			'cost'    => $cost,
			'passed'  => $passed,
			'checked' => $checked,
		);
	}

	/**
	 * Admin edit link for a post (empty if unavailable).
	 *
	 * @param int $post_id Post id.
	 * @return string
	 */
	protected function edit_link( int $post_id ): string {
		return (string) get_edit_post_link( $post_id, 'raw' );
	}
}
