<?php
/**
 * One date of an event.
 *
 * @package SocialDispatch
 * @since   1.6.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Events;

/**
 * When one date of an event starts and ends, and the name it is tracked by.
 *
 * @since 1.6.0
 */
final class Occurrence {

	/**
	 * The key of an event that happens once.
	 *
	 * It never changes, so moving the event to another day updates the event
	 * on the platform instead of making a second one.
	 *
	 * @since 1.6.0
	 * @var string
	 */
	public const SINGLE = 'single';

	/**
	 * Builds an occurrence.
	 *
	 * @since 1.6.0
	 *
	 * @param string $key   What the date is tracked by: "single", or the local day as "d20270314", with "-2" and so on for a second date on the same day.
	 * @param int    $start Start, as Unix time.
	 * @param int    $end   End, as Unix time.
	 */
	public function __construct(
		public readonly string $key,
		public readonly int $start,
		public readonly int $end,
	) {
	}

	/**
	 * Gives each date of a series its key.
	 *
	 * The key is the local day, so a date whose time of day changes is still
	 * the same date, and a date that moves to another day is a new one.
	 *
	 * @since 1.6.0
	 *
	 * @param list<array{0: int, 1: int}> $times    Start and end of each date, as Unix time.
	 * @param \DateTimeZone               $timezone The event's time zone.
	 * @return list<Occurrence> The dates, earliest first.
	 */
	public static function series( array $times, \DateTimeZone $timezone ): array {
		usort( $times, static fn ( array $a, array $b ): int => array( $a[0], $a[1] ) <=> array( $b[0], $b[1] ) );
		$seen = array();
		$out  = array();
		foreach ( $times as $time ) {
			$day          = 'd' . ( new \DateTimeImmutable( '@' . $time[0] ) )->setTimezone( $timezone )->format( 'Ymd' );
			$seen[ $day ] = ( $seen[ $day ] ?? 0 ) + 1;
			$out[]        = new self( 1 === $seen[ $day ] ? $day : $day . '-' . $seen[ $day ], $time[0], max( $time[0], $time[1] ) );
		}
		return $out;
	}
}
