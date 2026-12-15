<?php
/**
 * A scripted events platform for tests.
 *
 * @package SocialDispatch\Tests
 * @since   2.0.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Integration\Events;

use SocialDispatch\Adapters\Adapter;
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
 * Makes, changes and deletes events in memory and records every call, so the sync can be checked without a platform.
 *
 * @since 2.0.0
 */
final class FakeEventsAdapter implements Adapter, AuthStrategy {

	/**
	 * The platform's slug.
	 *
	 * @since 2.0.0
	 * @var string
	 */
	public const SLUG = 'fake_events';

	/**
	 * Calls seen, in order: what was done, to which event, and what it was given.
	 *
	 * @since 2.0.0
	 * @var list<array{call: string, id: string, key: string, start: int, end: int, name: string, description: string, routes: list<int>}>
	 */
	public static array $calls = array();

	/**
	 * Failures still to give, by call name, each used once in order.
	 *
	 * @since 2.0.0
	 * @var array<string, list<Failure>>
	 */
	public static array $failures = array();

	/**
	 * When above 0, every publish from this one on (counted from 1 since the last reset) fails permanently.
	 *
	 * @since 2.0.0
	 * @var int
	 */
	public static int $fail_from = 0;

	/**
	 * How many times publish was called.
	 *
	 * @since 2.0.0
	 * @var int
	 */
	private static int $asked = 0;

	/**
	 * How many events were made, for their IDs.
	 *
	 * @since 2.0.0
	 * @var int
	 */
	private static int $made = 0;

