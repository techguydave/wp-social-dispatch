<?php
/**
 * Integration tests for the Bluesky adapter.
 *
 * @package SocialDispatch\Tests
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Integration\Adapters;

use SocialDispatch\Adapters\Api;
use SocialDispatch\Adapters\Bluesky\BlueskyAdapter;
use SocialDispatch\Adapters\ConnectException;
use SocialDispatch\Adapters\ConnectRequest;
use SocialDispatch\Adapters\Content;
use SocialDispatch\Adapters\Data;
use SocialDispatch\Adapters\Failure;
use SocialDispatch\Adapters\Media;

/**
 * Protects the Bluesky section of docs/PLATFORM-CAPABILITIES.md and threat 15 (credentials stay out of messages).
 *
 * @since 0.2.0
 * @covers \SocialDispatch\Adapters\Bluesky\BlueskyAdapter
 */
final class BlueskyAdapterTest extends AdapterTestCase {

	/**
	 * The account's DID.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	private const DID = 'did:plc:abcdefghijklmnopqrstuvwx';

	/**
	 * An app password shaped like Bluesky's.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	private const PASSWORD = 'abcd-efgh-ijkl-mnop';

	/**
	 * Credentials of a connected account.
	 *
	 * @since 0.2.0
	 *
	 * @return array<string, string> Credentials.
	 */
	private static function credentials(): array {
		return array(
			'identifier'  => self::DID,
			'password'    => self::PASSWORD,
			'access_jwt'  => 'ACCESS-OLD',
			'refresh_jwt' => 'REFRESH-OLD',
		);
	}

	/**
	 * A session answer.
	 *
	 * @since 0.2.0
	 *
	 * @param string $suffix Marks which session this is.
	 * @return array<string, string> The body.
	 */
	private static function session( string $suffix ): array {
		return array(
			'did'        => self::DID,
			'handle'     => 'example.bsky.social',
			'accessJwt'  => 'ACCESS-' . $suffix,
			'refreshJwt' => 'REFRESH-' . $suffix,
		);
	}

	/**
	 * Rule: only a full handle and an app password are accepted; a main account password is refused before anything is sent.
	 *
	 * @since 0.2.0
	 *
	 * @dataProvider bad_input
	 *
	 * @param string $handle   The handle typed.
	 * @param string $password The password typed.
	 * @return void
	 */
	public function test_bad_input_is_refused_before_any_request( string $handle, string $password ): void {
		$http = new FakeRequester();
		try {
			( new BlueskyAdapter( $http ) )->complete(
				new ConnectRequest(
					array(
						'handle'       => $handle,
						'app_password' => $password,
					)
				)
			);
			$this->fail( 'The input was accepted.' );
		} catch ( ConnectException $e ) {
			$this->assertStringNotContainsString( $password, $e->getMessage() );
		}
		$this->assertSame( array(), $http->requests );
	}

	/**
	 * Input that must be refused.
	 *
	 * @since 0.2.0
	 *
	 * @return array<string, array{string, string}> Cases.
	 */
	public static function bad_input(): array {
		return array(
			'no domain'        => array( 'example', self::PASSWORD ),
			'email address'    => array( 'me@example.org', self::PASSWORD ),
			'url'              => array( 'https://bsky.app/profile/example.bsky.social', self::PASSWORD ),
			'main password'    => array( 'example.bsky.social', 'My-Real-Passw0rd!' ),
			'short password'   => array( 'example.bsky.social', 'wxyz-wxyz-wxyz' ),
			'password newline' => array( 'example.bsky.social', self::PASSWORD . "\nx" ),
		);
	}

