<?php
/**
 * The Discord server events adapter.
 *
 * @package SocialDispatch
 * @since   1.6.0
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
use SocialDispatch\Adapters\Failure;
use SocialDispatch\Adapters\PublishResult;
use SocialDispatch\Adapters\Result;
use SocialDispatch\Adapters\TextMeter;
use SocialDispatch\Adapters\Validator;
use SocialDispatch\Http\Requester;
use SocialDispatch\Http\Response;
use SocialDispatch\Targets\Target;

/**
 * Makes scheduled events in a Discord server through a bot
 * (docs/PLATFORM-CAPABILITIES.md, "Discord server events").
 *
 * A channel webhook, which the Discord adapter posts with, cannot make
 * events; Discord's Guild Scheduled Event API takes a bot token. The account
 * is one server: its ID is the remote ID and the bot's token is stored
 * encrypted. Every event is an "external" one: it has a place and an end
 * time, and belongs to no voice channel.
 *
 * @since 1.6.0
 */
final class DiscordEventsAdapter implements Adapter, AuthStrategy {

	/**
	 * Platform slug.
	 *
	 * @since 1.6.0
	 * @var string
	 */
	public const SLUG = 'discord_events';

	/**
	 * The only host requests are sent to.
	 *
	 * @since 1.6.0
	 * @var list<string>
	 */
	public const HOSTS = array( 'discord.com' );

	/**
	 * API base URL.
	 *
	 * @since 1.6.0
	 * @var string
	 */
	private const BASE = 'https://discord.com/api/v10/guilds/';

	/**
	 * Longest event name.
	 *
	 * @since 1.6.0
	 * @var int
	 */
	private const NAME_LIMIT = 100;

	/**
	 * Longest event description.
	 *
	 * @since 1.6.0
	 * @var int
	 */
	private const DESCRIPTION_LIMIT = 1000;

	/**
	 * Longest place name.
	 *
	 * @since 1.6.0
	 * @var int
	 */
	private const LOCATION_LIMIT = 100;

	/**
	 * Discord's entity type for an event that is not in a voice or stage channel.
	 *
	 * @since 1.6.0
	 * @var int
	 */
	private const EXTERNAL = 3;

	/**
	 * Discord's only privacy level for an event: the server's members.
	 *
	 * @since 1.6.0
	 * @var int
	 */
	private const GUILD_ONLY = 2;

	/**
	 * Discord's error code for an event that no longer exists.
	 *
	 * @since 1.6.0
	 * @var int
	 */
	private const UNKNOWN_EVENT = 10070;

	/**
	 * Discord's error code for a permission the bot lacks.
	 *
	 * @since 1.6.0
	 * @var int
	 */
	private const MISSING_PERMISSIONS = 50013;

	/**
	 * Discord's error code for a server that already has its 100 events to come.
	 *
	 * @since 1.6.0
	 * @var int
	 */
	private const TOO_MANY_EVENTS = 30038;

	/**
	 * Request helper.
	 *
	 * @since 1.6.0
	 * @var Api
	 */
	private readonly Api $api;

	/**
	 * Builds the adapter.
	 *
	 * @since 1.6.0
	 *
	 * @param Requester $http A client bound to HOSTS.
	 */
	public function __construct( Requester $http ) {
		$this->api = new Api( $http );
	}

	/**
	 * The platform's slug.
	 *
	 * @since 1.6.0
	 *
	 * @return string "discord_events".
	 */
	public function slug(): string {
		return self::SLUG;
	}

	/**
	 * The platform's name.
	 *
	 * @since 1.6.0
	 *
	 * @return string The name.
	 */
	public function name(): string {
		return __( 'Discord events', 'social-dispatch' );
	}

	/**
	 * What Discord allows for a server event.
	 *
	 * @since 1.6.0
	 *
	 * @return Capabilities The limits; the text is the event's name.
	 */
	public function capabilities(): Capabilities {
		return new Capabilities(
			text_limit: self::NAME_LIMIT,
			max_media: 1,
			image_types: array( 'image/jpeg', 'image/png', 'image/gif' ),
			// 8 MiB: the cover travels inside the request, which must stay well under Discord's request size limit.
			image_bytes: 8388608,
			can_edit: true,
			can_delete: true,
			events: true,
			event_description: self::DESCRIPTION_LIMIT,
		);
	}

	/**
	 * How these accounts connect: a form taking the bot token and the server's ID.
	 *
	 * @since 1.6.0
	 *
	 * @return AuthStrategy This object.
	 */
	public function auth(): AuthStrategy {
		return $this;
	}

