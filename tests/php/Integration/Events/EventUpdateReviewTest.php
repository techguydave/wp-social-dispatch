<?php
/**
 * Tests for a change of a live event made by someone who may not update the platform.
 *
 * @package SocialDispatch\Tests
 * @since   2.0.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Integration\Events;

use SocialDispatch\Adapters\Data;
use SocialDispatch\Adapters\Failure;
use SocialDispatch\Events\UpdateRequests;
use SocialDispatch\Notifications\NoticeStore;
use SocialDispatch\Plugin;
use SocialDispatch\Workflow\State;
use SocialDispatch\Workflow\Transition;

/**
 * Protects docs/ARCHITECTURE.md, section 13, "An update that waits for approval": a change of a live event by someone without Manage is sent for approval to the people who hold Manage, once, and their update of the platform is that approval.
 *
 * @since 2.0.0
 * @covers \SocialDispatch\Events\EventWatcher
 * @covers \SocialDispatch\Events\UpdateRequests
 * @covers \SocialDispatch\Events\EventSync
 * @covers \SocialDispatch\Notifications\Notifier
 * @covers \SocialDispatch\Notifications\Recipients
 */
final class EventUpdateReviewTest extends EventsTestCase {

	/**
	 * Someone who may edit the event in WordPress and holds no right on the account.
	 *
	 * @since 2.0.0
	 * @var int
	 */
	private int $editor = 0;

	/**
	 * A second person who holds Manage on the account, besides the test's own user.
	 *
	 * @since 2.0.0
	 * @var int
	 */
	private int $manager = 0;

	/**
	 * Adds the two other people.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		$this->editor  = self::factory()->user->create(
			array(
				'role'         => 'editor',
				'display_name' => 'Erin Editor',
			)
		);
		$this->manager = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->grant( $this->account, 'user', (string) $this->manager, 'manage' );
	}

	/**
	 * The messages of a user's notices.
	 *
	 * @since 2.0.0
	 *
	 * @param int $user_id The user.
	 * @return list<string> The messages.
	 */
	private static function notices( int $user_id ): array {
		return array_values( array_column( ( new NoticeStore() )->all( $user_id ), 'message' ) );
	}

	/**
	 * What the API says about a target's event, to the test's own user.
	 *
	 * @since 2.0.0
	 *
	 * @param int $target_id The target.
	 * @return array<mixed> The summary.
	 */
	private function summary( int $target_id ): array {
		$event = self::body( $this->rest( $this->user, 'GET', '/targets/' . $target_id ) )['event'] ?? null;
		$this->assertIsArray( $event );
		return $event;
	}

	/**
	 * Saves the event as a user, the way an edit screen does, without running the check that the save queues.
	 *
	 * @since 2.0.1
	 *
	 * @param int $user The saving user.
	 * @param int $post The event post.
	 * @return void
	 */
	private function save_as( int $user, int $post ): void {
		wp_set_current_user( $user );
		$this->assertSame( $post, wp_update_post( array( 'ID' => $post ) ) );
	}

	/**
	 * A live event that the editor then moved by an hour.
	 *
	 * @since 2.0.0
	 *
	 * @return array{0: int, 1: int} The event post and its target.
	 */
	private function moved(): array {
		$post = $this->event( array( array( self::START, self::START + 7200 ) ) );
		$id   = $this->sent( $post );
		( new NoticeStore() )->dismiss( $this->user );
		reset_phpmailer_instance();
		FakeEventSource::$dates[ $post ] = array( array( self::START + 3600, self::START + 9000 ) );
		$this->check( $post, $this->editor );
		return array( $post, $id );
	}

