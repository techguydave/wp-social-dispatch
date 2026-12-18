<?php
/**
 * Migration 4: accounts' own media lists become shared media and arrangements.
 *
 * @package SocialDispatch
 * @since   2.3.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Database\Migrations;

use SocialDispatch\Database\Migration;
use SocialDispatch\Database\Schema;
use SocialDispatch\Media\SharedMedia;
use SocialDispatch\PostTypes\Records;
use SocialDispatch\Targets\EffectiveContent;
use SocialDispatch\Targets\Target;
use SocialDispatch\Targets\TargetRepository;
use SocialDispatch\Workflow\State;

/**
 * Moves each account's complete media list into the shape of 2.3.0, without changing what any account posts.
 *
 * Before 2.3.0 an account that posted other media than its item's featured
 * image kept a complete list of its own (`override.media`), and a social
 * post's pictures lived only there. Since 2.3.0 a social post has shared
 * media, and an account adds to it, leaves some out and orders the whole
 * (`SharedMedia::arrange()`).
 *
 * For a social post whose every account has a list of its own, and which has
 * no shared media yet, the attachments that all of them post become its
 * shared media. Then every target that can still change (not live, not on
 * its way, not removed) has its list turned into additions, left-out
 * attachments and an order that lay out to exactly the same list. A target
 * that is live keeps its list as it was sent.
 *
 * What each target posts is compared before and after. Where any of an
 * item's targets would post other media, everything done to that item is
 * put back, so content that was approved keeps its hash (threat 6).
 *
 * @since 2.3.0
 */
final class ArrangeMedia implements Migration {

	/**
	 * States in which a target's media can still change.
	 *
	 * @since 2.3.0
	 * @var list<State>
	 */
	private const OPEN = array( State::Draft, State::PendingApproval, State::Approved, State::Scheduled, State::Failed );

	/**
	 * The schema version this migration brings the site to.
	 *
	 * @since 2.3.0
	 *
	 * @return int 4.
	 */
	public function version(): int {
		return 4;
	}

	/**
	 * Converts every item that has a target with a complete media list of its own.
	 *
	 * Safe to run again: a converted target has no such list left.
	 *
	 * @since 2.3.0
	 *
	 * @return void
	 */
	public function up(): void {
		$wpdb       = Schema::db();
		$items      = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table; a one-time migration.
			$wpdb->prepare(
				'SELECT DISTINCT item_id FROM %i WHERE override LIKE %s ORDER BY item_id',
				Schema::targets(),
				'%' . $wpdb->esc_like( '"media":' ) . '%'
			)
		);
		$repository = new TargetRepository();
		foreach ( $items as $item ) {
			$item_id = Schema::int( $item );
			if ( $item_id > 0 ) {
				self::convert( $repository, $item_id );
			}
		}
	}

	/**
	 * Converts the targets of one item, or leaves the item exactly as it was.
	 *
	 * @since 2.3.0
	 *
	 * @param TargetRepository $repository The targets.
	 * @param int              $item_id    The item.
	 * @return bool True when the item was converted; false when nothing changed.
	 */
	public static function convert( TargetRepository $repository, int $item_id ): bool {
		$content = new EffectiveContent();
		$targets = $repository->for_item( $item_id );
		$before  = array();
		$lists   = array();
		foreach ( $targets as $target ) {
			$before[ $target->id ] = $content->resolve( $target )['media'];
			$list                  = self::own_list( $target );
			if ( null !== $list ) {
				$lists[ $target->id ] = $list;
			}
		}
		if ( array() === $lists ) {
			return false;
		}

		$stored = false;
		$shared = $content->inherited( $item_id )['media'];
		if ( Records::STANDALONE === Records::kind( $item_id ) && null === SharedMedia::of( $item_id ) && count( $lists ) === count( $targets ) ) {
			// Every account has a list of its own, so no account follows the shared media yet, and what they all post can become it.
			$common = array();
			foreach ( $lists[ array_key_first( $lists ) ] as $id ) {
				if ( array() === array_filter( $lists, static fn( array $own ): bool => ! in_array( $id, $own, true ) ) ) {
					$common[] = $id;
				}
			}
			if ( $common !== $shared ) {
				SharedMedia::store( $item_id, $common );
				$stored = true;
				$shared = $common;
			}
		}

		$changed = array();
		foreach ( $targets as $target ) {
			if ( ! isset( $lists[ $target->id ] ) || ! in_array( $target->state, self::OPEN, true ) ) {
				continue;
			}
			$override = array_diff_key( $target->override ?? array(), array_flip( array_merge( array( 'media' ), SharedMedia::FIELDS ) ) ) + SharedMedia::choices_for( $shared, $lists[ $target->id ] );
			if ( $repository->update_if_state( $target->id, $target->state, array( 'override' => $override ) ) ) {
				$changed[] = $target;
			}
		}

		foreach ( $repository->for_item( $item_id ) as $target ) {
			if ( isset( $before[ $target->id ] ) && $content->resolve( $target )['media'] !== $before[ $target->id ] ) {
				self::put_back( $repository, $item_id, $changed, $stored );
				return false;
			}
		}
		return array() !== $changed || $stored;
	}

	/**
	 * Reads a target's complete media list of its own, as stored before 2.3.0.
	 *
	 * @since 2.3.0
	 *
	 * @param Target $target The target.
	 * @return list<int>|null The attachments in order; null when the target has no such list.
	 */
	private static function own_list( Target $target ): ?array {
		$media = ( $target->override ?? array() )['media'] ?? null;
		if ( ! is_array( $media ) ) {
			return null;
		}
		$ids = array();
		foreach ( $media as $id ) {
			$id = Schema::int( $id );
			if ( $id > 0 ) {
				$ids[] = $id;
			}
		}
		return $ids;
	}

	/**
	 * Undoes what `convert()` did to one item.
	 *
	 * @since 2.3.0
	 *
	 * @param TargetRepository $repository The targets.
	 * @param int              $item_id    The item.
	 * @param Target[]         $changed    The targets as they were before they were changed.
	 * @param bool             $stored     Whether shared media was stored for the item.
	 * @return void
	 */
	private static function put_back( TargetRepository $repository, int $item_id, array $changed, bool $stored ): void {
		foreach ( $changed as $target ) {
			$repository->update_if_state( $target->id, $target->state, array( 'override' => $target->override ) );
		}
		if ( $stored && $item_id > 0 ) {
			delete_post_meta( $item_id, SharedMedia::META );
		}
	}
}
