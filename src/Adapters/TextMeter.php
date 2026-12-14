<?php
/**
 * Counts text the way each platform does.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Adapters;

/**
 * Text length rules (docs/PLATFORM-CAPABILITIES.md).
 *
 * Pure functions with no WordPress calls, so the unit suite covers them.
 *
 * @since 0.2.0
 */
final class TextMeter {

	/**
	 * Measures text in a capability row's unit.
	 *
	 * @since 0.2.0
	 *
	 * @param string $text Text, UTF-8.
	 * @param string $unit One of the Capabilities::UNIT_ constants.
	 * @return int The length.
	 */
	public static function length( string $text, string $unit ): int {
		return match ( $unit ) {
			Capabilities::UNIT_GRAPHEMES => self::graphemes( $text ),
			Capabilities::UNIT_THREADS   => self::threads( $text ),
			default                      => self::characters( $text ),
		};
	}

	/**
	 * Counts UTF-16 code units, which is what JavaScript and most platforms call characters.
	 *
	 * @since 0.2.0
	 *
	 * @param string $text Text, UTF-8.
	 * @return int The count.
	 */
	public static function characters( string $text ): int {
		$points = preg_match_all( '/./us', $text );
		$astral = preg_match_all( '/[\x{10000}-\x{10FFFF}]/u', $text );
		// Invalid UTF-8 makes PCRE give up; bytes are then the safe upper bound.
		return false === $points || false === $astral ? strlen( $text ) : $points + $astral;
	}

	/**
	 * Counts grapheme clusters, Bluesky's unit.
	 *
	 * @since 0.2.0
	 *
	 * @param string $text Text, UTF-8.
	 * @return int The count.
	 */
	public static function graphemes( string $text ): int {
		$count = preg_match_all( '/\X/u', $text );
		return false === $count ? strlen( $text ) : $count;
	}

	/**
	 * Counts UTF-8 bytes.
	 *
	 * @since 0.2.0
	 *
	 * @param string $text Text, UTF-8.
	 * @return int The count.
	 */
	public static function bytes( string $text ): int {
		return strlen( $text );
	}

	/**
	 * Counts by Threads' rule: one per character, but emoji count as their UTF-8 bytes.
	 *
	 * Meta does not publish its emoji list, so this treats the pictograph and
	 * symbol blocks, and the joiners and selectors that build emoji sequences,
	 * as emoji. Where that is wrong it over-counts, which refuses a post that
	 * might have fitted instead of sending one Threads would reject.
	 *
	 * @since 0.2.0
	 *
	 * @param string $text Text, UTF-8.
	 * @return int The count.
	 */
	public static function threads( string $text ): int {
		$points = preg_match_all( '/./us', $text );
		$emoji  = preg_match_all( '/[\x{200D}\x{20E3}\x{FE0F}\x{2190}-\x{21FF}\x{2300}-\x{23FF}\x{2460}-\x{24FF}\x{25A0}-\x{27BF}\x{2900}-\x{297F}\x{2B00}-\x{2BFF}\x{3030}\x{303D}\x{3297}\x{3299}\x{1F000}-\x{1FAFF}\x{E0020}-\x{E007F}]/u', $text, $found );
		if ( false === $points || false === $emoji ) {
			return strlen( $text );
		}
		$bytes = 0;
		foreach ( $found[0] as $character ) {
			$bytes += strlen( $character );
		}
		return $points - $emoji + $bytes;
	}
}
