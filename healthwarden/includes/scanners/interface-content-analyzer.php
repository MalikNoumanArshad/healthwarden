<?php
/**
 * Contract for scanners that analyse post content.
 *
 * @package HealthWarden
 */

namespace HealthWarden\Scanners;

defined( 'ABSPATH' ) || exit;

/**
 * Content analyzers receive each post once, already parsed, from the shared collector.
 */
interface Content_Analyzer {

	/**
	 * Analyse one post.
	 *
	 * In normal mode the analyzer records references, queues URL checks and reports
	 * findings that need no network access. In dry mode it only returns those findings
	 * (used by rechecks) and must not write anything.
	 *
	 * @param \WP_Post                                                       $post    Post.
	 * @param array{links:array<int,array<string,mixed>>,images:array<int,array<string,mixed>>} $parsed Parsed content.
	 * @param int                                                            $scan_id Scan id (0 in dry mode).
	 * @param bool                                                           $dry     Dry run.
	 * @return array<int,array<string,mixed>> Findings that need no network access.
	 */
	public function analyze_post( \WP_Post $post, array $parsed, int $scan_id, bool $dry = false ): array;
}
