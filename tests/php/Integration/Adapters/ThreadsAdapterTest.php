<?php
/**
 * Integration tests for the Threads adapter.
 *
 * @package SocialDispatch\Tests
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Integration\Adapters;

use SocialDispatch\Adapters\ConnectException;
use SocialDispatch\Adapters\ConnectRequest;
use SocialDispatch\Adapters\Content;
use SocialDispatch\Adapters\Meta\Graph;
use SocialDispatch\Adapters\Meta\ThreadsAdapter;
use SocialDispatch\Crypto\Secret;
use SocialDispatch\Plugin;

/**
 * Protects the Threads section of docs/PLATFORM-CAPABILITIES.md, including token renewal.
 *
 * @since 0.2.0
 * @covers \SocialDispatch\Adapters\Meta\ThreadsAdapter
 * @covers \SocialDispatch\Adapters\Meta\ContainerFlow
 * @covers \SocialDispatch\Adapters\Meta\Graph
 */
final class ThreadsAdapterTest extends AdapterTestCase {

	/**
	 * The app secret used in these tests.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	private const SECRET = 'threads-app-secret-0123456789abcdef';

	/**
	 * A long-lived token.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	private const TOKEN = 'THQLongLivedTokenLongLivedToken';

	/**
	 * API base URL.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	private const API = 'https://graph.threads.com/v1.0/';

	/**
	 * Stores the Threads app.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		Plugin::instance()->app_credentials()->save( ThreadsAdapter::APP, '990602627938098', new Secret( self::SECRET ) );
	}

	/**
	 * Removes the Threads app.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function tear_down(): void {
		Plugin::instance()->app_credentials()->forget( ThreadsAdapter::APP );
		parent::tear_down();
	}

	/**
	 * Builds the adapter on a scripted transport.
	 *
	 * @since 0.2.0
	 *
	 * @param FakeRequester $http The transport.
	 * @return ThreadsAdapter The adapter.
	 */
	private static function adapter( FakeRequester $http ): ThreadsAdapter {
		return new ThreadsAdapter( new Graph( $http, ThreadsAdapter::BASE, false ), new Graph( $http, ThreadsAdapter::TOKEN_BASE, false ), Plugin::instance()->app_credentials() );
	}

	/**
	 * Credentials of an account whose token was renewed a given number of days ago.
	 *
	 * @since 0.2.0
	 *
	 * @param int $days_ago Age of the token in days.
	 * @return array<string, string> Credentials.
	 */
	private static function credentials( int $days_ago = 0 ): array {
		return array(
			'access_token' => self::TOKEN,
			'refreshed_at' => (string) ( time() - $days_ago * DAY_IN_SECONDS ),
		);
	}

