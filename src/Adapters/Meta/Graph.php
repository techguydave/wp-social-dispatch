<?php
/**
 * Calls Meta's Graph-style APIs.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Adapters\Meta;

use SocialDispatch\Adapters\Api;
use SocialDispatch\Adapters\Data;
use SocialDispatch\Adapters\Failure;
use SocialDispatch\Http\Requester;
use SocialDispatch\Http\Response;

/**
 * One place that knows how Facebook, Instagram and Threads take requests and report errors.
 *
 * The three APIs share a shape: form-encoded parameters, an access token,
 * and an `error` object with a numeric code. This class sends the request
 * and turns Meta's error codes into the three kinds of failure the queue
 * understands (ARCHITECTURE.md section 5).
 *
 * @since 0.2.0
 */
final class Graph {

	/**
	 * How long to wait after a rate limit when Meta does not say, in seconds.
	 *
	 * @since 0.2.0
	 * @var int
	 */
	private const RATE_WAIT = 900;

	/**
	 * The longest token lifetime Meta is taken at its word for, in seconds: ten years.
	 *
	 * Meta's tokens last 60 days. A much larger figure would give an expiry
	 * date that PHP or the database cannot hold.
	 *
	 * @since 2.0.0
	 * @var int
	 */
	public const LIFE_MAX = 315360000;

	/**
	 * Error codes that mean the token no longer works or lacks a permission, so the account must be reconnected.
	 *
	 * 190 is an invalid or expired token, 102 a dead session, 10 and 200 to
	 * 299 a missing permission.
	 *
	 * @since 0.2.0
	 * @var list<int>
	 */
	private const AUTH_CODES = array( 10, 102, 190 );

	/**
	 * Error codes that mean "too many calls": app, user, Page, custom and business-use-case limits.
	 *
	 * @since 0.2.0
	 * @var list<int>
	 */
	private const RATE_CODES = array( 4, 17, 32, 341, 613, 80001, 80002, 80006 );

	/**
	 * Error codes Meta describes as temporary.
	 *
	 * @since 0.2.0
	 * @var list<int>
	 */
	private const TEMPORARY_CODES = array( 1, 2 );

	/**
	 * Transport wrapper.
	 *
	 * @since 0.2.0
	 * @var Api
	 */
	private readonly Api $api;

	/**
	 * Sets up the caller.
	 *
	 * @since 0.2.0
	 *
	 * @param Requester $http   The guarded HTTP client.
	 * @param string    $base   Base URL ending in a slash, such as https://graph.facebook.com/v27.0/.
	 * @param bool      $bearer True to send the token in an Authorization header; false to send it as the access_token parameter, which is the only way Threads documents.
	 */
	public function __construct( Requester $http, private readonly string $base, private readonly bool $bearer = true ) {
		$this->api = new Api( $http );
	}

	/**
	 * Sends a request and returns the raw answer.
	 *
	 * @since 0.2.0
	 *
	 * @param string                $method HTTP method.
	 * @param string                $path   Path below the base URL.
	 * @param array<string, string> $params Parameters: the query for GET and DELETE, the form body for POST.
	 * @param string                $token  Access token; empty for calls that carry their own credentials.
	 * @return Response|Failure The response, or why there is none.
	 */
	public function call( string $method, string $path, #[\SensitiveParameter] array $params = array(), #[\SensitiveParameter] string $token = '' ): Response|Failure {
		$headers = array();
		if ( '' !== $token && $this->bearer ) {
			$headers['Authorization'] = 'Bearer ' . $token;
		} elseif ( '' !== $token ) {
			$params['access_token'] = $token;
		}

		$url = $this->base . ltrim( $path, '/' );
		if ( 'POST' === $method ) {
			return $this->api->send(
				$method,
				$url,
				array(
					'headers' => $headers,
					'body'    => $params,
				)
			);
		}
		if ( array() !== $params ) {
			$url .= '?' . http_build_query( $params, '', '&', PHP_QUERY_RFC3986 );
		}
		return $this->api->send( $method, $url, array( 'headers' => $headers ) );
	}

