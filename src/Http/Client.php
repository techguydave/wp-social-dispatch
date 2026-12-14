<?php
/**
 * The only code allowed to make outbound HTTP requests.
 *
 * See docs/ARCHITECTURE.md, section 8, and threats 13, 22 and 26. A Semgrep rule
 * (.semgrep/rules/socdis-http-wrapper.yml) rejects outbound calls anywhere
 * outside src/Http/.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Http;

use SocialDispatch\Crypto\Scrubber;

/**
 * SSRF-guarded HTTP client, in allowlist or public-fetch mode.
 *
 * Every hop of a request: the URL passes UrlPolicy; the host is resolved and
 * every address must be public; the connection is pinned to a checked address
 * so a second DNS answer cannot differ (DNS rebinding); WordPress's own
 * redirect following is off, and the client follows at most three redirects
 * itself, checking each one the same way.
 *
 * @since 0.2.0
 */
final class Client implements Requester {

	/**
	 * Redirects followed at most.
	 *
	 * @since 0.2.0
	 * @var int
	 */
	public const MAX_REDIRECTS = 3;

	/**
	 * Response size cap for platform APIs, in bytes.
	 *
	 * @since 0.2.0
	 * @var int
	 */
	public const API_MAX_BYTES = 5242880;

	/**
	 * Response size cap in public-fetch mode, in bytes.
	 *
	 * @since 0.2.0
	 * @var int
	 */
	public const PUBLIC_MAX_BYTES = 2097152;

	/**
	 * The address the current hop is pinned to, keyed by URL, for the cURL hook.
	 *
	 * @since 0.2.0
	 * @var array<string, string>
	 */
	private array $pins = array();

	/**
	 * Builds a client.
	 *
	 * @since 0.2.0
	 *
	 * @param string[]|null $allowed_hosts Hosts allowed, or null for public-fetch mode.
	 * @param DnsResolver   $dns           DNS resolver.
	 */
	private function __construct(
		private readonly ?array $allowed_hosts,
		private readonly DnsResolver $dns,
	) {
	}

	/**
	 * A client for one adapter, limited to its hosts.
	 *
	 * @since 0.2.0
	 *
	 * @param string[]         $hosts Exact host names, such as "graph.facebook.com".
	 * @param DnsResolver|null $dns   Resolver; the system resolver by default.
	 * @return Client The client.
	 */
	public static function for_hosts( array $hosts, ?DnsResolver $dns = null ): Client {
		$clean = array();
		foreach ( $hosts as $host ) {
			$clean[] = rtrim( strtolower( $host ), '.' );
		}
		return new self( $clean, $dns ?? new SystemDnsResolver() );
	}

	/**
	 * A client for any public host: link cards for external URLs and user-supplied PDS hosts.
	 *
	 * Responses are capped at 2 MB and must be HTML or an image.
	 *
	 * @since 0.2.0
	 *
	 * @param DnsResolver|null $dns Resolver; the system resolver by default.
	 * @return Client The client.
	 */
	public static function public_fetch( ?DnsResolver $dns = null ): Client {
		return new self( null, $dns ?? new SystemDnsResolver() );
	}

	/**
	 * Sends a request.
	 *
	 * @since 0.2.0
	 *
	 * @param string                                                                                    $method  HTTP method.
	 * @param string                                                                                    $url     HTTPS URL.
	 * @param array{headers?: array<string, string>, body?: string|array<string, mixed>, upload?: bool} $options Headers, body, and whether this is a media upload (longer timeout).
	 * @return Response The response, whatever its status.
	 * @throws HttpException When a rule refuses the request or the transport fails.
	 */
	public function request( string $method, string $url, array $options = array() ): Response {
		$method = strtoupper( $method );
		$body   = $options['body'] ?? null;

		for ( $hop = 0; $hop <= self::MAX_REDIRECTS; $hop++ ) {
			$host = UrlPolicy::host_of( $url, $this->allowed_hosts );
			$pin  = $this->checked_address( $host );

			$args = array(
				'method'              => $method,
				'timeout'             => empty( $options['upload'] ) ? 15 : 60,
				'redirection'         => 0,
				'reject_unsafe_urls'  => true,
				'sslverify'           => true,
				'httpversion'         => '1.1',
				'limit_response_size' => $this->max_bytes(),
				// A fixed user agent: WordPress's default one names the site.
				'user-agent'          => 'SocialDispatch/' . ( defined( 'SOCDIS_VERSION' ) ? SOCDIS_VERSION : 'dev' ),
				'headers'             => $options['headers'] ?? array(),
				'cookies'             => array(),
			);
			if ( null !== $body ) {
				$args['body'] = $body;
			}

			$response = $this->send( $url, $host, $pin, $args );
			$status   = (int) wp_remote_retrieve_response_code( $response );
			$location = wp_remote_retrieve_header( $response, 'location' );

			if ( in_array( $status, array( 301, 302, 303, 307, 308 ), true ) && is_string( $location ) && '' !== $location ) {
				$url = \WP_Http::make_absolute_url( $location, $url );
				if ( 303 === $status || ( in_array( $status, array( 301, 302 ), true ) && 'POST' === $method ) ) {
					$method = 'GET';
					$body   = null;
				}
				continue;
			}

			return $this->build_response( $response, $status, $url );
		}

		throw HttpException::policy( 'Too many redirects.' );
	}

