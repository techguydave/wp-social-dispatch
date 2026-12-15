<?php
/**
 * Remembers for a short while that an event was changed in WordPress.
 *
 * @package SocialDispatch
 * @since   2.0.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Events;

/**
 * The mark a saved event leaves for the screen that opens next.
 *
 * An event's date, time and place reach its platforms by themselves, but
 * wording written for one account does not follow the event. The person who
 * just changed the event has to be told so once, on the screen they land on
 * after saving. That screen is drawn by a later request, so the change is
 * noted here for a few minutes: a time, and nothing about the event itself.
 *
 * @since 2.0.0
 */
final class RecentChange {

	/**
	 * Seconds a change is remembered: long enough for a slow save and reload, short enough that the reminder belongs to that save.
	 *
	 * @since 2.0.0
	 * @var int
	 */
	public const KEEP = 300;

	/**
	 * The transient that holds an event's mark.
	 *
	 * @since 2.0.0
	 *
	 * @param int $post_id The event post.
	 * @return string The key.
	 */
	private static function key( int $post_id ): string {
		return 'socdis_event_changed_' . $post_id;
	}

	/**
	 * Notes that an event was changed.
	 *
	 * @since 2.0.0
	 *
	 * @param int $post_id The event post.
	 * @param int $now     The current Unix time.
	 * @return void
	 */
	public static function note( int $post_id, int $now ): void {
		set_transient( self::key( $post_id ), $now, self::KEEP );
	}

	/**
	 * When an event was last changed, if that was a moment ago.
	 *
	 * @since 2.0.0
	 *
	 * @param int $post_id The event post.
	 * @return int The Unix time of the change; 0 when none is remembered.
	 */
	public static function at( int $post_id ): int {
		$stored = get_transient( self::key( $post_id ) );
		return is_numeric( $stored ) ? absint( $stored ) : 0;
	}
}