	/**
	 * Sends a request and returns the decoded answer of a successful one.
	 *
	 * @since 0.2.0
	 *
	 * @param string                $method HTTP method.
	 * @param string                $path   Path below the base URL.
	 * @param array<string, string> $params Parameters.
	 * @param string                $token  Access token.
	 * @return array<mixed>|Failure The JSON body, or why there is none.
	 */
	public function data( string $method, string $path, #[\SensitiveParameter] array $params = array(), #[\SensitiveParameter] string $token = '' ): array|Failure {
		$response = $this->call( $method, $path, $params, $token );
		if ( $response instanceof Failure ) {
			return $response;
		}
		$body = $response->json();
		if ( ! $response->ok() || null === $body || array() !== Data::arr( $body, 'error' ) ) {
			return self::failure( $response );
		}
		return $body;
	}

	/**
	 * Meta's error code in a response.
	 *
	 * @since 0.2.0
	 *
	 * @param Response $response The response.
	 * @return int The code; 0 when there is none.
	 */
	public static function code( Response $response ): int {
		return Data::int( $response->json(), 'error', 'code' );
	}

	/**
	 * Meta's error subcode in a response.
	 *
	 * @since 0.2.0
	 *
	 * @param Response $response The response.
	 * @return int The subcode; 0 when there is none.
	 */
	public static function subcode( Response $response ): int {
		return Data::int( $response->json(), 'error', 'error_subcode' );
	}

	/**
	 * Classifies a response that is not a success.
	 *
	 * @since 0.2.0
	 *
	 * @param Response $response The response.
	 * @return Failure What kind of failure it is, with Meta's own message.
	 */
	public static function failure( Response $response ): Failure {
		$body   = $response->json();
		$code   = self::code( $response );
		$detail = Data::str( $body, 'error', 'error_user_msg' );
		$detail = '' === $detail ? Data::str( $body, 'error', 'message' ) : $detail;
		// The OAuth endpoints of Threads use a flat shape.
		$detail  = '' === $detail ? Data::str( $body, 'error_message' ) : $detail;
		$message = Api::message( $response->status, $detail );

		if ( in_array( $code, self::AUTH_CODES, true ) || ( $code >= 200 && $code <= 299 ) ) {
			return Failure::auth( $message );
		}
		if ( in_array( $code, self::RATE_CODES, true ) || 429 === $response->status ) {
			return Failure::retryable( $message, self::wait( $response ) );
		}
		$transient = Data::arr( $body, 'error' )['is_transient'] ?? false;
		if ( true === $transient || in_array( $code, self::TEMPORARY_CODES, true ) || $response->status >= 500 ) {
			return Failure::retryable( $message );
		}
		return 0 === $code ? Api::failure( $response, $detail ) : Failure::permanent( $message );
	}

	/**
	 * The lifetime Meta states for a token it has just issued.
	 *
	 * @since 2.0.0
	 *
	 * @param array<mixed>|null $answer The answer that carries the token.
	 * @return int Seconds, at most LIFE_MAX; 0 when Meta states none.
	 */
	public static function token_life( ?array $answer ): int {
		return max( 0, min( self::LIFE_MAX, Data::int( $answer, 'expires_in' ) ) );
	}

	/**
	 * How long Meta says to wait after a rate limit.
	 *
	 * The X-Business-Use-Case-Usage header holds, per business object, a
	 * list of usage records with `estimated_time_to_regain_access` in
	 * minutes; X-App-Usage has no such figure.
	 *
	 * @since 0.2.0
	 *
	 * @param Response $response The response.
	 * @return int Seconds to wait.
	 */
	private static function wait( Response $response ): int {
		$minutes = 0;
		$usage   = json_decode( $response->header( 'x-business-use-case-usage' ) ?? '', true );
		foreach ( is_array( $usage ) ? $usage : array() as $records ) {
			foreach ( is_array( $records ) ? $records : array() as $record ) {
				$minutes = max( $minutes, Data::int( is_array( $record ) ? $record : null, 'estimated_time_to_regain_access' ) );
			}
		}
		// Multiplied as a float: Meta's figure times sixty need not fit an integer (threat 22).
		return $minutes > 0 ? ( Api::wait( (float) $minutes * MINUTE_IN_SECONDS ) ?? self::RATE_WAIT ) : self::RATE_WAIT;
	}
}
