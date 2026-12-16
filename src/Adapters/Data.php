<?php
/**
 * Safe reads from decoded JSON.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Adapters;

/**
 * Reads typed values out of untrusted arrays.
 *
 * Platform responses are hostile input (threat 22): nothing is assumed about
 * their shape, and a missing or mistyped field reads as empty.
 *
 * @since 0.2.0
 */
final class Data {

	/**
	 * Reads a string, or a number as a string.
	 *
	 * @since 0.2.0
	 *
	 * @param array<mixed>|null $data   Decoded JSON.
	 * @param string            ...$path Keys to follow.
	 * @return string The value; empty when absent or not scalar.
	 */
	public static function str( ?array $data, string ...$path ): string {
		$value = self::dig( $data, $path );
		return is_string( $value ) || is_int( $value ) || is_float( $value ) ? (string) $value : '';
	}

	/**
	 * Reads an integer.
	 *
	 * @since 0.2.0
	 * @since 2.0.0 A number beyond PHP's integers is read as the nearest integer.
	 *
	 * @param array<mixed>|null $data   Decoded JSON.
	 * @param string            ...$path Keys to follow.
	 * @return int The value; 0 when absent or not numeric, and the largest or smallest integer for a number beyond them.
	 */
	public static function int( ?array $data, string ...$path ): int {
		$value = self::dig( $data, $path );
		if ( ! is_numeric( $value ) ) {
			return 0;
		}
		// JSON has no largest number and PHP does: a number beyond it arrives as a float, which PHP turns into an integer that means nothing, with a warning since PHP 8.5 (threat 22).
		if ( is_float( $value ) && ! ( $value > PHP_INT_MIN && $value < PHP_INT_MAX ) ) {
			return $value > 0 ? PHP_INT_MAX : ( $value < 0 ? PHP_INT_MIN : 0 );
		}
		return (int) $value;
	}

	/**
	 * Reads an array.
	 *
	 * @since 0.2.0
	 *
	 * @param array<mixed>|null $data   Decoded JSON.
	 * @param string            ...$path Keys to follow.
	 * @return array<mixed> The value; empty when absent or not an array.
	 */
	public static function arr( ?array $data, string ...$path ): array {
		$value = self::dig( $data, $path );
		return is_array( $value ) ? $value : array();
	}

	/**
	 * Reads a list of arrays, dropping anything else.
	 *
	 * @since 0.2.0
	 *
	 * @param array<mixed>|null $data   Decoded JSON.
	 * @param string            ...$path Keys to follow.
	 * @return list<array<mixed>> The rows.
	 */
	public static function rows( ?array $data, string ...$path ): array {
		$rows = array();
		foreach ( self::arr( $data, ...$path ) as $row ) {
			if ( is_array( $row ) ) {
				$rows[] = $row;
			}
		}
		return $rows;
	}

	/**
	 * Follows keys into nested arrays.
	 *
	 * @since 0.2.0
	 *
	 * @param array<mixed>|null $data Decoded JSON.
	 * @param array<string>     $path Keys to follow.
	 * @return mixed The value, or null.
	 */
	private static function dig( ?array $data, array $path ): mixed {
		$value = $data;
		foreach ( $path as $key ) {
			if ( ! is_array( $value ) || ! array_key_exists( $key, $value ) ) {
				return null;
			}
			$value = $value[ $key ];
		}
		return $value;
	}
}
