<?php
/**
 * Tests that an edit of a live event sends only the event its giver agreed to.
 *
 * @package SocialDispatch\Tests
 * @since   2.0.1
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Integration\Events;

use SocialDispatch\Adapters\Failure;
use SocialDispatch\Events\LastSave;
use SocialDispatch\Events\UpdateRequests;
use SocialDispatch\Plugin;
use SocialDispatch\PostTypes\Records;
use SocialDispatch\Workflow\State;

/**
 * Protects docs/ARCHITECTURE.md, section 13, "What an update is for" (threats 6 and 7, since 2.0.1): an edit of a live event names the content and the dates it was agreed for, its job sends nothing else, and a check of a saved event acts only for whoever saved last.
 *
 * @since 2.0.1
 * @covers \SocialDispatch\Targets\EffectiveContent
 * @covers \SocialDispatch\Events\EventSync
 * @covers \SocialDispatch\Events\EventWatcher
 * @covers \SocialDispatch\Events\LastSave
 * @covers \SocialDispatch\Queue\SyncJob
 */
final class AgreedEventEditTest extends EventsTestCase {

	/**
	 * Someone who may edit the event in WordPress and holds no right on the account.
	 *
	 * @since 2.0.1
	 * @var int
	 */
	private int $editor = 0;

	/**
	 * Adds the editor and empties the queue of event checks.
	 *
	 * @since 2.0.1
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		$this->editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		// Checks that earlier tests left in the queue are not this test's: the queue outlives a test, because the Workflow commits.
		as_unschedule_all_actions( 'socdis_job_events' );
	}

	/**
	 * Starts an update of a live event as the test's user, the way the screens do (T14), without running its job.
	 *
	 * @since 2.0.1
	 *
	 * @param int                  $id       The target, live.
	 * @param array<string, mixed> $override What the account words itself; nothing by default.
	 * @return void
	 */
	private function agree( int $id, array $override = array() ): void {
		$this->assertSame( 200, $this->rest( $this->user, 'POST', '/targets/' . $id, array( 'override' => $override ) )->get_status() );
		$this->assertSame( State::SyncingEdit, $this->target( $id )->state );
	}

	/**
	 * Checks that an edit ended without touching the platform because the content was no longer what it was agreed for.
	 *
	 * @since 2.0.1
	 *
	 * @param int $id The target.
	 * @return void
	 */
	private function assert_not_applied( int $id ): void {
		$target = $this->target( $id );
		$this->assertSame( State::Sent, $target->state );
		$this->assertNull( $target->remote_state );
		$this->assertStringContainsString( 'the content changed after the change was made', (string) $target->last_error );
		$this->assertSame( array(), FakeEventsAdapter::seen( 'edit' ), 'Nothing on the platform was changed.' );
		$this->assertSame( array(), FakeEventsAdapter::seen( 'delete' ), 'Nothing on the platform was deleted.' );
	}

	/**
	 * Rule: what an edit is agreed for is the content's hash and, beside it, when each date of the event is. A series' hash leaves its dates out, so only the dates can tell that one of them moved or was taken away; a date that is new, or has begun, is no change.
	 *
	 * @since 2.0.1
	 *
	 * @return void
	 */
	public function test_what_an_edit_is_agreed_for_holds_the_dates_of_the_event(): void {
		$dates     = self::weekly( 3 );
		$post      = $this->event( $dates, array( 'freq' => 'weekly' ) );
		$id        = $this->sent( $post );
		$effective = Plugin::instance()->effective();
		$target    = $this->target( $id );
		$now       = time();

		$agreed = $effective->snapshot( $target );
		$this->assertSame( $effective->hash( $target ), $agreed['hash'] );
		$this->assertSame(
			array(
				'd21000101' => $dates[0],
				'd21000108' => $dates[1],
				'd21000115' => $dates[2],
			),
			$agreed['dates']
		);
		// As the target stores it between the edit and its job.
		$stored = json_decode( (string) wp_json_encode( $agreed ), true );
		$this->assertTrue( $effective->stands( $target, $stored, $now ) );

		FakeEventSource::$dates[ $post ] = array( $dates[0], array( $dates[1][0] + 3600, $dates[1][1] + 3600 ), $dates[2] );
		$this->assertSame( $agreed['hash'], $effective->hash( $target ), 'The hash of a series cannot tell that a date moved.' );
		$this->assertFalse( $effective->stands( $target, $stored, $now ), 'A date that starts at another time is a change.' );

		FakeEventSource::$dates[ $post ] = array( $dates[0], array( $dates[1][0], $dates[1][1] + 3600 ), $dates[2] );
		$this->assertFalse( $effective->stands( $target, $stored, $now ), 'So is a date that ends at another time.' );

		FakeEventSource::$dates[ $post ] = array( $dates[0], $dates[2] );
		$this->assertFalse( $effective->stands( $target, $stored, $now ), 'So is a date to come that was taken away.' );

		FakeEventSource::$dates[ $post ] = self::weekly( 4 );
		$this->assertTrue( $effective->stands( $target, $stored, $now ), 'A new date is none: the dates of a series go out under the approval it has.' );

		FakeEventSource::$dates[ $post ] = $dates;
		$this->assertTrue( $effective->stands( $target, $stored, self::START + 60 ), 'A date that has begun is no longer listed, which is only time passing.' );

		wp_update_post(
			array(
				'ID'           => $post,
				'post_content' => 'Eighty hard kilometres.',
			)
		);
		$this->assertFalse( $effective->stands( $target, $stored, $now ), 'Other words are a change, as for any post.' );
	}

