<?php
/**
 * A scripted platform that posts messages and makes events from one account.
 *
 * @package SocialDispatch\Tests
 * @since   2.0.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Integration\Events;

use SocialDispatch\Adapters\Adapter;
use SocialDispatch\Adapters\AlsoMakesEvents;
use SocialDispatch\Adapters\AuthStrategy;
use SocialDispatch\Adapters\Capabilities;
use SocialDispatch\Adapters\ConnectedAccount;
use SocialDispatch\Adapters\Connection;
use SocialDispatch\Adapters\ConnectRequest;
use SocialDispatch\Adapters\Content;
use SocialDispatch\Adapters\Failure;
use SocialDispatch\Adapters\PublishResult;
use SocialDispatch\Adapters\Result;
use SocialDispatch\Adapters\Validator;
use SocialDispatch\Targets\Target;

/**
 * Stands in for a platform such as Discord, whose accounts do both.
 *
 * Records every call with what it was about, an event or a message, so a
 * test can tell which of the two a target became. Nothing leaves the site.
 *
 * @since 2.0.0
 */
final class FakeDualAdapter implements Adapter, AuthStrategy, AlsoMakesEvents {

	/**
	 * Platform slug.
	 *
	 * @since 2.0.0
	 * @var string
	 */
	public const SLUG = 'fake_dual';

	/**
	 * The calls made, in order: the call, then "event" or "message", then the platform's ID.
	 *
	 * @since 2.0.0
	 * @var list<string>
	 */
	public static array $calls = array();

	/**
	 * The embeds of the messages published, in order; null for a message without one.
	 *
	 * @since 2.0.0
	 * @var list<string|null>
	 */
	public static array $embeds = array();

	/**
	 * The texts of the messages published and edited, in order.
	 *
	 * @since 2.0.0
	 * @var list<string>
	 */
	public static array $texts = array();

	/**
	 * How many things were made, for their IDs.
	 *
	 * @since 2.0.0
	 * @var int
	 */
	private static int $made = 0;

	/**
	 * Forgets every call.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public static function reset(): void {
		self::$calls  = array();
		self::$embeds = array();
		self::$texts  = array();
		self::$made   = 0;
	}

	/**
	 * The platform's slug.
	 *
	 * @since 2.0.0
	 *
	 * @return string The slug.
	 */
	public function slug(): string {
		return self::SLUG;
	}

	/**
	 * The platform's name.
	 *
	 * @since 2.0.0
	 *
	 * @return string The name.
	 */
	public function name(): string {
		return 'Fake dual';
	}

	/**
	 * A message's limits, and beside them an event's, as Discord has them.
	 *
	 * @since 2.0.0
	 *
	 * @return Capabilities The limits.
	 */
	public function capabilities(): Capabilities {
		return new Capabilities(
			text_limit: 500,
			max_media: 4,
			can_edit: true,
			can_delete: true,
			embeds: true,
			events: true,
			event_rules: new Capabilities(
				text_limit: 40,
				max_media: 1,
				image_types: array( 'image/jpeg', 'image/png' ),
				can_edit: true,
				can_delete: true,
				events: true,
				event_description: 200,
			),
		);
	}

	/**
	 * How accounts connect: through this object.
	 *
	 * @since 2.0.0
	 *
	 * @return AuthStrategy This object.
	 */
	public function auth(): AuthStrategy {
		return $this;
	}

	/**
	 * The strategy type.
	 *
	 * @since 2.0.0
	 *
	 * @return string AuthStrategy::FORM.
	 */
	public function type(): string {
		return AuthStrategy::FORM;
	}

	/**
	 * The connect form's fields: none.
	 *
	 * @since 2.0.0
	 *
	 * @return list<array{name: string, label: string, type: string, help: string, required: bool}> No fields.
	 */
	public function fields(): array {
		return array();
	}

	/**
	 * No setup steps.
	 *
	 * @since 2.0.0
	 *
	 * @return array{intro: string, steps: list<string>, notes: list<string>, link: array{url: string, label: string}|null} Empty.
	 */
	public function setup(): array {
		return array(
			'intro' => '',
			'steps' => array(),
			'notes' => array(),
			'link'  => null,
		);
	}

