<?php
/**
 * The encryption keys from wp-config.php.
 *
 * See docs/ARCHITECTURE.md, section 7: `SOCDIS_ENCRYPTION_KEY` holds the current
 * key and `SOCDIS_ENCRYPTION_KEY_PREVIOUS` the one being rotated out. Both are
 * base64-encoded 32-byte values.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Crypto;

/**
 * Holds the current key and, during rotation, the previous one.
 *
 * @since 0.2.0
 */
final class KeyRing {

	/**
	 * Raw keys by key ID; the current key first.
	 *
	 * @since 0.2.0
	 * @var array<string, string>
	 */
	private array $keys = array();

	/**
	 * ID of the current key, or '' when there is no valid current key.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	private string $current_id = '';

	/**
	 * Builds a key ring from base64 strings. Malformed values are ignored.
	 *
	 * @since 0.2.0
	 *
	 * @param string|null $current  The current key, base64.
	 * @param string|null $previous The previous key, base64.
	 */
	public function __construct( #[\SensitiveParameter] ?string $current, #[\SensitiveParameter] ?string $previous = null ) {
		$raw = self::decode( $current );
		if ( null !== $raw ) {
			$this->current_id                = self::id_of( $raw );
			$this->keys[ $this->current_id ] = $raw;
		}
		$old = self::decode( $previous );
		if ( null !== $old && ! isset( $this->keys[ self::id_of( $old ) ] ) ) {
			$this->keys[ self::id_of( $old ) ] = $old;
		}
	}

	/**
	 * Builds the key ring from the wp-config.php constants.
	 *
	 * @since 0.2.0
	 *
	 * @return KeyRing The key ring.
	 */
	public static function from_constants(): KeyRing {
		$current  = defined( 'SOCDIS_ENCRYPTION_KEY' ) ? constant( 'SOCDIS_ENCRYPTION_KEY' ) : null;
		$previous = defined( 'SOCDIS_ENCRYPTION_KEY_PREVIOUS' ) ? constant( 'SOCDIS_ENCRYPTION_KEY_PREVIOUS' ) : null;
		return new self( is_string( $current ) ? $current : null, is_string( $previous ) ? $previous : null );
	}

	/**
	 * Generates a new key, base64-encoded, for the settings screen to suggest.
	 *
	 * @since 0.2.0
	 *
	 * @return string A fresh key.
	 */
	public static function generate(): string {
		return base64_encode( random_bytes( SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- the key format is base64 by design (section 7).
	}

	/**
	 * Whether a valid current key is configured.
	 *
	 * @since 0.2.0
	 *
	 * @return bool True when encryption is possible.
	 */
	public function has_current(): bool {
		return '' !== $this->current_id;
	}

	/**
	 * The current key's ID.
	 *
	 * @since 0.2.0
	 *
	 * @return string Eight hex characters, or '' without a key.
	 */
	public function current_id(): string {
		return $this->current_id;
	}

	/**
	 * Returns the raw key with an ID.
	 *
	 * @since 0.2.0
	 *
	 * @param string $id The key ID.
	 * @return string|null The raw key, or null when this ring does not hold it.
	 */
	public function key( string $id ): ?string {
		return $this->keys[ $id ] ?? null;
	}

	/**
	 * Whether a previous key is configured besides the current one.
	 *
	 * @since 0.2.0
	 *
	 * @return bool True during a rotation.
	 */
	public function has_previous(): bool {
		return count( $this->keys ) > ( $this->has_current() ? 1 : 0 );
	}

	/**
	 * The key ID: the first 8 hex characters of the key's SHA-256.
	 *
	 * @since 0.2.0
	 *
	 * @param string $raw The raw key.
	 * @return string The ID.
	 */
	public static function id_of( #[\SensitiveParameter] string $raw ): string {
		return substr( hash( 'sha256', $raw ), 0, 8 );
	}

	/**
	 * Decodes and checks a configured key.
	 *
	 * @since 0.2.0
	 *
	 * @param string|null $encoded The base64 value.
	 * @return string|null The raw 32-byte key, or null when missing or malformed.
	 */
	private static function decode( #[\SensitiveParameter] ?string $encoded ): ?string {
		if ( null === $encoded ) {
			return null;
		}
		$raw = base64_decode( trim( $encoded ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- the key format is base64 by design (section 7).
		if ( false === $raw || SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES !== strlen( $raw ) ) {
			return null;
		}
		return $raw;
	}
}
