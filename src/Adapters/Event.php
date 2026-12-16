<?php
/**
 * One event, as a platform takes it.
 *
 * @package SocialDispatch
 * @since   2.0.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Adapters;

/**
 * The event part of a target's content: one date of the event, with what an
 * events platform needs besides the name, link and image every post has.
 *
 * @since 2.0.0
 */
final class Event {

	/**
	 * Builds an event.
	 *
	 * @since 2.0.0
	 *
	 * @param string     $description The description, as plain text.
	 * @param int        $start       Start, as Unix time; 0 when the event has no date to come.
	 * @param int        $end         End, as Unix time.
	 * @param bool       $all_day     Whether it lasts the whole day.
	 * @param string     $timezone    Its time zone, as an IANA name or an offset such as "+02:00".
	 * @param string     $location    Where it happens, on one line; empty when unknown.
	 * @param float|null $lat         Latitude of the place, when known.
	 * @param float|null $lng         Longitude of the place, when known.
	 * @param int[]      $routes      IDs of the platform's own routes to attach, where the platform has routes.
	 * @param string     $key         Which date of the event this is ("single" for an event that happens once).
	 * @param bool       $series      Whether the event repeats.
	 */
	public function __construct(
		public readonly string $description,
		public readonly int $start,
		public readonly int $end,
		public readonly bool $all_day = false,
		public readonly string $timezone = 'UTC',
		public readonly string $location = '',
		public readonly ?float $lat = null,
		public readonly ?float $lng = null,
		public readonly array $routes = array(),
		public readonly string $key = 'single',
		public readonly bool $series = false,
	) {
	}

	/**
	 * The same event on another of its dates.
	 *
	 * @since 2.0.0
	 *
	 * @param string $key   The date's key.
	 * @param int    $start Start, as Unix time.
	 * @param int    $end   End, as Unix time.
	 * @return Event The event on that date.
	 */
	public function at( string $key, int $start, int $end ): Event {
		return new self( $this->description, $start, $end, $this->all_day, $this->timezone, $this->location, $this->lat, $this->lng, $this->routes, $key, $this->series );
	}

	/**
	 * A time of the event on the clock of its own time zone.
	 *
	 * @since 2.0.0
	 *
	 * @param int $time Unix time.
	 * @return \DateTimeImmutable The local date and time.
	 */
	public function local( int $time ): \DateTimeImmutable {
		try {
			$zone = new \DateTimeZone( $this->timezone );
		} catch ( \Exception $e ) {
			unset( $e );
			$zone = new \DateTimeZone( 'UTC' );
		}
		return ( new \DateTimeImmutable( '@' . $time ) )->setTimezone( $zone );
	}
}
