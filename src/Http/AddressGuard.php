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
 * IPv4 is checked against a list of ranges that are not public. IPv6 is
 * public only inside its global unicast space, less the parts of it that
 * are not public, unless it embeds an IPv4 address that is checked instead.
 *
 * @since 0.2.0
 * @since 2.4.0 IPv6 outside global unicast is never public.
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
	 * IPv6's global unicast space, the only part of it in use on the public internet.
	 *
	 * Everything outside it is loopback, unspecified, reserved, unique local,
	 * link-local, multicast or not yet assigned, and so never public. Until
	 * the fourth review IPv6 was checked against a list of such ranges, and
	 * reserved space the list did not name passed, such as the IPv4-translated
	 * form `::ffff:0:10.0.0.1`.
	 *
	 * @since 2.4.0
	 * @var string
	 */
	private const GLOBAL_V6 = '2000::/3';

	/**
	 * Parts of the global unicast space that are not public.
	 *
	 * @since 0.2.0
	 * @since 2.4.0 Only ranges inside the global unicast space; adds the documentation range 3fff::/20.
	 * @var list<string>
	 */
	private const BLOCKED_V6 = array(
		'2001::/23',
		'2001:db8::/32',
		'2002::/16',
		'3fff::/20',
	);

	/**
	 * IPv6 prefixes whose last 32 bits are an IPv4 address to check instead.
	 *
	 * NAT64's local-use prefix, 64:ff9b:1::/48, is not one of them: each
	 * network chooses where the IPv4 address sits inside it, so the last 32
	 * bits may be a public address while the one the network reaches is
	 * private. Being outside global unicast, it is refused (fourth review).
	 *
	 * @since 0.2.0
	 * @since 2.4.0 No longer 64:ff9b:1::/48.
	 * @var list<string>
	 */
	private const EMBEDS_V4 = array(
		'::ffff:0:0/96',
		'64:ff9b::/96',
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
		if ( ! self::in_cidr( $packed, self::GLOBAL_V6 ) ) {
			return false;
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
