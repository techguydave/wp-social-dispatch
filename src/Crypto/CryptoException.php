<?php
/**
 * Raised when encryption or decryption cannot be done safely.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Crypto;

/**
 * A missing or malformed key, or a ciphertext that fails to decrypt.
 *
 * Messages never include key material or plaintext.
 *
 * @since 0.2.0
 */
final class CryptoException extends \RuntimeException {
}
