<?php
/**
 * DNS resolution through PHP's resolver.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Http;

/**
 * Uses dns_get_record() for A and AAAA records, falling back to gethostbynamel().
 *
 * @since 0.2.0
 */
final class SystemDnsResolver implements DnsResolver {

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.2.0
	 *
	 * @param string $host A host name.
	 * @return list<string> Addresses.
	 */
	#[\Override]
	public function resolve( string $host ): array {
		$ips     = array();
		$records = @dns_get_record( $host, DNS_A | DNS_AAAA ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a failed lookup warns; an empty result is handled below.
		if ( is_array( $records ) ) {
			foreach ( $records as $record ) {
				$ip = $record['ip'] ?? $record['ipv6'] ?? null;
				if ( is_string( $ip ) ) {
					$ips[] = $ip;
				}
			}
		}
		if ( array() === $ips ) {
			$v4 = gethostbynamel( $host );
			if ( is_array( $v4 ) ) {
				$ips = $v4;
			}
		}
		return array_values( array_unique( $ips ) );
	}
}
