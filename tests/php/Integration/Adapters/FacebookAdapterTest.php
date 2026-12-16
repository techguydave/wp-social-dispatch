<?php
/**
 * Integration tests for the Facebook Pages adapter and Facebook Login.
 *
 * @package SocialDispatch\Tests
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Integration\Adapters;

use SocialDispatch\Adapters\Api;
use SocialDispatch\Adapters\ConnectException;
use SocialDispatch\Adapters\ConnectRequest;
use SocialDispatch\Adapters\Content;
use SocialDispatch\Adapters\Failure;
use SocialDispatch\Adapters\Meta\FacebookAdapter;
use SocialDispatch\Adapters\Meta\Graph;
use SocialDispatch\Adapters\Meta\MetaLogin;
use SocialDispatch\Crypto\Secret;
use SocialDispatch\Plugin;

/**
 * Protects the Facebook Pages section of docs/PLATFORM-CAPABILITIES.md, threat 15 (secrets stay out of URLs and messages) and threat 22 (answers are not trusted blindly).
 *
 * @since 0.2.0
 * @covers \SocialDispatch\Adapters\Meta\FacebookAdapter
 * @covers \SocialDispatch\Adapters\Meta\MetaLogin
 * @covers \SocialDispatch\Adapters\Meta\Graph
 */
final class FacebookAdapterTest extends AdapterTestCase {

	/**
	 * The app secret used in these tests.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	private const SECRET = 'meta-app-secret-0123456789abcdef';

	/**
	 * A Page token.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	private const TOKEN = 'EAAPageTokenPageTokenPageToken';

	/**
	 * Stores the Meta app.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		Plugin::instance()->app_credentials()->save( MetaLogin::APP, '1234567890', new Secret( self::SECRET ) );
	}

	/**
	 * Removes the Meta app.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function tear_down(): void {
		Plugin::instance()->app_credentials()->forget( MetaLogin::APP );
		parent::tear_down();
	}

	/**
	 * Builds the adapter on a scripted transport.
	 *
	 * @since 0.2.0
	 *
	 * @param FakeRequester $http The transport.
	 * @return FacebookAdapter The adapter.
	 */
	private static function adapter( FakeRequester $http ): FacebookAdapter {
		$graph = new Graph( $http, MetaLogin::BASE );
		return new FacebookAdapter( $graph, new MetaLogin( $graph, Plugin::instance()->app_credentials() ) );
	}

	/**
	 * A Meta error answer.
	 *
	 * @since 0.2.0
	 *
	 * @param int    $code    Error code.
	 * @param string $message Error message.
	 * @param int    $subcode Error subcode.
	 * @return array<string, array<string, mixed>> The body.
	 */
	private static function error( int $code, string $message = 'Nope', int $subcode = 0 ): array {
		return array(
			'error' => array(
				'message'       => $message,
				'type'          => 'OAuthException',
				'code'          => $code,
				'error_subcode' => $subcode,
			),
		);
	}

