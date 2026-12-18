<?php
/**
 * Integration tests for the list of channels a Discord bot can post in.
 *
 * @package SocialDispatch\Tests
 * @since   2.4.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Integration\Adapters;

use SocialDispatch\Adapters\ConnectException;
use SocialDispatch\Adapters\ConnectRequest;
use SocialDispatch\Adapters\Discord\ChannelList;
use SocialDispatch\Adapters\Discord\DiscordAdapter;

/**
 * Protects backlog B1 (docs/CONNECTING-ACCOUNTS.md, "Discord", step 3): the connect form lists the bot's servers, then in the chosen one the channels and open public threads the bot may post in, worked out from roles and overwrites as Discord documents them.
 *
 * @since 2.4.0
 * @covers \SocialDispatch\Adapters\Discord\ChannelList
 * @covers \SocialDispatch\Adapters\Discord\DiscordAdapter::choices
 */
final class DiscordChannelListTest extends AdapterTestCase {

	/**
	 * The bot's user ID.
	 *
	 * @since 2.4.0
	 * @var string
	 */
	private const BOT = '111111111111111111';

	/**
	 * The server, which is also its @everyone role.
	 *
	 * @since 2.4.0
	 * @var string
	 */
	private const SERVER = '222222222222222222';

	/**
	 * The bot's own role.
	 *
	 * @since 2.4.0
	 * @var string
	 */
	private const ROLE = '333333333333333333';

	/**
	 * Permission bits: view channel, send messages, send messages in threads.
	 *
	 * @since 2.4.0
	 * @var array<string, int>
	 */
	private const BITS = array(
		'view'    => 1024,
		'send'    => 2048,
		'threads' => 274877906944,
	);

	/**
	 * A made-up bot token in Discord's shape.
	 *
	 * @since 2.4.0
	 *
	 * @return string The token.
	 */
	private static function token(): string {
		return str_repeat( 'a', 24 ) . '.' . str_repeat( 'b', 6 ) . '.' . str_repeat( 'c', 30 );
	}

	/**
	 * A made-up ID: one digit repeated in Discord's length.
	 *
	 * @since 2.4.0
	 *
	 * @param int $digit The digit, which tells the IDs apart.
	 * @param int $tail  A number put at the end, for IDs of the same digit.
	 * @return string The ID.
	 */
	private static function id( int $digit, int $tail = 0 ): string {
		return str_repeat( (string) $digit, 16 ) . str_pad( (string) $tail, 2, '0', STR_PAD_LEFT );
	}

	/**
	 * A channel as Discord lists it.
	 *
	 * @since 2.4.0
	 *
	 * @param int                $tail       Its ID's last digits.
	 * @param string             $name       Its name.
	 * @param int                $type       Its type.
	 * @param int                $position   Its place.
	 * @param string             $category   Its category's ID, or empty.
	 * @param list<array<mixed>> $overwrites Its overwrites.
	 * @return array<string, mixed> The channel.
	 */
	private static function channel( int $tail, string $name, int $type, int $position, string $category = '', array $overwrites = array() ): array {
		return array(
			'id'                    => self::id( 5, $tail ),
			'name'                  => $name,
			'type'                  => $type,
			'position'              => $position,
			'parent_id'             => '' === $category ? null : $category,
			'permission_overwrites' => $overwrites,
		);
	}

	/**
	 * An overwrite.
	 *
	 * @since 2.4.0
	 *
	 * @param string $id    The role's or member's ID.
	 * @param int    $type  0 for a role, 1 for a member.
	 * @param int    $allow Bits allowed.
	 * @param int    $deny  Bits denied.
	 * @return array<string, mixed> The overwrite, with its bits as strings, as Discord writes them.
	 */
	private static function overwrite( string $id, int $type, int $allow, int $deny ): array {
		return array(
			'id'    => $id,
			'type'  => $type,
			'allow' => (string) $allow,
			'deny'  => (string) $deny,
		);
	}

	/**
	 * Queues the answers for the bot's rights and channels on one server.
	 *
	 * @since 2.4.0
	 *
	 * @param FakeRequester      $http     The transport.
	 * @param int                $everyone The @everyone role's bits.
	 * @param int                $mine     The bot role's bits.
	 * @param list<array<mixed>> $channels The server's channels.
	 * @param list<array<mixed>> $threads  Its active threads.
	 * @return FakeRequester The transport.
	 */
	private static function server( FakeRequester $http, int $everyone, int $mine, array $channels, array $threads = array() ): FakeRequester {
		return $http
			->answer( 200, array( 'id' => self::BOT ) )
			->answer(
				200,
				array(
					array(
						'id'          => self::SERVER,
						'permissions' => (string) $everyone,
					),
					array(
						'id'          => self::ROLE,
						'permissions' => (string) $mine,
					),
					array(
						'id'          => self::id( 9 ),
						'permissions' => '8',
					),
				)
			)
			->answer( 200, array( 'roles' => array( self::ROLE ) ) )
			->answer( 200, $channels )
			->answer( 200, array( 'threads' => $threads ) );
	}

