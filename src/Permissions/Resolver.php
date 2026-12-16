<?php
/**
 * Works out a user's effective grants on an account.
 *
 * Part of the permissions model (docs/ARCHITECTURE.md, section 4.1).
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Permissions;

/**
 * Resolves effective grants: the union of the user's own grants and their
 * roles' grants, with implications, per account.
 *
 * Results are cached for the request; call flush() after any grant change.
 *
 * @since 0.2.0
 */
final class Resolver {

	/**
	 * Effective grants already resolved, keyed by "user:account".
	 *
	 * @since 0.2.0
	 * @var array<string, GrantSet>
	 */
	private array $cache = array();

	/**
	 * Builds the resolver.
	 *
	 * @since 0.2.0
	 *
	 * @param GrantSource   $grants         Stored grants.
	 * @param UserDirectory $users          Users and roles.
	 * @param bool          $admins_get_all The "administrators get all grants" setting: when on, users with `socdis_manage_settings` hold all five actions everywhere.
	 */
	public function __construct(
		private readonly GrantSource $grants,
		private readonly UserDirectory $users,
		private readonly bool $admins_get_all,
	) {
	}

	/**
	 * Returns the user's effective grants on one account.
	 *
	 * Rule: effective rights are the union of role and user grants. A grant on
	 * one account contributes nothing on another, because only that account's
	 * rows are read.
	 *
	 * Rule (since 2.0.1): on a network, someone who is not a member of the
	 * site holds nothing on it, whatever is stored for them. Taking a user
	 * off a site leaves their account and their user ID, and so the rows
	 * that name it.
	 *
	 * @since 0.2.0
	 * @since 2.0.1 Nobody outside the site holds anything.
	 *
	 * @param int $user_id    The user; 0 (logged out) never holds anything.
	 * @param int $account_id The account.
	 * @return GrantSet The effective grants.
	 */
	public function effective( int $user_id, int $account_id ): GrantSet {
		if ( $user_id <= 0 || $account_id <= 0 ) {
			return new GrantSet();
		}

		$key = $user_id . ':' . $account_id;
		if ( isset( $this->cache[ $key ] ) ) {
			return $this->cache[ $key ];
		}

		// Asked before the administrators setting: whatever a filter makes of a capability, a right on this site is for its members.
		if ( ! $this->users->belongs( $user_id ) ) {
			return new GrantSet();
		}

		if ( $this->admins_get_all && $this->users->manages_settings( $user_id ) ) {
			$this->cache[ $key ] = new GrantSet( ...Action::cases() );
			return $this->cache[ $key ];
		}

		$roles = $this->users->roles( $user_id );
		$names = array();
		foreach ( $this->grants->grants_for_account( $account_id ) as $row ) {
			if ( self::matches( $row, $user_id, $roles ) ) {
				$names[] = $row['action'];
			}
		}

		$this->cache[ $key ] = GrantSet::from_names( $names );
		return $this->cache[ $key ];
	}

	/**
	 * Whether the user holds an action on an account.
	 *
	 * @since 0.2.0
	 *
	 * @param int    $user_id    The user.
	 * @param int    $account_id The account.
	 * @param Action $action     The action.
	 * @return bool True when held directly, through a role, or by implication.
	 */
	public function holds( int $user_id, int $account_id, Action $action ): bool {
		return $this->effective( $user_id, $account_id )->has( $action );
	}

	/**
	 * Returns the accounts on which the user has at least one stored grant.
	 *
	 * Does not include the "administrators get all grants" accounts, because
	 * the resolver does not know every account; callers that list accounts
	 * check manages_all() first.
	 *
	 * @since 0.2.0
	 *
	 * @param int $user_id The user.
	 * @return list<int> Account IDs.
	 */
	public function granted_account_ids( int $user_id ): array {
		if ( $user_id <= 0 || ! $this->users->belongs( $user_id ) ) {
			return array();
		}
		$ids = array();
		foreach ( $this->grants->accounts_granted_to( $user_id, $this->users->roles( $user_id ) ) as $account_id ) {
			if ( ! $this->effective( $user_id, $account_id )->is_empty() ) {
				$ids[] = $account_id;
			}
		}
		return $ids;
	}

	/**
	 * Whether the user is treated as holding every action on every account.
	 *
	 * @since 0.2.0
	 * @since 2.0.1 Never for someone outside the site.
	 *
	 * @param int $user_id The user.
	 * @return bool True when the setting is on and the user, a member of the site, manages settings.
	 */
	public function manages_all( int $user_id ): bool {
		return $user_id > 0 && $this->admins_get_all && $this->users->belongs( $user_id ) && $this->users->manages_settings( $user_id );
	}

	/**
	 * Forgets cached results. Call after any grant or role change.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function flush(): void {
		$this->cache = array();
	}

	/**
	 * Whether a grant row applies to the user.
	 *
	 * @since 0.2.0
	 *
	 * @param array{principal_type: string, principal: string, action: string} $row     The grant row.
	 * @param int                                                              $user_id The user.
	 * @param string[]                                                         $roles   The user's roles.
	 * @return bool True for the user's own grant or a grant to one of their roles.
	 */
	private static function matches( array $row, int $user_id, array $roles ): bool {
		if ( 'user' === $row['principal_type'] ) {
			return (string) $user_id === $row['principal'];
		}
		if ( 'role' === $row['principal_type'] ) {
			return in_array( $row['principal'], $roles, true );
		}
		return false;
	}
}
