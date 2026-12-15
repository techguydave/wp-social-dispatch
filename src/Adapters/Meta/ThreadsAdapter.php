<?php
/**
 * The Threads adapter.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Adapters\Meta;

use SocialDispatch\Adapters\Adapter;
use SocialDispatch\Adapters\AppCredentials;
use SocialDispatch\Adapters\AuthStrategy;
use SocialDispatch\Adapters\Capabilities;
use SocialDispatch\Adapters\ConnectedAccount;
use SocialDispatch\Adapters\ConnectException;
use SocialDispatch\Adapters\Connection;
use SocialDispatch\Adapters\ConnectRequest;
use SocialDispatch\Adapters\Content;
use SocialDispatch\Adapters\Data;
use SocialDispatch\Adapters\Failure;
use SocialDispatch\Adapters\Media;
use SocialDispatch\Adapters\PublishResult;
use SocialDispatch\Adapters\Result;
use SocialDispatch\Adapters\Validator;
use SocialDispatch\Targets\Target;

/**
 * Posts to Threads (docs/PLATFORM-CAPABILITIES.md, "Threads").
 *
 * Threads has its own app ID and secret, its own login at threads.com and
 * its own API host. Tokens last 60 days and are renewed here whenever a
 * token older than a week is used, so an account in regular use never
 * needs reconnecting. Threads fetches media itself from the site's public
 * URLs.
 *
 * @since 0.2.0
 */
final class ThreadsAdapter implements Adapter, AuthStrategy {

	/**
	 * Platform slug.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const SLUG = 'threads';

	/**
	 * The only host the adapter calls.
	 *
	 * @since 0.2.0
	 * @var list<string>
	 */
	public const HOSTS = array( 'graph.threads.com' );

	/**
	 * API base URL.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const BASE = 'https://graph.threads.com/v1.0/';

	/**
	 * Base URL of the token endpoints, which sit outside the versioned API.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const TOKEN_BASE = 'https://graph.threads.com/';

	/**
	 * Key the Threads app ID and secret are stored under.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const APP = 'threads';

	/**
	 * Permissions asked for.
	 *
	 * @since 0.2.0
	 * @var list<string>
	 */
	public const SCOPES = array( 'threads_basic', 'threads_content_publish', 'threads_delete' );

	/**
	 * Where the user approves the connection.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	private const DIALOG = 'https://threads.com/oauth/authorize';

	/**
	 * Age at which a token is renewed when used, in seconds. Threads allows it from 24 hours.
	 *
	 * @since 0.2.0
	 * @var int
	 */
	private const REFRESH_AFTER = 7 * DAY_IN_SECONDS;

	/**
	 * Lifetime assumed for a long-lived token when Threads does not state one, in seconds.
	 *
	 * @since 0.2.0
	 * @var int
	 */
	private const TOKEN_LIFE = 60 * DAY_IN_SECONDS;

	/**
	 * The container flow.
	 *
	 * @since 0.2.0
	 * @var ContainerFlow
	 */
	private readonly ContainerFlow $flow;

