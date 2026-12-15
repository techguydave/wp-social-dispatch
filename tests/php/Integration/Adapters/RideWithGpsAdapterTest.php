<?php
/**
 * Tests for the Ride with GPS adapter.
 *
 * @package SocialDispatch\Tests
 * @since   1.6.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Integration\Adapters;

use SocialDispatch\Adapters\ConnectException;
use SocialDispatch\Adapters\ConnectRequest;
use SocialDispatch\Adapters\Content;
use SocialDispatch\Adapters\Event;
use SocialDispatch\Adapters\Failure;
use SocialDispatch\Adapters\RideWithGps\RideWithGpsAdapter;

/**
 * What is sent to Ride with GPS for a club event and how its answers are read.
 *
 * @since 1.6.0
 */
final class RideWithGpsAdapterTest extends AdapterTestCase {

	/**
	 * 2100-01-01 10:00 UTC, which is the same hour in Dublin in winter.
	 *
	 * @since 1.6.0
	 * @var int
	 */
	private const START = 4102480800;

	/**
	 * Made-up credentials in the platform's shape.
	 *
	 * @since 1.6.0
	 *
	 * @return array{api_key: string, auth_token: string} The key and token.
	 */
	private static function credentials(): array {
		return array(
			'api_key'    => str_repeat( 'k', 8 ),
			'auth_token' => str_repeat( 't', 20 ),
		);
	}

	/**
	 * An event's content.
	 *
	 * @since 1.6.0
	 *
	 * @param array<int, int> $routes   Route numbers.
	 * @param string          $timezone The event's time zone.
	 * @return Content The content.
	 */
	private static function content( array $routes = array(), string $timezone = 'Europe/Dublin' ): Content {
		return new Content(
			'Spring ride',
			'https://example.org/events/spring-ride/',
			event: new Event( 'Sixty easy kilometres.', self::START, self::START + 9000, false, $timezone, 'Town Hall, Main Street', 53.3498, -6.2603, $routes )
		);
	}

	/**
	 * Section 8: a key or token of the wrong shape is refused before anything is requested, so neither can add a header.
	 *
	 * @since 1.6.0
	 *
	 * @dataProvider bad_input
	 *
	 * @param string $key   What was typed as the API key.
	 * @param string $token What was typed as the token.
	 * @return void
	 */
	public function test_input_of_the_wrong_shape_is_refused_before_any_request( string $key, string $token ): void {
		$http = new FakeRequester();
		try {
			( new RideWithGpsAdapter( $http ) )->complete(
				new ConnectRequest(
					array(
						'api_key'    => $key,
						'auth_token' => $token,
					)
				)
			);
			$this->fail( 'The input was accepted.' );
		} catch ( ConnectException $e ) {
			$this->assertStringContainsString( 'does not look like a Ride with GPS API key and token', $e->getMessage() );
		}
		$this->assertSame( array(), $http->requests );
	}

	/**
	 * Input that must be refused.
	 *
	 * @since 1.6.0
	 *
	 * @return array<string, array{0: string, 1: string}> Key and token.
	 */
	public static function bad_input(): array {
		$good = self::credentials();
		return array(
			'empty key'          => array( '', $good['auth_token'] ),
			'empty token'        => array( $good['api_key'], '' ),
			'key with newline'   => array( $good['api_key'] . "\r\nX-Evil: 1", $good['auth_token'] ),
			'token with a space' => array( $good['api_key'], $good['auth_token'] . ' x' ),
			'token with a colon' => array( $good['api_key'], 'user:' . $good['auth_token'] ),
		);
	}

	/**
	 * Rule: connecting asks Ride with GPS who the token belongs to, names the account after it and stores the key and token.
	 *
	 * @since 1.6.0
	 *
	 * @return void
	 */
	public function test_connecting_checks_the_token_and_stores_it(): void {
		$http     = ( new FakeRequester() )->answer(
			200,
			array(
				'user' => array(
					'id'    => 4321,
					'name'  => 'Wheelers CC',
					'email' => 'club@example.org',
				),
			)
		);
		$accounts = ( new RideWithGpsAdapter( $http ) )->complete( new ConnectRequest( self::credentials() ) );

		$this->assertSame( 'GET https://ridewithgps.com/api/v1/users/current.json', $http->line( 0 ) );
		$this->assertSame( self::credentials()['api_key'], $http->header( 0, 'x-rwgps-api-key' ) );
		$this->assertSame( self::credentials()['auth_token'], $http->header( 0, 'x-rwgps-auth-token' ) );
		$this->assertCount( 1, $accounts );
		$this->assertSame( '4321', $accounts[0]->remote_id );
		$this->assertSame( 'Wheelers CC', $accounts[0]->remote_name );
		$this->assertSame( self::credentials(), $accounts[0]->credentials );
		$this->assertSame( array(), $accounts[0]->settings, 'Nothing else about the account, such as its email address, is kept.' );
	}

