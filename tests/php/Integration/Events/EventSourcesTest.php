<?php
/**
 * Tests for reading events from Events Manager and The Events Calendar, and for the registry of sources.
 *
 * @package SocialDispatch\Tests
 * @since   2.0.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Integration\Events;

use SocialDispatch\Database\Schema;
use SocialDispatch\Events\EventDetails;
use SocialDispatch\Events\EventsCalendarSource;
use SocialDispatch\Events\EventsManagerSource;
use SocialDispatch\Events\Sources;
use SocialDispatch\Tests\Integration\IntegrationTestCase;

/**
 * Protects how each events plugin's stored data is understood: the post meta and tables are laid out here as those plugins write them (docs/ARCHITECTURE.md, section 13).
 *
 * @since 2.0.0
 * @covers \SocialDispatch\Events\EventsManagerSource
 * @covers \SocialDispatch\Events\EventsCalendarSource
 * @covers \SocialDispatch\Events\EventDetails
 * @covers \SocialDispatch\Events\Sources
 */
final class EventSourcesTest extends IntegrationTestCase {

	/**
	 * "Now" for every read: 2100-01-01 00:00 UTC.
	 *
	 * @since 2.0.0
	 * @var int
	 */
	private const NOW = 4102444800;

	/**
	 * The post types the events plugins register.
	 *
	 * @since 2.0.0
	 * @var list<string>
	 */
	private const TYPES = array( 'event', 'event-recurring', 'location', 'tribe_events', 'tribe_venue', 'de_event' );

	/**
	 * Registers the plugins' post types and creates their tables, as real tables so that SHOW TABLES sees them.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		foreach ( self::TYPES as $type ) {
			register_post_type( $type, array( 'public' => 'event-recurring' !== $type ) );
		}
		$wpdb = Schema::db();
		$this->drop_tables();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- test fixtures: the tables of the events plugins, with the columns the plugin reads.
		$wpdb->query( $wpdb->prepare( 'CREATE TABLE %i ( event_id bigint unsigned NOT NULL AUTO_INCREMENT, post_id bigint unsigned NULL, event_type varchar(20) NULL, event_status int NULL, event_active_status int NULL DEFAULT 1, event_start datetime NULL, event_end datetime NULL, event_all_day int NULL, event_timezone varchar(60) NULL, location_id bigint unsigned NULL, recurrence_set_id bigint unsigned NULL, PRIMARY KEY (event_id) )', $wpdb->prefix . 'em_events' ) ?? '' );
		$wpdb->query( $wpdb->prepare( 'CREATE TABLE %i ( recurrence_set_id bigint unsigned NOT NULL AUTO_INCREMENT, event_id bigint unsigned NULL, recurrence_order int NULL DEFAULT 1, recurrence_type varchar(20) NULL, recurrence_interval int NULL, recurrence_freq varchar(20) NULL, recurrence_byday varchar(20) NULL, recurrence_byweekno int NULL, recurrence_bymonthday int NULL, recurrence_duration int NULL, recurrence_start_time time NULL, recurrence_end_time time NULL, recurrence_all_day int NULL, recurrence_timezone varchar(60) NULL, recurrence_end_date date NULL, PRIMARY KEY (recurrence_set_id) )', $wpdb->prefix . 'em_event_recurrences' ) ?? '' );
		$wpdb->query( $wpdb->prepare( 'CREATE TABLE %i ( location_id bigint unsigned NOT NULL AUTO_INCREMENT, post_id bigint unsigned NULL, PRIMARY KEY (location_id) )', $wpdb->prefix . 'em_locations' ) ?? '' );
		$wpdb->query( $wpdb->prepare( 'CREATE TABLE %i ( occurrence_id bigint unsigned NOT NULL AUTO_INCREMENT, post_id bigint unsigned NULL, start_date_utc datetime NULL, end_date_utc datetime NULL, PRIMARY KEY (occurrence_id) )', $wpdb->prefix . 'tec_occurrences' ) ?? '' );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Removes the tables and post types.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function tear_down(): void {
		$this->drop_tables();
		foreach ( self::TYPES as $type ) {
			unregister_post_type( $type );
		}
		Sources::shared()->flush();
		parent::tear_down();
	}

	/**
	 * Drops the events plugins' tables.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	private function drop_tables(): void {
		$wpdb = Schema::db();
		foreach ( array( 'em_events', 'em_event_recurrences', 'em_locations', 'tec_occurrences' ) as $table ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . $table ) ?? '' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.DirectDatabaseQuery.SchemaChange -- test fixture cleanup.
		}
	}

	/**
	 * Creates a post with meta.
	 *
	 * @since 2.0.0
	 *
	 * @param string               $type   The post type.
	 * @param array<string, mixed> $meta   Its meta.
	 * @param string               $status The post status.
	 * @param string               $title  The title.
	 * @return \WP_Post The post.
	 */
	private function post( string $type, array $meta, string $status = 'publish', string $title = 'Spring ride' ): \WP_Post {
		$post = get_post(
			self::factory()->post->create(
				array(
					'post_type'    => $type,
					'post_status'  => $status,
					'post_title'   => $title,
					'post_excerpt' => '',
					'post_content' => "<!-- wp:paragraph -->\n<p>Sixty <strong>easy</strong> kilometres &amp; cake.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:paragraph -->\n<p>Bring   lights. [gallery]</p>\n<!-- /wp:paragraph -->",
					'meta_input'   => $meta,
				)
			)
		);
		$this->assertInstanceOf( \WP_Post::class, $post );
		return $post;
	}

