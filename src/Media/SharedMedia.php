<?php
/**
 * The media a social post gives every account, and how one account arranges it.
 *
 * See docs/ARCHITECTURE.md, section 2 ("Base content versus override").
 *
 * @package SocialDispatch
 * @since   2.3.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Media;

/**
 * Reads and writes a social post's shared media, and lays out one account's list.
 *
 * Every social post record keeps one ordered list of attachments that every
 * account posts: its shared media. Until one is stored, a record gives its
 * featured image (an attached record, the featured image of the post it
 * shares), as before 2.3.0. Each account may add attachments of its own, leave shared ones out
 * and put the whole list in an order of its own. Those three choices live in
 * the target's override (`extra_media`, `hidden_media`, `media_order`), so
 * the shared list can change later and every account still follows it: a
 * new shared attachment goes to the end of an account's own order.
 *
 * The list is stored as JSON in record meta under the plugin's prefix, which
 * only the plugin's code can write (`Records::protect_meta()`). It is written
 * the way `LastSave` writes: the old row is deleted and a new one added,
 * never updated.
 *
 * @since 2.3.0
 */
final class SharedMedia {

	/**
	 * The record's meta key that holds the shared media.
	 *
	 * @since 2.3.0
	 * @var string
	 */
	public const META = 'socdis_media';

	/**
	 * The most attachments in a shared list, an account's own additions, or the media it leaves out; no supported platform takes more in one post.
	 *
	 * @since 2.3.0
	 * @var int
	 */
	public const MAX = 10;

	/**
	 * The override fields that arrange an account's media around the shared list.
	 *
	 * @since 2.3.0
	 * @var list<string>
	 */
	public const FIELDS = array( 'extra_media', 'hidden_media', 'media_order' );

	/**
	 * Reads a record's shared media.
	 *
	 * Marked impure for PHPStan: `store()` changes it between two calls.
	 *
	 * @since 2.3.0
	 *
	 * @phpstan-impure
	 *
	 * @param int $record The record.
	 * @return list<int>|null The attachment IDs in order, which may be empty; null when the record never had a list stored, so it still gives its featured image.
	 */
	public static function of( int $record ): ?array {
		$stored = $record > 0 ? get_post_meta( $record, self::META, true ) : '';
		if ( ! is_string( $stored ) || '' === $stored ) {
			return null;
		}
		$decoded = json_decode( $stored, true );
		return is_array( $decoded ) ? self::ids( $decoded, self::MAX ) : null;
	}

	/**
	 * Stores a record's shared media.
	 *
	 * The earlier row is deleted and a new one added, instead of updated:
	 * WordPress updates whichever row the database takes for the key, and the
	 * database takes a key in other letters for the same one.
	 *
	 * @since 2.3.0
	 *
	 * @param int   $record The record.
	 * @param int[] $ids    The attachment IDs in order; an empty list means no shared media at all.
	 * @return void
	 */
	public static function store( int $record, array $ids ): void {
		if ( $record <= 0 ) {
			return;
		}
		$encoded = wp_json_encode( self::ids( $ids, self::MAX ) );
		delete_post_meta( $record, self::META );
		if ( false !== $encoded ) {
			add_post_meta( $record, self::META, wp_slash( $encoded ) );
		}
	}

	/**
	 * Stops keeping shared media for a record, so it gives its featured image again.
	 *
	 * @since 2.3.0
	 *
	 * @param int $record The record.
	 * @return void
	 */
	public static function forget( int $record ): void {
		if ( $record > 0 ) {
			delete_post_meta( $record, self::META );
		}
	}

	/**
	 * Lays out one account's media: the shared list with the account's own choices applied.
	 *
	 * The shared attachments it does not leave out come first, then its own
	 * additions. Its own order, when it has one, puts the attachments it names
	 * first in that order; anything it does not name (a shared attachment
	 * added later) follows in the order above. With no choices the shared
	 * list comes back as it is, so content approved before 2.3.0 keeps its
	 * hash.
	 *
	 * @since 2.3.0
	 *
	 * @param int[]               $shared   The shared attachments, in order.
	 * @param array<mixed, mixed> $override The target's override.
	 * @return list<int> The attachments the account posts, in order.
	 */
	public static function arrange( array $shared, array $override ): array {
		$hidden = self::ids( $override['hidden_media'] ?? null, self::MAX );
		$all    = array();
		foreach ( array_merge( $shared, self::ids( $override['extra_media'] ?? null, self::MAX ) ) as $id ) {
			if ( ! in_array( $id, $all, true ) && ! ( in_array( $id, $shared, true ) && in_array( $id, $hidden, true ) ) ) {
				$all[] = $id;
			}
		}
		$order = self::ids( $override['media_order'] ?? null, 2 * self::MAX );
		if ( array() === $order ) {
			return $all;
		}
		$arranged = array_values( array_filter( $order, static fn( int $id ): bool => in_array( $id, $all, true ) ) );
		foreach ( $all as $id ) {
			if ( ! in_array( $id, $arranged, true ) ) {
				$arranged[] = $id;
			}
		}
		return $arranged;
	}

	/**
	 * Says how an account arranges the shared list to post exactly the given list.
	 *
	 * Used to turn an account's own complete list, as stored before 2.3.0,
	 * into additions, left-out attachments and an order, which `arrange()`
	 * lays out to the same list again.
	 *
	 * @since 2.3.0
	 *
	 * @param int[] $shared The shared attachments, in order.
	 * @param int[] $wanted What the account posts, in order.
	 * @return array{extra_media?: list<int>, hidden_media?: list<int>, media_order?: list<int>} Only the fields that are needed.
	 */
	public static function choices_for( array $shared, array $wanted ): array {
		$choices = array();
		$extra   = array_values( array_diff( $wanted, $shared ) );
		$hidden  = array_values( array_diff( $shared, $wanted ) );
		if ( array() !== $extra ) {
			$choices['extra_media'] = $extra;
		}
		if ( array() !== $hidden ) {
			$choices['hidden_media'] = $hidden;
		}
		if ( self::arrange( $shared, $choices ) !== $wanted ) {
			$choices['media_order'] = array_values( $wanted );
		}
		return $choices;
	}

	/**
	 * Reads a list of attachment IDs out of untrusted data.
	 *
	 * @since 2.3.0
	 *
	 * @param mixed $value Anything.
	 * @param int   $max   The most IDs to keep.
	 * @return list<int> The positive whole numbers in it (given as numbers or as strings of digits), each once, in order, at most `$max` of them.
	 */
	public static function ids( mixed $value, int $max ): array {
		$ids = array();
		foreach ( is_array( $value ) ? $value : array() as $id ) {
			// Only whole numbers as such: absint() would take "-3" for 3 and "2.5" for 2.
			$id = is_int( $id ) || ( is_string( $id ) && ctype_digit( $id ) ) ? intval( $id ) : 0;
			if ( $id > 0 && ! in_array( $id, $ids, true ) ) {
				$ids[] = $id;
			}
			if ( count( $ids ) >= $max ) {
				break;
			}
		}
		return $ids;
	}
}
