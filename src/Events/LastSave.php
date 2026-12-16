<?php
/**
 * Who saved a shared event last, and when.
 *
 * @package SocialDispatch
 * @since   2.0.1
 */

declare( strict_types = 1 );

namespace SocialDispatch\Events;

/**
 * Remembers the last save of an event that has a record.
 *
 * Saving a shared event queues a check that runs a moment later, in the
 * name of whoever saved. In that moment somebody else may save the event
 * too. A check must then not act on what it finds as if its own user had
 * made it: a change by someone who may not update the platform would go out
 * under the rights of someone who may (docs/ARCHITECTURE.md, section 13,
 * threat 7). So every save writes down who made it, and a check acts only
 * when that is still its user.
 *
 * Kept with the event's record as post meta under the plugin's prefix,
 * which only the plugin's code can write (`Records::protect_meta()`). It
 * grants nothing by itself: the right is still asked of the Workflow.
 *
 * @since 2.0.1
 */
final class LastSave {

	/**
	 * The record's meta key that holds the last save.
	 *
	 * @since 2.0.1
	 * @var string
	 */
	public const META = 'socdis_event_saved';

	/**
	 * Writes down a save.
	 *
	 * The earlier note is deleted and a new one added, instead of updated:
	 * WordPress updates whichever row the database takes for the key, and the
	 * database takes a key in other letters for the same, so a row somebody
	 * once planted under a look-alike key would swallow every update.
	 *
	 * @since 2.0.1
	 *
	 * @param int $record  The event's record.
	 * @param int $user_id The user who saved; 0 when nobody was signed in.
	 * @param int $now     The current Unix time.
	 * @return void
	 */
	public static function note( int $record, int $user_id, int $now ): void {
		if ( $record <= 0 ) {
			return;
		}
		$encoded = wp_json_encode(
			array(
				'by' => max( 0, $user_id ),
				'at' => $now,
			)
		);
		delete_post_meta( $record, self::META );
		if ( false !== $encoded ) {
			add_post_meta( $record, self::META, wp_slash( $encoded ) );
		}
	}

	/**
	 * Reads the last save of an event.
	 *
	 * Marked impure for PHPStan, which would otherwise take two calls for
	 * the same record to give the same answer: `note()` changes it in between.
	 *
	 * @since 2.0.1
	 *
	 * @phpstan-impure
	 *
	 * @param int $record The event's record.
	 * @return array{by: int, at: int}|null Who saved (0 when nobody was signed in) and when, as Unix time; null when no save was written down, as for an event last saved before 2.0.1.
	 */
	public static function of( int $record ): ?array {
		$stored  = $record > 0 ? get_post_meta( $record, self::META, true ) : '';
		$decoded = is_string( $stored ) && '' !== $stored ? json_decode( $stored, true ) : null;
		if ( ! is_array( $decoded ) || ! is_int( $decoded['by'] ?? null ) || ! is_int( $decoded['at'] ?? null ) || $decoded['by'] < 0 ) {
			return null;
		}
		return array(
			'by' => $decoded['by'],
			'at' => $decoded['at'],
		);
	}
}
