<?php
/**
 * Tests for reading events from Divi Events Extended.
 *
 * @package SocialDispatch\Tests
 * @since   2.0.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Integration\Events;

use SocialDispatch\Database\Schema;
use SocialDispatch\Events\DiviEventsSource;
use SocialDispatch\Events\EventDetails;
use SocialDispatch\Tests\Integration\IntegrationTestCase;

/**
 * Protects what the plugin understands of Divi Events Extended's own events, laid out as that plugin's code (1.3.1) stores them: the event's meta, its venue post and its table of dates.
 *
 * @since 2.0.0
 * @covers \SocialDispatch\Events\DiviEventsSource
 */
final class DiviEventsSourceTest extends IntegrationTestCase {

	/**
	 * "Now": 2100-01-01 00:00:00 UTC.
	 *
	 * @since 2.0.0
	 * @var int
	 */
	private const NOW = 4102444800;

	/**
	 * The post types Divi Events Extended registers for events and venues.
	 *
	 * @since 2.0.0
	 * @var list<string>
	 */
	private const TYPES = array( 'de_event', 'de_venue' );

	/**
	 * Registers the plugin's post types and creates its table of dates, as a real table so that SHOW TABLES sees it.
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
			register_post_type( $type, array( 'public' => true ) );
		}
		$wpdb = Schema::db();
		$this->drop_table();
		$wpdb->query( $wpdb->prepare( 'CREATE TABLE %i ( occurrence_id bigint unsigned NOT NULL AUTO_INCREMENT, event_id bigint unsigned NOT NULL, start_utc datetime NOT NULL, end_utc datetime NOT NULL, start_local datetime NOT NULL, end_local datetime NOT NULL, all_day tinyint NOT NULL DEFAULT 0, sequence int unsigned NOT NULL DEFAULT 0, is_override tinyint NOT NULL DEFAULT 0, PRIMARY KEY (occurrence_id) )', $wpdb->prefix . 'de_event_occurrences' ) ?? '' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test fixture: the plugin's table, with its columns.
	}

	/**
	 * Removes the table and the post types.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function tear_down(): void {
		$this->drop_table();
		foreach ( self::TYPES as $type ) {
			unregister_post_type( $type );
		}
		parent::tear_down();
	}

	/**
	 * Drops the plugin's table of dates.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	private function drop_table(): void {
		$wpdb = Schema::db();
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'de_event_occurrences' ) ?? '' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.DirectDatabaseQuery.SchemaChange -- test fixture cleanup.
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
	 * Adds one date of a Divi Events Extended event to the plugin's table of dates.
	 *
	 * @since 2.0.0
	 *
	 * @param int    $event The event post.
	 * @param string $start Start, UTC; the date lasts two and a half hours.
	 * @return void
	 */
	private function de_date( int $event, string $start ): void {
		$wpdb = Schema::db();
		$end  = gmdate( 'Y-m-d H:i:s', (int) strtotime( $start . ' UTC' ) + 9000 );
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test fixture.
			$wpdb->prefix . 'de_event_occurrences',
			array(
				'event_id'    => $event,
				'start_utc'   => $start,
				'end_utc'     => $end,
				'start_local' => $start,
				'end_local'   => $end,
			)
		);
	}

	/**
	 * Rule: a single event of Divi Events Extended gives its one date from the UTC fields, its zone, and its venue as "name, address, city" with the position someone gave it on the map; the link of an online event is not read.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_divi_events_extended_single_event(): void {
		$venue = $this->post(
			'de_venue',
			array(
				'_de_venue_address' => '1 Main Street',
				'_de_venue_city'    => 'Dublin',
				'_de_venue_lat'     => '53.3498000',
				'_de_venue_lng'     => '-6.2603000',
			),
			'publish',
			'Town Hall'
		);
		$post  = $this->post(
			'de_event',
			array(
				'_de_event_start_utc'   => '2100-01-01 10:00:00',
				'_de_event_end_utc'     => '2100-01-01 12:30:00',
				'_de_event_start_local' => '2100-01-01 10:00:00',
				'_de_event_end_local'   => '2100-01-01 12:30:00',
				'_de_event_timezone'    => 'Europe/Dublin',
				'_de_event_all_day'     => '0',
				'_de_event_rrule'       => '',
				'_de_event_venue_id'    => $venue->ID,
				'_de_event_virtual_url' => 'https://meet.example/secret-room',
			)
		);

		$details = ( new DiviEventsSource() )->read( $post, self::NOW );
		$this->assertInstanceOf( EventDetails::class, $details );
		$this->assertSame( 'divi_events_extended', $details->source );
		$this->assertFalse( $details->series );
		$this->assertSame( array(), $details->rule );
		$this->assertFalse( $details->all_day );
		$this->assertSame( 'Europe/Dublin', $details->timezone );
		$this->assertSame( 'Town Hall, 1 Main Street, Dublin', $details->location );
		$this->assertSame( array( 53.3498, -6.2603 ), array( $details->lat, $details->lng ) );
		$this->assertCount( 1, $details->occurrences );
		$this->assertSame( array( 'single', 4102480800, 4102489800 ), array( $details->occurrences[0]->key, $details->occurrences[0]->start, $details->occurrences[0]->end ) );
		$this->assertStringNotContainsString( 'secret-room', (string) wp_json_encode( $details ), 'The plugin can keep an online event\'s link for people who booked.' );
	}

	/**
	 * Rule: what Divi Events Extended leaves out is read as its default: without UTC fields the local ones count in the event's zone, a time still to be announced is a day without a time, a venue nobody placed on the map has no position, a venue of another kind is no venue, and an event without a start is not an event yet.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_divi_events_extended_defaults(): void {
		$venue   = $this->post( 'de_venue', array( '_de_venue_city' => 'Town Hall' ), 'publish', 'Town Hall' );
		$source  = new DiviEventsSource();
		$details = $source->read(
			$this->post(
				'de_event',
				array(
					'_de_event_start_local' => '2100-01-01 10:00:00',
					'_de_event_timezone'    => 'America/New_York',
					'_de_event_tba'         => '1',
					'_de_event_venue_id'    => $venue->ID,
				)
			),
			self::NOW
		);
		$this->assertNotNull( $details );
		$this->assertSame( 4102498800, $details->occurrences[0]->start, 'Ten in the morning in New York is three in the afternoon UTC.' );
		$this->assertSame( $details->occurrences[0]->start, $details->occurrences[0]->end, 'No end is the start.' );
		$this->assertTrue( $details->all_day );
		$this->assertSame( 'Town Hall', $details->location, 'A city equal to the name is not repeated.' );
		$this->assertNull( $details->lat );

		$this->assertNull( $source->read( $this->post( 'de_event', array( '_de_event_timezone' => 'UTC' ) ), self::NOW ) );
		$elsewhere = $source->read(
			$this->post(
				'de_event',
				array(
					'_de_event_start_utc' => '2100-01-01 10:00:00',
					'_de_event_end_utc'   => '2099-12-31 10:00:00',
					'_de_event_all_day'   => '1',
					'_de_event_venue_id'  => $this->post( 'post', array() )->ID,
				)
			),
			self::NOW
		);
		$this->assertNotNull( $elsewhere );
		$this->assertSame( '', $elsewhere->location );
		$this->assertTrue( $elsewhere->all_day );
		$this->assertSame( $elsewhere->occurrences[0]->start, $elsewhere->occurrences[0]->end, 'An end before the start is the start.' );
		$this->assertSame( wp_timezone()->getName(), $elsewhere->timezone, 'Without a stored zone the site\'s zone is used.' );
	}

	/**
	 * Rule: a repeating event of Divi Events Extended gives the dates still to come from the plugin's table of dates, and its rule says how it repeats, which dates it skips, at what time and for how long, but not when it stops; without the table (the plugin was removed) it has no dates and nothing fails.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_divi_events_extended_series(): void {
		$meta = array(
			'_de_event_start_utc' => '2099-12-18 10:00:00',
			'_de_event_end_utc'   => '2099-12-18 12:30:00',
			'_de_event_timezone'  => 'UTC',
			'_de_event_rrule'     => 'FREQ=WEEKLY;BYDAY=FR;COUNT=10',
			'_de_event_exdates'   => array( '2100-01-22' ),
		);
		$post = $this->post( 'de_event', $meta );
		foreach ( array( '1999-12-31 10:00:00', '2100-01-08 10:00:00', '2100-01-01 10:00:00', '2100-01-15 10:00:00' ) as $start ) {
			$this->de_date( $post->ID, $start );
		}
		// Another event's dates are not this event's.
		$this->de_date( $post->ID + 1000, '2100-01-02 10:00:00' );

		$source  = new DiviEventsSource();
		$details = $source->read( $post, self::NOW );
		$this->assertNotNull( $details );
		$this->assertTrue( $details->series );
		$this->assertSame( array( 'd21000101', 'd21000108', 'd21000115' ), array_column( $details->occurrences, 'key' ), 'Earliest first, and the date that is over is left out.' );
		$this->assertSame( array( 4102480800, 4102489800 ), array( $details->occurrences[0]->start, $details->occurrences[0]->end ) );
		$this->assertSame(
			array(
				'patterns' => array( 'BYDAY=FR;FREQ=WEEKLY' ),
				'skipped'  => array( '2100-01-22' ),
				'time'     => '10:00',
				'length'   => 9000,
			),
			$details->rule
		);

		$longer = $source->read( $this->post( 'de_event', array_merge( $meta, array( '_de_event_rrule' => 'freq=weekly;byday=FR;UNTIL=21010101T000000Z' ) ) ), self::NOW );
		$this->assertNotNull( $longer );
		$this->assertSame( $details->rule, $longer->rule, 'Making a series longer changes nothing that was approved.' );
		$this->assertSame( array(), $longer->occurrences, 'A series whose dates the plugin has not listed yet has none.' );

		foreach (
			array(
				'_de_event_rrule'   => 'FREQ=WEEKLY;BYDAY=TU;COUNT=10',
				'_de_event_exdates' => array( '2100-01-22', '2100-01-29' ),
				'_de_event_end_utc' => '2099-12-18 13:00:00',
			) as $key => $value
		) {
			$other = $source->read( $this->post( 'de_event', array_merge( $meta, array( $key => $value ) ) ), self::NOW );
			$this->assertNotNull( $other );
			$this->assertNotSame( $details->rule, $other->rule, $key . ' is part of what a series is.' );
		}

		$this->drop_table();
		$gone = ( new DiviEventsSource() )->read( $post, self::NOW );
		$this->assertNotNull( $gone );
		$this->assertTrue( $gone->series );
		$this->assertSame( array(), $gone->occurrences );
	}
}
