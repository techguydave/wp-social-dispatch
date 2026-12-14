<?php
/**
 * Decides whether an IP address is on the public internet.
 *
 * See docs/ARCHITECTURE.md, section 8 and threat 13 (SSRF): every address a host
 * resolves to must be public before the plugin connects to it.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Http;

/**
 * Rejects private, loopback, link-local, CGNAT, multicast, reserved and
 * documentation ranges, and IPv6 forms that embed such IPv4 addresses.
 *
 * @since 0.2.0
 */
final class AddressGuard {

	/**
	 * IPv4 ranges that are not public.
	 *
	 * @since 0.2.0
	 * @var list<string>
	 */
	private const BLOCKED_V4 = array(
		'0.0.0.0/8',
		'10.0.0.0/8',
		'100.64.0.0/10',
		'127.0.0.0/8',
		'169.254.0.0/16',
		'172.16.0.0/12',
		'192.0.0.0/24',
		'192.0.2.0/24',
		'192.88.99.0/24',
		'192.168.0.0/16',
		'198.18.0.0/15',
		'198.51.100.0/24',
		'203.0.113.0/24',
		'224.0.0.0/4',
		'240.0.0.0/4',
	);

	/**
	 * IPv6 ranges that are not public, besides the IPv4-embedding ones.
	 *
	 * @since 0.2.0
	 * @var list<string>
	 */
	private const BLOCKED_V6 = array(
		'::/96',
		'100::/64',
		'2001::/23',
		'2001:db8::/32',
		'2002::/16',
		'fc00::/7',
		'fe80::/10',
		'fec0::/10',
		'ff00::/8',
	);

	/**
	 * IPv6 prefixes whose last 32 bits are an IPv4 address to check instead.
	 *
	 * @since 0.2.0
	 * @var list<string>
	 */
	private const EMBEDS_V4 = array(
		'::ffff:0:0/96',
		'64:ff9b::/96',
		'64:ff9b:1::/48',
	);

	/**
	 * Whether an address is public.
	 *
	 * @since 0.2.0
	 *
	 * @param string $ip An IPv4 or IPv6 address.
	 * @return bool False for anything that is not a valid public address.
	 */
	public static function is_public( string $ip ): bool {
		$packed = @inet_pton( trim( $ip, '[]' ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- inet_pton warns on invalid input, which is an expected "no" here.
		if ( false === $packed ) {
			return false;
		}

		if ( 4 === strlen( $packed ) ) {
			foreach ( self::BLOCKED_V4 as $cidr ) {
				if ( self::in_cidr( $packed, $cidr ) ) {
					return false;
				}
			}
			return true;
		}

		foreach ( self::EMBEDS_V4 as $cidr ) {
			if ( self::in_cidr( $packed, $cidr ) ) {
				$v4 = inet_ntop( substr( $packed, 12 ) );
				return false !== $v4 && self::is_public( $v4 );
			}
		}
		foreach ( self::BLOCKED_V6 as $cidr ) {
			if ( self::in_cidr( $packed, $cidr ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether a packed address is inside a CIDR range of the same family.
	 *
	 * @since 0.2.0
	 *
	 * @param string $packed A packed address from inet_pton().
	 * @param string $cidr   A range such as "10.0.0.0/8".
	 * @return bool True when inside.
	 */
	private static function in_cidr( string $packed, string $cidr ): bool {
		list( $base, $bits ) = explode( '/', $cidr );
		$range               = inet_pton( $base );
		if ( false === $range || strlen( $range ) !== strlen( $packed ) ) {
			return false;
		}
		$bits  = (int) $bits;
		$bytes = intdiv( $bits, 8 );
		if ( substr( $packed, 0, $bytes ) !== substr( $range, 0, $bytes ) ) {
			return false;
		}
		$rest = $bits % 8;
		if ( 0 === $rest ) {
			return true;
		}
		$mask = ( 0xff << ( 8 - $rest ) ) & 0xff;
		return ( ord( $packed[ $bytes ] ) & $mask ) === ( ord( $range[ $bytes ] ) & $mask );
	}
}
