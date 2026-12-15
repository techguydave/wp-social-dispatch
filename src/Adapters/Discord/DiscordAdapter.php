<?php
/**
 * The Discord adapter.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Adapters\Discord;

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
use SocialDispatch\Adapters\Embed;
use SocialDispatch\Adapters\Failure;
use SocialDispatch\Adapters\Media;
use SocialDispatch\Adapters\Multipart;
use SocialDispatch\Adapters\PublishResult;
use SocialDispatch\Adapters\Result;
use SocialDispatch\Adapters\Validator;
use SocialDispatch\Http\Requester;
use SocialDispatch\Http\Response;
use SocialDispatch\Targets\Target;

/**
 * Posts to a Discord channel through a webhook (docs/PLATFORM-CAPABILITIES.md, "Discord").
 *
 * The webhook URL is the credential. Its ID is stored as the account's
 * remote ID and its token encrypted; requests always go to discord.com.
 *
 * @since 0.2.0
 */
final class DiscordAdapter implements Adapter, AuthStrategy {

	/**
	 * Platform slug.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const SLUG = 'discord';

	/**
	 * The only host requests are sent to.
	 *
	 * @since 0.2.0
	 * @var list<string>
	 */
	public const HOSTS = array( 'discord.com' );

	/**
	 * API base URL.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	private const BASE = 'https://discord.com/api/v10/webhooks/';

	/**
	 * Accepted webhook URLs: Discord's hosts over HTTPS, a numeric ID and a token.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	private const URL_PATTERN = '#\Ahttps://(?:(?:ptb|canary)\.)?discord(?:app)?\.com/api(?:/v\d{1,2})?/webhooks/(\d{5,25})/([A-Za-z0-9_\-]{20,200})/?\z#';

	/**
	 * Discord's error code for a webhook that no longer exists.
	 *
	 * @since 0.2.0
	 * @var int
	 */
	private const UNKNOWN_WEBHOOK = 10015;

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
	 * @param Requester $http A client bound to HOSTS.
	 */
	public function __construct( Requester $http ) {
		$this->api = new Api( $http );
	}

	/**
	 * The platform's slug.
	 *
	 * @since 0.2.0
	 *
	 * @return string "discord".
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
		return __( 'Discord', 'social-dispatch' );
	}

	/**
	 * What Discord webhooks allow.
	 *
	 * @since 0.2.0
	 *
	 * @return Capabilities The limits.
	 */
	public function capabilities(): Capabilities {
		return new Capabilities(
			text_limit: 2000,
			max_media: 10,
			max_videos: 10,
			mix_media: true,
			// 20 MiB, the default per-file limit for a webhook.
			image_bytes: 20971520,
			video_bytes: 20971520,
			alt_limit: 1024,
			can_edit: true,
			can_delete: true,
			embeds: true,
		);
	}

