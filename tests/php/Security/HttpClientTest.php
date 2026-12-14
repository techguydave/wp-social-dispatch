<?php
/**
 * Security tests for the guarded HTTP client.
 *
 * @package SocialDispatch\Tests
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Security;

use SocialDispatch\Http\Client;
use SocialDispatch\Http\DnsResolver;
use SocialDispatch\Http\HttpException;
use WP_UnitTestCase;

/**
 * Protects threat 13 (SSRF) and section 8 inside WordPress: allowlists,
 * private addresses, redirects and response types.
 *
 * Responses are faked with pre_http_request, so nothing leaves the test.
 *
 * @since 0.2.0
 * @group security
 * @covers \SocialDispatch\Http\Client
 * @covers \SocialDispatch\Http\Response
 */
final class HttpClientTest extends WP_UnitTestCase {

	/**
	 * URLs requested, in order.
	 *
	 * @since 0.2.0
	 * @var list<string>
	 */
	private array $requested = array();

	/**
	 * Fake responses by URL.
	 *
	 * @since 0.2.0
	 * @var array<string, array<string, mixed>>
	 */
	private array $responses = array();

	/**
	 * Request arguments seen, by URL.
	 *
	 * @since 0.2.0
	 * @var array<string, array<string, mixed>>
	 */
	private array $args = array();

	/**
	 * Installs the fake transport.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		add_filter( 'pre_http_request', array( $this, 'fake' ), 10, 3 );
	}

	/**
	 * Returns the fake response for a URL.
	 *
	 * @since 0.2.0
	 *
	 * @param mixed                $preempt Unused.
	 * @param array<string, mixed> $args    Request arguments.
	 * @param string               $url     URL.
	 * @return array<string, mixed> The fake response.
	 */
	public function fake( $preempt, $args, $url ): array {
		unset( $preempt );
		$this->requested[]  = $url;
		$this->args[ $url ] = $args;
		return $this->responses[ $url ] ?? self::response( 404, '' );
	}

