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
use SocialDispatch\Events\Sources;
use SocialDispatch\PostTypes\SocialPost;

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
	 * Days to keep audit entries (default 90, at least 30).
	 *
	 * @since 0.2.0
	 *
	 * @return int Days.
	 */
	public static function audit_retention_days(): int {
		return min( self::RETENTION_MAX, max( self::RETENTION_MIN, Schema::int( self::all()['audit_retention_days'] ?? 90 ) ) );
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
	 * How many dates of a repeating event an account keeps live at once (default 4).
	 *
	 * @since 1.6.0
	 *
	 * @return int Between WINDOW_MIN and WINDOW_MAX.
	 */
	public static function event_window(): int {
		return min( self::WINDOW_MAX, max( self::WINDOW_MIN, Schema::int( self::all()['event_window'] ?? 4 ) ) );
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
	 * Fewest days audit entries are kept, whatever is stored.
	 *
	 * @since 0.2.0
	 * @var int
	 */
	public const RETENTION_MIN = 30;

	/**
	 * Most days audit entries can be kept (ten years).
	 *
	 * @since 0.2.0
	 * @var int
	 */
	public const RETENTION_MAX = 3650;

	/**
	 * Fewest dates of a repeating event kept live.
	 *
	 * @since 1.6.0
	 * @var int
	 */
	public const WINDOW_MIN = 1;

	/**
	 * Most dates of a repeating event kept live. Discord allows a server 100 events to come in all.
	 *
	 * @since 1.6.0
	 * @var int
	 */
	public const WINDOW_MAX = 12;

	/**
	 * Every setting with its value in effect, as the settings screen shows them.
	 *
	 * @since 0.2.0
	 *
	 * @return array{admins_get_all: bool, audit_retention_days: int, remove_data_on_uninstall: bool, email_notifications: bool, post_types: list<string>, event_window: int} The settings.
	 */
	public static function to_array(): array {
		return array(
			'admins_get_all'           => self::admins_get_all(),
			'audit_retention_days'     => self::audit_retention_days(),
			'remove_data_on_uninstall' => self::remove_data_on_uninstall(),
			'email_notifications'      => self::email_notifications(),
			'post_types'               => self::post_types(),
			'event_window'             => self::event_window(),
		);
	}

	/**
	 * The post types that can be offered for sharing: public ones, without attachments.
	 *
	 * Social posts are always shareable and are not a choice, so they are not listed.
	 *
	 * @since 0.2.0
	 * @since 1.6.0 Also the post types of the known events plugins, public or not: Events Manager keeps repeating events in one that is not.
	 *
	 * @return array<string, string> Post type name to its label.
	 */
	public static function shareable_post_types(): array {
		$types = array();
		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $type ) {
			if ( 'attachment' !== $type->name && SocialPost::TYPE !== $type->name ) {
				$types[ $type->name ] = $type->label;
			}
		}
		foreach ( array_keys( Sources::shared()->post_types() ) as $name ) {
			$type = get_post_type_object( $name );
			if ( null !== $type && ! isset( $types[ $name ] ) ) {
				$types[ $name ] = $type->label;
			}
		}
		return $types;
	}

	/**
	 * Stores new values for some settings and leaves the others as they are.
	 *
	 * Only known settings of the right type are taken; anything else in the
	 * input is ignored, so a request can never add a key to the option. The
	 * caller has already checked `socdis_manage_settings`.
	 *
	 * @since 0.2.0
	 *
	 * @param array<mixed, mixed> $input Setting name to new value.
	 * @return array<string, mixed> The settings that changed, name to new value; empty when nothing did.
	 */
	public static function update( array $input ): array {
		$before = self::to_array();
		$after  = $before;
		foreach ( array( 'admins_get_all', 'remove_data_on_uninstall', 'email_notifications' ) as $name ) {
			if ( is_bool( $input[ $name ] ?? null ) ) {
				$after[ $name ] = $input[ $name ];
			}
		}
		if ( is_int( $input['audit_retention_days'] ?? null ) ) {
			$after['audit_retention_days'] = min( self::RETENTION_MAX, max( self::RETENTION_MIN, $input['audit_retention_days'] ) );
		}
		if ( is_int( $input['event_window'] ?? null ) ) {
			$after['event_window'] = min( self::WINDOW_MAX, max( self::WINDOW_MIN, $input['event_window'] ) );
		}
		if ( is_array( $input['post_types'] ?? null ) ) {
			$known = self::shareable_post_types();
			$types = array();
			foreach ( $input['post_types'] as $type ) {
				// Only a type that exists and is public, or is an events plugin's, can be chosen, so a typed name cannot expose another plugin's private posts.
				if ( is_string( $type ) && isset( $known[ $type ] ) && ! in_array( $type, $types, true ) ) {
					$types[] = $type;
				}
			}
			$after['post_types'] = $types;
		}

		$changed = array();
		foreach ( $after as $name => $value ) {
			if ( $value !== $before[ $name ] ) {
				$changed[ $name ] = $value;
			}
		}
		if ( array() !== $changed ) {
			// Autoloaded: the settings are read on most admin requests.
			update_option( self::OPTION, $after, true );
		}
		return $changed;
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
