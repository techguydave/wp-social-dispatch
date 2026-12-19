<?php
/**
 * Shared plumbing for adapters' HTTP calls.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Adapters;

use SocialDispatch\Crypto\Scrubber;
use SocialDispatch\Http\HttpException;
use SocialDispatch\Http\Requester;
use SocialDispatch\Http\Response;

/**
 * Sends a request and turns what can go wrong into a Failure.
 *
 * @since 0.2.0
 */
final class Api {

	/**
	 * Longest platform message kept in an error.
	 *
	 * @since 0.2.0
	 * @var int
	 */
	private const MESSAGE_LENGTH = 300;

	/**
	 * The longest wait a platform is taken at its word for, in seconds: a week.
	 *
	 * The queue gives up long before (docs/ARCHITECTURE.md, section 5), so a
	 * longer wait changes nothing, and the bound keeps a number of any size an
	 * integer.
	 *
	 * @since 2.0.0
	 * @var int
	 */
	public const WAIT_MAX = 604800;

	/**
	 * Builds the helper.
	 *
	 * @since 0.2.0
	 *
	 * @param Requester $http The guarded client, bound to the platform's hosts.
	 */
	public function __construct( private readonly Requester $http ) {
	}

	/**
	 * Sends a request.
	 *
	 * @since 0.2.0
	 *
	 * @param string                                                                                    $method  HTTP method.
	 * @param string                                                                                    $url     HTTPS URL.
	 * @param array{headers?: array<string, string>, body?: string|array<string, mixed>, upload?: bool} $options Request options.
	 * @return Response|Failure The response, whatever its status, or why nothing came back.
	 */
	public function send( string $method, #[\SensitiveParameter] string $url, #[\SensitiveParameter] array $options = array() ): Response|Failure {
		try {
			return $this->http->request( $method, $url, $options );
		} catch ( HttpException $e ) {
			if ( HttpException::POLICY === $e->kind ) {
				return Failure::permanent( $e->getMessage() );
			}
			return Failure::retryable( __( 'The platform could not be reached. This will be tried again.', 'social-dispatch' ) );
		}
	}

	/**
	 * Sends a JSON body.
	 *
	 * @since 0.2.0
	 *
	 * @param string                $method  HTTP method.
	 * @param string                $url     HTTPS URL.
	 * @param array<string, mixed>  $payload The body.
	 * @param array<string, string> $headers Extra headers.
	 * @return Response|Failure The response or failure.
	 */
	public function json( string $method, #[\SensitiveParameter] string $url, #[\SensitiveParameter] array $payload, #[\SensitiveParameter] array $headers = array() ): Response|Failure {
		$body = wp_json_encode( $payload );
		return $this->send(
			$method,
			$url,
			array(
				'headers' => array( 'Content-Type' => 'application/json' ) + $headers,
				'body'    => false === $body ? '{}' : $body,
			)
		);
	}

	/**
	 * Reads a wait a platform states in seconds, with or without a fraction.
	 *
	 * @since 2.0.0
	 *
	 * @param mixed $stated The number as the platform gave it, in a header or a body.
	 * @return int|null Whole seconds, from 1 to WAIT_MAX; null when it is not a number.
	 */
	public static function wait( mixed $stated ): ?int {
		$seconds = is_numeric( $stated ) ? (float) $stated : NAN;
		if ( is_nan( $seconds ) ) {
			return null;
		}
		// Bounded while it is still a float: a platform's number can be beyond PHP's integers, where a cast gives an integer that means nothing (threat 22).
		return (int) max( 1.0, min( (float) self::WAIT_MAX, ceil( $seconds ) ) );
	}

	/**
	 * Classifies an unsuccessful response by its status (section 5).
	 *
	 * @since 0.2.0
	 *
	 * @param Response $response The response.
	 * @param string   $detail   What the platform said, untrusted.
	 * @return Failure The failure.
	 */
	public static function failure( Response $response, string $detail ): Failure {
		$message = self::message( $response->status, $detail );
		if ( 429 === $response->status ) {
			return Failure::retryable( $message, self::wait( $response->header( 'retry-after' ) ) );
		}
		if ( $response->status >= 500 || 408 === $response->status ) {
			return Failure::retryable( $message );
		}
		if ( 401 === $response->status ) {
			return Failure::auth( $message );
		}
		return Failure::permanent( $message );
	}

	/**
	 * Builds a user-safe sentence from a status and the platform's own words.
	 *
	 * The platform's text is untrusted (threat 11): it is stripped of markup
	 * and secrets and cut short here, and escaped again wherever it is shown.
	 *
	 * @since 0.2.0
	 *
	 * @param int    $status HTTP status.
	 * @param string $detail What the platform said.
	 * @return string The message.
	 */
	public static function message( int $status, string $detail ): string {
		$detail = trim( wp_strip_all_tags( Scrubber::shared()->scrub( $detail ), true ) );
		if ( '' === $detail ) {
			/* translators: %d: HTTP status code. */
			return sprintf( __( 'The platform refused the request (HTTP %d).', 'social-dispatch' ), $status );
		}
		/* translators: 1: HTTP status code, 2: the platform's error message. */
		return sprintf( __( 'The platform refused the request (HTTP %1$d): %2$s', 'social-dispatch' ), $status, wp_html_excerpt( $detail, self::MESSAGE_LENGTH, '…' ) );
	}
}