	/**
	 * The app credentials needed: none.
	 *
	 * @since 2.0.0
	 *
	 * @return string Empty.
	 */
	public function app(): string {
		return '';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 2.0.0
	 */
	public function app_config(): ?array {
		return null;
	}

	/**
	 * Not an OAuth platform.
	 *
	 * @since 2.0.0
	 *
	 * @param ConnectRequest $request Unused.
	 * @return string Empty.
	 */
	public function authorize_url( ConnectRequest $request ): string {
		unset( $request );
		return '';
	}

	/**
	 * Connects the one fake channel.
	 *
	 * @since 2.0.0
	 *
	 * @param ConnectRequest $request Unused.
	 * @return list<ConnectedAccount> One account.
	 */
	public function complete( ConnectRequest $request ): array {
		unset( $request );
		return array( new ConnectedAccount( 'channel-1', 'Fake channel', array() ) );
	}

	/**
	 * Checks an event against an event's rules and a message against a message's.
	 *
	 * @since 2.0.0
	 *
	 * @param Content $content The content.
	 * @return list<string> Problems.
	 */
	public function validate( Content $content ): array {
		if ( null !== $content->event ) {
			return Validator::event_problems( $content, $this->capabilities()->for_event() );
		}
		return Validator::problems( $content, $this->capabilities(), $content->message_text() );
	}

	/**
	 * Makes an event or posts a message, whichever the content is.
	 *
	 * @since 2.0.0
	 *
	 * @param Content    $content    The content.
	 * @param Connection $connection Unused.
	 * @return PublishResult Done.
	 */
	public function publish( Content $content, Connection $connection ): PublishResult {
		unset( $connection );
		++self::$made;
		$kind = null === $content->event ? 'message' : 'event';
		$id   = ( 'event' === $kind ? 'ev-' : 'msg-' ) . self::$made;
		if ( 'message' === $kind ) {
			self::$embeds[] = $content->embed?->title;
			self::$texts[]  = $content->text;
		}
		self::$calls[] = "publish $kind $id";
		return PublishResult::done( $id, 'https://dual.example/' . $id );
	}

	/**
	 * Nothing is ever pending.
	 *
	 * @since 2.0.0
	 *
	 * @param Target     $target     Unused.
	 * @param Connection $connection Unused.
	 * @return PublishResult A permanent failure.
	 */
	public function poll_status( Target $target, Connection $connection ): PublishResult {
		unset( $target, $connection );
		return PublishResult::failed( Failure::permanent( 'Nothing is pending.' ) );
	}

	/**
	 * Changes an event or a message, whichever the content is.
	 *
	 * @since 2.0.0
	 *
	 * @param Target     $target     The target.
	 * @param Content    $content    The new content.
	 * @param Connection $connection Unused.
	 * @return Result Success.
	 */
	public function edit( Target $target, Content $content, Connection $connection ): Result {
		unset( $connection );
		self::$calls[] = 'edit ' . ( null === $content->event ? 'message' : 'event' ) . ' ' . $target->remote_id;
		if ( null === $content->event ) {
			self::$texts[] = $content->text;
		}
		return Result::ok();
	}

	/**
	 * Deletes a message.
	 *
	 * @since 2.0.0
	 *
	 * @param Target     $target     The target.
	 * @param Connection $connection Unused.
	 * @return Result Success.
	 */
	public function delete( Target $target, Connection $connection ): Result {
		unset( $connection );
		self::$calls[] = 'delete message ' . $target->remote_id;
		return Result::ok();
	}

	/**
	 * Deletes an event.
	 *
	 * @since 2.0.0
	 *
	 * @param Target     $target     The target, pointing at the event.
	 * @param Connection $connection Unused.
	 * @return Result Success.
	 */
	public function delete_event( Target $target, Connection $connection ): Result {
		unset( $connection );
		self::$calls[] = 'delete event ' . $target->remote_id;
		return Result::ok();
	}

	/**
	 * Always healthy.
	 *
	 * @since 2.0.0
	 *
	 * @param Connection $connection Unused.
	 * @return Result Success.
	 */
	public function check_health( Connection $connection ): Result {
		unset( $connection );
		return Result::ok();
	}
}
