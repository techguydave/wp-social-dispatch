<?php
/**
 * Tests for leaving events kept in step on a platform out of the calendar.
 *
 * @package SocialDispatch\Tests
 * @since   2.4.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Integration\Events;

use SocialDispatch\Adapters\Data;
use SocialDispatch\Crypto\Secret;
use SocialDispatch\Plugin;

/**
 * Protects backlog B8 (docs/EVENTS.md, "The calendar shows only what posts a message"): with `messages` the queue leaves out a target that makes an event and posts no message, and keeps every target that posts one.
 *
 * @since 2.4.0
 * @covers \SocialDispatch\Events\EventContent
 * @covers \SocialDispatch\Events\EventSync
 * @covers \SocialDispatch\Rest\TargetPresenter
 * @covers \SocialDispatch\Rest\TargetsController
 */
final class CalendarEventsTest extends EventsTestCase {

	/**
	 * Connects an account of the platform that does both, which the user may use.
	 *
	 * @since 2.4.0
	 *
	 * @return int The account ID.
	 */
	private function dual(): int {
		$account = Plugin::instance()->accounts()->connect( FakeDualAdapter::SLUG, 'channel-1', 'Fake channel', 'Fake channel', new Secret( '{}' ), null, 1 );
		$this->grant( $account, 'user', (string) $this->user, 'create', 'send', 'manage', 'delete' );
		return $account;
	}

	/**
	 * Shares an event to the account that does both, going out as the author chose.
	 *
	 * @since 2.4.0
	 *
	 * @param int    $account The account that does both.
	 * @param string $mode    "message" or "both"; empty for the default, an event.
	 * @return int The target ID.
	 */
	private function event_as( int $account, string $mode ): int {
		$id = $this->share( $this->event( array( array( self::START, self::START + 7200 ) ) ), $account );
		if ( '' !== $mode ) {
			$response = $this->rest( $this->user, 'POST', '/targets/' . $id, array( 'override' => array( 'event' => array( 'as' => $mode ) ) ) );
			$this->assertSame( 200, $response->get_status() );
		}
		return $id;
	}

	/**
	 * The targets the queue lists.
	 *
	 * @since 2.4.0
	 *
	 * @param array<string, mixed> $query The query.
	 * @return list<int> Their IDs, in any order.
	 */
	private function listed( array $query ): array {
		$response = $this->rest( $this->user, 'GET', '/queue', $query + array( 'per_page' => 100 ) );
		$this->assertSame( 200, $response->get_status() );
		$ids = array();
		foreach ( Data::arr( self::body( $response ), 'targets' ) as $row ) {
			$ids[] = Data::int( is_array( $row ) ? $row : array(), 'id' );
		}
		sort( $ids );
		return $ids;
	}

	/**
	 * Rule: the calendar shows a post only where a message goes out; an event kept in step on a platform with nothing posted beside it is left out, and the count follows.
	 *
	 * @since 2.4.0
	 *
	 * @return void
	 */
	public function test_events_with_no_message_are_left_out_of_the_calendar(): void {
		$dual        = $this->dual();
		$events_only = $this->share( $this->event( array( array( self::START, self::START + 7200 ) ) ) );
		$as_event    = $this->event_as( $dual, '' );
		$as_message  = $this->event_as( $dual, 'message' );
		$as_both     = $this->event_as( $dual, 'both' );
		$post        = $this->share( self::factory()->post->create( array( 'post_author' => $this->user ) ), $dual );

		$all = array( $events_only, $as_event, $as_message, $as_both, $post );
		sort( $all );
		$this->assertSame( $all, $this->listed( array() ), 'Without `messages` the queue lists everything, as the Social Posts list needs.' );

		$shown = array( $as_message, $as_both, $post );
		sort( $shown );
		$this->assertSame( $shown, $this->listed( array( 'messages' => true ) ) );

		$response = $this->rest( $this->user, 'GET', '/queue', array( 'messages' => true ) );
		$this->assertSame( 3, self::body( $response )['total'] ?? null, 'Pages are counted after the events are left out.' );
	}
}
