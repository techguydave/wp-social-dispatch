<?php
/**
 * The Bluesky adapter.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Adapters\Bluesky;

use SocialDispatch\Adapters\Adapter;
use SocialDispatch\Adapters\Api;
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
use SocialDispatch\Crypto\Scrubber;
use SocialDispatch\Crypto\Secret;
use SocialDispatch\Http\HttpException;
use SocialDispatch\Http\Requester;
use SocialDispatch\Http\Response;
use SocialDispatch\Targets\Target;

/**
 * Posts to Bluesky over the AT Protocol (docs/PLATFORM-CAPABILITIES.md, "Bluesky").
 *
 * Accounts connect with a handle and an app password. The adapter logs in
 * once, then keeps the session alive by refreshing it, and logs in again
 * only when a refresh is refused, because logins are tightly rate limited.
 * Every call goes to bsky.social, which serves all accounts Bluesky hosts.
 *
 * @since 0.2.0
 */
final class BlueskyAdapter implements Adapter, AuthStrategy {

	/**
	 * Platform slug.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const SLUG = 'bluesky';

	/**
	 * The hosts requests are sent to: Bluesky's entryway for everything, and its video service for video uploads.
	 *
	 * @since 0.2.0
	 * @var list<string>
	 */
	public const HOSTS = array( 'bsky.social', 'video.bsky.app' );

	/**
	 * XRPC base URL.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	private const BASE = 'https://bsky.social/xrpc/';

	/**
	 * The record collection posts live in.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	private const COLLECTION = 'app.bsky.feed.post';

	/**
	 * XRPC base URL of the video service.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	private const VIDEO_BASE = 'https://video.bsky.app/xrpc/';

	/**
	 * Largest video the plugin uploads, in bytes.
	 *
	 * Bluesky itself takes more, but the file is read into memory to be
	 * sent, and a job on shared hosting does not have hundreds of megabytes.
	 *
	 * @since 0.2.0
	 * @var int
	 */
	private const VIDEO_BYTES = 50000000;

	/**
	 * Seconds a video upload token is valid for, as Bluesky recommends.
	 *
	 * @since 0.2.0
	 * @var int
	 */
	private const UPLOAD_TOKEN_LIFE = 1800;

	/**
	 * Largest image blob, in bytes.
	 *
	 * @since 0.2.0
	 * @var int
	 */
	private const IMAGE_BYTES = 2000000;

	/**
	 * Request helper.
	 *
	 * @since 0.2.0
	 * @var Api
	 */
	private readonly Api $api;

	/**
	 * Builds the adapter.
	 *
	 * @since 0.2.0
	 *
	 * @param Requester      $http A client bound to HOSTS.
	 * @param Requester|null $web  A public-fetch client for reading the title of a linked page; null to never fetch.
	 */
	public function __construct( Requester $http, private readonly ?Requester $web = null ) {
		$this->api = new Api( $http );
	}

	/**
	 * The platform's slug.
	 *
	 * @since 0.2.0
	 *
	 * @return string "bluesky".
	 */
	public function slug(): string {
		return self::SLUG;
	}

	/**
	 * The platform's name.
	 *
	 * @since 0.2.0
	 *
	 * @return string The name.
	 */
	public function name(): string {
		return __( 'Bluesky', 'social-dispatch' );
	}

	/**
	 * What Bluesky allows.
	 *
	 * @since 0.2.0
	 *
	 * @return Capabilities The limits.
	 */
	public function capabilities(): Capabilities {
		return new Capabilities(
			text_limit: 300,
			text_unit: Capabilities::UNIT_GRAPHEMES,
			text_bytes: 3000,
			max_media: 4,
			max_videos: 1,
			image_types: array( 'image/jpeg', 'image/png', 'image/webp', 'image/gif' ),
			video_types: array( 'video/mp4' ),
			image_bytes: self::IMAGE_BYTES,
			video_bytes: self::VIDEO_BYTES,
			alt_limit: 2000,
			can_delete: true,
			// Only video is processed after the upload; text and image posts are created at once.
			async: true,
		);
	}

	/**
	 * How Bluesky accounts connect: a form taking a handle and an app password.
	 *
	 * @since 0.2.0
	 *
	 * @return AuthStrategy This object.
	 */
	public function auth(): AuthStrategy {
		return $this;
	}

	/**
	 * The strategy type.
	 *
	 * @since 0.2.0
	 *
	 * @return string AuthStrategy::FORM.
	 */
	public function type(): string {
		return AuthStrategy::FORM;
	}

