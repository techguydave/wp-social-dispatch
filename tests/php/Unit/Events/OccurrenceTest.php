<?php
/**
 * Unit tests for the dates of an event.
 *
 * @package SocialDispatch\Tests
 * @since   2.0.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Unit\Events;

use PHPUnit\Framework\TestCase;
use SocialDispatch\Adapters\Event;
use SocialDispatch\Events\EventDetails;
use SocialDispatch\Events\Occurrence;

/**
 * Protects how the dates of a repeating event are told apart (docs/ARCHITECTURE.md, section 13).
 *
 * @since 2.0.0
 * @covers \SocialDispatch\Events\Occurrence
 * @covers \SocialDispatch\Events\EventDetails
 * @covers \SocialDispatch\Adapters\Event
 */
final class OccurrenceTest extends TestCase {

	/**
	 * Rule: a date of a series is known by its day in the event's own time zone, so moving its hour keeps it the same date, and two dates on one day stay apart.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_series_dates_are_keyed_by_local_day(): void {
		// 2027-01-09 23:30 UTC is already the 10th in Tokyo.
		$late  = 1799537400;
		$dates = Occurrence::series(
			array(
				array( $late + 86400 * 7, $late + 86400 * 7 + 3600 ),
				array( $late, $late + 3600 ),
				array( $late + 7200, $late + 3600 ),
			),
			new \DateTimeZone( 'Asia/Tokyo' )
		);

		$this->assertSame( array( 'd20270110', 'd20270110-2', 'd20270117' ), array_column( $dates, 'key' ), 'Earliest first; the second date of a day gets a suffix.' );
		$this->assertSame( $late, $dates[0]->start );
		$this->assertSame( $late + 7200, $dates[1]->end, 'An end before the start is raised to the start.' );
		$this->assertSame( 'd20270109', Occurrence::series( array( array( $late, $late ) ), new \DateTimeZone( 'UTC' ) )[0]->key );
		$this->assertSame( array(), Occurrence::series( array(), new \DateTimeZone( 'UTC' ) ) );
	}

	/**
	 * Rule: a single event always shows its one date; a series shows as many as are kept live, and at least one.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_window_limits_a_series_only(): void {
		$dates  = Occurrence::series( array( array( 100, 200 ), array( 86500, 86600 ), array( 172900, 173000 ) ), new \DateTimeZone( 'UTC' ) );
		$series = new EventDetails( 'x', '', 'UTC', false, '', null, null, true, array(), $dates );
		$this->assertCount( 2, $series->window( 2 ) );
		$this->assertCount( 1, $series->window( 0 ) );
		$this->assertCount( 3, $series->window( 12 ) );
		$this->assertSame( $dates[1], $series->occurrence( 'd19700102' ) );
		$this->assertNull( $series->occurrence( 'd19700105' ) );

		$single = new EventDetails( 'x', '', 'UTC', false, '', null, null, false, array(), array( new Occurrence( Occurrence::SINGLE, 100, 200 ) ) );
		$this->assertCount( 1, $single->window( 0 ) );
		$this->assertSame( 100, $single->window( 4 )[0]->start );
	}

	/**
	 * Rule: Events Manager's "UTC+5.5" style offsets and plain zone names are both understood.
	 *
	 * @since 2.0.0
	 *
	 * @dataProvider zones
	 *
	 * @param string $stored   What the events plugin stored.
	 * @param string $expected The zone's name as PHP gives it.
	 * @return void
	 */
	public function test_time_zones_are_read( string $stored, string $expected ): void {
		$this->assertSame( $expected, EventDetails::timezone( $stored )->getName() );
	}

	/**
	 * Stored zones and what they mean.
	 *
	 * @since 2.0.0
	 *
	 * @return array<string, array{0: string, 1: string}> Stored value and zone name.
	 */
	public static function zones(): array {
		return array(
			'name'           => array( 'Europe/Dublin', 'Europe/Dublin' ),
			'name, spaces'   => array( ' America/New_York ', 'America/New_York' ),
			'utc'            => array( 'UTC', 'UTC' ),
			'whole offset'   => array( 'UTC+2', '+02:00' ),
			'negative'       => array( 'UTC-10', '-10:00' ),
			'half hour'      => array( 'UTC+5.5', '+05:30' ),
			'three quarters' => array( 'UTC+5.75', '+05:45' ),
		);
	}

	/**
	 * Rule: an adapter gets each date of a series as the same event at another time, and reads its times in the event's zone.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_event_moves_to_a_date_and_reads_local_time(): void {
		$event = new Event( 'About', 100, 200, false, 'America/New_York', 'Here', 1.5, 2.5, array( 7 ), 'd1', true );
		// 2027-07-04, 15:00 to 17:00 UTC.
		$moved = $event->at( 'd2', 1814713200, 1814720400 );

		$this->assertSame( 'd2', $moved->key );
		$this->assertSame( 1814720400, $moved->end );
		$this->assertSame( array( 'About', 'Here', 1.5, 2.5, array( 7 ), true ), array( $moved->description, $moved->location, $moved->lat, $moved->lng, $moved->routes, $moved->series ) );
		$this->assertSame( '2027-07-04 11:00', $moved->local( $moved->start )->format( 'Y-m-d H:i' ) );
		$this->assertSame( '15:00', ( new Event( '', 0, 0, timezone: 'Not/AZone' ) )->local( $moved->start )->format( 'H:i' ), 'An unknown zone reads as UTC.' );
	}
}