	/**
	 * Rule: a change by someone without Manage does not reach the platform; it is sent for approval to everyone who holds Manage on the account, by notice and email, once, and the screens can say who is waiting.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_a_change_without_manage_is_sent_for_approval_once(): void {
		list( $post, $id ) = $this->moved();

		$this->assertSame( State::Sent, $this->target( $id )->state, 'Nothing was sent to the platform.' );
		$this->assertSame( array(), FakeEventsAdapter::seen( 'edit' ) );
		$request = UpdateRequests::find( $this->target( $id ) );
		$this->assertNotNull( $request );
		$this->assertSame( $this->editor, $request['by'] );

		foreach ( array( $this->user, $this->manager ) as $reviewer ) {
			$notices = self::notices( $reviewer );
			$this->assertCount( 1, $notices );
			$this->assertStringContainsString( 'An event that is live on Fake club was changed in WordPress, and the update is waiting for your approval: Spring ride', $notices[0] );
		}
		$this->assertSame( array(), self::notices( $this->editor ), 'The person who made the change is not a reviewer of it.' );
		// With "administrators get all grants" on, the site's administrators hold Manage too and are told as well.
		$mailed = array_column( self::mails(), 'to' );
		foreach ( array( $this->user, $this->manager ) as $reviewer ) {
			$this->assertContains( get_userdata( $reviewer )->user_email ?? '', $mailed );
		}
		$this->assertNotContains( get_userdata( $this->editor )->user_email ?? '', $mailed );
		$this->assertContains(
			array(
				'event'  => 'event.update_requested',
				'result' => 'ok',
			),
			$this->audit_events()
		);

		$summary = $this->summary( $id );
		$this->assertTrue( $summary['out_of_date'] );
		$this->assertIsArray( $summary['requested'] );
		$this->assertSame( 'Erin Editor', $summary['requested']['by'] );

		// The editor saves again before anyone looked: the same request stands, and nobody is told twice.
		FakeEventSource::$dates[ $post ] = array( array( self::START + 5400, self::START + 9000 ) );
		$this->check( $post, $this->editor );
		$this->assertCount( 1, self::notices( $this->manager ) );
		$this->assertCount( count( $mailed ), self::mails() );
	}

	/**
	 * Rule: the update a Manage holder sends is the approval; it carries the event as it is now, ends the request, and tells the person whose change was waiting.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_sending_the_update_approves_it_and_tells_who_asked(): void {
		list( , $id ) = $this->moved();
		reset_phpmailer_instance();

		$this->assertTrue( Plugin::instance()->workflow()->apply( $id, Transition::Edit, $this->manager, array( 'override' => $this->target( $id )->override ?? array() ) )->is_ok() );
		do_action( 'socdis_job_edit', $id, $this->manager );

		$this->assertSame( array( 'ev-1@' . ( self::START + 3600 ) ), FakeEventsAdapter::seen( 'edit' ) );
		$this->assertNull( UpdateRequests::find( $this->target( $id ) ) );
		$this->assertNull( $this->summary( $id )['requested'] );
		$notices = self::notices( $this->editor );
		$this->assertCount( 1, $notices );
		$this->assertStringContainsString( 'Your change to an event was approved and is now on Fake club: Spring ride', $notices[0] );
	}

	/**
	 * Rule: an update that failed leaves the request waiting, and a request whose change was undone ends without a word.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_a_request_waits_until_the_platform_is_in_step(): void {
		list( $post, $id ) = $this->moved();

		FakeEventsAdapter::$failures['edit'] = array( Failure::permanent( 'The club refused the change.' ) );
		$this->assertTrue( Plugin::instance()->workflow()->apply( $id, Transition::Edit, $this->manager, array( 'override' => $this->target( $id )->override ?? array() ) )->is_ok() );
		do_action( 'socdis_job_edit', $id, $this->manager );
		$this->assertSame( State::Sent, $this->target( $id )->state );
		$this->assertNotNull( UpdateRequests::find( $this->target( $id ) ), 'The platform is still behind, so the request still waits.' );
		$this->assertSame( array(), self::notices( $this->editor ) );

		// The event is put back as it was: there is nothing left to approve.
		FakeEventSource::$dates[ $post ] = array( array( self::START, self::START + 7200 ) );
		$this->check( $post, $this->editor );
		$this->assertNull( UpdateRequests::find( $this->target( $id ) ) );
		$this->assertSame( array(), self::notices( $this->editor ) );
	}

	/**
	 * Rule: someone who holds Manage needs no approval: their change goes out, and no request is opened.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_a_change_with_manage_needs_no_approval(): void {
		$post = $this->event( array( array( self::START, self::START + 7200 ) ) );
		$id   = $this->sent( $post );
		( new NoticeStore() )->dismiss( $this->user );

		FakeEventSource::$dates[ $post ] = array( array( self::START + 3600, self::START + 9000 ) );
		$this->check( $post, $this->manager );

		$this->assertSame( State::SyncingEdit, $this->target( $id )->state );
		$this->assertNull( UpdateRequests::find( $this->target( $id ) ) );
		$this->assertSame( array(), self::notices( $this->manager ) );
		$this->assertSame( array(), self::notices( $this->user ) );
	}

	/**
	 * Rule (threat 7, since 2.0.1): a check speaks for the event as its user saved it. When someone without Manage saves after a Manage holder whose check has yet to run, that check sends nothing and asks for nothing; the later change waits for approval in its own name.
	 *
	 * @since 2.0.1
	 *
	 * @return void
	 */
	public function test_a_later_save_without_manage_is_not_sent_by_an_earlier_check(): void {
		$post = $this->event( array( array( self::START, self::START + 7200 ) ) );
		$id   = $this->sent( $post );
		( new NoticeStore() )->dismiss( $this->user );

		// The manager saves; the check of that save runs a moment later.
		$this->save_as( $this->manager, $post );
		// Before it does, the editor moves the event.
		FakeEventSource::$dates[ $post ] = array( array( self::START + 3600, self::START + 9000 ) );
		$this->save_as( $this->editor, $post );

		do_action( 'socdis_job_events', $post, $this->manager );
		$this->assertSame( State::Sent, $this->target( $id )->state, 'The manager\'s check does not send what the editor changed after it.' );
		$this->assertNull( UpdateRequests::find( $this->target( $id ) ), 'Nor does it ask for approval in the manager\'s name.' );

		do_action( 'socdis_job_events', $post, $this->editor );
		$this->assertSame( State::Sent, $this->target( $id )->state );
		$request = UpdateRequests::find( $this->target( $id ) );
		$this->assertNotNull( $request );
		$this->assertSame( $this->editor, $request['by'] );
		$this->assertSame( array(), FakeEventsAdapter::seen( 'edit' ) );
		$this->assertCount( 1, self::notices( $this->manager ), 'The people who hold Manage are asked.' );
	}

