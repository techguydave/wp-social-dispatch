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
 * Uses the Instagram API with unified login: the user logs in with
 * Instagram or Facebook and shares accounts from a business portfolio, and
 * no Facebook Page is needed. Each account keeps the Business Integration
 * System User token the login returned, which belongs to the portfolio, not
 * to the person. Whether it expires is set in the Meta app's configuration;
 * when it does, the expiry is recorded with the account. Instagram fetches
 * media itself from the site's public URLs.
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
	 * Permissions the Meta app's configuration must hold for publishing.
	 *
	 * They are chosen in Meta's dashboard, not sent with the login, so this
	 * list is what the setup steps name and nothing enforces it here.
	 *
	 * @since 0.2.0
	 * @var list<string>
	 */
	public const PERMISSIONS = array( 'instagram_basic', 'instagram_content_publish' );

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
	 * @param Graph        $graph Graph API caller for graph.facebook.com.
	 * @param UnifiedLogin $login Meta's unified login.
	 */
	public function __construct( private readonly Graph $graph, private readonly UnifiedLogin $login ) {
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
			// JPEG only: Instagram refuses PNG, WebP and GIF. The author can convert an image on the edit screen.
			image_types: array( 'image/jpeg' ),
			video_types: array( 'video/mp4', 'video/quicktime' ),
			image_bytes: 8_000_000,
			video_bytes: 300_000_000,
			alt_limit: 1000,
			can_delete: true,
			async: true,
			needs_public_media: true,
			// Instagram's feed takes 4:5 (portrait) to 1.91:1 (landscape).
			image_ratio_min: 0.8,
			image_ratio_max: 1.91,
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
			'intro' => __( 'Instagram needs a professional (Business or Creator) account that belongs to a Meta business portfolio you have full control of; personal accounts cannot be posted to through the API. It does not need a Facebook Page. Social Dispatch uses the Instagram API with unified login, so you can log in with Instagram or with Facebook. It needs a Meta app of your own that is owned by a business portfolio, and no App Review as long as only people with a role on the app use it. The site must be on HTTPS, and media must be reachable from the internet without a login.', 'social-dispatch' ),
			'steps' => array(
				__( 'Open Meta for Developers with the link above, register as a developer if asked, and choose Create app. Pick the use case Manage messaging and content on Instagram, and connect the app to your business portfolio when Meta asks. An app you already have also works if a business portfolio owns it and it uses Facebook Login for Business.', 'social-dispatch' ),
				__( 'In the app\'s dashboard go to Use cases, Manage messaging and content on Instagram, Customize, and open the tab API setup with Unified login. The tab is missing when no business portfolio owns the app.', 'social-dispatch' ),
				__( 'Under Configure your app, choose Create new configuration. Open its preview and choose Edit permissions: keep instagram_basic and instagram_content_publish, and remove what Meta lets you remove (Social Dispatch does not use messages, comments or ads). The preview also shows when the access token expires; choose one that never expires if Meta offers it. Then choose Use this configuration.', 'social-dispatch' ),
				__( 'Under Redirect URL, enter the redirect address shown below and save. It must match character for character. If Meta answers URL Blocked when you connect, the address saved there is not the one shown below; also add it under Facebook Login for Business, Settings, Valid OAuth Redirect URIs, with Client OAuth login and Web OAuth login on.', 'social-dispatch' ),
				__( 'Copy the configuration ID: it is the number after config_id= in the Login URL Meta shows, and it is also listed under Facebook Login for Business, Configurations. Under App settings, Basic, copy the App ID and App secret (the Meta app\'s own, not the Instagram app ID). Enter all three below and save. This is stored separately from Facebook Pages, so enter it here even if both use the same app.', 'social-dispatch' ),
				__( 'Choose Continue to Instagram. Log in with Instagram or Facebook, select the business portfolio that owns the Instagram account, select the Instagram accounts to share, skip the ad account if Meta offers one, and approve. If your account is not listed, it is a personal account or belongs to another portfolio; while the app is in Development mode you may also have to invite it as an Instagram Tester on the same tab.', 'social-dispatch' ),
				__( 'Each Instagram account you shared becomes its own account here. Switch the app to Live mode before real use.', 'social-dispatch' ),
			),
			'notes' => array(
				__( 'The permissions come from the configuration in your Meta app, not from Social Dispatch; publishing needs instagram_basic and instagram_content_publish. The access token belongs to the business portfolio, so it keeps working if the person who connected leaves. If the configuration gives it an expiry, the date is stored with the account and you reconnect before then. It also stops working if the app is removed from the portfolio or the Instagram account moves to another one. Meta\'s setup page offers webhooks; Social Dispatch does not use them.', 'social-dispatch' ),
				__( 'Deleting a post from here may be refused: Meta documents deleting only for its older Facebook Login setup, with the instagram_manage_contents permission. Add that permission to the configuration if Meta offers it; if a delete is still refused, delete the post in Instagram.', 'social-dispatch' ),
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
		return UnifiedLogin::APP;
	}

	/**
	 * The configuration ID field of the app form.
	 *
	 * @since 0.2.0
	 *
	 * @return array{label: string, help: string} Its label and help text.
	 */
	public function app_config(): array {
		return array(
			'label' => __( 'Configuration ID', 'social-dispatch' ),
			'help'  => __( 'The number after config_id= in the Login URL that Meta shows for your configuration. It is not a secret.', 'social-dispatch' ),
		);
	}

	/**
	 * Builds the URL of Meta's login dialog.
	 *
	 * @since 0.2.0
	 *
	 * @param ConnectRequest $request The flow's state and redirect URI.
	 * @return string The URL.
	 * @throws ConnectException When the Meta app or its configuration has not been set up.
	 */
	public function authorize_url( ConnectRequest $request ): string {
		return $this->login->authorize_url( $request );
	}

	/**
	 * Connects every Instagram account the user shared.
	 *
	 * One token covers them all, so each account stores the same one. The
	 * business portfolio's ID is kept beside it because Meta's token
	 * management calls are addressed to it.
	 *
	 * @since 0.2.0
	 *
	 * @param ConnectRequest $request The callback.
	 * @return list<ConnectedAccount> One account per Instagram account shared.
	 * @throws ConnectException When Meta refuses or no Instagram account was shared.
	 */
	public function complete( ConnectRequest $request ): array {
		$login       = $this->login->complete( $request );
		$credentials = array( 'access_token' => $login['token'] );
		if ( '' !== $login['business_id'] ) {
			$credentials['business_id'] = $login['business_id'];
		}
		$accounts = array();
		foreach ( $login['accounts'] as $account ) {
			$name       = '' === $account['username'] ? $account['id'] : '@' . $account['username'];
			$accounts[] = new ConnectedAccount( $account['id'], $name, $credentials, $login['expires_at'] );
		}
		if ( array() === $accounts ) {
			throw new ConnectException( esc_html__( 'Meta did not share an Instagram account. In Meta\'s dialog, select the business portfolio that owns the Instagram professional account, then select the account.', 'social-dispatch' ) );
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