	/**
	 * How Discord accounts connect: a form taking the webhook URL.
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
				'name'     => 'webhook_url',
				'label'    => __( 'Webhook URL', 'social-dispatch' ),
				'type'     => 'password',
				'help'     => __( 'In Discord: channel settings, Integrations, Webhooks, New Webhook, Copy Webhook URL. Treat it like a password: anyone who has it can post to the channel.', 'social-dispatch' ),
				'required' => true,
			),
			array(
				'name'     => 'thread_id',
				'label'    => __( 'Thread ID (optional)', 'social-dispatch' ),
				'type'     => 'text',
				'help'     => __( 'Only for a forum or media channel, or to post into one thread: the numeric ID of the thread to post in.', 'social-dispatch' ),
				'required' => false,
			),
		);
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
			'intro' => __( 'Discord posts through a channel webhook. Anyone who has the webhook URL can post to the channel, so treat it like a password. No developer app is needed.', 'social-dispatch' ),
			'steps' => array(
				__( 'In Discord, open Server Settings, Integrations, Webhooks (you need the Manage Webhooks permission) and choose New Webhook.', 'social-dispatch' ),
				__( 'Give it a name, pick the channel, and choose Copy Webhook URL.', 'social-dispatch' ),
				__( 'Paste the URL below and connect. To post into a forum or thread rather than the channel itself, also enter that thread\'s ID (turn on Developer Mode in Discord, then right-click the thread and choose Copy Thread ID).', 'social-dispatch' ),
			),
			'notes' => array(
				__( 'Limits: 2,000 characters; up to 10 files of at most 20 MiB each, images or video; alt text up to 1,024 characters. Mentions in the text (@everyone, roles, users) are never triggered.', 'social-dispatch' ),
				__( 'To disconnect for good, also delete the webhook in Discord.', 'social-dispatch' ),
			),
			'link'  => null,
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
	 * Not an OAuth platform.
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
	 * Checks the webhook URL's shape, then asks Discord about the webhook.
	 *
	 * @since 0.2.0
	 *
	 * @param ConnectRequest $request The form input.
	 * @return list<ConnectedAccount> One account.
	 *
	 * @throws ConnectException With a message for the user.
	 */
	public function complete( ConnectRequest $request ): array {
		// Section 8: the URL is parsed and must match before anything is requested or stored.
		if ( 1 !== preg_match( self::URL_PATTERN, $request->input( 'webhook_url' ), $match ) ) {
			throw new ConnectException( esc_html__( 'That is not a Discord webhook URL. It starts with https://discord.com/api/webhooks/ followed by a number and a long token.', 'social-dispatch' ) );
		}
		$thread = $request->input( 'thread_id' );
		if ( '' !== $thread && 1 !== preg_match( '/\A\d{5,25}\z/', $thread ) ) {
			throw new ConnectException( esc_html__( 'A thread ID is a number. Leave it empty to post in the channel itself.', 'social-dispatch' ) );
		}

		$response = $this->api->send( 'GET', self::BASE . $match[1] . '/' . $match[2] );
		if ( $response instanceof Failure ) {
			// The message is escaped where it is shown.
			$error = ConnectException::from( $response );
			throw $error;
		}
		$webhook = $response->json();
		if ( ! $response->ok() || Data::str( $webhook, 'id' ) !== $match[1] ) {
			throw new ConnectException( esc_html__( 'Discord does not recognise that webhook. Copy the URL again from the channel settings.', 'social-dispatch' ) );
		}

		$name = Data::str( $webhook, 'name' );
		return array(
			new ConnectedAccount(
				$match[1],
				'' === $name ? __( 'Discord webhook', 'social-dispatch' ) : $name,
				array( 'token' => $match[2] ),
				null,
				array(
					'thread_id' => $thread,
					'guild_id'  => Data::str( $webhook, 'guild_id' ),
				)
			),
		);
	}

	/**
	 * Checks content against Discord's limits.
	 *
	 * @since 0.2.0
	 *
	 * @param Content $content The content.
	 * @return list<string> Problems.
	 */
	public function validate( Content $content ): array {
		return Validator::problems( $content, $this->capabilities(), $content->message_text() );
	}

