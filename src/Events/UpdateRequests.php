<?php
/**
 * The updates of live events that wait for someone who may make them.
 *
 * @package SocialDispatch
 * @since   2.0.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Events;

use SocialDispatch\Database\Schema;
use SocialDispatch\Targets\Target;

/**
 * Remembers who asked for a live event to be brought up to date.
 *
 * Changing a live event on its platform takes the Manage right on the
 * account. Someone without it may still change the event in WordPress; that
 * change then waits, as a request, for a person who holds Manage to approve
 * it by sending the update. The request is kept with the event's record
 * (post meta, JSON, one entry per target) so the screens can say that an
 * update waits and for whom, and so the same people are not told twice.
 * It grants nothing: the update itself is still the Workflow's edit, checked
 * there against the person who presses the button.
 *
 * @since 2.0.0
 */
final class UpdateRequests {

	/**
	 * The record's meta key that holds its requests.
	 *
	 * @since 2.0.0
	 * @var string
	 */
	public const META = 'socdis_event_review';

	/**
	 * Reads a record's requests.
	 *
	 * @since 2.0.0
	 *
	 * @param int $record The event's record.
	 * @return array<int, array{by: int, at: int}> The requests, by target ID.
	 */
	private static function all( int $record ): array {
		$stored  = get_post_meta( $record, self::META, true );
		$decoded = is_string( $stored ) && '' !== $stored ? json_decode( $stored, true ) : null;
		$out     = array();
		foreach ( is_array( $decoded ) ? $decoded : array() as $target_id => $entry ) {
			if ( is_array( $entry ) && Schema::int( $target_id ) > 0 ) {
				$out[ Schema::int( $target_id ) ] = array(
					'by' => Schema::int( $entry['by'] ?? 0 ),
					'at' => Schema::int( $entry['at'] ?? 0 ),
				);
			}
		}
		return $out;
	}

	/**
	 * Stores a record's requests.
	 *
	 * What was stored is deleted and the new list added, instead of updated:
	 * WordPress updates whichever row the database takes for the key, and the
	 * database takes a key in other letters for the same, so a row somebody
	 * once planted under a look-alike key would swallow every update.
	 *
	 * @since 2.0.0
	 * @since 2.0.1 Deletes and adds instead of updating.
	 *
	 * @param int                                 $record   The event's record.
	 * @param array<int, array{by: int, at: int}> $requests The requests, by target ID.
	 * @return void
	 */
	private static function store( int $record, array $requests ): void {
		if ( $record <= 0 ) {
			return;
		}
		$encoded = array() === $requests ? false : wp_json_encode( $requests );
		delete_post_meta( $record, self::META );
		if ( false !== $encoded ) {
			add_post_meta( $record, self::META, wp_slash( $encoded ) );
		}
	}

	/**
	 * The request that waits for a target, if any.
	 *
	 * @since 2.0.0
	 *
	 * @param Target $target The target.
	 * @return array{by: int, at: int}|null Who asked (0 when nobody was signed in) and when, as Unix time; null when nothing waits.
	 */
	public static function find( Target $target ): ?array {
		return self::all( $target->item_id )[ $target->id ] ?? null;
	}

	/**
	 * Opens a request for a target, unless one is already waiting.
	 *
	 * @since 2.0.0
	 *
	 * @param Target $target   The target.
	 * @param int    $asked_by The user whose change waits; 0 when nobody was signed in.
	 * @param int    $now      The current Unix time.
	 * @return bool True when the request is new, so its reviewers have yet to be told.
	 */
	public static function open( Target $target, int $asked_by, int $now ): bool {
		$requests = self::all( $target->item_id );
		if ( isset( $requests[ $target->id ] ) ) {
			return false;
		}
		$requests[ $target->id ] = array(
			'by' => max( 0, $asked_by ),
			'at' => $now,
		);
		self::store( $target->item_id, $requests );
		return true;
	}

	/**
	 * Ends a target's request: the update went out, or is no longer needed.
	 *
	 * @since 2.0.0
	 *
	 * @param Target $target The target.
	 * @return array{by: int, at: int}|null The request that was waiting; null when none was.
	 */
	public static function close( Target $target ): ?array {
		$requests = self::all( $target->item_id );
		$request  = $requests[ $target->id ] ?? null;
		if ( null !== $request ) {
			unset( $requests[ $target->id ] );
			self::store( $target->item_id, $requests );
		}
		return $request;
	}
}
