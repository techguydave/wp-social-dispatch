<?php
/**
 * An account a connect step gave access to.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Adapters;

/**
 * What to store for one newly connected account.
 *
 * @since 0.2.0
 */
final class ConnectedAccount {

	/**
	 * Builds the record.
	 *
	 * @since 0.2.0
	 *
	 * @param string                $remote_id   The platform's ID for the account (Page ID, DID, webhook ID).
	 * @param string                $remote_name Its handle or name, for display.
	 * @param array<string, string> $credentials Tokens and the like. Stored encrypted, never returned.
	 * @param int|null              $expires_at  When the credentials stop working, as a Unix time; null when they do not expire.
	 * @param array<string, mixed>  $settings    Account settings to store, such as a Discord thread ID.
	 */
	public function __construct(
		public readonly string $remote_id,
		public readonly string $remote_name,
		#[\SensitiveParameter] public readonly array $credentials,
		public readonly ?int $expires_at = null,
		public readonly array $settings = array(),
	) {
	}

	/**
	 * Hides the credentials from debug output.
	 *
	 * @since 0.2.0
	 *
	 * @return array<string, string> Only what is safe to print.
	 */
	public function __debugInfo(): array {
		return array(
			'remote_id'   => $this->remote_id,
			'remote_name' => $this->remote_name,
		);
	}
}
