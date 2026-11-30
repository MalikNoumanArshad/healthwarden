<?php
/**
 * Missing image detection.
 *
 * @package HealthWarden\Tests
 */

namespace HealthWarden\Tests;

use HealthWarden\Settings;

/**
 * @covers \HealthWarden\Scanners\Image_Scanner
 */
class ImageScannerTest extends TestCase {

	/**
	 * Files created in uploads.
	 *
	 * @var string[]
	 */
	private array $files = array();

	protected function tearDown(): void {
		foreach ( $this->files as $file ) {
			if ( file_exists( $file ) ) {
				unlink( $file );
			}
		}
		parent::tearDown();
	}

	/**
	 * Create an image file in uploads and return its URL.
	 *
	 * @param string $name File name.
	 * @return array{url:string,path:string}
	 */
	private function upload_file( string $name ): array {
		$uploads = wp_get_upload_dir();
		wp_mkdir_p( $uploads['path'] );
		$path = $uploads['path'] . '/' . $name;
		file_put_contents( $path, 'GIF89a' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$this->files[] = $path;
		return array(
			'url'  => $uploads['url'] . '/' . $name,
			'path' => $path,
		);
	}

	/**
	 * Create an attachment for a file.
	 *
	 * @param string $path File path.
	 * @return int
	 */
	private function attachment( string $path ): int {
		$id            = wp_insert_attachment(
			array(
				'post_mime_type' => 'image/gif',
				'post_title'     => 'Pic',
				'post_status'    => 'inherit',
			),
			$path
		);
		$this->posts[] = $id;
		return $id;
	}

	public function test_missing_upload_file_is_detected_on_disk_without_http(): void {
		$uploads = wp_get_upload_dir();
		$this->create_post( '<img src="' . $uploads['baseurl'] . '/2001/01/missing.jpg" alt="x">' );
		$this->run_scan( array( 'images' ) );
		$issues = $this->issues_by_type( 'images' );
		$this->assertSame( 'high', $issues['missing_image_file'][0]->severity );
		$this->assertSame( array(), $this->requests, 'Upload files are checked on disk.' );
	}

	public function test_existing_upload_file_passes(): void {
		$file = $this->upload_file( 'sp-ok.gif' );
		$this->create_post( '<img src="' . $file['url'] . '" alt="ok">' );
		$this->run_scan( array( 'images' ) );
		$this->assertArrayNotHasKey( 'missing_image_file', $this->issues_by_type( 'images' ) );
	}

	public function test_alt_text_checks(): void {
		$file = $this->upload_file( 'sp-alt.gif' );
		$this->create_post( '<img src="' . $file['url'] . '"><img src="' . $file['url'] . '?v=2" alt=""><img src="' . $file['url'] . '?v=3" alt="" role="presentation">' );
		$this->run_scan( array( 'images' ) );
		$issues = $this->issues_by_type( 'images' );
		$this->assertCount( 1, $issues['missing_alt'] );
		$this->assertSame( 'low', $issues['missing_alt'][0]->severity );
		$this->assertCount( 1, $issues['empty_alt'], 'Decorative images are not reported.' );
		$this->assertSame( 'info', $issues['empty_alt'][0]->severity, 'Empty alt can be correct; it does not affect the score.' );

		Settings::update( array( 'check_alt_text' => false ) );
		$this->run_scan( array( 'images' ) );
		$this->assertArrayNotHasKey( 'missing_alt', $this->issues_by_type( 'images' ) );
	}

	public function test_reference_to_deleted_attachment(): void {
		$file = $this->upload_file( 'sp-del.gif' );
		$this->create_post( '<img class="wp-image-99999999" src="' . $file['url'] . '" alt="x">' );
		$this->run_scan( array( 'images' ) );
		$this->assertCount( 1, $this->issues_by_type( 'images' )['deleted_attachment'] );
	}

	public function test_media_library_item_with_missing_file(): void {
		$file = $this->upload_file( 'sp-lib.gif' );
		$id   = $this->attachment( $file['path'] );
		unlink( $file['path'] );
		$this->run_scan( array( 'images' ) );
		$issues = $this->issues_by_type( 'images' );
		$this->assertSame( $id, (int) $issues['missing_media_file'][0]->object_id );
		$this->assertSame( 'attachment', $issues['missing_media_file'][0]->object_type );
		$this->assertTrue( file_exists( get_attached_file( $id ) ) === false, 'Nothing was recreated or modified.' );
		$this->assertNotNull( get_post( $id ), 'The media item was not deleted.' );
	}

	public function test_featured_image_checks(): void {
		Settings::update( array( 'featured_image_post_types' => array( 'post' ) ) );
		$without = $this->create_post( 'No thumbnail' );
		$broken  = $this->create_post( 'Deleted thumbnail' );
		update_post_meta( $broken, '_thumbnail_id', 99999998 );
		$this->run_scan( array( 'images' ) );
		$issues = $this->issues_by_type( 'images' );
		$this->assertSame( $without, (int) $issues['missing_featured_image'][0]->object_id );
		$this->assertSame( $broken, (int) $issues['featured_image_deleted'][0]->object_id );
	}

	public function test_external_images_including_soft_404(): void {
		$this->routes['https://cdn.example.com/a.png'] = $this->response( 200, array( 'content-type' => 'image/png' ) );
		$this->routes['https://cdn.example.com/b.png'] = $this->response( 404 );
		$this->routes['https://cdn.example.com/c.png'] = $this->response( 302, array( 'location' => 'https://cdn.example.com/not-found-page' ) );
		$this->routes['https://cdn.example.com/not-found-page'] = $this->response( 200 );
		$this->create_post( '<img src="https://cdn.example.com/a.png" alt="a"><img src="https://cdn.example.com/b.png" alt="b"><img src="https://cdn.example.com/c.png" alt="c">' );
		$this->run_scan( array( 'images' ) );
		$broken = $this->issues_by_type( 'images' )['broken_image'];
		$this->assertEqualsCanonicalizing( array( 'https://cdn.example.com/b.png', 'https://cdn.example.com/c.png' ), wp_list_pluck( $broken, 'affected_url' ) );
	}
}