	/**
	 * Rule: an edit that names no content is carried out as before 2.0.1, so one that was waiting when the plugin was updated is not lost; anything else that was stored in its place is taken the same way.
	 *
	 * @since 2.0.1
	 *
	 * @return void
	 */
	public function test_an_edit_that_names_no_content_stands(): void {
		$post      = $this->event( array( array( self::START, self::START + 7200 ) ) );
		$id        = $this->sent( $post );
		$effective = Plugin::instance()->effective();
		$target    = $this->target( $id );
		foreach ( array( null, 'text', array(), array( 'dates' => array() ), array( 'hash' => 12 ) ) as $agreed ) {
			$this->assertTrue( $effective->stands( $target, $agreed, time() ) );
		}
		$this->assertFalse( $effective->stands( $target, array( 'hash' => str_repeat( '0', 64 ) ), time() ) );
		// Dates that were stored in a shape nobody wrote count as dates that are gone.
		$this->assertFalse(
			$effective->stands(
				$target,
				array(
					'hash'  => $effective->hash( $target ),
					'dates' => array( 'single' => 'tomorrow' ),
				),
				time()
			)
		);
	}

	/**
	 * Rule (threat 6): the job of an edit sends nothing when a date moved after the edit was agreed. The edit's own change is not sent either: its giver is told to look again.
	 *
	 * @since 2.0.1
	 *
	 * @return void
	 */
	public function test_an_edit_of_a_series_is_not_sent_once_a_date_moved(): void {
		$dates = self::weekly( 3 );
		$post  = $this->event( $dates, array( 'freq' => 'weekly' ) );
		$id    = $this->sent( $post );

		// The user gives the account a description of its own, which changes every date on the platform.
		$this->agree( $id, array( 'event' => array( 'description' => 'Bring lights.' ) ) );
		// Before the job runs, somebody moves the second date by an hour.
		FakeEventSource::$dates[ $post ] = array( $dates[0], array( $dates[1][0] + 3600, $dates[1][1] + 3600 ), $dates[2] );

		do_action( 'socdis_job_edit', $id, $this->user );

		$this->assert_not_applied( $id );
		$this->assertNull( $this->target( $id )->override, 'The target shows what the platform still shows.' );
		$this->assertContains(
			array(
				'event'  => 'target.edit',
				'result' => 'denied',
			),
			$this->audit_events()
		);
	}

	/**
	 * Rule: a date that is new since the edit was agreed does not hold the edit back.
	 *
	 * @since 2.0.1
	 *
	 * @return void
	 */
	public function test_a_new_date_does_not_hold_an_edit_back(): void {
		$post = $this->event( self::weekly( 2 ), array( 'freq' => 'weekly' ) );
		$id   = $this->sent( $post );

		$this->agree( $id, array( 'event' => array( 'description' => 'Bring lights.' ) ) );
		FakeEventSource::$dates[ $post ] = self::weekly( 3 );

		do_action( 'socdis_job_edit', $id, $this->user );

		$target = $this->target( $id );
		$this->assertSame( State::Sent, $target->state );
		$this->assertNull( $target->last_error );
		$this->assertSame( array( 'ev-1@' . self::START, 'ev-2@' . ( self::START + self::WEEK ) ), FakeEventsAdapter::seen( 'edit' ) );
		$this->assertSame( 'd21000115@' . ( self::START + 2 * self::WEEK ), FakeEventsAdapter::seen( 'publish' )[2] ?? null, 'The new date is made with the rest.' );
	}

