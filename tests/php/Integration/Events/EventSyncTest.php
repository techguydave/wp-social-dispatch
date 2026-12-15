<?php
/**
 * Tests for sending, updating, deleting and topping up events.
 *
 * @package SocialDispatch\Tests
 * @since   1.6.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Integration\Events;

use SocialDispatch\Adapters\Data;
use SocialDispatch\Adapters\Failure;
use SocialDispatch\Plugin;
use SocialDispatch\Queue\ActionSchedulerQueue;
use SocialDispatch\Settings;
use SocialDispatch\Workflow\State;
use SocialDispatch\Workflow\Transition;

/**
 * Protects the rules of docs/ARCHITECTURE.md, section 13: one platform event per date, a window of dates kept live, a series approved once, and nothing deleted from a platform without the Delete right.
 *
 * @since 1.6.0
 * @covers \SocialDispatch\Events\EventSync
 * @covers \SocialDispatch\Events\EventContent
 * @covers \SocialDispatch\Events\OccurrenceRepository
 * @covers \SocialDispatch\Queue\SendJob
 * @covers \SocialDispatch\Queue\SyncJob
 */
final class EventSyncTest extends EventsTestCase {

	/**
	 * Rule: a single event becomes one event on the platform, named after the post, described by its content with the link under it, and the target points at it.
	 *
	 * @since 1.6.0
	 *
	 * @return void
	 */
	public function test_a_single_event_is_made_once(): void {
		$post = $this->event( array( array( self::START, self::START + 7200 ) ) );
		$id   = $this->sent( $post );

		$this->assertSame( array( 'single@' . self::START ), FakeEventsAdapter::seen( 'publish' ) );
		$this->assertSame( 'Spring ride', FakeEventsAdapter::$calls[0]['name'] );
		$this->assertSame( "Sixty easy kilometres.\n\n" . get_permalink( $post ), FakeEventsAdapter::$calls[0]['description'] );
		$this->assertSame( self::START + 7200, FakeEventsAdapter::$calls[0]['end'] );
		$target = $this->target( $id );
		$this->assertSame( 'ev-1', $target->remote_id );
		$this->assertSame( 'https://events.example/ev-1', $target->remote_url );
		$this->assertSame( array( 'single: live ev-1' ), self::dates( $id ) );
		$this->assertFalse( Plugin::instance()->event_sync()->needs_update( $target ) );
	}

	/**
	 * Rule: when and where a single event happens is part of what was approved, so moving it before it is sent sends it back for approval (T9a) and makes nothing.
	 *
	 * @since 1.6.0
	 *
	 * @return void
	 */
	public function test_moving_a_single_event_before_it_is_sent_revokes_its_approval(): void {
		$post = $this->event( array( array( self::START, self::START + 7200 ) ) );
		$id   = $this->share( $post );
		$this->assertTrue( Plugin::instance()->workflow()->apply( $id, Transition::Send, $this->user )->is_ok() );

		FakeEventSource::$dates[ $post ] = array( array( self::START + 3600, self::START + 7200 ) );
		Plugin::instance()->send_job()->send( $id );

		$this->assertSame( State::PendingApproval, $this->target( $id )->state );
		$this->assertSame( array(), FakeEventsAdapter::$calls );
		$this->assertSame( array(), self::dates( $id ) );
	}

	/**
	 * Rule: the dates of a series are not part of what was approved but its rule, place and description are, so a new date goes out under the standing approval and a changed rule does not.
	 *
	 * @since 1.6.0
	 *
	 * @return void
	 */
	public function test_a_series_is_approved_once_for_all_its_dates(): void {
		$post   = $this->event( self::weekly( 2 ), array( 'freq' => 'weekly' ) );
		$id     = $this->share( $post );
		$hasher = Plugin::instance()->effective();
		$before = $hasher->hash( $this->target( $id ) );

		FakeEventSource::$dates[ $post ] = self::weekly( 6 );
		$this->assertSame( $before, $hasher->hash( $this->target( $id ) ), 'More dates: the same approval.' );

		FakeEventSource::$rules[ $post ] = array( 'freq' => 'monthly' );
		$this->assertNotSame( $before, $hasher->hash( $this->target( $id ) ), 'Another rule: another approval.' );
		FakeEventSource::$rules[ $post ] = array( 'freq' => 'weekly' );

		FakeEventSource::$places[ $post ] = 'The Quay';
		$this->assertNotSame( $before, $hasher->hash( $this->target( $id ) ), 'Another place: another approval.' );
	}

