<?php
/**
 * Integration tests for the Discord adapter.
 *
 * @package SocialDispatch\Tests
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Integration\Adapters;

use SocialDispatch\Adapters\AlsoMakesEvents;
use SocialDispatch\Adapters\Api;
use SocialDispatch\Adapters\ConnectException;
use SocialDispatch\Adapters\Connection;
use SocialDispatch\Adapters\ConnectRequest;
use SocialDispatch\Adapters\Content;
use SocialDispatch\Adapters\Discord\DiscordAdapter;
use SocialDispatch\Adapters\Embed;
use SocialDispatch\Adapters\Event;
use SocialDispatch\Adapters\Failure;
use SocialDispatch\Adapters\Media;

/**
 * Protects the Discord section of docs/PLATFORM-CAPABILITIES.md, section 8 (what is typed into the connect form never steers a request) and threat 17 (mentions).
 *
 * @since 0.2.0
 * @since 2.0.0 The account is a bot and a channel; it posts messages and makes server events.
 * @covers \SocialDispatch\Adapters\Discord\DiscordAdapter
 * @covers \SocialDispatch\Adapters\Discord\ServerEvents
 * @covers \SocialDispatch\Adapters\Api
 * @covers \SocialDispatch\Adapters\Validator
 * @covers \SocialDispatch\Adapters\Embed
 */
final class DiscordAdapterTest extends AdapterTestCase {

	/**
	 * The account's channel. A made-up number in the shape of a Discord ID.
	 *
	 * @since 2.0.0
	 * @var string
	 */
	private const CHANNEL = '555555555555555555';

	/**
	 * The channel's server.
	 *
	 * @since 2.0.0
	 * @var string
	 */
	private const SERVER = '222222222222222222';

	/**
	 * A message's ID.
	 *
	 * @since 2.0.0
	 * @var string
	 */
	private const MESSAGE = '444444444444444444';

	/**
	 * An event's ID.
	 *
	 * @since 2.0.0
	 * @var string
	 */
	private const EVENT = '333333333333333333';

	/**
	 * A start far enough ahead that it never becomes the past: 2100-01-01 10:00 UTC.
	 *
	 * @since 2.0.0
	 * @var int
	 */
	private const START = 4102480800;

	/**
	 * A made-up bot token in Discord's shape: three runs of URL-safe characters with dots between.
	 *
	 * @since 2.0.0
	 *
	 * @return string The token.
	 */
	private static function token(): string {
		return str_repeat( 'a', 24 ) . '.' . str_repeat( 'b', 6 ) . '.' . str_repeat( 'c', 30 );
	}

	/**
	 * An account connected with a bot.
	 *
	 * @since 2.0.0
	 *
	 * @param array<string, mixed> $settings The account's settings, in place of a bot's usual ones.
	 * @return Connection The account.
	 */
	private function bot( ?array $settings = null ): Connection {
		return $this->connection(
			'discord',
			self::CHANNEL,
			array( 'token' => self::token() ),
			$settings ?? array(
				'kind'      => 'bot',
				'guild_id'  => self::SERVER,
				'thread_id' => '',
			)
		);
	}

	/**
	 * An event's content.
	 *
	 * @since 2.0.0
	 *
	 * @param string $location Where it happens.
	 * @param int    $end      When it ends; 0 for no end.
	 * @param string $link     The link.
	 * @return Content The content.
	 */
	private static function event( string $location = 'Town Hall, Main Street', int $end = self::START + 7200, string $link = 'https://example.org/events/spring-ride/' ): Content {
		return new Content( 'Spring ride', $link, event: new Event( 'Sixty easy kilometres.', self::START, $end, false, 'Europe/Dublin', $location ) );
	}