	/**
	 * The connect form's fields.
	 *
	 * @since 0.2.0
	 *
	 * @return list<array{name: string, label: string, type: string, help: string, required: bool}> The fields.
	 */
	public function fields(): array {
		return array(
			array(
				'name'     => 'handle',
				'label'    => __( 'Handle', 'social-dispatch' ),
				'type'     => 'text',
				'help'     => __( 'Such as example.bsky.social, without the @.', 'social-dispatch' ),
				'required' => true,
			),
			array(
				'name'     => 'app_password',
				'label'    => __( 'App password', 'social-dispatch' ),
				'type'     => 'password',
				'help'     => __( 'In Bluesky: Settings, Privacy and security, App passwords, Add App Password. It looks like abcd-efgh-ijkl-mnop. Never enter your main Bluesky password here.', 'social-dispatch' ),
				'required' => true,
			),
		);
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
			'intro' => __( 'Bluesky is connected with an app password, never with your main password. Anything that does not look like an app password is refused. No developer app is needed.', 'social-dispatch' ),
			'steps' => array(
				__( 'In Bluesky, open Settings, Privacy and security, App passwords (the link above goes there) and choose Add App Password. Name it (for example "WordPress"), leave "Allow access to your direct messages" off, and copy the password. It looks like abcd-efgh-ijkl-mnop and is shown once.', 'social-dispatch' ),
				__( 'Enter your full handle below (such as example.bsky.social, or your own domain if you use one) and the app password, and connect.', 'social-dispatch' ),
			),
			'notes' => array(
				__( 'Limits: 300 characters (counted as Bluesky counts them); up to 4 images of at most 2 MB each, or one MP4 video of at most 50 MB, with alt text. Larger images are swapped automatically for the largest size WordPress has that fits. Links and hashtags in the text become clickable; a post with a link and no media gets a link card.', 'social-dispatch' ),
				__( 'Video: Bluesky processes a video before the post appears, which can take a few minutes; the post shows as "sending" meanwhile. Your Bluesky account needs a verified email address, and Bluesky limits how much video an account may post in a day.', 'social-dispatch' ),
				__( 'Not supported yet: mentions, and accounts hosted on a server other than Bluesky\'s own (bsky.social). Posts cannot be edited on Bluesky. To revoke access, delete the app password in Bluesky.', 'social-dispatch' ),
			),
			'link'  => array(
				'url'   => 'https://bsky.app/settings/app-passwords',
				'label' => __( 'Open App passwords in Bluesky', 'social-dispatch' ),
			),
		);
	}

	/**
	 * The app credentials needed: none.
	 *
	 * @since 0.2.0
	 *
	 * @return string Empty.
	 */
	public function app(): string {
		return '';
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
	 * Not an OAuth platform (yet).
	 *
	 * @since 0.2.0
	 *
	 * @param ConnectRequest $request Unused.
	 * @return string Empty.
	 */
	public function authorize_url( ConnectRequest $request ): string {
		unset( $request );
		return '';
	}

	/**
	 * Logs in with the handle and app password.
	 *
	 * @since 0.2.0
	 *
	 * @param ConnectRequest $request The form input.
	 * @return list<ConnectedAccount> One account.
	 *
	 * @throws ConnectException With a message for the user.
	 */
	public function complete( ConnectRequest $request ): array {
		$handle   = strtolower( ltrim( $request->input( 'handle' ), '@' ) );
		$password = $request->input( 'app_password' );
		if ( 1 !== preg_match( '/\A(?=.{3,253}\z)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]\z/', $handle ) ) {
			throw new ConnectException( esc_html__( 'Enter the full handle, such as example.bsky.social.', 'social-dispatch' ) );
		}
		// App passwords have a fixed shape. Refusing anything else keeps a main account password from being typed in and stored.
		if ( 1 !== preg_match( '/\A[a-z0-9]{4}(?:-[a-z0-9]{4}){3}\z/', $password ) ) {
			throw new ConnectException( esc_html__( 'That is not an app password. Create one in Bluesky under Settings, Privacy and security, App passwords; it looks like abcd-efgh-ijkl-mnop.', 'social-dispatch' ) );
		}

		$session = $this->login( $handle, $password );
		if ( $session instanceof Failure ) {
			// The message is escaped where it is shown.
			$error = ConnectException::from( $session );
			throw $error;
		}
		return array(
			new ConnectedAccount(
				$session['did'],
				$session['handle'],
				array(
					'identifier'  => $session['did'],
					'password'    => $password,
					'access_jwt'  => $session['access_jwt'],
					'refresh_jwt' => $session['refresh_jwt'],
				)
			),
		);
	}

	/**
	 * Checks content against Bluesky's limits.
	 *
	 * @since 0.2.0
	 *
	 * @param Content $content The content.
	 * @return list<string> Problems.
	 */
	public function validate( Content $content ): array {
		return Validator::problems( self::fitted( $content ), $this->capabilities(), self::text( $content ) );
	}

	/**
	 * Publishes a post: uploads its images or its video, then creates the record.
	 *
	 * @since 0.2.0
	 *
	 * @param Content    $content    The content.
	 * @param Connection $connection The account.
	 * @return PublishResult Done or failed; pending while Bluesky processes a video.
	 */
	public function publish( Content $content, Connection $connection ): PublishResult {
		$content = self::fitted( $content );
		$text    = self::text( $content );
		$record  = array(
			'$type'     => self::COLLECTION,
			'text'      => $text,
			'createdAt' => gmdate( 'Y-m-d\TH:i:s.000\Z' ),
		);
		if ( 1 === preg_match( '/\A[A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8})*\z/', $content->locale ) ) {
			$record['langs'] = array( $content->locale );
		}
		$facets = Facets::detect( $text );
		if ( array() !== $facets ) {
			$record['facets'] = $facets;
		}

		$videos = $content->videos();
		if ( array() !== $videos ) {
			return $this->publish_video( $record, $videos[0], $connection );
		}

		$images = array();
		foreach ( $content->images() as $image ) {
			$blob = $this->upload( $image, $connection );
			if ( $blob instanceof Failure ) {
				return PublishResult::failed( $blob );
			}
			$entry = array(
				'alt'   => $image->alt,
				'image' => $blob,
			);
			if ( $image->width > 0 && $image->height > 0 ) {
				$entry['aspectRatio'] = array(
					'width'  => $image->width,
					'height' => $image->height,
				);
			}
			$images[] = $entry;
		}
		if ( array() !== $images ) {
			$record['embed'] = array(
				'$type'  => 'app.bsky.embed.images',
				'images' => $images,
			);
		} elseif ( '' !== $content->link ) {
			// A post holds one embed, so a link gets a card only when there are no images.
			$record['embed'] = array(
				'$type'    => 'app.bsky.embed.external',
				'external' => $this->card( $content ),
			);
		}

		return $this->create( $record, $connection );
	}

	/**
	 * Continues a video post: asks whether Bluesky has finished processing the video, and creates the post when it has.
	 *
	 * Text and image posts are created in one call and are never pending.
	 *
	 * @since 0.2.0
	 * @since 2.4.0 Bluesky's reason for a failed video is stripped of markup and cut short, as every platform's words are.
	 *
	 * @param Target     $target     The target; its remote_state holds the processing job and the post waiting for it.
	 * @param Connection $connection The account.
	 * @return PublishResult Done, still pending or failed.
	 */
	public function poll_status( Target $target, Connection $connection ): PublishResult {
		$state  = Data::arr( $target->remote_state, 'bsky_video' );
		$job_id = Data::str( $state, 'job' );
		$record = Data::arr( $state, 'record' );
		if ( 1 !== preg_match( '/\A[A-Za-z0-9._:-]{1,200}\z/', $job_id ) || array() === $record ) {
			return PublishResult::failed( Failure::permanent( __( 'Bluesky has no pending posts to check.', 'social-dispatch' ) ) );
		}

		// The video service answers this without credentials; the job ID is all it needs.
		$response = $this->api->send( 'GET', self::VIDEO_BASE . 'app.bsky.video.getJobStatus?jobId=' . rawurlencode( $job_id ) );
		if ( $response instanceof Failure ) {
			return PublishResult::failed( $response );
		}
		$job  = Data::arr( $response->json(), 'jobStatus' );
		$blob = Data::arr( $job, 'blob' );
		if ( array() !== $blob ) {
			return $this->create( self::with_video( $record, $blob, $state ), $connection );
		}
		if ( 'JOB_STATE_FAILED' === Data::str( $job, 'state' ) ) {
			$reason = Data::str( $job, 'message' );
			// Bluesky's words are untrusted (threat 11): stripped of markup and cut short like every platform's, and escaped again wherever they are shown.
			$reason = trim( wp_strip_all_tags( '' === $reason ? Data::str( $job, 'error' ) : $reason, true ) );
			/* translators: %s: Bluesky's own reason. */
			return PublishResult::failed( Failure::permanent( sprintf( __( 'Bluesky could not process the video: %s', 'social-dispatch' ), wp_html_excerpt( $reason, 300, '…' ) ) ) );
		}
		if ( ! $response->ok() ) {
			return PublishResult::failed( self::failure( $response ) );
		}
		return PublishResult::pending( array( 'bsky_video' => $state ), 60 );
	}

	/**
	 * Sends a video to Bluesky's video service, and creates the post at once if the video needs no processing.
	 *
	 * The service processes the video, stores the result in the account's
	 * own repository and then hands back the reference the post embeds. To
	 * let it do that it gets a short-lived token that allows nothing but an
	 * upload to that repository. The post is created only once the video is
	 * ready, so nobody sees a post with a missing video.
	 *
	 * @since 0.2.0
	 *
	 * @param array<string, mixed> $record     The post so far: text, time, languages and facets.
	 * @param Media                $video      The video.
	 * @param Connection           $connection The account.
	 * @return PublishResult Done, pending or failed.
	 */
	private function publish_video( array $record, Media $video, Connection $connection ): PublishResult {
		$session = $this->call( $connection, 'GET', 'com.atproto.server.getSession' );
		if ( $session instanceof Failure ) {
			return PublishResult::failed( $session );
		}
		if ( ! $session->ok() ) {
			return PublishResult::failed( self::failure( $session ) );
		}
		if ( false === ( $session->json()['emailConfirmed'] ?? null ) ) {
			return PublishResult::failed( Failure::permanent( __( 'Bluesky only accepts video from accounts with a verified email address. Verify the address in Bluesky, then retry.', 'social-dispatch' ) ) );
		}
		$server = self::repository_host( $session );
		if ( null === $server ) {
			return PublishResult::failed( Failure::permanent( __( 'Bluesky did not say where this account is hosted, so its video cannot be uploaded.', 'social-dispatch' ) ) );
		}

		$query = http_build_query(
			array(
				'aud' => 'did:web:' . $server,
				'lxm' => 'com.atproto.repo.uploadBlob',
				'exp' => time() + self::UPLOAD_TOKEN_LIFE,
			)
		);
		$grant = $this->call( $connection, 'GET', 'com.atproto.server.getServiceAuth?' . $query );
		if ( $grant instanceof Failure ) {
			return PublishResult::failed( $grant );
		}
		$token = Data::str( $grant->json(), 'token' );
		if ( ! $grant->ok() || '' === $token ) {
			return PublishResult::failed( self::failure( $grant ) );
		}
		// A credential like any other: it must not reach a message, a log or the audit trail (threat 15).
		Scrubber::shared()->register( new Secret( $token ) );

		// One video is the largest thing the plugin ever holds in memory.
		wp_raise_memory_limit( 'admin' );
		$bytes = file_get_contents( $video->path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local Media Library file, not a URL.
		if ( false === $bytes ) {
			/* translators: %s: file name. */
			return PublishResult::failed( Failure::permanent( sprintf( __( '%s could not be read from the Media Library.', 'social-dispatch' ), $video->filename() ) ) );
		}
		$upload = $this->api->send(
			'POST',
			self::VIDEO_BASE . 'app.bsky.video.uploadVideo?' . http_build_query(
				array(
					'did'  => $connection->account->remote_id,
					'name' => $video->filename(),
				)
			),
			array(
				'headers' => array(
					'Authorization' => 'Bearer ' . $token,
					'Content-Type'  => 'video/mp4',
				),
				'body'    => $bytes,
				'upload'  => true,
			)
		);
		unset( $bytes );
		if ( $upload instanceof Failure ) {
			return PublishResult::failed( $upload );
		}

		// The service answers with the job itself, or wraps it; and for a video it has seen before it answers with an error that still names the job or the finished video.
		$body  = $upload->json();
		$job   = array() === Data::arr( $body, 'jobStatus' ) ? ( $body ?? array() ) : Data::arr( $body, 'jobStatus' );
		$state = array(
			'job'    => Data::str( $job, 'jobId' ),
			'record' => $record,
			'alt'    => $video->alt,
			'width'  => $video->width,
			'height' => $video->height,
		);
		$blob  = Data::arr( $job, 'blob' );
		if ( array() !== $blob ) {
			return $this->create( self::with_video( $record, $blob, $state ), $connection );
		}
		if ( '' === $state['job'] ) {
			return PublishResult::failed( self::failure( $upload ) );
		}
		return PublishResult::pending( array( 'bsky_video' => $state ), 15 );
	}

	/**
	 * Adds a processed video to a post.
	 *
	 * @since 0.2.0
	 *
	 * @param array<mixed> $record The post.
	 * @param array<mixed> $blob   The video's blob reference.
	 * @param array<mixed> $state  What was kept about the video: `alt`, `width` and `height`.
	 * @return array<mixed> The post with its video embed.
	 */
	private static function with_video( array $record, array $blob, array $state ): array {
		$embed = array(
			'$type' => 'app.bsky.embed.video',
			'video' => $blob,
			'alt'   => Data::str( $state, 'alt' ),
		);
		if ( Data::int( $state, 'width' ) > 0 && Data::int( $state, 'height' ) > 0 ) {
			$embed['aspectRatio'] = array(
				'width'  => Data::int( $state, 'width' ),
				'height' => Data::int( $state, 'height' ),
			);
		}
		$record['embed'] = $embed;
		return $record;
	}

	/**
	 * Reads the host of the server that holds an account's repository, from its session.
	 *
	 * @since 0.2.0
	 *
	 * @param Response $session A getSession response.
	 * @return string|null The host name; null when the session does not name a valid one.
	 */
	private static function repository_host( Response $session ): ?string {
		foreach ( Data::rows( $session->json(), 'didDoc', 'service' ) as $service ) {
			if ( ! str_ends_with( Data::str( $service, 'id' ), '#atproto_pds' ) ) {
				continue;
			}
			$host = wp_parse_url( Data::str( $service, 'serviceEndpoint' ), PHP_URL_HOST );
			// Only ever used inside a `did:web:` name, but it comes from a response, so its shape is checked.
			if ( is_string( $host ) && 1 === preg_match( '/\A(?=.{4,253}\z)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}\z/', strtolower( $host ) ) ) {
				return strtolower( $host );
			}
		}
		return null;
	}

	/**
	 * Creates the post record.
	 *
	 * @since 0.2.0
	 *
	 * @param array<mixed> $record     The post.
	 * @param Connection   $connection The account.
	 * @return PublishResult Done or failed.
	 */
	private function create( array $record, Connection $connection ): PublishResult {
		$response = $this->call(
			$connection,
			'POST',
			'com.atproto.repo.createRecord',
			array(
				'repo'       => $connection->account->remote_id,
				'collection' => self::COLLECTION,
				'record'     => $record,
			)
		);
		if ( $response instanceof Failure ) {
			return PublishResult::failed( $response );
		}
		$uri = Data::str( $response->json(), 'uri' );
		if ( ! $response->ok() || null === self::rkey( $uri, $connection ) ) {
			return PublishResult::failed( self::failure( $response ) );
		}
		return PublishResult::done( $uri, 'https://bsky.app/profile/' . $connection->account->remote_id . '/post/' . self::rkey( $uri, $connection ) );
	}

	/**
	 * Bluesky posts cannot be edited.
	 *
	 * @since 0.2.0
	 *
	 * @param Target     $target     The target.
	 * @param Content    $content    The new content.
	 * @param Connection $connection The account.
	 * @return Result A permanent failure.
	 */
	public function edit( Target $target, Content $content, Connection $connection ): Result {
		unset( $target, $content, $connection );
		return Result::failed( Failure::permanent( __( 'Bluesky posts cannot be edited. Delete the post and send it again.', 'social-dispatch' ) ) );
	}

	/**
	 * Deletes a post. Bluesky answers success when the record is already gone.
	 *
	 * @since 0.2.0
	 *
	 * @param Target     $target     The target.
	 * @param Connection $connection The account.
	 * @return Result Success or failure.
	 */
	public function delete( Target $target, Connection $connection ): Result {
		$rkey = self::rkey( $target->remote_id ?? '', $connection );
		if ( null === $rkey ) {
			return Result::failed( Failure::permanent( __( 'This post does not belong to the connected Bluesky account.', 'social-dispatch' ) ) );
		}
		$response = $this->call(
			$connection,
			'POST',
			'com.atproto.repo.deleteRecord',
			array(
				'repo'       => $connection->account->remote_id,
				'collection' => self::COLLECTION,
				'rkey'       => $rkey,
			)
		);
		if ( $response instanceof Failure ) {
			return Result::failed( $response );
		}
		return $response->ok() ? Result::ok() : Result::failed( self::failure( $response ) );
	}

	/**
	 * Checks that the session still works, renewing it if needed.
	 *
	 * @since 0.2.0
	 *
	 * @param Connection $connection The account.
	 * @return Result Success or failure.
	 */
	public function check_health( Connection $connection ): Result {
		$response = $this->call( $connection, 'GET', 'com.atproto.server.getSession' );
		if ( $response instanceof Failure ) {
			return Result::failed( $response );
		}
		return $response->ok() ? Result::ok() : Result::failed( self::failure( $response ) );
	}

	/**
	 * The text of the post.
	 *
	 * With images or a video the link travels in the text. Without them it
	 * becomes a link card, so the text need not spend characters on it.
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
	 * Swaps images over the size limit for the largest WordPress size of the same image that fits.
	 *
	 * @since 0.2.0
	 *
	 * @param Content $content The content.
	 * @return Content The content, with smaller files where there were any. An image with no size that fits is left for validation to report.
	 */
	private static function fitted( Content $content ): Content {
		$media = array();
		foreach ( $content->media as $item ) {
			$media[] = $item->is_image() && $item->bytes > self::IMAGE_BYTES ? self::smaller( $item ) : $item;
		}
		return new Content( $content->text, $content->link, $media, $content->missing, $content->link_title, $content->link_description, $content->locale, $content->problems );
	}

	/**
	 * Finds the largest generated size of an image that is within the limit.
	 *
	 * @since 0.2.0
	 *
	 * @param Media $image The oversized image.
	 * @return Media The smaller file, or the image itself when none fits.
	 */
	private static function smaller( Media $image ): Media {
		$meta = wp_get_attachment_metadata( $image->id );
		$best = $image;
		$area = 0;
		foreach ( Data::rows( is_array( $meta ) ? $meta : null, 'sizes' ) as $size ) {
			$path   = dirname( $image->path ) . '/' . basename( Data::str( $size, 'file' ) );
			$width  = Data::int( $size, 'width' );
			$height = Data::int( $size, 'height' );
			$bytes  = is_file( $path ) ? filesize( $path ) : false;
			if ( false !== $bytes && $bytes <= self::IMAGE_BYTES && $width * $height > $area ) {
				$area = $width * $height;
				$mime = Data::str( $size, 'mime-type' );
				$best = new Media( $image->id, $path, dirname( $image->url ) . '/' . basename( $path ), '' === $mime ? $image->mime : $mime, $bytes, $width, $height, $image->alt );
			}
		}
		return $best;
	}

	/**
	 * Uploads an image and returns the blob reference the post embeds.
	 *
	 * @since 0.2.0
	 *
	 * @param Media      $image      The image.
	 * @param Connection $connection The account.
	 * @return array<mixed>|Failure The blob, or why the upload failed.
	 */
	private function upload( Media $image, Connection $connection ): array|Failure {
		$bytes = file_get_contents( $image->path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local Media Library file, not a URL.
		if ( false === $bytes ) {
			/* translators: %s: file name. */
			return Failure::permanent( sprintf( __( '%s could not be read from the Media Library.', 'social-dispatch' ), $image->filename() ) );
		}
		$response = $this->call( $connection, 'POST', 'com.atproto.repo.uploadBlob', null, $bytes, $image->mime );
		if ( $response instanceof Failure ) {
			return $response;
		}
		$blob = Data::arr( $response->json(), 'blob' );
		return $response->ok() && array() !== $blob ? $blob : self::failure( $response );
	}

	/**
	 * Builds a link card.
	 *
	 * Bluesky does not fetch linked pages; the client describes them. A post
	 * of this site is described from WordPress. Any other page is fetched
	 * through the guarded public-fetch client (section 8) for its title, and
	 * when that fails the card simply shows the address.
	 *
	 * @since 0.2.0
	 *
	 * @param Content $content The content.
	 * @return array{uri: string, title: string, description: string} The card.
	 */
	private function card( Content $content ): array {
		$title       = $content->link_title;
		$description = $content->link_description;
		if ( '' === $title && null !== $this->web ) {
			try {
				$page = $this->web->request( 'GET', $content->link );
				if ( $page->ok() && str_contains( strtolower( $page->header( 'content-type' ) ?? '' ), 'text/html' ) ) {
					$title       = self::meta( $page->body, 'og:title' );
					$title       = '' === $title && 1 === preg_match( '~<title[^>]*>(.*?)</title>~is', $page->body, $found ) ? self::plain( $found[1] ) : $title;
					$description = self::meta( $page->body, 'og:description' );
				}
			} catch ( HttpException $e ) {
				// The link still works without a description.
				$title = '';
			}
		}
		$host = wp_parse_url( $content->link, PHP_URL_HOST );
		return array(
			'uri'         => $content->link,
			'title'       => '' === $title ? ( is_string( $host ) ? $host : $content->link ) : mb_substr( $title, 0, 300 ),
			'description' => mb_substr( $description, 0, 1000 ),
		);
	}

	/**
	 * Reads one Open Graph value from a page.
	 *
	 * @since 0.2.0
	 *
	 * @param string $html     The page, untrusted.
	 * @param string $property The property, such as "og:title".
	 * @return string Its content as plain text; empty when absent.
	 */
	private static function meta( string $html, string $property ): string {
		$name = preg_quote( $property, '~' );
		if ( 1 === preg_match( '~<meta[^>]+property=["\']' . $name . '["\'][^>]*content=["\']([^"\']*)["\']~i', $html, $found )
			|| 1 === preg_match( '~<meta[^>]+content=["\']([^"\']*)["\'][^>]*property=["\']' . $name . '["\']~i', $html, $found ) ) {
			return self::plain( $found[1] );
		}
		return '';
	}

	/**
	 * Reduces a fragment of someone else's HTML to plain text.
	 *
	 * @since 0.2.0
	 *
	 * @param string $html The fragment, untrusted.
	 * @return string Plain text on one line.
	 */
	private static function plain( string $html ): string {
		$text = preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( $html, true ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		return trim( null === $text ? '' : $text );
	}

	/**
	 * The record key of one of this account's posts.
	 *
	 * @since 0.2.0
	 *
	 * @param string     $uri        An at:// URI.
	 * @param Connection $connection The account.
	 * @return string|null The key; null when the URI is not a post of this account.
	 */
	private static function rkey( string $uri, Connection $connection ): ?string {
		$prefix = 'at://' . $connection->account->remote_id . '/' . self::COLLECTION . '/';
		$rkey   = str_starts_with( $uri, $prefix ) ? substr( $uri, strlen( $prefix ) ) : '';
		return 1 === preg_match( '/\A[A-Za-z0-9._~:-]{1,512}\z/', $rkey ) ? $rkey : null;
	}

	/**
	 * Calls an XRPC method as the account, renewing the session once if it has expired.
	 *
	 * @since 0.2.0
	 *
	 * @param Connection                $connection The account.
	 * @param string                    $method     HTTP method.
	 * @param string                    $nsid       The XRPC method name.
	 * @param array<string, mixed>|null $payload    A JSON body, if any.
	 * @param string|null               $bytes      A raw body for uploads, if any.
	 * @param string                    $mime       The raw body's type.
	 * @return Response|Failure The response, or why there is none.
	 */
	private function call( Connection $connection, string $method, string $nsid, ?array $payload = null, ?string $bytes = null, string $mime = '' ): Response|Failure {
		$response = $this->attempt( $connection, $method, $nsid, $payload, $bytes, $mime );
		if ( $response instanceof Failure || ! self::session_expired( $response ) ) {
			return $response;
		}
		$renewed = $this->renew( $connection );
		if ( null !== $renewed ) {
			return $renewed;
		}
		return $this->attempt( $connection, $method, $nsid, $payload, $bytes, $mime );
	}

	/**
	 * Sends one XRPC request with the account's current access token.
	 *
	 * @since 0.2.0
	 *
	 * @param Connection                $connection The account.
	 * @param string                    $method     HTTP method.
	 * @param string                    $nsid       The XRPC method name.
	 * @param array<string, mixed>|null $payload    A JSON body, if any.
	 * @param string|null               $bytes      A raw body for uploads, if any.
	 * @param string                    $mime       The raw body's type.
	 * @return Response|Failure The response, or why there is none.
	 */
	private function attempt( Connection $connection, string $method, string $nsid, ?array $payload, ?string $bytes, string $mime ): Response|Failure {
		$headers = array( 'Authorization' => 'Bearer ' . $connection->credential( 'access_jwt' ) );
		if ( null !== $bytes ) {
			return $this->api->send(
				$method,
				self::BASE . $nsid,
				array(
					'headers' => $headers + array( 'Content-Type' => $mime ),
					'body'    => $bytes,
					'upload'  => true,
				)
			);
		}
		if ( null !== $payload ) {
			return $this->api->json( $method, self::BASE . $nsid, $payload, $headers );
		}
		return $this->api->send( $method, self::BASE . $nsid, array( 'headers' => $headers ) );
	}

	/**
	 * Whether a response says the access token is no longer accepted.
	 *
	 * @since 0.2.0
	 *
	 * @param Response $response The response.
	 * @return bool True when the session needs renewing.
	 */
	private static function session_expired( Response $response ): bool {
		return 401 === $response->status || ( 400 === $response->status && in_array( Data::str( $response->json(), 'error' ), array( 'ExpiredToken', 'InvalidToken' ), true ) );
	}

	/**
	 * Renews the session: refreshes it, or logs in again when the refresh token is refused too.
	 *
	 * @since 0.2.0
	 *
	 * @param Connection $connection The account; its credentials are updated and stored.
	 * @return Failure|null Null when a new session is in place.
	 */
	private function renew( Connection $connection ): ?Failure {
		$response = $this->api->send( 'POST', self::BASE . 'com.atproto.server.refreshSession', array( 'headers' => array( 'Authorization' => 'Bearer ' . $connection->credential( 'refresh_jwt' ) ) ) );
		if ( $response instanceof Failure ) {
			return $response;
		}
		$session = self::session( $response );
		if ( null === $session && ! self::session_expired( $response ) ) {
			return self::failure( $response );
		}
		if ( null === $session ) {
			$session = $this->login( $connection->credential( 'identifier' ), $connection->credential( 'password' ) );
			if ( $session instanceof Failure ) {
				return $session;
			}
		}
		$connection->update(
			array(
				'access_jwt'  => $session['access_jwt'],
				'refresh_jwt' => $session['refresh_jwt'],
			)
		);
		return null;
	}

	/**
	 * Logs in with an app password.
	 *
	 * @since 0.2.0
	 *
	 * @param string $identifier Handle or DID.
	 * @param string $password   App password.
	 * @return array{did: string, handle: string, access_jwt: string, refresh_jwt: string}|Failure The session, or why there is none.
	 */
	private function login( string $identifier, #[\SensitiveParameter] string $password ): array|Failure {
		$response = $this->api->json(
			'POST',
			self::BASE . 'com.atproto.server.createSession',
			array(
				'identifier' => $identifier,
				'password'   => $password,
			)
		);
		if ( $response instanceof Failure ) {
			return $response;
		}
		$session = self::session( $response );
		if ( null !== $session ) {
			return $session;
		}
		if ( 401 === $response->status || 'AuthenticationRequired' === Data::str( $response->json(), 'error' ) ) {
			return Failure::auth( __( 'Bluesky did not accept the handle and app password. The app password may have been deleted; create a new one and reconnect.', 'social-dispatch' ) );
		}
		return self::failure( $response );
	}

	/**
	 * Reads a session from a createSession or refreshSession response.
	 *
	 * @since 0.2.0
	 *
	 * @param Response $response The response.
	 * @return array{did: string, handle: string, access_jwt: string, refresh_jwt: string}|null The session; null when the response does not hold one.
	 */
	private static function session( Response $response ): ?array {
		$body    = $response->json();
		$session = array(
			'did'         => Data::str( $body, 'did' ),
			'handle'      => Data::str( $body, 'handle' ),
			'access_jwt'  => Data::str( $body, 'accessJwt' ),
			'refresh_jwt' => Data::str( $body, 'refreshJwt' ),
		);
		$valid   = $response->ok() && 1 === preg_match( '/\Adid:(?:plc|web):[A-Za-z0-9._:%-]{1,200}\z/', $session['did'] ) && '' !== $session['access_jwt'] && '' !== $session['refresh_jwt'];
		return $valid ? $session : null;
	}

	/**
	 * Classifies an unsuccessful Bluesky response.
	 *
	 * @since 0.2.0
	 *
	 * @param Response $response The response.
	 * @return Failure The failure.
	 */
	private static function failure( Response $response ): Failure {
		$failure = Api::failure( $response, Data::str( $response->json(), 'message' ) );
		$reset   = $response->header( 'ratelimit-reset' );
		// Bluesky says when the limit resets as a Unix time, not as a number of seconds.
		if ( 429 === $response->status && null === $failure->retry_after && is_numeric( $reset ) ) {
			return Failure::retryable( $failure->message, Api::wait( (float) $reset - time() ) );
		}
		return $failure;
	}
}
