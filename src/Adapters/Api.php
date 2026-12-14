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
	public function send( string $method, string $url, array $options = array() ): Response|Failure {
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
	public function json( string $method, string $url, array $payload, array $headers = array() ): Response|Failure {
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
			$wait = $response->header( 'retry-after' );
			return Failure::retryable( $message, is_numeric( $wait ) ? max( 1, (int) ceil( (float) $wait ) ) : null );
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
