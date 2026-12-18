<?php
/**
 * Unit tests for the Workflow service.
 *
 * @package SocialDispatch\Tests
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Unit\Workflow;

use PHPUnit\Framework\TestCase;
use SocialDispatch\Permissions\Action;
use SocialDispatch\Permissions\TargetAbility;
use SocialDispatch\Targets\Target;
use SocialDispatch\Tests\Unit\Workflow\Fake\FakeAuthorizer;
use SocialDispatch\Tests\Unit\Workflow\Fake\InMemoryTargetStore;
use SocialDispatch\Tests\Unit\Workflow\Fake\Recorder;
use SocialDispatch\Workflow\Outcome;
use SocialDispatch\Workflow\State;
use SocialDispatch\Workflow\Transition;
use SocialDispatch\Workflow\Workflow;

/**
 * Protects the state machine in ARCHITECTURE.md section 3: the transition
 * table, permission checks, guards, atomic claims and side effects.
 *
 * @since 0.2.0
 * @covers \SocialDispatch\Workflow\Workflow
 * @covers \SocialDispatch\Workflow\Outcome
 * @covers \SocialDispatch\Workflow\Transition
 */
final class WorkflowTest extends TestCase {

	/**
	 * Author.
	 *
	 * @since 0.2.0
	 * @var int
	 */
	private const AUTHOR = 7;

	/**
	 * Approver.
	 *
	 * @since 0.2.0
	 * @var int
	 */
	private const APPROVER = 8;

	/**
	 * Account.
	 *
	 * @since 0.2.0
	 * @var int
	 */
	private const ACCOUNT = 3;

	/**
	 * Target storage.
	 *
	 * @since 0.2.0
	 * @var InMemoryTargetStore
	 */
	private InMemoryTargetStore $store;

	/**
	 * Permissions.
	 *
	 * @since 0.2.0
	 * @var FakeAuthorizer
	 */
	private FakeAuthorizer $auth;

	/**
	 * Side effects.
	 *
	 * @since 0.2.0
	 * @var Recorder
	 */
	private Recorder $rec;

	/**
	 * The service under test.
	 *
	 * @since 0.2.0
	 * @var Workflow
	 */
	private Workflow $workflow;

