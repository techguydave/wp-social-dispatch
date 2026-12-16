<?php
/**
 * Reads events from the Events Manager plugin.
 *
 * @package SocialDispatch
 * @since   2.0.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Events;

use SocialDispatch\Database\Schema;

/**
 * Events Manager 7: single events, and both of its kinds of repeating event.
 *
 * Everything is read from what Events Manager stores (post meta and its own
 * tables), never through its classes, so nothing here breaks when the plugin
 * is switched off. A "recurring" event is one post with many dates; a
 * "repeating" event is a template post whose dates are posts of their own.
 * Either way every date is a row of `em_events` that points at one of the
 * series' rows in `em_event_recurrences`.
 *
 * @since 2.0.0
 */
final class EventsManagerSource implements EventSource {

	/**
	 * Most dates of a series read at once: far more than any account keeps live.
	 *
	 * @since 2.0.0
	 * @var int
	 */
	private const MAX_DATES = 60;

	/**
	 * Whether each of Events Manager's tables exists, once looked up.
	 *
	 * @since 2.0.0
	 * @var array<string, bool>
	 */
	private array $tables = array();

	/**
	 * {@inheritDoc}
	 *
	 * @since 2.0.0
	 */
	public function slug(): string {
		return 'events_manager';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 2.0.0
	 */
	public function name(): string {
		return __( 'Events Manager', 'social-dispatch' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 2.0.0
	 */
	public function post_types(): array {
		return array( 'event', 'event-recurring' );
	}

	/**
	 * Reads one event.
	 *
	 * The event's own row of `em_events` is read before its post meta:
	 * Events Manager 7.10 writes `_event_start` and `_event_end` with the
	 * times of the save before, so the meta of an event whose time was just
	 * changed still holds the old time, while the row is right.
	 *
	 * @since 2.0.0
	 *
	 * @param \WP_Post $post An `event` or `event-recurring` post.
	 * @param int      $now  The current Unix time.
	 * @return EventDetails|null The event; null when Events Manager has stored no date for the post.
	 */
	public function read( \WP_Post $post, int $now ): ?EventDetails {
		$row      = $this->stored( $post->ID );
		$type     = get_post_meta( $post->ID, '_event_type', true );
		$series   = 'event-recurring' === $post->post_type || in_array( $type, array( 'recurring', 'repeating' ), true );
		$timezone = EventDetails::timezone( $row['event_timezone'] ?? get_post_meta( $post->ID, '_event_timezone', true ) );
		$rule     = array();
		if ( $series ) {
			$event_id = Schema::int( get_post_meta( $post->ID, '_event_id', true ) );
			$rule     = $this->rule( $event_id );
			$dates    = Occurrence::series( $this->dates( $event_id, 'publish' === $post->post_status, $now ), $timezone );
		} else {
			$start = Schema::to_timestamp( $row['event_start'] ?? null ) ?? Schema::to_timestamp( get_post_meta( $post->ID, '_event_start', true ) );
			$end   = Schema::to_timestamp( $row['event_end'] ?? null ) ?? Schema::to_timestamp( get_post_meta( $post->ID, '_event_end', true ) );
			if ( null === $start ) {
				return null;
			}
			$dates = array( new Occurrence( Occurrence::SINGLE, $start, max( $start, $end ?? $start ) ) );
		}
		$place = $this->place( Schema::int( null === $row ? get_post_meta( $post->ID, '_location_id', true ) : ( $row['location_id'] ?? 0 ) ) );
		return new EventDetails(
			$this->slug(),
			EventDetails::describe( $post ),
			$timezone->getName(),
			1 === Schema::int( null === $row ? get_post_meta( $post->ID, '_event_all_day', true ) : ( $row['event_all_day'] ?? 0 ) ),
			$place['location'],
			$place['lat'],
			$place['lng'],
			$series,
			$rule,
			$dates
		);
	}

	/**
	 * The event's own row in Events Manager's table.
	 *
	 * The dates of a "recurring" series have rows without a post, so a post
	 * has one row: its event, or the series itself.
	 *
	 * @since 2.0.0
	 *
	 * @param int $post_id The event post.
	 * @return array<string, mixed>|null The row; null when the table or the row is missing, as on a site where Events Manager was removed.
	 */
	private function stored( int $post_id ): ?array {
		$wpdb  = Schema::db();
		$table = $wpdb->prefix . 'em_events';
		if ( ! $this->has_table( $table ) ) {
			return null;
		}
		return Schema::row( $wpdb->get_row( $wpdb->prepare( 'SELECT event_start, event_end, event_all_day, event_timezone, location_id FROM %i WHERE post_id = %d ORDER BY event_id ASC LIMIT 1', $table, $post_id ), ARRAY_A ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Events Manager's own table, which no WordPress API reads; an event that was just saved must be read as it now stands.
	}

	/**
	 * What defines a series apart from its dates.
	 *
	 * The first and last day and any hand-picked dates are left out, so
	 * making a series longer does not change what was approved.
	 *
	 * @since 2.0.0
	 *
	 * @param int $event_id The series' Events Manager event ID.
	 * @return array<string, mixed> Each pattern of the series: how often, on which days, at what time and for how long.
	 */
	private function rule( int $event_id ): array {
		$wpdb  = Schema::db();
		$table = $wpdb->prefix . 'em_event_recurrences';
		if ( $event_id <= 0 || ! $this->has_table( $table ) ) {
			return array();
		}
		$rows = Schema::rows( $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE event_id = %d ORDER BY recurrence_order ASC, recurrence_set_id ASC', $table, $event_id ), ARRAY_A ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Events Manager's own table, which no WordPress API reads; a series is read rarely and must be current.
		$rule = array();
		foreach ( $rows as $row ) {
			$pattern = array();
			foreach ( array( 'type', 'interval', 'freq', 'byday', 'byweekno', 'bymonthday', 'duration', 'start_time', 'end_time', 'all_day', 'timezone' ) as $field ) {
				$value             = $row[ 'recurrence_' . $field ] ?? null;
				$pattern[ $field ] = is_scalar( $value ) ? (string) $value : '';
			}
			$rule[] = $pattern;
		}
		return array( 'patterns' => $rule );
	}

	/**
	 * The dates of a series that have not started yet.
	 *
	 * @since 2.0.0
	 *
	 * @param int  $event_id  The series' Events Manager event ID.
	 * @param bool $published Whether the series is published; then only its published dates count.
	 * @param int  $now       The current Unix time.
	 * @return list<array{0: int, 1: int}> Start and end of each date, as Unix time, earliest first. Cancelled and trashed dates are left out.
	 */
	private function dates( int $event_id, bool $published, int $now ): array {
		$wpdb   = Schema::db();
		$events = $wpdb->prefix . 'em_events';
		$sets   = $wpdb->prefix . 'em_event_recurrences';
		if ( $event_id <= 0 || ! $this->has_table( $events ) || ! $this->has_table( $sets ) ) {
			return array();
		}
		// A date's status follows its series (1 published, 0 pending, NULL draft, -1 trash); a date turned off by hand has active status 0.
		$rows  = Schema::rows(
			$wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Events Manager's own tables, which no WordPress API reads; the dates must be current.
				$wpdb->prepare(
					"SELECT event_start, event_end FROM %i
					WHERE event_type = 'recurrence'
					AND recurrence_set_id IN ( SELECT recurrence_set_id FROM %i WHERE event_id = %d )
					AND event_start > %s
					AND ( event_status = 1 OR ( %d = 0 AND ( event_status IS NULL OR event_status = 0 ) ) )
					AND ( event_active_status IS NULL OR event_active_status <> 0 )
					ORDER BY event_start ASC LIMIT %d",
					$events,
					$sets,
					$event_id,
					gmdate( 'Y-m-d H:i:s', $now ),
					$published ? 1 : 0,
					self::MAX_DATES
				),
				ARRAY_A
			)
		);
		$dates = array();
		foreach ( $rows as $row ) {
			$start = Schema::to_timestamp( $row['event_start'] ?? null );
			$end   = Schema::to_timestamp( $row['event_end'] ?? null );
			if ( null !== $start ) {
				$dates[] = array( $start, $end ?? $start );
			}
		}
		return $dates;
	}

	/**
	 * Describes an Events Manager location.
	 *
	 * @since 2.0.0
	 *
	 * @param int $location_id Events Manager's location ID (not a post ID); 0 for none.
	 * @return array{location: string, lat: float|null, lng: float|null} The place on one line (name, address, town) and where it is on the map.
	 */
	private function place( int $location_id ): array {
		$none  = array(
			'location' => '',
			'lat'      => null,
			'lng'      => null,
		);
		$wpdb  = Schema::db();
		$table = $wpdb->prefix . 'em_locations';
		if ( $location_id <= 0 || ! $this->has_table( $table ) ) {
			return $none;
		}
		$post = get_post( Schema::int( $wpdb->get_var( $wpdb->prepare( 'SELECT post_id FROM %i WHERE location_id = %d', $table, $location_id ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Events Manager's own table: the only place its location ID is tied to a post.
		if ( ! $post instanceof \WP_Post || 'location' !== $post->post_type ) {
			return $none;
		}
		$parts = array( wp_strip_all_tags( $post->post_title, true ) );
		foreach ( array( '_location_address', '_location_town' ) as $key ) {
			$value = get_post_meta( $post->ID, $key, true );
			if ( is_string( $value ) && '' !== trim( $value ) && ! in_array( trim( $value ), $parts, true ) ) {
				$parts[] = trim( $value );
			}
		}
		$lat = get_post_meta( $post->ID, '_location_latitude', true );
		$lng = get_post_meta( $post->ID, '_location_longitude', true );
		// Events Manager stores 0, 0 for a place nobody put on the map.
		$mapped = is_numeric( $lat ) && is_numeric( $lng ) && ( 0.0 !== (float) $lat || 0.0 !== (float) $lng ) && abs( (float) $lat ) <= 90 && abs( (float) $lng ) <= 180;
		return array(
			'location' => implode( ', ', array_filter( $parts, static fn ( string $part ): bool => '' !== $part ) ),
			'lat'      => $mapped ? (float) $lat : null,
			'lng'      => $mapped ? (float) $lng : null,
		);
	}

	/**
	 * Tells whether one of Events Manager's tables exists.
	 *
	 * @since 2.0.0
	 *
	 * @param string $table The table name, with its prefix.
	 * @return bool True when it exists.
	 */
	private function has_table( string $table ): bool {
		if ( ! isset( $this->tables[ $table ] ) ) {
			$wpdb                   = Schema::db();
			$this->tables[ $table ] = $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- asked once per request, and only while an event is read.
		}
		return $this->tables[ $table ];
	}
}