	/**
	 * Forgets calls, failures and IDs.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public static function reset(): void {
		self::$calls     = array();
		self::$failures  = array();
		self::$made      = 0;
		self::$asked     = 0;
		self::$fail_from = 0;
	}

	/**
	 * Lists the calls of one kind as "id@start" (or "key@start" for an event being made).
	 *
	 * @since 2.0.0
	 *
	 * @param string $call "publish", "edit" or "delete".
	 * @return list<string> The calls, in order.
	 */
	public static function seen( string $call ): array {
		$out = array();
		foreach ( self::$calls as $one ) {
			if ( $one['call'] === $call ) {
				$out[] = ( 'publish' === $call ? $one['key'] : $one['id'] ) . ( 'delete' === $call ? '' : '@' . $one['start'] );
			}
		}
		return $out;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 2.0.0
	 */
	public function slug(): string {
		return self::SLUG;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 2.0.0
	 */
	public function name(): string {
		return 'Fake events';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 2.0.0
	 */
	public function capabilities(): Capabilities {
		return new Capabilities(
			text_limit: 100,
			max_media: 1,
			image_types: array( 'image/jpeg', 'image/png' ),
			can_edit: true,
			can_delete: true,
			events: true,
			event_description: 200,
			event_routes: true,
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 2.0.0
	 */
	public function auth(): AuthStrategy {
		return $this;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 2.0.0
	 */
	public function type(): string {
		return AuthStrategy::FORM;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 2.0.0
	 */
	public function fields(): array {
		return array();
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 2.0.0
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
	 * {@inheritDoc}
	 *
	 * @since 2.0.0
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
	 * Not used: the fake connects through a form.
	 *
	 * @since 2.0.0
	 *
	 * @param ConnectRequest $request The request.
	 * @return string Empty.
	 */
	public function authorize_url( ConnectRequest $request ): string {
		unset( $request );
		return '';
	}

	/**
	 * Connects one made-up account.
	 *
	 * @since 2.0.0
	 *
	 * @param ConnectRequest $request The request.
	 * @return list<ConnectedAccount> The account.
	 */
	public function complete( ConnectRequest $request ): array {
		unset( $request );
		return array( new ConnectedAccount( 'club-1', 'Fake club', array() ) );
	}

	/**
	 * Applies the rules every events platform shares.
	 *
	 * @since 2.0.0
	 *
	 * @param Content $content The content.
	 * @return list<string> The problems.
	 */
	public function validate( Content $content ): array {
		return Validator::event_problems( $content, $this->capabilities() );
	}

	/**
	 * Makes an event.
	 *
	 * @since 2.0.0
	 *
	 * @param Content    $content    The content.
	 * @param Connection $connection The account.
	 * @return PublishResult The new event's ID and address, or the next scripted failure.
	 */
	public function publish( Content $content, Connection $connection ): PublishResult {
		unset( $connection );
		++self::$asked;
		$failure = self::$fail_from > 0 && self::$asked >= self::$fail_from ? Failure::permanent( 'The platform refused the event.' ) : self::next_failure( 'publish' );
		if ( null !== $failure ) {
			return PublishResult::failed( $failure );
		}
		++self::$made;
		$id = 'ev-' . self::$made;
		self::record( 'publish', $id, $content );
		return PublishResult::done( $id, 'https://events.example/' . $id );
	}

	/**
	 * Not used: events are made at once.
	 *
	 * @since 2.0.0
	 *
	 * @param Target     $target     The target.
	 * @param Connection $connection The account.
	 * @return PublishResult A failure.
	 */
	public function poll_status( Target $target, Connection $connection ): PublishResult {
		unset( $target, $connection );
		return PublishResult::failed( Failure::permanent( 'Nothing is pending.' ) );
	}

	/**
	 * Changes an event.
	 *
	 * @since 2.0.0
	 *
	 * @param Target     $target     The target, pointing at the event.
	 * @param Content    $content    The content.
	 * @param Connection $connection The account.
	 * @return Result Success, or the next scripted failure.
	 */
	public function edit( Target $target, Content $content, Connection $connection ): Result {
		unset( $connection );
		$failure = self::next_failure( 'edit' );
		if ( null !== $failure ) {
			return Result::failed( $failure );
		}
		self::record( 'edit', (string) $target->remote_id, $content );
		return Result::ok();
	}

	/**
	 * Deletes an event.
	 *
	 * @since 2.0.0
	 *
	 * @param Target     $target     The target, pointing at the event.
	 * @param Connection $connection The account.
	 * @return Result Success, or the next scripted failure.
	 */
	public function delete( Target $target, Connection $connection ): Result {
		unset( $connection );
		$failure = self::next_failure( 'delete' );
		if ( null !== $failure ) {
			return Result::failed( $failure );
		}
		self::record( 'delete', (string) $target->remote_id, null );
		return Result::ok();
	}

	/**
	 * Always healthy.
	 *
	 * @since 2.0.0
	 *
	 * @param Connection $connection The account.
	 * @return Result Success.
	 */
	public function check_health( Connection $connection ): Result {
		unset( $connection );
		return Result::ok();
	}

	/**
	 * Takes the next scripted failure of a call.
	 *
	 * @since 2.0.0
	 *
	 * @param string $call The call's name.
	 * @return Failure|null The failure; null to succeed.
	 */
	private static function next_failure( string $call ): ?Failure {
		if ( ! isset( self::$failures[ $call ] ) ) {
			return null;
		}
		return array_shift( self::$failures[ $call ] );
	}

	/**
	 * Records a call.
	 *
	 * @since 2.0.0
	 *
	 * @param string       $call    The call's name.
	 * @param string       $id      The event's ID.
	 * @param Content|null $content What it was given.
	 * @return void
	 */
	private static function record( string $call, string $id, ?Content $content ): void {
		$event         = null === $content ? null : $content->event;
		self::$calls[] = array(
			'call'        => $call,
			'id'          => $id,
			'key'         => null === $event ? '' : $event->key,
			'start'       => null === $event ? 0 : $event->start,
			'end'         => null === $event ? 0 : $event->end,
			'name'        => null === $content ? '' : $content->text,
			'description' => null === $content ? '' : $content->event_description(),
			'routes'      => null === $event ? array() : array_values( array_map( 'intval', $event->routes ) ),
		);
	}
}
