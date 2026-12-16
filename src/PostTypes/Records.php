<?php
/**
 * The two kinds of social post record: standalone, or attached to content.
 *
 * Since 1.2.0 every share has a socdis_social_post record, and its targets
 * point at that record. A standalone record is its own content. An attached
 * record announces another WordPress post (its source): it takes its text,
 * image and link from the source, and whoever may edit the source may edit it
 * (docs/ARCHITECTURE.md, section 2 and section 4.2). Because the kind and the
 * source decide whose content a record shows, the plugin's meta keys are
 * protected: only the plugin's code writes them (since 2.0.0, threat 2).
 *
 * @package SocialDispatch
 * @since   1.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\PostTypes;

use SocialDispatch\Database\Schema;
use WP_Post;

/**
 * Reads and creates social post records.
 *
 * @since 1.2.0
 */
final class Records {

	/**
	 * Meta key holding the record's kind.
	 *
	 * @since 1.2.0
	 * @var string
	 */
	public const KIND_META = 'socdis_kind';

	/**
	 * Meta key holding the ID of the post an attached record announces.
	 *
	 * @since 1.2.0
	 * @var string
	 */
	public const SOURCE_META = 'socdis_source';

	/**
	 * A record that is its own content, written on the "Add Social Post" screen.
	 *
	 * @since 1.2.0
	 * @var string
	 */
	public const STANDALONE = 'standalone';

	/**
	 * A record that announces another post.
	 *
	 * @since 1.2.0
	 * @var string
	 */
	public const ATTACHED = 'attached';

	/**
	 * The prefix of every meta key the plugin owns.
	 *
	 * @since 2.0.0
	 * @var string
	 */
	public const META_PREFIX = 'socdis_';

	/**
	 * Hooks the capability mapping that lets editors of a source edit its record, and keeps the plugin's meta out of WordPress's own meta editors.
	 *
	 * @since 1.2.0
	 * @since 2.0.0 Also protects the plugin's meta keys.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_filter( 'map_meta_cap', array( self::class, 'map_meta_cap' ), 10, 4 );
		add_filter( 'is_protected_meta', array( self::class, 'protect_meta' ), 10, 2 );
	}

	/**
	 * Marks the plugin's meta keys as protected, so only the plugin's own code writes them.
	 *
	 * A record's kind and source decide whose content it shows and who may
	 * edit it, so they must never be typed in by a user. WordPress lets
	 * anyone who may edit a post add, change and delete its unprotected meta:
	 * through the Custom Fields form handlers of the edit screen (which run
	 * whether or not the post type shows that box), `admin-ajax.php` and
	 * XML-RPC. A protected key is refused by all of them, and the
	 * `add_post_meta`, `edit_post_meta` and `delete_post_meta` capabilities
	 * are denied for it. The plugin writes its meta with `update_post_meta()`
	 * and `meta_input`, which ask nobody.
	 *
	 * @since 2.0.0
	 *
	 * @param mixed $is_protected Whether WordPress or another filter already protects the key.
	 * @param mixed $meta_key     The meta key.
	 * @return mixed True for a key with the plugin's prefix, on any kind of object; otherwise `$is_protected` unchanged.
	 */
	public static function protect_meta( mixed $is_protected, mixed $meta_key ): mixed {
		return is_string( $meta_key ) && str_starts_with( $meta_key, self::META_PREFIX ) ? true : $is_protected;
	}

	/**
	 * Whether a post ID is a social post record.
	 *
	 * @since 1.2.0
	 *
	 * @param int $post_id The post.
	 * @return bool True for a socdis_social_post, in any status.
	 */
	public static function is_record( int $post_id ): bool {
		return $post_id > 0 && SocialPost::TYPE === get_post_type( $post_id );
	}

	/**
	 * The kind of a record.
	 *
	 * Records made before 1.2.0 carry no kind: those were all standalone,
	 * because shares of other posts had no record then.
	 *
	 * @since 1.2.0
	 *
	 * @param int $record_id The record.
	 * @return string self::STANDALONE or self::ATTACHED; '' for anything that is not a record.
	 */
	public static function kind( int $record_id ): string {
		if ( ! self::is_record( $record_id ) ) {
			return '';
		}
		return self::ATTACHED === get_post_meta( $record_id, self::KIND_META, true ) ? self::ATTACHED : self::STANDALONE;
	}