	/**
	 * Rule: a series sends as many dates as the "dates to keep" setting says, earliest first, and the target points at the next one.
	 *
	 * @since 1.6.0
	 *
	 * @return void
	 */
	public function test_a_series_makes_the_next_dates_up_to_the_window(): void {
		Settings::update( array( 'event_window' => 3 ) );
		$post = $this->event( self::weekly( 6 ), array( 'freq' => 'weekly' ) );
		$id   = $this->sent( $post );

		$this->assertSame(
			array( 'd21000101@' . self::START, 'd21000108@' . ( self::START + self::WEEK ), 'd21000115@' . ( self::START + 2 * self::WEEK ) ),
			FakeEventsAdapter::seen( 'publish' )
		);
		$this->assertSame( array( 'd21000101: live ev-1', 'd21000108: live ev-2', 'd21000115: live ev-3' ), self::dates( $id ) );
		$this->assertSame( 'ev-1', $this->target( $id )->remote_id );

		$summary = Plugin::instance()->event_sync()->summary( $this->target( $id ) );
		$this->assertNotNull( $summary );
		$this->assertTrue( $summary['series'] );
		$this->assertSame( 3, $summary['window'] );
		$this->assertFalse( $summary['out_of_date'] );
		$this->assertSame( array( 'live', 'live', 'live' ), array_column( $summary['dates'], 'status' ) );
		$this->assertSame( '2100-01-01T10:00:00Z', $summary['dates'][0]['start'] );
		$this->assertSame( 'https://events.example/ev-2', $summary['dates'][1]['url'] );
	}

	/**
	 * Rule: a send that fails part of the way keeps the dates already made, and the retry makes only the missing ones.
	 *
	 * @since 1.6.0
	 *
	 * @return void
	 */
	public function test_a_retry_makes_only_the_missing_dates(): void {
		$post = $this->event( self::weekly( 3 ), array( 'freq' => 'weekly' ) );
		$id   = $this->share( $post );
		$this->assertTrue( Plugin::instance()->workflow()->apply( $id, Transition::Send, $this->user )->is_ok() );
		FakeEventsAdapter::$fail_from = 2;
		Plugin::instance()->send_job()->send( $id );

		$this->assertSame( State::Failed, $this->target( $id )->state );
		$this->assertSame( array( 'd21000101: live ev-1' ), self::dates( $id ) );

		FakeEventsAdapter::$fail_from = 0;
		$this->assertTrue( Plugin::instance()->workflow()->apply( $id, Transition::Retry, $this->user )->is_ok() );
		Plugin::instance()->send_job()->send( $id );
		$this->assertSame( array( 'd21000101@' . self::START, 'd21000108@' . ( self::START + self::WEEK ), 'd21000115@' . ( self::START + 2 * self::WEEK ) ), FakeEventsAdapter::seen( 'publish' ), 'The first date is not made again.' );
		$this->assertSame( State::Sent, $this->target( $id )->state );
		$this->assertCount( 3, FakeEventsAdapter::seen( 'publish' ) );
	}

	/**
	 * Rule: as a date passes, the daily run makes the next one that has entered the window, and only that one; the target then points at the next date to come.
	 *
	 * @since 1.6.0
	 *
	 * @return void
	 */
	public function test_top_up_makes_new_dates_as_time_passes(): void {
		$post  = $this->event( self::weekly( 6 ), array( 'freq' => 'weekly' ) );
		$id    = $this->sent( $post );
		$clock = new FixedClock( self::START - 3600 );
		$sync  = self::sync( $clock );
		$this->assertCount( 4, FakeEventsAdapter::seen( 'publish' ) );
		$this->assertSame( 0, $sync->top_up( $this->target( $id ) ), 'Nothing is missing yet.' );

		$clock->time = self::START + 60;
		$this->assertSame( 1, $sync->top_up_all() );
		$this->assertSame( 'd21000129@' . ( self::START + 4 * self::WEEK ), FakeEventsAdapter::seen( 'publish' )[4] );
		$this->assertSame( 'ev-2', $this->target( $id )->remote_id, 'The first date has started; the link goes to the next.' );
		$this->assertSame( 'https://events.example/ev-2', $this->target( $id )->remote_url );
		$this->assertContains(
			array(
				'event'  => 'event.top_up',
				'result' => 'ok',
			),
			$this->audit_events()
		);
		$this->assertSame( 0, $sync->top_up_all(), 'Running again makes nothing twice.' );
		$this->assertSame( array(), FakeEventsAdapter::seen( 'edit' ) );
		$this->assertSame( array(), FakeEventsAdapter::seen( 'delete' ) );

		$summary = $sync->summary( $this->target( $id ) );
		$this->assertNotNull( $summary );
		$this->assertSame( array( 'd21000101', 'd21000108', 'd21000115', 'd21000122', 'd21000129' ), array_column( $summary['dates'], 'key' ), 'A date under way is still listed.' );
		$clock->time = self::START + 7201;
		$summary     = $sync->summary( $this->target( $id ) );
		$this->assertNotNull( $summary );
		$this->assertSame( array( 'd21000108', 'd21000115', 'd21000122', 'd21000129' ), array_column( $summary['dates'], 'key' ), 'A date that is over drops off the list.' );
	}

