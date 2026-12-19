<?php
/**
 * Unit tests for AddressGuard.
 *
 * @package SocialDispatch\Tests
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Unit\Http;

use PHPUnit\Framework\TestCase;
use SocialDispatch\Http\AddressGuard;

/**
 * Protects threat 13 (SSRF): only public addresses are reachable.
 *
 * @since 0.2.0
 * @covers \SocialDispatch\Http\AddressGuard
 */
final class AddressGuardTest extends TestCase {

	/**
	 * Addresses and whether they are public.
	 *
	 * @since 0.2.0
	 *
	 * @return array<string, array{0: string, 1: bool}> Cases.
	 */
	public static function addresses(): array {
		$cases = array(
			'8.8.8.8'                   => true,
			'1.1.1.1'                   => true,
			'172.32.0.1'                => true,
			'100.128.0.1'               => true,
			'2606:4700::1111'           => true,
			'2001:4860:4860::8888'      => true,
			'::ffff:8.8.8.8'            => true,
			'64:ff9b::808:808'          => true,
			'2a00:1450:4001:80b::200e'  => true,
			'10.1.2.3'                  => false,
			'172.16.0.1'                => false,
			'172.31.255.255'            => false,
			'192.168.1.1'               => false,
			'127.0.0.1'                 => false,
			'0.0.0.0'                   => false,
			'100.64.0.1'                => false,
			'100.127.255.255'           => false,
			'169.254.169.254'           => false,
			'192.0.0.170'               => false,
			'192.0.2.1'                 => false,
			'198.18.0.1'                => false,
			'198.19.255.255'            => false,
			'198.51.100.1'              => false,
			'203.0.113.1'               => false,
			'224.0.0.1'                 => false,
			'239.255.255.255'           => false,
			'240.0.0.1'                 => false,
			'255.255.255.255'           => false,
			'::1'                       => false,
			'::'                        => false,
			'::127.0.0.1'               => false,
			'::ffff:127.0.0.1'          => false,
			'::ffff:169.254.169.254'    => false,
			'64:ff9b::a00:1'            => false,
			'64:ff9b:1::a00:1'          => false,
			'64:ff9b:1::808:808'        => false,
			'64:ff9b:1:a00:0:1:808:808' => false,
			'::ffff:0:a00:1'            => false,
			'::ffff:0:808:808'          => false,
			'3fff::1'                   => false,
			'5f00::1'                   => false,
			'4000::1'                   => false,
			'fe80::1'                   => false,
			'fc00::1'                   => false,
			'fd12:3456::1'              => false,
			'fec0::1'                   => false,
			'ff02::1'                   => false,
			'2001:db8::1'               => false,
			'2001::1'                   => false,
			'2002:7f00:1::'             => false,
			'100::1'                    => false,
			'[::1]'                     => false,
			'localhost'                 => false,
			''                          => false,
			'999.1.1.1'                 => false,
		);
		$out   = array();
		foreach ( $cases as $ip => $expected ) {
			$out[ '' === $ip ? 'empty' : $ip ] = array( (string) $ip, $expected );
		}
		return $out;
	}

	/**
	 * Threat 13: private, loopback, link-local, CGNAT, multicast, reserved and mapped forms are refused; IPv6 is public only inside global unicast, and NAT64's local-use prefix, where the IPv4 address may sit anywhere, never is (fourth review).
	 *
	 * @since 0.2.0
	 * @since 2.4.0 IPv6 outside global unicast, and NAT64's local-use prefix.
	 * @dataProvider addresses
	 *
	 * @param string $ip     The address.
	 * @param bool   $expected Whether it is public.
	 * @return void
	 */
	public function test_is_public( string $ip, bool $expected ): void {
		$this->assertSame( $expected, AddressGuard::is_public( $ip ) );
	}
}