	/**
	 * Rule (Dave's decision 2026-12-15, kept in 2.0.1): the other way round nothing changed. A Manage holder who saves after someone else sends the event as it stands, and the earlier save's check leaves it to them.
	 *
	 * @since 2.0.1
	 *
	 * @return void
	 */
	public function test_a_later_save_with_manage_sends_the_event_as_it_stands(): void {
		$post = $this->event( array( array( self::START, self::START + 7200 ) ) );
		$id   = $this->sent( $post );
		( new NoticeStore() )->dismiss( $this->user );

		FakeEventSource::$dates[ $post ] = array( array( self::START + 3600, self::START + 9000 ) );
		$this->save_as( $this->editor, $post );
		$this->save_as( $this->manager, $post );

		do_action( 'socdis_job_events', $post, $this->editor );
		$this->assertSame( State::Sent, $this->target( $id )->state );
		$this->assertNull( UpdateRequests::find( $this->target( $id ) ), 'The manager saved after the editor, so there is nothing to ask the manager for.' );

		do_action( 'socdis_job_events', $post, $this->manager );
		$this->assertSame( State::SyncingEdit, $this->target( $id )->state );
		do_action( 'socdis_job_edit', $id, $this->manager );
		$this->assertSame( array( 'ev-1@' . ( self::START + 3600 ) ), FakeEventsAdapter::seen( 'edit' ) );
		$this->assertSame( array(), self::notices( $this->manager ) );
	}

	/**
	 * Rule (since 2.0.1): the screens say an update is on its way only to whoever saved last. Once someone else has saved, the earlier check will leave the event alone, so its user is no longer told that anything is coming.
	 *
	 * @since 2.0.1
	 *
	 * @return void
	 */
	public function test_only_the_last_saver_is_told_the_update_is_on_its_way(): void {
		$post = $this->event( array( array( self::START, self::START + 7200 ) ) );
		$id   = $this->sent( $post );

		FakeEventSource::$dates[ $post ] = array( array( self::START + 3600, self::START + 9000 ) );
		$this->save_as( $this->manager, $post );
		$told = self::body( $this->rest( $this->manager, 'GET', '/targets/' . $id ) )['event'] ?? null;
		$this->assertIsArray( $told );
		$this->assertTrue( $told['out_of_date'] ?? null );
		$this->assertTrue( $told['sending'] ?? null, 'The manager saved last and holds Manage: the update goes out by itself.' );

		$this->save_as( $this->editor, $post );
		$told = self::body( $this->rest( $this->manager, 'GET', '/targets/' . $id ) )['event'] ?? null;
		$this->assertIsArray( $told );
		$this->assertTrue( $told['out_of_date'] ?? null );
		$this->assertFalse( $told['sending'] ?? null, 'The editor saved after the manager, so nothing goes out in the manager\'s name.' );
	}

