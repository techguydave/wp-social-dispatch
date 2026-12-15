<?php
/**
 * Integration tests for the Discord adapter.
 *
 * @package SocialDispatch\Tests
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Integration\Adapters;

use SocialDispatch\Adapters\ConnectException;
use SocialDispatch\Adapters\ConnectRequest;
use SocialDispatch\Adapters\Content;
use SocialDispatch\Adapters\Discord\DiscordAdapter;
use SocialDispatch\Adapters\Embed;
use SocialDispatch\Adapters\Failure;
use SocialDispatch\Adapters\Media;

/**
 * Protects the Discord section of docs/PLATFORM-CAPABILITIES.md, threat 13 (webhook URLs) and threat 17 (mentions).
 *
 * @since 0.2.0
 * @covers \SocialDispatch\Adapters\Discord\DiscordAdapter
 * @covers \SocialDispatch\Adapters\Api
 * @covers \SocialDispatch\Adapters\Validator
 * @covers \SocialDispatch\Adapters\Embed
 */
final class DiscordAdapterTest extends AdapterTestCase {

	/**
	 * A webhook token shaped like Discord's.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	private const TOKEN = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789-_xyz';

	/**
	 * The webhook's ID. A made-up number in the shape of a Discord ID.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	private const ID = '123456789012345678';

	/**
	 * Rule: only Discord's own webhook URLs over HTTPS are accepted, and nothing is requested for any other URL.
	 *
	 * @since 0.2.0
	 *
	 * @dataProvider bad_urls
	 *
	 * @param string $url A URL that must be refused.
	 * @return void
	 */
	public function test_other_urls_are_refused_before_any_request( string $url ): void {
		$http    = new FakeRequester();
		$adapter = new DiscordAdapter( $http );
		try {
			$adapter->complete( new ConnectRequest( array( 'webhook_url' => $url ) ) );
			$this->fail( 'The URL was accepted.' );
		} catch ( ConnectException $e ) {
			$this->assertStringContainsString( 'not a Discord webhook URL', $e->getMessage() );
		}
		$this->assertSame( array(), $http->requests );
	}

	/**
	 * URLs that are not Discord webhooks.
	 *
	 * @since 0.2.0
	 *
	 * @return array<string, array{string}> Cases.
	 */
	public static function bad_urls(): array {
		$tail = '/api/webhooks/123456789012345678/' . self::TOKEN;
		return array(
			'empty'            => array( '' ),
			'http'             => array( 'http://discord.com' . $tail ),
			'other host'       => array( 'https://evil.example' . $tail ),
			'lookalike host'   => array( 'https://discord.com.evil.example' . $tail ),
			'subdomain'        => array( 'https://cdn.discord.com' . $tail ),
			'credentials'      => array( 'https://user@discord.com' . $tail ),
			'port'             => array( 'https://discord.com:8443' . $tail ),
			'internal address' => array( 'https://169.254.169.254' . $tail ),
			'not numeric id'   => array( 'https://discord.com/api/webhooks/abc/' . self::TOKEN ),
			'extra path'       => array( 'https://discord.com' . $tail . '/slack' ),
			'query string'     => array( 'https://discord.com' . $tail . '?wait=true' ),
			'trailing newline' => array( 'https://discord.com' . $tail . "\nhttps://evil.example" ),
			'path traversal'   => array( 'https://discord.com/api/webhooks/123456789012345678/../../users/@me' ),
			'short token'      => array( 'https://discord.com/api/webhooks/123456789012345678/short' ),
		);
	}