	/**
	 * Builds a fresh workflow with fakes.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->store    = new InMemoryTargetStore();
		$this->auth     = new FakeAuthorizer();
		$this->rec      = new Recorder();
		$this->workflow = new Workflow( $this->store, $this->auth, $this->rec, $this->rec, $this->rec, $this->rec, $this->rec, $this->rec );
	}

	/**
	 * Stores a target in a state.
	 *
	 * @since 0.2.0
	 *
	 * @param State                     $state    The state.
	 * @param array<string, mixed>|null $override The override.
	 * @param string|null               $via      The authorisation route.
	 * @param int                       $attempts Attempts so far.
	 * @param array<string, mixed>|null $remote   Remote state.
	 * @return Target The stored target.
	 */
	private function target( State $state, ?array $override = array( 'text' => 'hi' ), ?string $via = null, int $attempts = 0, ?array $remote = null ): Target {
		$hash   = null === $via ? null : hash( 'sha256', (string) json_encode( $override ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- matches the Recorder's test fingerprint.
		$target = new Target( 1, 50, self::ACCOUNT, self::AUTHOR, 'Author', null, $state, $override, 2000000, null === $via ? null : self::APPROVER, $via, $hash, $attempts, null, null, null, null, $remote );
		$this->store->put( $target );
		return $target;
	}

	/**
	 * Returns the stored target.
	 *
	 * @since 0.2.0
	 *
	 * @return Target The target.
	 */
	private function stored(): Target {
		$target = $this->store->find( 1 );
		$this->assertNotNull( $target );
		return $target;
	}

	/**
	 * Returns the latest audit entry.
	 *
	 * @since 0.2.0
	 *
	 * @return array{0: string, 1: string, 2: int, 3: int|null, 4: array<string, mixed>} The entry.
	 */
	private function last_audit(): array {
		$last = end( $this->rec->audit );
		$this->assertNotFalse( $last );
		return $last;
	}

	/**
	 * Rule T1: Create on an active account plus edit_post creates a draft; a second one is a conflict.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_create_makes_a_draft_once(): void {
		$this->auth->creators[ self::AUTHOR ] = true;

		$first = $this->workflow->create( 50, self::ACCOUNT, self::AUTHOR, 'Author' );
		$this->assertTrue( $first->is_ok() );
		$this->assertNotNull( $first->target );
		$this->assertSame( State::Draft, $first->target->state );
		$this->assertSame( self::AUTHOR, $first->target->author_id );
		$this->assertSame( array( 'target.create', 'ok', self::AUTHOR, 1, array() ), $this->rec->audit[0] );

		$second = $this->workflow->create( 50, self::ACCOUNT, self::AUTHOR, 'Author' );
		$this->assertSame( Outcome::CONFLICT, $second->status );
		$this->assertSame( 'already_exists', $second->reason );
		$this->assertCount( 1, $this->store->rows );
	}

	/**
	 * Rule T1: without the right nothing is created and the denial is audited.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_create_denied_is_audited(): void {
		$outcome = $this->workflow->create( 50, self::ACCOUNT, self::AUTHOR, 'Author' );
		$this->assertSame( Outcome::DENIED, $outcome->status );
		$this->assertNull( $outcome->target );
		$this->assertSame( array(), $this->store->rows );
		$this->assertSame(
			array(
				'target.create',
				'denied',
				self::AUTHOR,
				null,
				array(
					'item_id'    => 50,
					'account_id' => self::ACCOUNT,
				),
			),
			$this->rec->audit[0]
		);
	}

	/**
	 * Rule T20 (since 2.2.0): whoever may remove a draft takes it off its item; the row and its record go, it is audited, and listeners are told.
	 *
	 * @since 2.2.0
	 *
	 * @return void
	 */
	public function test_remove_takes_a_draft_off_its_item(): void {
		$target = $this->target( State::Draft );
		$this->auth->allow( self::AUTHOR, TargetAbility::Remove );

		$outcome = $this->workflow->remove( 1, self::AUTHOR );

		$this->assertTrue( $outcome->is_ok() );
		$this->assertSame( $target, $outcome->target, 'The answer is the target as it was.' );
		$this->assertNull( $this->store->find( 1 ) );
		$this->assertSame( array( 1 ), $this->rec->forgotten );
		$this->assertSame( array( array( 'target.remove', 'ok', self::AUTHOR, 1, array() ) ), $this->rec->audit );
		$this->assertSame( array( '1:7' ), $this->rec->removals );
		$this->assertSame( array(), $this->rec->transitions, 'A removal is no state change.' );
		$this->assertSame( array(), $this->rec->jobs );
	}

	/**
	 * Rule T20: a missing draft and a forbidden one get the same answer, and the refusal is audited.
	 *
	 * @since 2.2.0
	 *
	 * @return void
	 */
	public function test_remove_denied_is_audited(): void {
		$missing = $this->workflow->remove( 99, self::AUTHOR );
		$this->assertSame( array(), $this->rec->audit );

		$this->target( State::Draft );
		// Someone who may do everything else with the draft still may not remove it.
		$this->auth->allow( self::AUTHOR, ...array_filter( TargetAbility::cases(), static fn ( TargetAbility $ability ): bool => TargetAbility::Remove !== $ability ) );
		// Nor does the reason for a refusal leak to them.
		$this->rec->on_platform[1] = true;
		$forbidden                 = $this->workflow->remove( 1, self::AUTHOR );

		$this->assertEquals( $missing, $forbidden );
		$this->assertSame( Outcome::DENIED, $forbidden->status );
		$this->assertNull( $forbidden->reason );
		$this->assertSame( State::Draft, $this->stored()->state );
		$this->assertSame( array( array( 'target.remove', 'denied', self::AUTHOR, 1, array() ) ), $this->rec->audit );
		$this->assertSame( array(), $this->rec->forgotten );
		$this->assertSame( array(), $this->rec->removals );
	}

	/**
	 * Rule T20: only a draft can be removed. Anything further along is withdrawn or deleted from its platform first, and "wrong state" is said only to someone who can view the target.
	 *
	 * @since 2.2.0
	 *
	 * @return void
	 */
	public function test_remove_leaves_everything_but_a_draft(): void {
		$this->auth->allow( self::AUTHOR, TargetAbility::Remove );
		foreach ( State::cases() as $state ) {
			if ( State::Draft === $state ) {
				continue;
			}
			$this->target( $state );
			$this->assertSame( Outcome::DENIED, $this->workflow->remove( 1, self::AUTHOR )->status, $state->value );
			$this->assertSame( $state, $this->stored()->state );
		}

		$this->auth->allow( self::AUTHOR, TargetAbility::ViewContent );
		foreach ( State::cases() as $state ) {
			if ( State::Draft === $state ) {
				continue;
			}
			$this->target( $state );
			$this->assertSame( Outcome::INVALID_STATE, $this->workflow->remove( 1, self::AUTHOR )->status, $state->value );
			$this->assertSame( $state, $this->stored()->state );
		}
		$this->assertSame( array(), $this->rec->audit );
		$this->assertSame( array(), $this->rec->forgotten );
		$this->assertSame( array(), $this->rec->removals );
	}

	/**
	 * Rule T20 guard (threat 23): a draft whose events are still on the platform stays, so they can still be deleted from here.
	 *
	 * @since 2.2.0
	 *
	 * @return void
	 */
	public function test_remove_keeps_a_draft_that_is_still_on_its_platform(): void {
		$this->target( State::Draft );
		$this->auth->allow( self::AUTHOR, TargetAbility::Remove );
		$this->rec->on_platform[1] = true;

		$outcome = $this->workflow->remove( 1, self::AUTHOR );

		$this->assertSame( Outcome::GUARD_FAILED, $outcome->status );
		$this->assertSame( 'still_on_platform', $outcome->reason );
		$this->assertNull( $outcome->target );
		$this->assertSame( State::Draft, $this->stored()->state );
		$this->assertSame( array(), $this->rec->forgotten );
		$this->assertSame( array(), $this->rec->removals );

		// Another target's events do not hold this one.
		$this->rec->on_platform = array( 2 => true );
		$this->assertTrue( $this->workflow->remove( 1, self::AUTHOR )->is_ok() );
	}

	/**
	 * Rule T20 and threat 8: a draft that another request sent or submitted first stays, and nothing is recorded or announced.
	 *
	 * @since 2.2.0
	 *
	 * @return void
	 */
	public function test_remove_that_loses_the_race_changes_nothing(): void {
		$this->target( State::Draft );
		$this->auth->allow( self::AUTHOR, TargetAbility::Remove );
		$this->store->lose_race = true;

		$outcome = $this->workflow->remove( 1, self::AUTHOR );

		$this->assertSame( Outcome::CONFLICT, $outcome->status );
		$this->assertNull( $outcome->target );
		$this->assertSame( State::Draft, $this->stored()->state );
		$this->assertSame( array(), $this->rec->forgotten );
		$this->assertSame( array(), $this->rec->audit );
		$this->assertSame( array(), $this->rec->removals );
	}

	/**
	 * Rule T20: the row and its record go in one transaction; when the record cannot be dropped, the draft stays.
	 *
	 * @since 2.2.0
	 *
	 * @return void
	 */
	public function test_remove_rolls_back_when_the_record_stays(): void {
		$this->target( State::Draft );
		$this->auth->allow( self::AUTHOR, TargetAbility::Remove );
		$this->rec->forget_throws = true;

		$this->assertSame( Outcome::CONFLICT, $this->workflow->remove( 1, self::AUTHOR )->status );
		$this->assertSame( State::Draft, $this->stored()->state );
		$this->assertSame( array(), $this->rec->audit );
		$this->assertSame( array(), $this->rec->removals );
	}

	/**
	 * Rule: a missing target and a forbidden one get the same answer (uniform denial).
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_missing_and_forbidden_targets_look_the_same(): void {
		$missing = $this->workflow->apply( 99, Transition::Submit, self::AUTHOR );
		$this->target( State::Draft );
		$forbidden = $this->workflow->apply( 1, Transition::Submit, self::AUTHOR );

		$this->assertEquals( $missing, $forbidden );
		$this->assertSame( Outcome::DENIED, $forbidden->status );
		$this->assertSame( State::Draft, $this->stored()->state );
		$this->assertSame( array( 'target.submit', 'denied', self::AUTHOR, 1, array( 'state' => 'draft' ) ), $this->rec->audit[0] );
	}

	/**
	 * Rule: a transition from the wrong state says so only to someone who can view the target.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_wrong_state_is_reported_only_to_viewers(): void {
		$this->target( State::Sent );
		$this->assertSame( Outcome::DENIED, $this->workflow->apply( 1, Transition::Submit, self::AUTHOR )->status );

		$this->auth->allow( self::AUTHOR, TargetAbility::ViewContent );
		$this->assertSame( Outcome::INVALID_STATE, $this->workflow->apply( 1, Transition::Submit, self::AUTHOR )->status );
		$this->assertSame( array(), $this->rec->audit );
	}

	/**
	 * Rule: jobs' transitions cannot be started through apply().
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_system_transitions_are_refused_from_users(): void {
		$this->target( State::Scheduled );
		$this->auth->allow( self::AUTHOR, ...TargetAbility::cases() );
		foreach ( array( Transition::Claim, Transition::Revoke, Transition::Publish, Transition::Requeue, Transition::Fail, Transition::EditSynced, Transition::Deleted, Transition::DeleteFailed, Transition::Repost ) as $transition ) {
			$this->assertSame( Outcome::DENIED, $this->workflow->apply( 1, $transition, self::AUTHOR )->status, $transition->value );
		}
		$this->assertSame( State::Scheduled, $this->stored()->state );
	}

	/**
	 * Rule T2: submitting a valid draft moves it to pending, clears an old rejection and a time an earlier round left behind, and is audited.
	 *
	 * @since 0.2.0
	 * @since 2.2.0 Without a wanted time, the time the target still held is cleared.
	 *
	 * @return void
	 */
	public function test_submit(): void {
		$this->target( State::Draft );
		$this->auth->allow( self::AUTHOR, TargetAbility::Submit );

		$outcome = $this->workflow->apply( 1, Transition::Submit, self::AUTHOR );

		$this->assertTrue( $outcome->is_ok() );
		$this->assertSame( State::PendingApproval, $this->stored()->state );
		$this->assertNull( $this->stored()->scheduled_at, 'Since 2.2.0: no time asked for means as soon as it is approved.' );
		$this->assertSame(
			array(
				'rejection_comment' => null,
				'scheduled_at'      => null,
				'state'             => State::PendingApproval,
			),
			$this->store->last_changes
		);
		$this->assertSame(
			array(
				'target.submit',
				'ok',
				self::AUTHOR,
				1,
				array(
					'from' => 'draft',
					'to'   => 'pending_approval',
				),
			),
			$this->rec->audit[0]
		);
		$this->assertSame( array( 'submit:draft>pending_approval:7' ), $this->rec->transitions );
		$this->assertSame( array(), $this->rec->jobs );
	}

	/**
	 * Rule T2 (since 2.2.0): the author says when the post should go out, the time waits with the target, and the approval schedules it for then.
	 *
	 * @since 2.2.0
	 *
	 * @return void
	 */
	public function test_submit_keeps_the_time_the_author_wants(): void {
		$this->auth->allow( self::AUTHOR, TargetAbility::Submit );
		$this->auth->allow( self::APPROVER, TargetAbility::Approve );
		$now = $this->rec->now;

		$this->target( State::Draft );
		$this->assertTrue( $this->workflow->apply( 1, Transition::Submit, self::AUTHOR, array( 'scheduled_at' => $now + 7200 ) )->is_ok() );
		$this->assertSame( State::PendingApproval, $this->stored()->state );
		$this->assertSame( $now + 7200, $this->stored()->scheduled_at );
		$this->assertSame( array(), $this->rec->jobs, 'Nothing is queued before the approval.' );

		$this->assertTrue( $this->workflow->apply( 1, Transition::Approve, self::APPROVER )->is_ok() );
		$this->assertSame( $now + 7200, $this->stored()->scheduled_at );
		$this->assertSame( array( 'send:1:8:' . ( $now + 7200 ) ), $this->rec->jobs );

		// A moment ago still counts, as for a send: a form sent right after its time is not refused.
		$this->target( State::Draft );
		$this->assertTrue( $this->workflow->apply( 1, Transition::Submit, self::AUTHOR, array( 'scheduled_at' => $now - Workflow::PAST_GRACE ) )->is_ok() );
		$this->assertSame( $now - Workflow::PAST_GRACE, $this->stored()->scheduled_at );

		$this->target( State::Draft );
		$late = $this->workflow->apply( 1, Transition::Submit, self::AUTHOR, array( 'scheduled_at' => $now - Workflow::PAST_GRACE - 1 ) );
		$this->assertSame( Outcome::GUARD_FAILED, $late->status );
		$this->assertSame( 'time_in_past', $late->reason );
		$this->assertSame( State::Draft, $this->stored()->state );
		$this->assertSame( 2000000, $this->stored()->scheduled_at, 'A refused submit changes nothing.' );

		// A time that is no number is no time.
		$this->target( State::Draft );
		$this->assertTrue( $this->workflow->apply( 1, Transition::Submit, self::AUTHOR, array( 'scheduled_at' => 'tomorrow' ) )->is_ok() );
		$this->assertNull( $this->stored()->scheduled_at );
	}

	/**
	 * Rule T2 guard: content must validate.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_submit_needs_valid_content(): void {
		$this->target( State::Draft );
		$this->auth->allow( self::AUTHOR, TargetAbility::Submit );
		$this->rec->problem = 'Too long';

		$outcome = $this->workflow->apply( 1, Transition::Submit, self::AUTHOR );

		$this->assertSame( Outcome::GUARD_FAILED, $outcome->status );
		$this->assertSame( 'content_invalid', $outcome->reason );
		$this->assertSame( 'Too long', $outcome->detail );
		$this->assertSame( State::Draft, $this->stored()->state );
	}

	/**
	 * Rule T3: a direct send records a "send" authorisation, hashes the content and queues the job.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_send_now_records_authorisation_and_queues(): void {
		$this->target( State::Draft );
		$this->auth->allow( self::AUTHOR, TargetAbility::Send );

		$outcome = $this->workflow->apply( 1, Transition::Send, self::AUTHOR );

		$this->assertTrue( $outcome->is_ok() );
		$target = $this->stored();
		$this->assertSame( State::Scheduled, $target->state );
		$this->assertSame( self::AUTHOR, $target->authorized_by );
		$this->assertSame( 'send', $target->authorized_via );
		$this->assertSame( $this->rec->hash( $target ), $target->authorized_hash );
		$this->assertSame( $this->rec->now, $target->scheduled_at );
		$this->assertSame( 0, $target->attempts );
		$this->assertSame( array( 'send:1:7:' . $this->rec->now ), $this->rec->jobs );
	}

	/**
	 * Threat 6, rules T3 and T4: a send or an approval that names the content its giver was shown is refused, audited and writes nothing when the content is no longer that.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_send_and_approve_are_for_the_content_that_was_shown(): void {
		$this->auth->allow( self::AUTHOR, TargetAbility::Send );
		$this->auth->allow( self::APPROVER, TargetAbility::Approve );
		$stale = hash( 'sha256', 'what the screen showed before the content changed' );
		$cases = array(
			array( State::Draft, Transition::Send, self::AUTHOR, 'target.send' ),
			array( State::PendingApproval, Transition::Approve, self::APPROVER, 'target.approve' ),
		);

		foreach ( $cases as list( $state, $transition, $user, $event ) ) {
			$this->rec->jobs = array();
			$target          = $this->target( $state );

			$outcome = $this->workflow->apply( 1, $transition, $user, array( 'seen_hash' => $stale ) );

			$this->assertSame( Outcome::GUARD_FAILED, $outcome->status );
			$this->assertSame( 'content_not_as_seen', $outcome->reason );
			$this->assertSame( $state, $this->stored()->state );
			$this->assertNull( $this->stored()->authorized_hash );
			$this->assertSame( array(), $this->rec->jobs );
			$this->assertSame(
				array(
					$event,
					'denied',
					$user,
					1,
					array(
						'state'  => $state->value,
						'reason' => 'content_not_as_seen',
					),
				),
				$this->last_audit()
			);

			$this->assertTrue( $this->workflow->apply( 1, $transition, $user, array( 'seen_hash' => $this->rec->hash( $target ) ) )->is_ok() );
			$this->assertSame( State::Scheduled, $this->stored()->state );
			$this->assertSame( $this->rec->hash( $target ), $this->stored()->authorized_hash );
		}
	}

	/**
	 * Threat 6: a hash that is not a string names nothing, so the transition goes ahead as it does for a caller that sends none.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_a_seen_hash_that_is_not_text_is_no_hash(): void {
		$this->target( State::Draft );
		$this->auth->allow( self::AUTHOR, TargetAbility::Send );

		$this->assertTrue( $this->workflow->apply( 1, Transition::Send, self::AUTHOR, array( 'seen_hash' => array( 'not', 'text' ) ) )->is_ok() );
	}

	/**
	 * Rule T3: a future time is kept; a time slightly past counts as now; an older one is refused.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_send_scheduling_times(): void {
		$this->auth->allow( self::AUTHOR, TargetAbility::Send );
		$now = $this->rec->now;

		$this->target( State::Draft );
		$this->workflow->apply( 1, Transition::Send, self::AUTHOR, array( 'scheduled_at' => $now + 3600 ) );
		$this->assertSame( $now + 3600, $this->stored()->scheduled_at );

		$this->target( State::Draft );
		$this->workflow->apply( 1, Transition::Send, self::AUTHOR, array( 'scheduled_at' => $now - Workflow::PAST_GRACE ) );
		$this->assertSame( $now, $this->stored()->scheduled_at );

		$this->target( State::Draft );
		$late = $this->workflow->apply( 1, Transition::Send, self::AUTHOR, array( 'scheduled_at' => $now - Workflow::PAST_GRACE - 1 ) );
		$this->assertSame( 'time_in_past', $late->reason );
		$this->assertSame( State::Draft, $this->stored()->state );

		$this->target( State::Draft );
		$this->rec->problem = 'bad';
		$this->assertSame( 'content_invalid', $this->workflow->apply( 1, Transition::Send, self::AUTHOR )->reason );
	}

	/**
	 * Rule T4: approval records an "approve" authorisation and keeps a future schedule.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_approve_keeps_future_schedule(): void {
		$this->target( State::PendingApproval );
		$this->auth->allow( self::APPROVER, TargetAbility::Approve );

		$this->assertTrue( $this->workflow->apply( 1, Transition::Approve, self::APPROVER )->is_ok() );

		$target = $this->stored();
		$this->assertSame( State::Scheduled, $target->state );
		$this->assertSame( 'approve', $target->authorized_via );
		$this->assertSame( self::APPROVER, $target->authorized_by );
		$this->assertSame( 2000000, $target->scheduled_at );
		$this->assertSame( array( 'send:1:8:2000000' ), $this->rec->jobs );
	}

	/**
	 * Rule T4: a schedule already in the past sends now; invalid content blocks approval.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_approve_past_schedule_and_invalid_content(): void {
		$this->rec->now = 3000000;
		$this->target( State::PendingApproval );
		$this->auth->allow( self::APPROVER, TargetAbility::Approve );
		$this->workflow->apply( 1, Transition::Approve, self::APPROVER );
		$this->assertSame( 3000000, $this->stored()->scheduled_at );

		$this->target( State::PendingApproval );
		$this->rec->problem = 'bad';
		$this->assertSame( Outcome::GUARD_FAILED, $this->workflow->apply( 1, Transition::Approve, self::APPROVER )->status );
	}

	/**
	 * Rule T5: rejection needs a non-blank comment, which is stored.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_reject_requires_comment(): void {
		$this->target( State::PendingApproval );
		$this->auth->allow( self::APPROVER, TargetAbility::Reject );

		$this->assertSame( 'comment_required', $this->workflow->apply( 1, Transition::Reject, self::APPROVER, array( 'comment' => '   ' ) )->reason );
		$this->assertSame( 'comment_required', $this->workflow->apply( 1, Transition::Reject, self::APPROVER, array( 'comment' => 5 ) )->reason );
		$this->assertSame( State::PendingApproval, $this->stored()->state );

		$this->assertTrue( $this->workflow->apply( 1, Transition::Reject, self::APPROVER, array( 'comment' => ' Fix the link ' ) )->is_ok() );
		$this->assertSame( State::Draft, $this->stored()->state );
		$this->assertSame( 'Fix the link', $this->stored()->rejection_comment );
	}

	/**
	 * Rule T6: withdrawing clears the authorisation and cancels a queued job only when one exists.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_withdraw_clears_authorisation(): void {
		$this->auth->allow( self::AUTHOR, TargetAbility::Withdraw );

		$this->target( State::Scheduled, array( 'text' => 'hi' ), 'approve', 2 );
		$this->assertTrue( $this->workflow->apply( 1, Transition::Withdraw, self::AUTHOR )->is_ok() );
		$target = $this->stored();
		$this->assertSame( State::Draft, $target->state );
		$this->assertNull( $target->authorized_by );
		$this->assertNull( $target->authorized_via );
		$this->assertNull( $target->authorized_hash );
		$this->assertSame( 0, $target->attempts );
		$this->assertSame( array( 'cancel:1' ), $this->rec->jobs );

		$this->rec->jobs = array();
		$this->target( State::Approved, array( 'text' => 'hi' ), 'approve' );
		$this->workflow->apply( 1, Transition::Withdraw, self::AUTHOR );
		$this->assertSame( array(), $this->rec->jobs );
	}

	/**
	 * Rule T7: unscheduling cancels the job and keeps the authorisation.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_unschedule(): void {
		$this->target( State::Scheduled, array( 'text' => 'hi' ), 'approve' );
		$this->auth->allow( self::AUTHOR, TargetAbility::Unschedule );

		$this->assertTrue( $this->workflow->apply( 1, Transition::Unschedule, self::AUTHOR )->is_ok() );
		$this->assertSame( State::Approved, $this->stored()->state );
		$this->assertSame( self::APPROVER, $this->stored()->authorized_by );
		$this->assertSame( array( 'cancel:1' ), $this->rec->jobs );
	}

	/**
	 * Rule T8: rescheduling re-queues the job for the authoriser, not the person moving it.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_reschedule_requeues_for_the_authoriser(): void {
		$this->auth->allow( self::AUTHOR, TargetAbility::Reschedule );
		$now = $this->rec->now;

		$this->target( State::Scheduled, array( 'text' => 'hi' ), 'approve' );
		$this->assertTrue( $this->workflow->apply( 1, Transition::Reschedule, self::AUTHOR, array( 'scheduled_at' => $now + 60 ) )->is_ok() );
		$this->assertSame( array( 'cancel:1', 'send:1:8:' . ( $now + 60 ) ), $this->rec->jobs );
		$this->assertSame( $now + 60, $this->stored()->scheduled_at );

		$this->rec->jobs = array();
		$this->target( State::Approved, array( 'text' => 'hi' ), 'approve' );
		$this->assertTrue( $this->workflow->apply( 1, Transition::Reschedule, self::AUTHOR, array( 'scheduled_at' => $now - Workflow::PAST_GRACE ) )->is_ok() );
		$this->assertSame( array( 'send:1:8:' . $now ), $this->rec->jobs );
		$this->assertSame( State::Scheduled, $this->stored()->state );

		// No authoriser on record: the job is queued for nobody, never for the person who moved the time.
		$this->rec->jobs = array();
		$this->target( State::Scheduled );
		$this->assertTrue( $this->workflow->apply( 1, Transition::Reschedule, self::AUTHOR, array( 'scheduled_at' => $now + 90 ) )->is_ok() );
		$this->assertSame( array( 'cancel:1', 'send:1:0:' . ( $now + 90 ) ), $this->rec->jobs );

		$this->target( State::Approved, array( 'text' => 'hi' ), 'approve' );
		$this->assertSame( 'time_in_past', $this->workflow->apply( 1, Transition::Reschedule, self::AUTHOR )->reason );
		$this->assertSame( 'time_in_past', $this->workflow->apply( 1, Transition::Reschedule, self::AUTHOR, array( 'scheduled_at' => $now - Workflow::PAST_GRACE - 1 ) )->reason );
	}

	/**
	 * Rule T13: retry needs the content to still match its authorisation.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_retry_checks_the_authorisation_hash(): void {
		$this->auth->allow( self::AUTHOR, TargetAbility::Retry );

		$this->target( State::Failed, array( 'text' => 'hi' ), 'approve', 6 );
		$this->assertTrue( $this->workflow->apply( 1, Transition::Retry, self::AUTHOR )->is_ok() );
		$this->assertSame( State::Scheduled, $this->stored()->state );
		$this->assertSame( 0, $this->stored()->attempts );
		$this->assertSame( array( 'send:1:8:' . $this->rec->now ), $this->rec->jobs );

		$failed = $this->target( State::Failed, array( 'text' => 'hi' ), 'approve' );
		$this->store->put( $failed->with_override( array( 'text' => 'changed' ) ) );
		$changed = $this->workflow->apply( 1, Transition::Retry, self::AUTHOR );
		$this->assertSame( 'content_changed', $changed->reason );

		$this->target( State::Failed, array( 'text' => 'hi' ), null );
		$unauthorised = $this->workflow->apply( 1, Transition::Retry, self::AUTHOR );
		$this->assertSame( 'content_changed', $unauthorised->reason );

		// A hash but no authoriser on record: the retry is queued for nobody, never for the person who pressed Retry, and the claim then sends it back for approval.
		$this->rec->jobs = array();
		$override        = array( 'text' => 'hi' );
		$this->store->put( new Target( 1, 50, self::ACCOUNT, self::AUTHOR, 'Author', null, State::Failed, $override, 2000000, null, 'approve', hash( 'sha256', (string) json_encode( $override ) ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- matches the Recorder's test fingerprint.
		$this->assertTrue( $this->workflow->apply( 1, Transition::Retry, self::AUTHOR )->is_ok() );
		$this->assertSame( array( 'send:1:0:' . $this->rec->now ), $this->rec->jobs );
	}

	/**
	 * Rule T14: editing a sent post stores the new content, remembers the old one and queues the edit job.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_edit_sent_post(): void {
		$this->target( State::Sent );
		$this->auth->allow( self::AUTHOR, TargetAbility::EditContent );

		$this->assertSame( 'content_invalid', $this->workflow->apply( 1, Transition::Edit, self::AUTHOR )->reason );

		$this->assertTrue( $this->workflow->apply( 1, Transition::Edit, self::AUTHOR, array( 'override' => array( 'text' => 'new' ) ) )->is_ok() );
		$target = $this->stored();
		$this->assertSame( State::SyncingEdit, $target->state );
		$this->assertSame( array( 'text' => 'new' ), $target->override );
		$this->assertSame(
			array(
				'previous_override' => array( 'text' => 'hi' ),
				// Since 2.0.1 (threat 6): the content this edit is for, which is the content with the change, its dates, and when it was agreed.
				'edit'              => array(
					'hash'  => $this->rec->hash( $target ),
					'dates' => array( 'single' => array( 10, 20 ) ),
					'at'    => $this->rec->now,
				),
			),
			$target->remote_state
		);
		$this->assertNotSame( $this->rec->hash( $target->with_override( array( 'text' => 'hi' ) ) ), $target->remote_state['edit']['hash'], 'Not the content before the change.' );
		$this->assertSame( array( 'edit:1:7' ), $this->rec->jobs );
	}

	/**
	 * Rule T14 guard: the edited content must validate.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_edit_sent_post_validates(): void {
		$this->target( State::Sent );
		$this->auth->allow( self::AUTHOR, TargetAbility::EditContent );
		$this->rec->problem = 'Too long';
		$outcome            = $this->workflow->apply( 1, Transition::Edit, self::AUTHOR, array( 'override' => array( 'text' => 'new' ) ) );
		$this->assertSame( 'Too long', $outcome->detail );
		$this->assertSame( State::Sent, $this->stored()->state );
	}

	/**
	 * Threat 6, rule T14: an edit of a live post that names the content the user was shown before the change is refused and audited when the stored content is no longer that.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_edit_sent_post_is_made_on_the_content_that_was_shown(): void {
		$target = $this->target( State::Sent );
		$this->auth->allow( self::AUTHOR, TargetAbility::EditContent );
		$change = array( 'override' => array( 'text' => 'new' ) );

		$outcome = $this->workflow->apply( 1, Transition::Edit, self::AUTHOR, $change + array( 'seen_hash' => hash( 'sha256', 'other content' ) ) );

		$this->assertSame( Outcome::GUARD_FAILED, $outcome->status );
		$this->assertSame( 'content_not_as_seen', $outcome->reason );
		$this->assertSame( State::Sent, $this->stored()->state );
		$this->assertSame( array( 'text' => 'hi' ), $this->stored()->override );
		$this->assertSame( array(), $this->rec->jobs );
		$this->assertSame(
			array(
				'target.edit',
				'denied',
				self::AUTHOR,
				1,
				array(
					'state'  => 'sent',
					'reason' => 'content_not_as_seen',
				),
			),
			$this->last_audit()
		);

		// The hash names the content before the change, not after it.
		$this->assertTrue( $this->workflow->apply( 1, Transition::Edit, self::AUTHOR, $change + array( 'seen_hash' => $this->rec->hash( $target ) ) )->is_ok() );
		$this->assertSame( array( 'text' => 'new' ), $this->stored()->override );
	}

	/**
	 * Rules T16 and T19: delete queues the job; delete and repost needs explicit confirmation.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_delete_and_delete_and_repost(): void {
		$this->auth->allow( self::AUTHOR, TargetAbility::Delete, TargetAbility::DeleteAndRepost );

		$this->target( State::DeleteFailed );
		$this->assertTrue( $this->workflow->apply( 1, Transition::Delete, self::AUTHOR )->is_ok() );
		$this->assertSame( State::Deleting, $this->stored()->state );
		$this->assertSame( array( 'delete:1:7:only' ), $this->rec->jobs );

		$this->rec->jobs = array();
		$this->target( State::Sent );
		$this->assertSame( 'confirmation_required', $this->workflow->apply( 1, Transition::DeleteAndRepost, self::AUTHOR, array( 'confirm' => 'yes' ) )->reason );
		$this->assertTrue( $this->workflow->apply( 1, Transition::DeleteAndRepost, self::AUTHOR, array( 'confirm' => true ) )->is_ok() );
		$this->assertSame( array( 'delete:1:7:repost' ), $this->rec->jobs );
		$this->assertSame( array( 'repost' => true ), array_intersect_key( $this->last_audit()[4], array( 'repost' => 1 ) ) );
	}

	/**
	 * Threat 6, rule T19: delete and repost is refused for content the user was not shown, and keeps the hash of what they agreed to post again; a plain delete authorises nothing and keeps none.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_delete_and_repost_keeps_the_hash_of_what_was_agreed(): void {
		$this->auth->allow( self::AUTHOR, TargetAbility::Delete, TargetAbility::DeleteAndRepost );
		$stale = hash( 'sha256', 'other content' );

		$target  = $this->target( State::Sent );
		$outcome = $this->workflow->apply(
			1,
			Transition::DeleteAndRepost,
			self::AUTHOR,
			array(
				'confirm'   => true,
				'seen_hash' => $stale,
			)
		);
		$this->assertSame( 'content_not_as_seen', $outcome->reason );
		$this->assertSame( State::Sent, $this->stored()->state );
		$this->assertSame( array(), $this->rec->jobs );
		$this->assertSame( array( 'target.delete_and_repost', 'denied' ), array_slice( $this->last_audit(), 0, 2 ) );

		// The confirmation is asked for first: without it nothing about the content is said or recorded.
		$this->rec->audit = array();
		$this->assertSame( 'confirmation_required', $this->workflow->apply( 1, Transition::DeleteAndRepost, self::AUTHOR, array( 'seen_hash' => $stale ) )->reason );
		$this->assertSame( array(), $this->rec->audit );

		$this->assertTrue(
			$this->workflow->apply(
				1,
				Transition::DeleteAndRepost,
				self::AUTHOR,
				array(
					'confirm'   => true,
					'seen_hash' => $this->rec->hash( $target ),
				)
			)->is_ok()
		);
		$this->assertSame( State::Deleting, $this->stored()->state );
		$this->assertSame( array( 'repost_hash' => $this->rec->hash( $target ) ), $this->stored()->remote_state );

		// Without a hash from the caller the hash of the content as it is now is kept all the same.
		$this->target( State::Sent );
		$this->assertTrue( $this->workflow->apply( 1, Transition::DeleteAndRepost, self::AUTHOR, array( 'confirm' => true ) )->is_ok() );
		$this->assertSame( array( 'repost_hash' => $this->rec->hash( $target ) ), $this->stored()->remote_state );

		// A plain delete posts nothing again: a hash is neither compared nor kept.
		$this->target( State::Sent );
		$this->assertTrue( $this->workflow->apply( 1, Transition::Delete, self::AUTHOR, array( 'seen_hash' => $stale ) )->is_ok() );
		$this->assertSame( State::Deleting, $this->stored()->state );
		$this->assertNull( $this->stored()->remote_state );
	}

	/**
	 * Threat 8: when another worker changed the target first, nothing is written or queued.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_lost_race_is_a_conflict_with_no_side_effects(): void {
		$this->target( State::Draft );
		$this->auth->allow( self::AUTHOR, TargetAbility::Send );
		$this->store->lose_race = true;

		$this->assertSame( Outcome::CONFLICT, $this->workflow->apply( 1, Transition::Send, self::AUTHOR )->status );
		$this->assertSame( array(), $this->rec->jobs );
		$this->assertSame( array(), $this->rec->audit );
		$this->assertSame( array(), $this->rec->transitions );
	}

	/**
	 * Rule: state, audit and jobs are one transaction; a failing queue rolls the state back.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_queue_failure_rolls_back(): void {
		$this->target( State::Draft );
		$this->auth->allow( self::AUTHOR, TargetAbility::Send );
		$this->rec->queue_throws = true;

		$this->assertSame( Outcome::CONFLICT, $this->workflow->apply( 1, Transition::Send, self::AUTHOR )->status );
		$this->assertSame( State::Draft, $this->stored()->state );
		$this->assertNull( $this->stored()->authorized_by );
	}

	/**
	 * Rule (section 4.2): an author's edit sets last_draft_editor_id; an approver's review edit does not.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_edit_content_tracks_draft_editor(): void {
		$this->auth->allow( self::AUTHOR, TargetAbility::EditContent );
		$this->auth->allow( self::APPROVER, TargetAbility::EditContent );
		$this->auth->grant( self::APPROVER, self::ACCOUNT, Action::Approve );

		$this->target( State::Draft );
		$this->assertTrue( $this->workflow->edit_content( 1, self::APPROVER, array( 'text' => 'a' ) )->is_ok() );
		$this->assertSame( self::APPROVER, $this->stored()->last_draft_editor_id, 'Edits in draft are author edits.' );

		$this->target( State::PendingApproval );
		$this->assertTrue( $this->workflow->edit_content( 1, self::APPROVER, array( 'text' => 'b' ) )->is_ok() );
		$this->assertNull( $this->stored()->last_draft_editor_id );
		$this->assertSame( array( 'text' => 'b' ), $this->stored()->override );
		$this->assertSame( array( 'review_edit' => true ), $this->last_audit()[4] );

		$this->target( State::PendingApproval );
		$this->workflow->edit_content( 1, self::AUTHOR, array( 'text' => 'c' ) );
		$this->assertSame( self::AUTHOR, $this->stored()->last_draft_editor_id );
		$this->assertSame( array( 'review_edit' => false ), $this->last_audit()[4] );
		$this->assertSame( State::PendingApproval, $this->stored()->state );
	}

	/**
	 * Rule: content cannot be edited in place after authorisation, and edits need the right.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_edit_content_refusals(): void {
		$missing = $this->workflow->edit_content( 1, self::AUTHOR, array() );
		$this->assertSame( Outcome::DENIED, $missing->status );

		$this->target( State::Scheduled, array( 'text' => 'hi' ), 'approve' );
		$unseen = $this->workflow->edit_content( 1, self::AUTHOR, array() );
		$this->assertSame( Outcome::DENIED, $unseen->status );
		$this->assertSame( array(), $this->rec->audit, 'As in apply(): a wrong state is answered, not audited, whoever asks.' );
		$this->auth->allow( self::AUTHOR, TargetAbility::ViewContent );
		$this->assertSame( Outcome::INVALID_STATE, $this->workflow->edit_content( 1, self::AUTHOR, array() )->status );

		$this->target( State::Draft );
		$this->assertSame( Outcome::DENIED, $this->workflow->edit_content( 1, self::AUTHOR, array() )->status );
		$this->assertSame( 'denied', $this->last_audit()[1] );

		$this->auth->allow( self::AUTHOR, TargetAbility::EditContent );
		$this->store->lose_race = true;
		$this->assertSame( Outcome::CONFLICT, $this->workflow->edit_content( 1, self::AUTHOR, array() )->status );
	}

	/**
	 * Rule T9: a send job claims the target and counts the attempt.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_begin_send_claims(): void {
		$this->target( State::Scheduled, array( 'text' => 'hi' ), 'approve', 1 );
		$this->auth->grant( self::APPROVER, self::ACCOUNT, Action::Approve );

		$outcome = $this->workflow->begin_send( 1 );

		$this->assertTrue( $outcome->is_ok() );
		$this->assertSame( State::Sending, $this->stored()->state );
		$this->assertSame( 2, $this->stored()->attempts );
		$this->assertSame( array( 'claim:scheduled>sending:8' ), $this->rec->transitions );
	}

	/**
	 * Rule T9: a "send" authorisation is checked against Send, not Approve.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_begin_send_checks_the_recorded_route(): void {
		$this->target( State::Scheduled, array( 'text' => 'hi' ), 'send' );
		$this->auth->grant( self::APPROVER, self::ACCOUNT, Action::Approve );
		$this->workflow->begin_send( 1 );
		$this->assertSame( State::PendingApproval, $this->stored()->state );

		$this->target( State::Scheduled, array( 'text' => 'hi' ), 'send' );
		$this->auth->grant( self::APPROVER, self::ACCOUNT, Action::Send );
		$this->workflow->begin_send( 1 );
		$this->assertSame( State::Sending, $this->stored()->state );
	}

	/**
	 * Example 13 (T9a): an authoriser who lost the right sends the target back to pending.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_begin_send_revokes_when_authoriser_lost_rights(): void {
		$this->target( State::Scheduled, array( 'text' => 'hi' ), 'approve' );

		$this->assertTrue( $this->workflow->begin_send( 1 )->is_ok() );
		$target = $this->stored();
		$this->assertSame( State::PendingApproval, $target->state );
		$this->assertNull( $target->authorized_by );
		$this->assertNull( $target->authorized_hash );
		$this->assertSame(
			array(
				'target.revoke',
				'ok',
				0,
				1,
				array(
					'reason' => 'authorization_revoked',
					'from'   => 'scheduled',
					'to'     => 'pending_approval',
				),
			),
			$this->rec->audit[0]
		);
	}

	/**
	 * Threat 6: content that changed after authorisation is never sent.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_begin_send_revokes_when_content_changed(): void {
		$scheduled = $this->target( State::Scheduled, array( 'text' => 'hi' ), 'approve' );
		$this->store->put( $scheduled->with_override( array( 'text' => 'sneaky' ) ) );
		$this->auth->grant( self::APPROVER, self::ACCOUNT, Action::Approve );

		$this->workflow->begin_send( 1 );

		$this->assertSame( State::PendingApproval, $this->stored()->state );
		$this->assertSame( 'content_changed', $this->rec->audit[0][4]['reason'] );
	}

	/**
	 * Rule: a target with no authoriser on record is never claimed.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_begin_send_without_authoriser_revokes(): void {
		$this->store->put( new Target( 1, 50, self::ACCOUNT, self::AUTHOR, 'Author', null, State::Scheduled, null, null, 0, 'approve', 'x' ) );
		$this->auth->grant( 0, self::ACCOUNT, Action::Approve );
		$this->workflow->begin_send( 1 );
		$this->assertSame( State::PendingApproval, $this->stored()->state );
		$this->assertSame( 'authorization_revoked', $this->last_audit()[4]['reason'], 'Refused for having no authoriser, before the content is even compared.' );
	}

	/**
	 * Rule: a target whose authoriser was never recorded is nobody's to send. It is not claimed for whoever happens to hold the right, and on an inactive account it fails in nobody's name.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_begin_send_never_borrows_an_authoriser(): void {
		$override = array( 'text' => 'hi' );
		$hash     = hash( 'sha256', (string) json_encode( $override ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- matches the Recorder's test fingerprint.
		$orphan   = new Target( 1, 50, self::ACCOUNT, self::AUTHOR, 'Author', null, State::Scheduled, $override, 2000000, null, 'approve', $hash );
		// Users 0 and 1 hold the right, and the content matches: only the missing authoriser stands in the way.
		$this->auth->grant( 0, self::ACCOUNT, Action::Approve );
		$this->auth->grant( 1, self::ACCOUNT, Action::Approve );

		$this->store->put( $orphan );
		$this->assertTrue( $this->workflow->begin_send( 1 )->is_ok() );
		$this->assertSame( State::PendingApproval, $this->stored()->state );
		$this->assertSame( 'authorization_revoked', $this->last_audit()[4]['reason'] );

		$this->rec->transitions = array();
		$this->auth->active     = false;
		$this->store->put( $orphan );
		$this->assertTrue( $this->workflow->begin_send( 1 )->is_ok() );
		$this->assertSame( State::Failed, $this->stored()->state );
		$this->assertSame( array( 'claim:scheduled>sending:0', 'fail:sending>failed:0' ), $this->rec->transitions );
	}

	/**
	 * Rule: on an account that is no longer active the job claims and fails the target.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_begin_send_on_inactive_account_fails(): void {
		$this->target( State::Scheduled, array( 'text' => 'hi' ), 'approve' );
		$this->auth->active = false;

		$this->assertTrue( $this->workflow->begin_send( 1 )->is_ok() );
		$this->assertSame( State::Failed, $this->stored()->state );
		$this->assertSame( 'account_not_active', $this->stored()->last_error );
		$this->assertSame( 1, $this->stored()->attempts );
		$this->assertSame( array( 'claim:scheduled>sending:8', 'fail:sending>failed:0' ), $this->rec->transitions );
		$this->assertSame( array( 'target.fail', 'ok', 0, 1 ), array_slice( $this->last_audit(), 0, 4 ), 'Recorded as the system\'s doing.' );
		$this->assertSame( 'account_not_active', $this->last_audit()[4]['reason'] ?? null, 'The audit entry says why it failed.' );

		$this->target( State::Scheduled, array( 'text' => 'hi' ), 'approve' );
		$this->store->lose_race = true;
		$this->assertSame( Outcome::CONFLICT, $this->workflow->begin_send( 1 )->status );
	}

	/**
	 * Rule: stale or duplicate jobs exit quietly.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_begin_send_ignores_stale_jobs(): void {
		$this->assertSame( Outcome::DENIED, $this->workflow->begin_send( 1 )->status );
		$this->target( State::Sending, array( 'text' => 'hi' ), 'approve' );
		$this->assertSame( Outcome::INVALID_STATE, $this->workflow->begin_send( 1 )->status );
		$this->assertSame( array(), $this->rec->audit );
	}

	/**
	 * Rule T10: success stores the remote ID and URL and clears job progress.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_record_publish(): void {
		$this->target( State::Sending, array( 'text' => 'hi' ), 'approve', 1, array( 'container' => 'c1' ) );

		$this->assertTrue(
			$this->workflow->record(
				1,
				Transition::Publish,
				0,
				array(
					'remote_id'  => 'r1',
					'remote_url' => 'https://x.test/r1',
				)
			)->is_ok()
		);

		$target = $this->stored();
		$this->assertSame( State::Sent, $target->state );
		$this->assertSame( 'r1', $target->remote_id );
		$this->assertSame( 'https://x.test/r1', $target->remote_url );
		$this->assertNull( $target->remote_state );
		$this->assertSame( $this->rec->now, $this->store->last_changes['sent_at'] );
	}

	/**
	 * Rule T11: a retryable error re-queues for the authoriser until attempts run out.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_record_requeue(): void {
		$now = $this->rec->now;
		$this->target( State::Sending, array( 'text' => 'hi' ), 'approve', Workflow::MAX_ATTEMPTS - 1 );
		$this->assertTrue(
			$this->workflow->record(
				1,
				Transition::Requeue,
				0,
				array(
					'retry_at' => $now + 300,
					'error'    => 'Timeout',
				)
			)->is_ok()
		);
		$this->assertSame( State::Scheduled, $this->stored()->state );
		$this->assertSame( 'Timeout', $this->stored()->last_error );
		$this->assertSame( array( 'send:1:8:' . ( $now + 300 ) ), $this->rec->jobs );
		$this->assertSame( $now + 300, $this->last_audit()[4]['retry_at'] ?? null, 'The audit entry says when the next try is.' );

		// No authoriser on record: the next try is queued for nobody, never for some other user, and the claim then sends the target back for approval.
		$this->rec->jobs = array();
		$this->target( State::Sending );
		$this->assertTrue( $this->workflow->record( 1, Transition::Requeue, 0, array( 'retry_at' => $now + 5 ) )->is_ok() );
		$this->assertSame( array( 'send:1:0:' . ( $now + 5 ) ), $this->rec->jobs );

		$this->rec->jobs = array();
		$this->target( State::Sending, array( 'text' => 'hi' ), 'approve', 1 );
		$this->workflow->record( 1, Transition::Requeue, 0, array( 'retry_at' => $now - 10 ) );
		$this->assertSame( array( 'send:1:8:' . $now ), $this->rec->jobs );

		$this->target( State::Sending, array( 'text' => 'hi' ), 'approve', Workflow::MAX_ATTEMPTS );
		$this->assertSame( 'attempts_exhausted', $this->workflow->record( 1, Transition::Requeue, 0 )->reason );
		$this->assertSame( State::Sending, $this->stored()->state );
	}

	/**
	 * Rules T12 and T18: failures store the error.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_record_failures(): void {
		$this->target( State::Sending );
		$this->workflow->record( 1, Transition::Fail, 0, array( 'error' => 'Rejected' ) );
		$this->assertSame( State::Failed, $this->stored()->state );
		$this->assertSame( 'Rejected', $this->stored()->last_error );

		$this->target( State::Deleting );
		$this->workflow->record( 1, Transition::DeleteFailed, 0, array( 'error' => 'Gone wrong' ) );
		$this->assertSame( State::DeleteFailed, $this->stored()->state );
		$this->assertSame( 'Gone wrong', $this->stored()->last_error );
	}

	/**
	 * Rule T15: a failed edit sync restores the content the platform still shows.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_record_edit_synced(): void {
		$this->target( State::SyncingEdit, array( 'text' => 'new' ), null, 0, array( 'previous_override' => array( 'text' => 'old' ) ) );
		$this->workflow->record(
			1,
			Transition::EditSynced,
			0,
			array(
				'ok'    => false,
				'error' => 'Not editable',
			)
		);
		$target = $this->stored();
		$this->assertSame( State::Sent, $target->state );
		$this->assertSame( array( 'text' => 'old' ), $target->override );
		$this->assertSame( 'Not editable', $target->last_error );
		$this->assertNull( $target->remote_state );

		$this->target( State::SyncingEdit, array( 'text' => 'new' ), null, 0, array( 'previous_override' => 'junk' ) );
		$this->workflow->record( 1, Transition::EditSynced, 0, array( 'ok' => 'true' ) );
		$this->assertNull( $this->stored()->override, 'Anything but true counts as a failure.' );

		$this->target( State::SyncingEdit, array( 'text' => 'new' ), null, 0, array( 'previous_override' => array( 'text' => 'old' ) ) );
		$this->workflow->record( 1, Transition::EditSynced, 0 );
		$this->assertSame( array( 'text' => 'old' ), $this->stored()->override, 'A job that does not say the platform took the edit has not synced it.' );
		$this->assertSame( array( 'synced' => false ), array_intersect_key( $this->last_audit()[4], array( 'synced' => 1 ) ) );

		$this->target( State::SyncingEdit, array( 'text' => 'new' ), null, 0, array( 'previous_override' => array( 'text' => 'old' ) ) );
		$this->workflow->record( 1, Transition::EditSynced, 0, array( 'ok' => true ) );
		$this->assertSame( array( 'text' => 'new' ), $this->stored()->override );
		$this->assertNull( $this->stored()->last_error );
		$this->assertSame( array( 'synced' => true ), array_intersect_key( $this->last_audit()[4], array( 'synced' => 1 ) ) );
	}

	/**
	 * Rule T17: a finished delete keeps the row and records when.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_record_deleted(): void {
		$this->target( State::Deleting );
		$this->assertTrue( $this->workflow->record( 1, Transition::Deleted, 0 )->is_ok() );
		$this->assertSame( State::Deleted, $this->stored()->state );
		$this->assertSame( $this->rec->now, $this->store->last_changes['deleted_at'] );
	}

	/**
	 * Rule T19: after the delete, a new authorisation is recorded for the requester and a send queued.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_record_repost(): void {
		$this->target( State::Deleted );
		$this->assertSame( Outcome::DENIED, $this->workflow->record( 1, Transition::Repost, self::AUTHOR )->status );
		$this->assertSame( 'denied', $this->rec->audit[0][1] );

		$this->auth->grant( self::AUTHOR, self::ACCOUNT, Action::Approve );
		$this->assertTrue( $this->workflow->record( 1, Transition::Repost, self::AUTHOR )->is_ok() );
		$target = $this->stored();
		$this->assertSame( State::Scheduled, $target->state );
		$this->assertSame( 'approve', $target->authorized_via );
		$this->assertSame( self::AUTHOR, $target->authorized_by );
		$this->assertNull( $target->remote_id );
		$this->assertSame( array( 'send:1:7:' . $this->rec->now ), $this->rec->jobs );
		$this->assertSame( $this->rec->now, $target->scheduled_at, 'It goes out now, not at the time the first post was scheduled for.' );
		$this->assertSame( 0, $target->attempts, 'The new send starts with all its tries.' );

		$this->target( State::Deleted );
		$this->auth->grant( self::AUTHOR, self::ACCOUNT, Action::Send );
		$this->workflow->record( 1, Transition::Repost, self::AUTHOR );
		$this->assertSame( 'send', $this->stored()->authorized_via );

		$this->target( State::Deleted );
		$this->rec->problem = 'bad';
		$this->assertSame( 'content_invalid', $this->workflow->record( 1, Transition::Repost, self::AUTHOR )->reason );

		$this->assertSame( Outcome::DENIED, $this->workflow->record( 1, Transition::Repost, 0 )->status );

		// Even if something held the right for "nobody": a repost needs the user who asked.
		$this->rec->problem = null;
		$this->auth->grant( 0, self::ACCOUNT, Action::Send );
		$this->target( State::Deleted );
		$this->assertSame( Outcome::DENIED, $this->workflow->record( 1, Transition::Repost, 0 )->status );
		$this->assertSame( State::Deleted, $this->stored()->state );
	}

	/**
	 * Threats 5 and 7, rule T19: through Approve alone the repost is an approval, so none is recorded for a user the different-approver rule keeps from approving the target, also when the Send that let them ask has gone while the delete ran. With Send the content is theirs to post.
	 *
	 * @since 2.0.1
	 *
	 * @return void
	 */
	public function test_record_repost_follows_the_different_approver_rule(): void {
		$this->auth->grant( self::AUTHOR, self::ACCOUNT, Action::Approve );
		$this->auth->blocked[ self::AUTHOR ] = true;

		$this->target( State::Deleted );
		$this->assertSame( Outcome::DENIED, $this->workflow->record( 1, Transition::Repost, self::AUTHOR )->status );
		$this->assertSame( State::Deleted, $this->stored()->state );
		$this->assertSame( array( 'target.repost', 'denied' ), array_slice( $this->last_audit(), 0, 2 ) );
		$this->assertSame( array(), $this->rec->jobs );

		$this->auth->grant( self::AUTHOR, self::ACCOUNT, Action::Send );
		$this->assertTrue( $this->workflow->record( 1, Transition::Repost, self::AUTHOR )->is_ok() );
		$this->assertSame( 'send', $this->stored()->authorized_via );
		$this->assertSame( State::Scheduled, $this->stored()->state );
	}

	/**
	 * Threat 6, rule T19: the authorisation recorded after the delete is for the content the user agreed to post again, so a change made meanwhile is found by the send job (T9a); an older delete that kept no hash authorises the content as it is.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_record_repost_authorises_what_was_agreed(): void {
		$this->auth->grant( self::AUTHOR, self::ACCOUNT, Action::Send );
		$agreed = hash( 'sha256', 'the content when the user asked' );

		$target = $this->target( State::Deleted );
		$this->assertNotSame( $agreed, $this->rec->hash( $target ) );
		$this->assertTrue( $this->workflow->record( 1, Transition::Repost, self::AUTHOR, array( 'agreed_hash' => $agreed ) )->is_ok() );
		$this->assertSame( State::Scheduled, $this->stored()->state );
		$this->assertSame( $agreed, $this->stored()->authorized_hash );

		// The send job then compares, and sends the changed content back for approval.
		$this->assertTrue( $this->workflow->begin_send( 1 )->is_ok() );
		$this->assertSame( State::PendingApproval, $this->stored()->state );
		$this->assertSame( 'content_changed', $this->last_audit()[4]['reason'] );

		$target = $this->target( State::Deleted );
		$this->assertTrue( $this->workflow->record( 1, Transition::Repost, self::AUTHOR )->is_ok() );
		$this->assertSame( $this->rec->hash( $target ), $this->stored()->authorized_hash );
		$this->assertSame( State::Sending, $this->workflow->begin_send( 1 )->target?->state );
	}

	/**
	 * Rule: record() accepts only job transitions, from their own states.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_record_refuses_user_transitions_and_wrong_states(): void {
		$this->assertSame( Outcome::DENIED, $this->workflow->record( 1, Transition::Publish, 0 )->status );
		$this->target( State::Scheduled );
		$this->assertSame( Outcome::DENIED, $this->workflow->record( 1, Transition::Approve, 0 )->status );
		$this->assertSame( Outcome::DENIED, $this->workflow->record( 1, Transition::Claim, 0 )->status );
		$this->assertSame( Outcome::DENIED, $this->workflow->record( 1, Transition::Revoke, 0 )->status );
		$this->assertSame( Outcome::INVALID_STATE, $this->workflow->record( 1, Transition::Publish, 0 )->status );
	}
}
