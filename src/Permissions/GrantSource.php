<?php
/**
 * Where the resolver reads stored grants from.
 *
 * Part of the permissions model (docs/ARCHITECTURE.md, sections 2 and 4.1).
 * The database repository implements it; unit tests use an in-memory copy.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Permissions;

/**
 * Read access to the socdis_grants table.
 *
 * @since 0.2.0
 */
interface GrantSource {

	/**
	 * Returns every grant row stored for one account.
	 *
	 * @since 0.2.0
	 *
	 * @param int $account_id The account.
	 * @return list<array{principal_type: string, principal: string, action: string}> The rows.
	 */
	public function grants_for_account( int $account_id ): array;

	/**
	 * Returns the IDs of accounts on which any of the principals has a grant.
	 *
	 * @since 0.2.0
	 *
	 * @param int          $user_id The user, matched against user grants.
	 * @param list<string> $roles   The user's roles, matched against role grants.
	 * @return list<int> Account IDs, without duplicates.
	 */
	public function accounts_granted_to( int $user_id, array $roles ): array;
}
