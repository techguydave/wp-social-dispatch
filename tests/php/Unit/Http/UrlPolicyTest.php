<?php
/**
 * Unit tests for UrlPolicy.
 *
 * @package SocialDispatch\Tests
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Unit\Http;

use PHPUnit\Framework\TestCase;
use SocialDispatch\Http\HttpException;
use SocialDispatch\Http\UrlPolicy;

/**
 * Protects section 8: HTTPS only, standard port, no credentials, allowlisted hosts.
 *
 * @since 0.2.0
 * @covers \SocialDispatch\Http\UrlPolicy
 * @covers \SocialDispatch\Http\HttpException
 */
final class UrlPolicyTest extends TestCase {

	/**
	 * Rule: allowlist mode accepts exactly the listed hosts.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_allowlist_mode(): void {
		$hosts = array( 'graph.facebook.com' );
		$this->assertSame( 'graph.facebook.com', UrlPolicy::host_of( 'HTTPS://GRAPH.facebook.com/v27.0/me', $hosts ) );
		$this->assertSame( 'graph.facebook.com', UrlPolicy::host_of( 'https://graph.facebook.com:443/x', $hosts ) );
		foreach ( array( 'https://evil.com/', 'https://graph.facebook.com.evil.com/', 'https://facebook.com/', 'https://31.13.71.1/' ) as $url ) {
			$this->assert_refused( $url, $hosts );
		}
	}

	/**
	 * Rule: URLs that break the shape rules are refused in both modes.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_shape_rules(): void {
		$bad = array(
			'http://example.com/',
			'ftp://example.com/',
			'https://user:pw@example.com/',
			'https://user@example.com/',
			'https://example.com:8443/',
			'https://example.com/ space',
			"https://example.com/\n",
			'https:///nohost',
			'not a url',
			'https://' . str_repeat( 'a', 2050 ) . '.com/',
			'https://-bad-.com/',
			'https://localhost/',
			'https://example.123/',
		);
		foreach ( $bad as $url ) {
			$this->assert_refused( $url, null );
			$this->assert_refused( $url, array( 'example.com' ) );
		}
	}

	/**
	 * Rule (threat 13, third review): a host spelt with a closing dot is refused in both modes.
	 *
	 * It names the same host, and until 2.0.1 the dot was dropped. But cURL looks
	 * that spelling up by itself, so the request left without the address the
	 * client had checked for the name.
	 *
	 * @since 2.0.1
	 *
	 * @return void
	 */
	public function test_closing_dot_is_refused(): void {
		foreach ( array( 'https://example.com./', 'https://EXAMPLE.com./page', 'https://example.com.:443/', 'https://example.com../', 'https://8.8.8.8./' ) as $url ) {
			$this->assert_refused( $url, null );
			$this->assert_refused( $url, array( 'example.com' ) );
			$this->assert_refused( $url, array( 'example.com.' ) );
		}
		$this->assertSame( 'example.com', UrlPolicy::host_of( 'https://example.com/', array( 'example.com' ) ) );
	}

	/**
	 * Rule: public-fetch mode accepts public hosts and public IP literals only.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_public_mode(): void {
		$this->assertSame( 'example.com', UrlPolicy::host_of( 'https://Example.com/page?x=1', null ) );
		$this->assertSame( 'pds.example-host.social', UrlPolicy::host_of( 'https://pds.example-host.social/xrpc', null ) );
		$this->assertSame( '8.8.8.8', UrlPolicy::host_of( 'https://8.8.8.8/', null ) );
		$this->assertSame( '2606:4700::1111', UrlPolicy::host_of( 'https://[2606:4700::1111]/', null ) );
		$this->assert_refused( 'https://127.0.0.1/', null );
		$this->assert_refused( 'https://[::1]/', null );
		$this->assert_refused( 'https://169.254.169.254/latest/meta-data', null );
	}

	/**
	 * Asserts that a URL is refused as a policy breach.
	 *
	 * @since 0.2.0
	 *
	 * @param string        $url   The URL.
	 * @param string[]|null $hosts The allowlist.
	 * @return void
	 */
	private function assert_refused( string $url, ?array $hosts ): void {
		try {
			UrlPolicy::host_of( $url, $hosts );
			$this->fail( 'Accepted ' . $url );
		} catch ( HttpException $e ) {
			$this->assertSame( HttpException::POLICY, $e->kind, $url );
		}
	}
}
