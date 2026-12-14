<?php
/**
 * Re-encrypts stored credentials with the current key.
 *
 * See docs/ARCHITECTURE.md, section 7 (rotation): after a new key is set as
 * `SOCDIS_ENCRYPTION_KEY`, values stored under the earlier key stay readable
 * through `SOCDIS_ENCRYPTION_KEY_PREVIOUS` or the key derived from WordPress's
 * salts. This moves them to the current key, after which the earlier key is
 * no longer needed.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Crypto;

use SocialDispatch\Accounts\AccountRepository;
use SocialDispatch\Adapters\AppCredentials;

/**
 * Finds and re-encrypts everything the plugin stores encrypted: account credentials and app secrets.
 *
 * It only ever handles ciphertext and `Secret` values; nothing it returns
 * holds a credential (threat 15).
 *
 * @since 0.2.0
 */
final class Rotator {

	/**
	 * Builds the rotator.
	 *
	 * @since 0.2.0
	 *
	 * @param Cipher             $cipher   Credential encryption.
	 * @param KeyRing            $keys     The configured keys.
	 * @param AccountRepository  $accounts Account storage.
	 * @param array<int, string> $apps    Keys of the platform apps whose secrets are stored, such as "meta".
	 */
	public function __construct(
		private readonly Cipher $cipher,
		private readonly KeyRing $keys,
		private readonly AccountRepository $accounts,
		private readonly array $apps,
	) {
	}

	/**
	 * Where the keys stand: the source of the current key and how much is stored under another one.
	 *
	 * @since 0.2.0
	 *
	 * @return array{ready: bool, source: string, previous_set: bool, pending: int, unreadable: int} `pending` values can be re-encrypted now; `unreadable` ones need a key that is not configured.
	 */
	public function status(): array {
		$pending    = 0;
		$unreadable = 0;
		foreach ( $this->stored() as $value ) {
			if ( $this->readable( $value['stored'], $value['binding'] ) ) {
				$pending += $this->cipher->needs_rotation( $value['stored'] ) ? 1 : 0;
			} else {
				++$unreadable;
			}
		}
		return array(
			'ready'        => $this->cipher->ready(),
			'source'       => $this->keys->source(),
			// The constant alone, not KeyRing::has_previous(), which also counts the key derived from the salts.
			'previous_set' => defined( 'SOCDIS_ENCRYPTION_KEY_PREVIOUS' ),
			'pending'      => $pending,
			'unreadable'   => $unreadable,
		);
	}

	/**
	 * Re-encrypts every stored value that is under another key than the current one.
	 *
	 * A value that cannot be read is left exactly as it is and counted, so a
	 * missing previous key never destroys a credential.
	 *
	 * @since 0.2.0
	 *
	 * @return array{rotated: int, failed: int} How many values were moved to the current key, and how many could not be.
	 */
	public function rotate(): array {
		$rotated = 0;
		$failed  = 0;
		foreach ( $this->stored() as $value ) {
			if ( ! $this->cipher->needs_rotation( $value['stored'] ) ) {
				continue;
			}
			try {
				$replaced = $this->cipher->rotate( $value['stored'], $value['binding'] );
			} catch ( CryptoException $e ) {
				++$failed;
				continue;
			}
			if ( null !== $value['account'] ) {
				// A row that changed since it was read was just renewed by an adapter, under the current key already.
				$this->accounts->replace_stored_credentials( $value['account'], $value['stored'], $replaced );
			} else {
				// Not autoloaded, as AppCredentials stores it.
				update_option( $value['option'], $replaced, false );
			}
			++$rotated;
		}
		return array(
			'rotated' => $rotated,
			'failed'  => $failed,
		);
	}

	/**
	 * Everything stored encrypted, with the binding each value was encrypted under.
	 *
	 * @since 0.2.0
	 *
	 * @return list<array{stored: string, binding: string, account: int|null, option: string}> The values.
	 */
	private function stored(): array {
		$values = array();
		foreach ( $this->accounts->stored_credentials() as $account_id => $stored ) {
			$values[] = array(
				'stored'  => $stored,
				'binding' => Cipher::account_binding( $account_id ),
				'account' => $account_id,
				'option'  => '',
			);
		}
		foreach ( $this->apps as $app ) {
			$option = AppCredentials::option( $app );
			$stored = get_option( $option, '' );
			if ( is_string( $stored ) && '' !== $stored ) {
				$values[] = array(
					'stored'  => $stored,
					'binding' => Cipher::option_binding( $option ),
					'account' => null,
					'option'  => $option,
				);
			}
		}
		return $values;
	}

	/**
	 * Whether a stored value can be decrypted with a configured key.
	 *
	 * @since 0.2.0
	 *
	 * @param string $stored  The stored form.
	 * @param string $binding Where it is stored.
	 * @return bool True when it can be read.
	 */
	private function readable( string $stored, string $binding ): bool {
		try {
			$this->cipher->decrypt( $stored, $binding );
		} catch ( CryptoException $e ) {
			return false;
		}
		return true;
	}
}
