<?php
/**
 * Shows each user their unread Social Dispatch notices.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Admin;

use SocialDispatch\Notifications\NoticeStore;
use SocialDispatch\Plugin;
use SocialDispatch\PostTypes\SocialPost;

/**
 * Renders the notices and handles their dismissal (docs/ARCHITECTURE.md, section 11).
 *
 * Notices appear on the Dashboard, on the lists of posts and on the plugin's
 * own screens, and stay until dismissed. Dismissing is a POST with a nonce,
 * so no link can do it for the user (threat 9), and it only ever touches the
 * current user's own notices.
 *
 * @since 0.2.0
 */
final class Notices {

	/**
	 * The admin-post action that dismisses notices, and the name of its nonce.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const ACTION = 'socdis_dismiss_notice';

	/**
	 * Most notices shown at once; the rest follow as these are dismissed.
	 *
	 * @since 0.2.0
	 * @var int
	 */
	public const SHOWN = 5;

	/**
	 * Builds the screen part.
	 *
	 * @since 0.2.0
	 *
	 * @param NoticeStore $store The notices.
	 */
	public function __construct( private readonly NoticeStore $store ) {
	}

	/**
	 * Hooks the notices into the admin.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'admin_notices', array( $this, 'render' ) );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'dismiss' ) );
		add_action( 'wp_ajax_' . self::ACTION, array( $this, 'dismiss_in_place' ) );
	}

	/**
	 * Prints the current user's notices on the screens that show them.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function render(): void {
		$screen  = get_current_screen();
		$user_id = get_current_user_id();
		$notices = null === $screen || ! self::shows_on( $screen->base, $screen->post_type ) ? array() : $this->store->all( $user_id );
		if ( array() === $notices ) {
			return;
		}

		$this->enqueue_script();

		// Newest first: what just happened matters most.
		$shown = array_slice( array_reverse( $notices ), 0, self::SHOWN );
		foreach ( $shown as $notice ) {
			echo '<div class="notice notice-' . esc_attr( $notice['type'] ) . ' socdis-notice"><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><p>';
			// Messages can hold a rejection comment or a platform's words, which are untrusted (threat 11).
			echo '<strong>' . esc_html__( 'Social Dispatch:', 'social-dispatch' ) . '</strong> ' . esc_html( $notice['message'] );
			if ( '' !== $notice['url'] ) {
				echo ' <a href="' . esc_url( $notice['url'] ) . '">' . esc_html( '' === $notice['link_text'] ? __( 'Open', 'social-dispatch' ) : $notice['link_text'] ) . '</a>';
			}
			echo ' <input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" />';
			echo '<input type="hidden" name="notice" value="' . esc_attr( $notice['id'] ) . '" />';
			wp_nonce_field( self::ACTION, '_wpnonce', true );
			echo '<button type="submit" class="button-link">' . esc_html__( 'Dismiss', 'social-dispatch' ) . '</button>';
			if ( $notice === $shown[0] && count( $notices ) > 1 ) {
				echo ' <span class="socdis-notice__all">| <button type="submit" class="button-link" name="notice" value="">';
				/* translators: %d: number of notices. */
				echo esc_html( sprintf( __( 'Dismiss all %d', 'social-dispatch' ), absint( count( $notices ) ) ) );
				echo '</button></span>';
			}
			echo '</p></form></div>';
		}
	}

	/**
	 * Loads the script that dismisses a notice without loading the page again.
	 *
	 * Printed in the footer, so it can be asked for here, after the page's head.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	private function enqueue_script(): void {
		wp_enqueue_script( 'socdis-notices', plugins_url( 'assets/js/notices.js', SOCDIS_PLUGIN_FILE ), array(), SOCDIS_VERSION, array( 'in_footer' => true ) );
		$settings = wp_json_encode( array( 'ajaxUrl' => admin_url( 'admin-ajax.php' ) ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );
		if ( false !== $settings ) {
			wp_add_inline_script( 'socdis-notices', 'window.socdisNotices = ' . $settings . ';', 'before' );
		}
	}

	/**
	 * Handles the dismiss form sent in the background: same checks, and an answer instead of a redirect.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function dismiss_in_place(): void {
		$this->dismiss_requested();
		wp_send_json_success();
	}

	/**
	 * Handles the dismiss form, then returns the user to where they were.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function dismiss(): void {
		$this->dismiss_requested();
		$back = wp_get_referer();
		wp_safe_redirect( false === $back ? admin_url() : $back );
		exit;
	}

	/**
	 * Dismisses the notice the request names, or all of the current user's notices when it names none.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function dismiss_requested(): void {
		check_admin_referer( self::ACTION );
		// Every logged-in user has `read`; the notices removed are always the current user's own.
		if ( ! current_user_can( 'read' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'social-dispatch' ), 403 );
		}
		$id = isset( $_POST['notice'] ) && is_string( $_POST['notice'] ) ? sanitize_text_field( wp_unslash( $_POST['notice'] ) ) : '';
		$this->store->dismiss( get_current_user_id(), $id );
	}

	/**
	 * Whether a screen shows the notices.
	 *
	 * @since 0.2.0
	 *
	 * @param string $base      The screen's base, such as "dashboard" or "edit".
	 * @param string $post_type The screen's post type, if any.
	 * @return bool True for the Dashboard, lists of posts, and the plugin's own screens.
	 */
	public static function shows_on( string $base, string $post_type ): bool {
		return in_array( $base, array( 'dashboard', 'edit' ), true )
			|| Plugin::is_plugin_screen( $base )
			|| ( 'post' === $base && SocialPost::TYPE === $post_type );
	}
}
