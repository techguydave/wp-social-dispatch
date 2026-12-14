<?php
/**
 * The login of the Instagram API with unified login.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Adapters\Meta;

use SocialDispatch\Adapters\AppCredentials;
use SocialDispatch\Adapters\ConnectException;
use SocialDispatch\Adapters\ConnectRequest;
use SocialDispatch\Adapters\Data;
use SocialDispatch\Adapters\Failure;

/**
 * Runs Meta's unified login for Instagram and lists the accounts it was given.
 *
 * The user logs in with Instagram or with Facebook, picks a business
 * portfolio and the Instagram accounts to share, and the plugin receives one
 * Business Integration System User token for all of them
 * (docs/PLATFORM-CAPABILITIES.md, "Instagram"). The permissions are not
 * sent with the request: they live in a configuration made in the Meta app's
 * dashboard, named here by its ID.
 *
 * @since 0.2.0
 */
final class UnifiedLogin {

	/**
	 * Key the app ID, app secret and configuration ID are stored under.
	 *
	 * Separate from Facebook Pages: unified login needs an app owned by a
	 * business portfolio, which a Pages-only app need not be.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const APP = 'instagram';

	/**
	 * Where the user approves the connection. Meta documents this URL without a version.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	private const DIALOG = 'https://www.facebook.com/dialog/oauth';

	/**
	 * Most pages of results read from the list of Instagram accounts.
	 *
	 * @since 0.2.0
	 * @var int
	 */
	private const MAX_PAGES = 10;

	/**
	 * Sets up the login.
	 *
	 * @since 0.2.0
	 *
	 * @param Graph          $graph Graph API caller for graph.facebook.com.
	 * @param AppCredentials $apps  App credential storage.
	 */
	public function __construct( private readonly Graph $graph, private readonly AppCredentials $apps ) {
	}

	/**
	 * Builds the URL of Meta's login dialog.
	 *
	 * @since 0.2.0
	 *
	 * @param ConnectRequest $request The flow's state and redirect URI.
	 * @return string The URL.
	 * @throws ConnectException When the app or its configuration has not been set up.
	 */
	public function authorize_url( ConnectRequest $request ): string {
		$this->require_app();
		return self::DIALOG . '?' . http_build_query(
			array(
				'client_id'     => $this->apps->id( self::APP ),
				// Replaces `scope`: the configuration holds the permissions and the kind of token.
				'config_id'     => $this->apps->config( self::APP ),
				'redirect_uri'  => $request->redirect_uri,
				'state'         => $request->state,
				'response_type' => 'code',
				// Without it someone already logged in to Facebook is never offered the Instagram login.
				'prompt'        => 'login',
			),
			'',
			'&',
			PHP_QUERY_RFC3986
		);
	}

	/**
	 * Exchanges the authorization code and lists the Instagram accounts the user shared.
	 *
	 * @since 0.2.0
	 *
	 * @param ConnectRequest $request The callback's code, with the redirect URI the flow started with.
	 * @return array{token: string, expires_at: int|null, business_id: string, accounts: list<array{id: string, username: string}>} The token, when it expires (null when it does not), the business portfolio it belongs to, and the accounts.
	 * @throws ConnectException When Meta refuses any step.
	 */
	public function complete( ConnectRequest $request ): array {
		$this->require_app();
		// Sent in the request body so the secret and the code never sit in a URL.
		$answer = $this->graph->data(
			'POST',
			'oauth/access_token',
			array(
				'client_id'     => $this->apps->id( self::APP ),
				'client_secret' => $this->apps->secret( self::APP )->reveal(),
				'redirect_uri'  => $request->redirect_uri,
				'code'          => $request->input( 'code' ),
			)
		);
		if ( $answer instanceof Failure ) {
			// The message is escaped where it is shown.
			$error = ConnectException::from( $answer );
			throw $error;
		}
		$token = Data::str( $answer, 'access_token' );
		if ( '' === $token ) {
			throw new ConnectException( esc_html__( 'Meta did not return an access token. Start again.', 'social-dispatch' ) );
		}
		// The configuration decides whether the token expires; Meta states a lifetime only when it does.
		$life = Data::int( $answer, 'expires_in' );

		// With this token `me` is the system user, so the business is asked for by name. Failing to learn it does not stop the connection: nothing the plugin does today needs it.
		$me       = $this->graph->data( 'GET', 'me', array( 'fields' => 'client_business_id' ), $token );
		$business = $me instanceof Failure ? '' : Data::str( $me, 'client_business_id' );

		return array(
			'token'       => $token,
			'expires_at'  => $life > 0 ? time() + $life : null,
			'business_id' => 1 === preg_match( '/\A\d{1,32}\z/', $business ) ? $business : '',
			'accounts'    => $this->accounts( $token ),
		);
	}

	/**
	 * Lists the Instagram accounts a token was given.
	 *
	 * @since 0.2.0
	 *
	 * @param string $token A Business Integration System User token.
	 * @return list<array{id: string, username: string}> The accounts.
	 * @throws ConnectException When Meta refuses.
	 */
	private function accounts( #[\SensitiveParameter] string $token ): array {
		$accounts = array();
		$params   = array(
			'fields' => 'id,username',
			'limit'  => '100',
		);
		for ( $page = 0; $page < self::MAX_PAGES; $page++ ) {
			$body = $this->graph->data( 'GET', 'me/assigned_instagram_accounts', $params, $token );
			if ( $body instanceof Failure ) {
				// The message is escaped where it is shown.
				$error = ConnectException::from( $body );
				throw $error;
			}
			foreach ( Data::rows( $body, 'data' ) as $row ) {
				$id = Data::str( $row, 'id' );
				if ( 1 !== preg_match( '/\A\d{1,32}\z/', $id ) ) {
					continue;
				}
				$accounts[] = array(
					'id'       => $id,
					'username' => Data::str( $row, 'username' ),
				);
			}
			$after = Data::str( $body, 'paging', 'cursors', 'after' );
			if ( '' === $after || '' === Data::str( $body, 'paging', 'next' ) ) {
				break;
			}
			$params['after'] = $after;
		}
		return $accounts;
	}

	/**
	 * Stops when the app or its configuration has not been set up.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 * @throws ConnectException When the app ID, the app secret or the configuration ID is missing.
	 */
	private function require_app(): void {
		if ( ! $this->apps->has( self::APP ) || '' === $this->apps->config( self::APP ) ) {
			throw new ConnectException( esc_html__( 'Enter the Meta app ID, the app secret and the configuration ID first.', 'social-dispatch' ) );
		}
	}
}
