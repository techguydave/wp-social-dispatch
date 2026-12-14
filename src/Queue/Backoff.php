<?php
/**
 * Retry delays.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Queue;

/**
 * How long to wait before sending again (docs/ARCHITECTURE.md, section 5).
 *
 * Pure arithmetic with no WordPress calls, so the unit suite covers it.
 *
 * @since 0.2.0
 */
final class Backoff {

	/**
	 * Seconds to wait after the first, second, … failed attempt.
	 *
	 * @since 0.2.0
	 * @var list<int>
	 */
	public const DELAYS = array( 60, 300, 900, 3600, 10800 );

	/**
	 * Largest share of a delay added at random, so retries do not arrive together.
	 *
	 * @since 0.2.0
	 * @var float
	 */
	public const JITTER = 0.2;

	/**
	 * Longest wait accepted from a platform; a larger figure is treated as this.
	 *
	 * @since 0.2.0
	 * @var int
	 */
	public const MAX_WAIT = 86400;

	/**
	 * Works out the wait before the next attempt.
	 *
	 * @since 0.2.0
	 *
	 * @param int      $attempt     How many attempts have been made, from 1.
	 * @param float    $random      A random number from 0 to 1, which sets the jitter.
	 * @param int|null $retry_after Seconds the platform asked for, if it said.
	 * @return int Seconds to wait: the step's delay plus jitter, or the platform's own wait when that is longer.
	 */
	public static function delay( int $attempt, float $random, ?int $retry_after = null ): int {
		$step  = self::DELAYS[ max( 0, min( $attempt, count( self::DELAYS ) ) - 1 ) ];
		$delay = $step + (int) round( $step * self::JITTER * max( 0.0, min( 1.0, $random ) ) );
		return max( $delay, min( self::MAX_WAIT, $retry_after ?? 0 ) );
	}
}
