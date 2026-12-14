<?php
/**
 * The Facebook Pages adapter.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Adapters\Meta;

use SocialDispatch\Adapters\Adapter;
use SocialDispatch\Adapters\AuthStrategy;
use SocialDispatch\Adapters\Capabilities;
use SocialDispatch\Adapters\ConnectedAccount;
use SocialDispatch\Adapters\ConnectException;
use SocialDispatch\Adapters\Connection;
use SocialDispatch\Adapters\ConnectRequest;
use SocialDispatch\Adapters\Content;
use SocialDispatch\Adapters\Data;
use SocialDispatch\Adapters\Failure;
use SocialDispatch\Adapters\PublishResult;
use SocialDispatch\Adapters\Result;
use SocialDispatch\Adapters\Validator;
use SocialDispatch\Targets\Target;

/**
 * Posts to Facebook Pages through the Pages API (docs/PLATFORM-CAPABILITIES.md, "Facebook Pages").
 *
 * Each connected account is one Page with its own Page token, which does
 * not expire. Media is handed to Facebook as public URLs of the site's own
 * uploads. Facebook's native scheduling is never used, so permissions are
 * re-checked when a post is sent.
 *
 * @since 0.2.0
 */
final class FacebookAdapter implements Adapter, AuthStrategy {

	/**
	 * Platform slug.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const SLUG = 'facebook';

	/**
	 * Permissions asked for.
	 *
	 * `business_management` is what lets Pages inside a business portfolio
	 * show up in the list. `publish_video` is not asked for: Meta keeps it for
	 * live video, rejects it as an invalid scope on apps without that use, and
	 * its Video API guide lists only the three Page permissions for publishing
	 * a video to a Page.
	 *
	 * @since 0.2.0
	 * @var list<string>
	 */
	public const SCOPES = array( 'pages_show_list', 'pages_read_engagement', 'pages_manage_posts', 'business_management' );

