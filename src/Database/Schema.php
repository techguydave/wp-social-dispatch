<?php
/**
 * Names of the plugin's custom tables.
 *
 * docs/ARCHITECTURE.md, section 2.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Database;

/**
 * Table names, with the site's prefix.
 *
 * @since 0.2.0
 */
final class Schema {

	/**
	 * The accounts table.
	 *
	 * @since 0.2.0
	 *
	 * @return string Prefixed name.
	 */
	public static function accounts(): string {
		return self::prefixed( 'socdis_accounts' );
	}

	/**
	 * The targets table.
	 *
	 * @since 0.2.0
	 *
	 * @return string Prefixed name.
	 */
	public static function targets(): string {
		return self::prefixed( 'socdis_targets' );
	}

	/**
	 * The grants table.
	 *
	 * @since 0.2.0
	 *
	 * @return string Prefixed name.
	 */
	public static function grants(): string {
		return self::prefixed( 'socdis_grants' );
	}

	/**
	 * The audit log table.
	 *
	 * @since 0.2.0
	 *
	 * @return string Prefixed name.
	 */
	public static function audit_log(): string {
		return self::prefixed( 'socdis_audit_log' );
	}

	/**
	 * Every table, for uninstall.
	 *
	 * @since 0.2.0
	 *
	 * @return list<string> Prefixed names.
	 */
	public static function all(): array {
		return array( self::accounts(), self::targets(), self::grants(), self::audit_log() );
	}

	/**
	 * Adds the site's table prefix.
	 *
	 * @since 0.2.0
	 *
	 * @param string $name Unprefixed name.
	 * @return string Prefixed name.
	 */
	private static function prefixed( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . $name;
	}

	/**
	 * Converts a Unix time to the stored UTC datetime format.
	 *
	 * @since 0.2.0
	 *
	 * @param int|null $timestamp Unix time.
	 * @return string|null "Y-m-d H:i:s" in UTC, or null.
	 */
	public static function to_datetime( ?int $timestamp ): ?string {
		return null === $timestamp ? null : gmdate( 'Y-m-d H:i:s', $timestamp );
	}

	/**
	 * Converts a stored UTC datetime to a Unix time.
	 *
	 * @since 0.2.0
	 *
	 * @param mixed $value The stored value.
	 * @return int|null Unix time, or null for empty values.
	 */
	public static function to_timestamp( $value ): ?int {
		if ( ! is_string( $value ) || '' === $value || '0000-00-00 00:00:00' === $value ) {
			return null;
		}
		$time = strtotime( $value . ' UTC' );
		return false === $time ? null : $time;
	}
}
