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
 * Since 2.1.0 someone who could send the update may reject it instead, with
 * a reason. The request then stays, marked as rejected, so the screens can
 * say who rejected it and why while the platform stays behind; the next
 * save of someone without Manage opens a new request in its place.
 *
 * @since 2.0.0
 * @since 2.1.0 Requests can be rejected.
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
	 * @since 2.1.0 Reads a rejection.
	 *
	 * @param int $record The event's record.
	 * @return array<int, array{by: int, at: int, rejected?: array{by: int, at: int, reason: string}}> The requests, by target ID.
	 */
	private static function all( int $record ): array {
		$stored  = get_post_meta( $record, self::META, true );
		$decoded = is_string( $stored ) && '' !== $stored ? json_decode( $stored, true ) : null;
		$out     = array();
		foreach ( is_array( $decoded ) ? $decoded : array() as $target_id => $entry ) {
			if ( is_array( $entry ) && Schema::int( $target_id ) > 0 ) {
				$request  = array(
					'by' => Schema::int( $entry['by'] ?? 0 ),
					'at' => Schema::int( $entry['at'] ?? 0 ),
				);
				$rejected = $entry['rejected'] ?? null;
				if ( is_array( $rejected ) && is_string( $rejected['reason'] ?? null ) && '' !== $rejected['reason'] ) {
					$request['rejected'] = array(
						'by'     => Schema::int( $rejected['by'] ?? 0 ),
						'at'     => Schema::int( $rejected['at'] ?? 0 ),
						'reason' => $rejected['reason'],
					);
				}
				$out[ Schema::int( $target_id ) ] = $request;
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
	 * @param int                                                                                     $record   The event's record.
	 * @param array<int, array{by: int, at: int, rejected?: array{by: int, at: int, reason: string}}> $requests The requests, by target ID.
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
	 * @since 2.1.0 Also a rejected one, with `rejected`.
	 *
	 * @param Target $target The target.
	 * @return array{by: int, at: int, rejected?: array{by: int, at: int, reason: string}}|null Who asked (0 when nobody was signed in) and when, as Unix time, and, once it was rejected, who rejected it, when and why; null when nothing waits.
	 */
	public static function find( Target $target ): ?array {
		return self::all( $target->item_id )[ $target->id ] ?? null;
	}

	/**
	 * Opens a request for a target, unless one is already waiting.
	 *
	 * A request that was rejected does not wait any more: a new change
	 * replaces it and is asked about afresh (since 2.1.0).
	 *
	 * @since 2.0.0
	 * @since 2.1.0 Replaces a rejected request.
	 *
	 * @param Target $target   The target.
	 * @param int    $asked_by The user whose change waits; 0 when nobody was signed in.
	 * @param int    $now      The current Unix time.
	 * @return bool True when the request is new, so its reviewers have yet to be told.
	 */
	public static function open( Target $target, int $asked_by, int $now ): bool {
		$requests = self::all( $target->item_id );
		if ( isset( $requests[ $target->id ] ) && ! isset( $requests[ $target->id ]['rejected'] ) ) {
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
	 * @return array{by: int, at: int, rejected?: array{by: int, at: int, reason: string}}|null The request that was waiting; null when none was.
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

	/**
	 * Rejects the request that waits for a target, with a reason.
	 *
	 * The change stays in WordPress and the platform keeps what it shows;
	 * the request is kept, marked as rejected, until the event is put back
	 * as it was, the update is sent after all, or a new change replaces it.
	 *
	 * @since 2.1.0
	 *
	 * @param Target $target The target.
	 * @param int    $by     The user who rejects it.
	 * @param string $reason Why, as they wrote it; not empty.
	 * @param int    $now    The current Unix time.
	 * @return array{by: int, at: int}|null The request that was rejected; null when none waited, or it was rejected already.
	 */
	public static function reject( Target $target, int $by, string $reason, int $now ): ?array {
		$requests = self::all( $target->item_id );
		$request  = $requests[ $target->id ] ?? null;
		if ( null === $request || isset( $request['rejected'] ) || '' === $reason ) {
			return null;
		}
		$requests[ $target->id ]['rejected'] = array(
			'by'     => max( 0, $by ),
			'at'     => $now,
			'reason' => $reason,
		);
		self::store( $target->item_id, $requests );
		return array(
			'by' => $request['by'],
			'at' => $request['at'],
		);
	}
}
