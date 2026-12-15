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

		// An image the author asked to convert or crop that could not be prepared is sent as nothing at all.
		foreach ( $content->problems as $problem ) {
			$problems[] = $problem;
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

		if ( null !== $content->embed ) {
			foreach ( self::embed_problems( $content->embed, $caps ) as $problem ) {
				$problems[] = $problem;
			}
		}
		return $problems;
	}

	/**
	 * Checks an event against a platform's rules.
	 *
	 * @since 1.6.0
	 *
	 * @param Content      $content The content.
	 * @param Capabilities $caps    The platform's rules; `text_limit` is the longest event name.
	 * @return list<string> Problems, in user-safe words; empty when the event can be made.
	 */
	public static function event_problems( Content $content, Capabilities $caps ): array {
		$event = $content->event;
		if ( null === $event ) {
			return array( __( 'This account makes events only. Share an event from an events plugin, such as Events Manager or The Events Calendar, with it.', 'social-dispatch' ) );
		}
		$problems = array();
		$name     = TextMeter::characters( trim( $content->text ) );
		if ( 0 === $name ) {
			$problems[] = __( 'The event needs a name.', 'social-dispatch' );
		} elseif ( $name > $caps->text_limit ) {
			/* translators: 1: length of the name, 2: longest name the platform allows. */
			$problems[] = sprintf( __( 'The event name is too long: %1$d of %2$d characters.', 'social-dispatch' ), $name, $caps->text_limit );
		}
		$description = TextMeter::characters( $content->event_description() );
		if ( $caps->event_description > 0 && $description > $caps->event_description ) {
			/* translators: 1: length of the description with its link, 2: longest description the platform allows. */
			$problems[] = sprintf( __( 'The event description, with its link, is too long: %1$d of %2$d characters.', 'social-dispatch' ), $description, $caps->event_description );
		}
		if ( $event->start <= 0 ) {
			$problems[] = $event->series
				? __( 'This repeating event has no dates to come.', 'social-dispatch' )
				: __( 'This event has no date yet.', 'social-dispatch' );
		}
		foreach ( $content->problems as $problem ) {
			$problems[] = $problem;
		}
		foreach ( $content->missing as $id ) {
			/* translators: %d: attachment ID. */
			$problems[] = sprintf( __( 'Media item %d is no longer in the Media Library.', 'social-dispatch' ), $id );
		}
		if ( count( $content->media ) > $caps->max_media || array() !== $content->videos() ) {
			$problems[] = __( 'An event takes one image as its cover, and no video.', 'social-dispatch' );
		}
		foreach ( $content->images() as $item ) {
			$problem = self::media_problem( $item, $caps );
			if ( null !== $problem ) {
				$problems[] = $problem;
			}
		}
		return $problems;
	}

	/**
	 * Checks an embed against Discord's limits (docs/PLATFORM-CAPABILITIES.md).
	 *
	 * @since 1.5.0
	 *
	 * @param Embed        $embed The embed.
	 * @param Capabilities $caps  The platform's limits.
	 * @return list<string> Problems, translated.
	 */
	private static function embed_problems( Embed $embed, Capabilities $caps ): array {
		if ( ! $caps->embeds ) {
			return array( __( 'This platform cannot send an embed.', 'social-dispatch' ) );
		}
		if ( $embed->is_empty() ) {
			return array( __( 'The embed is empty: give it a title, a description, a link or an image.', 'social-dispatch' ) );
		}
		$problems = array();
		// The platform trims spaces at both ends before it counts.
		$title = TextMeter::characters( trim( $embed->title ) );
		if ( $title > Embed::TITLE_LIMIT ) {
			/* translators: 1: length of the title, 2: longest title allowed. */
			$problems[] = sprintf( __( 'The embed title is too long: %1$d of %2$d characters.', 'social-dispatch' ), $title, Embed::TITLE_LIMIT );
		}
		$description = TextMeter::characters( trim( $embed->description ) );
		if ( $description > Embed::DESCRIPTION_LIMIT ) {
			/* translators: 1: length of the description, 2: longest description allowed. */
			$problems[] = sprintf( __( 'The embed description is too long: %1$d of %2$d characters.', 'social-dispatch' ), $description, Embed::DESCRIPTION_LIMIT );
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
		$ratio = $item->is_image() && $item->width > 0 && $item->height > 0 ? $item->width / $item->height : 0.0;
		// Two decimals, as the platforms state their limits, so a 1080 x 1350 image counts as exactly 4:5.
		if ( $ratio > 0 && ( ( $caps->image_ratio_min > 0 && round( $ratio, 2 ) < $caps->image_ratio_min ) || ( $caps->image_ratio_max > 0 && round( $ratio, 2 ) > $caps->image_ratio_max ) ) ) {
			/* translators: 1: file name, 2: narrowest shape as width:height, 3: widest shape as width:height. */
			return sprintf( __( '%1$s has a shape this platform does not take: crop it to between %2$s and %3$s.', 'social-dispatch' ), $name, self::ratio( $caps->image_ratio_min ), self::ratio( $caps->image_ratio_max ) );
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

	/**
	 * Writes an image shape the way people read it.
	 *
	 * @since 1.4.0
	 *
	 * @param float $ratio Width divided by height; 0 for no limit.
	 * @return string Such as "4:5" or "1.91:1"; "any shape" for no limit.
	 */
	private static function ratio( float $ratio ): string {
		if ( $ratio <= 0 ) {
			return __( 'any shape', 'social-dispatch' );
		}
		// A shape with small whole numbers is written as one, such as 4:5; any other as a decimal, such as 1.91:1.
		for ( $height = 1; $height <= 20; $height++ ) {
			$width = $ratio * $height;
			if ( abs( $width - round( $width ) ) < 0.01 ) {
				return (int) round( $width ) . ':' . $height;
			}
		}
		return number_format_i18n( $ratio, 2 ) . ':1';
	}
}
