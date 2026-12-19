<?php
/**
 * The Discord adapter.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Adapters\Discord;

use SocialDispatch\Accounts\Account;
use SocialDispatch\Adapters\Adapter;
use SocialDispatch\Adapters\AlsoMakesEvents;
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
use SocialDispatch\Adapters\ListsChoices;
use SocialDispatch\Adapters\MovesWithin;
use SocialDispatch\Adapters\Media;
use SocialDispatch\Adapters\Multipart;
use SocialDispatch\Adapters\PublishResult;
use SocialDispatch\Adapters\Result;
use SocialDispatch\Adapters\Validator;
use SocialDispatch\Http\Requester;
use SocialDispatch\Http\Response;
use SocialDispatch\Targets\Target;

/**
 * Posts to a Discord channel and makes events in its server, as a bot
 * (docs/PLATFORM-CAPABILITIES.md, "Discord").
 *
 * An account is a bot and one channel: the channel's ID is the account's
 * remote ID, its server's ID is kept in the settings, and the bot's token is
 * stored encrypted. Messages go to the channel; events are made in the
 * server (`ServerEvents`). Requests always go to discord.com.
 *
 * Before 2.0.0 an account was a channel webhook. Nothing is sent through a
 * webhook any more: an account that was connected with one answers every
 * call with an `auth` failure, which marks it as needing reconnection, until
 * it is reconnected with a bot (docs/SPEC-DIFFERENCES.md).
 *
 * @since 0.2.0
 * @since 2.0.0 Connects with a bot instead of a webhook, and makes events.
 * @since 2.4.0 Lists the bot's servers, then a server's channels it can post in, to pick one when connecting; an account changes channel inside its server.
 */
final class DiscordAdapter implements Adapter, AuthStrategy, AlsoMakesEvents, ListsChoices, MovesWithin {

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
	 * API base URL of a channel, for a bot.
	 *
	 * @since 2.0.0
	 * @var string
	 */
	private const CHANNELS = 'https://discord.com/api/v10/channels/';

	/**
	 * API base URL of a server, for a bot.
	 *
	 * @since 2.0.0
	 * @var string
	 */
	private const GUILDS = 'https://discord.com/api/v10/guilds/';

	/**
	 * What an account's `kind` setting says when it is a bot. An account without it was connected with a webhook, before 2.0.0.
	 *
	 * @since 2.0.0
	 * @var string
	 */
	private const BOT = 'bot';

	/**
	 * The channel types a bot can post a message in: text, announcement, and the three kinds of thread.
	 *
	 * @since 2.0.0
	 * @var list<int>
	 */
	private const POSTABLE = array( 0, 5, 10, 11, 12 );

	/**
	 * The channel types that only hold threads: forum and media.
	 *
	 * @since 2.0.0
	 * @var list<int>
	 */
	private const THREADS_ONLY = array( 15, 16 );

	/**
	 * Discord's error code for a channel that no longer exists.
	 *
	 * @since 2.0.0
	 * @var int
	 */
	private const UNKNOWN_CHANNEL = 10003;

	/**
	 * Discord's error code for a message that no longer exists.
	 *
	 * @since 2.0.0
	 * @var int
	 */
	private const UNKNOWN_MESSAGE = 10008;

	/**
	 * Discord's error code for a channel the bot may not see.
	 *
	 * @since 2.0.0
	 * @var int
	 */
	private const MISSING_ACCESS = 50001;

	/**
	 * Discord's error code for something the bot's role does not allow.
	 *
	 * @since 2.0.0
	 * @var int
	 */
	private const MISSING_PERMISSIONS = 50013;

	/**
	 * Discord's error code for changing a message someone else wrote.
	 *
	 * @since 2.0.0
	 * @var int
	 */
	private const NOT_THE_AUTHOR = 50005;

