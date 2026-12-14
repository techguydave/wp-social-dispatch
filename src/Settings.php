<?php
/**
 * The plugin's global settings.
 *
 * Stored in the `socdis_settings` option. Only `socdis_manage_settings`
 * holders may change them (docs/ARCHITECTURE.md, section 9).
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch;

use SocialDispatch\Database\Schema;

/**
 * Typed access to the settings option, with defaults.
 *
 * @since 0.2.0
 */
final class Settings {

	/**
	 * The option name.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const OPTION = 'socdis_settings';

	/**
	 * Whether users with `socdis_manage_settings` hold all five actions on every active account (default on).
	 *
	 * @since 0.2.0
	 *
	 * @return bool The setting.
	 */
	public static function admins_get_all(): bool {
		return (bool) ( self::all()['admins_get_all'] ?? true );
	}

	/**
	 * Days to keep audit entries (default 365, at least 30).
	 *
	 * @since 0.2.0
	 *
	 * @return int Days.
	 */
	public static function audit_retention_days(): int {
		return max( 30, Schema::int( self::all()['audit_retention_days'] ?? 365 ) );
	}

	/**
	 * Whether uninstalling removes all data (default off).
	 *
	 * @since 0.2.0
	 *
	 * @return bool The setting.
	 */
	public static function remove_data_on_uninstall(): bool {
		return ! empty( self::all()['remove_data_on_uninstall'] );
	}

	/**
	 * Whether notifications are also sent by email (default on). Admin notices are always left.
	 *
	 * @since 0.2.0
	 *
	 * @return bool The setting.
	 */
	public static function email_notifications(): bool {
		return false !== ( self::all()['email_notifications'] ?? true );
	}

	/**
	 * The WordPress post types whose items may be shared, besides social posts (default: posts).
	 *
	 * @since 0.2.0
	 *
	 * @return list<string> Post type names.
	 */
	public static function post_types(): array {
		$stored = self::all()['post_types'] ?? array( 'post' );
		$types  = array();
		foreach ( is_array( $stored ) ? $stored : array() as $type ) {
			if ( is_string( $type ) && '' !== $type ) {
				$types[] = $type;
			}
		}
		return $types;
	}

	/**
	 * The stored option as an array.
	 *
	 * @since 0.2.0
	 *
	 * @return array<mixed> The settings.
	 */
	private static function all(): array {
		$value = get_option( self::OPTION, array() );
		return is_array( $value ) ? $value : array();
	}
}
