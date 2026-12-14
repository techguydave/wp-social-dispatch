<?php
/**
 * Unit tests for Secret, KeyRing and Cipher.
 *
 * @package SocialDispatch\Tests
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Unit\Crypto;

use PHPUnit\Framework\TestCase;
use SocialDispatch\Crypto\Cipher;
use SocialDispatch\Crypto\CryptoException;
use SocialDispatch\Crypto\KeyRing;
use SocialDispatch\Crypto\Secret;

/**
 * Protects credential encryption (section 7) and threat 14: ciphertexts are
 * bound to their row, keys rotate, and secrets never print.
 *
 * @since 0.2.0
 * @covers \SocialDispatch\Crypto\Secret
 * @covers \SocialDispatch\Crypto\KeyRing
 * @covers \SocialDispatch\Crypto\Cipher
 */
final class CryptoTest extends TestCase {

	/**
	 * Threat 15: every printing path of a Secret shows the placeholder.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_secret_never_prints(): void {
		$secret = new Secret( 'EAAtopsecretvalue' );
		$this->assertSame( 'EAAtopsecretvalue', $secret->reveal() );
		$this->assertSame( '[redacted]', (string) $secret );
		$this->assertSame( '"[redacted]"', json_encode( $secret ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- no WordPress in the unit suite.
		$this->assertStringNotContainsString( 'topsecret', print_r( $secret, true ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r -- proves the debug view hides the value.
		$this->assertFalse( $secret->is_empty() );
		$this->assertTrue( ( new Secret( '' ) )->is_empty() );
	}

	/**
	 * Threat 15: a Secret cannot be serialised into a cache or option.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_secret_refuses_serialisation(): void {
		$this->expectException( \LogicException::class );
		serialize( new Secret( 'value' ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- proves serialisation is refused.
	}

	/**
	 * Rule: keys must be base64 of exactly 32 bytes; anything else counts as missing.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_key_ring_validates_keys(): void {
		$this->assertFalse( ( new KeyRing( null ) )->has_current() );
		$this->assertFalse( ( new KeyRing( 'not base64!' ) )->has_current() );
		$this->assertFalse( ( new KeyRing( base64_encode( str_repeat( 'a', 31 ) ) ) )->has_current() ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- builds a test key.

		$key  = KeyRing::generate();
		$ring = new KeyRing( ' ' . $key . "\n" );
		$this->assertTrue( $ring->has_current() );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{8}$/', $ring->current_id() );
		$this->assertSame( '', ( new KeyRing( null ) )->current_id() );
		$this->assertFalse( $ring->has_previous() );
		$this->assertNotSame( $key, KeyRing::generate() );
	}

	/**
	 * Rule: a previous key is kept for reading only; the same key twice is not a rotation.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_key_ring_previous_key(): void {
		$current  = KeyRing::generate();
		$previous = KeyRing::generate();
		$this->assertTrue( ( new KeyRing( $current, $previous ) )->has_previous() );
		$this->assertFalse( ( new KeyRing( $current, $current ) )->has_previous() );
		$this->assertFalse( ( new KeyRing( $current, 'junk' ) )->has_previous() );
		$this->assertTrue( ( new KeyRing( null, $previous ) )->has_previous() );
	}

	/**
	 * Section 7: round trip in the sd1 format with a fresh nonce each time.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_round_trip(): void {
		$ring   = new KeyRing( KeyRing::generate() );
		$cipher = new Cipher( $ring );
		$this->assertTrue( $cipher->ready() );

		$one = $cipher->encrypt( new Secret( 'token-1' ), Cipher::account_binding( 4 ) );
		$two = $cipher->encrypt( new Secret( 'token-1' ), Cipher::account_binding( 4 ) );
		$this->assertStringStartsWith( 'sd1:' . $ring->current_id() . ':', $one );
		$this->assertNotSame( $one, $two );
		$this->assertStringNotContainsString( 'token-1', $one );
		$this->assertSame( 'token-1', $cipher->decrypt( $one, 'account:4:credentials' )->reveal() );
		$this->assertSame( 'option:socdis_app', Cipher::option_binding( 'socdis_app' ) );
		$this->assertFalse( $cipher->needs_rotation( $one ) );
	}

	/**
	 * Threat 14: a ciphertext copied to another row does not decrypt.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_binding_is_enforced(): void {
		$cipher = new Cipher( new KeyRing( KeyRing::generate() ) );
		$stored = $cipher->encrypt( new Secret( 'token' ), Cipher::account_binding( 4 ) );
		$this->expectException( CryptoException::class );
		$cipher->decrypt( $stored, Cipher::account_binding( 5 ) );
	}

	/**
	 * Rule: malformed or tampered values are refused, never half-decrypted.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_malformed_values_are_refused(): void {
		$ring   = new KeyRing( KeyRing::generate() );
		$cipher = new Cipher( $ring );
		$stored = $cipher->encrypt( new Secret( 'token' ), 'b' );
		$id     = $ring->current_id();
		$bad    = array(
			'plain',
			'sd2:' . $id . ':AAAA',
			'sd1:00000000:AAAA',
			'sd1:' . $id . ':***',
			'sd1:' . $id . ':' . base64_encode( str_repeat( 'x', 39 ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- builds a too-short value.
			substr( $stored, 0, -4 ) . 'AAAA',
		);
		foreach ( $bad as $value ) {
			try {
				$cipher->decrypt( $value, 'b' );
				$this->fail( 'Accepted ' . $value );
			} catch ( CryptoException $e ) {
				$this->assertStringNotContainsString( 'token', $e->getMessage() );
			}
		}
		$this->assertTrue( true );
	}

	/**
	 * Rule: without a key nothing is encrypted.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_encrypt_needs_a_key(): void {
		$cipher = new Cipher( new KeyRing( null ) );
		$this->assertFalse( $cipher->ready() );
		$this->expectException( CryptoException::class );
		$cipher->encrypt( new Secret( 'x' ), 'b' );
	}

	/**
	 * Section 7: rotation reads with the previous key and rewrites with the current one.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_rotation(): void {
		$old_key = KeyRing::generate();
		$new_key = KeyRing::generate();
		$stored  = ( new Cipher( new KeyRing( $old_key ) ) )->encrypt( new Secret( 'token' ), 'b' );

		$rotating = new Cipher( new KeyRing( $new_key, $old_key ) );
		$this->assertTrue( $rotating->needs_rotation( $stored ) );
		$this->assertSame( 'token', $rotating->decrypt( $stored, 'b' )->reveal() );

		$rotated = $rotating->rotate( $stored, 'b' );
		$this->assertFalse( $rotating->needs_rotation( $rotated ) );
		$this->assertSame( 'token', ( new Cipher( new KeyRing( $new_key ) ) )->decrypt( $rotated, 'b' )->reveal() );
		$this->assertFalse( $rotating->needs_rotation( 'garbage' ) );
	}
}
