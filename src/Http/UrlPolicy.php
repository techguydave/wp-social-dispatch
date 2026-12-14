<?php
/**
 * Checks the shape of a URL before any request is made.
 *
 * docs/ARCHITECTURE.md, section 8: HTTPS only, the standard port, no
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
	 * @param string            $url           The URL.
	 * @param list<string>|null $allowed_hosts Exact host names allowed, or null for public-fetch mode.
	 * @return string The host, lower-cased, without brackets.
	 * @throws HttpException When the URL breaks a rule.
	 */
	public static function host_of( string $url, ?array $allowed_hosts ): string {
		if ( strlen( $url ) > 2048 || 1 === preg_match( '/[\x00-\x20\x7f]/', $url ) ) {
			throw new HttpException( HttpException::POLICY, 'The URL is not valid.' );
		}
		$parts = parse_url( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- wp_parse_url() is a thin wrapper and this class must run without WordPress in unit tests.
		if ( ! is_array( $parts ) || ! isset( $parts['scheme'], $parts['host'] ) ) {
			throw new HttpException( HttpException::POLICY, 'The URL is not valid.' );
		}
		if ( 'https' !== strtolower( $parts['scheme'] ) ) {
			throw new HttpException( HttpException::POLICY, 'Only HTTPS URLs are allowed.' );
		}
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			throw new HttpException( HttpException::POLICY, 'URLs with credentials are not allowed.' );
		}
		if ( isset( $parts['port'] ) && 443 !== $parts['port'] ) {
			throw new HttpException( HttpException::POLICY, 'Only the standard HTTPS port is allowed.' );
		}

		$host = rtrim( strtolower( trim( $parts['host'], '[]' ) ), '.' );
		$ip   = false !== filter_var( $host, FILTER_VALIDATE_IP );

		if ( null !== $allowed_hosts ) {
			if ( $ip || ! in_array( $host, $allowed_hosts, true ) ) {
				throw new HttpException( HttpException::POLICY, 'This host is not allowed for this platform.' );
			}
			return $host;
		}

		if ( $ip ) {
			if ( ! AddressGuard::is_public( $host ) ) {
				throw new HttpException( HttpException::POLICY, 'The address is not on the public internet.' );
			}
			return $host;
		}
		if ( 1 !== preg_match( '/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$/', $host ) ) {
			throw new HttpException( HttpException::POLICY, 'The host name is not valid.' );
		}
		return $host;
	}
}