	/**
	 * Adds an Events Manager location and returns its location ID.
	 *
	 * @since 2.0.0
	 *
	 * @param array<string, mixed> $meta The location's meta.
	 * @return int The location ID, which is not the post ID.
	 */
	private function em_location( array $meta ): int {
		$wpdb = Schema::db();
		$post = $this->post( 'location', $meta, 'publish', 'Town Hall' );
		// Events Manager's IDs are its own; starting high keeps them apart from post IDs.
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test fixture.
			$wpdb->prefix . 'em_locations',
			array(
				'location_id' => 5000 + $post->ID,
				'post_id'     => $post->ID,
			)
		);
		return 5000 + $post->ID;
	}

	/**
	 * Adds one date of an Events Manager series.
	 *
	 * @since 2.0.0
	 *
	 * @param int      $set    The recurrence set it belongs to.
	 * @param string   $start  Start, UTC.
	 * @param int|null $status Events Manager's status: 1 published, 0 pending, null draft.
	 * @param int      $active Its active status: 1 active, 0 cancelled.
	 * @return void
	 */
	private function em_date( int $set, string $start, ?int $status = 1, int $active = 1 ): void {
		$wpdb = Schema::db();
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test fixture.
			$wpdb->prefix . 'em_events',
			array(
				'event_type'          => 'recurrence',
				'event_status'        => $status,
				'event_active_status' => $active,
				'event_start'         => $start,
				'event_end'           => gmdate( 'Y-m-d H:i:s', (int) strtotime( $start . ' UTC' ) + 7200 ),
				'recurrence_set_id'   => $set,
			)
		);
	}

	/**
	 * Rule: a single Events Manager event gives its one date, its zone, and its place as "name, address, town" with its map position.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_events_manager_single_event(): void {
		$location = $this->em_location(
			array(
				'_location_address'   => '1 Main Street',
				'_location_town'      => 'Dublin',
				'_location_latitude'  => '53.3498',
				'_location_longitude' => '-6.2603',
			)
		);
		$post     = $this->post(
			'event',
			array(
				'_event_type'     => 'single',
				'_event_start'    => '2100-01-01 10:00:00',
				'_event_end'      => '2100-01-01 12:30:00',
				'_event_timezone' => 'Europe/Dublin',
				'_location_id'    => $location,
			)
		);

		$details = ( new EventsManagerSource() )->read( $post, self::NOW );
		$this->assertInstanceOf( EventDetails::class, $details );
		$this->assertSame( 'events_manager', $details->source );
		$this->assertFalse( $details->series );
		$this->assertFalse( $details->all_day );
		$this->assertSame( 'Europe/Dublin', $details->timezone );
		$this->assertSame( "Sixty easy kilometres & cake.\n\nBring lights.", $details->description, 'Blocks, tags, entities and shortcodes are gone; paragraphs stay apart.' );
		$this->assertSame( 'Town Hall, 1 Main Street, Dublin', $details->location );
		$this->assertSame( array( 53.3498, -6.2603 ), array( $details->lat, $details->lng ) );
		$this->assertCount( 1, $details->occurrences );
		$this->assertSame( array( 'single', 4102480800, 4102489800 ), array( $details->occurrences[0]->key, $details->occurrences[0]->start, $details->occurrences[0]->end ) );
	}

	/**
	 * Rule: an event is read as Events Manager now holds it. Events Manager 7.10 writes the start and end meta with the times of the save before, so the event's own row decides its start, end, zone, all-day flag and place, and the meta is only what is read when there is no row.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_events_manager_reads_the_event_as_last_saved(): void {
		$old_place = $this->em_location( array( '_location_town' => 'Cork' ) );
		$new_place = $this->em_location(
			array(
				'_location_address' => '1 Main Street',
				'_location_town'    => 'Dublin',
			)
		);
		$post      = $this->post(
			'event',
			array(
				'_event_type'     => 'single',
				'_event_start'    => '2100-01-01 10:00:00',
				'_event_end'      => '2100-01-01 12:30:00',
				'_event_timezone' => 'UTC',
				'_event_all_day'  => '1',
				'_location_id'    => $old_place,
			)
		);
		$source    = new EventsManagerSource();
		$before    = $source->read( $post, self::NOW );
		$this->assertNotNull( $before );
		$this->assertSame( 4102480800, $before->occurrences[0]->start, 'Without a row the meta is what there is.' );

		$wpdb = Schema::db();
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test fixture: the row Events Manager keeps for the event.
			$wpdb->prefix . 'em_events',
			array(
				'post_id'        => $post->ID,
				'event_type'     => 'single',
				'event_status'   => 1,
				'event_start'    => '2100-01-01 11:00:00',
				'event_end'      => '2100-01-01 13:00:00',
				'event_all_day'  => 0,
				'event_timezone' => 'Europe/Dublin',
				'location_id'    => $new_place,
			)
		);
		$after = $source->read( $post, self::NOW );
		$this->assertNotNull( $after );
		$this->assertSame( array( 4102484400, 4102491600 ), array( $after->occurrences[0]->start, $after->occurrences[0]->end ), 'The row holds the new time; the meta still holds the old one.' );
		$this->assertSame( 'Europe/Dublin', $after->timezone );
		$this->assertFalse( $after->all_day );
		$this->assertSame( 'Town Hall, 1 Main Street, Dublin', $after->location );
	}

	/**
	 * Rule: what Events Manager leaves out is read as its default: no end is the start, an all-day flag is kept, a place nobody put on the map has no position, an offset zone is understood, and an event without a start is not an event yet.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_events_manager_defaults(): void {
		$location = $this->em_location(
			array(
				'_location_town'      => 'Town Hall',
				'_location_latitude'  => '0',
				'_location_longitude' => '0',
			)
		);
		$source   = new EventsManagerSource();
		$details  = $source->read(
			$this->post(
				'event',
				array(
					'_event_start'    => '2100-01-01 10:00:00',
					'_event_all_day'  => '1',
					'_event_timezone' => 'UTC+5.5',
					'_location_id'    => $location,
				)
			),
			self::NOW
		);
		$this->assertNotNull( $details );
		$this->assertTrue( $details->all_day );
		$this->assertSame( '+05:30', $details->timezone );
		$this->assertSame( 'Town Hall', $details->location, 'A town equal to the name is not repeated.' );
		$this->assertNull( $details->lat );
		$this->assertSame( $details->occurrences[0]->start, $details->occurrences[0]->end );

		$this->assertNull( $source->read( $this->post( 'event', array( '_event_type' => 'single' ) ), self::NOW ) );
		$nowhere = $source->read(
			$this->post(
				'event',
				array(
					'_event_start' => '2100-01-01 10:00:00',
					'_location_id' => 424242,
				)
			),
			self::NOW
		);
		$this->assertNotNull( $nowhere );
		$this->assertSame( '', $nowhere->location );
		$this->assertSame( wp_timezone()->getName(), $nowhere->timezone, 'Without a stored zone the site\'s zone is used.' );
	}

	/**
	 * Rule: a repeating Events Manager event gives the dates of its own recurrence sets that are still to come and not cancelled, and its rule says how it repeats but not when it stops.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_events_manager_series(): void {
		$wpdb = Schema::db();
		$post = $this->post(
			'event-recurring',
			array(
				'_event_id'       => 77,
				'_event_type'     => 'recurring',
				'_event_timezone' => 'Europe/Dublin',
			)
		);
		foreach ( array( array( 3, 77 ), array( 9, 88 ) ) as list( $set, $event ) ) {
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test fixture.
				$wpdb->prefix . 'em_event_recurrences',
				array(
					'recurrence_set_id'     => $set,
					'event_id'              => $event,
					'recurrence_type'       => 'include',
					'recurrence_interval'   => 1,
					'recurrence_freq'       => 'weekly',
					'recurrence_byday'      => '5',
					'recurrence_start_time' => '10:00:00',
					'recurrence_end_time'   => '12:00:00',
					'recurrence_end_date'   => '2100-03-01',
				)
			);
		}
		$this->em_date( 3, '2100-01-15 10:00:00' );
		$this->em_date( 3, '2100-01-08 10:00:00' );
		$this->em_date( 3, '2099-12-25 10:00:00' );
		$this->em_date( 3, '2100-01-22 10:00:00', 1, 0 );
		$this->em_date( 3, '2100-01-29 10:00:00', 0 );
		$this->em_date( 3, '2100-02-05 10:00:00', null );
		$this->em_date( 9, '2100-01-09 10:00:00' );

		$source  = new EventsManagerSource();
		$details = $source->read( $post, self::NOW );
		$this->assertNotNull( $details );
		$this->assertTrue( $details->series );
		$this->assertSame( array( 'd21000108', 'd21000115' ), array_column( $details->occurrences, 'key' ), 'Past, cancelled, unpublished and other series\' dates are left out.' );
		$this->assertSame( 4103085600, $details->occurrences[0]->start );
		$this->assertSame( 4103092800, $details->occurrences[0]->end );
		$this->assertSame(
			array(
				'patterns' => array(
					array(
						'type'       => 'include',
						'interval'   => '1',
						'freq'       => 'weekly',
						'byday'      => '5',
						'byweekno'   => '',
						'bymonthday' => '',
						'duration'   => '',
						'start_time' => '10:00:00',
						'end_time'   => '12:00:00',
						'all_day'    => '',
						'timezone'   => '',
					),
				),
			),
			$details->rule
		);

		// While the series is a draft, its dates are too, and are still listed so it can be prepared.
		wp_update_post(
			array(
				'ID'          => $post->ID,
				'post_status' => 'draft',
			)
		);
		$draft = get_post( $post->ID );
		$this->assertInstanceOf( \WP_Post::class, $draft );
		$dates = $source->read( $draft, self::NOW );
		$this->assertNotNull( $dates );
		$this->assertSame( array( 'd21000108', 'd21000115', 'd21000129', 'd21000205' ), array_column( $dates->occurrences, 'key' ), 'Pending and draft dates join the published ones; a cancelled date never does.' );

		// A series stored as an ordinary event post that repeats is read the same way.
		$repeating = $source->read(
			$this->post(
				'event',
				array(
					'_event_id'   => 88,
					'_event_type' => 'repeating',
				)
			),
			self::NOW
		);
		$this->assertNotNull( $repeating );
		$this->assertTrue( $repeating->series );
		$this->assertCount( 1, $repeating->occurrences );
	}

	/**
	 * Rule: without Events Manager's tables (the plugin was removed) a series has no dates and a place no name, and nothing fails.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_events_manager_without_its_tables(): void {
		$this->drop_tables();
		$details = ( new EventsManagerSource() )->read(
			$this->post(
				'event-recurring',
				array(
					'_event_id'    => 77,
					'_location_id' => 5,
				)
			),
			self::NOW
		);
		$this->assertNotNull( $details );
		$this->assertTrue( $details->series );
		$this->assertSame( array(), $details->occurrences );
		$this->assertSame( array(), $details->rule );
		$this->assertSame( '', $details->location );
	}

	/**
	 * Rule: a single event of The Events Calendar gives its date from the UTC fields (or the local ones in the event's zone), its all-day flag and its venue.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_the_events_calendar_single_event(): void {
		$venue  = $this->post(
			'tribe_venue',
			array(
				'_VenueAddress' => '1 Main Street',
				'_VenueCity'    => 'Dublin',
				'_VenueLat'     => '53.3498',
				'_VenueLng'     => '-6.2603',
			),
			'publish',
			'Town Hall'
		);
		$source = new EventsCalendarSource();
		$utc    = $source->read(
			$this->post(
				'tribe_events',
				array(
					'_EventStartDateUTC' => '2100-01-01 10:00:00',
					'_EventEndDateUTC'   => '2100-01-01 12:00:00',
					'_EventTimezone'     => 'America/New_York',
					'_EventAllDay'       => 'yes',
					'_EventVenueID'      => $venue->ID,
				)
			),
			self::NOW
		);
		$this->assertNotNull( $utc );
		$this->assertSame( 'the_events_calendar', $utc->source );
		$this->assertFalse( $utc->series );
		$this->assertTrue( $utc->all_day );
		$this->assertSame( 'America/New_York', $utc->timezone );
		$this->assertSame( 'Town Hall, 1 Main Street, Dublin', $utc->location );
		$this->assertSame( array( 53.3498, -6.2603 ), array( $utc->lat, $utc->lng ) );
		$this->assertSame( array( 4102480800, 4102488000 ), array( $utc->occurrences[0]->start, $utc->occurrences[0]->end ) );

		$local = $source->read(
			$this->post(
				'tribe_events',
				array(
					'_EventStartDate' => '2100-01-01 05:00:00',
					'_EventTimezone'  => 'America/New_York',
					'_EventVenueID'   => $this->post( 'post', array() )->ID,
				)
			),
			self::NOW
		);
		$this->assertNotNull( $local );
		$this->assertSame( 4102480800, $local->occurrences[0]->start );
		$this->assertSame( '', $local->location, 'A post that is not a venue is not read as one.' );
		$this->assertNull( $source->read( $this->post( 'tribe_events', array() ), self::NOW ) );
	}

	/**
	 * Rule: a repeating event of The Events Calendar gives its dates to come from the occurrences table, and its rule leaves out when the series stops, so a longer series needs no new approval.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_the_events_calendar_series(): void {
		$wpdb = Schema::db();
		$rule = array(
			'rules'      => array(
				array(
					'type'           => 'Custom',
					'custom'         => array(
						'type'     => 'Weekly',
						'interval' => 1,
					),
					'end-type'       => 'After',
					'end-count'      => 5,
					'EventStartDate' => '2100-01-01 10:00:00',
				),
			),
			'exclusions' => array(),
		);
		$post = $this->post(
			'tribe_events',
			array(
				'_EventStartDateUTC' => '2100-01-01 10:00:00',
				'_EventEndDateUTC'   => '2100-01-01 12:00:00',
				'_EventTimezone'     => 'Europe/Dublin',
				'_EventRecurrence'   => $rule,
			)
		);
		foreach ( array( '2100-01-08', '2099-12-25', '2100-01-01' ) as $day ) {
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test fixture.
				$wpdb->prefix . 'tec_occurrences',
				array(
					'post_id'        => $post->ID,
					'start_date_utc' => $day . ' 10:00:00',
					'end_date_utc'   => $day . ' 12:00:00',
				)
			);
		}

		$source  = new EventsCalendarSource();
		$details = $source->read( $post, self::NOW );
		$this->assertNotNull( $details );
		$this->assertTrue( $details->series );
		$this->assertSame( array( 'd21000101', 'd21000108' ), array_column( $details->occurrences, 'key' ) );
		$this->assertSame( '10:00', $details->rule['time'] ?? null );
		$this->assertSame( 7200, $details->rule['length'] ?? null );

		$rule['rules'][0]['end-count'] = 50;
		wp_update_post(
			array(
				'ID'         => $post->ID,
				'meta_input' => array( '_EventRecurrence' => $rule ),
			)
		);
		$longer = $source->read( $post, self::NOW );
		$this->assertNotNull( $longer );
		$this->assertSame( $details->rule, $longer->rule, 'A longer series is the same series.' );

		$rule['rules'][0]['custom']['interval'] = 2;
		wp_update_post(
			array(
				'ID'         => $post->ID,
				'meta_input' => array( '_EventRecurrence' => $rule ),
			)
		);
		$other = $source->read( $post, self::NOW );
		$this->assertNotNull( $other );
		$this->assertNotSame( $details->rule, $other->rule );
	}

	/**
	 * Rule: the registry knows an event by its post type, lists only the post types that exist on the site, and ignores whatever a filter adds that is not a source.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_the_registry_reads_by_post_type(): void {
		$junk = static function ( array $sources ): array {
			$sources[] = 'not a source';
			$sources[] = new \stdClass();
			return $sources;
		};
		add_filter( 'socdis_event_sources', $junk );
		$sources = Sources::shared();
		$sources->flush();

		$this->assertSame( array( 'events_manager', 'the_events_calendar', 'divi_events_extended' ), array_keys( $sources->all() ) );
		unregister_post_type( 'tribe_events' );
		$this->assertSame(
			array(
				'event'           => 'Events Manager',
				'event-recurring' => 'Events Manager',
				'de_event'        => 'Divi Events Extended',
			),
			$sources->post_types()
		);
		register_post_type( 'tribe_events', array( 'public' => true ) );

		$event = $this->post( 'event', array( '_event_start' => '2100-01-01 10:00:00' ) );
		$this->assertTrue( $sources->is_event( $event->ID ) );
		$this->assertFalse( $sources->is_event( $this->post( 'post', array() )->ID ) );
		$this->assertFalse( $sources->is_event( 0 ) );
		$this->assertNotNull( $sources->read( $event->ID, self::NOW ) );
		$this->assertNull( $sources->read( 999999, self::NOW ) );

		add_filter( 'socdis_event_sources', '__return_false' );
		$sources->flush();
		$this->assertCount( 3, $sources->all(), 'A filter that returns no list leaves the plugin\'s own sources.' );
		remove_filter( 'socdis_event_sources', '__return_false' );
		remove_filter( 'socdis_event_sources', $junk );
	}
}