	/**
	 * Rule: the authorization window is on threads.com with the state and the three permissions; the code becomes a 60-day token and the account's ID is read as a string.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_connecting_exchanges_the_code_for_a_long_lived_token(): void {
		$request = new ConnectRequest( array( 'code' => 'THE-CODE' ), 'https://example.org/cb?action=x&platform=threads', 'state.nonce', 'verifier' );
		$http    = ( new FakeRequester() )
			->answer(
				200,
				array(
					'access_token' => 'THQShort',
					'user_id'      => 17841405793187218,
				)
			)
			->answer(
				200,
				array(
					'access_token' => self::TOKEN,
					'expires_in'   => 5183944,
				)
			)
			->answer(
				200,
				array(
					'id'       => '17841405793187218',
					'username' => 'example',
				)
			);
		$adapter = self::adapter( $http );

		$url = $adapter->authorize_url( $request );
		$this->assertStringStartsWith( 'https://threads.com/oauth/authorize?', $url );
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$this->assertSame( '990602627938098', $query['client_id'] );
		$this->assertSame( $request->redirect_uri, $query['redirect_uri'] );
		$this->assertSame( 'threads_basic,threads_content_publish,threads_delete', $query['scope'] );
		$this->assertSame( 'state.nonce', $query['state'] );
		$this->assertStringNotContainsString( self::SECRET, $url );

		$connected = $adapter->complete( $request );
		$this->assertSame( 'POST https://graph.threads.com/oauth/access_token', $http->line( 0 ) );
		$this->assertSame(
			array(
				'client_id'     => '990602627938098',
				'client_secret' => self::SECRET,
				'grant_type'    => 'authorization_code',
				'redirect_uri'  => $request->redirect_uri,
				'code'          => 'THE-CODE',
			),
			$http->form( 0 )
		);
		$this->assertSame( 'GET https://graph.threads.com/access_token?grant_type=th_exchange_token&client_secret=' . self::SECRET . '&access_token=THQShort', $http->line( 1 ) );
		$this->assertSame( 'GET ' . self::API . 'me?fields=id%2Cusername&access_token=' . self::TOKEN, $http->line( 2 ) );

		$this->assertCount( 1, $connected );
		$this->assertSame( '17841405793187218', $connected[0]->remote_id );
		$this->assertSame( '@example', $connected[0]->remote_name );
		$this->assertSame( self::TOKEN, $connected[0]->credentials['access_token'] );
		$this->assertEqualsWithDelta( time(), (int) $connected[0]->credentials['refreshed_at'], 5 );
		$this->assertEqualsWithDelta( time() + 5183944, $connected[0]->expires_at, 5 );
	}

	/**
	 * Rule: a refused code is explained in Threads' own words without the app secret, and nothing connects without an app.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_refusals_are_explained(): void {
		$request = new ConnectRequest( array( 'code' => 'USED' ), 'https://example.org/cb', 'state', 'verifier' );
		$http    = ( new FakeRequester() )->answer(
			400,
			array(
				'error_type'    => 'OAuthException',
				'code'          => 400,
				'error_message' => 'Matching code was not found or was already used ' . self::SECRET,
			)
		);
		try {
			self::adapter( $http )->complete( $request );
			$this->fail( 'A refused code was accepted.' );
		} catch ( ConnectException $e ) {
			$this->assertStringContainsString( 'Matching code was not found', $e->getMessage() );
			$this->assertStringNotContainsString( self::SECRET, $e->getMessage() );
		}

		Plugin::instance()->app_credentials()->forget( ThreadsAdapter::APP );
		$this->expectException( ConnectException::class );
		self::adapter( new FakeRequester() )->complete( $request );
	}

	/**
	 * Rule: a text post carries its link as the preview card and is published as soon as its container is ready.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_a_text_post_with_a_link(): void {
		$http   = ( new FakeRequester() )
			->answer( 200, array( 'id' => '9001' ) )
			->answer( 200, array( 'status' => 'FINISHED' ) )
			->answer( 200, array( 'id' => '18000000000000001' ) )
			->answer( 200, array( 'permalink' => 'https://www.threads.com/@example/post/ABC' ) );
		$result = self::adapter( $http )->publish( new Content( 'Hello', 'https://example.org/post/' ), $this->connection( 'threads', '1784', self::credentials() ) );

		$this->assertTrue( $result->is_done() );
		$this->assertSame( '18000000000000001', $result->remote_id );
		$this->assertSame( 'https://www.threads.com/@example/post/ABC', $result->remote_url );
		$this->assertSame( 'POST ' . self::API . '1784/threads', $http->line( 0 ) );
		$this->assertSame(
			array(
				'media_type'      => 'TEXT',
				'text'            => 'Hello',
				'link_attachment' => 'https://example.org/post/',
				'access_token'    => self::TOKEN,
			),
			$http->form( 0 )
		);
		$this->assertSame( array(), $http->requests[0]['headers'], 'Threads documents the token as a parameter only.' );
		$this->assertSame( 'GET ' . self::API . '9001?fields=status%2Cerror_message&access_token=' . self::TOKEN, $http->line( 1 ) );
		$this->assertSame( 'POST ' . self::API . '1784/threads_publish', $http->line( 2 ) );
		$this->assertSame( '9001', $http->form( 2 )['creation_id'] ?? null );
		$this->assertCount( 4, $http->requests, 'A fresh token is not renewed.' );
	}

	/**
	 * Rule: a token more than a week old is renewed before use and the new token and expiry are saved; a renewal that fails does not stop the post.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_an_old_token_is_renewed_before_use(): void {
		$http   = ( new FakeRequester() )
			->answer(
				200,
				array(
					'access_token' => 'THQRenewedTokenRenewedToken',
					'expires_in'   => 5183944,
				)
			)
			->answer( 200, array( 'id' => '9001' ) )
			->answer( 200, array( 'status' => 'IN_PROGRESS' ) );
		$result = self::adapter( $http )->publish( new Content( 'Hello' ), $this->connection( 'threads', '1784', self::credentials( 8 ) ) );

		$this->assertTrue( $result->is_pending() );
		$this->assertSame( 'GET https://graph.threads.com/refresh_access_token?grant_type=th_refresh_token&access_token=' . self::TOKEN, $http->line( 0 ) );
		$this->assertSame( 'THQRenewedTokenRenewedToken', $http->form( 1 )['access_token'] ?? null );
		$this->assertCount( 1, $this->saved );
		$this->assertSame( 'THQRenewedTokenRenewedToken', $this->saved[0]['credentials']['access_token'] );
		$this->assertEqualsWithDelta( time(), (int) $this->saved[0]['credentials']['refreshed_at'], 5 );
		$this->assertEqualsWithDelta( time() + 5183944, $this->saved[0]['expires_at'], 5 );

		$this->saved = array();
		$http        = ( new FakeRequester() )->answer( 500, 'Oops' )->answer( 200, array( 'id' => '1784' ) );
		$this->assertTrue( self::adapter( $http )->check_health( $this->connection( 'threads', '1784', self::credentials( 30 ) ) )->is_ok() );
		$this->assertSame( array(), $this->saved );
		$this->assertStringContainsString( 'access_token=' . self::TOKEN, $http->line( 1 ) );
	}

	/**
	 * Rule: the health check reads how much of the daily post and delete limits is used; a limit that cannot be read does not fail the check.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_the_health_check_reads_the_quota(): void {
		$connection = $this->connection( 'threads', '1784', self::credentials() );
		$http       = ( new FakeRequester() )->answer( 200, array( 'id' => '1784' ) )->answer(
			200,
			array(
				'data' => array(
					array(
						'quota_usage'        => 4,
						'config'             => array( 'quota_total' => 250 ),
						'delete_quota_usage' => 99,
						'delete_config'      => array( 'quota_total' => 100 ),
					),
				),
			)
		);

		$result = self::adapter( $http )->check_health( $connection );

		$this->assertStringContainsString( '/1784/threads_publishing_limit?', $http->line( 1 ) );
		$this->assertSame(
			array(
				'quota' => array(
					'posts_used'    => 4,
					'posts_total'   => 250,
					'deletes_used'  => 99,
					'deletes_total' => 100,
				),
			),
			$result->data
		);

		$http = ( new FakeRequester() )->answer( 200, array( 'id' => '1784' ) )->answer( 500, 'Oops' );
		$none = self::adapter( $http )->check_health( $connection );
		$this->assertTrue( $none->is_ok() );
		$this->assertSame( array(), $none->data );
	}

	/**
	 * Rule: media is given as public URLs with alt text; several items become a carousel, continued by a later poll.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_media_posts_and_carousels(): void {
		$connection = $this->connection( 'threads', '1784', self::credentials() );
		$image      = $this->media( 'image/png', 'A cat' );
		$video      = $this->media( 'video/mp4', '' );
		$http       = ( new FakeRequester() )
			->answer( 200, array( 'id' => '9001' ) )
			->answer( 200, array( 'status' => 'IN_PROGRESS' ) )
			->answer( 200, array( 'id' => '9002' ) )
			->answer( 200, array( 'id' => '9003' ) )
			->answer( 200, array( 'status' => 'FINISHED' ) )
			->answer( 200, array( 'status' => 'FINISHED' ) )
			->answer( 200, array( 'id' => '9100' ) )
			->answer(
				200,
				array(
					'status'        => 'ERROR',
					'error_message' => 'FAILED_DOWNLOADING_VIDEO',
				)
			);
		$adapter    = self::adapter( $http );

		$single = $adapter->publish( new Content( 'Look', 'https://example.org/post/', array( $image ) ), $connection );
		$this->assertTrue( $single->is_pending() );
		$this->assertSame(
			array(
				'media_type'   => 'IMAGE',
				'image_url'    => $image->url,
				'alt_text'     => 'A cat',
				'text'         => "Look\n\nhttps://example.org/post/",
				'access_token' => self::TOKEN,
			),
			$http->form( 0 )
		);

		$failure = $adapter->publish( new Content( 'Both', '', array( $image, $video ) ), $connection )->failure;
		$this->assertSame( 'VIDEO', $http->form( 3 )['media_type'] ?? null );
		$this->assertSame( 'true', $http->form( 3 )['is_carousel_item'] ?? null );
		$this->assertSame( 'CAROUSEL', $http->form( 6 )['media_type'] ?? null );
		$this->assertSame( '9002,9003', $http->form( 6 )['children'] ?? null );
		$this->assertSame( 'Both', $http->form( 6 )['text'] ?? null );
		$this->assertNotNull( $failure );
		$this->assertStringContainsString( 'FAILED_DOWNLOADING_VIDEO', $failure->message );
	}

	/**
	 * Rule: Threads cannot edit; it deletes by post ID, and validation applies its limits: 500 characters with emoji counted as bytes, JPEG and PNG, up to 20 items.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_limits_edit_and_delete(): void {
		$connection = $this->connection( 'threads', '1784', self::credentials() );
		$http       = ( new FakeRequester() )->answer( 200, array( 'success' => true ) );
		$adapter    = self::adapter( $http );

		$this->assertNotNull( $adapter->edit( self::remote_target( '18000000000000001' ), new Content( 'x' ), $connection )->failure );
		$this->assertTrue( $adapter->delete( self::remote_target( '18000000000000001' ), $connection )->is_ok() );
		$this->assertSame( 'DELETE ' . self::API . '18000000000000001?access_token=' . self::TOKEN, $http->line( 0 ) );
		$this->assertNotNull( $adapter->delete( self::remote_target( 'abc' ), $connection )->failure );
		$this->assertCount( 1, $http->requests );

		$this->assertSame( array(), $adapter->validate( new Content( str_repeat( 'a', 500 ), 'https://example.org/a-link-in-the-card' ) ) );
		$this->assertCount( 1, $adapter->validate( new Content( str_repeat( 'a', 501 ) ) ) );
		$this->assertCount( 1, $adapter->validate( new Content( str_repeat( 'a', 497 ) . '😀' ) ), 'An emoji counts as its four bytes.' );
		$this->assertCount( 1, $adapter->validate( new Content( str_repeat( 'a', 490 ), 'https://example.org/long', array( $this->media() ) ) ), 'With media the link is part of the text.' );
		$this->assertSame( array(), $adapter->validate( new Content( 'PNG', '', array( $this->media( 'image/png' ), $this->media( 'video/mp4' ) ) ) ) );
		$this->assertCount( 1, $adapter->validate( new Content( 'GIF', '', array( $this->media( 'image/gif' ) ) ) ) );
		$this->assertSame( 'threads', $adapter->slug() );
		$this->assertSame( 'threads', $adapter->auth()->app() );
		$this->assertSame( 'oauth2', $adapter->auth()->type() );
	}

	/**
	 * Threat 22 and finding 9 of the second review: a token lifetime too large for PHP to add to the time is capped at ten years, at login and at renewal. As a float it ended the login, or the send that renewed the token, in a PHP error.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_a_token_lifetime_too_large_to_count_with_is_capped(): void {
		foreach ( array( PHP_INT_MAX, 1.0e30, '99999999999999999999', Graph::LIFE_MAX + 1 ) as $life ) {
			$fresh     = array(
				'access_token' => self::TOKEN,
				'expires_in'   => $life,
			);
			$http      = ( new FakeRequester() )
				->answer( 200, array( 'access_token' => 'THQShort' ) )
				->answer( 200, $fresh )
				->answer(
					200,
					array(
						'id'       => '17841405793187218',
						'username' => 'example',
					)
				);
			$connected = self::adapter( $http )->complete( new ConnectRequest( array( 'code' => 'THE-CODE' ), 'https://example.org/cb?action=x&platform=threads', 'state.nonce', 'verifier' ) );
			$this->assertCount( 1, $connected, (string) wp_json_encode( $life ) );
			$this->assertEqualsWithDelta( time() + Graph::LIFE_MAX, $connected[0]->expires_at, 5, (string) wp_json_encode( $life ) );

			$before = count( $this->saved );
			$http   = ( new FakeRequester() )->answer( 200, $fresh )->answer( 200, array( 'id' => '9001' ) )->answer( 200, array( 'status' => 'IN_PROGRESS' ) );
			$result = self::adapter( $http )->publish( new Content( 'Hello' ), $this->connection( 'threads', '1784', self::credentials( 8 ) ) );
			$this->assertTrue( $result->is_pending(), (string) wp_json_encode( $life ) );
			$this->assertCount( $before + 1, $this->saved, 'The renewed token is saved once.' );
			$renewed = $this->saved[ $before ] ?? null;
			$this->assertNotNull( $renewed );
			$this->assertEqualsWithDelta( time() + Graph::LIFE_MAX, $renewed['expires_at'], 5, (string) wp_json_encode( $life ) );
		}
	}
}