	/**
	 * Rule: an accepted URL is checked with Discord on discord.com, and the token is stored as a credential, never as the account's name or ID.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_connecting_checks_the_webhook_and_stores_the_token(): void {
		$http      = ( new FakeRequester() )->answer(
			200,
			array(
				'id'       => '123456789012345678',
				'name'     => 'News hook',
				'guild_id' => '222222222222222222',
			)
		);
		$connected = ( new DiscordAdapter( $http ) )->complete(
			new ConnectRequest(
				array(
					'webhook_url' => ' https://canary.discordapp.com/api/v10/webhooks/123456789012345678/' . self::TOKEN . ' ',
					'thread_id'   => '333333333333333333',
				)
			)
		);

		$this->assertSame( 'GET', $http->requests[0]['method'] );
		$this->assertSame( 'https://discord.com/api/v10/webhooks/123456789012345678/' . self::TOKEN, $http->requests[0]['url'] );
		$this->assertCount( 1, $connected );
		$this->assertSame( '123456789012345678', $connected[0]->remote_id );
		$this->assertSame( 'News hook', $connected[0]->remote_name );
		$this->assertSame( array( 'token' => self::TOKEN ), $connected[0]->credentials );
		$this->assertNull( $connected[0]->expires_at );
		$this->assertSame( '333333333333333333', $connected[0]->settings['thread_id'] );
		$this->assertSame( '222222222222222222', $connected[0]->settings['guild_id'] );
	}

	/**
	 * Rule: a webhook Discord does not know, or a bad thread ID, is refused with a message for the user.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_unknown_webhooks_and_bad_thread_ids_are_refused(): void {
		$url  = 'https://discord.com/api/webhooks/123456789012345678/' . self::TOKEN;
		$http = ( new FakeRequester() )->answer(
			404,
			array(
				'message' => 'Unknown Webhook',
				'code'    => 10015,
			)
		);
		try {
			( new DiscordAdapter( $http ) )->complete( new ConnectRequest( array( 'webhook_url' => $url ) ) );
			$this->fail( 'An unknown webhook was accepted.' );
		} catch ( ConnectException $e ) {
			$this->assertStringContainsString( 'does not recognise', $e->getMessage() );
		}

		$this->expectException( ConnectException::class );
		( new DiscordAdapter( new FakeRequester() ) )->complete(
			new ConnectRequest(
				array(
					'webhook_url' => $url,
					'thread_id'   => '12; DROP',
				)
			)
		);
	}

	/**
	 * Rule: a text post waits for Discord's confirmation, allows no mentions (threat 17) and returns the message's ID and link.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_a_text_post_is_sent_with_no_mentions_allowed(): void {
		$http   = ( new FakeRequester() )->answer(
			200,
			array(
				'id'         => '444444444444444444',
				'channel_id' => '555555555555555555',
			)
		);
		$result = ( new DiscordAdapter( $http ) )->publish(
			new Content( 'Hello @everyone', 'https://example.org/post/' ),
			$this->connection( 'discord', self::ID, array( 'token' => self::TOKEN ), array( 'guild_id' => '222222222222222222' ) )
		);

		$this->assertTrue( $result->is_done() );
		$this->assertSame( '444444444444444444', $result->remote_id );
		$this->assertSame( 'https://discord.com/channels/222222222222222222/555555555555555555/444444444444444444', $result->remote_url );
		$this->assertSame( 'POST', $http->requests[0]['method'] );
		$this->assertSame( 'https://discord.com/api/v10/webhooks/123456789012345678/' . self::TOKEN . '?wait=true', $http->requests[0]['url'] );
		$this->assertSame(
			array(
				'content'          => "Hello @everyone\n\nhttps://example.org/post/",
				'allowed_mentions' => array( 'parse' => array() ),
			),
			$http->json( 0 )
		);
	}

	/**
	 * Rule: media is uploaded as files with alt text as each attachment's description, into the account's thread.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_media_is_uploaded_with_alt_text(): void {
		$http   = ( new FakeRequester() )->answer(
			200,
			array(
				'id'         => '444444444444444444',
				'channel_id' => '555555555555555555',
			)
		);
		$media  = $this->media( 'image/png', 'A cat on a mat' );
		$result = ( new DiscordAdapter( $http ) )->publish(
			new Content( 'Look', '', array( $media ) ),
			$this->connection( 'discord', self::ID, array( 'token' => self::TOKEN ), array( 'thread_id' => '333333333333333333' ) )
		);

		$this->assertTrue( $result->is_done() );
		$this->assertSame( '', $result->remote_url, 'Without a known server ID there is no link.' );
		$request = $http->requests[0];
		$this->assertStringContainsString( 'thread_id=333333333333333333', $request['url'] );
		$this->assertTrue( $request['upload'] );
		$this->assertStringStartsWith( 'multipart/form-data; boundary=', $request['headers']['Content-Type'] );
		$body = $http->body( 0 );
		$this->assertStringContainsString( '"allowed_mentions":{"parse":[]}', $body );
		$this->assertStringContainsString( '"description":"A cat on a mat"', $body );
		$this->assertStringContainsString( 'name="files[0]"; filename="' . $media->filename() . '"', $body );
		$this->assertStringContainsString( 'FILE-BYTES-png', $body );
	}

	/**
	 * Rule: failures are classified: a deleted webhook needs a reconnect, a 429 is retried after Discord's own wait, a 5xx and a network error are retried, a 400 is permanent.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_failures_are_classified(): void {
		$connection = $this->connection( 'discord', self::ID, array( 'token' => self::TOKEN ) );
		$content    = new Content( 'Hello' );
		$http       = ( new FakeRequester() )
			->answer(
				404,
				array(
					'message' => 'Unknown Webhook',
					'code'    => 10015,
				)
			)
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
			->answer(
				400,
				array( 'message' => 'Invalid <b>Form</b> Body for https://discord.com/api/webhooks/123456789012345678/' . self::TOKEN )
			)
			->answer( 200, array( 'id' => 'not-an-id' ) );
		$adapter    = new DiscordAdapter( $http );

		$gone = $adapter->publish( $content, $connection )->failure;
		$this->assertNotNull( $gone );
		$this->assertSame( Failure::AUTH, $gone->kind );

		$limited = $adapter->publish( $content, $connection )->failure;
		$this->assertNotNull( $limited );
		$this->assertSame( Failure::RETRYABLE, $limited->kind );
		$this->assertSame( 3, $limited->retry_after );

		$header = $adapter->publish( $content, $connection )->failure;
		$this->assertNotNull( $header );
		$this->assertSame( 7, $header->retry_after );

		$server = $adapter->publish( $content, $connection )->failure;
		$this->assertNotNull( $server );
		$this->assertSame( Failure::RETRYABLE, $server->kind );

		$network = $adapter->publish( $content, $connection )->failure;
		$this->assertNotNull( $network );
		$this->assertSame( Failure::RETRYABLE, $network->kind );

		$invalid = $adapter->publish( $content, $connection )->failure;
		$this->assertNotNull( $invalid );
		$this->assertSame( Failure::PERMANENT, $invalid->kind );
		$this->assertStringContainsString( 'Invalid Form Body', $invalid->message, 'Markup in platform text is stripped (threat 11).' );
		$this->assertStringNotContainsString( self::TOKEN, $invalid->message, 'A token in platform text is scrubbed (threat 15).' );

		$odd = $adapter->publish( $content, $connection )->failure;
		$this->assertNotNull( $odd, 'A success without a usable message ID is not trusted (threat 22).' );
	}

	/**
	 * Rule: editing changes the text only, still with no mentions allowed, and deleting treats a message that is already gone as done.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_edit_and_delete(): void {
		$connection = $this->connection( 'discord', self::ID, array( 'token' => self::TOKEN ) );
		$target     = self::remote_target( '444444444444444444' );
		$message    = 'https://discord.com/api/v10/webhooks/123456789012345678/' . self::TOKEN . '/messages/444444444444444444';
		$http       = ( new FakeRequester() )
			->answer( 200, array( 'id' => '444444444444444444' ) )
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
					'message' => 'Unknown Webhook',
					'code'    => 10015,
				)
			)
			->answer( 200, array( 'id' => '123456789012345678' ) )
			->answer( 401, array( 'message' => 'Invalid Webhook Token' ) );
		$adapter    = new DiscordAdapter( $http );

		$this->assertTrue( $adapter->edit( $target, new Content( 'New text' ), $connection )->is_ok() );
		$this->assertSame( 'PATCH', $http->requests[0]['method'] );
		$this->assertSame( $message, $http->requests[0]['url'] );
		$this->assertSame( array( 'parse' => array() ), $http->json( 0 )['allowed_mentions'] );

		$this->assertTrue( $adapter->delete( $target, $connection )->is_ok() );
		$this->assertSame( 'DELETE', $http->requests[1]['method'] );
		$this->assertSame( $message, $http->requests[1]['url'] );
		$this->assertTrue( $adapter->delete( $target, $connection )->is_ok(), 'Already gone counts as deleted (T17).' );

		$failed = $adapter->delete( $target, $connection )->failure;
		$this->assertNotNull( $failed, 'A deleted webhook is not the same as a deleted message.' );
		$this->assertSame( Failure::AUTH, $failed->kind );

		$this->assertTrue( $adapter->check_health( $connection )->is_ok() );
		$unhealthy = $adapter->check_health( $connection )->failure;
		$this->assertNotNull( $unhealthy );
		$this->assertSame( Failure::AUTH, $unhealthy->kind );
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
		$http          = ( new FakeRequester() )->answer( 200, array( 'id' => '444444444444444444' ) );
		$link          = 'https://example.org/sale/';
		$embed         = new Embed( ' Spring sale ', '', $link, 0x5865F2, $image );

		$result = ( new DiscordAdapter( $http ) )->publish(
			new Content( 'Our sale starts today', $link, array( $image, $other ), embed: $embed ),
			$this->connection( 'discord', self::ID, array( 'token' => self::TOKEN ) )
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
		$connection = $this->connection( 'discord', self::ID, array( 'token' => self::TOKEN ) );
		$target     = self::remote_target( '444444444444444444' );
		$http       = ( new FakeRequester() )
			->answer( 200, array( 'id' => '444444444444444444' ) )
			->answer( 200, array( 'id' => '444444444444444444' ) );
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
}
