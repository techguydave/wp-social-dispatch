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
	 * Builds a set of unique, full-length salt constants like a real wp-config.php.
	 *
	 * @since 0.2.0
	 *
	 * @return array<string, string> Salts by constant name.
	 */
	private static function salts(): array {
		$salts = array();
		foreach ( array( 'AUTH_KEY', 'AUTH_SALT', 'SECURE_AUTH_KEY', 'SECURE_AUTH_SALT', 'LOGGED_IN_KEY', 'LOGGED_IN_SALT', 'NONCE_KEY', 'NONCE_SALT' ) as $name ) {
			$salts[ $name ] = hash( 'sha256', 'test salt ' . $name );
		}
		return $salts;
	}

	/**
	 * Section 7: the derived key is HKDF-SHA256 over LOGGED_IN_KEY and
	 * LOGGED_IN_SALT with a fixed label. The expected value is pinned,
	 * because any change to the derivation makes stored credentials unreadable.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_derived_key_is_stable_and_depends_on_both_salts(): void {
		$salts   = self::salts();
		$derived = KeyRing::derive( $salts );
		$this->assertSame( 'HWYc6u4zmjv9bJ//NqcdbcnM321iY/YbvEIGkhY5NiQ=', $derived );
		$this->assertSame( $derived, KeyRing::derive( $salts ) );
		$this->assertSame( $derived, KeyRing::derive( array_merge( $salts, array( 'AUTH_KEY' => hash( 'sha256', 'other' ) ) ) ), 'Only the logged-in pair feeds the key.' );

		foreach ( array( 'LOGGED_IN_KEY', 'LOGGED_IN_SALT' ) as $name ) {
			$changed = KeyRing::derive( array_merge( $salts, array( $name => hash( 'sha256', 'rotated' ) ) ) );
			$this->assertNotNull( $changed );
			$this->assertNotSame( $derived, $changed, $name );
		}

		$swapped = KeyRing::derive(
			array_merge(
				$salts,
				array(
					'LOGGED_IN_KEY'  => $salts['LOGGED_IN_SALT'],
					'LOGGED_IN_SALT' => $salts['LOGGED_IN_KEY'],
				)
			)
		);
		$this->assertNotSame( $derived, $swapped );
	}

	/**
	 * Rule: salts WordPress itself would distrust (missing, placeholder,
	 * copied) or that are too short never produce a key, because WordPress
	 * then keeps its real salts in the database, beside the ciphertext.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_untrustworthy_salts_derive_no_key(): void {
		$salts = self::salts();
		$this->assertNull( KeyRing::derive( array() ) );

		foreach ( array( 'LOGGED_IN_KEY', 'LOGGED_IN_SALT' ) as $name ) {
			$missing = $salts;
			unset( $missing[ $name ] );
			$this->assertNull( KeyRing::derive( $missing ), "$name missing" );
			$this->assertNull( KeyRing::derive( array_merge( $salts, array( $name => 12345 ) ) ), "$name not a string" );
			$this->assertNull( KeyRing::derive( array_merge( $salts, array( $name => 'put your unique phrase here' ) ) ), "$name placeholder" );
			$this->assertNull( KeyRing::derive( array_merge( $salts, array( $name => str_repeat( 'x', 31 ) ) ) ), "$name 31 characters" );
			$this->assertNotNull( KeyRing::derive( array_merge( $salts, array( $name => str_repeat( 'x', 32 ) ) ) ), "$name 32 characters" );
			$this->assertNull( KeyRing::derive( array_merge( $salts, array( $name => $salts['NONCE_KEY'] ) ) ), "$name copies another salt" );
		}

		$same = array_merge( $salts, array( 'LOGGED_IN_SALT' => $salts['LOGGED_IN_KEY'] ) );
		$this->assertNull( KeyRing::derive( $same ), 'key and salt identical' );

		$long_placeholder = array(
			'LOGGED_IN_KEY'  => $salts['LOGGED_IN_KEY'],
			'LOGGED_IN_SALT' => 'put your unique phrase here',
		);
		$this->assertNull( KeyRing::derive( $long_placeholder ) );
	}

	/**
	 * Rule: the constant wins; the derived key is used only when no constant
	 * is set at all, and a malformed constant never falls back silently.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_key_source_priority(): void {
		$constant = KeyRing::generate();
		$derived  = KeyRing::derive( self::salts() );
		$this->assertNotNull( $derived );

		$pinned = new KeyRing( $constant, null, $derived );
		$this->assertSame( KeyRing::SOURCE_CONSTANT, $pinned->source() );
		$this->assertSame( ( new KeyRing( $constant ) )->current_id(), $pinned->current_id() );

		$zero_config = new KeyRing( null, null, $derived );
		$this->assertSame( KeyRing::SOURCE_SALTS, $zero_config->source() );
		$this->assertTrue( $zero_config->has_current() );
		$this->assertSame( ( new KeyRing( $derived ) )->current_id(), $zero_config->current_id() );
		$this->assertFalse( $zero_config->has_previous() );

		$malformed = new KeyRing( 'not a key', null, $derived );
		$this->assertSame( KeyRing::SOURCE_NONE, $malformed->source() );
		$this->assertFalse( $malformed->has_current() );
		$this->assertTrue( $malformed->has_previous(), 'The derived key still reads old values.' );

		$none = new KeyRing( null, null, null );
		$this->assertSame( KeyRing::SOURCE_NONE, $none->source() );
		$this->assertFalse( $none->has_current() );
		$this->assertSame( KeyRing::SOURCE_NONE, ( new KeyRing( null, $constant, 'junk' ) )->source(), 'A previous key never becomes current.' );
	}

	/**
	 * Section 7, "Moving to the constant": values stored under the derived
	 * key stay readable after SOCDIS_ENCRYPTION_KEY is added, new values use
	 * the constant, and a change of salts makes the old values unreadable
	 * rather than corrupt.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_derived_key_survives_adding_the_constant_but_not_a_salt_change(): void {
		$salts    = self::salts();
		$derived  = KeyRing::derive( $salts );
		$constant = KeyRing::generate();
		$stored   = ( new Cipher( new KeyRing( null, null, $derived ) ) )->encrypt( new Secret( 'token' ), 'b' );

		$pinned = new Cipher( new KeyRing( $constant, null, $derived ) );
		$this->assertSame( 'token', $pinned->decrypt( $stored, 'b' )->reveal() );
		$this->assertTrue( $pinned->needs_rotation( $stored ) );
		$rotated = $pinned->rotate( $stored, 'b' );
		$this->assertSame( 'token', ( new Cipher( new KeyRing( $constant ) ) )->decrypt( $rotated, 'b' )->reveal() );

		$after_salt_change = new Cipher( new KeyRing( null, null, KeyRing::derive( array_merge( $salts, array( 'LOGGED_IN_SALT' => hash( 'sha256', 'rotated' ) ) ) ) ) );
		$this->assertTrue( $after_salt_change->ready() );
		$this->expectException( CryptoException::class );
		$this->expectExceptionMessage( 'not configured' );
		$after_salt_change->decrypt( $stored, 'b' );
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
