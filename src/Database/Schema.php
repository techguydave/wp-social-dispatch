<?php
/**
 * Names of the plugin's custom tables.
 *
 * See docs/ARCHITECTURE.md, section 2.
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
	 * The table of event dates made on platforms.
	 *
	 * @since 1.6.0
	 *
	 * @return string Prefixed name.
	 */
	public static function occurrences(): string {
		return self::prefixed( 'socdis_event_occurrences' );
	}

	/**
	 * Every table, for uninstall.
	 *
	 * @since 0.2.0
	 *
	 * @return list<string> Prefixed names.
	 */
	public static function all(): array {
		return array( self::accounts(), self::targets(), self::grants(), self::audit_log(), self::occurrences() );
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
		return self::db()->prefix . $name;
	}

	/**
	 * The WordPress database object, typed.
	 *
	 * @since 0.2.0
	 *
	 * @return \wpdb The database.
	 * @throws \LogicException When WordPress has not set it up, which cannot happen once WordPress is loaded.
	 */
	public static function db(): \wpdb {
		global $wpdb;
		if ( ! $wpdb instanceof \wpdb ) {
			throw new \LogicException( 'The WordPress database is not available.' );
		}
		return $wpdb;
	}

	/**
	 * Reads an integer column or query result.
	 *
	 * @since 0.2.0
	 *
	 * @param mixed $value The value.
	 * @return int The non-negative integer, or 0 when it is not numeric.
	 */
	public static function int( $value ): int {
		return is_numeric( $value ) ? absint( $value ) : 0;
	}

	/**
	 * Reads one row returned with ARRAY_A.
	 *
	 * @since 0.2.0
	 *
	 * @param mixed $row The row.
	 * @return array<string, mixed>|null The row with string keys, or null.
	 */
	public static function row( $row ): ?array {
		if ( ! is_array( $row ) ) {
			return null;
		}
		$clean = array();
		foreach ( $row as $key => $value ) {
			$clean[ (string) $key ] = $value;
		}
		return $clean;
	}

	/**
	 * Reads rows returned with ARRAY_A.
	 *
	 * @since 0.2.0
	 *
	 * @param mixed $rows The rows.
	 * @return list<array<string, mixed>> The rows with string keys.
	 */
	public static function rows( $rows ): array {
		$clean = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$one = self::row( $row );
			if ( null !== $one ) {
				$clean[] = $one;
			}
		}
		return $clean;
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