	/**
	 * The strategy type.
	 *
	 * @since 1.6.0
	 *
	 * @return string AuthStrategy::FORM.
	 */
	public function type(): string {
		return AuthStrategy::FORM;
	}

	/**
	 * The connect form's fields.
	 *
	 * @since 1.6.0
	 *
	 * @return list<array{name: string, label: string, type: string, help: string, required: bool}> The fields.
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
				'label'    => __( 'Server ID', 'social-dispatch' ),
				'type'     => 'text',
				'help'     => __( 'Turn on Developer Mode in Discord (User Settings, Advanced), then right-click the server and choose Copy Server ID.', 'social-dispatch' ),
				'required' => true,
			),
		);
	}

	/**
	 * How to set this platform up, as the README has it, for the connect form.
	 *
	 * @since 1.6.0
	 *
	 * @return array{intro: string, steps: list<string>, notes: list<string>, link: array{url: string, label: string}|null} The steps, in words for the site's administrator.
	 */
	public function setup(): array {
		return array(
			'intro' => __( 'Events in a Discord server are made by a bot, which a webhook cannot do. You create the bot yourself, invite it to your server, and paste its token here. It needs no permission other than events.', 'social-dispatch' ),
			'steps' => array(
				__( 'In the Discord Developer Portal, choose New Application and give it a name. Open Bot, choose Reset Token and copy the token.', 'social-dispatch' ),
				__( 'Open OAuth2, URL Generator. Tick the "bot" scope, then the permissions Create Events and Manage Events. Open the generated URL and add the bot to your server (you need the Manage Server permission there).', 'social-dispatch' ),
				__( 'In Discord, turn on Developer Mode (User Settings, Advanced), right-click the server and choose Copy Server ID.', 'social-dispatch' ),
				__( 'Paste the token and the server ID below and connect.', 'social-dispatch' ),
			),
			'notes' => array(
				__( 'This account makes events only, from the events of an events plugin such as Events Manager or The Events Calendar. To post messages to a channel, connect a Discord webhook as well.', 'social-dispatch' ),
				__( 'Limits: name up to 100 characters, description up to 1,000, place up to 100; one cover image (JPEG, PNG or GIF). An event needs a start in the future, and a server holds at most 100 events to come.', 'social-dispatch' ),
				__( 'To disconnect for good, also remove the bot from the server or reset its token.', 'social-dispatch' ),
			),
			'link'  => array(
				'url'   => 'https://discord.com/developers/applications',
				'label' => __( 'Discord Developer Portal', 'social-dispatch' ),
			),
		);
	}