	/**
	 * Reads a server's channels through the adapter, as the connect form does once the server is chosen.
	 *
	 * @since 2.4.0
	 *
	 * @param FakeRequester $http The transport.
	 * @return array{choices: list<array{value: string, label: string, group: string}>, more: bool} The list.
	 */
	private static function listed( FakeRequester $http ): array {
		return ( new DiscordAdapter( $http ) )->choices(
			'channel_id',
			new ConnectRequest(
				array(
					'bot_token' => self::token(),
					'guild_id'  => self::SERVER,
				)
			)
		);
	}

	/**
	 * Rule: only text and announcement channels the bot may view and send in are listed, with the threads it may send in after their channel, under their category's name and in Discord's order; overwrites apply for everyone, then the bot's roles, then the bot.
	 *
	 * @since 2.4.0
	 *
	 * @return void
	 */
	public function test_only_channels_the_bot_can_post_in_are_listed_in_discords_order(): void {
		$view     = self::BITS['view'];
		$send     = self::BITS['send'];
		$category = self::id( 5, 1 );
		$http     = self::server(
			new FakeRequester(),
			$view | $send,
			self::BITS['threads'],
			array(
				self::channel( 1, 'Club', 4, 1 ),
				self::channel( 9, 'rides', 15, 4, $category ),
				self::channel( 4, 'staff', 0, 1, $category, array( self::overwrite( self::SERVER, 0, 0, $view ) ) ),
				self::channel( 5, 'bots', 0, 2, $category, array( self::overwrite( self::SERVER, 0, 0, $view ), self::overwrite( self::ROLE, 0, $view, 0 ) ) ),
				self::channel( 6, 'news', 5, 3, $category, array( self::overwrite( self::SERVER, 0, 0, $send ), self::overwrite( self::BOT, 1, $send, 0 ) ) ),
				self::channel( 7, 'read-only', 0, 5, $category, array( self::overwrite( self::SERVER, 0, 0, $send ) ) ),
				self::channel( 8, 'Voice', 2, 6, $category ),
				self::channel( 3, 'general', 0, 0, $category ),
				self::channel( 2, 'welcome', 0, 0 ),
			),
			array(
				array(
					'id'        => self::id( 6, 1 ),
					'name'      => 'Sunday loop',
					'type'      => 11,
					'parent_id' => self::id( 5, 9 ),
				),
				array(
					'id'        => self::id( 6, 2 ),
					'name'      => 'Secret',
					'type'      => 12,
					'parent_id' => self::id( 5, 9 ),
				),
				array(
					'id'        => self::id( 6, 3 ),
					'name'      => 'Gossip',
					'type'      => 11,
					'parent_id' => self::id( 5, 4 ),
				),
			)
		);

		$list = self::listed( $http );

		$this->assertFalse( $list['more'] );
		$this->assertSame(
			array(
				array( self::id( 5, 2 ), '#welcome' ),
				array( self::id( 5, 3 ), '#general' ),
				array( self::id( 5, 5 ), '#bots' ),
				array( self::id( 5, 6 ), '#news' ),
				array( self::id( 6, 1 ), '#rides, thread "Sunday loop"' ),
			),
			array_map( static fn ( array $choice ): array => array( $choice['value'], $choice['label'] ), $list['choices'] )
		);
		$this->assertSame( array( '', 'Club', 'Club', 'Club', 'Club' ), array_column( $list['choices'], 'group' ), 'A channel goes under its category; one without goes under none.' );
		$this->assertSame( 'GET https://discord.com/api/v10/users/@me', $http->line( 0 ) );
		$this->assertSame( 'GET https://discord.com/api/v10/guilds/' . self::SERVER . '/roles', $http->line( 1 ) );
		$this->assertSame( 'GET https://discord.com/api/v10/guilds/' . self::SERVER . '/members/' . self::BOT, $http->line( 2 ) );
		$this->assertSame( 'Bot ' . self::token(), $http->header( 4, 'Authorization' ) );
		$this->assertCount( 5, $http->requests, 'Only the chosen server is read.' );
	}

