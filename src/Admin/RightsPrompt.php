<?php
/**
 * The first-run prompt that asks an administrator to give people rights.
 *
 * @package SocialDispatch
 * @since   2.1.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Admin;

use SocialDispatch\Accounts\AccountRepository;
use SocialDispatch\Grants\GrantRepository;
use SocialDispatch\Plugin;

/**
 * Tells a settings manager that nobody else can see the plugin yet.
 *
 * Nobody but the settings managers holds a right until one is given on the
 * Settings screen, and no role starts with one (docs/ARCHITECTURE.md,
 * section 4.2, addition 5). On a new site that looks as if the plugin were
 * for administrators only. So once an account is connected and while no
 * right at all has been given, the plugin's screens show a settings manager
 * a notice that says so and links to where rights are given. It goes away
 * for good once any right is given, and for the one user who dismisses it.
 * Dismissing is a POST with a nonce (threat 9); it is kept as a user option,
 * which is per site on a network.
 *
 * @since 2.1.0
 */
final class RightsPrompt {

	/**
	 * The admin-post action that dismisses the prompt, and the name of its nonce.
	 *
	 * @since 2.1.0
	 * @var string
	 */
	public const ACTION = 'socdis_dismiss_rights_prompt';

	/**
	 * The user option that remembers the dismissal.
	 *
	 * @since 2.1.0
	 * @var string
	 */
	public const OPTION = 'socdis_rights_prompt';

	/**
	 * Builds the prompt.
	 *
	 * @since 2.1.0
	 *
	 * @param AccountRepository $accounts The accounts.
	 * @param GrantRepository   $grants   The grants.
	 */
	public function __construct(
		private readonly AccountRepository $accounts,
		private readonly GrantRepository $grants,
	) {
	}

	/**
	 * Hooks the prompt into the admin.
	 *
	 * @since 2.1.0
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'admin_notices', array( $this, 'render' ) );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'dismiss' ) );
	}

	/**
	 * Whether the prompt is for a user now.
	 *
	 * @since 2.1.0
	 *
	 * @param int $user_id The user.
	 * @return bool True for a settings manager who has not dismissed it, while an account is connected and nobody holds a right.
	 */
	public function wanted( int $user_id ): bool {
		return $user_id > 0
			&& user_can( $user_id, Plugin::CAP_MANAGE_SETTINGS )
			&& '1' !== get_user_option( self::OPTION, $user_id )
			&& array() !== $this->accounts->all()
			&& ! $this->grants->any();
	}

	/**
	 * Prints the prompt on the plugin's own screens.
	 *
	 * @since 2.1.0
	 *
	 * @return void
	 */
	public function render(): void {
		$screen = get_current_screen();
		if ( null === $screen || ! Plugin::is_plugin_screen( $screen->base ) || ! $this->wanted( get_current_user_id() ) ) {
			return;
		}
		$url = admin_url( 'admin.php?page=' . Plugin::ACCOUNTS_SLUG ) . '#socdis-accounts-title';
		echo '<div class="notice notice-info socdis-rights-prompt"><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<p><strong>' . esc_html__( 'Only administrators can see Social Dispatch so far.', 'social-dispatch' ) . '</strong> ';
		echo esc_html__( 'Nobody else has been given a right on an account yet, so the menu stays hidden from them. Give a role or a person a right on the Settings screen: “View only” lets them look without changing anything.', 'social-dispatch' ) . '</p>';
		echo '<p><a class="button button-primary" href="' . esc_url( $url ) . '">' . esc_html__( 'Give rights', 'social-dispatch' ) . '</a> ';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" />';
		wp_nonce_field( self::ACTION, '_wpnonce', true );
		echo '<button type="submit" class="button-link">' . esc_html__( 'Dismiss', 'social-dispatch' ) . '</button></p>';
		echo '</form></div>';
	}

	/**
	 * Handles the dismiss form, then returns the user to where they were.
	 *
	 * @since 2.1.0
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
	 * Remembers that the current user dismissed the prompt.
	 *
	 * @since 2.1.0
	 *
	 * @return void
	 */
	public function dismiss_requested(): void {
		check_admin_referer( self::ACTION );
		if ( ! current_user_can( Plugin::CAP_MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'social-dispatch' ), 403 );
		}
		update_user_option( get_current_user_id(), self::OPTION, '1' );
	}
}
