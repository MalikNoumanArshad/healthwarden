<?php
/**
 * Shared logic for scanners that check URLs found in content.
 *
 * @package HealthWarden
 */

namespace HealthWarden\Scanners;

use HealthWarden\Content_Parser;
use HealthWarden\Http_Checker;
use HealthWarden\Issues;
use HealthWarden\Queue;
use HealthWarden\Settings;
use HealthWarden\Url_Store;

defined( 'ABSPATH' ) || exit;

/**
 * Handles the "check" task: one HTTP check per distinct URL per scan, cached across scans.
 */
abstract class Url_Scanner extends Base_Scanner implements Content_Analyzer {

	/**
	 * Delay before re-trying a temporarily failing URL within the same scan.
	 */
	protected const RETRY_DELAY = 60;

	/**
	 * Reference type stored in url_refs (link|image).
	 *
	 * @return string
	 */
	abstract protected function ref_type(): string;

	/**
	 * Build the finding for a URL result as seen from one referencing post.
	 *
	 * @param object $url_row URL row.
	 * @param object $ref     Reference row (post_id, anchor).
	 * @return array<string,mixed>|null Null when the URL is healthy.
	 */
	abstract protected function finding_for_url( object $url_row, object $ref ): ?array;

	/**
	 * Content scanners seed nothing themselves; the shared collector feeds them.
	 *
	 * @param int $scan_id Scan id.
	 */
	public function seed( int $scan_id ): void {}

	/**
	 * Whether a URL should be checked given the settings.
	 *
	 * @param array<string,mixed> $ref Normalised reference from the parser.
	 * @return bool
	 */
	protected function should_check( array $ref ): bool {
		if ( $ref['internal'] ) {
			return (bool) Settings::get( 'check_internal' );
		}
		return (bool) Settings::get( 'check_external' );
	}

	/**
	 * Record a reference and queue its check.
	 *
	 * @param array<string,mixed> $ref     Normalised reference.
	 * @param int                 $post_id Post id.
	 * @param string              $anchor  Anchor text / alt.
	 * @param int                 $scan_id Scan id.
	 */
	protected function queue_url( array $ref, int $post_id, string $anchor, int $scan_id ): void {
		if ( Content_Parser::is_excluded( $ref['url'] ) ) {
			Issues::ignore_by_url( $this->get_id(), md5( $ref['url'] ) );
			return;
		}
		if ( ! $this->should_check( $ref ) ) {
			return;
		}
		$url_id = Url_Store::ensure( $ref['url'] );
		if ( ! $url_id ) {
			return;
		}
		Url_Store::add_ref( $url_id, $post_id, $this->ref_type(), $anchor, $scan_id );
		Queue::push( $scan_id, $this->get_id(), 'check', array( 'url_id' => $url_id ), 'url:' . $url_id, 40 );
	}

