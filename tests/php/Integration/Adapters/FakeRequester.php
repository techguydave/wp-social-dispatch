<?php
/**
 * A scripted HTTP transport for adapter tests.
 *
 * @package SocialDispatch\Tests
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Integration\Adapters;

use SocialDispatch\Http\HttpException;
use SocialDispatch\Http\Requester;
use SocialDispatch\Http\Response;

/**
 * Answers requests from a queue and records what was asked, so nothing leaves the test.
 *
 * @since 0.2.0
 */
final class FakeRequester implements Requester {

	/**
	 * Requests seen, in order.
	 *
	 * @since 0.2.0
	 * @var list<array{method: string, url: string, headers: array<string, string>, body: string|array<string, mixed>|null, upload: bool}>
	 */
	public array $requests = array();

	/**
	 * Answers still to give, in order, and what happens meanwhile.
	 *
	 * @since 0.2.0
	 * @since 2.4.0 Also holds what happens while the platform is asked.
	 * @var list<Response|HttpException|\Closure(): void>
	 */
	private array $queue = array();

	/**
	 * Queues a JSON answer.
	 *
	 * @since 0.2.0
	 *
	 * @param int                   $status  HTTP status.
	 * @param array<mixed>|string   $body    Body; arrays are JSON-encoded.
	 * @param array<string, string> $headers Response headers, lower-case names.
	 * @return self This object.
	 */
	public function answer( int $status, array|string $body = array(), array $headers = array() ): self {
		$this->queue[] = new Response( $status, $headers, is_array( $body ) ? (string) wp_json_encode( $body ) : $body, 'https://example.test/' );
		return $this;
	}

	/**
	 * Queues a failure to connect.
	 *
	 * @since 0.2.0
	 *
	 * @return self This object.
	 */
	public function fail(): self {
		$this->queue[] = HttpException::transport( 'Connection timed out.' );
		return $this;
	}

	/**
	 * Queues something that happens while the platform is asked, before the next answer is given.
	 *
	 * It stands for another request changing the site in the meantime, as a
	 * person acting on another screen does.
	 *
	 * @since 2.4.0
	 *
	 * @param \Closure $run What happens.
	 * @return self This object.
	 *
	 * @phpstan-param \Closure(): void $run
	 */
	public function meanwhile( \Closure $run ): self {
		$this->queue[] = $run;
		return $this;
	}

	/**
	 * Gives the next queued answer.
	 *
	 * @since 0.2.0
	 *
	 * @param string                                                                                    $method  HTTP method.
	 * @param string                                                                                    $url     URL.
	 * @param array{headers?: array<string, string>, body?: string|array<string, mixed>, upload?: bool} $options Options.
	 * @return Response The answer.
	 *
	 * @throws HttpException When a failure was queued, or nothing was.
	 */
	public function request( string $method, string $url, array $options = array() ): Response {
		$this->requests[] = array(
			'method'  => $method,
			'url'     => $url,
			'headers' => $options['headers'] ?? array(),
			'body'    => $options['body'] ?? null,
			'upload'  => $options['upload'] ?? false,
		);
		$next             = array_shift( $this->queue );
		while ( $next instanceof \Closure ) {
			$next();
			$next = array_shift( $this->queue );
		}
		if ( null === $next ) {
			$unexpected = HttpException::policy( 'Unexpected request in a test.' );
			throw $unexpected;
		}
		if ( $next instanceof HttpException ) {
			throw $next;
		}
		return $next;
	}

	/**
	 * Reads a recorded request's body as text.
	 *
	 * @since 0.2.0
	 *
	 * @param int $index Which request, from 0.
	 * @return string The body; empty when there was none or it was not a string.
	 */
	public function body( int $index ): string {
		$body = $this->requests[ $index ]['body'] ?? null;
		return is_string( $body ) ? $body : '';
	}

	/**
	 * Reads a recorded request's JSON body.
	 *
	 * @since 0.2.0
	 *
	 * @param int $index Which request, from 0.
	 * @return array<mixed> The decoded body; empty when it was not JSON.
	 */
	public function json( int $index ): array {
		$body    = $this->requests[ $index ]['body'] ?? null;
		$decoded = is_string( $body ) ? json_decode( $body, true ) : null;
		return is_array( $decoded ) ? $decoded : array();
	}

	/**
	 * Reads one value from deep inside a recorded request's JSON body.
	 *
	 * @since 0.2.0
	 *
	 * @param int        $index   Which request, from 0.
	 * @param string|int ...$path Keys to follow.
	 * @return mixed The value; null when the path does not exist.
	 */
	public function dig( int $index, string|int ...$path ): mixed {
		$value = $this->json( $index );
		foreach ( $path as $key ) {
			if ( ! is_array( $value ) || ! array_key_exists( $key, $value ) ) {
				return null;
			}
			$value = $value[ $key ];
		}
		return $value;
	}

	/**
	 * Reads a recorded request's form parameters.
	 *
	 * @since 0.2.0
	 *
	 * @param int $index Which request, from 0.
	 * @return array<string, mixed> The parameters; empty when the body was not a form.
	 */
	public function form( int $index ): array {
		$body = $this->requests[ $index ]['body'] ?? null;
		return is_array( $body ) ? $body : array();
	}

	/**
	 * Describes a recorded request as "METHOD url".
	 *
	 * @since 0.2.0
	 *
	 * @param int $index Which request, from 0.
	 * @return string The line; empty when there was no such request.
	 */
	public function line( int $index ): string {
		return isset( $this->requests[ $index ] ) ? $this->requests[ $index ]['method'] . ' ' . $this->requests[ $index ]['url'] : '';
	}

	/**
	 * Reads one header of a recorded request.
	 *
	 * @since 0.2.0
	 *
	 * @param int    $index Which request, from 0.
	 * @param string $name  The header's name.
	 * @return string Its value; empty when absent.
	 */
	public function header( int $index, string $name ): string {
		return $this->requests[ $index ]['headers'][ $name ] ?? '';
	}
}