	/**
	 * The app credentials needed: none are stored apart from the account's own token.
	 *
	 * @since 1.6.0
	 *
	 * @return string Empty.
	 */
	public function app(): string {
		return '';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 1.6.0
	 */
	public function app_config(): ?array {
		return null;
	}

	/**
	 * Not an OAuth platform.
	 *
	 * @since 1.6.0
	 *
	 * @param ConnectRequest $request Unused.
	 * @return string Empty.
	 */
	public function authorize_url( ConnectRequest $request ): string {
		unset( $request );
		return '';
	}

	/**
	 * Checks the token's and the ID's shape, then asks Discord for the server as the bot.
	 *
	 * @since 1.6.0
	 *
	 * @param ConnectRequest $request The form input.
	 * @return list<ConnectedAccount> One account: the server.
	 *
	 * @throws ConnectException With a message for the user.
	 */
	public function complete( ConnectRequest $request ): array {
		$token = $request->input( 'bot_token' );
		$guild = $request->input( 'guild_id' );
		// Section 8: both are checked before anything is requested or stored. A bot token is three dot-separated runs of URL-safe characters.
		if ( 1 !== preg_match( '/\A[A-Za-z0-9_\-]{10,40}\.[A-Za-z0-9_\-]{4,12}\.[A-Za-z0-9_\-]{20,80}\z/', $token ) ) {
			throw new ConnectException( esc_html__( 'That is not a Discord bot token. Copy it again from the Bot page of your application: it is a long line of letters and digits with two dots in it.', 'social-dispatch' ) );
		}
		if ( 1 !== preg_match( '/\A\d{5,25}\z/', $guild ) ) {
			throw new ConnectException( esc_html__( 'A server ID is a number. Copy it from Discord with Developer Mode on.', 'social-dispatch' ) );
		}

		$response = $this->api->send( 'GET', self::BASE . $guild, array( 'headers' => self::headers( $token ) ) );
		if ( $response instanceof Failure ) {
			// The message is escaped where it is shown.
			$error = ConnectException::from( $response );
			throw $error;
		}
		if ( 401 === $response->status ) {
			throw new ConnectException( esc_html__( 'Discord does not accept that bot token. Reset the token in the Developer Portal and paste the new one.', 'social-dispatch' ) );
		}
		$server = $response->json();
		if ( ! $response->ok() || Data::str( $server, 'id' ) !== $guild ) {
			throw new ConnectException( esc_html__( 'The bot cannot see that server. Invite the bot to the server first, and check the server ID.', 'social-dispatch' ) );
		}

		$name = Data::str( $server, 'name' );
		return array(
			new ConnectedAccount(
				$guild,
				'' === $name ? __( 'Discord server', 'social-dispatch' ) : $name,
				array( 'token' => $token )
			),
		);
	}

	/**
	 * Checks an event against Discord's rules.
	 *
	 * @since 1.6.0
	 *
	 * @param Content $content The content.
	 * @return list<string> Problems.
	 */
	public function validate( Content $content ): array {
		$problems = Validator::event_problems( $content, $this->capabilities() );
		$event    = $content->event;
		if ( null === $event ) {
			return $problems;
		}
		if ( '' === self::location( $content ) ) {
			$problems[] = __( 'Discord needs a place for an event. Give the event a location in WordPress, or keep its link.', 'social-dispatch' );
		}
		if ( $event->start > 0 && $event->start <= time() ) {
			$problems[] = __( 'This event has already started. Discord only takes events that start in the future.', 'social-dispatch' );
		}
		return $problems;
	}

	/**
	 * Makes one event.
	 *
	 * @since 1.6.0
	 *
	 * @param Content    $content    The content, with the event on one of its dates.
	 * @param Connection $connection The account.
	 * @return PublishResult Done or failed; Discord never leaves an event pending.
	 */
	public function publish( Content $content, Connection $connection ): PublishResult {
		$payload = self::payload( $content );
		if ( $payload instanceof Failure ) {
			return PublishResult::failed( $payload );
		}
		$response = $this->api->json( 'POST', $this->events_url( $connection ), $payload, self::headers( $connection->credential( 'token' ) ) );
		if ( $response instanceof Failure ) {
			return PublishResult::failed( $response );
		}
		$id = Data::str( $response->json(), 'id' );
		if ( ! $response->ok() || 1 !== preg_match( '/\A\d{5,25}\z/', $id ) ) {
			return PublishResult::failed( self::failure( $response ) );
		}
		return PublishResult::done( $id, 'https://discord.com/events/' . rawurlencode( $connection->account->remote_id ) . '/' . $id );
	}

	/**
	 * Nothing to poll: Discord makes an event in one call.
	 *
	 * @since 1.6.0
	 *
	 * @param Target     $target     The target.
	 * @param Connection $connection The account.
	 * @return PublishResult A permanent failure.
	 */
	public function poll_status( Target $target, Connection $connection ): PublishResult {
		unset( $target, $connection );
		return PublishResult::failed( Failure::permanent( __( 'Discord has no pending events to check.', 'social-dispatch' ) ) );
	}

	/**
	 * Changes one event: its name, description, place, times and cover.
	 *
	 * @since 1.6.0
	 *
	 * @param Target     $target     The target, pointing at the event.
	 * @param Content    $content    The new content.
	 * @param Connection $connection The account.
	 * @return Result Success or failure.
	 */
	public function edit( Target $target, Content $content, Connection $connection ): Result {
		$payload = self::payload( $content );
		if ( $payload instanceof Failure ) {
			return Result::failed( $payload );
		}
		$response = $this->api->json( 'PATCH', $this->events_url( $connection ) . '/' . rawurlencode( $target->remote_id ?? '' ), $payload, self::headers( $connection->credential( 'token' ) ) );
		if ( $response instanceof Failure ) {
			return Result::failed( $response );
		}
		return $response->ok() ? Result::ok() : Result::failed( self::failure( $response ) );
	}

	/**
	 * Deletes one event.
	 *
	 * @since 1.6.0
	 *
	 * @param Target     $target     The target, pointing at the event.
	 * @param Connection $connection The account.
	 * @return Result Success, also when the event was already gone (Discord removes an event once it is over).
	 */
	public function delete( Target $target, Connection $connection ): Result {
		$response = $this->api->send( 'DELETE', $this->events_url( $connection ) . '/' . rawurlencode( $target->remote_id ?? '' ), array( 'headers' => self::headers( $connection->credential( 'token' ) ) ) );
		if ( $response instanceof Failure ) {
			return Result::failed( $response );
		}
		$gone = 404 === $response->status && self::UNKNOWN_EVENT === Data::int( $response->json(), 'code' );
		return $response->ok() || $gone ? Result::ok() : Result::failed( self::failure( $response ) );
	}

	/**
	 * Checks that the bot still sees the server.
	 *
	 * @since 1.6.0
	 *
	 * @param Connection $connection The account.
	 * @return Result Success or failure.
	 */
	public function check_health( Connection $connection ): Result {
		$response = $this->api->send( 'GET', self::BASE . rawurlencode( $connection->account->remote_id ), array( 'headers' => self::headers( $connection->credential( 'token' ) ) ) );
		if ( $response instanceof Failure ) {
			return Result::failed( $response );
		}
		return $response->ok() ? Result::ok() : Result::failed( self::failure( $response ) );
	}

	/**
	 * Where an event is said to happen: its place, or failing that its link.
	 *
	 * @since 1.6.0
	 *
	 * @param Content $content The content.
	 * @return string The place, cut to Discord's limit; empty when there is neither a place nor a link short enough.
	 */
	private static function location( Content $content ): string {
		$place = null === $content->event ? '' : trim( $content->event->location );
		if ( '' !== $place ) {
			// The place is read from the events plugin, not written for this account, so it is cut rather than refused.
			return TextMeter::characters( $place ) > self::LOCATION_LIMIT ? rtrim( mb_substr( $place, 0, self::LOCATION_LIMIT - 1 ) ) . '…' : $place;
		}
		return TextMeter::characters( $content->link ) <= self::LOCATION_LIMIT ? $content->link : '';
	}

	/**
	 * The event as Discord takes it, for both making and changing one.
	 *
	 * @since 1.6.0
	 *
	 * @param Content $content The content.
	 * @return array<string, mixed>|Failure The JSON payload, or why the cover could not be read.
	 */
	private static function payload( Content $content ): array|Failure {
		$event = $content->event;
		if ( null === $event ) {
			return Failure::permanent( __( 'This account makes events only.', 'social-dispatch' ) );
		}
		$payload = array(
			'name'                 => trim( $content->text ),
			'description'          => $content->event_description(),
			'privacy_level'        => self::GUILD_ONLY,
			'entity_type'          => self::EXTERNAL,
			'entity_metadata'      => array( 'location' => self::location( $content ) ),
			'scheduled_start_time' => gmdate( 'Y-m-d\TH:i:s\Z', $event->start ),
			// An external event must end after it starts; an event stored without an end is given an hour.
			'scheduled_end_time'   => gmdate( 'Y-m-d\TH:i:s\Z', $event->end > $event->start ? $event->end : $event->start + 3600 ),
		);
		$cover = $content->images()[0] ?? null;
		if ( null !== $cover ) {
			$bytes = file_get_contents( $cover->path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local Media Library file, not a URL.
			if ( false === $bytes ) {
				/* translators: %s: file name. */
				return Failure::permanent( sprintf( __( '%s could not be read from the Media Library.', 'social-dispatch' ), $cover->filename() ) );
			}
			$payload['image'] = 'data:' . $cover->mime . ';base64,' . base64_encode( $bytes ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Discord takes an image as a data URI.
		}
		return $payload;
	}

	/**
	 * The server's events endpoint, always on discord.com.
	 *
	 * @since 1.6.0
	 *
	 * @param Connection $connection The account.
	 * @return string The URL.
	 */
	private function events_url( Connection $connection ): string {
		return self::BASE . rawurlencode( $connection->account->remote_id ) . '/scheduled-events';
	}

	/**
	 * The headers of a request made as the bot.
	 *
	 * @since 1.6.0
	 *
	 * @param string $token The bot token.
	 * @return array<string, string> Headers.
	 */
	private static function headers( #[\SensitiveParameter] string $token ): array {
		// The client names the plugin and its version in User-Agent, as for every platform; nothing about the site is sent.
		return array( 'Authorization' => 'Bot ' . $token );
	}

	/**
	 * Classifies an unsuccessful Discord response.
	 *
	 * @since 1.6.0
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
		if ( self::MISSING_PERMISSIONS === $code ) {
			return Failure::permanent( __( 'The bot may not manage events in this server. Give its role the Create Events and Manage Events permissions in Discord, then try again.', 'social-dispatch' ) );
		}
		if ( self::TOO_MANY_EVENTS === $code ) {
			return Failure::permanent( __( 'This Discord server already has 100 events to come, which is the most Discord allows. Remove some, or keep fewer dates of repeating events live.', 'social-dispatch' ) );
		}
		if ( 403 === $response->status || ( 404 === $response->status && self::UNKNOWN_EVENT !== $code ) ) {
			return Failure::auth( __( 'The bot can no longer see this Discord server. Invite it again, then reconnect the account.', 'social-dispatch' ) );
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