	/**
	 * Sets up the adapter.
	 *
	 * @since 0.2.0
	 *
	 * @param Graph     $graph Graph API caller for graph.facebook.com.
	 * @param MetaLogin $login Facebook Login.
	 */
	public function __construct( private readonly Graph $graph, private readonly MetaLogin $login ) {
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
		return __( 'Facebook Pages', 'social-dispatch' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.2.0
	 */
	public function capabilities(): Capabilities {
		return new Capabilities(
			text_limit: 63206,
			max_media: 10,
			max_videos: 1,
			image_types: array( 'image/jpeg', 'image/png', 'image/gif', 'image/bmp', 'image/tiff' ),
			video_types: array( 'video/mp4', 'video/quicktime' ),
			image_bytes: 10_000_000,
			video_bytes: 1_000_000_000,
			alt_limit: 1000,
			can_edit: true,
			can_delete: true,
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
	 * How to set this platform up, as the README has it, for the connect form.
	 *
	 * @since 0.2.0
	 *
	 * @return array{intro: string, steps: list<string>, notes: list<string>, link: array{url: string, label: string}|null} The steps, in words for the site's administrator.
	 */
	public function setup(): array {
		// Meta checks the redirect address's host against the app's domains, so the guide names this site's own.
		$domain = (string) wp_parse_url( admin_url(), PHP_URL_HOST );
		return array(
			'intro' => __( 'Facebook Pages needs a Meta app of your own, shared with Instagram. You create it once in your own Meta developer account; it stays private to you and needs no App Review as long as only people with a role on the app use it for Pages they manage. The site must be on HTTPS, and media must be reachable from the internet without a login.', 'social-dispatch' ),
			'steps' => array(
				__( 'Open Meta for Developers with the link above, register as a developer if asked, and choose Create app. When asked what the app is for, pick the use case for managing Pages and, if you want Instagram, the one for managing content on Instagram (the Instagram API with Facebook Login). Meta renames these screens from time to time; you are looking for the option that mentions Pages.', 'social-dispatch' ),
				sprintf(
					/* translators: %s: this site's domain name, for example example.org. */
					__( 'Under App settings, Basic, add %s to App domains and save. If Meta refuses the domain, first choose Add platform at the bottom of that page, pick Website and enter this site\'s address as the Site URL.', 'social-dispatch' ),
					$domain
				),
				__( 'In the app\'s dashboard, under the Facebook Login settings (Facebook Login for Business on some apps), check that Client OAuth login and Web OAuth login are on, add the redirect address shown below to Valid OAuth Redirect URIs and save. It must match character for character, including everything after the question mark.', 'social-dispatch' ),
				__( 'Under App settings, Basic, copy the App ID and App secret, enter them below and save. Facebook Pages and Instagram use the same pair, so you do this once.', 'social-dispatch' ),
				__( 'Switch the app from Development to Live mode before real use. Posts made by an app in Development mode are visible only to people with a role on the app, and become public when you switch, so delete test posts first.', 'social-dispatch' ),
				__( 'Choose Continue to Facebook Pages. Facebook asks you to log in and to pick the Pages to share. You must be able to create content on each Page.', 'social-dispatch' ),
				__( 'Every Page you pick becomes its own account here. Label them and set their grants.', 'social-dispatch' ),
			),
			'notes' => array(
				__( 'Permissions asked for: pages_show_list, pages_read_engagement, pages_manage_posts and business_management (the last is what lets Pages inside a business portfolio appear). If Facebook answers "Invalid Scopes", add the named permission to the app under Use cases, Customize. One Page token is kept per Page and your personal token is discarded. Page tokens do not expire, but stop working if you change your Facebook password, lose your role on the Page or remove the app; the account is then marked as needing reconnection.', 'social-dispatch' ),
				__( 'Limits: text, a link (Facebook builds the preview), up to 10 photos, or one video. Photos and video cannot be mixed in one post.', 'social-dispatch' ),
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
		return MetaLogin::APP;
	}

	/**
	 * Builds the URL of Facebook's login dialog.
	 *
	 * @since 0.2.0
	 *
	 * @param ConnectRequest $request The flow's state, redirect URI and PKCE verifier.
	 * @return string The URL.
	 * @throws ConnectException When no Meta app has been set up.
	 */
	public function authorize_url( ConnectRequest $request ): string {
		return $this->login->authorize_url( $request, self::SCOPES );
	}

	/**
	 * Connects every Page the user selected in Facebook's dialog.
	 *
	 * @since 0.2.0
	 *
	 * @param ConnectRequest $request The callback.
	 * @return list<ConnectedAccount> One account per Page, each with its own Page token.
	 * @throws ConnectException When Facebook refuses or gives no Page.
	 */
	public function complete( ConnectRequest $request ): array {
		$accounts = array();
		foreach ( $this->login->complete( $request )['pages'] as $page ) {
			// Only the Page token is kept: it cannot act on anything but its own Page.
			$accounts[] = new ConnectedAccount( $page['id'], $page['name'], array( 'access_token' => $page['token'] ) );
		}
		if ( array() === $accounts ) {
			throw new ConnectException( esc_html__( 'Facebook did not give access to any Page. In Facebook\'s dialog, select the Pages to post to; you must be able to create content on them.', 'social-dispatch' ) );
		}
		return $accounts;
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
	 * Publishes a text, link, photo, multi-photo or video post.
	 *
	 * @since 0.2.0
	 *
	 * @param Content    $content    What to post.
	 * @param Connection $connection The Page.
	 * @return PublishResult The outcome.
	 */
	public function publish( Content $content, Connection $connection ): PublishResult {
		$page   = $connection->account->remote_id;
		$token  = $connection->credential( 'access_token' );
		$text   = self::text( $content );
		$videos = $content->videos();
		$images = $content->images();

		if ( array() !== $videos ) {
			return $this->created(
				$this->graph->data(
					'POST',
					$page . '/videos',
					array(
						'file_url'    => $videos[0]->url,
						'description' => $text,
					),
					$token
				),
				'id'
			);
		}

		if ( 1 === count( $images ) ) {
			return $this->created( $this->graph->data( 'POST', $page . '/photos', self::photo( $images[0]->url, $images[0]->alt ) + array( 'caption' => $text ), $token ), 'post_id' );
		}

		$params = array( 'message' => $text );
		if ( array() === $images && '' !== $content->link ) {
			$params['link'] = $content->link;
		}
		$attached = array();
		foreach ( $images as $image ) {
			// Uploaded unpublished, then attached to one feed post.
			$photo = $this->graph->data( 'POST', $page . '/photos', self::photo( $image->url, $image->alt ) + array( 'published' => 'false' ), $token );
			if ( $photo instanceof Failure ) {
				return PublishResult::failed( $photo );
			}
			$attached[] = array( 'media_fbid' => Data::str( $photo, 'id' ) );
		}
		if ( array() !== $attached ) {
			$params['attached_media'] = (string) wp_json_encode( $attached );
		}
		return $this->created( $this->graph->data( 'POST', $page . '/feed', $params, $token ), 'id' );
	}

	/**
	 * Nothing is ever pending here: posts are published in one step.
	 *
	 * @since 0.2.0
	 *
	 * @param Target     $target     The target.
	 * @param Connection $connection The account.
	 * @return PublishResult Always a failure.
	 */
	public function poll_status( Target $target, Connection $connection ): PublishResult {
		unset( $target, $connection );
		return PublishResult::failed( Failure::permanent( __( 'Facebook has no pending posts to check.', 'social-dispatch' ) ) );
	}

	/**
	 * Changes a post's text. Facebook allows this only for posts this app made, and never for media.
	 *
	 * @since 0.2.0
	 *
	 * @param Target     $target     The target with the live post.
	 * @param Content    $content    The new content.
	 * @param Connection $connection The Page.
	 * @return Result The outcome.
	 */
	public function edit( Target $target, Content $content, Connection $connection ): Result {
		$id = self::post_id( $target );
		if ( null === $id ) {
			return Result::failed( Failure::permanent( __( 'This post has no usable Facebook ID.', 'social-dispatch' ) ) );
		}
		$answer = $this->graph->data( 'POST', $id, array( 'message' => self::text( $content ) ), $connection->credential( 'access_token' ) );
		return $answer instanceof Failure ? Result::failed( $answer ) : Result::ok();
	}

	/**
	 * Deletes a post. A post that is already gone counts as deleted.
	 *
	 * @since 0.2.0
	 *
	 * @param Target     $target     The target with the live post.
	 * @param Connection $connection The Page.
	 * @return Result The outcome.
	 */
	public function delete( Target $target, Connection $connection ): Result {
		$id = self::post_id( $target );
		if ( null === $id ) {
			return Result::failed( Failure::permanent( __( 'This post has no usable Facebook ID.', 'social-dispatch' ) ) );
		}
		$response = $this->graph->call( 'DELETE', $id, array(), $connection->credential( 'access_token' ) );
		if ( $response instanceof Failure ) {
			return Result::failed( $response );
		}
		if ( $response->ok() && array() === Data::arr( $response->json(), 'error' ) ) {
			return Result::ok();
		}
		// Code 100 with subcode 33 means "no such object, or no permission". If the token still works for the Page, the post is what is gone.
		if ( 100 === Graph::code( $response ) && 33 === Graph::subcode( $response ) && $this->check_health( $connection )->is_ok() ) {
			return Result::ok();
		}
		return Result::failed( Graph::failure( $response ) );
	}

	/**
	 * Checks that the stored token still works for the account.
	 *
	 * @since 0.2.0
	 *
	 * @param Connection $connection The account.
	 * @return Result Ok, or why not.
	 */
	public function check_health( Connection $connection ): Result {
		$answer = $this->graph->data( 'GET', $connection->account->remote_id, array( 'fields' => 'id' ), $connection->credential( 'access_token' ) );
		return $answer instanceof Failure ? Result::failed( $answer ) : Result::ok();
	}

	/**
	 * The text as Facebook gets it: a link is its own field on a post without media, and part of the text otherwise.
	 *
	 * @since 0.2.0
	 *
	 * @param Content $content The content.
	 * @return string The text.
	 */
	private static function text( Content $content ): string {
		return array() === $content->media ? trim( $content->text ) : $content->text_with_link();
	}

	/**
	 * Parameters of one photo.
	 *
	 * @since 0.2.0
	 *
	 * @param string $url Public URL of the image.
	 * @param string $alt Alternative text.
	 * @return array<string, string> The parameters.
	 */
	private static function photo( string $url, string $alt ): array {
		return '' === $alt ? array( 'url' => $url ) : array(
			'url'             => $url,
			'alt_text_custom' => $alt,
		);
	}

	/**
	 * Turns a create answer into a result.
	 *
	 * @since 0.2.0
	 *
	 * @param array<mixed>|Failure $answer What Facebook said.
	 * @param string               $field  The field holding the post's ID.
	 * @return PublishResult The outcome.
	 */
	private function created( array|Failure $answer, string $field ): PublishResult {
		if ( $answer instanceof Failure ) {
			return PublishResult::failed( $answer );
		}
		$id = Data::str( $answer, $field );
		// A success without a usable ID is not trusted (threat 22).
		if ( 1 !== preg_match( '/\A[A-Za-z0-9_]{1,128}\z/', $id ) ) {
			return PublishResult::failed( Failure::permanent( __( 'Facebook accepted the post but did not return its ID. Check the Page before sending again.', 'social-dispatch' ) ) );
		}
		return PublishResult::done( $id, 'https://www.facebook.com/' . $id );
	}

	/**
	 * A target's post ID, if it is safe to put in a URL path.
	 *
	 * @since 0.2.0
	 *
	 * @param Target $target The target.
	 * @return string|null The ID; null when missing or malformed.
	 */
	private static function post_id( Target $target ): ?string {
		$id = $target->remote_id ?? '';
		return 1 === preg_match( '/\A[A-Za-z0-9_]{1,128}\z/', $id ) ? $id : null;
	}
}