	/**
	 * Rule: a key and token Ride with GPS refuses connect nothing and say what to do.
	 *
	 * @since 1.6.0
	 *
	 * @return void
	 */
	public function test_connecting_with_a_refused_token_fails(): void {
		$http = ( new FakeRequester() )->answer( 401, array( 'errors' => array( 'Unauthorized' ) ) );
		try {
			( new RideWithGpsAdapter( $http ) )->complete( new ConnectRequest( self::credentials() ) );
			$this->fail( 'The account was connected.' );
		} catch ( ConnectException $e ) {
			$this->assertStringContainsString( 'does not accept that API key and token', $e->getMessage() );
		}
	}

	/**
	 * Rule: an event is made public, with its dates and times as the event's own time zone reads them, its place and its routes; the link goes under the description.
	 *
	 * @since 1.6.0
	 *
	 * @return void
	 */
	public function test_publish_makes_an_event(): void {
		$http   = ( new FakeRequester() )->answer(
			201,
			array(
				'event' => array(
					'id'       => 987,
					'html_url' => 'https://ridewithgps.com/events/987-spring-ride',
				),
			)
		);
		$result = ( new RideWithGpsAdapter( $http ) )->publish( self::content( array( 11, 22 ) ), $this->connection( RideWithGpsAdapter::SLUG, '4321', self::credentials() ) );

		$this->assertTrue( $result->is_done() );
		$this->assertSame( '987', $result->remote_id );
		$this->assertSame( 'https://ridewithgps.com/events/987-spring-ride', $result->remote_url );
		$this->assertSame( 'POST https://ridewithgps.com/api/v1/events.json', $http->line( 0 ) );
		$this->assertSame( self::credentials()['auth_token'], $http->header( 0, 'x-rwgps-auth-token' ) );
		$this->assertSame(
			array(
				'event' => array(
					'name'        => 'Spring ride',
					'description' => "Sixty easy kilometres.\n\nhttps://example.org/events/spring-ride/",
					'location'    => 'Town Hall, Main Street',
					'start_date'  => '2100-01-01',
					'start_time'  => '10:00',
					'end_date'    => '2100-01-01',
					'end_time'    => '12:30',
					'time_zone'   => 'Europe/Dublin',
					'lat'         => 53.3498,
					'lng'         => -6.2603,
					'visibility'  => 'public',
					'route_ids'   => array( 11, 22 ),
				),
			),
			$http->json( 0 )
		);
	}

	/**
	 * Rule: times follow the event's time zone, a bare offset is not sent as a zone name, and an address that is not Ride with GPS's own is never kept as the event's link (threat 22).
	 *
	 * @since 1.6.0
	 *
	 * @return void
	 */
	public function test_publish_writes_local_times_and_keeps_only_its_own_link(): void {
		$http    = ( new FakeRequester() )
			->answer(
				201,
				array(
					'event' => array(
						'id'       => 988,
						'html_url' => 'https://evil.example/events/988',
					),
				)
			)
			->answer( 201, array( 'event' => array( 'id' => 989 ) ) );
		$adapter = new RideWithGpsAdapter( $http );

		$result = $adapter->publish( self::content( array(), 'America/New_York' ), $this->connection( RideWithGpsAdapter::SLUG, '4321', self::credentials() ) );
		$this->assertSame( 'https://ridewithgps.com/events/988', $result->remote_url );
		$this->assertSame( '05:00', $http->dig( 0, 'event', 'start_time' ) );
		$this->assertSame( 'America/New_York', $http->dig( 0, 'event', 'time_zone' ) );
		$this->assertNull( $http->dig( 0, 'event', 'route_ids' ), 'No routes are named, so none are sent.' );

		$adapter->publish( self::content( array(), '+02:00' ), $this->connection( RideWithGpsAdapter::SLUG, '4321', self::credentials() ) );
		$this->assertSame( '12:00', $http->dig( 1, 'event', 'start_time' ) );
		$this->assertNull( $http->dig( 1, 'event', 'time_zone' ) );
	}

	/**
	 * Rule: a cover travels as the event's banner in a form, with every field named `event[...]` and each route repeated.
	 *
	 * @since 1.6.0
	 *
	 * @return void
	 */
	public function test_a_cover_is_sent_as_the_banner(): void {
		$http    = ( new FakeRequester() )->answer( 201, array( 'event' => array( 'id' => 987 ) ) );
		$cover   = $this->media( 'image/png' );
		$content = new Content( 'Spring ride', '', array( $cover ), event: new Event( 'Sixty.', self::START, self::START + 60, false, 'UTC', 'Here', null, null, array( 11, 22 ) ) );
		$result  = ( new RideWithGpsAdapter( $http ) )->publish( $content, $this->connection( RideWithGpsAdapter::SLUG, '4321', self::credentials() ) );

		$this->assertTrue( $result->is_done() );
		$this->assertTrue( $http->requests[0]['upload'] );
		$this->assertStringStartsWith( 'multipart/form-data; boundary=socdis-', $http->header( 0, 'Content-Type' ) );
		$body = $http->body( 0 );
		$this->assertStringContainsString( "name=\"event[name]\"\r\n\r\nSpring ride\r\n", $body );
		$this->assertStringContainsString( "name=\"event[visibility]\"\r\n\r\npublic\r\n", $body );
		$this->assertSame( 2, substr_count( $body, 'name="event[route_ids][]"' ) );
		$this->assertStringContainsString( "name=\"event[route_ids][]\"\r\n\r\n22\r\n", $body );
		$this->assertStringContainsString( 'name="event[banner]"; filename="' . $cover->filename() . "\"\r\nContent-Type: image/png\r\n\r\nFILE-BYTES-png\r\n", $body );
	}

