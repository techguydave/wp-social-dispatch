<?php
/**
 * Reads events from the Divi Events Extended plugin.
 *
 * @package SocialDispatch
 * @since   2.0.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Events;

use SocialDispatch\Database\Schema;

/**
 * Divi Events Extended 1.3: its own events ("DE Events"), the `de_event`
 * posts, and their venues.
 *
 * Read from post meta and from the plugin's table of dates, never through
 * its classes, so nothing here needs Divi. The plugin writes an event's
 * start, end and zone into the event's meta in the same save, and lists
 * every date of an event, repeating or not, in `de_event_occurrences`. When
 * it shows the events of The Events Calendar instead of its own, those
 * events stay `tribe_events` posts and are read by EventsCalendarSource.
 *
 * Laid out from the plugin's code (version 1.3.1), which could not be run in
 * a build session because it needs the Divi theme
 * (docs/PLATFORM-CAPABILITIES.md, "Items to confirm with live calls").
 *
 * @since 2.0.0
 */
final class DiviEventsSource implements EventSource {

	/**
	 * Most dates of a series read at once.
	 *
	 * @since 2.0.0
	 * @var int
	 */
	private const MAX_DATES = 60;

	/**
	 * Whether the plugin's table of dates exists, once looked up.
	 *
	 * @since 2.0.0
	 * @var bool|null
	 */
	private ?bool $has_table = null;

