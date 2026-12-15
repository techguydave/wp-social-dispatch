<?php
/**
 * Tests for the Discord events adapter.
 *
 * @package SocialDispatch\Tests
 * @since   1.6.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Integration\Adapters;

use SocialDispatch\Adapters\ConnectException;
use SocialDispatch\Adapters\ConnectRequest;
use SocialDispatch\Adapters\Content;
use SocialDispatch\Adapters\Discord\DiscordEventsAdapter;
use SocialDispatch\Adapters\Event;
use SocialDispatch\Adapters\Failure;

/**
 * What is sent to Discord for a server event and how its answers are read.
 *
 * @since 1.6.0
 */
final class DiscordEventsAdapterTest extends AdapterTestCase {

	/**
	 * A server ID in Discord's shape.
	 *
	 * @since 1.6.0
	 * @var string
	 */
	private const SERVER = '222222222222222222';

	/**
	 * A start far enough ahead that it never becomes the past: 2100-01-01 10:00 UTC.
	 *
	 * @since 1.6.0
	 * @var int
	 */
	private const START = 4102480800;

	/**
	 * A made-up bot token in Discord's shape: three runs of URL-safe characters with dots between.
	 *
	 * @since 1.6.0
	 *
	 * @return string The token.
	 */
	private static function token(): string {
		return str_repeat( 'a', 24 ) . '.' . str_repeat( 'b', 6 ) . '.' . str_repeat( 'c', 30 );
	}

	/**
	 * An event's content.
	 *
	 * @since 1.6.0
	 *
	 * @param string $location Where it happens.
	 * @param int    $end      When it ends; 0 for no end.
	 * @param string $link     The link.
	 * @return Content The content.
	 */
	private static function content( string $location = 'Town Hall, Main Street', int $end = self::START + 7200, string $link = 'https://example.org/events/spring-ride/' ): Content {
		return new Content( 'Spring ride', $link, event: new Event( 'Sixty easy kilometres.', self::START, $end, false, 'Europe/Dublin', $location ) );
	}

	/**
	 * Section 8: a token or server ID of the wrong shape is refused before anything is requested, so neither can steer a request elsewhere.
	 *
	 * @since 1.6.0
	 *
	 * @dataProvider bad_input
	 *
	 * @param string $token  What was typed as the token.
	 * @param string $server What was typed as the server ID.
	 * @param string $says   Part of the message.
	 * @return void
	 */
	public function test_input_of_the_wrong_shape_is_refused_before_any_request( string $token, string $server, string $says ): void {
		$http    = new FakeRequester();
		$adapter = new DiscordEventsAdapter( $http );
		try {
			$adapter->complete(
				new ConnectRequest(
					array(
						'bot_token' => $token,
						'guild_id'  => $server,
					)
				)
			);
			$this->fail( 'The input was accepted.' );
		} catch ( ConnectException $e ) {
			$this->assertStringContainsString( $says, $e->getMessage() );
		}
		$this->assertSame( array(), $http->requests );
	}

	/**
	 * Input that must be refused.
	 *
	 * @since 1.6.0
	 *
	 * @return array<string, array{0: string, 1: string, 2: string}> Token, server ID and part of the message.
	 */
	public static function bad_input(): array {
		return array(
			'empty token'        => array( '', self::SERVER, 'not a Discord bot token' ),
			'token without dots' => array( str_repeat( 'a', 60 ), self::SERVER, 'not a Discord bot token' ),
			'token with a slash' => array( str_repeat( 'a', 24 ) . '.' . str_repeat( 'b', 6 ) . '.' . str_repeat( 'c', 20 ) . '/../x', self::SERVER, 'not a Discord bot token' ),
			'token with newline' => array( self::token() . "\nX-Evil: 1", self::SERVER, 'not a Discord bot token' ),
			'empty server'       => array( self::token(), '', 'A server ID is a number' ),
			'server is a path'   => array( self::token(), '../users/@me', 'A server ID is a number' ),
			'server has a query' => array( self::token(), self::SERVER . '?with_counts=true', 'A server ID is a number' ),
		);
	}