	/**
	 * Rule: connecting signs in on bsky.social and stores the DID, the app password and both tokens as credentials.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_connecting_signs_in_and_stores_the_session(): void {
		$http      = ( new FakeRequester() )->answer( 200, self::session( 'NEW' ) );
		$connected = ( new BlueskyAdapter( $http ) )->complete(
			new ConnectRequest(
				array(
					'handle'       => '@Example.bsky.social',
					'app_password' => self::PASSWORD,
				)
			)
		);

		$this->assertSame( 'https://bsky.social/xrpc/com.atproto.server.createSession', $http->requests[0]['url'] );
		$this->assertSame(
			array(
				'identifier' => 'example.bsky.social',
				'password'   => self::PASSWORD,
			),
			$http->json( 0 )
		);
		$this->assertCount( 1, $connected );
		$this->assertSame( self::DID, $connected[0]->remote_id );
		$this->assertSame( 'example.bsky.social', $connected[0]->remote_name );
		$this->assertSame(
			array(
				'identifier'  => self::DID,
				'password'    => self::PASSWORD,
				'access_jwt'  => 'ACCESS-NEW',
				'refresh_jwt' => 'REFRESH-NEW',
			),
			$connected[0]->credentials
		);
	}

	/**
	 * Rule: a refused sign-in gives a message that helps and never repeats the password; an answer without a DID is not trusted.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_a_refused_sign_in_is_explained(): void {
		$input = new ConnectRequest(
			array(
				'handle'       => 'example.bsky.social',
				'app_password' => self::PASSWORD,
			)
		);
		$http  = ( new FakeRequester() )
			->answer(
				401,
				array(
					'error'   => 'AuthenticationRequired',
					'message' => 'Invalid identifier or password',
				)
			)
			->answer( 200, array( 'accessJwt' => 'x' ) );
		try {
			( new BlueskyAdapter( $http ) )->complete( $input );
			$this->fail( 'A refused sign-in was accepted.' );
		} catch ( ConnectException $e ) {
			$this->assertStringContainsString( 'app password', $e->getMessage() );
			$this->assertStringNotContainsString( self::PASSWORD, $e->getMessage() );
		}
		$this->expectException( ConnectException::class );
		( new BlueskyAdapter( $http ) )->complete( $input );
	}

	/**
	 * Rule: a text post with a link carries the link as a card, marks hashtags, names its language and returns the post's URI and public link.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_a_text_post_gets_a_link_card(): void {
		$http   = ( new FakeRequester() )->answer(
			200,
			array(
				'uri' => 'at://' . self::DID . '/app.bsky.feed.post/3kabc234',
				'cid' => 'bafy',
			)
		);
		$result = ( new BlueskyAdapter( $http ) )->publish(
			new Content( 'Big #news today', 'https://example.org/post/', array(), array(), 'The title', 'The summary', 'en-GB' ),
			$this->connection( 'bluesky', self::DID, self::credentials() )
		);

		$this->assertTrue( $result->is_done() );
		$this->assertSame( 'at://' . self::DID . '/app.bsky.feed.post/3kabc234', $result->remote_id );
		$this->assertSame( 'https://bsky.app/profile/' . self::DID . '/post/3kabc234', $result->remote_url );
		$this->assertSame( 'https://bsky.social/xrpc/com.atproto.repo.createRecord', $http->requests[0]['url'] );
		$this->assertSame( 'Bearer ACCESS-OLD', $http->requests[0]['headers']['Authorization'] );

		$this->assertSame( self::DID, $http->dig( 0, 'repo' ) );
		$this->assertSame( 'app.bsky.feed.post', $http->dig( 0, 'collection' ) );
		$this->assertSame( 'Big #news today', $http->dig( 0, 'record', 'text' ), 'The link is in the card, not repeated in the text.' );
		$this->assertSame( array( 'en-GB' ), $http->dig( 0, 'record', 'langs' ) );
		$this->assertMatchesRegularExpression( '/\A\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.000Z\z/', Data::str( Data::arr( $http->json( 0 ), 'record' ), 'createdAt' ) );
		$this->assertSame( 'news', $http->dig( 0, 'record', 'facets', 0, 'features', 0, 'tag' ) );
		$this->assertSame(
			array(
				'$type'    => 'app.bsky.embed.external',
				'external' => array(
					'uri'         => 'https://example.org/post/',
					'title'       => 'The title',
					'description' => 'The summary',
				),
			),
			$http->dig( 0, 'record', 'embed' )
		);
	}

	/**
	 * Rule: a link to a page that is not a WordPress item gets its card title from the page's own Open Graph tags, and still works when the page cannot be read.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_card_details_are_read_from_the_page(): void {
		$uri        = array( 'uri' => 'at://' . self::DID . '/app.bsky.feed.post/3kabc234' );
		$http       = ( new FakeRequester() )->answer( 200, $uri )->answer( 200, $uri );
		$web        = ( new FakeRequester() )
			->answer( 200, '<html><head><meta property="og:title" content="Tea &amp; <b>cake</b>"><meta content="A summary" property="og:description"></head></html>', array( 'content-type' => 'text/html; charset=UTF-8' ) )
			->fail();
		$adapter    = new BlueskyAdapter( $http, $web );
		$connection = $this->connection( 'bluesky', self::DID, self::credentials() );

		$this->assertTrue( $adapter->publish( new Content( 'Look', 'https://example.org/page' ), $connection )->is_done() );
		$this->assertSame( 'https://example.org/page', $web->requests[0]['url'] );
		$this->assertSame( 'Tea & cake', $http->dig( 0, 'record', 'embed', 'external', 'title' ) );
		$this->assertSame( 'A summary', $http->dig( 0, 'record', 'embed', 'external', 'description' ) );

		$this->assertTrue( $adapter->publish( new Content( 'Look', 'https://example.org/page' ), $connection )->is_done() );
		$this->assertSame( 'example.org', $http->dig( 1, 'record', 'embed', 'external', 'title' ) );
		$this->assertSame( '', $http->dig( 1, 'record', 'embed', 'external', 'description' ) );
	}

	/**
	 * Rule: images are uploaded as blobs first and attached with alt text and size; the link then goes in the text and is marked as a link.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_images_are_uploaded_then_attached(): void {
		$blob   = array(
			'$type'    => 'blob',
			'ref'      => array( '$link' => 'bafkrei' ),
			'mimeType' => 'image/png',
			'size'     => 14,
		);
		$http   = ( new FakeRequester() )
			->answer( 200, array( 'blob' => $blob ) )
			->answer( 200, array( 'uri' => 'at://' . self::DID . '/app.bsky.feed.post/3kabc234' ) );
		$result = ( new BlueskyAdapter( $http ) )->publish(
			new Content( 'Look', 'https://example.org/post/', array( $this->media( 'image/png', 'A cat on a mat' ) ) ),
			$this->connection( 'bluesky', self::DID, self::credentials() )
		);

		$this->assertTrue( $result->is_done() );
		$this->assertSame( 'https://bsky.social/xrpc/com.atproto.repo.uploadBlob', $http->requests[0]['url'] );
		$this->assertSame( 'image/png', $http->requests[0]['headers']['Content-Type'] );
		$this->assertSame( 'FILE-BYTES-png', $http->body( 0 ) );
		$this->assertTrue( $http->requests[0]['upload'] );

		$this->assertSame( "Look\n\nhttps://example.org/post/", $http->dig( 1, 'record', 'text' ) );
		$this->assertSame( 'https://example.org/post/', $http->dig( 1, 'record', 'facets', 0, 'features', 0, 'uri' ) );
		$this->assertSame( 'app.bsky.embed.images', $http->dig( 1, 'record', 'embed', '$type' ) );
		$this->assertSame(
			array(
				'alt'         => 'A cat on a mat',
				'image'       => $blob,
				'aspectRatio' => array(
					'width'  => 1200,
					'height' => 800,
				),
			),
			$http->dig( 1, 'record', 'embed', 'images', 0 )
		);
	}

	/**
	 * Rule: an expired session is renewed once with the refresh token and the request repeated; the new tokens are saved.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_an_expired_session_is_renewed_once(): void {
		$http   = ( new FakeRequester() )
			->answer( 400, array( 'error' => 'ExpiredToken' ) )
			->answer( 200, self::session( 'NEW' ) )
			->answer( 200, array( 'uri' => 'at://' . self::DID . '/app.bsky.feed.post/3kabc234' ) );
		$result = ( new BlueskyAdapter( $http ) )->publish( new Content( 'Hello' ), $this->connection( 'bluesky', self::DID, self::credentials() ) );

		$this->assertTrue( $result->is_done() );
		$this->assertSame( 'https://bsky.social/xrpc/com.atproto.server.refreshSession', $http->requests[1]['url'] );
		$this->assertSame( 'Bearer REFRESH-OLD', $http->requests[1]['headers']['Authorization'] );
		$this->assertSame( 'Bearer ACCESS-NEW', $http->requests[2]['headers']['Authorization'] );
		$this->assertCount( 1, $this->saved );
		$this->assertSame( 'ACCESS-NEW', $this->saved[0]['credentials']['access_jwt'] );
		$this->assertSame( 'REFRESH-NEW', $this->saved[0]['credentials']['refresh_jwt'] );
		$this->assertSame( self::PASSWORD, $this->saved[0]['credentials']['password'] );
	}

	/**
	 * Rule: when the refresh token has expired too, the app password signs in again; when that is refused the account needs reconnecting, and a request is never repeated more than once.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_a_dead_refresh_token_falls_back_to_the_app_password(): void {
		$expired = array( 'error' => 'ExpiredToken' );
		$http    = ( new FakeRequester() )
			->answer( 401, $expired )
			->answer( 400, $expired )
			->answer( 200, self::session( 'LOGIN' ) )
			->answer( 200, array() );
		$adapter = new BlueskyAdapter( $http );

		$this->assertTrue( $adapter->check_health( $this->connection( 'bluesky', self::DID, self::credentials() ) )->is_ok() );
		$this->assertSame( 'https://bsky.social/xrpc/com.atproto.server.createSession', $http->requests[2]['url'] );
		$this->assertSame( self::DID, $http->dig( 2, 'identifier' ) );
		$this->assertSame( 'GET', $http->requests[3]['method'] );
		$this->assertSame( 'Bearer ACCESS-LOGIN', $http->requests[3]['headers']['Authorization'] );

		$this->saved = array();
		$http        = ( new FakeRequester() )
			->answer( 401, $expired )
			->answer( 401, $expired )
			->answer( 401, array( 'error' => 'AuthenticationRequired' ) );
		$failure     = ( new BlueskyAdapter( $http ) )->publish( new Content( 'Hello' ), $this->connection( 'bluesky', self::DID, self::credentials() ) )->failure;
		$this->assertNotNull( $failure );
		$this->assertSame( Failure::AUTH, $failure->kind );
		$this->assertSame( array(), $this->saved );

		$http    = ( new FakeRequester() )
			->answer( 401, $expired )
			->answer( 200, self::session( 'NEW' ) )
			->answer( 401, $expired );
		$failure = ( new BlueskyAdapter( $http ) )->publish( new Content( 'Hello' ), $this->connection( 'bluesky', self::DID, self::credentials() ) )->failure;
		$this->assertNotNull( $failure );
		$this->assertSame( Failure::AUTH, $failure->kind );
		$this->assertCount( 3, $http->requests, 'One renewal, one repeat, then stop.' );
	}

	/**
	 * Rule: failures are classified: a rate limit waits until Bluesky's reset time, a 5xx and a network error are retried, an invalid record is permanent, and a URI in another account's repository is not trusted (threat 22).
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_failures_are_classified(): void {
		$connection = $this->connection( 'bluesky', self::DID, self::credentials() );
		$content    = new Content( 'Hello' );
		$http       = ( new FakeRequester() )
			->answer( 429, array( 'error' => 'RateLimitExceeded' ), array( 'ratelimit-reset' => (string) ( time() + 120 ) ) )
			->answer( 503, 'Unavailable' )
			->fail()
			->answer(
				400,
				array(
					'error'   => 'InvalidRequest',
					'message' => 'Invalid <i>record</i> for ACCESS-OLD',
				)
			)
			->answer( 200, array( 'uri' => 'at://did:plc:someoneelse/app.bsky.feed.post/3kabc234' ) );
		$adapter    = new BlueskyAdapter( $http );

		$limited = $adapter->publish( $content, $connection )->failure;
		$this->assertNotNull( $limited );
		$this->assertSame( Failure::RETRYABLE, $limited->kind );
		$this->assertGreaterThanOrEqual( 118, $limited->retry_after );
		$this->assertLessThanOrEqual( 120, $limited->retry_after );

		$server = $adapter->publish( $content, $connection )->failure;
		$this->assertNotNull( $server );
		$this->assertSame( Failure::RETRYABLE, $server->kind );

		$network = $adapter->publish( $content, $connection )->failure;
		$this->assertNotNull( $network );
		$this->assertSame( Failure::RETRYABLE, $network->kind );

		$invalid = $adapter->publish( $content, $connection )->failure;
		$this->assertNotNull( $invalid );
		$this->assertSame( Failure::PERMANENT, $invalid->kind );
		$this->assertStringContainsString( 'Invalid record', $invalid->message );
		$this->assertStringNotContainsString( 'ACCESS-OLD', $invalid->message, 'A token in platform text is scrubbed (threat 15).' );

		$this->assertNotNull( $adapter->publish( $content, $connection )->failure );
	}

	/**
	 * Rule: a failed image upload stops the post before anything is published.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_a_failed_upload_publishes_nothing(): void {
		$http    = ( new FakeRequester() )->answer( 400, array( 'error' => 'BlobTooLarge' ) );
		$failure = ( new BlueskyAdapter( $http ) )->publish(
			new Content( 'Look', '', array( $this->media() ) ),
			$this->connection( 'bluesky', self::DID, self::credentials() )
		)->failure;

		$this->assertNotNull( $failure );
		$this->assertSame( Failure::PERMANENT, $failure->kind );
		$this->assertCount( 1, $http->requests );
	}

	/**
	 * Rule: deleting removes this account's own record only; a URI from anywhere else is refused without a request, and posts cannot be edited.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_delete_and_edit(): void {
		$connection = $this->connection( 'bluesky', self::DID, self::credentials() );
		$http       = ( new FakeRequester() )->answer( 200, array() );
		$adapter    = new BlueskyAdapter( $http );

		$this->assertTrue( $adapter->delete( self::remote_target( 'at://' . self::DID . '/app.bsky.feed.post/3kabc234' ), $connection )->is_ok() );
		$this->assertSame( 'https://bsky.social/xrpc/com.atproto.repo.deleteRecord', $http->requests[0]['url'] );
		$this->assertSame(
			array(
				'repo'       => self::DID,
				'collection' => 'app.bsky.feed.post',
				'rkey'       => '3kabc234',
			),
			$http->json( 0 )
		);

		foreach ( array( 'at://did:plc:someoneelse/app.bsky.feed.post/3kabc234', 'at://' . self::DID . '/app.bsky.actor.profile/self', 'at://' . self::DID . '/app.bsky.feed.post/../x', null ) as $uri ) {
			$this->assertNotNull( $adapter->delete( self::remote_target( $uri ), $connection )->failure );
		}
		$this->assertCount( 1, $http->requests );

		$this->assertFalse( $adapter->capabilities()->can_edit );
		$this->assertNotNull( $adapter->edit( self::remote_target( 'x' ), new Content( 'New' ), $connection )->failure );
		$this->assertNotNull( $adapter->poll_status( self::remote_target( null ), $connection )->failure );
	}

	/**
	 * A getSession answer of an account with a verified address, hosted on a named server.
	 *
	 * @since 0.2.0
	 *
	 * @param bool $confirmed Whether the email address is verified.
	 * @return array<string, mixed> The body.
	 */
	private static function hosted( bool $confirmed = true ): array {
		return array(
			'did'            => self::DID,
			'emailConfirmed' => $confirmed,
			'didDoc'         => array(
				'service' => array(
					array(
						'id'              => '#atproto_pds',
						'type'            => 'AtprotoPersonalDataServer',
						'serviceEndpoint' => 'https://morel.us-east.host.bsky.network',
					),
				),
			),
		);
	}

