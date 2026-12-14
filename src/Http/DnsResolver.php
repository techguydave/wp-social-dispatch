<?php
/**
 * Resolves host names for the guarded client.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Http;

/**
 * Looks up a host's IPv4 and IPv6 addresses.
 *
 * @since 0.2.0
 */
interface DnsResolver {

	/**
	 * Returns every address the host resolves to.
	 *
	 * @since 0.2.0
	 *
	 * @param string $host A host name.
	 * @return list<string> Addresses; empty when it does not resolve.
	 */
	public function resolve( string $host ): array;
}
