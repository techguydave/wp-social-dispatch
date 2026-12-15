<?php
/**
 * Reads events from The Events Calendar plugin.
 *
 * @package SocialDispatch
 * @since   2.0.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Events;

use SocialDispatch\Database\Schema;

/**
 * The Events Calendar 6: its `tribe_events` posts and their venues.
 *
 * Read from post meta, never through the plugin's classes. Repeating events
 * exist only with the paid Events Calendar Pro add-on, which keeps one post
 * and a row per date in `tec_occurrences`; that part follows Pro's stored
 * data as documented and has not been run against Pro itself
 * (docs/PLATFORM-CAPABILITIES.md, "Items to confirm with live calls").
 *
 * @since 2.0.0
 */
final class EventsCalendarSource implements EventSource {

	/**
	 * Most dates of a series read at once.
	 *
	 * @since 2.0.0
	 * @var int
	 */
	private const MAX_DATES = 60;

	/**
	 * Whether the occurrences table exists, once looked up.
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
		return 'the_events_calendar';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 2.0.0
	 */
	public function name(): string {
		return __( 'The Events Calendar', 'social-dispatch' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 2.0.0
	 */
	public function post_types(): array {
		return array( 'tribe_events' );
	}

	/**
	 * Reads one event.
	 *
	 * @since 2.0.0
	 *
	 * @param \WP_Post $post A `tribe_events` post.
	 * @param int      $now  The current Unix time.
	 * @return EventDetails|null The event; null when it has no start date yet.
	 */
	public function read( \WP_Post $post, int $now ): ?EventDetails {
		$timezone = EventDetails::timezone( get_post_meta( $post->ID, '_EventTimezone', true ) );
		$start    = self::time( $post->ID, 'Start', $timezone );
		$end      = self::time( $post->ID, 'End', $timezone );
		if ( null === $start ) {
			return null;
		}
		$recurrence = get_post_meta( $post->ID, '_EventRecurrence', true );
		$series     = is_array( $recurrence ) && is_array( $recurrence['rules'] ?? null ) && array() !== $recurrence['rules'];
		$dates      = $series
			? Occurrence::series( $this->dates( $post->ID, $now ), $timezone )
			: array( new Occurrence( Occurrence::SINGLE, $start, max( $start, $end ?? $start ) ) );
		$place      = self::place( Schema::int( get_post_meta( $post->ID, '_EventVenueID', true ) ) );
		return new EventDetails(
			$this->slug(),
			EventDetails::describe( $post ),
			$timezone->getName(),
			in_array( get_post_meta( $post->ID, '_EventAllDay', true ), array( 'yes', '1', 1, true ), true ),
			$place['location'],
			$place['lat'],
			$place['lng'],
			$series,
			$series && is_array( $recurrence ) ? self::rule( $recurrence, $start, $end ?? $start, $timezone ) : array(),
			$dates
		);
	}

	/**
	 * Reads the event's start or end.
	 *
	 * @since 2.0.0
	 *
	 * @param int           $post_id  The event post.
	 * @param string        $which    "Start" or "End".
	 * @param \DateTimeZone $timezone The event's time zone, for an event stored without a UTC time.
	 * @return int|null Unix time, or null when the event has no such date.
	 */
	private static function time( int $post_id, string $which, \DateTimeZone $timezone ): ?int {
		$utc = Schema::to_timestamp( get_post_meta( $post_id, '_Event' . $which . 'DateUTC', true ) );
		if ( null !== $utc ) {
			return $utc;
		}
		$local = get_post_meta( $post_id, '_Event' . $which . 'Date', true );
		$date  = is_string( $local ) && '' !== $local ? date_create_immutable( $local, $timezone ) : false;
		return false === $date ? null : $date->getTimestamp();
	}

	/**
	 * What defines a series apart from its dates.
	 *
	 * @since 2.0.0
	 *
	 * @param array<mixed>  $recurrence The stored `_EventRecurrence` value.
	 * @param int           $start      Start of the first date, as Unix time.
	 * @param int           $end        End of the first date.
	 * @param \DateTimeZone $timezone   The event's time zone.
	 * @return array<string, mixed> The rules without when they stop, the time of day and the length.
	 */
	private static function rule( array $recurrence, int $start, int $end, \DateTimeZone $timezone ): array {
		$patterns = array();
		foreach ( array( 'rules', 'exclusions' ) as $group ) {
			foreach ( is_array( $recurrence[ $group ] ?? null ) ? $recurrence[ $group ] : array() as $rule ) {
				if ( ! is_array( $rule ) ) {
					continue;
				}
				// When a series stops is not part of what was approved: making it longer adds dates, nothing else.
				unset( $rule['end'], $rule['end-type'], $rule['end-count'], $rule['EventStartDate'], $rule['EventEndDate'] );
				$patterns[] = array( $group => $rule );
			}
		}
		return array(
			'patterns' => $patterns,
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
		$table = $wpdb->prefix . 'tec_occurrences';
		if ( null === $this->has_table ) {
			$this->has_table = $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- asked once per request, and only while a series is read.
		}
		if ( ! $this->has_table ) {
			return array();
		}
		$rows  = Schema::rows( $wpdb->get_results( $wpdb->prepare( 'SELECT start_date_utc, end_date_utc FROM %i WHERE post_id = %d AND start_date_utc > %s ORDER BY start_date_utc ASC LIMIT %d', $table, $post_id, gmdate( 'Y-m-d H:i:s', $now ), self::MAX_DATES ), ARRAY_A ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The Events Calendar's own table, which no WordPress API reads; the dates must be current.
		$dates = array();
		foreach ( $rows as $row ) {
			$start = Schema::to_timestamp( $row['start_date_utc'] ?? null );
			$end   = Schema::to_timestamp( $row['end_date_utc'] ?? null );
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
	 * @param int $venue_id The `tribe_venue` post; 0 for none.
	 * @return array{location: string, lat: float|null, lng: float|null} The place on one line (name, address, city) and where it is on the map.
	 */
	private static function place( int $venue_id ): array {
		$post = $venue_id > 0 ? get_post( $venue_id ) : null;
		if ( ! $post instanceof \WP_Post || 'tribe_venue' !== $post->post_type ) {
			return array(
				'location' => '',
				'lat'      => null,
				'lng'      => null,
			);
		}
		$parts = array( wp_strip_all_tags( $post->post_title, true ) );
		foreach ( array( '_VenueAddress', '_VenueCity' ) as $key ) {
			$value = get_post_meta( $post->ID, $key, true );
			if ( is_string( $value ) && '' !== trim( $value ) && ! in_array( trim( $value ), $parts, true ) ) {
				$parts[] = trim( $value );
			}
		}
		$lat    = get_post_meta( $post->ID, '_VenueLat', true );
		$lng    = get_post_meta( $post->ID, '_VenueLng', true );
		$mapped = is_numeric( $lat ) && is_numeric( $lng ) && ( 0.0 !== (float) $lat || 0.0 !== (float) $lng ) && abs( (float) $lat ) <= 90 && abs( (float) $lng ) <= 180;
		return array(
			'location' => implode( ', ', array_filter( $parts, static fn ( string $part ): bool => '' !== $part ) ),
			'lat'      => $mapped ? (float) $lat : null,
			'lng'      => $mapped ? (float) $lng : null,
		);
	}
}
