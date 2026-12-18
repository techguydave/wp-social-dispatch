<?php
/**
 * The "Social Dispatch" box of the classic edit screen.
 *
 * @package SocialDispatch
 * @since   2.0.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Admin;

use SocialDispatch\Access\MetaCapabilities;
use SocialDispatch\Events\Sources;
use SocialDispatch\Plugin;
use SocialDispatch\Settings;
use WP_Post;

/**
 * Gives posts edited without the block editor a place to share them from.
 *
 * The block editor has the plugin's sidebar. Events plugins mostly keep
 * their events on the classic edit screen, which has no sidebar, so there
 * the box holds what the sidebar holds (assets/src/components/ShareBox.js):
 * the accounts with their tick boxes, the time and the one button, and an
 * account opens the composer in a dialog over the edit screen. Drawn by
 * the server it is a plain list with a link to the post's Social Posts page,
 * which is what remains when the script does not run.
 *
 * @since 2.0.0
 * @since 2.2.0 The script draws the short account list in the box, as in the block editor's sidebar.
 */
final class ShareBox {

	/**
	 * The ID of the element the script draws the box into.
	 *
	 * @since 2.0.0
	 * @var string
	 */
	public const ROOT_ID = 'social-dispatch-share';

	/**
	 * Tells whether the current admin page is a classic edit screen that shows the box, and so needs the script.
	 *
	 * @since 2.0.0
	 *
	 * @param string $hook_suffix The current admin page's hook suffix.
	 * @return bool True on the edit screen of a saved post of a shareable type that is not edited in the block editor.
	 */
	public static function wanted( string $hook_suffix ): bool {
		$screen = get_current_screen();
		return 'post.php' === $hook_suffix
			&& null !== $screen
			&& ! $screen->is_block_editor()
			&& in_array( $screen->post_type, Settings::post_types(), true )
			&& current_user_can( MetaCapabilities::USE_PLUGIN );
	}

	/**
	 * Builds the box.
	 *
	 * @since 2.0.0
	 *
	 * @param SharedTo $shared_to Lists the accounts a post is shared to.
	 */
	public function __construct( private readonly SharedTo $shared_to ) {
	}

	/**
	 * Hooks the box into WordPress.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'add_meta_boxes', array( $this, 'add' ), 10, 1 );
	}

	/**
	 * Adds the box to the edit screen of a shareable post type.
	 *
	 * @since 2.0.0
	 *
	 * @param mixed $post_type The screen's post type, as WordPress passes it.
	 * @return void
	 */
	public function add( $post_type ): void {
		if ( ! is_string( $post_type ) || ! in_array( $post_type, Settings::post_types(), true ) || ! current_user_can( MetaCapabilities::USE_PLUGIN ) ) {
			return;
		}
		add_meta_box(
			'socdis-share',
			__( 'Social Dispatch', 'social-dispatch' ),
			array( $this, 'render' ),
			$post_type,
			'side',
			'default',
			// The block editor has the sidebar instead and leaves this box out.
			array( '__back_compat_meta_box' => true )
		);
	}

	/**
	 * Draws the box.
	 *
	 * @since 2.0.0
	 *
	 * @param mixed $post The post being edited, as WordPress passes it.
	 * @return void
	 */
	public function render( $post ): void {
		if ( ! $post instanceof WP_Post || ! current_user_can( 'edit_post', $post->ID ) ) {
			return;
		}
		$event = Sources::shared()->is_event( $post->ID );
		if ( 'auto-draft' === $post->post_status ) {
			echo '<p>' . esc_html( $event ? __( 'Save the event first. It can then be shared from here.', 'social-dispatch' ) : __( 'Save the post first. It can then be shared from here.', 'social-dispatch' ) ) . '</p>';
			return;
		}
		// The script replaces what is inside with the accounts, the time and the button to share; without it the link still leads to the post's page on Social Posts.
		printf( '<div id="%s" data-item-id="%d"><p>', esc_attr( self::ROOT_ID ), absint( $post->ID ) );
		$this->shared_to->render( $post->ID );
		echo '</p><p><a class="button" href="' . esc_url( add_query_arg( 'socdis_item', $post->ID, Plugin::screen_url( Plugin::POSTS_SLUG ) ) ) . '">'
			. esc_html( $event ? __( 'Share this event', 'social-dispatch' ) : __( 'Share this post', 'social-dispatch' ) )
			. '</a></p></div>';
		if ( $event ) {
			// One line since 2.2.0: what an account makes of an event is said beside the account, in the composer.
			echo '<p class="description">' . esc_html__( 'What is shared is the event as last saved.', 'social-dispatch' ) . '</p>';
		}
	}
}
