<?php
/**
 * An account together with its decrypted credentials.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Adapters;

use SocialDispatch\Accounts\Account;
use SocialDispatch\Crypto\Scrubber;
use SocialDispatch\Crypto\Secret;

/**
 * What an adapter needs to act for an account.
 *
 * Lives only for the length of one job or request. Adapters that rotate
 * credentials (a refreshed Bluesky session, a refreshed Threads token) hand
 * the new ones to update(), which stores them encrypted.
 *
 * @since 0.2.0
 */
final class Connection {

	/**
	 * Builds a connection.
	 *
	 * @since 0.2.0
	 *
	 * @param Account                                            $account     The account.
	 * @param array<string, string>                              $credentials Its decrypted credentials.
	 * @param (\Closure(array<string, string>, ?int): void)|null $saver       Stores rotated credentials and their expiry.
	 */
	public function __construct(
		public readonly Account $account,
		#[\SensitiveParameter] private array $credentials,
		private readonly ?\Closure $saver = null,
	) {
		// Whatever a platform echoes back, these values must not reach a message, a log or the audit trail (threat 15).
		foreach ( $this->credentials as $value ) {
			if ( '' !== $value ) {
				Scrubber::shared()->register( new Secret( $value ) );
			}
		}
	}

	/**
	 * Reads one credential.
	 *
	 * @since 0.2.0
	 *
	 * @param string $name Its name.
	 * @return string Its value; empty when absent.
	 */
	public function credential( string $name ): string {
		return $this->credentials[ $name ] ?? '';
	}

	/**
	 * Reads one account setting as text.
	 *
	 * @since 0.2.0
	 *
	 * @param string $name Its name.
	 * @return string Its value; empty when absent.
	 */
	public function setting( string $name ): string {
		$value = $this->account->settings[ $name ] ?? '';
		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * Replaces some credentials, here and in storage.
	 *
	 * @since 0.2.0
	 *
	 * @param array<string, string> $changed    The credentials that changed.
	 * @param int|null              $expires_at Their new expiry; null for none.
	 * @return void
	 */
	public function update( #[\SensitiveParameter] array $changed, ?int $expires_at = null ): void {
		$this->credentials = array_merge( $this->credentials, $changed );
		foreach ( $changed as $value ) {
			// New tokens must be kept out of logs and errors from the moment they exist (threat 15).
			Scrubber::shared()->register( new Secret( $value ) );
		}
		if ( null !== $this->saver ) {
			( $this->saver )( $this->credentials, $expires_at );
		}
	}

	/**
	 * Hides the credentials from debug output.
	 *
	 * @since 0.2.0
	 *
	 * @return array<string, int> Only what is safe to print.
	 */
	public function __debugInfo(): array {
		return array( 'account_id' => $this->account->id );
	}
}