	/**
	 * {@inheritDoc}
	 *
	 * @since 2.0.0
	 */
	public function slug(): string {
		return 'divi_events_extended';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 2.0.0
	 */
	public function name(): string {
		return __( 'Divi Events Extended', 'social-dispatch' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 2.0.0
	 */
	public function post_types(): array {
		return array( 'de_event' );
	}

	/**
	 * Reads one event.
	 *
	 * An event whose time is still to be announced is read as an all-day
	 * event, which is how the plugin itself shows it: a day without a time.
	 * The link of an online event is never read, because the plugin can keep
	 * it for people who booked.
	 *
	 * @since 2.0.0
	 *
	 * @param \WP_Post $post A `de_event` post.
	 * @param int      $now  The current Unix time.
	 * @return EventDetails|null The event; null when it has no start date yet.
	 */
	public function read( \WP_Post $post, int $now ): ?EventDetails {
		$timezone = EventDetails::timezone( get_post_meta( $post->ID, '_de_event_timezone', true ) );
		$start    = self::time( $post->ID, 'start', $timezone );
		$end      = self::time( $post->ID, 'end', $timezone );
		if ( null === $start ) {
			return null;
		}
		$end    = max( $start, $end ?? $start );
		$stored = get_post_meta( $post->ID, '_de_event_rrule', true );
		$repeat = is_string( $stored ) ? trim( $stored ) : '';
		$series = '' !== $repeat;
		$place  = self::place( Schema::int( get_post_meta( $post->ID, '_de_event_venue_id', true ) ) );
		return new EventDetails(
			$this->slug(),
			EventDetails::describe( $post ),
			$timezone->getName(),
			self::flag( $post->ID, '_de_event_all_day' ) || self::flag( $post->ID, '_de_event_tba' ),
			$place['location'],
			$place['lat'],
			$place['lng'],
			$series,
			$series ? self::rule( $repeat, get_post_meta( $post->ID, '_de_event_exdates', true ), $start, $end, $timezone ) : array(),
			$series ? Occurrence::series( $this->dates( $post->ID, $now ), $timezone ) : array( new Occurrence( Occurrence::SINGLE, $start, $end ) )
		);
	}

	/**
	 * Reads the event's own start or end: of the event itself, or of the first date of a series.
	 *
	 * @since 2.0.0
	 *
	 * @param int           $post_id  The event post.
	 * @param string        $which    "start" or "end".
	 * @param \DateTimeZone $timezone The event's time zone, for an event stored without a UTC time.
	 * @return int|null Unix time, or null when the event has no such date.
	 */
	private static function time( int $post_id, string $which, \DateTimeZone $timezone ): ?int {
		$utc = Schema::to_timestamp( get_post_meta( $post_id, '_de_event_' . $which . '_utc', true ) );
		if ( null !== $utc ) {
			return $utc;
		}
		$local = get_post_meta( $post_id, '_de_event_' . $which . '_local', true );
		$date  = is_string( $local ) && '' !== $local ? date_create_immutable( $local, $timezone ) : false;
		return false === $date ? null : $date->getTimestamp();
	}

	/**
	 * Reads one of the event's switches, stored as "1" or "0".
	 *
	 * @since 2.0.0
	 *
	 * @param int    $post_id The event post.
	 * @param string $key     The meta key.
	 * @return bool True when it is on.
	 */
	private static function flag( int $post_id, string $key ): bool {
		return in_array( get_post_meta( $post_id, $key, true ), array( '1', 1, true ), true );
	}

	/**
	 * What defines a series apart from its dates.
	 *
	 * The plugin stores an iCalendar repeat rule. When it stops (its `UNTIL`
	 * or `COUNT`) is left out, so making a series longer does not change
	 * what was approved; the dates it skips are kept, because skipping one
	 * takes a date away.
	 *
	 * @since 2.0.0
	 *
	 * @param string        $repeat   The stored rule, such as `FREQ=WEEKLY;BYDAY=TU;COUNT=10`.
	 * @param mixed         $skipped  The stored dates to skip.
	 * @param int           $start    Start of the first date, as Unix time.
	 * @param int           $end      End of the first date.
	 * @param \DateTimeZone $timezone The event's time zone.
	 * @return array<string, mixed> The rule without its end, the skipped dates, the time of day and the length.
	 */
	private static function rule( string $repeat, mixed $skipped, int $start, int $end, \DateTimeZone $timezone ): array {
		$parts = array();
		foreach ( explode( ';', strtoupper( $repeat ) ) as $part ) {
			$part = trim( $part );
			if ( '' !== $part && ! str_starts_with( $part, 'UNTIL=' ) && ! str_starts_with( $part, 'COUNT=' ) ) {
				$parts[] = $part;
			}
		}
		sort( $parts );
		$dates = array();
		foreach ( is_array( $skipped ) ? $skipped : array() as $date ) {
			if ( is_string( $date ) && '' !== trim( $date ) ) {
				$dates[] = trim( $date );
			}
		}
		sort( $dates );
		return array(
			'patterns' => array( implode( ';', $parts ) ),
			'skipped'  => $dates,
			'time'     => ( new \DateTimeImmutable( '@' . $start ) )->setTimezone( $timezone )->format( 'H:i' ),
			'length'   => max( 0, $end - $start ),
		);
	}

	/**
	 * The dates of a series that have not started yet.
	 *
	 * @since 2.0.0
	 *
	 * @param int $post_id The event post.
	 * @param int $now     The current Unix time.
	 * @return list<array{0: int, 1: int}> Start and end of each date, as Unix time, earliest first.
	 */
	private function dates( int $post_id, int $now ): array {
		$wpdb  = Schema::db();
		$table = $wpdb->prefix . 'de_event_occurrences';
		if ( null === $this->has_table ) {
			$this->has_table = $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- asked once per request, and only while a series is read.
		}
		if ( ! $this->has_table ) {
			return array();
		}
		$rows  = Schema::rows( $wpdb->get_results( $wpdb->prepare( 'SELECT start_utc, end_utc FROM %i WHERE event_id = %d AND start_utc > %s ORDER BY start_utc ASC, sequence ASC LIMIT %d', $table, $post_id, gmdate( 'Y-m-d H:i:s', $now ), self::MAX_DATES ), ARRAY_A ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Divi Events Extended's own table, which no WordPress API reads; the dates must be current.
		$dates = array();
		foreach ( $rows as $row ) {
			$start = Schema::to_timestamp( $row['start_utc'] ?? null );
			$end   = Schema::to_timestamp( $row['end_utc'] ?? null );
			if ( null !== $start ) {
				$dates[] = array( $start, $end ?? $start );
			}
		}
		return $dates;
	}

	/**
	 * Describes a venue.
	 *
	 * @since 2.0.0
	 *
	 * @param int $venue_id The `de_venue` post; 0 for none.
	 * @return array{location: string, lat: float|null, lng: float|null} The place on one line (name, address, city) and where it is on the map.
	 */
	private static function place( int $venue_id ): array {
		$post = $venue_id > 0 ? get_post( $venue_id ) : null;
		if ( ! $post instanceof \WP_Post || 'de_venue' !== $post->post_type ) {
			return array(
				'location' => '',
				'lat'      => null,
				'lng'      => null,
			);
		}
		$parts = array( wp_strip_all_tags( $post->post_title, true ) );
		foreach ( array( '_de_venue_address', '_de_venue_city' ) as $key ) {
			$value = get_post_meta( $post->ID, $key, true );
			if ( is_string( $value ) && '' !== trim( $value ) && ! in_array( trim( $value ), $parts, true ) ) {
				$parts[] = trim( $value );
			}
		}
		// A position is there only when someone placed the venue on the plugin's map by hand.
		$lat    = get_post_meta( $post->ID, '_de_venue_lat', true );
		$lng    = get_post_meta( $post->ID, '_de_venue_lng', true );
		$mapped = is_numeric( $lat ) && is_numeric( $lng ) && ( 0.0 !== (float) $lat || 0.0 !== (float) $lng ) && abs( (float) $lat ) <= 90 && abs( (float) $lng ) <= 180;
		return array(
			'location' => implode( ', ', array_filter( $parts, static fn ( string $part ): bool => '' !== $part ) ),
			'lat'      => $mapped ? (float) $lat : null,
			'lng'      => $mapped ? (float) $lng : null,
		);
	}
}
