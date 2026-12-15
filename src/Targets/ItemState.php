<?php
/**
 * Whether a target's WordPress item can still be published from.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Targets;

use SocialDispatch\PostTypes\Records;

/**
 * Checks the WordPress post behind a target (docs/ARCHITECTURE.md, section 3 and threat 23).
 *
 * Trashing or deleting a post changes no target. Instead nothing new is
 * submitted, approved or sent from a post that is in the trash or gone, and
 * what is already live stays where it is until someone deletes it on purpose.
 *
 * @since 0.2.0
 */
final class ItemState {

	/**
	 * The item exists and is not in the trash.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const PRESENT = 'present';

	/**
	 * The item is in the trash.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const TRASHED = 'trash';

	/**
	 * The item was deleted for good.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const DELETED = 'deleted';

	/**
	 * Says where an item is.
	 *
	 * @since 0.2.0
	 * @since 1.2.0 An attached record is only present while the post it announces is too.
	 *
	 * @param int $item_id The WordPress post ID.
	 * @return string One of the class constants.
	 */
	public static function of( int $item_id ): string {
		$own    = self::post_state( $item_id );
		$source = Records::source( $item_id );
		if ( self::PRESENT !== $own || $source <= 0 ) {
			return $own;
		}
		return self::post_state( $source );
	}

	/**
	 * Says where one WordPress post is.
	 *
	 * @since 1.2.0
	 *
	 * @param int $post_id The post.
	 * @return string One of the class constants.
	 */
	private static function post_state( int $post_id ): string {
		$post = $post_id > 0 ? get_post( $post_id ) : null;
		if ( ! $post instanceof \WP_Post ) {
			return self::DELETED;
		}
		return 'trash' === $post->post_status ? self::TRASHED : self::PRESENT;
	}

	/**
	 * Says why nothing can be published from an item, if so.
	 *
	 * @since 0.2.0
	 *
	 * @param int $item_id The WordPress post ID.
	 * @return string|null The reason, translated; null when the item is present.
	 */
	public static function problem( int $item_id ): ?string {
		return match ( self::of( $item_id ) ) {
			self::TRASHED => __( 'The WordPress post this belongs to is in the trash. Restore it first.', 'social-dispatch' ),
			self::DELETED => __( 'The WordPress post this belongs to was deleted.', 'social-dispatch' ),
			default       => null,
		};
	}
}