	/**
	 * Posts a message.
	 *
	 * @since 0.2.0
	 *
	 * @param Content    $content    The content.
	 * @param Connection $connection The account.
	 * @return PublishResult Done or failed; Discord never leaves a post pending.
	 */
	public function publish( Content $content, Connection $connection ): PublishResult {
		$query = array( 'wait' => 'true' );
		if ( '' !== $connection->setting( 'thread_id' ) ) {
			$query['thread_id'] = $connection->setting( 'thread_id' );
		}
		$url     = add_query_arg( $query, $this->webhook( $connection ) );
		$payload = self::payload( $content );

		if ( array() === $content->media ) {
			$response = $this->api->json( 'POST', $url, $payload );
		} else {
			$files       = array();
			$attachments = array();
			foreach ( $content->media as $index => $item ) {
				$bytes = file_get_contents( $item->path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local Media Library file, not a URL.
				if ( false === $bytes ) {
					/* translators: %s: file name. */
					return PublishResult::failed( Failure::permanent( sprintf( __( '%s could not be read from the Media Library.', 'social-dispatch' ), $item->filename() ) ) );
				}
				$name                     = self::file_name( $item, $content->embed );
				$attachments[]            = array(
					'id'          => $index,
					'filename'    => $name,
					'description' => $item->alt,
				);
				$files[ "files[$index]" ] = array(
					'filename' => $name,
					'mime'     => $item->mime,
					'bytes'    => $bytes,
				);
			}
			$json     = wp_json_encode( $payload + array( 'attachments' => $attachments ) );
			$encoded  = Multipart::build( array( 'payload_json' => false === $json ? '{}' : $json ), $files );
			$response = $this->api->send(
				'POST',
				$url,
				array(
					'headers' => array( 'Content-Type' => $encoded['content_type'] ),
					'body'    => $encoded['body'],
					'upload'  => true,
				)
			);
		}

		if ( $response instanceof Failure ) {
			return PublishResult::failed( $response );
		}
		$message = $response->json();
		$id      = Data::str( $message, 'id' );
		if ( ! $response->ok() || 1 !== preg_match( '/\A\d{5,25}\z/', $id ) ) {
			return PublishResult::failed( self::failure( $response ) );
		}
		$guild   = $connection->setting( 'guild_id' );
		$channel = Data::str( $message, 'channel_id' );
		$linked  = 1 === preg_match( '/\A\d{5,25}\z/', $guild ) && 1 === preg_match( '/\A\d{5,25}\z/', $channel );
		return PublishResult::done( $id, $linked ? "https://discord.com/channels/$guild/$channel/$id" : '' );
	}

	/**
	 * Nothing to poll: Discord publishes in one call.
	 *
	 * @since 0.2.0
	 *
	 * @param Target     $target     The target.
	 * @param Connection $connection The account.
	 * @return PublishResult A permanent failure.
	 */
	public function poll_status( Target $target, Connection $connection ): PublishResult {
		unset( $target, $connection );
		return PublishResult::failed( Failure::permanent( __( 'Discord has no pending posts to check.', 'social-dispatch' ) ) );
	}

	/**
	 * Changes a message's text and embed. Its files stay as they are.
	 *
	 * @since 0.2.0
	 *
	 * @param Target     $target     The target.
	 * @param Content    $content    The new content.
	 * @param Connection $connection The account.
	 * @return Result Success or failure.
	 */
	public function edit( Target $target, Content $content, Connection $connection ): Result {
		$response = $this->api->json( 'PATCH', $this->message_url( $target, $connection ), self::payload( $content, true ) );
		if ( $response instanceof Failure ) {
			return Result::failed( $response );
		}
		return $response->ok() ? Result::ok() : Result::failed( self::failure( $response ) );
	}

	/**
	 * Deletes a message.
	 *
	 * @since 0.2.0
	 *
	 * @param Target     $target     The target.
	 * @param Connection $connection The account.
	 * @return Result Success, also when the message was already gone.
	 */
	public function delete( Target $target, Connection $connection ): Result {
		$response = $this->api->send( 'DELETE', $this->message_url( $target, $connection ) );
		if ( $response instanceof Failure ) {
			return Result::failed( $response );
		}
		$gone = 404 === $response->status && self::UNKNOWN_WEBHOOK !== Data::int( $response->json(), 'code' );
		return $response->ok() || $gone ? Result::ok() : Result::failed( self::failure( $response ) );
	}

	/**
	 * Checks that the webhook still exists.
	 *
	 * @since 0.2.0
	 *
	 * @param Connection $connection The account.
	 * @return Result Success or failure.
	 */
	public function check_health( Connection $connection ): Result {
		$response = $this->api->send( 'GET', $this->webhook( $connection ) );
		if ( $response instanceof Failure ) {
			return Result::failed( $response );
		}
		return $response->ok() ? Result::ok() : Result::failed( self::failure( $response ) );
	}

	/**
	 * The message body shared by publish and edit.
	 *
	 * @since 0.2.0
	 *
	 * @param Content $content The content.
	 * @param bool    $edit    Whether the body replaces a sent message (since 1.5.0).
	 * @return array<string, mixed> The JSON payload.
	 */
	private static function payload( Content $content, bool $edit = false ): array {
		$payload = array(
			'content'          => $content->message_text(),
			// Threat 17: nothing in the text may ping anyone, so no mention type is allowed.
			'allowed_mentions' => array( 'parse' => array() ),
		);
		if ( null !== $content->embed ) {
			$payload['embeds'] = array( self::embed( $content->embed ) );
		} elseif ( $edit ) {
			// An edit that leaves `embeds` out keeps the old one: an empty list takes it away.
			$payload['embeds'] = array();
		}
		return $payload;
	}

	/**
	 * An embed as Discord takes it (since 1.5.0).
	 *
	 * Empty fields are left out. The image is one of the message's own files,
	 * named with `attachment://`, so Discord shows it inside the card and the
	 * site's address is never needed. On an edit the files are not sent again;
	 * the name then refers to the file already on the message.
	 *
	 * @since 1.5.0
	 *
	 * @param Embed $embed The embed.
	 * @return array<string, mixed> The embed object.
	 */
	private static function embed( Embed $embed ): array {
		$out = array();
		if ( '' !== trim( $embed->title ) ) {
			$out['title'] = trim( $embed->title );
		}
		if ( '' !== trim( $embed->description ) ) {
			$out['description'] = trim( $embed->description );
		}
		if ( '' !== $embed->url ) {
			$out['url'] = $embed->url;
		}
		if ( null !== $embed->color ) {
			$out['color'] = $embed->color;
		}
		if ( null !== $embed->image ) {
			$out['image'] = array( 'url' => 'attachment://' . self::safe_name( $embed->image->filename() ) );
		}
		return $out;
	}

	/**
	 * The name a file is uploaded under.
	 *
	 * @since 1.5.0
	 *
	 * @param Media      $item  The file.
	 * @param Embed|null $embed The message's embed, if any.
	 * @return string The file's own name; for the embed's image, a name `attachment://` can refer to.
	 */
	private static function file_name( Media $item, ?Embed $embed ): string {
		$is_image = null !== $embed && null !== $embed->image && $embed->image->id === $item->id && $embed->image->path === $item->path;
		return $is_image ? self::safe_name( $item->filename() ) : $item->filename();
	}

	/**
	 * A file name made only of letters, digits, dots, hyphens and underscores.
	 *
	 * Discord changes other characters in uploaded names, and an
	 * `attachment://` reference must match the name it ends up with.
	 *
	 * @since 1.5.0
	 *
	 * @param string $name The file name.
	 * @return string The safe name; "image" when nothing is left.
	 */
	private static function safe_name( string $name ): string {
		$safe = trim( (string) preg_replace( '/[^A-Za-z0-9._-]+/', '_', $name ), '._' );
		return '' === $safe ? 'image' : $safe;
	}

	/**
	 * The account's webhook URL, always on discord.com.
	 *
	 * @since 0.2.0
	 *
	 * @param Connection $connection The account.
	 * @return string The URL.
	 */
	private function webhook( Connection $connection ): string {
		return self::BASE . rawurlencode( $connection->account->remote_id ) . '/' . rawurlencode( $connection->credential( 'token' ) );
	}

	/**
	 * The URL of a target's live message.
	 *
	 * @since 0.2.0
	 *
	 * @param Target     $target     The target.
	 * @param Connection $connection The account.
	 * @return string The URL.
	 */
	private function message_url( Target $target, Connection $connection ): string {
		$url = $this->webhook( $connection ) . '/messages/' . rawurlencode( $target->remote_id ?? '' );
		return '' === $connection->setting( 'thread_id' ) ? $url : add_query_arg( 'thread_id', $connection->setting( 'thread_id' ), $url );
	}

	/**
	 * Classifies an unsuccessful Discord response.
	 *
	 * @since 0.2.0
	 *
	 * @param Response $response The response.
	 * @return Failure The failure.
	 */
	private static function failure( Response $response ): Failure {
		$body = $response->json();
		if ( 401 === $response->status || ( 404 === $response->status && self::UNKNOWN_WEBHOOK === Data::int( $body, 'code' ) ) ) {
			return Failure::auth( __( 'Discord no longer has this webhook. It was probably deleted in Discord. Reconnect the account with a new webhook URL.', 'social-dispatch' ) );
		}
		$failure = Api::failure( $response, Data::str( $body, 'message' ) );
		$wait    = Data::arr( $body )['retry_after'] ?? null;
		// A 429 body carries the wait in seconds, sometimes with a fraction; it applies when no header did.
		if ( 429 === $response->status && null === $failure->retry_after && is_numeric( $wait ) ) {
			return Failure::retryable( $failure->message, max( 1, (int) ceil( (float) $wait ) ) );
		}
		return $failure;
	}
}
