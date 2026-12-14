<?php
/**
 * Rich-text facets for Bluesky posts.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Adapters\Bluesky;

/**
 * Finds the links and hashtags in a post's text.
 *
 * Bluesky does not parse text: a link is only clickable when the post says
 * which bytes are a link. Positions are UTF-8 byte offsets
 * (docs/PLATFORM-CAPABILITIES.md, "Bluesky"). Pure functions, covered by the
 * unit suite.
 *
 * @since 0.2.0
 */
final class Facets {

	/**
	 * Longest hashtag Bluesky accepts, in characters, without the "#".
	 *
	 * @since 0.2.0
	 * @var int
	 */
	private const TAG_LENGTH = 64;

	/**
	 * Lists the facets of a text.
	 *
	 * @since 0.2.0
	 *
	 * @param string $text The post text, UTF-8.
	 * @return list<array{index: array{byteStart: int, byteEnd: int}, features: list<array<string, string>>}> Facets in the order they occur.
	 */
	public static function detect( string $text ): array {
		$facets = array();

		// PREG_OFFSET_CAPTURE reports byte offsets, which is what Bluesky wants.
		if ( preg_match_all( '~(?<![\w/.@-])https?://[^\s<>"\x{00A0}]+~u', $text, $links, PREG_OFFSET_CAPTURE ) ) {
			foreach ( $links[0] as $match ) {
				// Punctuation that ends a sentence is not part of the address, nor is a bracket that closes one opened before it.
				$url = rtrim( $match[0], '.,;:!?\'"' );
				if ( str_ends_with( $url, ')' ) && substr_count( $url, '(' ) < substr_count( $url, ')' ) ) {
					$url = substr( $url, 0, -1 );
				}
				$facets[] = self::facet( $match[1], strlen( $url ), 'app.bsky.richtext.facet#link', 'uri', $url );
			}
		}

		if ( preg_match_all( '/(?<![\p{L}\p{N}_&\/#])#([\p{L}\p{N}_]+)/u', $text, $tags, PREG_OFFSET_CAPTURE ) ) {
			foreach ( $tags[1] as $index => $match ) {
				$tag   = $match[0];
				$start = $tags[0][ $index ][1];
				// A tag made only of digits is a number, not a hashtag; one inside a link is part of the link.
				if ( 1 === preg_match( '/^\d+$/', $tag ) || mb_strlen( $tag, 'UTF-8' ) > self::TAG_LENGTH || self::inside( $start, $facets ) ) {
					continue;
				}
				$facets[] = self::facet( $start, strlen( $tag ) + 1, 'app.bsky.richtext.facet#tag', 'tag', $tag );
			}
		}

		usort( $facets, static fn ( array $a, array $b ): int => $a['index']['byteStart'] <=> $b['index']['byteStart'] );
		return $facets;
	}

	/**
	 * Builds one facet.
	 *
	 * @since 0.2.0
	 *
	 * @param int    $start  Byte offset where it starts.
	 * @param int    $length Its length in bytes.
	 * @param string $type   The feature's lexicon type.
	 * @param string $key    The feature's value key.
	 * @param string $value  The link or tag.
	 * @return array{index: array{byteStart: int, byteEnd: int}, features: list<array<string, string>>} The facet.
	 */
	private static function facet( int $start, int $length, string $type, string $key, string $value ): array {
		return array(
			'index'    => array(
				'byteStart' => $start,
				'byteEnd'   => $start + $length,
			),
			'features' => array(
				array(
					'$type' => $type,
					$key    => $value,
				),
			),
		);
	}

	/**
	 * Whether a byte offset falls inside a facet already found.
	 *
	 * @since 0.2.0
	 *
	 * @param int                                                                            $offset Byte offset.
	 * @param array<int, array{index: array{byteStart: int, byteEnd: int}, features: mixed}> $facets The facets.
	 * @return bool True when it does.
	 */
	private static function inside( int $offset, array $facets ): bool {
		foreach ( $facets as $facet ) {
			if ( $offset >= $facet['index']['byteStart'] && $offset < $facet['index']['byteEnd'] ) {
				return true;
			}
		}
		return false;
	}
}
