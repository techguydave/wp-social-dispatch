<?php
/**
 * The OAuth callback.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Admin;

use SocialDispatch\Accounts\ConnectService;
use SocialDispatch\Adapters\ConnectException;
use SocialDispatch\Permissions\Resolver;
use SocialDispatch\Plugin;

/**
 * Receives the user back from a platform (docs/ARCHITECTURE.md, section 9).
 *
 * WordPress routes `admin-post.php?action=socdis_oauth_callback` here only
 * for a logged-in user. The handler then requires `socdis_manage_settings`,
 * a valid nonce inside `state`, and the single-use state record that
 * ConnectService stored for this same user (threat 10).
 *
 * @since 0.2.0
 */
final class OAuthCallback {

	/**
	 * Builds the handler.
	 *
	 * @since 0.2.0
	 *
	 * @param ConnectService $connect  Finishes the flow.
	 * @param Resolver       $resolver Effective grants, flushed when accounts change.
	 */
	public function __construct(
		private readonly ConnectService $connect,
		private readonly Resolver $resolver,
	) {
	}

	/**
	 * Hooks the handler.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function register(): void {
		foreach ( ConnectService::callback_actions() as $action ) {
			add_action( 'admin_post_' . $action, array( $this, 'handle' ) );
		}
	}

	/**
	 * Handles the callback, then returns the user to the accounts screen with a notice.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function handle(): void {
		if ( ! current_user_can( Plugin::CAP_MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'social-dispatch' ), 403 );
		}
		$platform = isset( $_GET['platform'] ) && is_string( $_GET['platform'] ) ? sanitize_key( $_GET['platform'] ) : '';
		// Instagram's address carries the platform in the action instead (ConnectService::SINGLE_PARAMETER).
		$action   = isset( $_GET['action'] ) && is_string( $_GET['action'] ) ? sanitize_key( $_GET['action'] ) : '';
		$platform = ConnectService::callback_platform( $action, $platform );
		$parts    = explode( '.', isset( $_GET['state'] ) && is_string( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '', 2 );
		$user_id  = get_current_user_id();

		if ( 2 !== count( $parts ) || false === wp_verify_nonce( $parts[1], ConnectService::CALLBACK_ACTION . '_' . $platform ) ) {
			self::leave( $user_id, 'error', __( 'The connection attempt has expired or was not started here. Start again.', 'social-dispatch' ) );
		}

		// The code is a short-lived credential: it is passed on untouched and never stored or shown.
		$code = isset( $_GET['code'] ) && is_string( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '';
		if ( '' === $code ) {
			// The platform sends no code when the user pressed Cancel. Its own error text is not shown: anyone can put text in a URL.
			self::leave( $user_id, 'error', __( 'The platform did not grant access. Nothing was connected.', 'social-dispatch' ) );
		}

		try {
			$ids = $this->connect->finish( $platform, $user_id, $parts[0], $code );
		} catch ( ConnectException $e ) {
			self::leave( $user_id, 'error', $e->getMessage() );
		}
		$this->resolver->flush();
		/* translators: %d: number of accounts. */
		self::leave( $user_id, 'success', sprintf( _n( '%d account connected.', '%d accounts connected.', count( $ids ), 'social-dispatch' ), count( $ids ) ) );
	}

	/**
	 * Takes the notice left for a user, if any.
	 *
	 * @since 0.2.0
	 *
	 * @param int $user_id The user.
	 * @return array{type: string, message: string}|null The notice; null when there is none.
	 */
	public static function take_notice( int $user_id ): ?array {
		$notice = get_transient( self::notice_key( $user_id ) );
		if ( ! is_array( $notice ) || ! is_string( $notice['message'] ?? null ) ) {
			return null;
		}
		delete_transient( self::notice_key( $user_id ) );
		return array(
			'type'    => 'success' === ( $notice['type'] ?? '' ) ? 'success' : 'error',
			'message' => $notice['message'],
		);
	}

	/**
	 * Leaves a notice for the user and sends them to the accounts screen.
	 *
	 * @since 0.2.0
	 *
	 * @param int    $user_id The user.
	 * @param string $type    "success" or "error".
	 * @param string $message The notice text.
	 * @return never
	 */
	private static function leave( int $user_id, string $type, string $message ): never {
		set_transient(
			self::notice_key( $user_id ),
			array(
				'type'    => $type,
				'message' => $message,
			),
			MINUTE_IN_SECONDS * 5
		);
		wp_safe_redirect( Plugin::screen_url( Plugin::ACCOUNTS_SLUG ) );
		exit;
	}

	/**
	 * The transient that holds a user's connect notice.
	 *
	 * @since 0.2.0
	 *
	 * @param int $user_id The user.
	 * @return string The transient name.
	 */
	private static function notice_key( int $user_id ): string {
		return 'socdis_connect_notice_' . $user_id;
	}
}
