<?php
/**
 * The private post type for standalone social posts.
 *
 * See docs/ARCHITECTURE.md, section 2 ("Other storage") and threat 21: never
 * public, never queryable, not in search, feeds, sitemaps or the core REST API.
 * It has WordPress's own admin screens, under the plugin's menu.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\PostTypes;

use SocialDispatch\Access\MetaCapabilities;
use SocialDispatch\Plugin;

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
					'name'                  => __( 'Social Posts', 'social-dispatch' ),
					'singular_name'         => __( 'Social Post', 'social-dispatch' ),
					'menu_name'             => __( 'Social Posts', 'social-dispatch' ),
					'all_items'             => __( 'Social Posts', 'social-dispatch' ),
					'add_new'               => __( 'Add Social Post', 'social-dispatch' ),
					'add_new_item'          => __( 'Add Social Post', 'social-dispatch' ),
					'edit_item'             => __( 'Edit Social Post', 'social-dispatch' ),
					'new_item'              => __( 'New Social Post', 'social-dispatch' ),
					'search_items'          => __( 'Search Social Posts', 'social-dispatch' ),
					'not_found'             => __( 'No social posts found.', 'social-dispatch' ),
					'not_found_in_trash'    => __( 'No social posts found in Trash.', 'social-dispatch' ),
					'filter_items_list'     => __( 'Filter social posts list', 'social-dispatch' ),
					'items_list_navigation' => __( 'Social posts list navigation', 'social-dispatch' ),
					'items_list'            => __( 'Social posts list', 'social-dispatch' ),
				),
				'public'              => false,
				'publicly_queryable'  => false,
				'exclude_from_search' => true,
				'has_archive'         => false,
				'rewrite'             => false,
				'query_var'           => false,
				// WordPress's own list and edit screens, as a sub-item of the plugin's menu. SocialDispatch\Admin\SocialPostsScreen keeps them to grant holders.
				'show_ui'             => true,
				'show_in_menu'        => Plugin::MENU_SLUG,
				'show_in_rest'        => false,
				'show_in_nav_menus'   => false,
				'show_in_admin_bar'   => false,
				'can_export'          => false,
				'delete_with_user'    => false,
				// No 'editor': the text is plain and is written in the plugin's own panel, next to the accounts it goes to.
				'supports'            => array( 'thumbnail', 'author' ),
				'map_meta_cap'        => true,
				'capability_type'     => 'post',
				// Writing a new one needs Create on an account as well as edit_posts (section 4.2, addition 1).
				'capabilities'        => array( 'create_posts' => MetaCapabilities::COMPOSE ),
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