	/**
	 * Resolves a host and checks every address.
	 *
	 * @since 0.2.0
	 *
	 * @param string $host The host.
	 * @return string The address to connect to.
	 * @throws HttpException When it does not resolve or any address is not public.
	 *
	 * The address comes from DNS, which Psalm treats as untrusted, but it is
	 * only returned once AddressGuard has accepted it as a public IP literal,
	 * so it is safe to pin the connection to.
	 * @psalm-taint-escape ssrf
	 */
	private function checked_address( string $host ): string {
		$ips = false !== filter_var( $host, FILTER_VALIDATE_IP ) ? array( $host ) : $this->dns->resolve( $host );
		if ( array() === $ips ) {
			throw HttpException::transport( 'The host name did not resolve.' );
		}
		foreach ( $ips as $ip ) {
			if ( ! AddressGuard::is_public( $ip ) ) {
				throw HttpException::policy( 'The host resolves to an address that is not on the public internet.' );
			}
		}
		return $ips[0];
	}

	/**
	 * Sends one hop, pinned to the checked address.
	 *
	 * @since 0.2.0
	 *
	 * @param string                                                                                                                                                                                                                                                         $url  The URL.
	 * @param string                                                                                                                                                                                                                                                         $host The host.
	 * @param string                                                                                                                                                                                                                                                         $pin  The checked address.
	 * @param array{method: string, timeout: int, redirection: int, reject_unsafe_urls: bool, sslverify: bool, httpversion: string, limit_response_size: int, user-agent: string, headers: array<string, string>, cookies: array<never>, body?: string|array<string, mixed>} $args Request arguments.
	 * @return array<string, mixed> The WordPress response array.
	 * @throws HttpException On a transport error, or when pinning is impossible in public-fetch mode.
	 */
	private function send( string $url, string $host, string $pin, array $args ): array {
		if ( null === $this->allowed_hosts && ! extension_loaded( 'curl' ) ) {
			// Without cURL the connection cannot be pinned, so a rebinding DNS server could win.
			throw HttpException::policy( 'Fetching external URLs needs the PHP cURL extension.' );
		}

		$this->pins[ $url ] = $host . ':443:' . ( str_contains( $pin, ':' ) ? '[' . $pin . ']' : $pin );
		$hook               = array( $this, 'pin_connection' );
		add_action( 'http_api_curl', $hook, 10, 3 );
		try {
			$response = wp_safe_remote_request( $url, $args );
		} finally {
			remove_action( 'http_api_curl', $hook, 10 );
			unset( $this->pins[ $url ] );
		}

		if ( is_wp_error( $response ) ) {
			// The message is escaped where it is shown; here it only loses any secrets.
			$failure = HttpException::transport( Scrubber::shared()->scrub( $response->get_error_message() ) );
			throw $failure;
		}
		return $response;
	}

	/**
	 * Pins a cURL handle to the address that was checked for its URL.
	 *
	 * Hooked to `http_api_curl` only while this client's request runs.
	 *
	 * @since 0.2.0
	 *
	 * @param mixed  $handle The cURL handle.
	 * @param mixed  $args   Request arguments (unused).
	 * @param string $url    The request URL.
	 * @return void
	 */
	public function pin_connection( $handle, $args, $url ): void {
		unset( $args );
		if ( $handle instanceof \CurlHandle && isset( $this->pins[ $url ] ) ) {
			curl_setopt( $handle, CURLOPT_RESOLVE, array( $this->pins[ $url ] ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- pinning has no WordPress API.
		}
	}

	/**
	 * Builds the response and applies the public-fetch type rule.
	 *
	 * @since 0.2.0
	 *
	 * @param array<string, mixed> $response The WordPress response.
	 * @param int                  $status   The status code.
	 * @param string               $url      The final URL.
	 * @return Response The response.
	 * @throws HttpException When a public fetch returns a type other than HTML or an image.
	 */
	private function build_response( array $response, int $status, string $url ): Response {
		$headers = array();
		foreach ( wp_remote_retrieve_headers( $response ) as $name => $value ) {
			if ( is_array( $value ) ) {
				$value = implode( ', ', array_filter( $value, 'is_string' ) );
			}
			$headers[ strtolower( (string) $name ) ] = is_string( $value ) ? $value : '';
		}

		if ( null === $this->allowed_hosts ) {
			$type = strtolower( trim( explode( ';', $headers['content-type'] ?? '' )[0] ) );
			if ( 'text/html' !== $type && ! str_starts_with( $type, 'image/' ) ) {
				throw HttpException::policy( 'Only web pages and images can be fetched.' );
			}
		}

		return new Response( $status, $headers, wp_remote_retrieve_body( $response ), $url );
	}

	/**
	 * The response size cap for this mode.
	 *
	 * @since 0.2.0
	 *
	 * @return int Bytes.
	 */
	private function max_bytes(): int {
		return null === $this->allowed_hosts ? self::PUBLIC_MAX_BYTES : self::API_MAX_BYTES;
	}
}