	/**
	 * Rule (threat 6): a date the giver of an edit saw taken away, and whose event is still on the platform, must still be gone when the job runs. When somebody has put it back, at whatever time, the job would write that time to the live event, so the edit ends instead.
	 *
	 * @since 2.0.1
	 *
	 * @return void
	 */
	public function test_a_date_put_back_after_an_edit_was_agreed_is_not_written(): void {
		$dates = self::weekly( 5 );
		$post  = $this->event( $dates, array( 'freq' => 'weekly' ) );
		$id    = $this->sent( $post );
		$this->assertCount( 4, FakeEventsAdapter::seen( 'publish' ) );

		// The third date is cancelled, and the user updates the platform.
		FakeEventSource::$dates[ $post ] = array( $dates[0], $dates[1], $dates[3], $dates[4] );
		$this->agree( $id );
		$agreed = $this->target( $id )->remote_state['edit'] ?? null;
		$this->assertIsArray( $agreed );
		$seen = $agreed['dates'] ?? null;
		$this->assertIsArray( $seen );
		$this->assertArrayNotHasKey( 'd21000115', $seen, 'The edit was agreed for the event without that date.' );

		// Before the job runs, somebody puts the date back, an hour later in the day.
		FakeEventSource::$dates[ $post ] = array( $dates[0], $dates[1], array( $dates[2][0] + 3600, $dates[2][1] + 3600 ), $dates[3], $dates[4] );
		do_action( 'socdis_job_edit', $id, $this->user );

		$this->assert_not_applied( $id );
		$this->assertCount( 4, FakeEventsAdapter::seen( 'publish' ), 'Nothing was made either.' );
		$this->assertSame(
			array( 'd21000101: live ev-1', 'd21000108: live ev-2', 'd21000115: live ev-3', 'd21000122: live ev-4' ),
			self::dates( $id )
		);
	}

	/**
	 * Rule: a check of a saved event whose save was never written down, as one queued before 2.0.1, speaks for nobody: it sends nothing and asks for nothing, and the platform stays behind until someone saves or updates the event.
	 *
	 * @since 2.0.1
	 *
	 * @return void
	 */
	public function test_a_check_that_speaks_for_nobody_sends_nothing(): void {
		$post                            = $this->event( array( array( self::START, self::START + 7200 ) ) );
		$id                              = $this->sent( $post );
		FakeEventSource::$dates[ $post ] = array( array( self::START + 3600, self::START + 9000 ) );
		$this->assertNull( LastSave::of( Records::record_for( $post ) ) );

		do_action( 'socdis_job_events', $post, $this->user );

		$this->assertSame( State::Sent, $this->target( $id )->state );
		$this->assertNull( UpdateRequests::find( $this->target( $id ) ) );
		$this->assertTrue( Plugin::instance()->event_sync()->needs_update( $this->target( $id ) ) );

		// A save by the same user is written down, and its check sends the update.
		wp_set_current_user( $this->user );
		wp_update_post( array( 'ID' => $post ) );
		$saved = LastSave::of( Records::record_for( $post ) );
		$this->assertNotNull( $saved );
		$this->assertSame( $this->user, $saved['by'] );
		do_action( 'socdis_job_events', $post, $this->user );
		$this->assertSame( State::SyncingEdit, $this->target( $id )->state );
	}

	/**
	 * Rule: a check that speaks for nobody still does what needs nobody's word: it makes the new dates of a series whose approval stands.
	 *
	 * @since 2.0.1
	 *
	 * @return void
	 */
	public function test_a_check_that_speaks_for_nobody_still_makes_new_dates(): void {
		$post = $this->event( self::weekly( 2 ), array( 'freq' => 'weekly' ) );
		$this->sent( $post );
		FakeEventSource::$dates[ $post ] = self::weekly( 3 );

		do_action( 'socdis_job_events', $post, $this->editor );

		$this->assertSame( 'd21000115@' . ( self::START + 2 * self::WEEK ), FakeEventsAdapter::seen( 'publish' )[2] ?? null );
	}