	/**
	 * Rule (threat 6, since 2.0.1): an edit of a live event is for the event as it was when the edit was agreed. What someone else changes before the edit job runs, or runs again after a failure, is not sent with it: the edit ends as not applied, and the later save is then checked in its own name.
	 *
	 * @since 2.0.1
	 *
	 * @return void
	 */
	public function test_an_edit_does_not_carry_what_changed_after_it_was_agreed(): void {
		$post = $this->event( array( array( self::START, self::START + 7200 ) ) );
		$id   = $this->sent( $post );
		( new NoticeStore() )->dismiss( $this->user );

		// The manager moves the event by an hour, and the check of that save starts the edit.
		FakeEventSource::$dates[ $post ] = array( array( self::START + 3600, self::START + 9000 ) );
		$this->save_as( $this->manager, $post );
		do_action( 'socdis_job_events', $post, $this->manager );
		$this->assertSame( State::SyncingEdit, $this->target( $id )->state );

		// The platform is slow, so the edit will be tried again later.
		FakeEventsAdapter::$failures['edit'] = array( Failure::retryable( 'Try again in a while.' ) );
		do_action( 'socdis_job_edit', $id, $this->manager );
		$this->assertSame( State::SyncingEdit, $this->target( $id )->state );
		$this->assertSame( array(), FakeEventsAdapter::seen( 'edit' ) );

		// Meanwhile the editor moves the event to the next day. Their check finds the target busy and leaves it.
		FakeEventSource::$dates[ $post ] = array( array( self::START + DAY_IN_SECONDS, self::START + DAY_IN_SECONDS + 7200 ) );
		$this->save_as( $this->editor, $post );
		do_action( 'socdis_job_events', $post, $this->editor );
		as_unschedule_all_actions( 'socdis_job_events', array( $post, $this->editor ), 'social-dispatch' );

		// The second try of the manager's edit.
		do_action( 'socdis_job_edit', $id, $this->manager );

		$this->assertSame( array(), FakeEventsAdapter::seen( 'edit' ), 'The editor\'s date never reached the platform in the manager\'s name.' );
		$target = $this->target( $id );
		$this->assertSame( State::Sent, $target->state );
		$this->assertStringContainsString( 'The change was not applied', (string) $target->last_error );
		$this->assertContains(
			array(
				'event'  => 'target.edit',
				'result' => 'denied',
			),
			$this->audit_events()
		);

		// Now that the target is free, the editor's save is checked again, and waits for approval like any other.
		$this->assertTrue( as_has_scheduled_action( 'socdis_job_events', array( $post, $this->editor ), 'social-dispatch' ) );
		do_action( 'socdis_job_events', $post, $this->editor );
		$request = UpdateRequests::find( $this->target( $id ) );
		$this->assertNotNull( $request );
		$this->assertSame( $this->editor, $request['by'] );
		$this->assertSame( array(), FakeEventsAdapter::seen( 'edit' ) );
	}

