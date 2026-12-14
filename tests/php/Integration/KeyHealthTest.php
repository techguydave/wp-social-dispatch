<?php
/**
 * Integration tests for the encryption key's Site Health test.
 *
 * @package SocialDispatch\Tests
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Integration;

use SocialDispatch\Crypto\KeyHealth;
use SocialDispatch\Crypto\KeyRing;
use SocialDispatch\Plugin;
use WP_UnitTestCase;

/**
 * Protects section 7's promise that Site Health says where the key comes from.
 *
 * @since 0.2.0
 * @group integration
 * @covers \SocialDispatch\Crypto\KeyHealth
 * @covers \SocialDispatch\Plugin
 */
final class KeyHealthTest extends WP_UnitTestCase {

	/**
	 * A key derived from full-length, unique salts.
	 *
	 * @since 0.2.0
	 *
	 * @return string The derived key, base64.
	 */
	private static function derived(): string {
		$derived = KeyRing::derive(
			array(
				'LOGGED_IN_KEY'  => hash( 'sha256', 'key health test key' ),
				'LOGGED_IN_SALT' => hash( 'sha256', 'key health test salt' ),
			)
		);
		self::assertNotNull( $derived );
		return $derived;
	}

	/**
	 * Picks this plugin's test callback out of Site Health's list of tests.
	 *
	 * @since 0.2.0
	 *
	 * @param mixed $tests The filtered tests.
	 * @return mixed The registered callback.
	 */
	private static function registered( mixed $tests ): mixed {
		self::assertIsArray( $tests );
		self::assertArrayHasKey( 'direct', $tests );
		$direct = $tests['direct'];
		self::assertIsArray( $direct );
		self::assertArrayHasKey( KeyHealth::TEST_ID, $direct );
		$entry = $direct[ KeyHealth::TEST_ID ];
		self::assertIsArray( $entry );
		self::assertArrayHasKey( 'test', $entry );
		return $entry['test'];
	}

	/**
	 * Section 7: the plugin registers the test with Site Health.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_plugin_registers_the_site_health_test(): void {
		$this->assertSame( 10, has_filter( 'site_status_tests', array( Plugin::instance(), 'add_site_health_tests' ) ) );

		$tests = Plugin::instance()->add_site_health_tests(
			array(
				'direct' => array(),
				'async'  => array(),
			)
		);
		$test  = self::registered( $tests );
		$this->assertIsCallable( $test );

		$result = call_user_func( $test );
		$this->assertIsArray( $result );
		$this->assertSame( KeyHealth::TEST_ID, $result['test'] );
		// The test bootstrap defines SOCDIS_ENCRYPTION_KEY, so the real key ring is pinned.
		$this->assertSame( 'good', $result['status'] );
	}

	/**
	 * Rule: another plugin handing the filter something unexpected is passed through untouched.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_unexpected_filter_values_pass_through(): void {
		$health = new KeyHealth( new KeyRing( KeyRing::generate() ) );
		$this->assertSame( 'broken', $health->add_test( 'broken' ) );
		$this->assertSame( array( 'direct' => 'broken' ), $health->add_test( array( 'direct' => 'broken' ) ) );
		$this->assertIsCallable( self::registered( $health->add_test( array() ) ) );
	}

	/**
	 * Section 7: the constant is "good", the derived key is "recommended"
	 * with the salt-change warning, and no key is "critical".
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_status_follows_the_key_source(): void {
		$constant = KeyRing::generate();
		$derived  = self::derived();

		$pinned = ( new KeyHealth( new KeyRing( $constant, null, $derived ) ) )->result();
		$this->assertSame( 'good', $pinned['status'] );

		$from_salts = ( new KeyHealth( new KeyRing( null, null, $derived ) ) )->result();
		$this->assertSame( 'recommended', $from_salts['status'] );
		$this->assertStringContainsString( 'LOGGED_IN_KEY', $from_salts['description'] );
		$this->assertStringContainsString( 'SOCDIS_ENCRYPTION_KEY', $from_salts['description'] );

		foreach ( array( new KeyRing( null ), new KeyRing( 'not a key', null, $derived ) ) as $ring ) {
			$missing = ( new KeyHealth( $ring ) )->result();
			$this->assertSame( 'critical', $missing['status'] );
			$this->assertStringContainsString( 'SOCDIS_ENCRYPTION_KEY', $missing['description'] );
		}
	}

	/**
	 * Rule: never render a key (CLAUDE.md, "Never log, return or render tokens or secrets").
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_result_never_contains_a_key(): void {
		$constant = KeyRing::generate();
		$derived  = self::derived();
		foreach ( array( new KeyRing( $constant, null, $derived ), new KeyRing( null, null, $derived ) ) as $ring ) {
			$rendered = wp_json_encode( ( new KeyHealth( $ring ) )->result() );
			$this->assertIsString( $rendered );
			$this->assertStringNotContainsString( $constant, $rendered );
			$this->assertStringNotContainsString( $derived, $rendered );
			$this->assertStringNotContainsString( $ring->current_id(), $rendered );
		}
	}
}
