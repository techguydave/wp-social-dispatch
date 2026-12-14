<?php
/**
 * The encryption keys from wp-config.php.
 *
 * See docs/ARCHITECTURE.md, section 7: `SOCDIS_ENCRYPTION_KEY` holds the current
 * key and `SOCDIS_ENCRYPTION_KEY_PREVIOUS` the one being rotated out. Both are
 * base64-encoded 32-byte values. Without `SOCDIS_ENCRYPTION_KEY`, the key is
 * derived from WordPress's own `LOGGED_IN_KEY` and `LOGGED_IN_SALT`, so a site
 * needs no extra line in wp-config.php.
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
	 * Source: the current key is the `SOCDIS_ENCRYPTION_KEY` constant.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const SOURCE_CONSTANT = 'constant';

	/**
	 * Source: the current key is derived from WordPress's salts.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const SOURCE_SALTS = 'salts';

	/**
	 * Source: there is no valid current key.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const SOURCE_NONE = 'none';

	/**
	 * HKDF context label. Changing it changes every derived key, so it is
	 * versioned and must stay as it is for stored credentials to stay readable.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	private const DERIVATION_INFO = 'social-dispatch/credential-key/v1';

	/**
	 * Shortest salt accepted for deriving a key. WordPress generates 64
	 * characters; HKDF does not stretch a short phrase, so anything much
	 * shorter is treated as too weak and the constant is asked for.
	 *
	 * @since 0.2.0
	 * @var int
	 */
	private const MIN_SALT_LENGTH = 32;

	/**
	 * The salt constants WordPress knows, used to spot placeholder and copied values.
	 *
	 * @since 0.2.0
	 * @var list<string>
	 */
	private const SALT_CONSTANTS = array( 'AUTH_KEY', 'AUTH_SALT', 'SECURE_AUTH_KEY', 'SECURE_AUTH_SALT', 'LOGGED_IN_KEY', 'LOGGED_IN_SALT', 'NONCE_KEY', 'NONCE_SALT', 'SECRET_KEY', 'SECRET_SALT' );

	/**
	 * Where the current key came from: one of the SOURCE_* constants.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	private string $source = self::SOURCE_NONE;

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
	 * The derived key is the current key only when no explicit key was given
	 * at all (null). An explicit but malformed key leaves the ring without a
	 * current key: someone who set the constant asked for a pinned key, and
	 * quietly encrypting with another one would hide their mistake. In every
	 * other case the derived key is kept for reading, so a site that adds the
	 * constant later can still read, and re-encrypt, what it stored before.
	 *
	 * @since 0.2.0
	 *
	 * @param string|null $current  The current key, base64; null when none is set.
	 * @param string|null $previous The previous key, base64.
	 * @param string|null $derived  The key derived from the salts, base64, from derive().
	 */
	public function __construct( #[\SensitiveParameter] ?string $current, #[\SensitiveParameter] ?string $previous = null, #[\SensitiveParameter] ?string $derived = null ) {
		$raw      = self::decode( $current );
		$fallback = self::decode( $derived );
		if ( null !== $raw ) {
			$this->source = self::SOURCE_CONSTANT;
		} elseif ( null === $current && null !== $fallback ) {
			$raw          = $fallback;
			$this->source = self::SOURCE_SALTS;
		}
		if ( null !== $raw ) {
			$this->current_id                = self::id_of( $raw );
			$this->keys[ $this->current_id ] = $raw;
		}
		foreach ( array( self::decode( $previous ), $fallback ) as $old ) {
			if ( null !== $old && ! isset( $this->keys[ self::id_of( $old ) ] ) ) {
				$this->keys[ self::id_of( $old ) ] = $old;
			}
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
		$current = null;
		if ( defined( 'SOCDIS_ENCRYPTION_KEY' ) ) {
			// A defined constant of the wrong type is a malformed key, not a missing one.
			$value   = constant( 'SOCDIS_ENCRYPTION_KEY' );
			$current = is_string( $value ) ? $value : '';
		}
		$previous = defined( 'SOCDIS_ENCRYPTION_KEY_PREVIOUS' ) ? constant( 'SOCDIS_ENCRYPTION_KEY_PREVIOUS' ) : null;

		$salts = array();
		foreach ( self::SALT_CONSTANTS as $name ) {
			if ( defined( $name ) ) {
				$salts[ $name ] = constant( $name );
			}
		}
		return new self( $current, is_string( $previous ) ? $previous : null, self::derive( $salts ) );
	}

	/**
	 * Derives a key from WordPress's `LOGGED_IN_KEY` and `LOGGED_IN_SALT`.
	 *
	 * The constants are read directly, never through wp_salt(): when a salt
	 * is missing, a placeholder or a copy of another one, WordPress generates
	 * a replacement and keeps it in the database. A key derived from that
	 * would sit next to the data it protects, so those cases return null
	 * (the same rules wp_salt() uses to distrust a constant) and the plugin
	 * asks for `SOCDIS_ENCRYPTION_KEY`.
	 *
	 * HKDF with a label of our own keeps the result unrelated to anything
	 * else derived from the same salts, and reveals nothing about them.
	 *
	 * @since 0.2.0
	 *
	 * @param array<string, mixed> $salts The defined salt constants, by name.
	 * @return string|null The derived key, base64, or null when the salts cannot be trusted.
	 */
	public static function derive( #[\SensitiveParameter] array $salts ): ?string {
		$key  = $salts['LOGGED_IN_KEY'] ?? null;
		$salt = $salts['LOGGED_IN_SALT'] ?? null;
		if ( ! is_string( $key ) || ! is_string( $salt ) || strlen( $key ) < self::MIN_SALT_LENGTH || strlen( $salt ) < self::MIN_SALT_LENGTH ) {
			return null;
		}
		$seen = array_count_values( array_filter( $salts, 'is_string' ) );
		foreach ( array( $key, $salt ) as $value ) {
			if ( $seen[ $value ] > 1 || 'put your unique phrase here' === $value ) {
				return null;
			}
		}
		$raw = hash_hkdf( 'sha256', $key, SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES, self::DERIVATION_INFO, $salt );
		return base64_encode( $raw ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- the key format is base64 by design (section 7).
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
	 * Where the current key came from.
	 *
	 * @since 0.2.0
	 *
	 * @return string One of the SOURCE_* constants.
	 */
	public function source(): string {
		return $this->source;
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
