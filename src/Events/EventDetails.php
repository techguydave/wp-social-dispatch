<?php
/**
 * An event as an events plugin describes it.
 *
 * @package SocialDispatch
 * @since   2.0.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Events;

/**
 * What a WordPress events plugin knows about one event post.
 *
 * The title, the image and the link are the post's own and are read as for
 * any shared post; this holds the rest.
 *
 * @since 2.0.0
 */
final class EventDetails {

	/**
	 * Builds the details.
	 *
	 * @since 2.0.0
	 *
	 * @param string                 $source      Slug of the source that read the event.
	 * @param string                 $description The event's description, as plain text.
	 * @param string                 $timezone    The event's time zone as an IANA name, such as "Europe/Dublin"; "UTC" when the plugin stores none.
	 * @param bool                   $all_day     Whether the event lasts the whole day.
	 * @param string                 $location    Where it happens, on one line; empty when unknown.
	 * @param float|null             $lat         Latitude of the place, when known.
	 * @param float|null             $lng         Longitude of the place, when known.
	 * @param bool                   $series      Whether the event repeats.
	 * @param array<string, mixed>   $rule        For a series, what defines it apart from its dates (how often, time of day, length). Part of what is approved.
	 * @param array<int, Occurrence> $occurrences For a series, the dates that have not started yet, earliest first. Otherwise the event's one date, past or not.
	 */
	public function __construct(
		public readonly string $source,
		public readonly string $description,
		public readonly string $timezone,
		public readonly bool $all_day,
		public readonly string $location,
		public readonly ?float $lat,
		public readonly ?float $lng,
		public readonly bool $series,
		public readonly array $rule,
		public readonly array $occurrences,
	) {
	}

	/**
	 * The dates an account keeps live.
	 *
	 * @since 2.0.0
	 *
	 * @param int $window How many dates of a series are kept live at once.
	 * @return list<Occurrence> The one date of a single event; the next dates of a series.
	 */
	public function window( int $window ): array {
		return array_values( $this->series ? array_slice( $this->occurrences, 0, max( 1, $window ) ) : $this->occurrences );
	}

	/**
	 * Finds a date by its key.
	 *
	 * @since 2.0.0
	 *
	 * @param string $key The key.
	 * @return Occurrence|null The date, or null when the event no longer has it.
	 */
	public function occurrence( string $key ): ?Occurrence {
		foreach ( $this->occurrences as $occurrence ) {
			if ( $occurrence->key === $key ) {
				return $occurrence;
			}
		}
		return null;
	}

	/**
	 * Turns a post's content into a plain-text description.
	 *
	 * @since 2.0.0
	 *
	 * @param \WP_Post $post The event post.
	 * @return string Its excerpt when it has one; otherwise its content without blocks, shortcodes or tags.
	 */
	public static function describe( \WP_Post $post ): string {
		$text = '' !== trim( $post->post_excerpt ) ? $post->post_excerpt : $post->post_content;
		$text = wp_strip_all_tags( strip_shortcodes( excerpt_remove_blocks( $text ) ) );
		// Paragraphs stay apart; runs of other white space become one space.
		$text = (string) preg_replace( '/[ \t\x{00A0}]+/u', ' ', html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		$text = (string) preg_replace( '/ ?\R ?/u', "\n", $text );
		return trim( (string) preg_replace( '/\n{3,}/', "\n\n", $text ) );
	}

	/**
	 * Reads a time zone as an events plugin stores it.
	 *
	 * @since 2.0.0
	 *
	 * @param mixed $stored An IANA name, or an offset written as "UTC+2" or "UTC-5.5".
	 * @return \DateTimeZone The zone; the site's own when the value is empty or not a zone.
	 */
	public static function timezone( mixed $stored ): \DateTimeZone {
		$stored = is_string( $stored ) ? trim( $stored ) : '';
		if ( 1 === preg_match( '/\AUTC([+-])(\d{1,2})(?:\.(\d{1,2}))?\z/', $stored, $match ) ) {
			// Offsets are stored as decimal hours; PHP wants hours and minutes.
			$minutes = isset( $match[3] ) ? (int) round( 60 * (float) ( '0.' . $match[3] ) ) : 0;
			$stored  = sprintf( '%s%02d:%02d', $match[1], min( 14, (int) $match[2] ), min( 59, $minutes ) );
		}
		if ( '' !== $stored ) {
			try {
				return new \DateTimeZone( $stored );
			} catch ( \Exception $e ) {
				// Not a zone PHP knows: the site's zone is the best guess left.
				unset( $e );
			}
		}
		return wp_timezone();
	}
}
