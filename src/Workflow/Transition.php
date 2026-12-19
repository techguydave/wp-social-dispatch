<?php
/**
 * The transitions of the per-target state machine.
 *
 * Section 3 of docs/ARCHITECTURE.md numbers these T2 to T19. T1 (creating a
 * target) has no "from" state and is Workflow::create(); T20 (removing a
 * draft, since 2.2.0) has no "to" state and is Workflow::remove().
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Workflow;

use SocialDispatch\Permissions\TargetAbility;

/**
 * A state change, with the states it leaves from and arrives at.
 *
 * @since 0.2.0
 */
enum Transition: string {

	/**
	 * T2: draft to pending_approval.
	 *
	 * @since 0.2.0
	 */
	case Submit = 'submit';

	/**
	 * T3: draft to scheduled, by someone with Send.
	 *
	 * @since 0.2.0
	 */
	case Send = 'send';

	/**
	 * T4: pending_approval to scheduled.
	 *
	 * @since 0.2.0
	 */
	case Approve = 'approve';

	/**
	 * T5: pending_approval back to draft, with a comment.
	 *
	 * @since 0.2.0
	 */
	case Reject = 'reject';

	/**
	 * T6: back to draft, clearing the authorisation.
	 *
	 * @since 0.2.0
	 */
	case Withdraw = 'withdraw';

	/**
	 * T7: scheduled to approved, cancelling the job.
	 *
	 * @since 0.2.0
	 */
	case Unschedule = 'unschedule';

	/**
	 * T8: approved or scheduled to scheduled at a new time.
	 *
	 * @since 0.2.0
	 */
	case Reschedule = 'reschedule';

	/**
	 * T9: a send job claims the target.
	 *
	 * @since 0.2.0
	 */
	case Claim = 'claim';

	/**
	 * T9a: the authoriser lost the right, or the content changed, before the job ran.
	 *
	 * @since 0.2.0
	 */
	case Revoke = 'revoke';

	/**
	 * T10: the platform accepted the post.
	 *
	 * @since 0.2.0
	 */
	case Publish = 'publish';

	/**
	 * T11: a retryable error; the job is queued again.
	 *
	 * @since 0.2.0
	 */
	case Requeue = 'requeue';

	/**
	 * T12: a permanent error, or retries ran out.
	 *
	 * @since 0.2.0
	 */
	case Fail = 'fail';

	/**
	 * T13: queue a failed target again.
	 *
	 * @since 0.2.0
	 */
	case Retry = 'retry';

	/**
	 * T14: push an edit of a sent post to the platform.
	 *
	 * @since 0.2.0
	 */
	case Edit = 'edit';

	/**
	 * T15: the edit job finished, either way.
	 *
	 * @since 0.2.0
	 */
	case EditSynced = 'edit_synced';

	/**
	 * T16: remove a sent post from the platform.
	 *
	 * @since 0.2.0
	 */
	case Delete = 'delete';

	/**
	 * T17: the platform removed the post, or it was already gone.
	 *
	 * @since 0.2.0
	 */
	case Deleted = 'deleted';

	/**
	 * T18: the platform refused or failed the delete.
	 *
	 * @since 0.2.0
	 */
	case DeleteFailed = 'delete_failed';

	/**
	 * T19: remove a sent post, then publish it again.
	 *
	 * @since 0.2.0
	 */
	case DeleteAndRepost = 'delete_and_repost';

	/**
	 * T19, second half: after the delete, record a new authorisation and queue the send.
	 *
	 * @since 0.2.0
	 */
	case Repost = 'repost';

	/**
	 * The states this transition may leave from.
	 *
	 * @since 0.2.0
	 *
	 * @return list<State> The source states.
	 */
	public function sources(): array {
		return match ( $this ) {
			self::Submit, self::Send                  => array( State::Draft ),
			self::Approve, self::Reject               => array( State::PendingApproval ),
			self::Withdraw                            => array( State::PendingApproval, State::Approved, State::Scheduled, State::Failed ),
			self::Unschedule, self::Claim, self::Revoke => array( State::Scheduled ),
			self::Reschedule                          => array( State::Approved, State::Scheduled ),
			self::Publish, self::Requeue, self::Fail  => array( State::Sending ),
			self::Retry                               => array( State::Failed ),
			self::Edit, self::DeleteAndRepost         => array( State::Sent ),
			self::EditSynced                          => array( State::SyncingEdit ),
			self::Delete                              => array( State::Sent, State::DeleteFailed ),
			self::Deleted, self::DeleteFailed         => array( State::Deleting ),
			self::Repost                              => array( State::Deleted ),
		};
	}

	/**
	 * The state this transition arrives at.
	 *
	 * @since 0.2.0
	 *
	 * @return State The target state.
	 */
	public function to(): State {
		return match ( $this ) {
			self::Submit, self::Revoke                                       => State::PendingApproval,
			self::Send, self::Approve, self::Reschedule, self::Requeue, self::Retry, self::Repost => State::Scheduled,
			self::Reject, self::Withdraw                                     => State::Draft,
			self::Unschedule                                                 => State::Approved,
			self::Claim                                                      => State::Sending,
			self::Publish, self::EditSynced                                  => State::Sent,
			self::Fail                                                       => State::Failed,
			self::Edit                                                       => State::SyncingEdit,
			self::Delete, self::DeleteAndRepost                              => State::Deleting,
			self::Deleted                                                    => State::Deleted,
			self::DeleteFailed                                               => State::DeleteFailed,
		};
	}

	/**
	 * The ability a user needs to start this transition.
	 *
	 * @since 0.2.0
	 *
	 * @return TargetAbility|null The ability, or null for transitions only jobs make.
	 */
	public function ability(): ?TargetAbility {
		return match ( $this ) {
			self::Submit          => TargetAbility::Submit,
			self::Send            => TargetAbility::Send,
			self::Approve         => TargetAbility::Approve,
			self::Reject          => TargetAbility::Reject,
			self::Withdraw        => TargetAbility::Withdraw,
			self::Unschedule      => TargetAbility::Unschedule,
			self::Reschedule      => TargetAbility::Reschedule,
			self::Retry           => TargetAbility::Retry,
			self::Edit            => TargetAbility::EditContent,
			self::Delete          => TargetAbility::Delete,
			self::DeleteAndRepost => TargetAbility::DeleteAndRepost,
			default               => null,
		};
	}

	/**
	 * The transition's number in the document's table, such as "T9a".
	 *
	 * @since 0.2.0
	 *
	 * @return string The number; both halves of T19 return "T19".
	 */
	public function number(): string {
		return match ( $this ) {
			self::Submit          => 'T2',
			self::Send            => 'T3',
			self::Approve         => 'T4',
			self::Reject          => 'T5',
			self::Withdraw        => 'T6',
			self::Unschedule      => 'T7',
			self::Reschedule      => 'T8',
			self::Claim           => 'T9',
			self::Revoke          => 'T9a',
			self::Publish         => 'T10',
			self::Requeue         => 'T11',
			self::Fail            => 'T12',
			self::Retry           => 'T13',
			self::Edit            => 'T14',
			self::EditSynced      => 'T15',
			self::Delete          => 'T16',
			self::Deleted         => 'T17',
			self::DeleteFailed    => 'T18',
			self::DeleteAndRepost => 'T19',
			self::Repost          => 'T19',
		};
	}

	/**
	 * Whether the transition may leave from a state.
	 *
	 * @since 0.2.0
	 *
	 * @param State $state The current state.
	 * @return bool True when the state is a source of this transition.
	 */
	public function leaves( State $state ): bool {
		return in_array( $state, $this->sources(), true );
	}
}
