<?php
/**
 * Missing image scanner.
 *
 * @package SitePulse
 */

namespace SitePulse\Scanners;

use SitePulse\Http_Checker;
use SitePulse\Issues;
use SitePulse\Queue;
use SitePulse\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Finds missing image files, broken image URLs, missing alt text, missing featured
 * images and references to deleted media items. It never modifies media.
 */
class Image_Scanner extends Url_Scanner {

	/**
	 * Attachments checked per task.
	 */
	private const ATTACHMENTS_PER_TASK = 100;

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function get_id(): string {
		return 'images';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function get_label(): string {
		return __( 'Images & media', 'sitepulse-health-monitor' );
	}

	/**
	 * Reference type.
	 *
	 * @return string
	 */
	protected function ref_type(): string {
		return 'image';
	}

	/**
	 * Seed the media library pass.
	 *
	 * @param int $scan_id Scan id.
	 */
	public function seed( int $scan_id ): void {
		Queue::push( $scan_id, $this->get_id(), 'attachments', array( 'after_id' => 0 ), 'attachments:0', 30 );
	}

	/**
	 * Handle attachment pages and URL checks.
	 *
	 * @param object $task    Task.
	 * @param int    $scan_id Scan id.
	 * @return array{cost:int,passed:int,checked:int}
	 */
	public function handle_task( object $task, int $scan_id ): array {
		if ( 'attachments' !== $task->task ) {
			return parent::handle_task( $task, $scan_id );
		}
		global $wpdb;
		$after = (int) ( $task->data['after_id'] ?? 0 );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM %i WHERE post_type = 'attachment' AND post_mime_type LIKE %s AND ID > %d ORDER BY ID ASC LIMIT %d",
				$wpdb->posts,
				'image/%',
				$after,
				self::ATTACHMENTS_PER_TASK
			)
		);
		$passed = 0;
		foreach ( $ids as $id ) {
			$finding = $this->attachment_finding( (int) $id );
			if ( $finding ) {
				$this->report( $scan_id, $finding );
			} else {
				++$passed;
			}
		}
		if ( count( $ids ) === self::ATTACHMENTS_PER_TASK ) {
			$last = (int) end( $ids );
			Queue::push( $scan_id, $this->get_id(), 'attachments', array( 'after_id' => $last ), 'attachments:' . $last, 30 );
		}
		return $this->result( 0, $passed, count( $ids ) );
	}

	/**
	 * Check that a media library image still has its file.
	 *
	 * @param int $attachment_id Attachment id.
	 * @return array<string,mixed>|null
	 */
	private function attachment_finding( int $attachment_id ): ?array {
		$url = (string) wp_get_attachment_url( $attachment_id );
		// Media offloaded to a CDN/cloud storage has no local file by design.
		if ( '' === $url || null === $this->upload_path_for_url( $url ) ) {
			return null;
		}
		$file = get_attached_file( $attachment_id, true );
		if ( $file && file_exists( $file ) ) {
			return null;
		}
		$title = get_the_title( $attachment_id );
		return array(
			'type'           => 'missing_media_file',
			'severity'       => 'high',
			/* translators: %s: media title */
			'title'          => sprintf( __( 'Media library file is missing: “%s”', 'sitepulse-health-monitor' ), '' !== $title ? $title : '#' . $attachment_id ),
			'description'    => __( 'This media item exists in the Media Library, but its image file is not on the server. Anywhere the image is used, visitors see a broken image.', 'sitepulse-health-monitor' ),
			'recommendation' => __( 'Open the media item and upload the image again (or restore it from a backup). If the media item is no longer needed, delete it manually from the Media Library.', 'sitepulse-health-monitor' ),
			'affected_url'   => $url,
			'object_type'    => 'attachment',
			'object_id'      => $attachment_id,
			'details'        => array(
				'attachment_id'   => $attachment_id,
				'attachment_edit' => (string) get_edit_post_link( $attachment_id, 'raw' ),
				'file'            => $file ? wp_basename( $file ) : '',
			),
		);
	}

	/**
	 * Local file path for an uploads URL, or null if the URL is not in the uploads directory.
	 *
	 * @param string $url Image URL.
	 * @return string|null
	 */
	private function upload_path_for_url( string $url ): ?string {
		$uploads = wp_get_upload_dir();
		if ( ! empty( $uploads['error'] ) ) {
			return null;
		}
		$base = preg_replace( '#^https?:#i', '', untrailingslashit( (string) $uploads['baseurl'] ) );
		$url  = preg_replace( '#^https?:#i', '', (string) strtok( $url, '?' ) );
		if ( 0 !== stripos( (string) $url, $base . '/' ) ) {
			return null;
		}
		$relative = rawurldecode( substr( (string) $url, strlen( (string) $base ) + 1 ) );
		if ( '' === $relative || false !== strpos( $relative, '..' ) || false !== strpos( $relative, "\0" ) ) {
			return null;
		}
		return trailingslashit( (string) $uploads['basedir'] ) . $relative;
	}

	/**
	 * Analyse a post's images and featured image.
	 *
	 * @param \WP_Post                       $post    Post.
	 * @param array<string,array<int,mixed>> $parsed  Parsed content.
	 * @param int                            $scan_id Scan id.
	 * @param bool                           $dry     Dry run.
	 * @return array<int,array<string,mixed>>
	 */
	public function analyze_post( \WP_Post $post, array $parsed, int $scan_id, bool $dry = false ): array {
		$findings = array();
		$seen     = array();
		$post_id  = (int) $post->ID;
		$common   = array(
			'object_type' => 'post',
			'object_id'   => $post_id,
		);
		$source   = array(
			'source_title' => get_the_title( $post ),
			'source_edit'  => $this->edit_link( $post_id ),
			'source_url'   => (string) get_permalink( $post ),
		);
		$title    = get_the_title( $post );

		foreach ( $parsed['images'] as $image ) {
			$url = (string) $image['url'];

			// Alt text (each image once per post).
			if ( Settings::get( 'check_alt_text' ) && ! $image['decorative'] && ! isset( $seen[ 'alt:' . $url ] ) ) {
				$seen[ 'alt:' . $url ] = true;
				if ( ! $image['alt_present'] ) {
					$findings[] = array_merge(
						$common,
						array(
							'type'           => 'missing_alt',
							'severity'       => 'low',
							/* translators: %s: post title */
							'title'          => sprintf( __( 'Image without alt text in “%s”', 'sitepulse-health-monitor' ), $title ),
							'description'    => __( 'The image has no alt attribute. Screen reader users get no description, and search engines cannot understand the image.', 'sitepulse-health-monitor' ),
							'recommendation' => $image['attachment_id']
								? __( 'Edit the post, select the image and fill in “Alternative text”. You can also set default alt text on the media item.', 'sitepulse-health-monitor' )
								: __( 'Edit the post, select the image and fill in “Alternative text” describing what the image shows.', 'sitepulse-health-monitor' ),
							'affected_url'   => $url,
							'details'        => array_merge( $source, $this->attachment_details( (int) $image['attachment_id'] ) ),
						)
					);
				} elseif ( '' === $image['alt'] ) {
					$findings[] = array_merge(
						$common,
						array(
							'type'           => 'empty_alt',
							'severity'       => 'info',
							/* translators: %s: post title */
							'title'          => sprintf( __( 'Image with empty alt text in “%s”', 'sitepulse-health-monitor' ), $title ),
							'description'    => __( 'The image has an empty alt attribute (alt=""). That is correct for purely decorative images, but informative images need a description.', 'sitepulse-health-monitor' ),
							'recommendation' => __( 'If the image conveys information, edit the post and add alternative text. If it is decorative, no change is needed and you can ignore this issue.', 'sitepulse-health-monitor' ),
							'affected_url'   => $url,
							'details'        => array_merge( $source, $this->attachment_details( (int) $image['attachment_id'] ) ),
						)
					);
				}
			}

			if ( isset( $seen[ $url ] ) ) {
				continue;
			}
			$seen[ $url ] = true;

			if ( $image['malformed'] ) {
				$findings[] = array_merge(
					$common,
					array(
						'type'           => 'malformed_image_url',
						'severity'       => 'medium',
						/* translators: %s: post title */
						'title'          => sprintf( __( 'Malformed image address in “%s”', 'sitepulse-health-monitor' ), $title ),
						'description'    => __( 'The image source is not a valid web address, so the image cannot be displayed.', 'sitepulse-health-monitor' ),
						'recommendation' => __( 'Edit the post and replace the image using the Media Library.', 'sitepulse-health-monitor' ),
						'affected_url'   => $url,
						'details'        => $source,
					)
				);
				continue;
			}

			// Reference to a deleted media item (wp-image-ID class).
			$attachment_id = (int) $image['attachment_id'];
			if ( $attachment_id && ! get_post( $attachment_id ) ) {
				$findings[] = array_merge(
					$common,
					array(
						'type'           => 'deleted_attachment',
						'severity'       => 'medium',
						/* translators: %s: post title */
						'title'          => sprintf( __( 'Image refers to a deleted media item in “%s”', 'sitepulse-health-monitor' ), $title ),
						/* translators: %d: attachment id */
						'description'    => sprintf( __( 'The image block references media item #%d, which no longer exists in the Media Library. The image may still display if its file exists, but it can no longer be managed or resized by WordPress.', 'sitepulse-health-monitor' ), $attachment_id ),
						'recommendation' => __( 'Edit the post and replace the image with one from the Media Library.', 'sitepulse-health-monitor' ),
						'affected_url'   => $url,
						'object_ref'     => 'attachment:' . $attachment_id,
						'details'        => array_merge( $source, array( 'attachment_id' => $attachment_id ) ),
					)
				);
			}

			// Images in the uploads folder are verified on disk: fast, accurate, no HTTP request.
			$path = $image['internal'] ? $this->upload_path_for_url( $url ) : null;
			if ( null !== $path ) {
				if ( ! file_exists( $path ) ) {
					$findings[] = array_merge(
						$common,
						array(
							'type'           => 'missing_image_file',
							'severity'       => 'high',
							/* translators: %s: post title */
							'title'          => sprintf( __( 'Missing image file in “%s”', 'sitepulse-health-monitor' ), $title ),
							'description'    => __( 'The image points to a file in your uploads folder that does not exist. Visitors see a broken image.', 'sitepulse-health-monitor' ),
							'recommendation' => __( 'Edit the post and re-insert the image from the Media Library, or upload the missing file again.', 'sitepulse-health-monitor' ),
							'affected_url'   => $url,
							'details'        => array_merge( $source, $this->attachment_details( $attachment_id ), array( 'file' => wp_basename( $path ) ) ),
						)
					);
				}
				continue;
			}

			if ( ! $dry ) {
				$this->queue_url( $image, $post_id, (string) $image['alt'], $scan_id );
			}
		}

		$featured = $this->featured_image_finding( $post, $source );
		if ( $featured ) {
			$findings[] = $featured;
		}
		return $findings;
	}

	/**
	 * Featured image checks.
	 *
	 * @param \WP_Post             $post   Post.
	 * @param array<string,string> $source Source details.
	 * @return array<string,mixed>|null
	 */
	private function featured_image_finding( \WP_Post $post, array $source ): ?array {
		$thumb_id = (int) get_post_meta( (int) $post->ID, '_thumbnail_id', true );
		$title    = get_the_title( $post );
		$base     = array(
			'object_type' => 'post',
			'object_id'   => (int) $post->ID,
			'object_ref'  => 'featured',
		);

		if ( $thumb_id ) {
			$attachment = get_post( $thumb_id );
			if ( ! $attachment || 'attachment' !== $attachment->post_type ) {
				return array_merge(
					$base,
					array(
						'type'           => 'featured_image_deleted',
						'severity'       => 'medium',
						/* translators: %s: post title */
						'title'          => sprintf( __( 'Featured image was deleted: “%s”', 'sitepulse-health-monitor' ), $title ),
						'description'    => __( 'The post’s featured image refers to a media item that no longer exists. Themes and social sharing previews will show no image.', 'sitepulse-health-monitor' ),
						'recommendation' => __( 'Edit the post and choose a new featured image.', 'sitepulse-health-monitor' ),
						'details'        => array_merge( $source, array( 'attachment_id' => $thumb_id ) ),
					)
				);
			}
			$url = (string) wp_get_attachment_url( $thumb_id );
			if ( null !== $this->upload_path_for_url( $url ) ) {
				$file = get_attached_file( $thumb_id, true );
				if ( ! $file || ! file_exists( $file ) ) {
					return array_merge(
						$base,
						array(
							'type'           => 'featured_image_missing_file',
							'severity'       => 'high',
							/* translators: %s: post title */
							'title'          => sprintf( __( 'Featured image file is missing: “%s”', 'sitepulse-health-monitor' ), $title ),
							'description'    => __( 'The featured image exists in the Media Library but its file is missing on the server.', 'sitepulse-health-monitor' ),
							'recommendation' => __( 'Re-upload the image to the media item or choose a different featured image.', 'sitepulse-health-monitor' ),
							'affected_url'   => $url,
							'details'        => array_merge( $source, $this->attachment_details( $thumb_id ) ),
						)
					);
				}
			}
			return null;
		}

		$required = (array) Settings::get( 'featured_image_post_types' );
		if ( in_array( $post->post_type, $required, true ) && post_type_supports( $post->post_type, 'thumbnail' ) ) {
			return array_merge(
				$base,
				array(
					'type'           => 'missing_featured_image',
					'severity'       => 'low',
					/* translators: %s: post title */
					'title'          => sprintf( __( 'No featured image: “%s”', 'sitepulse-health-monitor' ), $title ),
					'description'    => __( 'This post has no featured image. Many themes, archive pages and social sharing previews rely on it.', 'sitepulse-health-monitor' ),
					'recommendation' => __( 'Edit the post and set a featured image in the post settings sidebar.', 'sitepulse-health-monitor' ),
					'details'        => $source,
				)
			);
		}
		return null;
	}

	/**
	 * Details about an attachment, if one is known.
	 *
	 * @param int $attachment_id Attachment id.
	 * @return array<string,mixed>
	 */
	private function attachment_details( int $attachment_id ): array {
		if ( ! $attachment_id || ! get_post( $attachment_id ) ) {
			return array();
		}
		return array(
			'attachment_id'    => $attachment_id,
			'attachment_title' => get_the_title( $attachment_id ),
			'attachment_edit'  => (string) get_edit_post_link( $attachment_id, 'raw' ),
		);
	}

	/**
	 * Finding for a checked image URL (external images, or internal images outside uploads).
	 *
	 * @param object $url_row URL row.
	 * @param object $ref     Reference.
	 * @return array<string,mixed>|null
	 */
	protected function finding_for_url( object $url_row, object $ref ): ?array {
		$title    = get_the_title( (int) $ref->post_id );
		$base     = $this->url_finding_base( $url_row, $ref );
		$outcome  = $this->outcome_text( $url_row );
		$internal = (bool) $url_row->is_internal;

		// A "successful" response that is a web page (often a soft 404 or login page) is not an image.
		$html = in_array( $url_row->state, array( Http_Checker::OK, Http_Checker::REDIRECT ), true ) && 0 === strpos( (string) $url_row->content_type, 'text/html' );
		if ( $html ) {
			return array_merge(
				$base,
				array(
					'type'           => 'broken_image',
					'severity'       => $internal ? 'high' : 'medium',
					/* translators: %s: post title */
					'title'          => sprintf( __( 'Broken image in “%s”', 'sitepulse-health-monitor' ), $title ),
					'description'    => __( 'The image address returns a web page instead of an image (for example a “page not found” page or a login page), so visitors see a broken image.', 'sitepulse-health-monitor' ),
					'recommendation' => __( 'Edit the post and replace the image, preferably by uploading it to your own Media Library.', 'sitepulse-health-monitor' ),
				)
			);
		}

		switch ( $url_row->state ) {
			case Http_Checker::BROKEN:
			case Http_Checker::MALFORMED:
				return array_merge(
					$base,
					array(
						'type'           => 'broken_image',
						'severity'       => $internal ? 'high' : 'medium',
						/* translators: %s: post title */
						'title'          => sprintf( __( 'Broken image in “%s”', 'sitepulse-health-monitor' ), $title ),
						'description'    => trim( __( 'The image could not be loaded, so visitors see a broken image.', 'sitepulse-health-monitor' ) . ' ' . $outcome ),
						'recommendation' => __( 'Edit the post and replace the image, preferably by uploading it to your own Media Library.', 'sitepulse-health-monitor' ),
					)
				);
			case Http_Checker::TEMPORARY:
				return array_merge(
					$base,
					array(
						'type'           => 'unavailable_image',
						'severity'       => (int) $url_row->fail_count >= 3 ? 'medium' : 'low',
						/* translators: %s: post title */
						'title'          => sprintf( __( 'Image temporarily unavailable in “%s”', 'sitepulse-health-monitor' ), $title ),
						'description'    => trim( __( 'The image host did not respond correctly. This may be temporary.', 'sitepulse-health-monitor' ) . ' ' . $outcome ),
						'recommendation' => __( 'Check again later. If the image keeps failing, upload it to your own Media Library.', 'sitepulse-health-monitor' ),
					)
				);
			case Http_Checker::BLOCKED:
				return array_merge(
					$base,
					array(
						'type'           => 'inconclusive_image',
						'severity'       => 'info',
						/* translators: %s: post title */
						'title'          => sprintf( __( 'Image could not be verified in “%s”', 'sitepulse-health-monitor' ), $title ),
						'description'    => trim( __( 'The image host refused automated checks. The image may still display for visitors.', 'sitepulse-health-monitor' ) . ' ' . $outcome ),
						'recommendation' => __( 'View the post to confirm the image displays. Hosting images on your own site avoids depending on other servers.', 'sitepulse-health-monitor' ),
					)
				);
			case Http_Checker::UNSAFE:
				return array_merge(
					$base,
					array(
						'type'           => 'private_image',
						'severity'       => 'medium',
						/* translators: %s: post title */
						'title'          => sprintf( __( 'Image loaded from a private or local address in “%s”', 'sitepulse-health-monitor' ), $title ),
						'description'    => __( 'The image points to a local network or reserved address that visitors cannot reach (often left over from a staging site).', 'sitepulse-health-monitor' ),
						'recommendation' => __( 'Re-insert the image from your Media Library.', 'sitepulse-health-monitor' ),
					)
				);
		}
		return null; // OK and redirects are fine for images.
	}

	/**
	 * Recheck: media library issues are verified directly; others via the post.
	 *
	 * @param object $issue Issue.
	 * @return bool|null
	 */
	public function recheck( object $issue ): ?bool {
		if ( 'attachment' === $issue->object_type ) {
			$finding = get_post( (int) $issue->object_id ) ? $this->attachment_finding( (int) $issue->object_id ) : null;
			if ( $finding && Issues::fingerprint( $this->get_id(), $finding ) === $issue->fingerprint ) {
				Issues::report( 0, $this->get_id(), $finding );
				return true;
			}
			return false;
		}
		return parent::recheck( $issue );
	}
}
