<?php
/**
 * Facebook Login, shared by the Facebook Pages and Instagram adapters.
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
 * Runs the authorization-code flow of one Meta app and lists the Pages it was given.
 *
 * Facebook Pages and Instagram use the same Meta app and the same login
 * (docs/PLATFORM-CAPABILITIES.md); they differ in the permissions they ask
 * for and in which token they keep.
 *
 * @since 0.2.0
 */
final class MetaLogin {

	/**
	 * Graph API version, the only place it is written.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const VERSION = 'v27.0';

	/**
	 * Graph API base URL.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const BASE = 'https://graph.facebook.com/' . self::VERSION . '/';

	/**
	 * The only host the Facebook and Instagram adapters call.
	 *
	 * @since 0.2.0
	 * @var list<string>
	 */
	public const HOSTS = array( 'graph.facebook.com' );

	/**
	 * Key the app ID and secret are stored under.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const APP = 'meta';

	/**
	 * Where the user approves the connection.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	private const DIALOG = 'https://www.facebook.com/' . self::VERSION . '/dialog/oauth';

	/**
	 * Lifetime assumed for a long-lived user token when Meta does not state one, in seconds.
	 *
	 * @since 0.2.0
	 * @var int
	 */
	private const USER_TOKEN_LIFE = 60 * DAY_IN_SECONDS;

	/**
	 * Most pages of results read from the list of Pages.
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
	 * Builds the URL of Facebook's login dialog.
	 *
	 * @since 0.2.0
	 *
	 * @param ConnectRequest $request The flow's state, redirect URI and PKCE verifier.
	 * @param string[]       $scopes  Permissions to ask for.
	 * @return string The URL.
	 * @throws ConnectException When no app has been set up.
	 */
	public function authorize_url( ConnectRequest $request, array $scopes ): string {
		$this->require_app();
		return self::DIALOG . '?' . http_build_query(
			array(
				'client_id'             => $this->apps->id( self::APP ),
				'redirect_uri'          => $request->redirect_uri,
				'state'                 => $request->state,
				'response_type'         => 'code',
				'scope'                 => implode( ',', $scopes ),
				// Honoured in Meta's OIDC code flow; harmless where it is not. The state check does not depend on it.
				'code_challenge'        => $request->challenge(),
				'code_challenge_method' => 'S256',
			),
			'',
			'&',
			PHP_QUERY_RFC3986
		);
	}

	/**
	 * Exchanges the authorization code and lists the Pages the user chose.
	 *
	 * @since 0.2.0
	 *
	 * @param ConnectRequest $request The callback's code, with the redirect URI and verifier the flow started with.
	 * @return array{token: string, expires_at: int, pages: list<array{id: string, name: string, token: string, instagram_id: string, instagram_name: string}>} The long-lived user token, when it expires, and the Pages.
	 * @throws ConnectException When Meta refuses any step.
	 */
	public function complete( ConnectRequest $request ): array {
		$this->require_app();
		$app = array(
			'client_id'     => $this->apps->id( self::APP ),
			'client_secret' => $this->apps->secret( self::APP )->reveal(),
		);

		// Sent in the request body so the secret and the code never sit in a URL.
		$short = $this->graph->data(
			'POST',
			'oauth/access_token',
			$app + array(
				'redirect_uri'  => $request->redirect_uri,
				'code'          => $request->input( 'code' ),
				'code_verifier' => $request->verifier,
			)
		);
		$short = self::token_of( $short );

		$long  = $this->graph->data(
			'POST',
			'oauth/access_token',
			$app + array(
				'grant_type'        => 'fb_exchange_token',
				'fb_exchange_token' => $short,
			)
		);
		$token = self::token_of( $long );
		$life  = is_array( $long ) ? Data::int( $long, 'expires_in' ) : 0;

		return array(
			'token'      => $token,
			'expires_at' => time() + ( $life > 0 ? $life : self::USER_TOKEN_LIFE ),
			'pages'      => $this->pages( $token ),
		);
	}

	/**
	 * Lists the Pages a user token can post to.
	 *
	 * @since 0.2.0
	 *
	 * @param string $token A user access token.
	 * @return list<array{id: string, name: string, token: string, instagram_id: string, instagram_name: string}> The Pages.
	 * @throws ConnectException When Meta refuses.
	 */
	private function pages( #[\SensitiveParameter] string $token ): array {
		$pages  = array();
		$params = array(
			'fields' => 'id,name,access_token,tasks,instagram_business_account{id,username}',
			'limit'  => '100',
		);
		for ( $page = 0; $page < self::MAX_PAGES; $page++ ) {
			$body = $this->graph->data( 'GET', 'me/accounts', $params, $token );
			if ( $body instanceof Failure ) {
				// The message is escaped where it is shown.
				$error = ConnectException::from( $body );
				throw $error;
			}
			foreach ( Data::rows( $body, 'data' ) as $row ) {
				$id         = Data::str( $row, 'id' );
				$page_token = Data::str( $row, 'access_token' );
				$tasks      = Data::arr( $row, 'tasks' );
				// Without the task Meta would refuse every post, so the Page is left out now rather than failing later.
				if ( 1 !== preg_match( '/\A\d{1,32}\z/', $id ) || '' === $page_token || ( array() !== $tasks && ! in_array( 'CREATE_CONTENT', $tasks, true ) ) ) {
					continue;
				}
				$instagram = Data::str( $row, 'instagram_business_account', 'id' );
				$pages[]   = array(
					'id'             => $id,
					'name'           => Data::str( $row, 'name' ),
					'token'          => $page_token,
					'instagram_id'   => 1 === preg_match( '/\A\d{1,32}\z/', $instagram ) ? $instagram : '',
					'instagram_name' => Data::str( $row, 'instagram_business_account', 'username' ),
				);
			}
			$after = Data::str( $body, 'paging', 'cursors', 'after' );
			if ( '' === $after || '' === Data::str( $body, 'paging', 'next' ) ) {
				break;
			}
			$params['after'] = $after;
		}
		return $pages;
	}

	/**
	 * Reads the access token out of a token answer.
	 *
	 * @since 0.2.0
	 *
	 * @param array<mixed>|Failure $answer What the token endpoint said.
	 * @return string The token.
	 * @throws ConnectException When there is none.
	 */
	private static function token_of( array|Failure $answer ): string {
		if ( $answer instanceof Failure ) {
			// The message is escaped where it is shown.
			$error = ConnectException::from( $answer );
			throw $error;
		}
		$token = Data::str( $answer, 'access_token' );
		if ( '' === $token ) {
			throw new ConnectException( esc_html__( 'Facebook did not return an access token. Start again.', 'social-dispatch' ) );
		}
		return $token;
	}

	/**
	 * Stops when the Meta app has not been set up.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 * @throws ConnectException When the app ID or secret is missing.
	 */
	private function require_app(): void {
		if ( ! $this->apps->has( self::APP ) ) {
			throw new ConnectException( esc_html__( 'Enter the Meta app ID and app secret first.', 'social-dispatch' ) );
		}
	}
}