	/**
	 * Process a check task.
	 *
	 * @param object $task    Task.
	 * @param int    $scan_id Scan id.
	 * @return array{cost:int,passed:int,checked:int}
	 */
	public function handle_task( object $task, int $scan_id ): array {
		if ( 'check' !== $task->task ) {
			return $this->result();
		}
		$url_id = (int) ( $task->data['url_id'] ?? 0 );
		$row    = Url_Store::get( $url_id );
		if ( ! $row ) {
			return $this->result();
		}

		$cost = 0;
		if ( ! Url_Store::is_fresh( $row ) || ! empty( $task->data['retry'] ) ) {
			$result = ( new Http_Checker() )->check( (string) $row->url );
			$cost   = max( 1, (int) $result['requests'] );

			// Give transient failures a second chance a little later in the same scan.
			$transient = Http_Checker::TEMPORARY === $result['state'] || 'healthwarden_dns' === $result['error_code'] || ( Http_Checker::BROKEN === $result['state'] && null === $result['http_code'] );
			if ( $transient && empty( $task->data['retry'] ) ) {
				/**
				 * Filters the delay (seconds) before a transiently failing URL is retried within a scan.
				 *
				 * @param int $delay Delay in seconds.
				 */
				$delay = (int) apply_filters( 'healthwarden_retry_delay', static::RETRY_DELAY );
				Queue::defer( $task, max( 0, $delay ), array( 'url_id' => $url_id, 'retry' => 1 ) );
				throw new Deferred_Task( $cost ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal control-flow signal carrying an integer; never displayed.
			}
			$row = Url_Store::save_result( $url_id, $result );
		}

		$refs   = Url_Store::refs( $url_id, $scan_id );
		$passed = 0;
		foreach ( $refs as $ref ) {
			if ( $ref->ref_type !== $this->ref_type() ) {
				continue;
			}
			$finding = $this->finding_for_url( $row, $ref );
			if ( $finding ) {
				$this->report( $scan_id, $finding );
			} else {
				++$passed;
			}
		}
		return $this->result( $cost, $passed, count( $refs ) );
	}

	/**
	 * Resolve unseen issues, protecting URLs that could not be checked and scopes that were skipped.
	 *
	 * @param int $scan_id Scan id.
	 */
	public function finalize( int $scan_id ): void {
		$hashes = array();
		foreach ( Queue::failed_tasks( $scan_id, $this->get_id() ) as $task ) {
			$data = json_decode( (string) $task->payload, true );
			$row  = Url_Store::get( (int) ( $data['url_id'] ?? 0 ) );
			if ( $row ) {
				$hashes[] = (string) $row->url_hash;
			}
		}
		Issues::touch_by_url( $this->get_id(), $scan_id, $hashes );
		if ( ! Settings::get( 'check_internal' ) ) {
			Issues::touch_by_ref( $this->get_id(), $scan_id, 'internal' );
		}
		if ( ! Settings::get( 'check_external' ) ) {
			Issues::touch_by_ref( $this->get_id(), $scan_id, 'external' );
		}
		Issues::resolve_unseen( $this->get_id(), $scan_id );
	}

	/**
	 * Recheck an issue: re-read the source post and, for URL issues, re-request the URL.
	 *
	 * @param object $issue Issue.
	 * @return bool|null
	 */
	public function recheck( object $issue ): ?bool {
		$post = $issue->object_id ? get_post( (int) $issue->object_id ) : null;
		if ( ! $post || 'publish' !== $post->post_status ) {
			return false; // Source post deleted or unpublished: the problem is no longer on the site.
		}
		$parsed   = Content_Parser::parse( (string) $post->post_content, (string) get_permalink( $post ) );
		$findings = $this->analyze_post( $post, $parsed, 0, true );

		// Content-level findings (alt text, malformed URLs, missing files…).
		foreach ( $findings as $finding ) {
			if ( Issues::fingerprint( $this->get_id(), $finding ) === $issue->fingerprint ) {
				Issues::report( 0, $this->get_id(), $finding );
				return true;
			}
		}

		$url_id = (int) ( $issue->details['url_id'] ?? 0 );
		if ( ! $url_id ) {
			return false;
		}
		$row = Url_Store::get( $url_id );
		if ( ! $row ) {
			return false;
		}
		// Is the URL still referenced by this post?
		$still_referenced = false;
		$list             = 'image' === $this->ref_type() ? $parsed['images'] : $parsed['links'];
		foreach ( $list as $ref ) {
			if ( $ref['url'] === $row->url ) {
				$still_referenced = true;
				break;
			}
		}
		if ( ! $still_referenced ) {
			return false;
		}

		$result = ( new Http_Checker() )->check( (string) $row->url );
		$row    = Url_Store::save_result( $url_id, $result );
		$ref    = (object) array(
			'post_id' => (int) $post->ID,
			'anchor'  => (string) ( $issue->details['anchor'] ?? '' ),
		);
		$finding = $this->finding_for_url( $row, $ref );
		if ( ! $finding ) {
			return false;
		}
		Issues::report( 0, $this->get_id(), $finding );
		return true;
	}

	/**
	 * Common finding fields for a URL issue.
	 *
	 * @param object $url_row URL row.
	 * @param object $ref     Reference.
	 * @return array<string,mixed>
	 */
	protected function url_finding_base( object $url_row, object $ref ): array {
		$post_id = (int) $ref->post_id;
		return array(
			'fingerprint_type' => $this->ref_type() . '_url',
			'affected_url'     => (string) $url_row->url,
			'object_type'      => 'post',
			'object_id'        => $post_id,
			'object_ref'       => $url_row->is_internal ? 'internal' : 'external',
			'details'          => array(
				'url_id'        => (int) $url_row->id,
				'state'         => (string) $url_row->state,
				'http_code'     => null === $url_row->http_code ? null : (int) $url_row->http_code,
				'final_url'     => $url_row->final_url,
				'error'         => $url_row->error_message,
				'fail_count'    => (int) $url_row->fail_count,
				'response_ms'   => (int) $url_row->response_ms,
				'last_checked'  => $url_row->last_checked,
				'anchor'        => (string) ( $ref->anchor ?? '' ),
				'source_title'  => get_the_title( $post_id ),
				'source_edit'   => $this->edit_link( $post_id ),
				'source_url'    => (string) get_permalink( $post_id ),
			),
		);
	}

	/**
	 * Explain the HTTP outcome in one sentence.
	 *
	 * @param object $url_row URL row.
	 * @return string
	 */
	protected function outcome_text( object $url_row ): string {
		if ( $url_row->http_code ) {
			/* translators: %d: HTTP status code */
			$text = sprintf( __( 'The server answered with HTTP status %d.', 'healthwarden' ), (int) $url_row->http_code );
		} elseif ( $url_row->error_message ) {
			/* translators: %s: error message */
			$text = sprintf( __( 'The request failed: %s', 'healthwarden' ), (string) $url_row->error_message );
		} else {
			$text = '';
		}
		return $text;
	}
}