	/**
	 * Rule (B5, since 2.1.0): someone who holds Manage may reject a waiting update with a required reason. The platform keeps what it shows, the person whose change waited is told why, the screens say who rejected it, and the next change asks afresh.
	 *
	 * @since 2.1.0
	 * @covers \SocialDispatch\Rest\TargetsController
	 *
	 * @return void
	 */
	public function test_a_waiting_update_can_be_rejected_with_a_reason(): void {
		list( $post, $id ) = $this->moved();
		$path              = '/targets/' . $id . '/update-request/reject';
		reset_phpmailer_instance();

		$blank = $this->rest( $this->manager, 'POST', $path, array( 'comment' => "  \n " ) );
		$this->assertSame( 422, $blank->get_status(), 'A reason is required.' );
		$this->assertSame( 'comment_required', Data::arr( self::body( $blank ), 'data' )['reason'] ?? null );
		$this->assertNull( UpdateRequests::find( $this->target( $id ) )['rejected'] ?? null );

		$this->assertSame( 403, $this->rest( $this->editor, 'POST', $path, array( 'comment' => 'Mine.' ) )->get_status(), 'The person who made the change holds no Manage, so may not reject it either.' );
		$viewer = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->grant( $this->account, 'user', (string) $viewer, 'view' );
		$this->assertIsArray( $this->summary( $id )['requested'] );
		$this->assertSame( 403, $this->rest( $viewer, 'POST', $path, array( 'comment' => 'Looks wrong.' ) )->get_status(), 'View only sees the waiting update and may not reject it.' );
		$this->assertContains(
			array(
				'event'  => 'event.update_rejected',
				'result' => 'denied',
			),
			$this->audit_events()
		);

		$response = $this->rest( $this->manager, 'POST', $path, array( 'comment' => 'The ride starts at nine, as planned.' ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( State::Sent, $this->target( $id )->state );
		$this->assertSame( array(), FakeEventsAdapter::seen( 'edit' ), 'Nothing went to the platform.' );
		$request = UpdateRequests::find( $this->target( $id ) );
		$this->assertNotNull( $request );
		$this->assertSame( $this->manager, $request['rejected']['by'] ?? null );
		$this->assertSame( 'The ride starts at nine, as planned.', $request['rejected']['reason'] ?? null );
		$this->assertContains(
			array(
				'event'  => 'event.update_rejected',
				'result' => 'ok',
			),
			$this->audit_events()
		);
		$notices = self::notices( $this->editor );
		$this->assertCount( 1, $notices );
		$this->assertStringContainsString( 'Your change to an event was not sent to Fake club, so the platform still shows the event as it was: Spring ride. Reason: The ride starts at nine, as planned.', $notices[0] );
		$this->assertContains( get_userdata( $this->editor )->user_email ?? '', array_column( self::mails(), 'to' ) );

		$summary = $this->summary( $id );
		$this->assertTrue( $summary['out_of_date'], 'The platform stays behind.' );
		$this->assertNull( $summary['requested'], 'Nothing waits any more.' );
		$this->assertIsArray( $summary['rejected'] );
		$this->assertSame( 'The ride starts at nine, as planned.', $summary['rejected']['reason'] );
		$this->assertNotSame( '', $summary['rejected']['by'] );

		$this->assertSame( 409, $this->rest( $this->manager, 'POST', $path, array( 'comment' => 'Again.' ) )->get_status(), 'A rejected update cannot be rejected twice.' );

		// The editor changes the event again: a new request replaces the rejected one, and the Manage holders are asked again.
		( new NoticeStore() )->dismiss( $this->manager );
		FakeEventSource::$dates[ $post ] = array( array( self::START + 5400, self::START + 9000 ) );
		$this->check( $post, $this->editor );
		$request = UpdateRequests::find( $this->target( $id ) );
		$this->assertNotNull( $request );
		$this->assertArrayNotHasKey( 'rejected', $request );
		$this->assertCount( 1, self::notices( $this->manager ) );
		$this->assertIsArray( $this->summary( $id )['requested'] );
	}

	/**
	 * Rule (since 2.1.0): rejecting needs a waiting update, and the person may still send the update after all, which ends the rejected request.
	 *
	 * @since 2.1.0
	 * @covers \SocialDispatch\Rest\TargetsController
	 *
	 * @return void
	 */
	public function test_a_rejected_update_can_still_be_sent(): void {
		$post = $this->event( array( array( self::START, self::START + 7200 ) ) );
		$id   = $this->sent( $post );
		$path = '/targets/' . $id . '/update-request/reject';
		$this->assertSame( 409, $this->rest( $this->manager, 'POST', $path, array( 'comment' => 'Nothing waits.' ) )->get_status() );

		FakeEventSource::$dates[ $post ] = array( array( self::START + 3600, self::START + 9000 ) );
		$this->check( $post, $this->editor );
		$this->assertSame( 200, $this->rest( $this->manager, 'POST', $path, array( 'comment' => 'Not yet.' ) )->get_status() );

		$this->assertTrue( Plugin::instance()->workflow()->apply( $id, Transition::Edit, $this->manager, array( 'override' => $this->target( $id )->override ?? array() ) )->is_ok() );
		do_action( 'socdis_job_edit', $id, $this->manager );
		$this->assertNull( UpdateRequests::find( $this->target( $id ) ) );
		$this->assertNull( $this->summary( $id )['rejected'] );
	}
}