	/**
	 * Rule: who saved an event last is kept with its record, one note at a time, and read back only in the shape the plugin writes; anything else stored there counts as no note.
	 *
	 * @since 2.0.1
	 *
	 * @return void
	 */
	public function test_who_saved_last_is_read_back_only_as_the_plugin_wrote_it(): void {
		$post = $this->event( array( array( self::START, self::START + 7200 ) ) );
		$this->share( $post );
		$record = Records::record_for( $post );
		if ( $record < 1 ) {
			$this->fail( 'The share has no record.' );
		}
		$this->assertNull( LastSave::of( $record ) );
		$this->assertNull( LastSave::of( 0 ) );

		LastSave::note( $record, $this->user, 1000 );
		$this->assertSame(
			array(
				'by' => $this->user,
				'at' => 1000,
			),
			LastSave::of( $record )
		);
		LastSave::note( $record, $this->editor, 2000 );
		$this->assertSame(
			array(
				'by' => $this->editor,
				'at' => 2000,
			),
			LastSave::of( $record )
		);
		$notes = get_post_meta( $record, LastSave::META, false );
		$this->assertIsArray( $notes );
		$this->assertCount( 1, $notes, 'A later save takes the place of the earlier one.' );
		LastSave::note( $record, -5, 3000 );
		$this->assertSame( 0, LastSave::of( $record )['by'] ?? null, 'A save by nobody in particular is a save by nobody.' );
		LastSave::note( 0, $this->user, 4000 );
		$this->assertSame( 3000, LastSave::of( $record )['at'] ?? null );

		foreach ( array( 'not json', '[]', '7', '{"by":"7","at":1}', '{"by":7}', '{"by":-1,"at":1}', '{"by":7,"at":"now"}', '{"by":7.5,"at":1}' ) as $stored ) {
			delete_post_meta( $record, LastSave::META );
			add_post_meta( $record, LastSave::META, wp_slash( $stored ) );
			$this->assertNull( LastSave::of( $record ), $stored );
		}
	}

	/**
	 * Rule: when an edit ends, a save made while it was on its way is checked in the name of whoever made it; when nobody saved since the edit was agreed, nothing is queued, whatever became of the edit.
	 *
	 * @since 2.0.1
	 *
	 * @return void
	 */
	public function test_only_a_save_made_during_an_edit_is_checked_again(): void {
		$post   = $this->event( array( array( self::START, self::START + 7200 ) ) );
		$id     = $this->sent( $post );
		$record = Records::record_for( $post );

		// The user saved a minute ago; then the edit was agreed, and the platform refuses it for good.
		LastSave::note( $record, $this->user, time() - 60 );
		$this->agree( $id, array( 'event' => array( 'description' => 'Bring lights.' ) ) );
		FakeEventsAdapter::$failures['edit'] = array( Failure::permanent( 'No.' ) );
		do_action( 'socdis_job_edit', $id, $this->user );
		$this->assertSame( State::Sent, $this->target( $id )->state );
		$this->assertFalse( as_has_scheduled_action( 'socdis_job_events', null, 'social-dispatch' ), 'Nobody saved since the edit was agreed.' );

		// Agreed again; this time the editor saves while the edit is on its way.
		$this->agree( $id, array( 'event' => array( 'description' => 'Bring lights.' ) ) );
		wp_set_current_user( $this->editor );
		wp_update_post( array( 'ID' => $post ) );
		as_unschedule_all_actions( 'socdis_job_events', array( $post, $this->editor ), 'social-dispatch' );
		do_action( 'socdis_job_edit', $id, $this->user );
		$this->assertSame( State::Sent, $this->target( $id )->state );
		$this->assertNull( $this->target( $id )->last_error, 'The save changed nothing, so the edit went through.' );
		$this->assertTrue( as_has_scheduled_action( 'socdis_job_events', array( $post, $this->editor ), 'social-dispatch' ), 'The editor\'s save is checked now that the target is free.' );
	}
}
