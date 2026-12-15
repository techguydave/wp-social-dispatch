<?php
/**
 * Discord server events.
 *
 * @package SocialDispatch
 * @since   2.0.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Adapters\Discord;

use SocialDispatch\Adapters\Api;
use SocialDispatch\Adapters\Capabilities;
use SocialDispatch\Adapters\Connection;
use SocialDispatch\Adapters\Content;
use SocialDispatch\Adapters\Data;
use SocialDispatch\Adapters\Failure;
use SocialDispatch\Adapters\PublishResult;
use SocialDispatch\Adapters\Result;
use SocialDispatch\Adapters\TextMeter;
use SocialDispatch\Adapters\Validator;
use SocialDispatch\Http\Response;
use SocialDispatch\Targets\Target;

/**
 * Makes, changes and deletes scheduled events in a Discord server
 * (docs/PLATFORM-CAPABILITIES.md, "Discord").
 *
 * The part of the Discord adapter that deals with events. They are made by
 * the account's bot in the server its channel belongs to. Every event is an
 * "external" one: it has a place and an end time, and belongs to no voice
 * channel.
 *
 * @since 2.0.0
 */
final class ServerEvents {

	/**
	 * API base URL.
	 *
	 * @since 2.0.0
	 * @var string
	 */
	private const BASE = 'https://discord.com/api/v10/guilds/';

	/**
	 * Longest event name.
	 *
	 * @since 2.0.0
	 * @var int
	 */
	private const NAME_LIMIT = 100;

	/**
	 * Longest event description.
	 *
	 * @since 2.0.0
	 * @var int
	 */
	private const DESCRIPTION_LIMIT = 1000;

	/**
	 * Longest place name.
	 *
	 * @since 2.0.0
	 * @var int
	 */
	private const LOCATION_LIMIT = 100;

	/**
	 * Discord's entity type for an event that is not in a voice or stage channel.
	 *
	 * @since 2.0.0
	 * @var int
	 */
	private const EXTERNAL = 3;

	/**
	 * Discord's only privacy level for an event: the server's members.
	 *
	 * @since 2.0.0
	 * @var int
	 */
	private const GUILD_ONLY = 2;

	/**
	 * Discord's error code for an event that no longer exists.
	 *
	 * @since 2.0.0
	 * @var int
	 */
	private const UNKNOWN_EVENT = 10070;

	/**
	 * Discord's error code for a permission the bot lacks.
	 *
	 * @since 2.0.0
	 * @var int
	 */
	private const MISSING_PERMISSIONS = 50013;

	/**
	 * Discord's error code for a server that already has its 100 events to come.
	 *
	 * @since 2.0.0
	 * @var int
	 */
	private const TOO_MANY_EVENTS = 30038;

	/**
	 * Builds the helper.
	 *
	 * @since 2.0.0
	 *
	 * @param Api $api The adapter's request helper, bound to discord.com.
	 */
	public function __construct( private readonly Api $api ) {
	}

	/**
	 * What Discord allows for an event.
	 *
	 * @since 2.0.0
	 *
	 * @return Capabilities The limits; the text is the event's name.
	 */
	public static function rules(): Capabilities {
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
	 * Checks an event against Discord's rules.
	 *
	 * @since 2.0.0
	 *
	 * @param Content $content The content.
	 * @return list<string> Problems.
	 */
	public function validate( Content $content ): array {
		$problems = Validator::event_problems( $content, self::rules() );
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
	 * @since 2.0.0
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
		return PublishResult::done( $id, 'https://discord.com/events/' . rawurlencode( $connection->setting( 'guild_id' ) ) . '/' . $id );
	}

	/**
	 * Changes one event: its name, description, place, times and cover.
	 *
	 * @since 2.0.0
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
	 * @since 2.0.0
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
	 * Where an event is said to happen: its place, or failing that its link.
	 *
	 * @since 2.0.0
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
	 * @since 2.0.0
	 *
	 * @param Content $content The content.
	 * @return array<string, mixed>|Failure The JSON payload, or why the cover could not be read.
	 */
	private static function payload( Content $content ): array|Failure {
		$event = $content->event;
		if ( null === $event ) {
			return Failure::permanent( __( 'There is no event to make.', 'social-dispatch' ) );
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
	 * @since 2.0.0
	 *
	 * @param Connection $connection The account.
	 * @return string The URL.
	 */
	private function events_url( Connection $connection ): string {
		return self::BASE . rawurlencode( $connection->setting( 'guild_id' ) ) . '/scheduled-events';
	}

	/**
	 * The headers of a request made as the bot.
	 *
	 * @since 2.0.0
	 *
	 * @param string $token The bot token.
	 * @return array<string, string> Headers.
	 */
	public static function headers( #[\SensitiveParameter] string $token ): array {
		// The client names the plugin and its version in User-Agent, as for every platform; nothing about the site is sent.
		return array( 'Authorization' => 'Bot ' . $token );
	}

	/**
	 * Classifies an unsuccessful Discord response.
	 *
	 * @since 2.0.0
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
