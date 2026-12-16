<?php
/**
 * Users and roles, read from WordPress.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Access;

use SocialDispatch\Database\Schema;
use SocialDispatch\Permissions\UserDirectory;
use SocialDispatch\Plugin;

/**
 * UserDirectory backed by WP_User.
 *
 * @since 0.2.0
 */
final class WpUserDirectory implements UserDirectory {

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.2.0
	 *
	 * @param int $user_id The user.
	 * @return list<string> Role slugs.
	 */
	public function roles( int $user_id ): array {
		$user = get_userdata( $user_id );
		if ( false === $user ) {
			return array();
		}
		return array_values( array_filter( $user->roles, 'is_string' ) );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.2.0
	 *
	 * @param int $user_id The user.
	 * @return bool Whether the user holds socdis_manage_settings.
	 */
	public function manages_settings( int $user_id ): bool {
		return $user_id > 0 && user_can( $user_id, Plugin::CAP_MANAGE_SETTINGS );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 2.0.1
	 *
	 * @param int $user_id The user.
	 * @return bool Whether the user is a member of this site.
	 */
	public function belongs( int $user_id ): bool {
		return self::is_member( $user_id );
	}

	/**
	 * Whether a user is a member of the site WordPress is working on.
	 *
	 * On a network, taking a user off a site leaves their account, and with
	 * it their user ID, in place: they can still sign in and reach the
	 * site's REST API. A member is whoever has a roles record on the site,
	 * the record WordPress itself reads their roles from; someone with "no
	 * role for this site" still has one. `is_user_member_of_blog()` is not
	 * used, because it also says no to everybody while a site is archived,
	 * and this answer decides which stored grants are removed for good.
	 *
	 * @since 2.0.1
	 *
	 * @param int $user_id The user.
	 * @return bool True on a single site; on a network, true for a member of the current site and for a super admin.
	 */
	public static function is_member( int $user_id ): bool {
		if ( ! is_multisite() ) {
			return true;
		}
		if ( $user_id <= 0 || false === get_userdata( $user_id ) ) {
			return false;
		}
		return is_super_admin( $user_id ) || metadata_exists( 'user', $user_id, Schema::db()->get_blog_prefix() . 'capabilities' );
	}

	/**
	 * Whether a user is known to have left the site WordPress is working on.
	 *
	 * Not simply the opposite of `is_member()`. That one decides what a user
	 * may do right now, and errs towards no. This one decides whether their
	 * stored grants are deleted for good, so it says yes only when the user's
	 * records could be read and hold no roles record for this site: a user
	 * whose records cannot be read at the moment, as when the database fails
	 * for one query, has not left.
	 *
	 * @since 2.0.1
	 *
	 * @param int $user_id The user.
	 * @return bool True on a network for an existing user, not a super admin, whose records are there without a roles record for the current site.
	 */
	public static function has_left( int $user_id ): bool {
		if ( ! is_multisite() || $user_id <= 0 || false === get_userdata( $user_id ) || is_super_admin( $user_id ) ) {
			return false;
		}
		$records = get_user_meta( $user_id );
		return is_array( $records ) && array() !== $records && ! array_key_exists( Schema::db()->get_blog_prefix() . 'capabilities', $records );
	}
}
