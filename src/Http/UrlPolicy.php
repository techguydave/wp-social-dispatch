<?php
/**
 * Checks the shape of a URL before any request is made.
 *
 * See docs/ARCHITECTURE.md, section 8: HTTPS only, the standard port, no
 * credentials in the URL, and (in allowlist mode) a host on the adapter's list.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Http;

/**
 * Parses and validates outbound URLs.
 *
 * @since 0.2.0
 */
final class UrlPolicy {

	/**
	 * Validates a URL and returns its lower-case host.
	 *
	 * @since 0.2.0
	 *
	 * @param string        $url           The URL.
	 * @param string[]|null $allowed_hosts Exact host names allowed, or null for public-fetch mode.
	 * @return string The host, lower-cased, without brackets.
	 * @throws HttpException When the URL breaks a rule.
	 */
	public static function host_of( string $url, ?array $allowed_hosts ): string {
		if ( strlen( $url ) > 2048 || 1 === preg_match( '/[\x00-\x20\x7f]/', $url ) ) {
			throw HttpException::policy( 'The URL is not valid.' );
		}
		$parts = parse_url( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- wp_parse_url() is a thin wrapper and this class must run without WordPress in unit tests.
		if ( ! is_array( $parts ) || ! isset( $parts['scheme'], $parts['host'] ) ) {
			throw HttpException::policy( 'The URL is not valid.' );
		}
		if ( 'https' !== strtolower( $parts['scheme'] ) ) {
			throw HttpException::policy( 'Only HTTPS URLs are allowed.' );
		}
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			throw HttpException::policy( 'URLs with credentials are not allowed.' );
		}
		if ( isset( $parts['port'] ) && 443 !== $parts['port'] ) {
			throw HttpException::policy( 'Only the standard HTTPS port is allowed.' );
		}

		$host = strtolower( trim( $parts['host'], '[]' ) );
		// A closing dot names the same host, and until 2.0.1 it was dropped here. But cURL looks that spelling up by itself, past the address the client checked for the name (Client::send()), so it is refused.
		if ( str_ends_with( $host, '.' ) ) {
			throw HttpException::policy( 'The host name is not valid.' );
		}
		$ip = false !== filter_var( $host, FILTER_VALIDATE_IP );

		if ( null !== $allowed_hosts ) {
			if ( $ip || ! in_array( $host, $allowed_hosts, true ) ) {
				throw HttpException::policy( 'This host is not allowed for this platform.' );
			}
			return $host;
		}

		if ( $ip ) {
			if ( ! AddressGuard::is_public( $host ) ) {
				throw HttpException::policy( 'The address is not on the public internet.' );
			}
			return $host;
		}
		if ( 1 !== preg_match( '/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$/', $host ) ) {
			throw HttpException::policy( 'The host name is not valid.' );
		}
		return $host;
	}
}
