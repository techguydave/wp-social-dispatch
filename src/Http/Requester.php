<?php
/**
 * The outbound request contract adapters depend on.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Http;

/**
 * Sends one guarded HTTPS request.
 *
 * Adapters take this instead of the Client class so tests can hand them
 * canned responses. The only production implementation is Client, which
 * enforces section 8 of docs/ARCHITECTURE.md.
 *
 * @since 0.2.0
 */
interface Requester {

	/**
	 * Sends a request.
	 *
	 * @since 0.2.0
	 *
	 * @param string                                                                                    $method  HTTP method.
	 * @param string                                                                                    $url     HTTPS URL.
	 * @param array{headers?: array<string, string>, body?: string|array<string, mixed>, upload?: bool} $options Headers, body, and whether this is an upload (longer timeout).
	 * @return Response The response, whatever its status.
	 *
	 * @throws HttpException When the URL is refused or the request cannot be sent.
	 */
	public function request( string $method, #[\SensitiveParameter] string $url, #[\SensitiveParameter] array $options = array() ): Response;
}
