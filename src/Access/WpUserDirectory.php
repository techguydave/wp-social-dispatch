<?php
/**
 * Users and roles, read from WordPress.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Access;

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
	#[\Override]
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
	#[\Override]
	public function manages_settings( int $user_id ): bool {
		return $user_id > 0 && user_can( $user_id, Plugin::CAP_MANAGE_SETTINGS );
	}
}