	/**
	 * Rule: the standing approval covers new dates only while it stands: not after the content changed, not after the approver lost the right, and not for a post in the trash.
	 *
	 * @since 1.6.0
	 *
	 * @return void
	 */
	public function test_top_up_stops_when_the_approval_no_longer_holds(): void {
		$post  = $this->event( self::weekly( 6 ), array( 'freq' => 'weekly' ) );
		$id    = $this->sent( $post );
		$clock = new FixedClock( self::START + 60 );
		$sync  = self::sync( $clock );

		wp_update_post(
			array(
				'ID'           => $post,
				'post_content' => 'Now eighty hard kilometres.',
			)
		);
		$this->assertTrue( $sync->needs_update( $this->target( $id ) ) );
		$this->assertSame( 0, $sync->top_up( $this->target( $id ) ), 'Changed content is not sent under the old approval.' );
		wp_update_post(
			array(
				'ID'           => $post,
				'post_content' => 'Sixty easy kilometres.',
			)
		);
		$this->assertFalse( $sync->needs_update( $this->target( $id ) ) );

		wp_trash_post( $post );
		$this->assertSame( 0, $sync->top_up( $this->target( $id ) ), 'Threat 23: nothing is sent from a post in the trash.' );
		wp_untrash_post( $post );
		wp_publish_post( $post );

		$this->revoke( 'send' );
		$this->assertSame( 0, $sync->top_up( $this->target( $id ) ) );
		$this->assertContains(
			array(
				'event'  => 'event.top_up',
				'result' => 'denied',
			),
			$this->audit_events()
		);
		$this->assertCount( 4, FakeEventsAdapter::seen( 'publish' ), 'Only the first send made events.' );

		$this->grant( $this->account, 'user', (string) $this->user, 'send' );
		Plugin::instance()->resolver()->flush();
		$this->assertSame( 1, $sync->top_up( $this->target( $id ) ), 'With the right back, the date is made.' );
	}

	/**
	 * Rule: a top-up that the platform refuses is recorded and tried again by the next run; the dates already live are untouched.
	 *
	 * @since 1.6.0
	 *
	 * @return void
	 */
	public function test_a_failed_top_up_is_recorded_and_tried_again(): void {
		$post  = $this->event( self::weekly( 7 ), array( 'freq' => 'weekly' ) );
		$id    = $this->sent( $post );
		$clock = new FixedClock( self::START + self::WEEK + 60 );
		$sync  = self::sync( $clock );

		FakeEventsAdapter::$failures['publish'] = array( Failure::retryable( 'Busy.' ) );
		$this->assertSame( 0, $sync->top_up( $this->target( $id ) ) );
		$this->assertContains(
			array(
				'event'  => 'event.top_up',
				'result' => 'error',
			),
			$this->audit_events()
		);
		$this->assertSame( State::Sent, $this->target( $id )->state );
		$this->assertSame( 2, $sync->top_up( $this->target( $id ) ), 'Two dates have passed; both replacements are made.' );
		$this->assertCount( 6, self::dates( $id ) );
	}

