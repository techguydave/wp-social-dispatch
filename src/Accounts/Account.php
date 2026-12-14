<?php
/**
 * A connected platform account.
 *
 * Mirrors a row of the socdis_accounts table (docs/ARCHITECTURE.md, section 2)
 * without its credentials, which only AccountRepository::credentials() reads.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Accounts;

/**
 * Immutable account snapshot. Holds no secrets.
 *
 * @since 0.2.0
 */
final class Account {

	/**
	 * Status: connected and usable.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const ACTIVE = 'active';

	/**
	 * Status: the platform rejected the token; an administrator must reconnect.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const NEEDS_RECONNECT = 'needs_reconnect';

	/**
	 * Status: removed by an administrator; credentials wiped, row kept.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const DISCONNECTED = 'disconnected';

	/**
	 * Builds the snapshot.
	 *
	 * @since 0.2.0
	 *
	 * @param int                  $id               Row ID.
	 * @param string               $platform         Adapter slug.
	 * @param string               $label            Admin-assigned label.
	 * @param string               $remote_id        Platform-side ID.
	 * @param string               $remote_name      Platform-side display name.
	 * @param string               $status           One of the status constants.
	 * @param int|null             $token_expires_at Unix time the token expires, if known.
	 * @param array<string, mixed> $settings         Per-account settings.
	 * @param array<string, mixed> $health           Last health check results.
	 * @param int                  $created_by       Connecting user.
	 */
	public function __construct(
		public readonly int $id,
		public readonly string $platform,
		public readonly string $label,
		public readonly string $remote_id,
		public readonly string $remote_name,
		public readonly string $status,
		public readonly ?int $token_expires_at,
		public readonly array $settings,
		public readonly array $health,
		public readonly int $created_by,
	) {
	}

	/**
	 * Whether the account can be used.
	 *
	 * @since 0.2.0
	 *
	 * @return bool True when active.
	 */
	public function is_active(): bool {
		return self::ACTIVE === $this->status;
	}

	/**
	 * Whether a different user than the author must approve (default on).
	 *
	 * @since 0.2.0
	 *
	 * @return bool The setting.
	 */
	public function requires_different_approver(): bool {
		return false !== ( $this->settings['require_different_approver'] ?? true );
	}

	/**
	 * The fields any grant holder may see, chosen one by one so that nothing
	 * added to the row later leaks by default (threat 15).
	 *
	 * @since 0.2.0
	 *
	 * @return array{id: int, platform: string, label: string, remote_name: string, status: string} The public view.
	 */
	public function to_public_array(): array {
		return array(
			'id'          => $this->id,
			'platform'    => $this->platform,
			'label'       => $this->label,
			'remote_name' => $this->remote_name,
			'status'      => $this->status,
		);
	}
}
