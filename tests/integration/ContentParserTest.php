<?php
/**
 * Link and image extraction.
 *
 * @package HealthWarden\Tests
 */

namespace HealthWarden\Tests;

use HealthWarden\Content_Parser;
use HealthWarden\Settings;

/**
 * @covers \HealthWarden\Content_Parser
 */
class ContentParserTest extends TestCase {

	public function test_extracts_links_with_anchor_text_and_resolves_relative_urls(): void {
		$html   = '<p><a href="https://example.com/a">Example <b>A</b></a> <a href="/about/">About</a> <a href="../up">Up</a> <a href="//cdn.example.com/x.js#frag">CDN</a></p>';
		$parsed = Content_Parser::parse( $html, 'http://healthwarden.test/blog/post/' );
		$urls   = wp_list_pluck( $parsed['links'], 'url' );
		$this->assertSame( array( 'https://example.com/a', 'http://healthwarden.test/about/', 'http://healthwarden.test/blog/up', 'http://cdn.example.com/x.js' ), $urls );
		$this->assertSame( 'Example A', $parsed['links'][0]['text'] );
		$this->assertTrue( $parsed['links'][1]['internal'] );
		$this->assertFalse( $parsed['links'][0]['internal'] );
	}

	public function test_ignores_non_http_schemes_and_fragments(): void {
		$html   = '<a href="mailto:a@b.c">m</a><a href="tel:123">t</a><a href="#top">#</a><a href="javascript:void(0)">j</a><a href="data:text/html,hi">d</a><a>no href</a><a href="">empty</a><a href="[shortcode]">sc</a>';
		$parsed = Content_Parser::parse( $html, 'http://healthwarden.test/' );
		$this->assertSame( array(), $parsed['links'] );
	}

	public function test_detects_malformed_urls(): void {
		$html   = '<a href="htp://typo.example.com">1</a><a href="http:/missing-slash.com">2</a><a href="http://exa mple..com/">3</a>';
		$parsed = Content_Parser::parse( $html, 'http://healthwarden.test/' );
		$this->assertCount( 3, $parsed['links'] );
		foreach ( $parsed['links'] as $link ) {
			$this->assertTrue( $link['malformed'], $link['raw'] );
		}
	}

	public function test_decodes_entities_and_encodes_spaces(): void {
		$parsed = Content_Parser::parse( '<a href="https://example.com/a?x=1&amp;y=2">x</a><a href="https://example.com/my file.pdf">f</a>', 'http://healthwarden.test/' );
		$this->assertSame( 'https://example.com/a?x=1&y=2', $parsed['links'][0]['url'] );
		$this->assertSame( 'https://example.com/my%20file.pdf', $parsed['links'][1]['url'] );
	}

	public function test_extracts_images_with_alt_state_and_attachment_id(): void {
		$html   = '<img src="/wp-content/uploads/a.jpg" alt="A cat" class="wp-image-42"><img src="b.png"><img src="c.png" alt=""><img src="d.png" role="presentation"><img alt="no src">';
		$parsed = Content_Parser::parse( $html, 'http://healthwarden.test/post/' );
		$this->assertCount( 4, $parsed['images'] );
		$this->assertSame( 42, $parsed['images'][0]['attachment_id'] );
		$this->assertTrue( $parsed['images'][0]['alt_present'] );
		$this->assertFalse( $parsed['images'][1]['alt_present'] );
		$this->assertTrue( $parsed['images'][2]['alt_present'] );
		$this->assertSame( '', $parsed['images'][2]['alt'] );
		$this->assertTrue( $parsed['images'][3]['decorative'] );
	}

	public function test_exclusion_patterns(): void {
		Settings::update( array( 'excluded_urls' => "linkedin.com\nhttps://example.com/private/*" ) );
		$this->assertTrue( Content_Parser::is_excluded( 'https://www.linkedin.com/in/someone' ) );
		$this->assertTrue( Content_Parser::is_excluded( 'https://example.com/private/doc' ) );
		$this->assertFalse( Content_Parser::is_excluded( 'https://example.com/public/doc' ) );
	}

	public function test_handles_large_and_broken_markup(): void {
		$html   = str_repeat( '<p><a href="https://example.com/x">x</a> <img src="i.png"', 2000 ) . '<a href="https://example.com/end"';
		$parsed = Content_Parser::parse( $html, 'http://healthwarden.test/' );
		$this->assertNotEmpty( $parsed['links'] );
	}
}
