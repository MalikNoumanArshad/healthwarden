<?php
/**
 * Signals that a task re-queued itself for later.
 *
 * @package HealthWarden
 */

namespace HealthWarden\Scanners;

defined( 'ABSPATH' ) || exit;

/**
 * Thrown by a scanner after it deferred its own task (Queue::defer). Not an error.
 */
final class Deferred_Task extends \RuntimeException {

	/**
	 * HTTP requests spent before deferring.
	 *
	 * @var int
	 */
	public int $cost;

	/**
	 * Constructor.
	 *
	 * @param int $cost Requests spent.
	 */
	public function __construct( int $cost = 0 ) {
		parent::__construct( 'deferred' );
		$this->cost = $cost;
	}
}
