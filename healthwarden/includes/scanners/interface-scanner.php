<?php
/**
 * Scanner contract.
 *
 * @package HealthWarden
 */

namespace HealthWarden\Scanners;

defined( 'ABSPATH' ) || exit;

/**
 * Every scanner implements this interface.
 */
interface Scanner_Interface {

	/**
	 * Unique id; also used as the issue category.
	 *
	 * @return string
	 */
	public function get_id(): string;

	/**
	 * Human readable label.
	 *
	 * @return string
	 */
	public function get_label(): string;

	/**
	 * Enqueue the initial tasks for a scan.
	 *
	 * @param int $scan_id Scan id.
	 */
	public function seed( int $scan_id ): void;

	/**
	 * Process one queued task.
	 *
	 * @param object $task    Task row (with decoded ->data).
	 * @param int    $scan_id Scan id.
	 * @return array{cost:int,passed:int,checked:int} cost = outbound HTTP requests made.
	 */
	public function handle_task( object $task, int $scan_id ): array;

	/**
	 * Called once after all tasks of a completed scan ran.
	 *
	 * @param int $scan_id Scan id.
	 */
	public function finalize( int $scan_id ): void;

	/**
	 * Re-verify a single issue.
	 *
	 * @param object $issue Issue row.
	 * @return bool|null True if still present, false if gone (resolved), null if it cannot be rechecked individually.
	 */
	public function recheck( object $issue ): ?bool;
}
