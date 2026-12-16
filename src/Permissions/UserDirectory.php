<?php
/**
 * What the resolver needs to know about a user.
 *
 * Part of the permissions model (docs/ARCHITECTURE.md, section 4.1). Kept as
 * an interface so that the resolver can be tested without WordPress.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Permissions;

/**
 * Read access to users and their roles.
 *
 * @since 0.2.0
 */
interface UserDirectory {

	/**
	 * Returns the user's role slugs, or an empty list for an unknown user.
	 *
	 * @since 0.2.0
	 *
	 * @param int $user_id The user.
	 * @return list<string> Role slugs.
	 */
	public function roles( int $user_id ): array;

	/**
	 * Whether the user holds the global `socdis_manage_settings` capability.
	 *
	 * @since 0.2.0
	 *
	 * @param int $user_id The user.
	 * @return bool True when they do.
	 */
	public function manages_settings( int $user_id ): bool;

	/**
	 * Whether the user is a member of this site.
	 *
	 * On a single site everyone is. On a network a user account outlives its
	 * place on any one site, so the grants stored for it on a site it was
	 * taken off must count for nothing there.
	 *
	 * @since 2.0.1
	 *
	 * @param int $user_id The user.
	 * @return bool True on a single site; on a network, true for a member of this site and for a super admin.
	 */
	public function belongs( int $user_id ): bool;
}
