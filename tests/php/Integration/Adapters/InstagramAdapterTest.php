<?php
/**
 * Integration tests for the Instagram adapter and the container flow.
 *
 * @package SocialDispatch\Tests
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Integration\Adapters;

use SocialDispatch\Adapters\ConnectException;
use SocialDispatch\Adapters\ConnectRequest;
use SocialDispatch\Adapters\Content;
use SocialDispatch\Adapters\Failure;
use SocialDispatch\Adapters\Meta\Graph;
use SocialDispatch\Adapters\Meta\InstagramAdapter;
use SocialDispatch\Adapters\Meta\MetaLogin;
use SocialDispatch\Crypto\Secret;
use SocialDispatch\Plugin;

/**
 * Protects the Instagram section of docs/PLATFORM-CAPABILITIES.md and the asynchronous publish steps of ARCHITECTURE.md section 5.
 *
 * @since 0.2.0
 * @covers \SocialDispatch\Adapters\Meta\InstagramAdapter
 * @covers \SocialDispatch\Adapters\Meta\ContainerFlow
 */
final class InstagramAdapterTest extends AdapterTestCase {

	/**
	 * A user token.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	private const TOKEN = 'EAALongUserTokenLongUserToken';

	/**
	 * Graph API base URL.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	private const API = 'https://graph.facebook.com/v27.0/';

	/**
	 * Builds the adapter on a scripted transport.
	 *
	 * @since 0.2.0
	 *
	 * @param FakeRequester $http The transport.
	 * @return InstagramAdapter The adapter.
	 */
	private static function adapter( FakeRequester $http ): InstagramAdapter {
		$graph = new Graph( $http, MetaLogin::BASE );
		return new InstagramAdapter( $graph, new MetaLogin( $graph, Plugin::instance()->app_credentials() ) );
	}

