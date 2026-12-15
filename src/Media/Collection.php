<?php
/**
 * The Social Dispatch collection inside the Media Library.
 *
 * @package SocialDispatch
 * @since   1.4.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Media;

/**
 * Marks the attachments used for social posts, without hiding them.
 *
 * WordPress has no private media library, so the collection is a term of a
 * taxonomy on attachments (Dave's decision 2026-12-15: "A collection is fine").
 * The files stay ordinary Media Library items. The media picker of the edit
 * screen opens on the collection, and the Media Library's list view shows and
 * filters it. Anything chosen in the picker joins the collection.
 *
 * @since 1.4.0
 */
final class Collection {

	/**
	 * The taxonomy on attachments.
	 *
	 * @since 1.4.0
	 * @var string
	 */
	public const TAXONOMY = 'socdis_media_collection';

	/**
	 * The one term of the taxonomy: the collection itself.
	 *
	 * @since 1.4.0
	 * @var string
	 */
	public const TERM = 'social-dispatch';

	/**
	 * The most attachment IDs the picker is given, newest first.
	 *
	 * @since 1.4.0
	 * @var int
	 */
	public const MAX_IDS = 1000;

	/**
	 * Hooks the collection into WordPress.
	 *
	 * @since 1.4.0
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'register_taxonomy' ) );
		add_action( 'restrict_manage_posts', array( $this, 'filter_control' ) );
	}

	/**
	 * Registers the taxonomy.
	 *
	 * Not public and with no screen of its own: it is changed only through the
	 * plugin. The Media Library's list view shows it as a column and filters by
	 * it through its query variable.
	 *
	 * @since 1.4.0
	 *
	 * @return void
	 */
	public function register_taxonomy(): void {
		register_taxonomy(
			self::TAXONOMY,
			'attachment',
			array(
				'labels'             => array(
					'name'          => __( 'Social Dispatch', 'social-dispatch' ),
					'singular_name' => __( 'Social Dispatch collection', 'social-dispatch' ),
				),
				'public'             => false,
				'publicly_queryable' => false,
				'show_ui'            => false,
				'show_in_rest'       => false,
				'show_admin_column'  => true,
				'hierarchical'       => false,
				'rewrite'            => false,
				'query_var'          => 'socdis_collection',
				'capabilities'       => array(
					'manage_terms' => 'socdis_manage_settings',
					'edit_terms'   => 'socdis_manage_settings',
					'delete_terms' => 'socdis_manage_settings',
					'assign_terms' => 'upload_files',
				),
			)
		);
	}

	/**
	 * Adds a "Social Dispatch" choice to the Media Library list view's filters.
	 *
	 * @since 1.4.0
	 *
	 * @param mixed $post_type The post type of the list.
	 * @return void
	 */
	public function filter_control( mixed $post_type ): void {
		if ( 'attachment' !== $post_type ) {
			return;
		}
		$current = get_query_var( 'socdis_collection' );
		printf(
			'<label for="socdis-collection-filter" class="screen-reader-text">%1$s</label><select name="socdis_collection" id="socdis-collection-filter"><option value="">%2$s</option><option value="%3$s" %4$s>%5$s</option></select>',
			esc_html__( 'Filter by collection', 'social-dispatch' ),
			esc_html__( 'All collections', 'social-dispatch' ),
			esc_attr( self::TERM ),
			esc_attr( self::TERM === $current ? 'selected' : '' ),
			esc_html__( 'Social Dispatch', 'social-dispatch' )
		);
	}

	/**
	 * Adds attachments to the collection.
	 *
	 * @since 1.4.0
	 *
	 * @param int[] $ids Attachment IDs; anything that is not an attachment is skipped.
	 * @return int[] The attachments that are now in the collection.
	 */
	public function add( array $ids ): array {
		$term = self::term();
		if ( 0 === $term ) {
			return array();
		}
		$added = array();
		foreach ( $ids as $id ) {
			if ( 'attachment' === get_post_type( $id ) && ! is_wp_error( wp_add_object_terms( $id, $term, self::TAXONOMY ) ) ) {
				$added[] = $id;
			}
		}
		return $added;
	}

	/**
	 * The attachments in the collection, newest first.
	 *
	 * @since 1.4.0
	 *
	 * @return int[] Up to MAX_IDS attachment IDs.
	 */
	public function ids(): array {
		$ids = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'posts_per_page' => self::MAX_IDS,
				'fields'         => 'ids',
				'orderby'        => 'date',
				'order'          => 'DESC',
				'no_found_rows'  => true,
				'tax_query'      => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- the collection is a taxonomy; one indexed term lookup.
					array(
						'taxonomy' => self::TAXONOMY,
						'field'    => 'slug',
						'terms'    => self::TERM,
					),
				),
			)
		);
		return array_map( 'absint', $ids );
	}

	/**
	 * The collection's term, made on first use.
	 *
	 * @since 1.4.0
	 *
	 * @return int The term ID; 0 when it could not be made.
	 */
	private static function term(): int {
		$found = term_exists( self::TERM, self::TAXONOMY );
		if ( is_array( $found ) ) {
			return absint( $found['term_id'] );
		}
		$made = wp_insert_term( __( 'Social Dispatch', 'social-dispatch' ), self::TAXONOMY, array( 'slug' => self::TERM ) );
		return is_wp_error( $made ) ? 0 : absint( $made['term_id'] );
	}
}