	/**
	 * Section 8: a token or channel ID of the wrong shape is refused before anything is requested, so neither can steer a request elsewhere. A webhook URL no longer connects an account.
	 *
	 * @since 2.0.0
	 *
	 * @dataProvider bad_input
	 *
	 * @param string $token   What was typed as the token.
	 * @param string $channel What was typed as the channel ID.
	 * @param string $says    Part of the message.
	 * @return void
	 */
	public function test_input_of_the_wrong_shape_is_refused_before_any_request( string $token, string $channel, string $says ): void {
		$http    = new FakeRequester();
		$adapter = new DiscordAdapter( $http );
		try {
			$adapter->complete(
				new ConnectRequest(
					array(
						'bot_token'  => $token,
						'channel_id' => $channel,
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
	 * @since 2.0.0
	 *
	 * @return array<string, array{0: string, 1: string, 2: string}> Token, channel ID and part of the message.
	 */
	public static function bad_input(): array {
		return array(
			'empty token'         => array( '', self::CHANNEL, 'not a Discord bot token' ),
			'token without dots'  => array( str_repeat( 'a', 60 ), self::CHANNEL, 'not a Discord bot token' ),
			'token with a slash'  => array( str_repeat( 'a', 24 ) . '.' . str_repeat( 'b', 6 ) . '.' . str_repeat( 'c', 20 ) . '/../x', self::CHANNEL, 'not a Discord bot token' ),
			'token with newline'  => array( self::token() . "\nX-Evil: 1", self::CHANNEL, 'not a Discord bot token' ),
			'a webhook URL'       => array( 'https://discord.com/api/webhooks/123456789012345678/' . str_repeat( 'w', 68 ), self::CHANNEL, 'A webhook URL can no longer be used' ),
			'empty channel'       => array( self::token(), '', 'A channel ID is a number' ),
			'channel is a path'   => array( self::token(), '../users/@me', 'A channel ID is a number' ),
			'channel has a query' => array( self::token(), self::CHANNEL . '?limit=1', 'A channel ID is a number' ),
			'channel is a URL'    => array( self::token(), 'https://evil.example/' . self::CHANNEL, 'A channel ID is a number' ),
		);
	}

	/**
	 * Rule: connecting asks Discord for the channel as the bot, names the account after the channel and its server, stores only the token as a credential and keeps the server's ID for events.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_connecting_checks_the_channel_and_stores_the_token(): void {
		$http      = ( new FakeRequester() )
			->answer(
				200,
				array(
					'id'       => self::CHANNEL,
					'type'     => 0,
					'name'     => 'news',
					'guild_id' => self::SERVER,
				)
			)
			->answer(
				200,
				array(
					'id'   => self::SERVER,
					'name' => 'Wheelers',
				)
			);
		$connected = ( new DiscordAdapter( $http ) )->complete(
			new ConnectRequest(
				array(
					'bot_token'  => self::token(),
					'channel_id' => self::CHANNEL,
				)
			)
		);

		$this->assertSame( 'GET https://discord.com/api/v10/channels/' . self::CHANNEL, $http->line( 0 ) );
		$this->assertSame( 'Bot ' . self::token(), $http->header( 0, 'Authorization' ) );
		$this->assertSame( 'GET https://discord.com/api/v10/guilds/' . self::SERVER, $http->line( 1 ) );
		$this->assertCount( 1, $connected );
		$this->assertSame( self::CHANNEL, $connected[0]->remote_id );
		$this->assertSame( '#news in Wheelers', $connected[0]->remote_name );
		$this->assertSame( array( 'token' => self::token() ), $connected[0]->credentials );
		$this->assertNull( $connected[0]->expires_at );
		$this->assertSame(
			array(
				'kind'       => 'bot',
				'guild_id'   => self::SERVER,
				'guild_name' => 'Wheelers',
				'thread_id'  => '',
			),
			$connected[0]->settings,
			'An empty thread ID replaces the one an account kept from its webhook.'
		);
	}

	/**
	 * Rule: a channel typed or kept from another server is refused when a server was chosen (backlog B1), and the chosen server is not needed.
	 *
	 * @since 2.4.0
	 *
	 * @return void
	 */
	public function test_the_channel_must_be_in_the_chosen_server(): void {
		$channel = array(
			'id'       => self::CHANNEL,
			'type'     => 0,
			'name'     => 'news',
			'guild_id' => self::SERVER,
		);
		$request = static fn ( string $server ): ConnectRequest => new ConnectRequest(
			array(
				'bot_token'  => self::token(),
				'guild_id'   => $server,
				'channel_id' => self::CHANNEL,
			)
		);
		try {
			( new DiscordAdapter( ( new FakeRequester() )->answer( 200, $channel ) ) )->complete( $request( '999999999999999999' ) );
			$this->fail( 'A channel of another server was connected.' );
		} catch ( ConnectException $e ) {
			$this->assertStringContainsString( 'in another server', $e->getMessage() );
		}
		$http = ( new FakeRequester() )->answer( 200, $channel )->answer( 200, array( 'name' => 'Wheelers' ) );
		$this->assertCount( 1, ( new DiscordAdapter( $http ) )->complete( $request( self::SERVER ) ) );
	}

	/**
	 * Dave's ask 2026-12-18: a bot account shows its server read-only and moves only to a channel of that server; an account still on a webhook has no server to show and cannot move until reconnected; a channel ID of the wrong shape is refused before anything is requested.
	 *
	 * @since 2.4.0
	 *
	 * @return void
	 */
	public function test_an_account_moves_only_inside_its_server(): void {
		$http    = new FakeRequester();
		$adapter = new DiscordAdapter( $http );
		$this->assertSame( 'guild_id', $adapter->fixed_setting() );
		$this->assertSame(
			array(
				'label' => 'Server',
				'id'    => self::SERVER,
				'name'  => '',
				'moves' => 'Channel',
			),
			$adapter->place( $this->bot()->account ),
			'A server whose name was never stored is shown by its ID.'
		);
		$webhook = $this->bot(
			array(
				'guild_id'  => self::SERVER,
				'thread_id' => '',
			)
		);
		$this->assertNull( $adapter->place( $webhook->account ) );
		foreach ( array( static fn () => $adapter->places( $webhook ), static fn () => $adapter->move( $webhook, self::CHANNEL ) ) as $call ) {
			try {
				$call();
				$this->fail( 'An account on a webhook moved.' );
			} catch ( ConnectException $e ) {
				$this->assertStringContainsString( 'reconnected with a bot', $e->getMessage() );
			}
		}
		try {
			$adapter->move( $this->bot(), '123/../../users/@me' );
			$this->fail( 'A channel ID of the wrong shape was accepted.' );
		} catch ( ConnectException $e ) {
			$this->assertStringContainsString( 'is a number', $e->getMessage() );
		}
		$this->assertSame( array(), $http->requests );

		$http->answer(
			200,
			array(
				'id'       => '666666666666666666',
				'type'     => 0,
				'name'     => 'events',
				'guild_id' => self::SERVER,
			)
		)->answer( 200, array( 'name' => 'Wheelers' ) );
		$moved = $adapter->move( $this->bot(), '666666666666666666' );
		$this->assertSame( '666666666666666666', $moved->remote_id );
		$this->assertSame( self::SERVER, $moved->settings['guild_id'] );
		$this->assertSame( 'Wheelers', $moved->settings['guild_name'] );
		$this->assertSame( array( 'token' => self::token() ), $moved->credentials );
	}

	/**
	 * Rule: a token Discord refuses, a channel the bot cannot see, an answer about another channel, and a channel no message can be posted in each get their own message; nothing is connected and the token is never repeated. A server whose name cannot be read still connects.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_connecting_says_why_it_failed(): void {
		$request = new ConnectRequest(
			array(
				'bot_token'  => self::token(),
				'channel_id' => self::CHANNEL,
			)
		);
		$channel = static fn ( int $type ): array => array(
			'id'       => self::CHANNEL,
			'type'     => $type,
			'name'     => 'news',
			'guild_id' => self::SERVER,
		);
		$http    = ( new FakeRequester() )
			->answer( 401, array( 'message' => '401: Unauthorized' ) )
			->answer(
				404,
				array(
					'message' => 'Unknown Channel',
					'code'    => 10003,
				)
			)
			->answer(
				200,
				array(
					'id'       => '999999999999999999',
					'type'     => 0,
					'guild_id' => self::SERVER,
				)
			)
			->answer(
				200,
				array(
					'id'   => self::CHANNEL,
					'type' => 1,
				)
			)
			->answer( 200, $channel( 15 ) )
			->answer( 200, $channel( 2 ) )
			->answer( 200, $channel( 11 ) )
			->answer( 403, array( 'message' => 'Missing Access' ) );
		$adapter = new DiscordAdapter( $http );

		$expected = array(
			'does not accept that bot token',
			'cannot see that channel',
			'cannot see that channel',
			'cannot see that channel',
			'forum or media channel',
			'cannot be posted in that kind of channel',
		);
		foreach ( $expected as $says ) {
			try {
				$adapter->complete( $request );
				$this->fail( 'The account was connected.' );
			} catch ( ConnectException $e ) {
				$this->assertStringContainsString( $says, $e->getMessage() );
				$this->assertStringNotContainsString( self::token(), $e->getMessage() );
			}
		}
		$thread = $adapter->complete( $request );
		$this->assertSame( '#news', $thread[0]->remote_name, 'A thread is a channel a bot can post in, and the server\'s name is only for the label.' );
	}

	/**
	 * Rule: a text post goes to the account's channel as the bot, allows no mentions (threat 17) and returns the message's ID and its address in the channel.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_a_text_post_is_sent_with_no_mentions_allowed(): void {
		$http   = ( new FakeRequester() )->answer(
			200,
			array(
				'id'         => self::MESSAGE,
				'channel_id' => self::CHANNEL,
			)
		);
		$result = ( new DiscordAdapter( $http ) )->publish( new Content( 'Hello @everyone', 'https://example.org/post/' ), $this->bot() );

		$this->assertTrue( $result->is_done() );
		$this->assertSame( self::MESSAGE, $result->remote_id );
		$this->assertSame( 'https://discord.com/channels/' . self::SERVER . '/' . self::CHANNEL . '/' . self::MESSAGE, $result->remote_url );
		$this->assertSame( 'POST https://discord.com/api/v10/channels/' . self::CHANNEL . '/messages', $http->line( 0 ) );
		$this->assertSame( 'Bot ' . self::token(), $http->header( 0, 'Authorization' ) );
		$this->assertSame(
			array(
				'content'          => "Hello @everyone\n\nhttps://example.org/post/",
				'allowed_mentions' => array( 'parse' => array() ),
			),
			$http->json( 0 )
		);
	}

	/**
	 * Rule: media is uploaded as files with alt text as each attachment's description, in one request made as the bot.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_media_is_uploaded_with_alt_text(): void {
		$http   = ( new FakeRequester() )->answer( 200, array( 'id' => self::MESSAGE ) );
		$media  = $this->media( 'image/png', 'A cat on a mat' );
		$result = ( new DiscordAdapter( $http ) )->publish( new Content( 'Look', '', array( $media ) ), $this->bot( array( 'kind' => 'bot' ) ) );

		$this->assertTrue( $result->is_done() );
		$this->assertSame( '', $result->remote_url, 'Without a known server ID there is no link.' );
		$request = $http->requests[0];
		$this->assertSame( 'https://discord.com/api/v10/channels/' . self::CHANNEL . '/messages', $request['url'] );
		$this->assertTrue( $request['upload'] );
		$this->assertStringStartsWith( 'multipart/form-data; boundary=', $request['headers']['Content-Type'] );
		$this->assertSame( 'Bot ' . self::token(), $http->header( 0, 'Authorization' ) );
		$body = $http->body( 0 );
		$this->assertStringContainsString( '"allowed_mentions":{"parse":[]}', $body );
		$this->assertStringContainsString( '"description":"A cat on a mat"', $body );
		$this->assertStringContainsString( 'name="files[0]"; filename="' . $media->filename() . '"', $body );
		$this->assertStringContainsString( 'FILE-BYTES-png', $body );
	}

	/**
	 * Rule: failures are classified so the queue acts rightly: a reset token, a deleted channel and a channel the bot can no longer see need the account's attention; a missing permission is final; a 429 is retried after Discord's own wait; a 5xx and a network error are retried; a 400 is final.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_failures_are_classified(): void {
		$connection = $this->bot();
		$content    = new Content( 'Hello' );
		$coded      = static fn ( string $message, int $code ): array => array(
			'message' => $message,
			'code'    => $code,
		);
		$http       = ( new FakeRequester() )
			->answer( 401, array( 'message' => '401: Unauthorized' ) )
			->answer( 404, $coded( 'Unknown Channel', 10003 ) )
			->answer( 403, $coded( 'Missing Access', 50001 ) )
			->answer( 403, $coded( 'Missing Permissions', 50013 ) )
			->answer(
				429,
				array(
					'message'     => 'You are being rate limited.',
					'retry_after' => 2.4,
				)
			)
			->answer( 429, array(), array( 'retry-after' => '7' ) )
			->answer( 502, 'Bad gateway' )
			->fail()
			->answer( 400, array( 'message' => 'Invalid <b>Form</b> Body with ' . self::token() ) )
			->answer( 200, array( 'id' => 'not-an-id' ) );
		$adapter    = new DiscordAdapter( $http );

		$expected = array(
			array( Failure::AUTH, 'no longer accepts this bot token', null ),
			array( Failure::AUTH, 'no longer has this channel', null ),
			array( Failure::AUTH, 'can no longer see this channel', null ),
			array( Failure::PERMANENT, 'may not post in this channel', null ),
			array( Failure::RETRYABLE, '', 3 ),
			array( Failure::RETRYABLE, '', 7 ),
			array( Failure::RETRYABLE, '', null ),
			array( Failure::RETRYABLE, '', null ),
			array( Failure::PERMANENT, 'Invalid Form Body', null ),
		);
		foreach ( $expected as list( $kind, $says, $wait ) ) {
			$failure = $adapter->publish( $content, $connection )->failure;
			$this->assertNotNull( $failure );
			$this->assertSame( $kind, $failure->kind, $says );
			$this->assertStringContainsString( $says, $failure->message, 'Markup in platform text is stripped (threat 11).' );
			$this->assertStringNotContainsString( self::token(), $failure->message, 'A token in platform text is scrubbed (threat 15).' );
			$this->assertSame( $wait, $failure->retry_after );
		}
		$this->assertNotNull( $adapter->publish( $content, $connection )->failure, 'A success without a usable message ID is not trusted (threat 22).' );
	}

	/**
	 * Rule: editing changes the text only, still with no mentions allowed; deleting treats a message that is already gone as done; the health check asks for the channel.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_edit_and_delete(): void {
		$connection = $this->bot();
		$target     = self::remote_target( self::MESSAGE );
		$message    = 'https://discord.com/api/v10/channels/' . self::CHANNEL . '/messages/' . self::MESSAGE;
		$http       = ( new FakeRequester() )
			->answer( 200, array( 'id' => self::MESSAGE ) )
			->answer( 204, '' )
			->answer(
				404,
				array(
					'message' => 'Unknown Message',
					'code'    => 10008,
				)
			)
			->answer(
				404,
				array(
					'message' => 'Unknown Channel',
					'code'    => 10003,
				)
			)
			->answer( 200, array( 'id' => self::CHANNEL ) )
			->answer( 401, array( 'message' => '401: Unauthorized' ) );
		$adapter    = new DiscordAdapter( $http );

		$this->assertTrue( $adapter->edit( $target, new Content( 'New text' ), $connection )->is_ok() );
		$this->assertSame( 'PATCH ' . $message, $http->line( 0 ) );
		$this->assertSame( 'Bot ' . self::token(), $http->header( 0, 'Authorization' ) );
		$this->assertSame( array( 'parse' => array() ), $http->json( 0 )['allowed_mentions'] );

		$this->assertTrue( $adapter->delete( $target, $connection )->is_ok() );
		$this->assertSame( 'DELETE ' . $message, $http->line( 1 ) );
		$this->assertSame( 'Bot ' . self::token(), $http->header( 1, 'Authorization' ) );
		$this->assertTrue( $adapter->delete( $target, $connection )->is_ok(), 'Already gone counts as deleted (T17).' );

		$failed = $adapter->delete( $target, $connection )->failure;
		$this->assertNotNull( $failed, 'A deleted channel is not the same as a deleted message.' );
		$this->assertSame( Failure::AUTH, $failed->kind );

		$this->assertTrue( $adapter->check_health( $connection )->is_ok() );
		$this->assertSame( 'GET https://discord.com/api/v10/channels/' . self::CHANNEL, $http->line( 4 ) );
		$unhealthy = $adapter->check_health( $connection )->failure;
		$this->assertNotNull( $unhealthy );
		$this->assertSame( Failure::AUTH, $unhealthy->kind );
	}

	/**
	 * Rule: a message is looked for in the channel its own address names, so one sent to another channel or thread before the account was reconnected is still found; an address that is not Discord's, or is another message's, is ignored. What a bot may not do to a message its former webhook posted is said plainly.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_a_message_is_found_where_it_was_sent(): void {
		$connection = $this->bot();
		$thread     = '777777777777777777';
		$elsewhere  = self::remote_target( self::MESSAGE )->with_remote( self::MESSAGE, 'https://discord.com/channels/' . self::SERVER . '/' . $thread . '/' . self::MESSAGE );
		$forged     = array(
			'https://evil.example/channels/' . self::SERVER . '/' . $thread . '/' . self::MESSAGE,
			'https://discord.com/channels/' . self::SERVER . '/' . $thread . '/' . self::MESSAGE . '/../../../users/@me',
			'https://discord.com/channels/' . self::SERVER . '/' . $thread . '/888888888888888888',
		);
		$coded      = static fn ( string $message, int $code ): array => array(
			'message' => $message,
			'code'    => $code,
		);
		$http       = ( new FakeRequester() )
			->answer( 403, $coded( 'Cannot edit a message authored by another user', 50005 ) )
			->answer( 403, $coded( 'Missing Permissions', 50013 ) )
			->answer( 204, '' )
			->answer( 204, '' )
			->answer( 204, '' );
		$adapter    = new DiscordAdapter( $http );

		$edit = $adapter->edit( $elsewhere, new Content( 'New text' ), $connection )->failure;
		$this->assertSame( 'PATCH https://discord.com/api/v10/channels/' . $thread . '/messages/' . self::MESSAGE, $http->line( 0 ) );
		$this->assertNotNull( $edit );
		$this->assertSame( Failure::PERMANENT, $edit->kind );
		$this->assertStringContainsString( 'only lets a bot change its own messages', $edit->message );

		$delete = $adapter->delete( $elsewhere, $connection )->failure;
		$this->assertSame( 'DELETE https://discord.com/api/v10/channels/' . $thread . '/messages/' . self::MESSAGE, $http->line( 1 ) );
		$this->assertNotNull( $delete );
		$this->assertSame( Failure::PERMANENT, $delete->kind );
		$this->assertStringContainsString( 'Manage Messages', $delete->message );

		foreach ( $forged as $index => $url ) {
			$this->assertTrue( $adapter->delete( self::remote_target( self::MESSAGE )->with_remote( self::MESSAGE, $url ), $connection )->is_ok() );
			$this->assertSame( 'DELETE https://discord.com/api/v10/channels/' . self::CHANNEL . '/messages/' . self::MESSAGE, $http->line( 2 + $index ), $url );
		}
	}

	/**
	 * Rule (2.0.0): nothing is sent through a webhook any more. An account that was connected with one answers every call with an `auth` failure, which marks it as needing reconnection, and no request is made with its webhook token.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_an_account_still_on_a_webhook_asks_to_be_reconnected(): void {
		$http    = new FakeRequester();
		$adapter = new DiscordAdapter( $http );
		$webhook = $this->connection(
			'discord',
			str_repeat( '8', 18 ),
			array( 'token' => str_repeat( 'w', 68 ) ),
			array(
				'guild_id'  => self::SERVER,
				'thread_id' => '777777777777777777',
			)
		);
		$target  = self::remote_target( self::MESSAGE );

		$failures = array(
			$adapter->publish( new Content( 'Hello' ), $webhook )->failure,
			$adapter->publish( self::event(), $webhook )->failure,
			$adapter->edit( $target, new Content( 'Hello' ), $webhook )->failure,
			$adapter->edit( $target, self::event(), $webhook )->failure,
			$adapter->delete( $target, $webhook )->failure,
			$adapter->delete_event( $target, $webhook )->failure,
			$adapter->check_health( $webhook )->failure,
		);
		foreach ( $failures as $failure ) {
			$this->assertNotNull( $failure );
			$this->assertSame( Failure::AUTH, $failure->kind );
			$this->assertStringContainsString( 'connected with a webhook', $failure->message );
			$this->assertStringContainsString( 'Reconnect it with a bot token', $failure->message );
		}
		$this->assertSame( array(), $http->requests );
	}

	/**
	 * Rule: one account does both. The platform's row holds a message's limits and, beside them, an event's; and the adapter deletes an event through a call of its own, because a delete carries no content to tell the two apart.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_one_account_posts_messages_and_makes_events(): void {
		$adapter = new DiscordAdapter( new FakeRequester() );
		$caps    = $adapter->capabilities();

		$this->assertInstanceOf( AlsoMakesEvents::class, $adapter );
		$this->assertTrue( $caps->events );
		$this->assertTrue( $caps->posts_messages() );
		$this->assertSame( 2000, $caps->text_limit );
		$this->assertSame( 100, $caps->for_event()->text_limit );
		$this->assertSame( 1000, $caps->for_event()->event_description );
		$this->assertSame( 1, $caps->for_event()->max_media );
		$this->assertFalse( $caps->for_event()->embeds );
		$this->assertSame( array( 'bot_token', 'guild_id', 'channel_id' ), array_column( $adapter->fields(), 'name' ) );
	}

	/**
	 * Rule: an event is made as an external event of the channel's server: name, description with the link under it, place, start and end in UTC, visible to the server only.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_publishing_an_event_makes_an_external_event(): void {
		$http   = ( new FakeRequester() )->answer( 200, array( 'id' => self::EVENT ) );
		$result = ( new DiscordAdapter( $http ) )->publish( self::event(), $this->bot() );

		$this->assertTrue( $result->is_done() );
		$this->assertSame( self::EVENT, $result->remote_id );
		$this->assertSame( 'https://discord.com/events/' . self::SERVER . '/' . self::EVENT, $result->remote_url );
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
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_publishing_an_event_fills_what_discord_requires(): void {
		$http       = ( new FakeRequester() )
			->answer( 200, array( 'id' => self::EVENT ) )
			->answer( 200, array( 'id' => '333333333333333334' ) );
		$adapter    = new DiscordAdapter( $http );
		$connection = $this->bot();

		$adapter->publish( self::event( '', 0 ), $connection );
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
	 * Rule: an event is checked against an event's rules, not a message's, and what Discord would refuse is said before sending: no name, a name or description over the limit, no place, no date, a start in the past, a video.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_validation_names_each_problem_of_an_event(): void {
		$adapter = new DiscordAdapter( new FakeRequester() );
		$this->assertSame( array(), $adapter->validate( self::event() ) );
		$this->assertSame( array(), $adapter->validate( new Content( str_repeat( 'n', 101 ) ) ), 'The same text is fine as a message.' );

		$long_link = 'https://example.org/' . str_repeat( 'a', 100 );
		$cases     = array(
			'needs a name'                    => new Content( ' ', '', event: new Event( '', self::START, 0, location: 'Here' ) ),
			'event name is too long: 101'     => new Content( str_repeat( 'n', 101 ), '', event: new Event( '', self::START, 0, location: 'Here' ) ),
			'too long: 1001 of 1000'          => new Content( 'Ride', '', event: new Event( str_repeat( 'd', 1001 ), self::START, 0, location: 'Here' ) ),
			'needs a place'                   => self::event( '', 0, $long_link ),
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
	 * Rule: an event's failures are classified too: a reset token and a server the bot left need a reconnect, missing permissions and a full server are final, a 429 waits as long as Discord says.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_failures_of_an_event_are_classified(): void {
		$connection = $this->bot();
		$coded      = static fn ( string $message, int $code ): array => array(
			'message' => $message,
			'code'    => $code,
		);
		$http       = ( new FakeRequester() )
			->answer( 401, array( 'message' => '401: Unauthorized' ) )
			->answer( 403, $coded( 'Missing Permissions', 50013 ) )
			->answer( 400, $coded( 'Maximum number of uncompleted guild scheduled events reached (100)', 30038 ) )
			->answer( 404, $coded( 'Unknown Guild', 10004 ) )
			->answer(
				429,
				array(
					'message'     => 'You are being rate limited.',
					'retry_after' => 2.4,
				)
			)
			->answer( 400, array( 'message' => 'Invalid <b>Form</b> Body with ' . self::token() ) )
			->answer( 200, array( 'id' => 'not-an-id' ) );
		$adapter    = new DiscordAdapter( $http );
		$expected   = array(
			array( Failure::AUTH, 'no longer accepts this bot token' ),
			array( Failure::PERMANENT, 'Create Events and Manage Events' ),
			array( Failure::PERMANENT, 'already has 100 events' ),
			array( Failure::AUTH, 'can no longer see this Discord server' ),
			array( Failure::RETRYABLE, '' ),
			array( Failure::PERMANENT, 'Invalid Form Body' ),
		);
		foreach ( $expected as list( $kind, $says ) ) {
			$failure = $adapter->publish( self::event(), $connection )->failure;
			$this->assertNotNull( $failure );
			$this->assertSame( $kind, $failure->kind, $says );
			$this->assertStringContainsString( $says, $failure->message );
			$this->assertStringNotContainsString( self::token(), $failure->message, 'A token in platform text is scrubbed (threat 15).' );
			if ( Failure::RETRYABLE === $kind ) {
				$this->assertSame( 3, $failure->retry_after );
			}
		}
		$this->assertNotNull( $adapter->publish( self::event(), $connection )->failure, 'A success without a usable event ID is not trusted (threat 22).' );
	}

	/**
	 * Rule: an edit that carries an event rewrites the event in place; an event is deleted through `delete_event`, where one Discord no longer has counts as done, and a plain delete of the same target would address a message instead.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_edit_and_delete_address_the_event(): void {
		$connection = $this->bot();
		$target     = self::remote_target( self::EVENT );
		$url        = 'https://discord.com/api/v10/guilds/' . self::SERVER . '/scheduled-events/' . self::EVENT;
		$coded      = static fn ( string $message, int $code ): array => array(
			'message' => $message,
			'code'    => $code,
		);
		$http       = ( new FakeRequester() )
			->answer( 200, array( 'id' => self::EVENT ) )
			->answer( 204, '' )
			->answer( 404, $coded( 'Unknown Guild Scheduled Event', 10070 ) )
			->answer( 404, $coded( 'Unknown Guild', 10004 ) )
			->answer( 204, '' );
		$adapter    = new DiscordAdapter( $http );

		$this->assertTrue( $adapter->edit( $target, self::event(), $connection )->is_ok() );
		$this->assertSame( 'PATCH ' . $url, $http->line( 0 ) );
		$this->assertSame( 'Spring ride', $http->dig( 0, 'name' ) );

		$this->assertTrue( $adapter->delete_event( $target, $connection )->is_ok() );
		$this->assertSame( 'DELETE ' . $url, $http->line( 1 ) );
		$this->assertTrue( $adapter->delete_event( $target, $connection )->is_ok(), 'Already gone is done.' );
		$lost = $adapter->delete_event( $target, $connection )->failure;
		$this->assertNotNull( $lost );
		$this->assertSame( Failure::AUTH, $lost->kind );

		$this->assertTrue( $adapter->delete( $target, $connection )->is_ok() );
		$this->assertSame( 'DELETE https://discord.com/api/v10/channels/' . self::CHANNEL . '/messages/' . self::EVENT, $http->line( 4 ) );
	}

	/**
	 * Rule: validation applies Discord's limits: 2,000 characters, 10 files, 20 MiB a file, 1,024 characters of alt text.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_validation_applies_discords_limits(): void {
		$adapter = new DiscordAdapter( new FakeRequester() );
		$this->assertSame( array(), $adapter->validate( new Content( str_repeat( 'a', 2000 ) ) ) );
		$this->assertCount( 1, $adapter->validate( new Content( str_repeat( 'a', 1990 ), 'https://example.org/' ) ), 'The link counts towards the limit.' );
		$this->assertSame( array(), $adapter->validate( new Content( 'Mixed', '', array( $this->media(), $this->media( 'video/mp4' ) ) ) ) );
		$this->assertCount( 1, $adapter->validate( new Content( 'Many', '', array_fill( 0, 11, $this->media() ) ) ) );
		$this->assertCount( 1, $adapter->validate( new Content( 'Big', '', array( $this->media( 'image/png', '', 20971521 ) ) ) ) );
		$this->assertCount( 1, $adapter->validate( new Content( 'Alt', '', array( $this->media( 'image/png', str_repeat( 'a', 1025 ) ) ) ) ) );
		$this->assertCount( 1, $adapter->validate( new Content( 'Gone', '', array(), array( 99 ) ) ) );
		$this->assertCount( 1, $adapter->validate( new Content( 'Doc', '', array( $this->media( 'application/pdf' ) ) ) ) );
		$this->assertSame( 'discord', $adapter->slug() );
		$this->assertTrue( $adapter->capabilities()->can_edit );
		$this->assertNotNull( $adapter->poll_status( self::remote_target( null ), $this->connection( 'discord', '1', array() ) )->failure );
	}

	/**
	 * Rule (Phase 13): an embed is sent as one embed object with only its filled fields; its image is the uploaded file, named through `attachment://` with a name Discord keeps, and the link it carries is not repeated in the text.
	 *
	 * @since 1.5.0
	 *
	 * @return void
	 */
	public function test_an_embed_is_sent_with_its_image_as_an_attachment(): void {
		$path = get_temp_dir() . 'socdis Spring sale (1).png';
		file_put_contents( $path, 'FILE-BYTES-png' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a test's own temporary file.
		$this->files[] = $path;
		$image         = new Media( 12, $path, 'https://example.org/uploads/a.png', 'image/png', 14, 1200, 800, 'A sale sign' );
		$other         = $this->media( 'image/png', 'Second' );
		$http          = ( new FakeRequester() )->answer( 200, array( 'id' => self::MESSAGE ) );
		$link          = 'https://example.org/sale/';
		$embed         = new Embed( ' Spring sale ', '', $link, 0x5865F2, $image );

		$result = ( new DiscordAdapter( $http ) )->publish(
			new Content( 'Our sale starts today', $link, array( $image, $other ), embed: $embed ),
			$this->bot()
		);

		$this->assertTrue( $result->is_done() );
		$body = $http->body( 0 );
		$this->assertStringContainsString( 'name="files[0]"; filename="socdis_Spring_sale_1_.png"', $body );
		$this->assertStringContainsString( 'name="files[1]"; filename="' . $other->filename() . '"', $body, 'Only the embed image is renamed.' );
		$this->assertMatchesRegularExpression( '/name="payload_json"\r\n(?:[^\r\n]+\r\n)*\r\n(\{.*\})\r\n/', $body );
		preg_match( '/name="payload_json"\r\n(?:[^\r\n]+\r\n)*\r\n(\{.*\})\r\n/', $body, $match );
		$payload = json_decode( $match[1] ?? '', true );
		$this->assertIsArray( $payload );
		$this->assertSame( 'Our sale starts today', $payload['content'], 'The embed carries the link.' );
		$this->assertSame(
			array(
				array(
					'title' => 'Spring sale',
					'url'   => $link,
					'color' => 0x5865F2,
					'image' => array( 'url' => 'attachment://socdis_Spring_sale_1_.png' ),
				),
			),
			$payload['embeds']
		);
	}

	/**
	 * Rule (Phase 13): an edit sends the embed again, and an edit without one takes the old embed away rather than leaving it on the message.
	 *
	 * @since 1.5.0
	 *
	 * @return void
	 */
	public function test_an_edit_replaces_or_removes_the_embed(): void {
		$connection = $this->bot();
		$target     = self::remote_target( self::MESSAGE );
		$http       = ( new FakeRequester() )
			->answer( 200, array( 'id' => self::MESSAGE ) )
			->answer( 200, array( 'id' => self::MESSAGE ) );
		$adapter    = new DiscordAdapter( $http );

		$this->assertTrue( $adapter->edit( $target, new Content( 'New text', embed: new Embed( 'Title', 'Words' ) ), $connection )->is_ok() );
		$this->assertSame(
			array(
				array(
					'title'       => 'Title',
					'description' => 'Words',
				),
			),
			$http->json( 0 )['embeds']
		);
		$this->assertTrue( $adapter->edit( $target, new Content( 'New text' ), $connection )->is_ok() );
		$this->assertSame( array(), $http->json( 1 )['embeds'] );
	}

	/**
	 * Rule (Phase 13): Discord takes embeds, an empty or too long embed is refused, and the link an embed carries does not count towards the text limit.
	 *
	 * @since 1.5.0
	 *
	 * @return void
	 */
	public function test_validation_checks_the_embed(): void {
		$adapter = new DiscordAdapter( new FakeRequester() );
		$this->assertTrue( $adapter->capabilities()->embeds );
		$this->assertSame( array(), $adapter->validate( new Content( 'Hi', embed: new Embed( 'Title' ) ) ) );
		$this->assertCount( 1, $adapter->validate( new Content( 'Hi', embed: new Embed() ) ) );
		$this->assertCount( 1, $adapter->validate( new Content( 'Hi', embed: new Embed( str_repeat( 'a', 257 ) ) ) ) );
		$this->assertSame( array(), $adapter->validate( new Content( str_repeat( 'a', 1995 ), 'https://example.org/', embed: new Embed( 'T', '', 'https://example.org/' ) ) ), 'A link the embed carries does not count towards the text.' );
	}

	/**
	 * Threat 22 and finding 9 of the second review: a wait Discord states is whole seconds within a week, whatever number it sends, for a message and for an event. A number beyond PHP's integers used to become an integer that meant nothing.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_a_wait_too_large_to_count_with_is_capped(): void {
		$connection = $this->bot();
		foreach ( array( 1.0e30, PHP_INT_MAX, '99999999999999999999', Api::WAIT_MAX + 0.5 ) as $wait ) {
			$said = (string) wp_json_encode( $wait );
			$http = ( new FakeRequester() )
				->answer( 429, array( 'retry_after' => $wait ) )
				->answer( 429, array( 'retry_after' => $wait ) )
				->answer( 429, array(), array( 'retry-after' => is_string( $wait ) ? $wait : sprintf( '%.1f', $wait ) ) );

			$message = ( new DiscordAdapter( $http ) )->publish( new Content( 'Hello' ), $connection )->failure;
			$this->assertNotNull( $message, $said );
			$this->assertSame( Failure::RETRYABLE, $message->kind, $said );
			$this->assertSame( Api::WAIT_MAX, $message->retry_after, $said );

			$event = ( new DiscordAdapter( $http ) )->publish( self::event(), $connection )->failure;
			$this->assertNotNull( $event, $said );
			$this->assertSame( Api::WAIT_MAX, $event->retry_after, $said );

			$header = ( new DiscordAdapter( $http ) )->publish( new Content( 'Hello' ), $connection )->failure;
			$this->assertNotNull( $header, $said );
			$this->assertSame( Api::WAIT_MAX, $header->retry_after, $said );
		}
	}
}