	/**
	 * Rule: a date removed in WordPress is never deleted from the platform by the daily run; it is marked as left there (threat 23 in spirit).
	 *
	 * @since 1.6.0
	 *
	 * @return void
	 */
	public function test_a_date_gone_from_wordpress_is_marked_not_deleted_by_the_daily_run(): void {
		$dates = self::weekly( 4 );
		$post  = $this->event( $dates, array( 'freq' => 'weekly' ) );
		$id    = $this->sent( $post );
		$sync  = self::sync( new FixedClock( self::START - 3600 ) );

		unset( $dates[2] );
		FakeEventSource::$dates[ $post ] = array_values( $dates );
		$this->assertSame( 0, $sync->top_up( $this->target( $id ) ) );

		$this->assertSame( array(), FakeEventsAdapter::seen( 'delete' ) );
		$this->assertSame( array( 'd21000101: live ev-1', 'd21000108: live ev-2', 'd21000115: orphaned ev-3', 'd21000122: live ev-4' ), self::dates( $id ) );
		$summary = $sync->summary( $this->target( $id ) );
		$this->assertNotNull( $summary );
		$this->assertSame( array( 'live', 'live', 'orphaned', 'live' ), array_column( $summary['dates'], 'status' ) );
	}

	/**
	 * Rule: updating a live series changes the dates that differ, makes the ones that are new, and deletes a date gone from WordPress only when the person updating holds Delete; otherwise that date is left and marked.
	 *
	 * @since 1.6.0
	 *
	 * @return void
	 */
	public function test_an_update_changes_moved_dates_and_deletes_only_with_the_delete_right(): void {
		$dates = self::weekly( 5 );
		$post  = $this->event( $dates, array( 'freq' => 'weekly' ) );
		$id    = $this->sent( $post );

		// The second date moves an hour; the third is cancelled, which brings the fifth into the window.
		$dates[1] = array( $dates[1][0] + 3600, $dates[1][1] + 3600 );
		unset( $dates[2] );
		FakeEventSource::$dates[ $post ] = array_values( $dates );
		$this->assertTrue( Plugin::instance()->event_sync()->needs_update( $this->target( $id ) ) );

		$this->revoke( 'delete' );
		$this->assertSame( 200, $this->rest( $this->user, 'POST', '/targets/' . $id, array( 'override' => array() ) )->get_status() );
		$this->assertSame( State::SyncingEdit, $this->target( $id )->state );
		do_action( 'socdis_job_edit', $id, $this->user );

		$this->assertSame( State::Sent, $this->target( $id )->state, (string) $this->target( $id )->last_error );
		$this->assertSame( array( 'ev-2@' . ( self::START + self::WEEK + 3600 ) ), FakeEventsAdapter::seen( 'edit' ), 'Only the date that moved is changed.' );
		$this->assertSame( array(), FakeEventsAdapter::seen( 'delete' ), 'Without Delete, nothing is deleted.' );
		$this->assertSame( 'd21000129@' . ( self::START + 4 * self::WEEK ), FakeEventsAdapter::seen( 'publish' )[4] );
		$this->assertSame(
			array( 'd21000101: live ev-1', 'd21000108: live ev-2', 'd21000115: orphaned ev-3', 'd21000122: live ev-4', 'd21000129: live ev-5' ),
			self::dates( $id )
		);
		$this->assertFalse( Plugin::instance()->event_sync()->needs_update( $this->target( $id ) ) );

		// With Delete, the next update removes the date that was left behind.
		$this->grant( $this->account, 'user', (string) $this->user, 'delete' );
		Plugin::instance()->resolver()->flush();
		$this->assertSame( 200, $this->rest( $this->user, 'POST', '/targets/' . $id, array( 'override' => array() ) )->get_status() );
		do_action( 'socdis_job_edit', $id, $this->user );
		$this->assertSame( array( 'ev-3' ), FakeEventsAdapter::seen( 'delete' ) );
		$this->assertContains( 'd21000115: deleted ev-3', self::dates( $id ) );
	}

