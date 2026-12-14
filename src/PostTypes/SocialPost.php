<?php
/**
 * The private post type for standalone social posts.
 *
 * See docs/ARCHITECTURE.md, section 2 ("Other storage") and threat 21: never
 * public, never queryable, not in search, feeds, sitemaps or the core REST API.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\PostTypes;

/**
 * Registers socdis_social_post.
 *
 * @since 0.2.0
 */
final class SocialPost {

	/**
	 * The post type.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const TYPE = 'socdis_social_post';

	/**
	 * Hooks registration and the sitemap exclusion.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'init', array( self::class, 'register_type' ) );
		add_filter( 'wp_sitemaps_post_types', array( self::class, 'exclude_from_sitemaps' ) );
	}

	/**
	 * Registers the post type.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public static function register_type(): void {
		register_post_type(
			self::TYPE,
			array(
				'labels'              => array(
					'name'          => __( 'Social posts', 'social-dispatch' ),
					'singular_name' => __( 'Social post', 'social-dispatch' ),
				),
				'public'              => false,
				'publicly_queryable'  => false,
				'exclude_from_search' => true,
				'has_archive'         => false,
				'rewrite'             => false,
				'query_var'           => false,
				'show_ui'             => false,
				'show_in_menu'        => false,
				'show_in_rest'        => false,
				'show_in_nav_menus'   => false,
				'show_in_admin_bar'   => false,
				'can_export'          => false,
				'delete_with_user'    => false,
				'supports'            => array( 'editor', 'thumbnail', 'author' ),
				'map_meta_cap'        => true,
				'capability_type'     => 'post',
			)
		);
	}

	/**
	 * Removes the post type from core sitemaps.
	 *
	 * @since 0.2.0
	 *
	 * @param array<string, mixed> $post_types Post types in the sitemap.
	 * @return array<string, mixed> Without social posts.
	 */
	public static function exclude_from_sitemaps( $post_types ): array {
		$post_types = is_array( $post_types ) ? $post_types : array();
		unset( $post_types[ self::TYPE ] );
		return $post_types;
	}
}
