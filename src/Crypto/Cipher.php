<?php
/**
 * Encrypts stored credentials.
 *
 * See docs/ARCHITECTURE.md, section 7: libsodium XChaCha20-Poly1305 with a random
 * nonce per value, and additional data that binds each ciphertext to where it
 * is stored, so a ciphertext copied to another row fails to decrypt.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Crypto;

/**
 * Authenticated encryption in the `sd1:{key id}:{base64 nonce + ciphertext}` format.
 *
 * @since 0.2.0
 */
final class Cipher {

	/**
	 * Format version prefix.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const PREFIX = 'sd1';

	/**
	 * Builds the cipher.
	 *
	 * @since 0.2.0
	 *
	 * @param KeyRing $keys The keys.
	 */
	public function __construct( private readonly KeyRing $keys ) {
	}

	/**
	 * Additional data for an account's credentials.
	 *
	 * @since 0.2.0
	 *
	 * @param int $account_id The account.
	 * @return string The binding.
	 */
	public static function account_binding( int $account_id ): string {
		return 'account:' . $account_id . ':credentials';
	}

	/**
	 * Additional data for an option.
	 *
	 * @since 0.2.0
	 *
	 * @param string $option The option name.
	 * @return string The binding.
	 */
	public static function option_binding( string $option ): string {
		return 'option:' . $option;
	}

	/**
	 * Whether encryption is available.
	 *
	 * @since 0.2.0
	 *
	 * @return bool True when a valid current key is configured.
	 */
	public function ready(): bool {
		return $this->keys->has_current();
	}

	/**
	 * Encrypts a value with the current key.
	 *
	 * @since 0.2.0
	 *
	 * @param Secret $plaintext The value.
	 * @param string $binding   Where it will be stored, from account_binding() or option_binding().
	 * @return string The stored form.
	 * @throws CryptoException When no valid key is configured.
	 */
	public function encrypt( Secret $plaintext, string $binding ): string {
		$id  = $this->keys->current_id();
		$key = $this->keys->key( $id );
		if ( null === $key ) {
			throw new CryptoException( 'No valid encryption key is configured.' );
		}
		$nonce      = random_bytes( SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES );
		$ciphertext = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt( $plaintext->reveal(), $binding, $nonce, $key );
		return self::PREFIX . ':' . $id . ':' . base64_encode( $nonce . $ciphertext ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- storage format (section 7).
	}

	/**
	 * Decrypts a stored value with the key it names.
	 *
	 * @since 0.2.0
	 *
	 * @param string $stored  The stored form.
	 * @param string $binding Where it is stored; must match the binding used to encrypt.
	 * @return Secret The value.
	 * @throws CryptoException When the format, key or binding is wrong, or the data was changed.
	 */
	public function decrypt( string $stored, string $binding ): Secret {
		$parts = explode( ':', $stored, 3 );
		if ( 3 !== count( $parts ) || self::PREFIX !== $parts[0] ) {
			throw new CryptoException( 'Unrecognised ciphertext format.' );
		}
		$key = $this->keys->key( $parts[1] );
		if ( null === $key ) {
			throw new CryptoException( 'The key this value was encrypted with is not configured.' );
		}
		$raw = base64_decode( $parts[2], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- storage format (section 7).
		if ( false === $raw || strlen( $raw ) < SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES + SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES ) {
			throw new CryptoException( 'Malformed ciphertext.' );
		}
		$nonce     = substr( $raw, 0, SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES );
		$plaintext = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt( substr( $raw, SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES ), $binding, $nonce, $key );
		if ( false === $plaintext ) {
			throw new CryptoException( 'Decryption failed: wrong key or location, or the data was changed.' );
		}
		return new Secret( $plaintext );
	}

	/**
	 * Whether a stored value was encrypted with a key other than the current one.
	 *
	 * @since 0.2.0
	 *
	 * @param string $stored The stored form.
	 * @return bool True when it should be re-encrypted.
	 */
	public function needs_rotation( string $stored ): bool {
		$parts = explode( ':', $stored, 3 );
		return 3 === count( $parts ) && $parts[1] !== $this->keys->current_id();
	}

	/**
	 * Re-encrypts a stored value with the current key.
	 *
	 * @since 0.2.0
	 *
	 * @param string $stored  The stored form.
	 * @param string $binding Where it is stored.
	 * @return string The new stored form.
	 * @throws CryptoException When it cannot be decrypted or no current key exists.
	 */
	public function rotate( string $stored, string $binding ): string {
		return $this->encrypt( $this->decrypt( $stored, $binding ), $binding );
	}
}