	/**
	 * Rule: connecting asks Discord for the server as the bot, names the account after it and stores only the token.
	 *
	 * @since 1.6.0
	 *
	 * @return void
	 */
	public function test_connecting_checks_the_server_and_stores_the_token(): void {
		$http     = ( new FakeRequester() )->answer(
			200,
			array(
				'id'   => self::SERVER,
				'name' => 'Wheelers',
			)
		);
		$accounts = ( new DiscordEventsAdapter( $http ) )->complete(
			new ConnectRequest(
				array(
					'bot_token' => self::token(),
					'guild_id'  => self::SERVER,
				)
			)
		);

		$this->assertSame( 'GET https://discord.com/api/v10/guilds/' . self::SERVER, $http->line( 0 ) );
		$this->assertSame( 'Bot ' . self::token(), $http->header( 0, 'Authorization' ) );
		$this->assertCount( 1, $accounts );
		$this->assertSame( self::SERVER, $accounts[0]->remote_id );
		$this->assertSame( 'Wheelers', $accounts[0]->remote_name );
		$this->assertSame( array( 'token' => self::token() ), $accounts[0]->credentials );
	}

	/**
	 * Rule: a token Discord refuses and a server the bot is not in each get their own message, and nothing is connected.
	 *
	 * @since 1.6.0
	 *
	 * @return void
	 */
	public function test_connecting_says_why_it_failed(): void {
		$request = new ConnectRequest(
			array(
				'bot_token' => self::token(),
				'guild_id'  => self::SERVER,
			)
		);
		$http    = ( new FakeRequester() )
			->answer( 401, array( 'message' => '401: Unauthorized' ) )
			->answer(
				404,
				array(
					'message' => 'Unknown Guild',
					'code'    => 10004,
				)
			)
			->answer( 200, array( 'id' => '999999999999999999' ) );
		$adapter = new DiscordEventsAdapter( $http );

		foreach ( array( 'does not accept that bot token', 'cannot see that server', 'cannot see that server' ) as $says ) {
			try {
				$adapter->complete( $request );
				$this->fail( 'The account was connected.' );
			} catch ( ConnectException $e ) {
				$this->assertStringContainsString( $says, $e->getMessage() );
				$this->assertStringNotContainsString( self::token(), $e->getMessage() );
			}
		}
	}

	/**
	 * Rule: an event is made as an external event of the server: name, description with the link under it, place, start and end in UTC, visible to the server only.
	 *
	 * @since 1.6.0
	 *
	 * @return void
	 */
	public function test_publish_makes_an_external_event(): void {
		$http   = ( new FakeRequester() )->answer( 200, array( 'id' => '333333333333333333' ) );
		$result = ( new DiscordEventsAdapter( $http ) )->publish( self::content(), $this->connection( DiscordEventsAdapter::SLUG, self::SERVER, array( 'token' => self::token() ) ) );

		$this->assertTrue( $result->is_done() );
		$this->assertSame( '333333333333333333', $result->remote_id );
		$this->assertSame( 'https://discord.com/events/' . self::SERVER . '/333333333333333333', $result->remote_url );
		$this->assertSame( 'POST https://discord.com/api/v10/guilds/' . self::SERVER . '/scheduled-events', $http->line( 0 ) );
		$this->assertSame( 'Bot ' . self::token(), $http->header( 0, 'Authorization' ) );
		$this->assertSame(
			array(
				'name'                 => 'Spring ride',
				'description'          => "Sixty easy kilometres.\n\nhttps://example.org/events/spring-ride/",
				'privacy_level'        => 2,
				'entity_type'          => 3,
				'entity_metadata'      => array( 'location' => 'Town Hall, Main Street' ),
				'scheduled_start_time' => '2100-01-01T10:00:00Z',
				'scheduled_end_time'   => '2100-01-01T12:00:00Z',
			),
			$http->json( 0 )
		);
	}

