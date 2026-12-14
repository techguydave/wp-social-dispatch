<?php
/**
 * Unit tests for Bluesky's link and hashtag marking.
 *
 * @package SocialDispatch\Tests
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Unit\Adapters;

use PHPUnit\Framework\TestCase;
use SocialDispatch\Adapters\Bluesky\Facets;

/**
 * Protects the Bluesky section of docs/PLATFORM-CAPABILITIES.md: links and hashtags only work when marked with UTF-8 byte offsets.
 *
 * @since 0.2.0
 * @covers \SocialDispatch\Adapters\Bluesky\Facets
 */
final class FacetsTest extends TestCase {

	/**
	 * Rule: offsets count UTF-8 bytes, not characters, so text before a link may hold accents and emoji.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_offsets_are_utf8_bytes(): void {
		$text   = 'Café 😀 https://example.org/a';
		$facets = Facets::detect( $text );

		$this->assertCount( 1, $facets );
		$this->assertSame( 11, $facets[0]['index']['byteStart'] );
		$this->assertSame( 32, $facets[0]['index']['byteEnd'] );
		$this->assertSame( 'https://example.org/a', substr( $text, 11, 21 ) );
		$this->assertSame(
			array(
				array(
					'$type' => 'app.bsky.richtext.facet#link',
					'uri'   => 'https://example.org/a',
				),
			),
			$facets[0]['features']
		);
	}

	/**
	 * Rule: punctuation that ends a sentence, and a bracket closing one opened before the link, are not part of the link.
	 *
	 * @since 0.2.0
	 *
	 * @dataProvider links
	 *
	 * @param string $text     The post text.
	 * @param string $expected The address that must be marked.
	 * @return void
	 */
	public function test_trailing_punctuation_is_left_out( string $text, string $expected ): void {
		$facets = Facets::detect( $text );
		$this->assertCount( 1, $facets );
		$this->assertSame( $expected, $facets[0]['features'][0]['uri'] ?? null );
		$this->assertSame( $expected, substr( $text, $facets[0]['index']['byteStart'], $facets[0]['index']['byteEnd'] - $facets[0]['index']['byteStart'] ) );
	}

	/**
	 * Links with awkward endings.
	 *
	 * @since 0.2.0
	 *
	 * @return array<string, array{string, string}> Cases.
	 */
	public static function links(): array {
		return array(
			'full stop'        => array( 'Read https://example.org/a.', 'https://example.org/a' ),
			'comma'            => array( 'See https://example.org/a, then go', 'https://example.org/a' ),
			'question mark'    => array( 'Seen https://example.org/a?', 'https://example.org/a' ),
			'query kept'       => array( 'https://example.org/a?b=1&c=2', 'https://example.org/a?b=1&c=2' ),
			'in brackets'      => array( '(see https://example.org/a)', 'https://example.org/a' ),
			'brackets in path' => array( 'https://example.org/a_(b)', 'https://example.org/a_(b)' ),
			'fragment kept'    => array( 'https://example.org/a#part', 'https://example.org/a#part' ),
			'http'             => array( 'http://example.org/', 'http://example.org/' ),
		);
	}

	/**
	 * Rule: hashtags are marked without the #; numbers, tags inside a link or a word, and over-long tags are not hashtags.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_hashtags(): void {
		$text   = '#News and #café but not #123, a#b, &#39; or https://example.org/#top';
		$facets = Facets::detect( $text );

		$tags = array();
		foreach ( $facets as $facet ) {
			if ( 'app.bsky.richtext.facet#tag' === $facet['features'][0]['$type'] ) {
				$tags[] = $facet['features'][0]['tag'] ?? '';
				$this->assertSame( '#' . ( $facet['features'][0]['tag'] ?? '' ), substr( $text, $facet['index']['byteStart'], $facet['index']['byteEnd'] - $facet['index']['byteStart'] ) );
			}
		}
		$this->assertSame( array( 'News', 'café' ), $tags );
		$this->assertCount( 3, $facets, 'Two tags and the link.' );

		$this->assertCount( 1, Facets::detect( '#' . str_repeat( 'a', 64 ) ) );
		$this->assertSame( array(), Facets::detect( '#' . str_repeat( 'a', 65 ) ) );
	}

	/**
	 * Rule: facets come back in the order they appear, and plain text has none; mentions are never marked (threat 17).
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_order_and_plain_text(): void {
		$facets = Facets::detect( '#one https://example.org/ #two' );
		$this->assertSame( array( 0, 5, 26 ), array_map( static fn ( array $facet ): int => $facet['index']['byteStart'], $facets ) );
		$this->assertSame( array(), Facets::detect( 'Nothing to mark here, @someone.bsky.social.' ) );
		$this->assertSame( array(), Facets::detect( '' ) );
		$this->assertSame( array(), Facets::detect( 'ftp://example.org/ and xhttps://example.org' ) );
	}
}