	/**
	 * Builds a fake response.
	 *
	 * @since 0.2.0
	 *
	 * @param int                   $status  Status.
	 * @param string                $body    Body.
	 * @param array<string, string> $headers Headers.
	 * @return array<string, mixed> The response array.
	 */
	private static function response( int $status, string $body, array $headers = array() ): array {
		return array(
			'headers'  => new \WpOrg\Requests\Utility\CaseInsensitiveDictionary( $headers ),
			'body'     => $body,
			'response' => array(
				'code'    => $status,
				'message' => '',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * A resolver that maps hosts to fixed addresses.
	 *
	 * @since 0.2.0
	 *
	 * @param array<string, list<string>> $map Host to addresses.
	 * @return DnsResolver The resolver.
	 */
	private static function dns( array $map ): DnsResolver {
		return new class( $map ) implements DnsResolver {
			/**
			 * Builds it.
			 *
			 * @since 0.2.0
			 *
			 * @param array<string, list<string>> $map Host to addresses.
			 */
			public function __construct( private readonly array $map ) {
			}

			/**
			 * Resolves from the map.
			 *
			 * @since 0.2.0
			 *
			 * @param string $host Host.
			 * @return list<string> Addresses.
			 */
			public function resolve( string $host ): array {
				return $this->map[ $host ] ?? array();
			}
		};
	}

	/**
	 * Section 8: an allowed host is fetched with safe defaults; JSON decodes to arrays.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_allowed_host(): void {
		$url                     = 'https://graph.facebook.com/v27.0/me';
		$this->responses[ $url ] = self::response( 200, '{"id":"1"}', array( 'Content-Type' => 'application/json' ) );
		$client                  = Client::for_hosts( array( 'graph.facebook.com' ), self::dns( array( 'graph.facebook.com' => array( '157.240.1.1' ) ) ) );

		$response = $client->request( 'GET', $url );

		$this->assertTrue( $response->ok() );
		$this->assertSame( array( 'id' => '1' ), $response->json() );
		$this->assertSame( 'application/json', $response->header( 'CONTENT-TYPE' ) );
		$this->assertSame( 0, $this->args[ $url ]['redirection'] );
		$this->assertTrue( $this->args[ $url ]['reject_unsafe_urls'] );
		$this->assertSame( 15, $this->args[ $url ]['timeout'] );
		$this->assertIsString( $this->args[ $url ]['user-agent'] );
		$this->assertStringStartsWith( 'SocialDispatch/', $this->args[ $url ]['user-agent'] );
	}

	/**
	 * Threat 13: a host that resolves to a private address is never contacted.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_private_resolution_is_refused(): void {
		$client = Client::for_hosts( array( 'bsky.social' ), self::dns( array( 'bsky.social' => array( '8.8.8.8', '10.0.0.5' ) ) ) );
		try {
			$client->request( 'GET', 'https://bsky.social/xrpc/x' );
			$this->fail( 'Request was sent.' );
		} catch ( HttpException $e ) {
			$this->assertSame( HttpException::POLICY, $e->kind );
		}
		$this->assertSame( array(), $this->requested );
	}

	/**
	 * Section 8: each redirect hop is checked; a hop to another host is refused.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_redirect_to_other_host_is_refused(): void {
		$start                     = 'https://discord.com/api/webhooks/1/x';
		$this->responses[ $start ] = self::response( 302, '', array( 'Location' => 'https://169.254.169.254/latest/meta-data' ) );
		$client                    = Client::for_hosts( array( 'discord.com' ), self::dns( array( 'discord.com' => array( '162.159.128.233' ) ) ) );
		$this->expectException( HttpException::class );
		$client->request( 'POST', $start, array( 'body' => '{}' ) );
	}

	/**
	 * Section 8: at most three redirects are followed; a 303 turns a POST into a GET without a body.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_redirect_limit_and_method_change(): void {
		$dns    = self::dns( array( 'graph.threads.com' => array( '157.240.1.1' ) ) );
		$client = Client::for_hosts( array( 'graph.threads.com' ), $dns );
		$base   = 'https://graph.threads.com/';

		$this->responses[ $base . 'a' ] = self::response( 303, '', array( 'Location' => '/b' ) );
		$this->responses[ $base . 'b' ] = self::response( 200, 'ok' );
		$response                       = $client->request( 'POST', $base . 'a', array( 'body' => 'x=1' ) );
		$this->assertSame( 'ok', $response->body );
		$this->assertSame( $base . 'b', $response->url );
		$this->assertSame( 'GET', $this->args[ $base . 'b' ]['method'] );
		// WordPress fills in a null body by default, so the body must be absent or null.
		$this->assertNull( $this->args[ $base . 'b' ]['body'] ?? null );

		for ( $i = 0; $i < 5; $i++ ) {
			$this->responses[ $base . 'loop' . $i ] = self::response( 307, '', array( 'Location' => $base . 'loop' . ( $i + 1 ) ) );
		}
		$this->expectException( HttpException::class );
		$client->request( 'GET', $base . 'loop0' );
	}

	/**
	 * Section 8: public fetches accept only HTML and images.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_public_fetch_types(): void {
		if ( ! extension_loaded( 'curl' ) ) {
			$this->markTestSkipped( 'Public fetches need cURL.' );
		}
		$client                                      = Client::public_fetch( self::dns( array( 'example.org' => array( '93.184.215.14' ) ) ) );
		$this->responses['https://example.org/page'] = self::response( 200, '<html></html>', array( 'Content-Type' => 'text/html; charset=utf-8' ) );
		$this->responses['https://example.org/data'] = self::response( 200, '{}', array( 'Content-Type' => 'application/json' ) );
		$this->assertSame( '<html></html>', $client->request( 'GET', 'https://example.org/page' )->body );
		$this->assertSame( Client::PUBLIC_MAX_BYTES, $this->args['https://example.org/page']['limit_response_size'] );
		$this->expectException( HttpException::class );
		$client->request( 'GET', 'https://example.org/data' );
	}
}