	/**
	 * Rule: a video goes to Bluesky's video service with a short-lived upload-only token, and the post is created only once the video is processed; the token never reaches the stored state.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_a_video_is_uploaded_then_posted_once_processed(): void {
		$blob       = array(
			'$type'    => 'blob',
			'ref'      => array( '$link' => 'bafkreivideo' ),
			'mimeType' => 'video/mp4',
			'size'     => 14,
		);
		$grant      = str_repeat( 'G', 40 );
		$http       = ( new FakeRequester() )
			->answer( 200, self::hosted() )
			->answer( 200, array( 'token' => $grant ) )
			->answer(
				200,
				array(
					'jobId' => 'job-123',
					'did'   => self::DID,
					'state' => 'JOB_STATE_CREATED',
				)
			);
		$adapter    = new BlueskyAdapter( $http );
		$connection = $this->connection( 'bluesky', self::DID, self::credentials() );
		$video      = $this->media( 'video/mp4', 'A cat running' );

		$result = $adapter->publish( new Content( 'Watch this', 'https://example.org/post/', array( $video ) ), $connection );

		$this->assertTrue( $result->is_pending(), 'No post exists until the video is ready.' );
		$this->assertCount( 3, $http->requests );
		$this->assertSame( 'https://bsky.social/xrpc/com.atproto.server.getSession', $http->requests[0]['url'] );
		$this->assertStringStartsWith( 'https://bsky.social/xrpc/com.atproto.server.getServiceAuth?aud=did%3Aweb%3Amorel.us-east.host.bsky.network&lxm=com.atproto.repo.uploadBlob&exp=', $http->requests[1]['url'] );
		$this->assertSame( 'POST https://video.bsky.app/xrpc/app.bsky.video.uploadVideo?did=' . rawurlencode( self::DID ) . '&name=' . basename( $video->path ), $http->line( 2 ) );
		$this->assertSame( 'Bearer ' . $grant, $http->header( 2, 'Authorization' ), 'The upload uses the one-purpose token, not the session.' );
		$this->assertSame( 'video/mp4', $http->header( 2, 'Content-Type' ) );
		$this->assertSame( 'FILE-BYTES-mp4', $http->body( 2 ) );
		$this->assertSame( 'job-123', Data::str( $result->remote_state, 'bsky_video', 'job' ) );
		$stored = wp_json_encode( $result->remote_state );
		$this->assertIsString( $stored );
		$this->assertStringNotContainsString( $grant, $stored, 'Threat 15: the upload token is not kept.' );
		$this->assertStringNotContainsString( 'ACCESS-OLD', $stored );

		$target = self::remote_target( null, $result->remote_state );
		$http->answer(
			200,
			array(
				'jobStatus' => array(
					'jobId'    => 'job-123',
					'state'    => 'JOB_STATE_ENCODING',
					'progress' => 40,
				),
			)
		);
		$waiting = $adapter->poll_status( $target, $connection );
		$this->assertTrue( $waiting->is_pending() );
		$this->assertSame( 'GET https://video.bsky.app/xrpc/app.bsky.video.getJobStatus?jobId=job-123', $http->line( 3 ) );
		$this->assertSame( '', $http->header( 3, 'Authorization' ), 'The status check carries no credentials.' );

		$http->answer(
			200,
			array(
				'jobStatus' => array(
					'jobId' => 'job-123',
					'state' => 'JOB_STATE_COMPLETED',
					'blob'  => $blob,
				),
			)
		)->answer(
			200,
			array(
				'uri' => 'at://' . self::DID . '/app.bsky.feed.post/3kvideo22',
				'cid' => 'bafy',
			)
		);
		$done = $adapter->poll_status( $target, $connection );

		$this->assertTrue( $done->is_done() );
		$this->assertSame( 'https://bsky.app/profile/' . self::DID . '/post/3kvideo22', $done->remote_url );
		$this->assertSame( 'https://bsky.social/xrpc/com.atproto.repo.createRecord', $http->requests[5]['url'] );
		$this->assertSame( "Watch this\n\nhttps://example.org/post/", $http->dig( 5, 'record', 'text' ), 'With a video the link goes in the text.' );
		$this->assertSame(
			array(
				'$type'       => 'app.bsky.embed.video',
				'video'       => $blob,
				'alt'         => 'A cat running',
				'aspectRatio' => array(
					'width'  => 1200,
					'height' => 800,
				),
			),
			$http->dig( 5, 'record', 'embed' )
		);
	}

	/**
	 * Rule: a video that cannot be posted says why and creates no post: an unverified address, an account whose server is not named, a refused upload token, and a video Bluesky could not process, whose reason is treated as untrusted text (threat 11).
	 *
	 * @since 0.2.0
	 * @since 2.4.0 Bluesky's reason is stripped of markup and cut short.
	 *
	 * @return void
	 */
	public function test_a_video_that_cannot_be_posted_is_explained(): void {
		$connection = $this->connection( 'bluesky', self::DID, self::credentials() );
		$content    = new Content( 'Watch', '', array( $this->media( 'video/mp4' ) ) );

		$http       = ( new FakeRequester() )->answer( 200, self::hosted( false ) );
		$unverified = ( new BlueskyAdapter( $http ) )->publish( $content, $connection )->failure;
		$this->assertNotNull( $unverified );
		$this->assertSame( Failure::PERMANENT, $unverified->kind );
		$this->assertStringContainsString( 'verified email', $unverified->message );
		$this->assertCount( 1, $http->requests, 'Nothing is uploaded for an account that cannot post video.' );

		$http    = ( new FakeRequester() )->answer( 200, array( 'did' => self::DID ) );
		$nowhere = ( new BlueskyAdapter( $http ) )->publish( $content, $connection )->failure;
		$this->assertNotNull( $nowhere );
		$this->assertCount( 1, $http->requests );

		$http    = ( new FakeRequester() )->answer( 200, self::hosted() )->answer( 400, array( 'error' => 'InvalidRequest' ) );
		$refused = ( new BlueskyAdapter( $http ) )->publish( $content, $connection )->failure;
		$this->assertNotNull( $refused );
		$this->assertCount( 2, $http->requests, 'Without an upload token the video is not sent.' );

		$http   = ( new FakeRequester() )->answer(
			200,
			array(
				'jobStatus' => array(
					'jobId'   => 'job-9',
					'state'   => 'JOB_STATE_FAILED',
					'message' => '<b onmouseover="x()">Video too long</b> ' . str_repeat( 'and more ', 60 ),
				),
			)
		);
		$state  = array(
			'bsky_video' => array(
				'job'    => 'job-9',
				'record' => array( 'text' => 'Watch' ),
			),
		);
		$failed = ( new BlueskyAdapter( $http ) )->poll_status( self::remote_target( null, $state ), $connection )->failure;
		$this->assertNotNull( $failed );
		$this->assertSame( Failure::PERMANENT, $failed->kind );
		$this->assertStringContainsString( 'Video too long', $failed->message );
		$this->assertStringNotContainsString( '<', $failed->message, 'Threat 11: Bluesky\'s words lose their markup, as every platform\'s do.' );
		$this->assertLessThan( 400, mb_strlen( $failed->message ), 'And are cut short.' );
		$this->assertCount( 1, $http->requests, 'No post is created for a video that failed.' );

		$bad = ( new BlueskyAdapter( $http ) )->poll_status( self::remote_target( null, array( 'bsky_video' => array( 'job' => 'job/../x' ) ) ), $connection );
		$this->assertNotNull( $bad->failure, 'State that is not a job ID is not used.' );
		$this->assertCount( 1, $http->requests );
	}