	/**
	 * The shape of a bot token: three dot-separated runs of URL-safe characters.
	 *
	 * @since 2.4.0
	 * @var string
	 */
	private const TOKEN = '/\A[A-Za-z0-9_\-]{20,40}\.[A-Za-z0-9_\-]{4,12}\.[A-Za-z0-9_\-]{20,80}\z/';

	/**
	 * The shape of every Discord ID.
	 *
	 * @since 2.0.0
	 * @var string
	 */
	private const ID = '/\A\d{5,25}\z/';

	/**
	 * Request helper.
	 *
	 * @since 0.2.0
	 * @var Api
	 */
	private readonly Api $api;

	/**
	 * The part that makes server events.
	 *
	 * @since 2.0.0
	 * @var ServerEvents
	 */
	private readonly ServerEvents $events;

	/**
	 * Builds the adapter.
	 *
	 * @since 0.2.0
	 *
	 * @param Requester $http A client bound to HOSTS.
	 */
	public function __construct( Requester $http ) {
		$this->api    = new Api( $http );
		$this->events = new ServerEvents( $this->api );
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
	 * What Discord allows: a message's limits, and beside them an event's.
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
			// 20 MiB, Discord's default limit per file.
			image_bytes: 20971520,
			video_bytes: 20971520,
			alt_limit: 1024,
			can_edit: true,
			can_delete: true,
			embeds: true,
			events: true,
			event_rules: ServerEvents::rules(),
		);
	}

	/**
	 * How Discord accounts connect: a form taking the bot's token and a channel's ID.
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
	 * @since 2.4.0 The channel can be chosen from a list once the token is typed.
	 *
	 * @return list<array{name: string, label: string, type: string, help: string, required: bool, choices?: array{needs: list<string>, button: string}}> The fields.
	 */
	public function fields(): array {
		return array(
			array(
				'name'     => 'bot_token',
				'label'    => __( 'Bot token', 'social-dispatch' ),
				'type'     => 'password',
				'help'     => __( 'From the Bot page of your application in the Discord Developer Portal. Treat it like a password.', 'social-dispatch' ),
				'required' => true,
			),
			array(
				'name'     => 'guild_id',
				'label'    => __( 'Server', 'social-dispatch' ),
				'type'     => 'text',
				'help'     => __( 'The server to post in, where events are made too. Choose "List servers" to pick from the servers the bot is in.', 'social-dispatch' ),
				'required' => false,
				'choices'  => array(
					'needs'  => array( 'bot_token' ),
					'button' => __( 'List servers', 'social-dispatch' ),
				),
			),
			array(
				'name'     => 'channel_id',
				'label'    => __( 'Channel', 'social-dispatch' ),
				'type'     => 'text',
				'help'     => __( 'The channel messages are posted in. Once a server is chosen, pick from its channels and threads the bot can post in, or type a channel ID: turn on Developer Mode in Discord (User Settings, Advanced), then right-click the channel and choose Copy Channel ID.', 'social-dispatch' ),
				'required' => true,
				'choices'  => array(
					'needs'  => array( 'bot_token', 'guild_id' ),
					'button' => __( 'List channels', 'social-dispatch' ),
				),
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
			'intro' => __( 'Discord is connected through a bot that you create yourself and invite to your server. One account is the bot and one channel: it posts messages in that channel and makes events in the channel\'s server.', 'social-dispatch' ),
			'steps' => array(
				__( 'In the Discord Developer Portal, choose New Application and give it a name. Open Bot, choose Reset Token and copy the token.', 'social-dispatch' ),
				__( 'Open OAuth2, URL Generator. Tick the "bot" scope, then the permissions View Channels, Send Messages, Send Messages in Threads, Embed Links, Attach Files, Create Events and Manage Events. Open the generated URL and add the bot to your server (you need the Manage Server permission there).', 'social-dispatch' ),
				__( 'Paste the token below and choose "List servers", then pick the server. Its channels are listed next: the text and announcement channels and the open public threads the bot can post in. Pick the channel to post in. If a channel is missing, give the bot access to it (a private channel needs the bot added), or type its ID instead: turn on Developer Mode in Discord (User Settings, Advanced), right-click the channel and choose Copy Channel ID.', 'social-dispatch' ),
				__( 'Connect. To post in more channels, connect an account for each with the same token.', 'social-dispatch' ),
			),
			'notes' => array(
				__( 'Messages: 2,000 characters; up to 10 files of at most 20 MiB each, images or video; alt text up to 1,024 characters. Mentions in the text (@everyone, roles, users) are never triggered.', 'social-dispatch' ),
				__( 'Events, from the events of an events plugin such as Events Manager or The Events Calendar: name up to 100 characters, description up to 1,000, place up to 100; one cover image (JPEG, PNG or GIF). An event needs a start in the future, and a server holds at most 100 events to come.', 'social-dispatch' ),
				__( 'An account that was connected with a webhook URL (before version 2.0.0) no longer posts. Reconnect it with a bot; its permissions and history are kept. The bot cannot change messages the webhook posted, and can delete them only when its role also has the Manage Messages permission.', 'social-dispatch' ),
				__( 'To disconnect for good, also remove the bot from the server or reset its token.', 'social-dispatch' ),
			),
			'link'  => array(
				'url'   => 'https://discord.com/developers/applications',
				'label' => __( 'Discord Developer Portal', 'social-dispatch' ),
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
	 * Lists the servers the bot is in, for the server field, or one server's channels and active threads the bot can post in, for the channel field.
	 *
	 * @since 2.4.0
	 *
	 * @param string         $field   The field: `guild_id` or `channel_id`.
	 * @param ConnectRequest $request What was typed: the bot token, and for channels the server.
	 * @return array{choices: list<array{value: string, label: string, group: string}>, more: bool} The servers, or the channels under their category's name.
	 *
	 * @throws ConnectException With a message for the user.
	 */
	public function choices( string $field, ConnectRequest $request ): array {
		if ( 'guild_id' !== $field && 'channel_id' !== $field ) {
			throw new ConnectException( esc_html__( 'That field has no list to choose from.', 'social-dispatch' ) );
		}
		$token = $request->input( 'bot_token' );
		// Checked before anything is requested, as when connecting.
		if ( 1 !== preg_match( self::TOKEN, $token ) ) {
			throw new ConnectException( esc_html__( 'That is not a Discord bot token. Copy it again from the Bot page of your application: it is a long line of letters and digits with two dots in it.', 'social-dispatch' ) );
		}
		$list = new ChannelList( $this->api );
		if ( 'guild_id' === $field ) {
			return $list->servers( $token );
		}
		$server = $request->input( 'guild_id' );
		if ( 1 !== preg_match( self::ID, $server ) ) {
			throw new ConnectException( esc_html__( 'Choose the server first.', 'social-dispatch' ) );
		}
		return $list->channels( $token, $server );
	}

	/**
	 * Checks the token's and the ID's shape, then asks Discord for the channel as the bot.
	 *
	 * @since 0.2.0
	 *
	 * @param ConnectRequest $request The form input.
	 * @return list<ConnectedAccount> One account: the channel.
	 *
	 * @throws ConnectException With a message for the user.
	 */
	public function complete( ConnectRequest $request ): array {
		$token   = $request->input( 'bot_token' );
		$channel = $request->input( 'channel_id' );
		// Section 8: both are checked before anything is requested or stored.
		if ( 1 !== preg_match( self::TOKEN, $token ) ) {
			throw new ConnectException( esc_html__( 'That is not a Discord bot token. Copy it again from the Bot page of your application: it is a long line of letters and digits with two dots in it. A webhook URL can no longer be used to connect.', 'social-dispatch' ) );
		}
		if ( 1 !== preg_match( self::ID, $channel ) ) {
			throw new ConnectException( esc_html__( 'A channel ID is a number. Copy it from Discord with Developer Mode on.', 'social-dispatch' ) );
		}

		return array( $this->channel_account( $token, $channel, $request->input( 'guild_id' ) ) );
	}

	/**
	 * Asks Discord for a channel as the bot and describes the account that posts in it.
	 *
	 * @since 2.4.0 Was part of `complete()`.
	 *
	 * @param string $token   The bot token, already checked for its shape.
	 * @param string $channel The channel's ID, already checked for its shape.
	 * @param string $server  The server the channel must be in; empty for any.
	 * @return ConnectedAccount The account: the channel, under its name and its server's.
	 *
	 * @throws ConnectException With a message for the user.
	 */
	private function channel_account( #[\SensitiveParameter] string $token, string $channel, string $server ): ConnectedAccount {
		$headers  = ServerEvents::headers( $token );
		$response = $this->api->send( 'GET', self::CHANNELS . $channel, array( 'headers' => $headers ) );
		if ( $response instanceof Failure ) {
			// The message is escaped where it is shown.
			$error = ConnectException::from( $response );
			throw $error;
		}
		if ( 401 === $response->status ) {
			throw new ConnectException( esc_html__( 'Discord does not accept that bot token. Reset the token in the Developer Portal and paste the new one.', 'social-dispatch' ) );
		}
		$found = $response->json();
		$guild = Data::str( $found, 'guild_id' );
		if ( ! $response->ok() || Data::str( $found, 'id' ) !== $channel || 1 !== preg_match( self::ID, $guild ) ) {
			throw new ConnectException( esc_html__( 'The bot cannot see that channel. Invite the bot to the server, add it to the channel if the channel is private, and check the channel ID.', 'social-dispatch' ) );
		}
		if ( '' !== $server && $server !== $guild ) {
			throw new ConnectException( esc_html__( 'That channel is in another server. Pick one of the server\'s channels from the list.', 'social-dispatch' ) );
		}
		$type = Data::int( $found, 'type' );
		if ( in_array( $type, self::THREADS_ONLY, true ) ) {
			throw new ConnectException( esc_html__( 'That is a forum or media channel, which only holds threads. Use the ID of the thread to post in: right-click the thread and choose Copy Thread ID.', 'social-dispatch' ) );
		}
		if ( ! in_array( $type, self::POSTABLE, true ) ) {
			throw new ConnectException( esc_html__( 'Messages cannot be posted in that kind of channel. Choose a text or announcement channel, or a thread.', 'social-dispatch' ) );
		}

		// The server's name is only for the label and the Settings screen; the account works without it.
		$place = $this->server_name( $guild, $headers );
		$name  = Data::str( $found, 'name' );
		$name  = '' === $name ? __( 'Discord channel', 'social-dispatch' ) : '#' . $name;
		return new ConnectedAccount(
			$channel,
			/* translators: 1: channel name, 2: server name. */
			'' === $place ? $name : sprintf( __( '%1$s in %2$s', 'social-dispatch' ), $name, $place ),
			array( 'token' => $token ),
			null,
			array(
				'kind'       => self::BOT,
				'guild_id'   => $guild,
				'guild_name' => $place,
				// Emptied for an account whose webhook posted in a thread: a bot posts in a thread by giving the thread's ID as the channel.
				'thread_id'  => '',
			)
		);
	}

	/**
	 * A server's name, as the bot reads it.
	 *
	 * @since 2.4.0
	 *
	 * @param string                $guild   The server's ID.
	 * @param array<string, string> $headers The bot's headers.
	 * @return string The name; empty when it cannot be read.
	 */
	private function server_name( string $guild, #[\SensitiveParameter] array $headers ): string {
		$server = $this->api->send( 'GET', self::GUILDS . $guild, array( 'headers' => $headers ) );
		return $server instanceof Failure || ! $server->ok() ? '' : mb_substr( sanitize_text_field( Data::str( $server->json(), 'name' ) ), 0, 100 );
	}

	/**
	 * The setting that names an account's server, which a move or a reconnect keeps.
	 *
	 * @since 2.4.0
	 *
	 * @return string "guild_id".
	 */
	public function fixed_setting(): string {
		return 'guild_id';
	}

	/**
	 * The server a bot account posts in, to show it read-only.
	 *
	 * @since 2.4.0
	 *
	 * @param Account $account The account.
	 * @return array{label: string, id: string, name: string, moves: string}|null The server; null for an account still on a webhook, which has none.
	 */
	public function place( Account $account ): ?array {
		$server = $account->settings['guild_id'] ?? '';
		$name   = $account->settings['guild_name'] ?? '';
		if ( self::BOT !== ( $account->settings['kind'] ?? '' ) || ! is_string( $server ) || 1 !== preg_match( self::ID, $server ) ) {
			return null;
		}
		return array(
			'label' => __( 'Server', 'social-dispatch' ),
			'id'    => $server,
			'name'  => is_string( $name ) ? $name : '',
			'moves' => __( 'Channel', 'social-dispatch' ),
		);
	}

	/**
	 * Lists the channels and threads a bot account may move to, in its own server.
	 *
	 * @since 2.4.0
	 *
	 * @param Connection $connection The account.
	 * @return array{choices: list<array{value: string, label: string, group: string}>, more: bool, name: string} The channels, and the server's name now.
	 *
	 * @throws ConnectException With a message for the user.
	 */
	public function places( Connection $connection ): array {
		$token  = $connection->credential( 'token' );
		$server = $connection->setting( 'guild_id' );
		if ( null !== self::retired( $connection ) || 1 !== preg_match( self::TOKEN, $token ) || 1 !== preg_match( self::ID, $server ) ) {
			throw new ConnectException( esc_html__( 'This account cannot change channel until it is reconnected with a bot.', 'social-dispatch' ) );
		}
		return ( new ChannelList( $this->api ) )->channels( $token, $server ) + array( 'name' => $this->server_name( $server, ServerEvents::headers( $token ) ) );
	}

	/**
	 * Checks a channel of the account's own server and describes the account there.
	 *
	 * @since 2.4.0
	 *
	 * @param Connection $connection The account.
	 * @param string     $remote_id  The channel's ID.
	 * @return ConnectedAccount The account in that channel, with the same token.
	 *
	 * @throws ConnectException With a message for the user.
	 */
	public function move( Connection $connection, string $remote_id ): ConnectedAccount {
		$token  = $connection->credential( 'token' );
		$server = $connection->setting( 'guild_id' );
		if ( null !== self::retired( $connection ) || 1 !== preg_match( self::TOKEN, $token ) || 1 !== preg_match( self::ID, $server ) ) {
			throw new ConnectException( esc_html__( 'This account cannot change channel until it is reconnected with a bot.', 'social-dispatch' ) );
		}
		if ( 1 !== preg_match( self::ID, $remote_id ) ) {
			throw new ConnectException( esc_html__( 'A channel ID is a number. Copy it from Discord with Developer Mode on.', 'social-dispatch' ) );
		}
		return $this->channel_account( $token, $remote_id, $server );
	}

	/**
	 * Checks content against Discord's limits: an event's when the target makes one, a message's otherwise.
	 *
	 * @since 0.2.0
	 *
	 * @param Content $content The content.
	 * @return list<string> Problems.
	 */
	public function validate( Content $content ): array {
		if ( null !== $content->event ) {
			return $this->events->validate( $content );
		}
		return Validator::problems( $content, $this->capabilities(), $content->message_text() );
	}

	/**
	 * Posts a message in the account's channel, or makes an event in its server.
	 *
	 * @since 0.2.0
	 *
	 * @param Content    $content    The content.
	 * @param Connection $connection The account.
	 * @return PublishResult Done or failed; Discord never leaves a post pending.
	 */
	public function publish( Content $content, Connection $connection ): PublishResult {
		$retired = self::retired( $connection );
		if ( null !== $retired ) {
			return PublishResult::failed( $retired );
		}
		if ( null !== $content->event ) {
			return $this->events->publish( $content, $connection );
		}

		$url     = self::CHANNELS . rawurlencode( $connection->account->remote_id ) . '/messages';
		$headers = ServerEvents::headers( $connection->credential( 'token' ) );
		$payload = self::payload( $content );

		if ( array() === $content->media ) {
			$response = $this->api->json( 'POST', $url, $payload, $headers );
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
					'headers' => array( 'Content-Type' => $encoded['content_type'] ) + $headers,
					'body'    => $encoded['body'],
					'upload'  => true,
				)
			);
		}

		if ( $response instanceof Failure ) {
			return PublishResult::failed( $response );
		}
		$id = Data::str( $response->json(), 'id' );
		if ( ! $response->ok() || 1 !== preg_match( self::ID, $id ) ) {
			return PublishResult::failed( self::failure( $response ) );
		}
		$guild   = $connection->setting( 'guild_id' );
		$channel = $connection->account->remote_id;
		$linked  = 1 === preg_match( self::ID, $guild ) && 1 === preg_match( self::ID, $channel );
		// The address names the channel, which is how a later edit or delete finds the message again.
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
	 * Changes a message's text and embed, or an event. A message's files stay as they are.
	 *
	 * @since 0.2.0
	 *
	 * @param Target     $target     The target.
	 * @param Content    $content    The new content.
	 * @param Connection $connection The account.
	 * @return Result Success or failure.
	 */
	public function edit( Target $target, Content $content, Connection $connection ): Result {
		$retired = self::retired( $connection );
		if ( null !== $retired ) {
			return Result::failed( $retired );
		}
		if ( null !== $content->event ) {
			return $this->events->edit( $target, $content, $connection );
		}
		$response = $this->api->json( 'PATCH', self::message_url( $target, $connection ), self::payload( $content, true ), ServerEvents::headers( $connection->credential( 'token' ) ) );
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
		$retired = self::retired( $connection );
		if ( null !== $retired ) {
			return Result::failed( $retired );
		}
		$response = $this->api->send( 'DELETE', self::message_url( $target, $connection ), array( 'headers' => ServerEvents::headers( $connection->credential( 'token' ) ) ) );
		if ( $response instanceof Failure ) {
			return Result::failed( $response );
		}
		$code = Data::int( $response->json(), 'code' );
		if ( $response->ok() || ( 404 === $response->status && self::UNKNOWN_MESSAGE === $code ) ) {
			return Result::ok();
		}
		if ( self::MISSING_PERMISSIONS === $code ) {
			// A bot deletes its own messages freely; this is a message the account's former webhook posted.
			return Result::failed( Failure::permanent( __( 'The bot may not delete this message. A message that was posted before the account was connected with a bot can only be deleted by a bot whose role has the Manage Messages permission. Give it that permission in Discord and try again, or delete the message in Discord.', 'social-dispatch' ) ) );
		}
		return Result::failed( self::failure( $response ) );
	}

	/**
	 * Deletes an event from the account's server.
	 *
	 * @since 2.0.0
	 *
	 * @param Target     $target     The target, pointing at the event.
	 * @param Connection $connection The account.
	 * @return Result Success, also when the event was already gone.
	 */
	public function delete_event( Target $target, Connection $connection ): Result {
		$retired = self::retired( $connection );
		return null !== $retired ? Result::failed( $retired ) : $this->events->delete( $target, $connection );
	}

	/**
	 * Checks that the bot still sees the channel.
	 *
	 * @since 0.2.0
	 *
	 * @param Connection $connection The account.
	 * @return Result Success or failure.
	 */
	public function check_health( Connection $connection ): Result {
		$retired = self::retired( $connection );
		if ( null !== $retired ) {
			return Result::failed( $retired );
		}
		$response = $this->api->send( 'GET', self::CHANNELS . rawurlencode( $connection->account->remote_id ), array( 'headers' => ServerEvents::headers( $connection->credential( 'token' ) ) ) );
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
	 * Why an account that was connected with a webhook does nothing.
	 *
	 * Webhooks are no longer used (since 2.0.0), and a webhook's token is not
	 * a bot's, so there is nothing to call Discord with. An `auth` failure is
	 * what marks an account as needing reconnection and tells administrators.
	 *
	 * @since 2.0.0
	 *
	 * @param Connection $connection The account.
	 * @return Failure|null The failure; null for an account connected with a bot.
	 */
	private static function retired( Connection $connection ): ?Failure {
		if ( self::BOT === $connection->setting( 'kind' ) ) {
			return null;
		}
		return Failure::auth( __( 'This Discord account was connected with a webhook, which Social Dispatch no longer uses. Reconnect it with a bot token and the channel\'s ID. Its permissions and history are kept.', 'social-dispatch' ) );
	}

	/**
	 * The URL of a target's live message.
	 *
	 * The message is looked for in the channel its own address names, and in
	 * the account's channel when it has none. They differ for a message sent
	 * before the account was reconnected to another channel, and for one its
	 * former webhook posted in a thread.
	 *
	 * @since 0.2.0
	 *
	 * @param Target     $target     The target.
	 * @param Connection $connection The account.
	 * @return string The URL, always on discord.com.
	 */
	private static function message_url( Target $target, Connection $connection ): string {
		$message = $target->remote_id ?? '';
		$channel = $connection->account->remote_id;
		$found   = array();
		if ( 1 === preg_match( '#\Ahttps://discord\.com/channels/\d{5,25}/(\d{5,25})/(\d{5,25})\z#', $target->remote_url ?? '', $found ) && $found[2] === $message ) {
			$channel = $found[1];
		}
		return self::CHANNELS . rawurlencode( $channel ) . '/messages/' . rawurlencode( $message );
	}

	/**
	 * Classifies an unsuccessful Discord response to a call about the channel or a message.
	 *
	 * @since 0.2.0
	 *
	 * @param Response $response The response.
	 * @return Failure The failure.
	 */
	private static function failure( Response $response ): Failure {
		$body = $response->json();
		$code = Data::int( $body, 'code' );
		if ( 401 === $response->status ) {
			return Failure::auth( __( 'Discord no longer accepts this bot token. It was probably reset. Reconnect the account with the new token.', 'social-dispatch' ) );
		}
		if ( self::UNKNOWN_CHANNEL === $code ) {
			return Failure::auth( __( 'Discord no longer has this channel. It was probably deleted. Reconnect the account with another channel.', 'social-dispatch' ) );
		}
		if ( self::MISSING_ACCESS === $code ) {
			return Failure::auth( __( 'The bot can no longer see this channel. Invite the bot to the server again, or add it to the channel if the channel is private, then check the account.', 'social-dispatch' ) );
		}
		if ( self::MISSING_PERMISSIONS === $code ) {
			return Failure::permanent( __( 'The bot may not post in this channel. Give its role the Send Messages, Embed Links and Attach Files permissions there (and Send Messages in Threads for a thread), then try again.', 'social-dispatch' ) );
		}
		if ( self::NOT_THE_AUTHOR === $code ) {
			return Failure::permanent( __( 'Discord only lets a bot change its own messages, and this one was posted before the account was connected with a bot. Change it in Discord, or delete it and share again.', 'social-dispatch' ) );
		}
		$failure = Api::failure( $response, Data::str( $body, 'message' ) );
		$wait    = Data::arr( $body )['retry_after'] ?? null;
		// A 429 body carries the wait in seconds, sometimes with a fraction; it applies when no header did.
		if ( 429 === $response->status && null === $failure->retry_after && is_numeric( $wait ) ) {
			return Failure::retryable( $failure->message, Api::wait( $wait ) );
		}
		return $failure;
	}
}