	/**
	 * Rule: the login dialog is Facebook's own, carries the single-use state and a PKCE challenge, asks only for the permissions posting needs, and never contains the app secret.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_the_login_url_carries_state_and_challenge(): void {
		$request = new ConnectRequest( array(), 'https://example.org/wp-admin/admin-post.php?action=socdis_oauth_callback&platform=facebook', 'state123.nonce456', str_repeat( 'v', 64 ) );
		$url     = self::adapter( new FakeRequester() )->authorize_url( $request );

		$this->assertStringStartsWith( 'https://www.facebook.com/v27.0/dialog/oauth?', $url );
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$this->assertSame( '1234567890', $query['client_id'] );
		$this->assertSame( $request->redirect_uri, $query['redirect_uri'] );
		$this->assertSame( 'state123.nonce456', $query['state'] );
		$this->assertSame( 'code', $query['response_type'] );
		$this->assertSame( $request->challenge(), $query['code_challenge'] );
		$this->assertSame( 'S256', $query['code_challenge_method'] );
		$this->assertSame( 'pages_show_list,pages_read_engagement,pages_manage_posts,business_management', $query['scope'] );
		$this->assertStringNotContainsString( self::SECRET, $url );
		$this->assertStringNotContainsString( str_repeat( 'v', 64 ), $url, 'The verifier never leaves the server before the exchange.' );

		Plugin::instance()->app_credentials()->forget( MetaLogin::APP );
		$this->expectException( ConnectException::class );
		self::adapter( new FakeRequester() )->authorize_url( $request );
	}

	/**
	 * Rule: the code is exchanged in a request body with the verifier and the same redirect URI, upgraded to a long-lived token, and each Page the user can post to becomes an account holding only its own Page token.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_connecting_stores_one_page_token_per_page(): void {
		$http      = ( new FakeRequester() )
			->answer( 200, array( 'access_token' => 'EAAShortUserToken' ) )
			->answer(
				200,
				array(
					'access_token' => 'EAALongUserToken',
					'expires_in'   => 5000000,
				)
			)
			->answer(
				200,
				array(
					'data'   => array(
						array(
							'id'           => '111',
							'name'         => 'First Page',
							'access_token' => self::TOKEN,
							'tasks'        => array( 'CREATE_CONTENT', 'MANAGE' ),
						),
						array(
							'id'           => '222',
							'name'         => 'Read only',
							'access_token' => 'EAAOtherPageToken',
							'tasks'        => array( 'ANALYZE' ),
						),
						array(
							'id'   => '333',
							'name' => 'No token',
						),
					),
					'paging' => array(
						'cursors' => array( 'after' => 'CURSOR' ),
						'next'    => 'https://graph.facebook.com/v27.0/me/accounts?after=CURSOR',
					),
				)
			)
			->answer(
				200,
				array(
					'data' => array(
						array(
							'id'           => '444',
							'name'         => 'Second Page',
							'access_token' => 'EAASecondPageToken',
						),
					),
				)
			);
		$request   = new ConnectRequest( array( 'code' => 'THE-CODE' ), 'https://example.org/cb', 'state', 'the-verifier' );
		$connected = self::adapter( $http )->complete( $request );

		$this->assertSame( 'POST https://graph.facebook.com/v27.0/oauth/access_token', $http->line( 0 ) );
		$this->assertSame(
			array(
				'client_id'     => '1234567890',
				'client_secret' => self::SECRET,
				'redirect_uri'  => 'https://example.org/cb',
				'code'          => 'THE-CODE',
				'code_verifier' => 'the-verifier',
			),
			$http->form( 0 )
		);
		$this->assertSame( 'fb_exchange_token', $http->form( 1 )['grant_type'] ?? null );
		$this->assertSame( 'EAAShortUserToken', $http->form( 1 )['fb_exchange_token'] ?? null );
		$this->assertStringStartsWith( 'GET https://graph.facebook.com/v27.0/me/accounts?fields=', $http->line( 2 ) );
		$this->assertSame( 'Bearer EAALongUserToken', $http->requests[2]['headers']['Authorization'] );
		$this->assertStringNotContainsString( 'EAALongUserToken', $http->line( 2 ), 'Tokens travel in a header, not in the URL.' );
		$this->assertStringContainsString( 'after=CURSOR', $http->line( 3 ) );

		$this->assertCount( 2, $connected );
		$this->assertSame( '111', $connected[0]->remote_id );
		$this->assertSame( 'First Page', $connected[0]->remote_name );
		$this->assertSame( array( 'access_token' => self::TOKEN ), $connected[0]->credentials, 'The user token is not kept.' );
		$this->assertNull( $connected[0]->expires_at, 'Page tokens do not expire.' );
		$this->assertSame( '444', $connected[1]->remote_id );
	}

	/**
	 * Rule: a refused code and an empty list of Pages are explained without repeating the app secret.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_refusals_are_explained(): void {
		$request = new ConnectRequest( array( 'code' => 'USED' ), 'https://example.org/cb', 'state', 'verifier' );
		$http    = ( new FakeRequester() )->answer( 400, self::error( 100, 'This authorization code has been used. secret=' . self::SECRET ) );
		try {
			self::adapter( $http )->complete( $request );
			$this->fail( 'A refused code was accepted.' );
		} catch ( ConnectException $e ) {
			$this->assertStringContainsString( 'authorization code has been used', $e->getMessage() );
			$this->assertStringNotContainsString( self::SECRET, $e->getMessage() );
		}

		$http = ( new FakeRequester() )
			->answer( 200, array( 'access_token' => 'EAAShortUserToken' ) )
			->answer( 200, array( 'access_token' => 'EAALongUserToken' ) )
			->answer( 200, array( 'data' => array() ) );
		$this->expectException( ConnectException::class );
		$this->expectExceptionMessage( 'did not give access to any Page' );
		self::adapter( $http )->complete( $request );
	}

	/**
	 * Rule: a text post sends the link as its own field so Facebook builds the preview, and returns the post's ID and permalink.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_a_text_post_with_a_link(): void {
		$http   = ( new FakeRequester() )->answer( 200, array( 'id' => '111_999' ) );
		$result = self::adapter( $http )->publish( new Content( 'Hello', 'https://example.org/post/' ), $this->connection( 'facebook', '111', array( 'access_token' => self::TOKEN ) ) );

		$this->assertTrue( $result->is_done() );
		$this->assertSame( '111_999', $result->remote_id );
		$this->assertSame( 'https://www.facebook.com/111_999', $result->remote_url );
		$this->assertSame( 'POST https://graph.facebook.com/v27.0/111/feed', $http->line( 0 ) );
		$this->assertSame( 'Bearer ' . self::TOKEN, $http->requests[0]['headers']['Authorization'] );
		$this->assertSame(
			array(
				'message' => 'Hello',
				'link'    => 'https://example.org/post/',
			),
			$http->form( 0 ),
			'No scheduling fields: Facebook never schedules for the plugin.'
		);
	}

	/**
	 * Rule: one image is a photo post with its alt text; several are uploaded unpublished and attached to one feed post; the link then goes in the text.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_photo_posts(): void {
		$connection = $this->connection( 'facebook', '111', array( 'access_token' => self::TOKEN ) );
		$one        = $this->media( 'image/jpeg', 'A cat' );
		$two        = $this->media( 'image/png', '' );
		$http       = ( new FakeRequester() )
			->answer(
				200,
				array(
					'id'      => '555',
					'post_id' => '111_556',
				)
			)
			->answer( 200, array( 'id' => '701' ) )
			->answer( 200, array( 'id' => '702' ) )
			->answer( 200, array( 'id' => '111_800' ) );
		$adapter    = self::adapter( $http );

		$single = $adapter->publish( new Content( 'Look', 'https://example.org/post/', array( $one ) ), $connection );
		$this->assertSame( '111_556', $single->remote_id, 'The post, not the photo, is what gets edited and deleted.' );
		$this->assertSame( 'POST https://graph.facebook.com/v27.0/111/photos', $http->line( 0 ) );
		$this->assertSame(
			array(
				'url'             => $one->url,
				'alt_text_custom' => 'A cat',
				'caption'         => "Look\n\nhttps://example.org/post/",
			),
			$http->form( 0 )
		);

		$multi = $adapter->publish( new Content( 'Two', '', array( $one, $two ) ), $connection );
		$this->assertSame( '111_800', $multi->remote_id );
		$this->assertSame( 'false', $http->form( 1 )['published'] ?? null );
		$this->assertSame(
			array(
				'url'       => $two->url,
				'published' => 'false',
			),
			$http->form( 2 )
		);
		$this->assertSame( 'POST https://graph.facebook.com/v27.0/111/feed', $http->line( 3 ) );
		$this->assertSame(
			array(
				'message'        => 'Two',
				'attached_media' => '[{"media_fbid":"701"},{"media_fbid":"702"}]',
			),
			$http->form( 3 )
		);
	}

	/**
	 * Rule: a video is handed to Facebook as a public URL, and a failed photo upload stops a multi-photo post before anything is published.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_video_and_a_failed_upload(): void {
		$connection = $this->connection( 'facebook', '111', array( 'access_token' => self::TOKEN ) );
		$video      = $this->media( 'video/mp4' );
		$http       = ( new FakeRequester() )
			->answer( 200, array( 'id' => '900' ) )
			->answer( 400, self::error( 324, 'Missing or invalid image file' ) );
		$adapter    = self::adapter( $http );

		$this->assertSame( '900', $adapter->publish( new Content( 'Watch', '', array( $video ) ), $connection )->remote_id );
		$this->assertSame( 'POST https://graph.facebook.com/v27.0/111/videos', $http->line( 0 ) );
		$this->assertSame(
			array(
				'file_url'    => $video->url,
				'description' => 'Watch',
			),
			$http->form( 0 )
		);

		$failure = $adapter->publish( new Content( 'Two', '', array( $this->media(), $this->media() ) ), $connection )->failure;
		$this->assertNotNull( $failure );
		$this->assertSame( Failure::PERMANENT, $failure->kind );
		$this->assertCount( 2, $http->requests, 'Nothing is posted after a failed upload.' );
	}

	/**
	 * Rule: Meta's error codes are classified: a dead token or missing permission needs a reconnect, rate limits wait as long as Meta says, temporary errors are retried, the rest is permanent.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_failures_are_classified(): void {
		$connection = $this->connection( 'facebook', '111', array( 'access_token' => self::TOKEN ) );
		$content    = new Content( 'Hello' );
		$usage      = (string) wp_json_encode( array( '111' => array( array( 'estimated_time_to_regain_access' => 12 ) ) ) );
		$http       = ( new FakeRequester() )
			->answer( 400, self::error( 190, 'Error validating access token: ' . self::TOKEN ) )
			->answer( 403, self::error( 200, 'Permissions error' ) )
			->answer( 400, self::error( 32, 'Page request limit reached' ), array( 'x-business-use-case-usage' => $usage ) )
			->answer( 400, self::error( 4, 'Application request limit reached' ) )
			->answer(
				500,
				array(
					'error' => array(
						'message'      => 'An unexpected error has occurred.',
						'code'         => 99,
						'is_transient' => true,
					),
				)
			)
			->answer( 400, self::error( 2, 'Service temporarily unavailable' ) )
			->answer( 502, '<html>Bad gateway</html>' )
			->fail()
			->answer( 400, self::error( 368, 'The action attempted has been deemed abusive' ) )
			->answer( 200, array( 'id' => '../me' ) )
			->answer( 200, 'not json' );
		$adapter    = self::adapter( $http );
		$kinds      = array();
		$waits      = array();
		$messages   = array();
		for ( $i = 0; $i < 11; $i++ ) {
			$failure = $adapter->publish( $content, $connection )->failure;
			$this->assertNotNull( $failure, "Answer $i was taken as a success." );
			$kinds[]    = $failure->kind;
			$waits[]    = $failure->retry_after;
			$messages[] = $failure->message;
		}

		$this->assertSame(
			array( Failure::AUTH, Failure::AUTH, Failure::RETRYABLE, Failure::RETRYABLE, Failure::RETRYABLE, Failure::RETRYABLE, Failure::RETRYABLE, Failure::RETRYABLE, Failure::PERMANENT, Failure::PERMANENT, Failure::PERMANENT ),
			$kinds
		);
		$this->assertSame( 720, $waits[2], "Meta's own estimate, in minutes, is used." );
		$this->assertSame( 900, $waits[3], 'Without an estimate the wait is 15 minutes.' );
		$this->assertStringNotContainsString( self::TOKEN, $messages[0], 'A token in platform text is scrubbed (threat 15).' );
		$this->assertStringContainsString( 'deemed abusive', $messages[8] );
		$this->assertSame( Failure::PERMANENT, $kinds[10], 'An unreadable success is not retried: the post may be out, and sending again could post twice.' );
	}

	/**
	 * Rule: editing changes the text only; deleting treats a post that is already gone as done, but not a post it has lost the right to see.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_edit_and_delete(): void {
		$connection = $this->connection( 'facebook', '111', array( 'access_token' => self::TOKEN ) );
		$target     = self::remote_target( '111_999' );
		$missing    = self::error( 100, 'Unsupported delete request. Object with ID does not exist or cannot be loaded due to missing permissions', 33 );
		$http       = ( new FakeRequester() )
			->answer( 200, array( 'success' => true ) )
			->answer( 200, array( 'success' => true ) )
			->answer( 400, $missing )
			->answer( 200, array( 'id' => '111' ) )
			->answer( 400, $missing )
			->answer( 400, self::error( 190 ) );
		$adapter    = self::adapter( $http );

		$this->assertTrue( $adapter->edit( $target, new Content( 'New text', 'https://example.org/post/' ), $connection )->is_ok() );
		$this->assertSame( 'POST https://graph.facebook.com/v27.0/111_999', $http->line( 0 ) );
		$this->assertSame( array( 'message' => 'New text' ), $http->form( 0 ) );

		$this->assertTrue( $adapter->delete( $target, $connection )->is_ok() );
		$this->assertSame( 'DELETE https://graph.facebook.com/v27.0/111_999', $http->line( 1 ) );

		$this->assertTrue( $adapter->delete( $target, $connection )->is_ok(), 'Already gone counts as deleted (T17).' );
		$this->assertSame( 'GET https://graph.facebook.com/v27.0/111?fields=id', $http->line( 3 ) );

		$this->assertNotNull( $adapter->delete( $target, $connection )->failure, 'When the token is dead too, nothing is known about the post.' );

		$this->assertNotNull( $adapter->delete( self::remote_target( '../111' ), $connection )->failure );
		$this->assertNotNull( $adapter->edit( self::remote_target( null ), new Content( 'x' ), $connection )->failure );
		$this->assertCount( 6, $http->requests, 'A malformed ID is never put in a URL.' );
		$this->assertNotNull( $adapter->poll_status( $target, $connection )->failure );
	}

	/**
	 * Rule: validation applies Facebook's limits: 63,206 characters, ten photos or one video, never both.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_validation_applies_facebooks_limits(): void {
		$adapter = self::adapter( new FakeRequester() );
		$this->assertSame( array(), $adapter->validate( new Content( str_repeat( 'a', 63206 ), 'https://example.org/' ) ) );
		$this->assertCount( 1, $adapter->validate( new Content( str_repeat( 'a', 63207 ) ) ) );
		$this->assertSame( array(), $adapter->validate( new Content( 'Ten', '', array_fill( 0, 10, $this->media() ) ) ) );
		$this->assertCount( 1, $adapter->validate( new Content( 'Eleven', '', array_fill( 0, 11, $this->media() ) ) ) );
		$this->assertNotSame( array(), $adapter->validate( new Content( 'Mixed', '', array( $this->media(), $this->media( 'video/mp4' ) ) ) ) );
		$this->assertNotSame( array(), $adapter->validate( new Content( 'WebP', '', array( $this->media( 'image/webp' ) ) ) ) );
		$this->assertSame( 'facebook', $adapter->slug() );
		$this->assertSame( 'oauth2', $adapter->auth()->type() );
		$this->assertSame( 'meta', $adapter->auth()->app() );
		$this->assertTrue( $adapter->capabilities()->can_edit );
		$this->assertTrue( $adapter->capabilities()->needs_public_media );
	}

	/**
	 * Threat 22 and finding 9 of the second review: a wait or a token lifetime too large for PHP to count with is capped. Multiplied or added to the time it would be a float, which ended the send or the login in a PHP error.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_a_wait_or_lifetime_too_large_to_count_with_is_capped(): void {
		$connection = $this->connection( 'facebook', '111', array( 'access_token' => self::TOKEN ) );
		foreach ( array( PHP_INT_MAX, 1.0e30, '99999999999999999999', 20000 ) as $minutes ) {
			$usage   = (string) wp_json_encode( array( '111' => array( array( 'estimated_time_to_regain_access' => $minutes ) ) ) );
			$http    = ( new FakeRequester() )->answer( 400, self::error( 32, 'Page request limit reached' ), array( 'x-business-use-case-usage' => $usage ) );
			$failure = self::adapter( $http )->publish( new Content( 'Hello' ), $connection )->failure;
			$this->assertNotNull( $failure, $usage );
			$this->assertSame( Failure::RETRYABLE, $failure->kind, $usage );
			$this->assertSame( Api::WAIT_MAX, $failure->retry_after, $usage );
		}

		foreach ( array( PHP_INT_MAX, 1.0e30, '99999999999999999999', Graph::LIFE_MAX + 1 ) as $life ) {
			$http  = ( new FakeRequester() )
				->answer( 200, array( 'access_token' => 'EAAShortUserToken' ) )
				->answer(
					200,
					array(
						'access_token' => 'EAALongUserToken',
						'expires_in'   => $life,
					)
				)
				->answer(
					200,
					array(
						'data' => array(
							array(
								'id'           => '111',
								'name'         => 'First Page',
								'access_token' => self::TOKEN,
							),
						),
					)
				);
			$graph = new Graph( $http, MetaLogin::BASE );
			$login = ( new MetaLogin( $graph, Plugin::instance()->app_credentials() ) )->complete( new ConnectRequest( array( 'code' => 'THE-CODE' ), 'https://example.org/cb', 'state', 'the-verifier' ) );
			$this->assertIsInt( $login['expires_at'], (string) wp_json_encode( $life ) );
			$this->assertEqualsWithDelta( time() + Graph::LIFE_MAX, $login['expires_at'], 5, (string) wp_json_encode( $life ) );
		}
	}
}
