<?php
/**
 * A made-up events plugin for tests.
 *
 * @package SocialDispatch\Tests
 * @since   1.6.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Integration\Events;

use SocialDispatch\Events\EventDetails;
use SocialDispatch\Events\EventSource;
use SocialDispatch\Events\Occurrence;

/**
 * Says what a test told it to about each event post, so the sync can be checked without an events plugin's tables.
 *
 * @since 1.6.0
 */
final class FakeEventSource implements EventSource {

	/**
	 * The post type of its events.
	 *
	 * @since 1.6.0
	 * @var string
	 */
	public const TYPE = 'socdis_test_event';

	/**
	 * Start and end of each date, by post ID.
	 *
	 * @since 1.6.0
	 * @var array<int, list<array{0: int, 1: int}>>
	 */
	public static array $dates = array();

	/**
	 * The rule of each series, by post ID; a post without one is a single event.
	 *
	 * @since 1.6.0
	 * @var array<int, array<string, mixed>>
	 */
	public static array $rules = array();

	/**
	 * Where each event happens, by post ID.
	 *
	 * @since 1.6.0
	 * @var array<int, string>
	 */
	public static array $places = array();

	/**
	 * {@inheritDoc}
	 *
	 * @since 1.6.0
	 */
	public function slug(): string {
		return 'fake_source';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 1.6.0
	 */
	public function name(): string {
		return 'Fake Events Plugin';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 1.6.0
	 */
	public function post_types(): array {
		return array( self::TYPE );
	}

	/**
	 * Reads what the test set for the post.
	 *
	 * @since 1.6.0
	 *
	 * @param \WP_Post $post The event post.
	 * @param int      $now  The current Unix time.
	 * @return EventDetails|null The event; null when the test gave it no dates at all.
	 */
	public function read( \WP_Post $post, int $now ): ?EventDetails {
		if ( ! isset( self::$dates[ $post->ID ] ) ) {
			return null;
		}
		$zone   = new \DateTimeZone( 'Europe/Dublin' );
		$series = isset( self::$rules[ $post->ID ] );
		$times  = self::$dates[ $post->ID ];
		if ( $series ) {
			// Like the real sources: a series lists only the dates that have not started.
			$times = array_values( array_filter( $times, static fn ( array $time ): bool => $time[0] > $now ) );
			$dates = Occurrence::series( $times, $zone );
		} else {
			$dates = array() === $times ? array() : array( new Occurrence( Occurrence::SINGLE, $times[0][0], $times[0][1] ) );
		}
		return new EventDetails( $this->slug(), EventDetails::describe( $post ), $zone->getName(), false, self::$places[ $post->ID ] ?? 'Town Hall', 53.35, -6.26, $series, self::$rules[ $post->ID ] ?? array(), $dates );
	}
}
