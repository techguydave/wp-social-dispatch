<?php
/**
 * The Instagram adapter.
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
use SocialDispatch\Adapters\Media;
use SocialDispatch\Adapters\PublishResult;
use SocialDispatch\Adapters\Result;
use SocialDispatch\Adapters\Validator;
use SocialDispatch\Targets\Target;

/**
 * Posts to Instagram professional accounts (docs/PLATFORM-CAPABILITIES.md, "Instagram").
 *
 * Uses the Instagram API with Facebook Login: the same Meta app as
 * Facebook Pages. Each account keeps the long-lived user token, because
 * deleting needs a user token; it lasts about 60 days and cannot be
 * renewed silently, so the account's expiry is recorded when it connects.
 * Instagram fetches media itself from the site's public URLs.
 *
 * @since 0.2.0
 */
final class InstagramAdapter implements Adapter, AuthStrategy {

	/**
	 * Platform slug.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const SLUG = 'instagram';

	/**
	 * Permissions asked for.
	 *
	 * @since 0.2.0
	 * @var list<string>
	 */
	public const SCOPES = array( 'instagram_basic', 'instagram_content_publish', 'instagram_manage_contents', 'pages_show_list', 'pages_read_engagement', 'business_management' );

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
	 * @param Graph     $graph Graph API caller for graph.facebook.com.
	 * @param MetaLogin $login Facebook Login.
	 */
	public function __construct( private readonly Graph $graph, private readonly MetaLogin $login ) {
		$this->flow = new ContainerFlow( $graph, 'media', 'media_publish', 'status_code', 'status' );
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
		return __( 'Instagram', 'social-dispatch' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.2.0
	 */
	public function capabilities(): Capabilities {
		return new Capabilities(
			text_limit: 2200,
			requires_media: true,
			max_media: 20,
			max_videos: 20,
			mix_media: true,
			// JPEG only: Instagram refuses PNG, WebP and GIF, and the plugin does not convert.
			image_types: array( 'image/jpeg' ),
			video_types: array( 'video/mp4', 'video/quicktime' ),
			image_bytes: 8_000_000,
			video_bytes: 300_000_000,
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
	 * How to set this platform up, as the README has it, for the connect form.
	 *
	 * @since 0.2.0
	 *
	 * @return array{intro: string, steps: list<string>, notes: list<string>, link: array{url: string, label: string}|null} The steps, in words for the site's administrator.
	 */
	public function setup(): array {
		return array(
			'intro' => __( 'Instagram needs a professional (Business or Creator) account that is linked to a Facebook Page you manage; personal accounts cannot be posted to through the API. It uses a Meta app of your own, shared with Facebook Pages, which needs no App Review as long as only people with a role on the app use it. The site must be on HTTPS, and media must be reachable from the internet without a login.', 'social-dispatch' ),
			'steps' => array(
				__( 'Open Meta for Developers with the link above, register as a developer if asked, and choose Create app. When asked what the app is for, pick the use case for managing Pages and, if you want Instagram, the one for managing content on Instagram (the Instagram API with Facebook Login). Meta renames these screens from time to time; you are looking for the option that mentions Pages.', 'social-dispatch' ),
				__( 'In the app\'s dashboard, under the Facebook Login settings, add the redirect address shown below to Valid OAuth Redirect URIs. It must match character for character.', 'social-dispatch' ),
				__( 'Under App settings, Basic, copy the App ID and App secret, enter them below and save. Facebook Pages and Instagram use the same pair, so you do this once.', 'social-dispatch' ),
				__( 'Switch the app from Development to Live mode before real use. Posts made by an app in Development mode are visible only to people with a role on the app, and become public when you switch, so delete test posts first.', 'social-dispatch' ),
				__( 'Choose Continue to Instagram. In Facebook\'s dialog, select both the Instagram account and the Page it is linked to.', 'social-dispatch' ),
				__( 'Each Instagram account found becomes its own account here.', 'social-dispatch' ),
			),
			'notes' => array(
				__( 'Permissions asked for: instagram_basic, instagram_content_publish, instagram_manage_contents, pages_show_list, pages_read_engagement and business_management. Instagram\'s login expires after about 60 days and cannot be renewed in the background, so reconnect the account before then; the expiry date is stored with the account.', 'social-dispatch' ),
				__( 'Limits: every post needs at least one image or video (no text-only posts); captions up to 2,200 characters; JPEG images only, at most 8 MB; a single video is published as a Reel; 2 to 20 items make a carousel. Links in captions are not clickable on Instagram. Publishing takes up to a few minutes because Instagram fetches and processes the media first. Posts cannot be edited.', 'social-dispatch' ),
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
	 * Connects the Instagram account of every Page the user selected.
	 *
	 * @since 0.2.0
	 *
	 * @param ConnectRequest $request The callback.
	 * @return list<ConnectedAccount> One account per linked Instagram account.
	 * @throws ConnectException When Facebook refuses or no Page has an Instagram account.
	 */
	public function complete( ConnectRequest $request ): array {
		$login    = $this->login->complete( $request );
		$accounts = array();
		foreach ( $login['pages'] as $page ) {
			if ( '' === $page['instagram_id'] ) {
				continue;
			}
			$name       = '' === $page['instagram_name'] ? $page['name'] : '@' . $page['instagram_name'];
			$accounts[] = new ConnectedAccount( $page['instagram_id'], $name, array( 'access_token' => $login['token'] ), $login['expires_at'] );
		}
		if ( array() === $accounts ) {
			throw new ConnectException( esc_html__( 'None of the selected Pages has an Instagram professional account linked to it. Link the Instagram account to its Facebook Page, then select both in Facebook\'s dialog.', 'social-dispatch' ) );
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
		return Validator::problems( $content, $this->capabilities(), $content->text_with_link() );
	}

	/**
	 * Starts an image, Reel or carousel post.
	 *
	 * @since 0.2.0
	 *
	 * @param Content    $content    What to post.
	 * @param Connection $connection The account.
	 * @return PublishResult Done, or pending while Instagram fetches the media.
	 */
	public function publish( Content $content, Connection $connection ): PublishResult {
		$user    = $connection->account->remote_id;
		$token   = $connection->credential( 'access_token' );
		$caption = array( 'caption' => $content->text_with_link() );
		$media   = $content->media;
		if ( array() === $media ) {
			return PublishResult::failed( Failure::permanent( __( 'Instagram needs an image or a video; it cannot post text alone.', 'social-dispatch' ) ) );
		}
		if ( 1 === count( $media ) ) {
			return $this->finished( $this->flow->single( $user, $token, self::item( $media[0], 'REELS' ) + $caption ), $token );
		}
		return $this->finished( $this->flow->carousel( $user, $token, array_values( array_map( static fn ( Media $item ): array => self::item( $item, 'VIDEO' ), $media ) ), $caption ), $token );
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
		$token = $connection->credential( 'access_token' );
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
		return Result::failed( Failure::permanent( __( 'Instagram posts cannot be edited. Delete the post and send it again.', 'social-dispatch' ) ) );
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
			return Result::failed( Failure::permanent( __( 'This post has no usable Instagram ID.', 'social-dispatch' ) ) );
		}
		$response = $this->graph->call( 'DELETE', $id, array(), $connection->credential( 'access_token' ) );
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
	 * Checks that the stored token still works for the account, and reads how much of the daily post allowance is used.
	 *
	 * Meta's own pages disagree on the allowance (50 or 100 posts a day), so
	 * the figure shown comes from the account itself. A failed quota read is
	 * not a failed check: the token already proved itself.
	 *
	 * @since 0.2.0
	 *
	 * @param Connection $connection The account.
	 * @return Result Ok, with the quota when Instagram reported it, or why not.
	 */
	public function check_health( Connection $connection ): Result {
		$token  = $connection->credential( 'access_token' );
		$answer = $this->graph->data( 'GET', $connection->account->remote_id, array( 'fields' => 'id' ), $token );
		if ( $answer instanceof Failure ) {
			return Result::failed( $answer );
		}
		$limit = $this->graph->data( 'GET', $connection->account->remote_id . '/content_publishing_limit', array( 'fields' => 'quota_usage,config' ), $token );
		$row   = $limit instanceof Failure ? array() : ( Data::rows( $limit, 'data' )[0] ?? array() );
		$total = Data::int( $row, 'config', 'quota_total' );
		if ( $total <= 0 ) {
			return Result::ok();
		}
		return Result::ok(
			array(
				'quota' => array(
					'posts_used'  => Data::int( $row, 'quota_usage' ),
					'posts_total' => $total,
				),
			)
		);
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
		if ( 1 !== preg_match( '~\Ahttps://(?:www\.)?instagram\.com/~', $link ) ) {
			$link = '';
		}
		return PublishResult::done( $result->remote_id, $link );
	}

	/**
	 * Parameters of one media item's container.
	 *
	 * @since 0.2.0
	 *
	 * @param Media  $item       The item.
	 * @param string $video_type Media type to give a video: `REELS` alone, `VIDEO` in a carousel.
	 * @return array<string, string> The parameters.
	 */
	private static function item( Media $item, string $video_type ): array {
		if ( $item->is_video() ) {
			return array(
				'media_type' => $video_type,
				'video_url'  => $item->url,
			);
		}
		// Alt text is for images only; Instagram refuses it on Reels.
		return '' === $item->alt ? array( 'image_url' => $item->url ) : array(
			'image_url' => $item->url,
			'alt_text'  => $item->alt,
		);
	}
}
