<?php
/**
 * The checks every platform shares.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Adapters;

/**
 * Checks content against a capability row.
 *
 * Adapters call this from validate() and add what only they know.
 *
 * @since 0.2.0
 */
final class Validator {

	/**
	 * Lists what stops content from being posted.
	 *
	 * @since 0.2.0
	 *
	 * @param Content      $content The content.
	 * @param Capabilities $caps    The platform's limits.
	 * @param string       $text    The text exactly as the adapter will post it.
	 * @return list<string> Problems, translated; empty when there are none.
	 */
	public static function problems( Content $content, Capabilities $caps, string $text ): array {
		$problems = array();
		$length   = TextMeter::length( $text, $caps->text_unit );
		if ( $length > $caps->text_limit ) {
			/* translators: 1: length of the text, 2: longest text the platform allows. */
			$problems[] = sprintf( __( 'The text is too long: %1$d of %2$d characters.', 'social-dispatch' ), $length, $caps->text_limit );
		} elseif ( $caps->text_bytes > 0 && TextMeter::bytes( $text ) > $caps->text_bytes ) {
			$problems[] = __( 'The text is too long for this platform.', 'social-dispatch' );
		}

		foreach ( $content->missing as $id ) {
			/* translators: %d: attachment ID. */
			$problems[] = sprintf( __( 'Media item %d is no longer in the Media Library.', 'social-dispatch' ), $id );
		}

		$videos = count( $content->videos() );
		$images = count( $content->images() );
		if ( $caps->requires_media && array() === $content->media ) {
			$problems[] = __( 'This platform needs an image or a video; it cannot post text alone.', 'social-dispatch' );
		}
		if ( count( $content->media ) > $caps->max_media ) {
			/* translators: %d: number of media items. */
			$problems[] = sprintf( _n( 'This platform takes at most %d media item in a post.', 'This platform takes at most %d media items in a post.', $caps->max_media, 'social-dispatch' ), $caps->max_media );
		}
		if ( $videos > $caps->max_videos ) {
			$problems[] = 0 === $caps->max_videos
				? __( 'Video is not supported on this platform yet.', 'social-dispatch' )
				/* translators: %d: number of videos. */
				: sprintf( _n( 'This platform takes at most %d video in a post.', 'This platform takes at most %d videos in a post.', $caps->max_videos, 'social-dispatch' ), $caps->max_videos );
		}
		if ( $videos > 0 && $images > 0 && ! $caps->mix_media ) {
			$problems[] = __( 'This platform cannot mix images and video in one post.', 'social-dispatch' );
		}

		foreach ( $content->media as $item ) {
			$problem = self::media_problem( $item, $caps );
			if ( null !== $problem ) {
				$problems[] = $problem;
			}
		}
		return $problems;
	}

	/**
	 * Checks one media item.
	 *
	 * @since 0.2.0
	 *
	 * @param Media        $item The item.
	 * @param Capabilities $caps The platform's limits.
	 * @return string|null The problem, or null.
	 */
	private static function media_problem( Media $item, Capabilities $caps ): ?string {
		$name = $item->filename();
		if ( ! $item->is_image() && ! $item->is_video() ) {
			/* translators: %s: file name. */
			return sprintf( __( '%s is not an image or a video.', 'social-dispatch' ), $name );
		}
		$types = $item->is_image() ? $caps->image_types : $caps->video_types;
		$limit = $item->is_image() ? $caps->image_bytes : $caps->video_bytes;
		// A platform with a video limit of zero was already reported above.
		if ( array() !== $types && ! in_array( $item->mime, $types, true ) ) {
			/* translators: 1: file name, 2: list of file types. */
			return sprintf( __( '%1$s is a file type this platform does not take. Use one of: %2$s.', 'social-dispatch' ), $name, implode( ', ', $types ) );
		}
		if ( $limit > 0 && $item->bytes > $limit ) {
			/* translators: 1: file name, 2: file size, 3: size limit. */
			return sprintf( __( '%1$s is too large: %2$s, and the limit is %3$s.', 'social-dispatch' ), $name, size_format( $item->bytes, 1 ), size_format( $limit, 1 ) );
		}
		if ( $caps->alt_limit > 0 && TextMeter::characters( $item->alt ) > $caps->alt_limit ) {
			/* translators: 1: file name, 2: longest alternative text allowed. */
			return sprintf( __( 'The alternative text of %1$s is longer than %2$d characters.', 'social-dispatch' ), $name, $caps->alt_limit );
		}
		if ( $caps->needs_public_media && ! str_starts_with( $item->url, 'https://' ) ) {
			/* translators: %s: file name. */
			return sprintf( __( '%s has no public HTTPS address, which this platform needs to fetch it.', 'social-dispatch' ), $name );
		}
		return null;
	}
}