	/**
	 * Sets up the adapter.
	 *
	 * @since 0.2.0
	 *
	 * @param Graph          $graph  Caller for the versioned API, sending tokens as parameters.
	 * @param Graph          $tokens Caller for the token endpoints.
	 * @param AppCredentials $apps   App credential storage.
	 */
	public function __construct( private readonly Graph $graph, private readonly Graph $tokens, private readonly AppCredentials $apps ) {
		$this->flow = new ContainerFlow( $graph, 'threads', 'threads_publish', 'status', 'error_message' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.2.0
	 */
	public function slug(): string {
		return self::SLUG;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.2.0
	 */
	public function name(): string {
		return __( 'Threads', 'social-dispatch' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.2.0
	 */
	public function capabilities(): Capabilities {
		return new Capabilities(
			text_limit: 500,
			text_unit: Capabilities::UNIT_THREADS,
			max_media: 20,
			max_videos: 20,
			mix_media: true,
			image_types: array( 'image/jpeg', 'image/png' ),
			video_types: array( 'video/mp4', 'video/quicktime' ),
			image_bytes: 8_000_000,
			video_bytes: 1_000_000_000,
			alt_limit: 1000,
			can_delete: true,
			async: true,
			needs_public_media: true,
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.2.0
	 */
	public function auth(): AuthStrategy {
		return $this;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.2.0
	 */
	public function type(): string {
		return AuthStrategy::OAUTH;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.2.0
	 */
	public function fields(): array {
		return array();
	}

	/**
	 * How to set this platform up, as docs/CONNECTING-ACCOUNTS.md has it, for the connect form.
	 *
	 * @since 0.2.0
	 *
	 * @return array{intro: string, steps: list<string>, notes: list<string>, link: array{url: string, label: string}|null} The steps, in words for the site's administrator.
	 */
	public function setup(): array {
		return array(
			'intro' => __( 'Threads needs an app of your own with its own Threads app ID and secret, separate from Facebook\'s, although you create it in the same place. The site must be on HTTPS, and media must be reachable from the internet without a login.', 'social-dispatch' ),
			'steps' => array(
				__( 'Open Meta for Developers with the link above, create an app (or open your existing one) and add the Access the Threads API use case.', 'social-dispatch' ),
				__( 'In that use case\'s settings, add the redirect address shown below to the Redirect Callback URLs. It must match character for character.', 'social-dispatch' ),
				__( 'Under App settings, Basic, copy the Threads App ID and Threads App secret (not the Facebook ones), enter them below and save.', 'social-dispatch' ),
				__( 'Until the app has been through App Review, only Threads testers can connect: under App roles, Roles, add your Threads account as a Threads Tester, then accept the invitation in Threads under Settings, Account, Website permissions, Invites.', 'social-dispatch' ),
				__( 'Choose Continue to Threads and approve in Threads.', 'social-dispatch' ),
			),
			'notes' => array(
				__( 'Permissions asked for: threads_basic, threads_content_publish and threads_delete. The login lasts 60 days and is renewed automatically whenever the account posts, so an account in regular use does not need reconnecting; one left unused for 60 days does.', 'social-dispatch' ),
				__( 'Limits: 500 characters (emoji count as more than one); JPEG or PNG images up to 8 MB and video up to 1 GB; 2 to 20 items make a carousel. A text post\'s link becomes its preview card. Threads allows 250 posts and 100 deletes a day per account. Posts cannot be edited.', 'social-dispatch' ),
			),
			'link'  => array(
				'url'   => 'https://developers.facebook.com/apps/creation/',
				'label' => __( 'Create the app at Meta for Developers', 'social-dispatch' ),
			),
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.2.0
	 */
	public function app(): string {
		return self::APP;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.2.0
	 */
	public function app_config(): ?array {
		return null;
	}

	/**
	 * Builds the URL of Threads' authorization window.
	 *
	 * Threads documents no PKCE parameters, so the flow rests on the
	 * single-use state (ARCHITECTURE.md section 9).
	 *
	 * @since 0.2.0
	 *
	 * @param ConnectRequest $request The flow's state and redirect URI.
	 * @return string The URL.
	 * @throws ConnectException When no Threads app has been set up.
	 */
	public function authorize_url( ConnectRequest $request ): string {
		$this->require_app();
		return self::DIALOG . '?' . http_build_query(
			array(
				'client_id'     => $this->apps->id( self::APP ),
				'redirect_uri'  => $request->redirect_uri,
				'scope'         => implode( ',', self::SCOPES ),
				'response_type' => 'code',
				'state'         => $request->state,
			),
			'',
			'&',
			PHP_QUERY_RFC3986
		);
	}

	/**
	 * Exchanges the code for a 60-day token and reads the profile.
	 *
	 * @since 0.2.0
	 *
	 * @param ConnectRequest $request The callback.
	 * @return list<ConnectedAccount> The account.
	 * @throws ConnectException When Threads refuses any step.
	 */
	public function complete( ConnectRequest $request ): array {
		$this->require_app();
		$secret = $this->apps->secret( self::APP )->reveal();
		$short  = self::answer(
			$this->tokens->data(
				'POST',
				'oauth/access_token',
				array(
					'client_id'     => $this->apps->id( self::APP ),
					'client_secret' => $secret,
					'grant_type'    => 'authorization_code',
					'redirect_uri'  => $request->redirect_uri,
					'code'          => $request->input( 'code' ),
				)
			)
		);
		$long   = self::answer(
			$this->tokens->data(
				'GET',
				'access_token',
				array(
					'grant_type'    => 'th_exchange_token',
					'client_secret' => $secret,
				),
				Data::str( $short, 'access_token' )
			)
		);
		$token  = Data::str( $long, 'access_token' );
		// The ID is read here as a string: the token answer gives it as a number too large for some JSON parsers.
		$me = self::answer( $this->graph->data( 'GET', 'me', array( 'fields' => 'id,username' ), $token ) );
		$id = Data::str( $me, 'id' );
		if ( '' === $token || 1 !== preg_match( '/\A\d{1,32}\z/', $id ) ) {
			throw new ConnectException( esc_html__( 'Threads did not return a usable account. Start again.', 'social-dispatch' ) );
		}
		$name = Data::str( $me, 'username' );
		$life = Data::int( $long, 'expires_in' );
		return array(
			new ConnectedAccount(
				$id,
				'' === $name ? $id : '@' . $name,
				array(
					'access_token' => $token,
					'refreshed_at' => (string) time(),
				),
				time() + ( $life > 0 ? $life : self::TOKEN_LIFE )
			),
		);
	}

	/**
	 * Checks content against this platform's limits.
	 *
	 * @since 0.2.0
	 *
	 * @param Content $content What would be posted.
	 * @return list<string> Problems, in words for the author; empty when it can be sent.
	 */
	public function validate( Content $content ): array {
		return Validator::problems( $content, $this->capabilities(), self::text( $content ) );
	}

	/**
	 * Starts a text, image, video or carousel post.
	 *
	 * @since 0.2.0
	 *
	 * @param Content    $content    What to post.
	 * @param Connection $connection The account.
	 * @return PublishResult Done, or pending while Threads fetches the media.
	 */
	public function publish( Content $content, Connection $connection ): PublishResult {
		$user  = $connection->account->remote_id;
		$token = $this->token( $connection );
		$text  = self::text( $content );
		$media = $content->media;

		if ( array() === $media ) {
			$params = array(
				'media_type' => 'TEXT',
				'text'       => $text,
			);
			// A link gets a preview card only on a text post; when it is the whole text, Threads makes the card itself.
			if ( '' !== $content->link && $text !== $content->link ) {
				$params['link_attachment'] = $content->link;
			}
			return $this->finished( $this->flow->single( $user, $token, $params ), $token );
		}
		if ( 1 === count( $media ) ) {
			return $this->finished( $this->flow->single( $user, $token, self::item( $media[0] ) + array( 'text' => $text ) ), $token );
		}
		return $this->finished( $this->flow->carousel( $user, $token, array_values( array_map( array( self::class, 'item' ), $media ) ), array( 'text' => $text ) ), $token );
	}

	/**
	 * Continues a post that was waiting for its media to be processed.
	 *
	 * @since 0.2.0
	 *
	 * @param Target     $target     The target, with the flow's state.
	 * @param Connection $connection The account.
	 * @return PublishResult The outcome.
	 */
	public function poll_status( Target $target, Connection $connection ): PublishResult {
		$token = $this->token( $connection );
		return $this->finished( $this->flow->advance( $connection->account->remote_id, $token, $target->remote_state ?? array() ), $token );
	}

	/**
	 * Refuses: this platform has no way to edit a post.
	 *
	 * @since 0.2.0
	 *
	 * @param Target     $target     The target with the live post.
	 * @param Content    $content    The new content.
	 * @param Connection $connection The account.
	 * @return Result Always a failure that says to delete and send again.
	 */
	public function edit( Target $target, Content $content, Connection $connection ): Result {
		unset( $target, $content, $connection );
		return Result::failed( Failure::permanent( __( 'Threads posts cannot be edited. Delete the post and send it again.', 'social-dispatch' ) ) );
	}

	/**
	 * Deletes a post. A post that is already gone counts as deleted.
	 *
	 * @since 0.2.0
	 *
	 * @param Target     $target     The target with the live post.
	 * @param Connection $connection The account.
	 * @return Result The outcome.
	 */
	public function delete( Target $target, Connection $connection ): Result {
		$id = $target->remote_id ?? '';
		if ( 1 !== preg_match( '/\A\d{1,32}\z/', $id ) ) {
			return Result::failed( Failure::permanent( __( 'This post has no usable Threads ID.', 'social-dispatch' ) ) );
		}
		$response = $this->graph->call( 'DELETE', $id, array(), $this->token( $connection ) );
		if ( $response instanceof Failure ) {
			return Result::failed( $response );
		}
		if ( $response->ok() && array() === Data::arr( $response->json(), 'error' ) ) {
			return Result::ok();
		}
		// Code 100 with subcode 33 means "no such object, or no permission". If the token still works for the account, the post is what is gone.
		if ( 100 === Graph::code( $response ) && 33 === Graph::subcode( $response ) && $this->check_health( $connection )->is_ok() ) {
			return Result::ok();
		}
		return Result::failed( Graph::failure( $response ) );
	}

	/**
	 * Checks that the stored token still works for the account, and reads how much of the daily post and delete allowances is used.
	 *
	 * Reading the token also renews it when it is due, which is what keeps an
	 * idle account from expiring. A failed quota read is not a failed check:
	 * the token already proved itself.
	 *
	 * @since 0.2.0
	 *
	 * @param Connection $connection The account.
	 * @return Result Ok, with the quota when Threads reported it, or why not.
	 */
	public function check_health( Connection $connection ): Result {
		$token  = $this->token( $connection );
		$answer = $this->graph->data( 'GET', $connection->account->remote_id, array( 'fields' => 'id' ), $token );
		if ( $answer instanceof Failure ) {
			return Result::failed( $answer );
		}
		$limit = $this->graph->data( 'GET', $connection->account->remote_id . '/threads_publishing_limit', array( 'fields' => 'quota_usage,config,delete_quota_usage,delete_config' ), $token );
		$row   = $limit instanceof Failure ? array() : ( Data::rows( $limit, 'data' )[0] ?? array() );
		$quota = array();
		if ( Data::int( $row, 'config', 'quota_total' ) > 0 ) {
			$quota['posts_used']  = Data::int( $row, 'quota_usage' );
			$quota['posts_total'] = Data::int( $row, 'config', 'quota_total' );
		}
		if ( Data::int( $row, 'delete_config', 'quota_total' ) > 0 ) {
			$quota['deletes_used']  = Data::int( $row, 'delete_quota_usage' );
			$quota['deletes_total'] = Data::int( $row, 'delete_config', 'quota_total' );
		}
		return array() === $quota ? Result::ok() : Result::ok( array( 'quota' => $quota ) );
	}

	/**
	 * Adds the public link to a finished post.
	 *
	 * @since 0.2.0
	 *
	 * @param PublishResult $result What the container flow returned.
	 * @param string        $token  Access token.
	 * @return PublishResult The same result, with the post's link when it is done.
	 */
	private function finished( PublishResult $result, #[\SensitiveParameter] string $token ): PublishResult {
		if ( ! $result->is_done() ) {
			return $result;
		}
		// The post is out whatever this says, so a failure here only costs the link.
		$answer = $this->graph->data( 'GET', $result->remote_id, array( 'fields' => 'permalink' ), $token );
		$link   = $answer instanceof Failure ? '' : Data::str( $answer, 'permalink' );
		if ( 1 !== preg_match( '~\Ahttps://(?:www\.)?threads\.(?:com|net)/~', $link ) ) {
			$link = '';
		}
		return PublishResult::done( $result->remote_id, $link );
	}

	/**
	 * The account's token, renewed first when it is more than a week old.
	 *
	 * A failed renewal is not an error by itself: the current token is
	 * still tried, and Threads says so if it is dead.
	 *
	 * @since 0.2.0
	 *
	 * @param Connection $connection The account.
	 * @return string The token to use.
	 */
	private function token( Connection $connection ): string {
		$token = $connection->credential( 'access_token' );
		if ( time() - (int) $connection->credential( 'refreshed_at' ) < self::REFRESH_AFTER ) {
			return $token;
		}
		$answer = $this->tokens->data( 'GET', 'refresh_access_token', array( 'grant_type' => 'th_refresh_token' ), $token );
		$fresh  = $answer instanceof Failure ? '' : Data::str( $answer, 'access_token' );
		if ( $answer instanceof Failure || '' === $fresh ) {
			return $token;
		}
		$life = Data::int( $answer, 'expires_in' );
		$connection->update(
			array(
				'access_token' => $fresh,
				'refreshed_at' => (string) time(),
			),
			time() + ( $life > 0 ? $life : self::TOKEN_LIFE )
		);
		return $fresh;
	}

	/**
	 * The text as Threads gets it: on a text post the link becomes the preview card, otherwise it is part of the text.
	 *
	 * @since 0.2.0
	 *
	 * @param Content $content The content.
	 * @return string The text.
	 */
	private static function text( Content $content ): string {
		return array() === $content->media && '' !== trim( $content->text ) ? trim( $content->text ) : $content->text_with_link();
	}

	/**
	 * Parameters of one media item's container.
	 *
	 * @since 0.2.0
	 *
	 * @param Media $item The item.
	 * @return array<string, string> The parameters.
	 */
	private static function item( Media $item ): array {
		$params = $item->is_video()
			? array(
				'media_type' => 'VIDEO',
				'video_url'  => $item->url,
			)
			: array(
				'media_type' => 'IMAGE',
				'image_url'  => $item->url,
			);
		return '' === $item->alt ? $params : $params + array( 'alt_text' => $item->alt );
	}

	/**
	 * Unwraps an answer during connecting.
	 *
	 * @since 0.2.0
	 *
	 * @param array<mixed>|Failure $answer What Threads said.
	 * @return array<mixed> The answer.
	 * @throws ConnectException When it is a failure.
	 */
	private static function answer( array|Failure $answer ): array {
		if ( $answer instanceof Failure ) {
			// The message is escaped where it is shown.
			$error = ConnectException::from( $answer );
			throw $error;
		}
		return $answer;
	}

	/**
	 * Stops when the Threads app has not been set up.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 * @throws ConnectException When the app ID or secret is missing.
	 */
	private function require_app(): void {
		if ( ! $this->apps->has( self::APP ) ) {
			throw new ConnectException( esc_html__( 'Enter the Threads app ID and app secret first.', 'social-dispatch' ) );
		}
	}
}