	/**
	 * The post an attached record announces.
	 *
	 * @since 1.2.0
	 *
	 * @param int $record_id The record.
	 * @return int The source's ID, which may since have been deleted; 0 for a standalone record or anything else.
	 */
	public static function source( int $record_id ): int {
		if ( self::ATTACHED !== self::kind( $record_id ) ) {
			return 0;
		}
		return Schema::int( get_post_meta( $record_id, self::SOURCE_META, true ) );
	}

	/**
	 * The post whose content and rights stand behind a target's item.
	 *
	 * @since 1.2.0
	 *
	 * @param int $item_id A record, or any other post.
	 * @return int The source of an attached record; the ID itself otherwise.
	 */
	public static function content_post( int $item_id ): int {
		$source = self::source( $item_id );
		return $source > 0 ? $source : $item_id;
	}

	/**
	 * Finds the attached record of a post.
	 *
	 * Only a record of the attached kind counts: a source ID left on any
	 * other record names nothing, as in `source()`.
	 *
	 * @since 1.2.0
	 * @since 2.0.0 The record must be of the attached kind.
	 *
	 * @param int $source_id The announced post.
	 * @return int The record's ID, in any status but auto-draft; 0 when the post has none.
	 */
	public static function record_for( int $source_id ): int {
		if ( $source_id <= 0 ) {
			return 0;
		}
		$found = get_posts(
			array(
				'post_type'      => SocialPost::TYPE,
				'post_status'    => array( 'publish', 'future', 'draft', 'pending', 'private', 'trash' ),
				'posts_per_page' => 1,
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'fields'         => 'ids',
				'no_found_rows'  => true,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- two indexed meta keys per call, only when a share is opened or created.
				'meta_query'     => array(
					'relation' => 'AND',
					array(
						'key'   => self::SOURCE_META,
						'value' => (string) $source_id,
					),
					array(
						'key'   => self::KIND_META,
						'value' => self::ATTACHED,
					),
				),
			)
		);
		return array() === $found ? 0 : absint( $found[0] );
	}

	/**
	 * The item that targets of a post are stored under.
	 *
	 * @since 1.2.0
	 *
	 * @param int $post_id A record, or a post that may have one.
	 * @return int The record itself, the post's attached record, or 0 when the post has none yet.
	 */
	public static function item_for( int $post_id ): int {
		return self::is_record( $post_id ) ? $post_id : self::record_for( $post_id );
	}

	/**
	 * Finds or creates the attached record of a post.
	 *
	 * @since 1.2.0
	 *
	 * @param int $source_id The announced post.
	 * @param int $author_id Who the record is made for, when it is new.
	 * @return int The record's ID; 0 when it could not be saved.
	 */
	public static function ensure( int $source_id, int $author_id ): int {
		if ( self::is_record( $source_id ) ) {
			return $source_id;
		}
		$existing = self::record_for( $source_id );
		if ( $existing > 0 ) {
			return $existing;
		}
		$source = get_post( $source_id );
		$id     = wp_insert_post(
			array(
				'post_type'   => SocialPost::TYPE,
				// Never public, like every record; a draft is what its editors may change.
				'post_status' => 'draft',
				'post_author' => $author_id,
				// A copy for search and for the list once the source is gone; the live title is read from the source.
				'post_title'  => $source instanceof WP_Post ? wp_slash( $source->post_title ) : '',
				'meta_input'  => array(
					self::KIND_META   => self::ATTACHED,
					self::SOURCE_META => $source_id,
				),
			),
			true
		);
		return is_int( $id ) ? $id : 0;
	}

	/**
	 * Lets whoever may edit, delete or read a source do the same to its attached record.
	 *
	 * The rule in section 4.2 ("Create also needs edit_post on the item")
	 * names the announced post, as it did before records existed. A record
	 * whose source was deleted keeps the record's own rules.
	 *
	 * @since 1.2.0
	 *
	 * @param mixed $caps    The primitive capabilities WordPress worked out.
	 * @param mixed $cap     The capability asked for.
	 * @param mixed $user_id The user.
	 * @param mixed $args    Extra arguments; the first is the post ID.
	 * @return mixed The capabilities to check instead.
	 */
	public static function map_meta_cap( mixed $caps, mixed $cap, mixed $user_id, mixed $args ): mixed {
		if ( ! in_array( $cap, array( 'edit_post', 'delete_post', 'read_post' ), true ) || ! is_array( $args ) || ! is_numeric( $args[0] ?? null ) ) {
			return $caps;
		}
		$source = self::source( absint( $args[0] ) );
		if ( $source <= 0 || ! get_post( $source ) instanceof WP_Post ) {
			return $caps;
		}
		return map_meta_cap( $cap, is_numeric( $user_id ) ? absint( $user_id ) : 0, $source );
	}
}