	/**
	 * Rule: each selected Page's linked Instagram account is connected with the long-lived user token and its expiry, because deleting needs a user token; Pages without one are skipped.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_connecting_keeps_the_user_token_and_its_expiry(): void {
		Plugin::instance()->app_credentials()->save( MetaLogin::APP, '1234567890', new Secret( 'meta-app-secret-0123456789abcdef' ) );
		$pages = array(
			'data' => array(
				array(
					'id'                         => '111',
					'name'                       => 'First Page',
					'access_token'               => 'EAAPageToken',
					'instagram_business_account' => array(
						'id'       => '17841400000000001',
						'username' => 'example',
					),
				),
				array(
					'id'           => '222',
					'name'         => 'No Instagram',
					'access_token' => 'EAAOtherPageToken',
				),
			),
		);
		$long  = array(
			'access_token' => self::TOKEN,
			'expires_in'   => 5000000,
		);
		$http  = ( new FakeRequester() )->answer( 200, array( 'access_token' => 'EAAShort' ) )->answer( 200, $long )->answer( 200, $pages );

		$adapter = self::adapter( $http );
		$this->assertStringContainsString( 'scope=instagram_basic%2Cinstagram_content_publish%2Cinstagram_manage_contents%2C', $adapter->authorize_url( new ConnectRequest( array(), 'https://example.org/cb', 'state', 'verifier' ) ) );
		$connected = $adapter->complete( new ConnectRequest( array( 'code' => 'CODE' ), 'https://example.org/cb', 'state', 'verifier' ) );

		$this->assertCount( 1, $connected );
		$this->assertSame( '17841400000000001', $connected[0]->remote_id );
		$this->assertSame( '@example', $connected[0]->remote_name );
		$this->assertSame( array( 'access_token' => self::TOKEN ), $connected[0]->credentials );
		$this->assertEqualsWithDelta( time() + 5000000, $connected[0]->expires_at, 5 );

		$http = ( new FakeRequester() )->answer( 200, array( 'access_token' => 'EAAShort' ) )->answer( 200, $long )->answer( 200, array( 'data' => array( $pages['data'][1] ) ) );
		try {
			self::adapter( $http )->complete( new ConnectRequest( array( 'code' => 'CODE' ), 'https://example.org/cb', 'state', 'verifier' ) );
			$this->fail( 'A Page without Instagram was connected.' );
		} catch ( ConnectException $e ) {
			$this->assertStringContainsString( 'Instagram professional account', $e->getMessage() );
		} finally {
			Plugin::instance()->app_credentials()->forget( MetaLogin::APP );
		}
	}

	/**
	 * Rule: an image is published in three steps (container, status, publish) with its caption and alt text, and the post's own link is read afterwards.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_an_image_that_is_ready_at_once_is_published(): void {
		$image  = $this->media( 'image/jpeg', 'A cat' );
		$http   = ( new FakeRequester() )
			->answer( 200, array( 'id' => '9001' ) )
			->answer( 200, array( 'status_code' => 'FINISHED' ) )
			->answer( 200, array( 'id' => '18000000000000001' ) )
			->answer( 200, array( 'permalink' => 'https://www.instagram.com/p/ABC123/' ) );
		$result = self::adapter( $http )->publish( new Content( 'Look', 'https://example.org/post/', array( $image ) ), $this->connection( 'instagram', '1784', array( 'access_token' => self::TOKEN ) ) );

		$this->assertTrue( $result->is_done() );
		$this->assertSame( '18000000000000001', $result->remote_id );
		$this->assertSame( 'https://www.instagram.com/p/ABC123/', $result->remote_url );
		$this->assertSame( 'POST ' . self::API . '1784/media', $http->line( 0 ) );
		$this->assertSame(
			array(
				'image_url' => $image->url,
				'alt_text'  => 'A cat',
				'caption'   => "Look\n\nhttps://example.org/post/",
			),
			$http->form( 0 )
		);
		$this->assertSame( 'GET ' . self::API . '9001?fields=status_code%2Cstatus', $http->line( 1 ) );
		$this->assertSame( 'POST ' . self::API . '1784/media_publish', $http->line( 2 ) );
		$this->assertSame( array( 'creation_id' => '9001' ), $http->form( 2 ) );
		$this->assertSame( 'GET ' . self::API . '18000000000000001?fields=permalink', $http->line( 3 ) );
	}

	/**
	 * Rule: while Instagram is still fetching the media the post stays pending with its container remembered, and a later poll publishes it; a video alone goes out as a Reel without alt text.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_a_reel_waits_until_it_is_processed(): void {
		$connection = $this->connection( 'instagram', '1784', array( 'access_token' => self::TOKEN ) );
		$video      = $this->media( 'video/mp4', 'Ignored' );
		$http       = ( new FakeRequester() )
			->answer( 200, array( 'id' => '9001' ) )
			->answer( 200, array( 'status_code' => 'IN_PROGRESS' ) )
			->answer( 200, array( 'status_code' => 'IN_PROGRESS' ) )
			->answer( 200, array( 'status_code' => 'FINISHED' ) )
			->answer( 200, array( 'id' => '18000000000000001' ) )
			->answer( 400, array( 'error' => array( 'code' => 100 ) ) );
		$adapter    = self::adapter( $http );

		$started = $adapter->publish( new Content( 'Watch', '', array( $video ) ), $connection );
		$this->assertTrue( $started->is_pending() );
		$this->assertSame( array( 'container' => '9001' ), $started->remote_state );
		$this->assertSame( 30, $started->delay );
		$this->assertSame(
			array(
				'media_type' => 'REELS',
				'video_url'  => $video->url,
				'caption'    => 'Watch',
			),
			$http->form( 0 )
		);

		// SendJob stores the state next to its own markers.
		$target = self::remote_target( null, array( 'pending' => true ) + $started->remote_state );
		$this->assertTrue( $adapter->poll_status( $target, $connection )->is_pending() );
		$done = $adapter->poll_status( $target, $connection );
		$this->assertTrue( $done->is_done() );
		$this->assertSame( '18000000000000001', $done->remote_id );
		$this->assertSame( '', $done->remote_url, 'A post without a readable link is still a published post.' );
	}

	/**
	 * Rule: a carousel creates one container per item, waits until every item is ready, then joins them under a parent that carries the caption.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_a_carousel_is_joined_once_every_item_is_ready(): void {
		$connection = $this->connection( 'instagram', '1784', array( 'access_token' => self::TOKEN ) );
		$image      = $this->media( 'image/jpeg', '' );
		$video      = $this->media( 'video/mp4' );
		$http       = ( new FakeRequester() )
			->answer( 200, array( 'id' => '9001' ) )
			->answer( 200, array( 'id' => '9002' ) )
			->answer( 200, array( 'status_code' => 'FINISHED' ) )
			->answer( 200, array( 'status_code' => 'IN_PROGRESS' ) )
			->answer( 200, array( 'status_code' => 'FINISHED' ) )
			->answer( 200, array( 'status_code' => 'FINISHED' ) )
			->answer( 200, array( 'id' => '9100' ) )
			->answer( 200, array( 'status_code' => 'FINISHED' ) )
			->answer( 200, array( 'id' => '18000000000000001' ) )
			->answer( 200, array( 'permalink' => 'https://evil.example/p/ABC123/' ) );
		$adapter    = self::adapter( $http );

		$started = $adapter->publish( new Content( 'Both', '', array( $image, $video ) ), $connection );
		$this->assertTrue( $started->is_pending() );
		$this->assertSame(
			array(
				'children' => array( '9001', '9002' ),
				'parent'   => array( 'caption' => 'Both' ),
			),
			$started->remote_state
		);
		$this->assertSame(
			array(
				'image_url'        => $image->url,
				'is_carousel_item' => 'true',
			),
			$http->form( 0 )
		);
		$this->assertSame(
			array(
				'media_type'       => 'VIDEO',
				'video_url'        => $video->url,
				'is_carousel_item' => 'true',
			),
			$http->form( 1 )
		);

		$done = $adapter->poll_status( self::remote_target( null, $started->remote_state ), $connection );
		$this->assertTrue( $done->is_done() );
		$this->assertSame(
			array(
				'caption'    => 'Both',
				'media_type' => 'CAROUSEL',
				'children'   => '9001,9002',
			),
			$http->form( 6 )
		);
		$this->assertSame( array( 'creation_id' => '9100' ), $http->form( 8 ) );
		$this->assertSame( '', $done->remote_url, 'Only a link on instagram.com is stored.' );
	}

	/**
	 * Rule: a container that failed or expired ends the post with Instagram's reason; one that already went out is never published a second time (threat 22).
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_failed_expired_and_already_published_containers(): void {
		$connection = $this->connection( 'instagram', '1784', array( 'access_token' => self::TOKEN ) );
		$target     = self::remote_target( null, array( 'container' => '9001' ) );
		$http       = ( new FakeRequester() )
			->answer(
				200,
				array(
					'status_code' => 'ERROR',
					'status'      => 'Error: Media download has <b>failed</b>.',
				)
			)
			->answer( 200, array( 'status_code' => 'EXPIRED' ) )
			->answer( 200, array( 'status_code' => 'PUBLISHED' ) )
			->answer( 400, array( 'error' => array( 'code' => 190 ) ) )
			->fail();
		$adapter    = self::adapter( $http );

		$error = $adapter->poll_status( $target, $connection )->failure;
		$this->assertNotNull( $error );
		$this->assertSame( Failure::PERMANENT, $error->kind );
		$this->assertStringContainsString( 'Media download has failed', $error->message );

		$expired = $adapter->poll_status( $target, $connection )->failure;
		$this->assertNotNull( $expired );
		$this->assertSame( Failure::PERMANENT, $expired->kind );

		$published = $adapter->poll_status( $target, $connection )->failure;
		$this->assertNotNull( $published );
		$this->assertSame( Failure::PERMANENT, $published->kind );
		$this->assertStringContainsString( 'already published', $published->message );

		$auth = $adapter->poll_status( $target, $connection )->failure;
		$this->assertNotNull( $auth );
		$this->assertSame( Failure::AUTH, $auth->kind );

		$network = $adapter->poll_status( $target, $connection )->failure;
		$this->assertNotNull( $network );
		$this->assertSame( Failure::RETRYABLE, $network->kind, 'A poll that could not ask is tried again.' );
		$this->assertCount( 5, $http->requests, 'Nothing was published.' );

		$lost = $adapter->poll_status( self::remote_target( null, array( 'children' => array( '9001', 'x;y' ) ) ), $connection );
		$this->assertNotNull( $lost->failure, 'State that is not container IDs is not used.' );
	}

	/**
	 * Rule: Instagram cannot post text alone or edit; it deletes with the user token, and validation applies its limits: 2,200 characters, JPEG only, up to 20 items.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_limits_edit_and_delete(): void {
		$connection = $this->connection( 'instagram', '1784', array( 'access_token' => self::TOKEN ) );
		$http       = ( new FakeRequester() )->answer( 200, array( 'success' => true ) )->answer( 200, array( 'id' => '1784' ) );
		$adapter    = self::adapter( $http );

		$this->assertNotNull( $adapter->publish( new Content( 'Words only' ), $connection )->failure );
		$this->assertNotNull( $adapter->edit( self::remote_target( '18000000000000001' ), new Content( 'x' ), $connection )->failure );
		$this->assertSame( array(), $http->requests );

		$this->assertTrue( $adapter->delete( self::remote_target( '18000000000000001' ), $connection )->is_ok() );
		$this->assertSame( 'DELETE ' . self::API . '18000000000000001', $http->line( 0 ) );
		$this->assertSame( 'Bearer ' . self::TOKEN, $http->header( 0, 'Authorization' ) );
		$this->assertNotNull( $adapter->delete( self::remote_target( '1800/../me' ), $connection )->failure );
		$this->assertTrue( $adapter->check_health( $connection )->is_ok(), 'A quota that cannot be read does not fail the check.' );
		$this->assertCount( 3, $http->requests );
		$this->assertSame( 'GET ' . self::API . '1784/content_publishing_limit?fields=quota_usage%2Cconfig', $http->line( 2 ) );

		$http->answer( 200, array( 'id' => '1784' ) )->answer(
			200,
			array(
				'data' => array(
					array(
						'quota_usage' => 7,
						'config'      => array(
							'quota_total'    => 100,
							'quota_duration' => 86400,
						),
					),
				),
			)
		);
		$this->assertSame(
			array(
				'quota' => array(
					'posts_used'  => 7,
					'posts_total' => 100,
				),
			),
			$adapter->check_health( $connection )->data,
			'The health check reads how much of the daily publishing limit is used.'
		);

		$this->assertNotSame( array(), $adapter->validate( new Content( 'Words only' ) ) );
		$this->assertSame( array(), $adapter->validate( new Content( str_repeat( 'a', 2200 ), '', array( $this->media() ) ) ) );
		$this->assertCount( 1, $adapter->validate( new Content( str_repeat( 'a', 2190 ), 'https://example.org/long', array( $this->media() ) ) ), 'The link counts: it goes in the caption.' );
		$this->assertCount( 1, $adapter->validate( new Content( 'PNG', '', array( $this->media( 'image/png' ) ) ) ) );
		$this->assertSame( array(), $adapter->validate( new Content( 'Mixed', '', array( $this->media(), $this->media( 'video/mp4' ) ) ) ) );
		$this->assertCount( 1, $adapter->validate( new Content( 'Many', '', array_fill( 0, 21, $this->media() ) ) ) );
		$this->assertSame( 'instagram', $adapter->slug() );
		$this->assertSame( 'meta', $adapter->auth()->app() );
		$this->assertTrue( $adapter->capabilities()->async );
		$this->assertFalse( $adapter->capabilities()->can_edit );
	}
}