	/**
	 * Rule: validation applies Bluesky's limits: 300 graphemes, four images of at most 2,000,000 bytes, or one MP4 video of at most 50,000,000 bytes; the link only counts when it has to go in the text.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_validation_applies_blueskys_limits(): void {
		$adapter = new BlueskyAdapter( new FakeRequester() );
		$this->assertSame( array(), $adapter->validate( new Content( str_repeat( 'é', 300 ), 'https://example.org/a-long-link' ) ) );
		$this->assertCount( 1, $adapter->validate( new Content( str_repeat( 'a', 301 ) ) ) );
		$this->assertCount( 1, $adapter->validate( new Content( str_repeat( 'a', 290 ), 'https://example.org/a-long-link', array( $this->media() ) ) ), 'With images the link is part of the text.' );
		$this->assertSame( array(), $adapter->validate( new Content( 'Four', '', array_fill( 0, 4, $this->media() ) ) ) );
		$this->assertCount( 1, $adapter->validate( new Content( 'Five', '', array_fill( 0, 5, $this->media() ) ) ) );
		$this->assertCount( 1, $adapter->validate( new Content( 'Big', '', array( $this->media( 'image/jpeg', '', 2000001 ) ) ) ), 'An oversize image with no smaller size is refused.' );
		$this->assertSame( array(), $adapter->validate( new Content( 'Video', '', array( $this->media( 'video/mp4' ) ) ) ) );
		$this->assertNotSame( array(), $adapter->validate( new Content( 'Two videos', '', array( $this->media( 'video/mp4' ), $this->media( 'video/mp4' ) ) ) ) );
		$this->assertNotSame( array(), $adapter->validate( new Content( 'Big video', '', array( $this->media( 'video/mp4', '', 50000001 ) ) ) ) );
		$this->assertSame( 'bluesky', $adapter->slug() );
		$this->assertSame( 'form', $adapter->auth()->type() );
		$this->assertSame( array( 'handle', 'app_password' ), array_column( $adapter->auth()->fields(), 'name' ) );
	}

	/**
	 * Rule: an image over Bluesky's size limit is swapped for the largest WordPress size that fits, so a normal photo still posts.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_an_oversize_image_is_swapped_for_a_size_that_fits(): void {
		$big           = $this->media( 'image/jpeg', 'A cat', 5000000 );
		$attachment_id = self::factory()->attachment->create();
		$small         = dirname( $big->path ) . '/socdis-small-' . wp_generate_uuid4() . '.jpg';
		file_put_contents( $small, 'SMALL-BYTES' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a test's own temporary file.
		wp_update_attachment_metadata(
			$attachment_id,
			array(
				'sizes' => array(
					'large' => array(
						'file'      => basename( $small ),
						'width'     => 1024,
						'height'    => 683,
						'mime-type' => 'image/jpeg',
					),
					'gone'  => array(
						'file'   => 'missing.jpg',
						'width'  => 2048,
						'height' => 1366,
					),
				),
			)
		);
		$image = new Media( $attachment_id, $big->path, $big->url, $big->mime, $big->bytes, 4000, 2667, $big->alt );
		$http  = ( new FakeRequester() )
			->answer( 200, array( 'blob' => array( '$type' => 'blob' ) ) )
			->answer( 200, array( 'uri' => 'at://' . self::DID . '/app.bsky.feed.post/3kabc234' ) );

		$adapter = new BlueskyAdapter( $http );
		$content = new Content( 'Look', '', array( $image ) );
		$this->assertSame( array(), $adapter->validate( $content ) );
		$this->assertTrue( $adapter->publish( $content, $this->connection( 'bluesky', self::DID, self::credentials() ) )->is_done() );
		$this->assertSame( 'SMALL-BYTES', $http->body( 0 ) );
		$this->assertSame( 1024, $http->dig( 1, 'record', 'embed', 'images', 0, 'aspectRatio', 'width' ) );
		unlink( $small ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- a test's own temporary file.
	}

	/**
	 * Threat 22 and finding 9 of the second review: the wait until Bluesky's reset time is whole seconds within a week, whatever time it states.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_a_reset_time_too_large_to_count_with_is_capped(): void {
		$connection = $this->connection( 'bluesky', self::DID, self::credentials() );
		$expected   = array(
			'99999999999999999999'  => Api::WAIT_MAX,
			'1e30'                  => Api::WAIT_MAX,
			'-99999999999999999999' => 1,
			'0'                     => 1,
		);
		foreach ( $expected as $reset => $wait ) {
			$http    = ( new FakeRequester() )->answer( 429, array( 'error' => 'RateLimitExceeded' ), array( 'ratelimit-reset' => (string) $reset ) );
			$failure = ( new BlueskyAdapter( $http ) )->publish( new Content( 'Hello' ), $connection )->failure;
			$this->assertNotNull( $failure, (string) $reset );
			$this->assertSame( Failure::RETRYABLE, $failure->kind, (string) $reset );
			$this->assertSame( $wait, $failure->retry_after, (string) $reset );
		}
	}
}