	/**
	 * Rule: a bot with the Administrator right may post everywhere, whatever a channel's overwrites deny.
	 *
	 * @since 2.4.0
	 *
	 * @return void
	 */
	public function test_an_administrator_bot_is_not_limited_by_overwrites(): void {
		$http = self::server(
			new FakeRequester(),
			0,
			8,
			array( self::channel( 4, 'staff', 0, 1, '', array( self::overwrite( self::SERVER, 0, 0, self::BITS['view'] | self::BITS['send'] ) ) ) )
		);

		$this->assertSame( array( self::id( 5, 4 ) ), array_column( self::listed( $http )['choices'], 'value' ) );
	}

	/**
	 * Rule: the server list names every server the bot is in, from one request and with no heading, and says when Discord had more than one answer holds.
	 *
	 * @since 2.4.0
	 *
	 * @return void
	 */
	public function test_the_servers_are_listed_first(): void {
		$http = ( new FakeRequester() )->answer(
			200,
			array(
				array(
					'id'   => self::SERVER,
					'name' => 'Wheelers',
				),
				array(
					'id'   => self::id( 7 ),
					'name' => '',
				),
				array(
					'id'   => 'not-an-id',
					'name' => 'Odd',
				),
			)
		);

		$list = ( new DiscordAdapter( $http ) )->choices( 'guild_id', new ConnectRequest( array( 'bot_token' => self::token() ) ) );

		$this->assertSame(
			array(
				'choices' => array(
					array(
						'value' => self::SERVER,
						'label' => 'Wheelers',
						'group' => '',
					),
					array(
						'value' => self::id( 7 ),
						'label' => self::id( 7 ),
						'group' => '',
					),
				),
				'more'    => false,
			),
			$list
		);
		$this->assertSame( array( 'GET https://discord.com/api/v10/users/@me/guilds?limit=200' ), array( $http->line( 0 ) ) );
		$this->assertCount( 1, $http->requests );

		$many = array();
		for ( $index = 0; $index < ChannelList::MAX_SERVERS; $index++ ) {
			$many[] = array(
				'id'   => self::id( 8, $index % 100 ) . $index,
				'name' => 'Server ' . $index,
			);
		}
		$list = ( new DiscordAdapter( ( new FakeRequester() )->answer( 200, $many ) ) )->choices( 'guild_id', new ConnectRequest( array( 'bot_token' => self::token() ) ) );
		$this->assertTrue( $list['more'] );
	}

	/**
	 * Rule: a server whose rights cannot be read gets a message rather than a guess.
	 *
	 * @since 2.4.0
	 *
	 * @return void
	 */
	public function test_a_server_whose_rights_cannot_be_read_says_so(): void {
		$http = ( new FakeRequester() )
			->answer( 200, array( 'id' => self::BOT ) )
			->answer( 403, array( 'code' => 50001 ) )
			->answer( 200, array( 'roles' => array() ) )
			->answer( 200, array() );

		$this->expectException( ConnectException::class );
		$this->expectExceptionMessage( 'could not be read' );
		self::listed( $http );
	}

	/**
	 * Rule: what was typed is checked before anything is requested; a refused token, an unreadable answer and a field without a list each get a message, which never repeats the token.
	 *
	 * @since 2.4.0
	 *
	 * @return void
	 */
	public function test_the_list_says_why_it_cannot_be_read(): void {
		$cases = array(
			'not a token'   => array( new FakeRequester(), 'channel_id', 'not-a-token', 'not a Discord bot token' ),
			'another field' => array( new FakeRequester(), 'bot_token', self::token(), 'no list' ),
			'refused'       => array( ( new FakeRequester() )->answer( 401, array( 'code' => 0 ) ), 'channel_id', self::token(), 'does not accept that bot token' ),
			'no servers'    => array( ( new FakeRequester() )->answer( 500, 'oops' ), 'guild_id', self::token(), 'did not say which servers' ),
			'no server'     => array( new FakeRequester(), 'channel_id', self::token(), 'Choose the server first' ),
			'unreachable'   => array( ( new FakeRequester() )->fail(), 'channel_id', self::token(), '' ),
		);
		foreach ( $cases as $name => list( $http, $field, $token, $says ) ) {
			try {
				( new DiscordAdapter( $http ) )->choices( $field, new ConnectRequest( array( 'bot_token' => $token ) + ( 'no server' === $name ? array() : array( 'guild_id' => self::SERVER ) ) ) );
				$this->fail( "$name: no exception." );
			} catch ( ConnectException $e ) {
				$this->assertStringContainsString( $says, $e->getMessage(), $name );
				$this->assertStringNotContainsString( self::token(), $e->getMessage(), $name );
			}
			if ( in_array( $name, array( 'not a token', 'another field', 'no server' ), true ) ) {
				$this->assertSame( array(), $http->requests, "$name: nothing is requested." );
			}
		}
	}
}