	/**
	 * Rule: a new description for the account reaches every date to come, and a failed update puts the old description back (T14).
	 *
	 * @since 1.6.0
	 *
	 * @return void
	 */
	public function test_a_changed_description_reaches_every_date_to_come(): void {
		$post = $this->event( self::weekly( 2 ), array( 'freq' => 'weekly' ) );
		$id   = $this->sent( $post );

		$change = array(
			'event' => array(
				'description' => 'Bring lights.',
				'routes'      => array( 'https://ridewithgps.com/routes/123', '456', 'junk' ),
			),
		);
		$this->assertSame( 200, $this->rest( $this->user, 'POST', '/targets/' . $id, array( 'override' => $change ) )->get_status() );
		do_action( 'socdis_job_edit', $id, $this->user );

		$this->assertSame( array( 'ev-1@' . self::START, 'ev-2@' . ( self::START + self::WEEK ) ), FakeEventsAdapter::seen( 'edit' ) );
		$edit = FakeEventsAdapter::$calls[2];
		$this->assertSame( "Bring lights.\n\n" . get_permalink( $post ), $edit['description'] );
		$this->assertSame( array( 123, 456 ), $edit['routes'] );
		$this->assertSame( State::Sent, $this->target( $id )->state );

		FakeEventsAdapter::$failures['edit'] = array( Failure::permanent( 'No.' ) );
		$this->rest( $this->user, 'POST', '/targets/' . $id, array( 'override' => array( 'event' => array( 'description' => 'Third wording.' ) ) ) );
		do_action( 'socdis_job_edit', $id, $this->user );
		$target = $this->target( $id );
		$this->assertSame( State::Sent, $target->state );
		$this->assertSame( 'Bring lights.', Data::str( $target->override, 'event', 'description' ), 'The override that is live is kept.' );
		$this->assertNotNull( $target->last_error );
	}

	/**
	 * Rule: deleting a shared single event deletes its event; deleting a series deletes the dates not yet over and leaves history alone.
	 *
	 * @since 1.6.0
	 *
	 * @return void
	 */
	public function test_delete_removes_what_is_still_to_come(): void {
		$single = $this->sent( $this->event( array( array( self::START, self::START + 7200 ) ) ) );
		$this->assertSame( 200, $this->rest( $this->user, 'POST', '/targets/' . $single . '/delete' )->get_status() );
		do_action( 'socdis_job_delete', $single, $this->user );
		$this->assertSame( State::Deleted, $this->target( $single )->state );
		$this->assertSame( array( 'ev-1' ), FakeEventsAdapter::seen( 'delete' ) );
		$this->assertSame( array( 'single: deleted ev-1' ), self::dates( $single ) );

		FakeEventsAdapter::reset();
		$series  = $this->sent( $this->event( self::weekly( 3 ), array( 'freq' => 'weekly' ) ) );
		$sync    = self::sync( new FixedClock( self::START + 86400 ) );
		$plugin  = Plugin::instance();
		$adapter = $plugin->registry()->get( FakeEventsAdapter::SLUG );
		$account = $plugin->accounts()->connection( $this->account );
		$this->assertNotNull( $adapter );
		$this->assertNotNull( $account );

		FakeEventsAdapter::$failures['delete'] = array( Failure::retryable( 'Busy.' ) );
		$this->assertFalse( $sync->delete( $adapter, $this->target( $series ), $account )->is_ok(), 'A failure stops the delete so it can be retried.' );
		$this->assertTrue( $sync->delete( $adapter, $this->target( $series ), $account )->is_ok() );
		$this->assertSame( array( 'ev-2', 'ev-3' ), FakeEventsAdapter::seen( 'delete' ) );
		$this->assertSame( array( 'd21000101: live ev-1', 'd21000108: deleted ev-2', 'd21000115: deleted ev-3' ), self::dates( $series ) );
		$this->assertTrue( $sync->tracks( $series ) );
		$this->assertFalse( $sync->tracks( 999999 ) );
	}

	/**
	 * Rule: an event that stops being an event (its plugin is turned off) is never sent as something else: sending is refused, and one already approved goes back for approval.
	 *
	 * @since 1.6.0
	 *
	 * @return void
	 */
	public function test_an_event_that_is_no_longer_an_event_is_not_sent(): void {
		$post     = $this->event( array( array( self::START, self::START + 7200 ) ) );
		$id       = $this->share( $post );
		$workflow = Plugin::instance()->workflow();
		$dates    = FakeEventSource::$dates[ $post ];

		unset( FakeEventSource::$dates[ $post ] );
		$refused = $workflow->apply( $id, Transition::Send, $this->user );
		$this->assertFalse( $refused->is_ok() );
		$this->assertSame( 'content_invalid', $refused->reason );
		$this->assertStringContainsString( 'makes events only', (string) $refused->detail );

		FakeEventSource::$dates[ $post ] = $dates;
		$this->assertTrue( $workflow->apply( $id, Transition::Send, $this->user )->is_ok() );
		unset( FakeEventSource::$dates[ $post ] );
		Plugin::instance()->send_job()->send( $id );

		$this->assertSame( State::PendingApproval, $this->target( $id )->state );
		$this->assertSame( array(), FakeEventsAdapter::$calls );
	}
}