	/**
	 * Rule: Discord needs an end and a place, so an event without an end gets an hour, one without a place gives its link, a long place is cut, and the cover travels as a data URI.
	 *
	 * @since 1.6.0
	 *
	 * @return void
	 */
	public function test_publish_fills_what_discord_requires(): void {
		$http       = ( new FakeRequester() )
			->answer( 200, array( 'id' => '333333333333333333' ) )
			->answer( 200, array( 'id' => '333333333333333334' ) );
		$adapter    = new DiscordEventsAdapter( $http );
		$connection = $this->connection( DiscordEventsAdapter::SLUG, self::SERVER, array( 'token' => self::token() ) );

		$adapter->publish( self::content( '', 0 ), $connection );
		$this->assertSame( '2100-01-01T11:00:00Z', $http->dig( 0, 'scheduled_end_time' ) );
		$this->assertSame( 'https://example.org/events/spring-ride/', $http->dig( 0, 'entity_metadata', 'location' ) );
		$this->assertNull( $http->dig( 0, 'image' ) );

		$cover = $this->media( 'image/png' );
		$long  = str_repeat( 'Long Street ', 12 );
		$adapter->publish( new Content( 'Spring ride', '', array( $cover ), event: new Event( '', self::START, self::START + 60, false, 'UTC', $long ) ), $connection );
		$place = $http->dig( 1, 'entity_metadata', 'location' );
		$this->assertIsString( $place );
		$this->assertSame( 100, mb_strlen( $place ) );
		$this->assertStringEndsWith( '…', $place );
		$this->assertSame( 'data:image/png;base64,' . base64_encode( 'FILE-BYTES-png' ), $http->dig( 1, 'image' ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- the expected data URI.
	}

	/**
	 * Rule: an events account never posts a message: content without an event is refused before any request, by validate and by publish.
	 *
	 * @since 1.6.0
	 *
	 * @return void
	 */
	public function test_content_without_an_event_is_refused(): void {
		$http    = new FakeRequester();
		$adapter = new DiscordEventsAdapter( $http );
		$content = new Content( 'Hello', 'https://example.org/' );

		$this->assertCount( 1, $adapter->validate( $content ) );
		$this->assertStringContainsString( 'makes events only', $adapter->validate( $content )[0] );
		$failure = $adapter->publish( $content, $this->connection( DiscordEventsAdapter::SLUG, self::SERVER, array( 'token' => self::token() ) ) )->failure;
		$this->assertNotNull( $failure );
		$this->assertSame( Failure::PERMANENT, $failure->kind );
		$this->assertSame( array(), $http->requests );
	}

	/**
	 * Rule: what Discord would refuse is said before sending: no name, a name or description over the limit, no place, no date, a start in the past, a video.
	 *
	 * @since 1.6.0
	 *
	 * @return void
	 */
	public function test_validate_names_each_problem(): void {
		$adapter = new DiscordEventsAdapter( new FakeRequester() );
		$this->assertSame( array(), $adapter->validate( self::content() ) );

		$long_link = 'https://example.org/' . str_repeat( 'a', 100 );
		$cases     = array(
			'needs a name'                    => new Content( ' ', '', event: new Event( '', self::START, 0, location: 'Here' ) ),
			'event name is too long: 101'     => new Content( str_repeat( 'n', 101 ), '', event: new Event( '', self::START, 0, location: 'Here' ) ),
			'too long: 1001 of 1000'          => new Content( 'Ride', '', event: new Event( str_repeat( 'd', 1001 ), self::START, 0, location: 'Here' ) ),
			'needs a place'                   => self::content( '', 0, $long_link ),
			'has no date yet'                 => new Content( 'Ride', '', event: new Event( '', 0, 0, location: 'Here' ) ),
			'no dates to come'                => new Content( 'Ride', '', event: new Event( '', 0, 0, location: 'Here', series: true ) ),
			'has already started'             => new Content( 'Ride', '', event: new Event( '', time() - 60, time() + 60, location: 'Here' ) ),
			'one image as its cover'          => new Content( 'Ride', '', array( $this->media( 'video/mp4' ) ), event: new Event( '', self::START, 0, location: 'Here' ) ),
			'no longer in the Media Library.' => new Content( 'Ride', '', array(), array( 99 ), event: new Event( '', self::START, 0, location: 'Here' ) ),
		);
		foreach ( $cases as $says => $content ) {
			$this->assertStringContainsString( $says, implode( ' | ', $adapter->validate( $content ) ), $says );
		}
	}

	/**
	 * Rule: failures are classified so the queue acts rightly: a reset token and a server the bot left need a reconnect, missing permissions and a full server are final, a 429 waits as long as Discord says.
	 *
	 * @since 1.6.0
	 *
	 * @return void
	 */
	public function test_failures_are_classified(): void {
		$connection = $this->connection( DiscordEventsAdapter::SLUG, self::SERVER, array( 'token' => self::token() ) );
		$http       = ( new FakeRequester() )
			->answer( 401, array( 'message' => '401: Unauthorized' ) )
			->answer(
				403,
				array(
					'message' => 'Missing Permissions',
					'code'    => 50013,
				)
			)
			->answer(
				400,
				array(
					'message' => 'Maximum number of uncompleted guild scheduled events reached (100)',
					'code'    => 30038,
				)
			)
			->answer(
				404,
				array(
					'message' => 'Unknown Guild',
					'code'    => 10004,
				)
			)
			->answer(
				429,
				array(
					'message'     => 'You are being rate limited.',
					'retry_after' => 2.4,
				)
			)
			->answer( 400, array( 'message' => 'Invalid <b>Form</b> Body with ' . self::token() ) )
			->answer( 200, array( 'id' => 'not-an-id' ) );
		$adapter    = new DiscordEventsAdapter( $http );
		$expected   = array(
			array( Failure::AUTH, 'no longer accepts this bot token' ),
			array( Failure::PERMANENT, 'Create Events and Manage Events' ),
			array( Failure::PERMANENT, 'already has 100 events' ),
			array( Failure::AUTH, 'can no longer see this Discord server' ),
			array( Failure::RETRYABLE, '' ),
			array( Failure::PERMANENT, 'Invalid Form Body' ),
		);
		foreach ( $expected as list( $kind, $says ) ) {
			$failure = $adapter->publish( self::content(), $connection )->failure;
			$this->assertNotNull( $failure );
			$this->assertSame( $kind, $failure->kind, $says );
			$this->assertStringContainsString( $says, $failure->message );
			$this->assertStringNotContainsString( self::token(), $failure->message, 'A token in platform text is scrubbed (threat 15).' );
			if ( Failure::RETRYABLE === $kind ) {
				$this->assertSame( 3, $failure->retry_after );
			}
		}
		$this->assertNotNull( $adapter->publish( self::content(), $connection )->failure, 'A success without a usable event ID is not trusted (threat 22).' );
	}

	/**
	 * Rule: an edit rewrites the event in place, and a delete of an event Discord no longer has counts as done.
	 *
	 * @since 1.6.0
	 *
	 * @return void
	 */
	public function test_edit_and_delete_address_the_event(): void {
		$connection = $this->connection( DiscordEventsAdapter::SLUG, self::SERVER, array( 'token' => self::token() ) );
		$target     = self::remote_target( '333333333333333333' );
		$url        = 'https://discord.com/api/v10/guilds/' . self::SERVER . '/scheduled-events/333333333333333333';
		$http       = ( new FakeRequester() )
			->answer( 200, array( 'id' => '333333333333333333' ) )
			->answer( 204, '' )
			->answer(
				404,
				array(
					'message' => 'Unknown Guild Scheduled Event',
					'code'    => 10070,
				)
			)
			->answer(
				404,
				array(
					'message' => 'Unknown Guild',
					'code'    => 10004,
				)
			)
			->answer( 200, array( 'id' => self::SERVER ) );
		$adapter    = new DiscordEventsAdapter( $http );

		$this->assertTrue( $adapter->edit( $target, self::content(), $connection )->is_ok() );
		$this->assertSame( 'PATCH ' . $url, $http->line( 0 ) );
		$this->assertSame( 'Spring ride', $http->dig( 0, 'name' ) );

		$this->assertTrue( $adapter->delete( $target, $connection )->is_ok() );
		$this->assertSame( 'DELETE ' . $url, $http->line( 1 ) );
		$this->assertTrue( $adapter->delete( $target, $connection )->is_ok(), 'Already gone is done.' );
		$lost = $adapter->delete( $target, $connection )->failure;
		$this->assertNotNull( $lost );
		$this->assertSame( Failure::AUTH, $lost->kind );

		$this->assertTrue( $adapter->check_health( $connection )->is_ok() );
		$this->assertSame( 'GET https://discord.com/api/v10/guilds/' . self::SERVER, $http->line( 4 ) );
	}
}