	/**
	 * Rule: an edit rewrites the event without touching who can see it, a delete of an event that is gone counts as done, and neither works without an event.
	 *
	 * @since 1.6.0
	 *
	 * @return void
	 */
	public function test_edit_and_delete_address_the_event(): void {
		$connection = $this->connection( RideWithGpsAdapter::SLUG, '4321', self::credentials() );
		$target     = self::remote_target( '987' );
		$http       = ( new FakeRequester() )
			->answer( 200, array( 'event' => array( 'id' => 987 ) ) )
			->answer( 204, '' )
			->answer( 404, array( 'errors' => array( 'Not found' ) ) )
			->answer( 200, array( 'user' => array( 'id' => 4321 ) ) );
		$adapter    = new RideWithGpsAdapter( $http );

		$this->assertTrue( $adapter->edit( $target, self::content(), $connection )->is_ok() );
		$this->assertSame( 'PUT https://ridewithgps.com/api/v1/events/987.json', $http->line( 0 ) );
		$this->assertNull( $http->dig( 0, 'event', 'visibility' ), 'A change made on Ride with GPS to who sees the event is left alone.' );
		$this->assertNull( $http->dig( 0, 'event', 'route_ids' ), 'Routes attached on Ride with GPS are left alone when the target names none.' );

		$this->assertTrue( $adapter->delete( $target, $connection )->is_ok() );
		$this->assertSame( 'DELETE https://ridewithgps.com/api/v1/events/987.json', $http->line( 1 ) );
		$this->assertTrue( $adapter->delete( $target, $connection )->is_ok(), 'Already gone is done.' );
		$this->assertTrue( $adapter->check_health( $connection )->is_ok() );

		$message = $adapter->edit( $target, new Content( 'Hello' ), $connection )->failure;
		$this->assertNotNull( $message );
		$this->assertSame( Failure::PERMANENT, $message->kind );
		$this->assertCount( 4, $http->requests, 'Content without an event is refused before any request.' );
	}

	/**
	 * Rule: failures are classified: a refused token needs a reconnect, what the platform rejects is final and says why, a server error is retried.
	 *
	 * @since 1.6.0
	 *
	 * @return void
	 */
	public function test_failures_are_classified(): void {
		$connection = $this->connection( RideWithGpsAdapter::SLUG, '4321', self::credentials() );
		$http       = ( new FakeRequester() )
			->answer( 401, array( 'errors' => array( 'Unauthorized' ) ) )
			->answer( 422, array( 'errors' => array( 'Name is <b>too long</b>', 'Start date is invalid' ) ) )
			->answer( 500, 'Oops' )
			->fail()
			->answer( 201, array( 'event' => array( 'id' => 'abc' ) ) );
		$adapter    = new RideWithGpsAdapter( $http );

		$auth = $adapter->publish( self::content(), $connection )->failure;
		$this->assertNotNull( $auth );
		$this->assertSame( Failure::AUTH, $auth->kind );

		$invalid = $adapter->publish( self::content(), $connection )->failure;
		$this->assertNotNull( $invalid );
		$this->assertSame( Failure::PERMANENT, $invalid->kind );
		$this->assertStringContainsString( 'Name is too long; Start date is invalid', $invalid->message, 'Markup in platform text is stripped (threat 11).' );

		foreach ( array( 'server error', 'network error' ) as $case ) {
			$again = $adapter->publish( self::content(), $connection )->failure;
			$this->assertNotNull( $again, $case );
			$this->assertSame( Failure::RETRYABLE, $again->kind, $case );
		}
		$this->assertNotNull( $adapter->publish( self::content(), $connection )->failure, 'A success without a usable event ID is not trusted (threat 22).' );
	}

	/**
	 * Rule: an events account never posts a message, and an event takes one image and a name within the limit.
	 *
	 * @since 1.6.0
	 *
	 * @return void
	 */
	public function test_validate_names_each_problem(): void {
		$adapter = new RideWithGpsAdapter( new FakeRequester() );
		$this->assertSame( array(), $adapter->validate( self::content() ) );
		$this->assertStringContainsString( 'makes events only', implode( ' ', $adapter->validate( new Content( 'Hello' ) ) ) );
		$this->assertStringContainsString(
			'event name is too long: 256 of 255',
			implode( ' ', $adapter->validate( new Content( str_repeat( 'n', 256 ), '', event: new Event( '', self::START, 0 ) ) ) )
		);
		$this->assertStringContainsString(
			'one image as its cover',
			implode( ' ', $adapter->validate( new Content( 'Ride', '', array( $this->media(), $this->media() ), event: new Event( '', self::START, 0 ) ) ) )
		);
	}
}
