<?php
/**
 * An HTTP response from the guarded client.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Http;

/**
 * Immutable status, headers and body.
 *
 * @since 0.2.0
 */
final class Response {

	/**
	 * Builds the response.
	 *
	 * @since 0.2.0
	 *
	 * @param int                   $status  HTTP status code.
	 * @param array<string, string> $headers Headers with lower-case names.
	 * @param string                $body    Body, at most the client's size cap.
	 * @param string                $url     The final URL, after redirects.
	 */
	public function __construct(
		public readonly int $status,
		#[\SensitiveParameter] public readonly array $headers,
		#[\SensitiveParameter] public readonly string $body,
		#[\SensitiveParameter] public readonly string $url,
	) {
	}

	/**
	 * Returns a header.
	 *
	 * @since 0.2.0
	 *
	 * @param string $name Header name, any case.
	 * @return string|null The value, or null when absent.
	 */
	public function header( string $name ): ?string {
		return $this->headers[ strtolower( $name ) ] ?? null;
	}

	/**
	 * Decodes a JSON body to arrays, never objects.
	 *
	 * Threat 22: platform responses are decoded to plain arrays and checked by
	 * the caller before anything is stored.
	 *
	 * @since 0.2.0
	 *
	 * @return array<mixed>|null The decoded body, or null when it is not a JSON object or array.
	 */
	public function json(): ?array {
		$decoded = json_decode( $this->body, true, 64 );
		return is_array( $decoded ) ? $decoded : null;
	}

	/**
	 * Whether the status is 2xx.
	 *
	 * @since 0.2.0
	 *
	 * @return bool True for success.
	 */
	public function ok(): bool {
		return $this->status >= 200 && $this->status < 300;
	}
}
