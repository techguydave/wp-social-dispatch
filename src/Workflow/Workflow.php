<?php
/**
 * The only code that changes a target's state.
 *
 * Implements the per-target state machine in docs/ARCHITECTURE.md, section 3:
 * it checks the transition table, the permission for user transitions, and
 * each transition's guards, then writes the state, the audit entry and any
 * job change in one database transaction. Since 2.0.0 a caller may say which
 * content the user was shown (`seen_hash`): a send, an approval, an edit of a
 * live post and a delete-and-repost are then refused when the content is no
 * longer that (guard `content_not_as_seen`, threat 6). Since 2.2.0 it also
 * takes a draft off its item again (T20), which is the one place a target's
 * row is deleted.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Workflow;

use SocialDispatch\Permissions\Action;
use SocialDispatch\Permissions\TargetAbility;
use SocialDispatch\Targets\Target;

/**
 * Applies transitions to targets.
 *
 * @since 0.2.0
 */
final class Workflow {

	/**
	 * Seconds in the past a requested time may be and still count as "now",
	 * so that a form submitted a moment after its time is not refused.
	 *
	 * @since 0.2.0
	 * @var int
	 */
	public const PAST_GRACE = 60;

	/**
	 * Send attempts allowed in one run: the first try plus the retries at
	 * 1, 5, 15, 60 and 180 minutes (section 5).
	 *
	 * @since 0.2.0
	 * @var int
	 */
	public const MAX_ATTEMPTS = 6;

	/**
	 * Builds the workflow.
	 *
	 * @since 0.2.0
	 *
	 * @param TargetStore        $targets  Target storage.
	 * @param Authorizer         $auth     Permission checks.
	 * @param AuditSink          $audit    Audit log.
	 * @param JobQueue           $queue    Background jobs.
	 * @param ContentInspector   $content  Content validation and hashing.
	 * @param Clock              $clock    Current time.
	 * @param TransitionListener $listener Told about committed transitions.
	 * @param PlatformRecord     $platform What targets made on their platforms; since 2.2.0.
	 */
	public function __construct(
		private readonly TargetStore $targets,
		private readonly Authorizer $auth,
		private readonly AuditSink $audit,
		private readonly JobQueue $queue,
		private readonly ContentInspector $content,
		private readonly Clock $clock,
		private readonly TransitionListener $listener,
		private readonly PlatformRecord $platform,
	) {
	}

	/**
	 * T1: adds an account to an item, creating a draft target.
	 *
	 * @since 0.2.0
	 *
	 * @param int    $item_id    The WordPress item.
	 * @param int    $account_id The account.
	 * @param int    $actor_id   The creating user.
	 * @param string $actor_name The creating user's display name.
	 * @return Outcome OK with the new target; denied; or conflict when one already exists.
	 */
	public function create( int $item_id, int $account_id, int $actor_id, string $actor_name ): Outcome {
		if ( ! $this->auth->can_create( $actor_id, $account_id, $item_id ) ) {
			$this->audit->record(
				'target.create',
				'denied',
				$actor_id,
				null,
				array(
					'item_id'    => $item_id,
					'account_id' => $account_id,
				)
			);
			return Outcome::refused( Outcome::DENIED );
		}

		$id = 0;
		$ok = $this->targets->atomically(
			function () use ( $item_id, $account_id, $actor_id, $actor_name, &$id ): bool {
				$id = $this->targets->insert_draft( $item_id, $account_id, $actor_id, $actor_name );
				if ( $id <= 0 ) {
					return false;
				}
				$this->audit->record( 'target.create', 'ok', $actor_id, $this->targets->find( $id ) );
				return true;
			}
		);

		if ( ! $ok ) {
			return Outcome::refused( Outcome::CONFLICT, 'already_exists' );
		}
		return Outcome::ok( $this->targets->find( $id ) );
	}

	/**
	 * T20: takes a draft off its item again, undoing T1.
	 *
	 * The row goes, and with it the text and settings written for the
	 * account. Only a draft can go: anything further along is withdrawn
	 * first (T6), and a post that is live is deleted from its platform (T16),
	 * which keeps its row. A draft is refused while something it made is
	 * still on its platform: the send of a repeating event can fail half-way
	 * and be withdrawn, and without the row nobody could delete from here
	 * the events that were made (threat 23).
	 *
	 * @since 2.2.0
	 *
	 * @param int $target_id The target.
	 * @param int $actor_id  The acting user.
	 * @return Outcome OK with the target as it was; denied; invalid_state when it is no draft; guard_failed with `still_on_platform`; or conflict when another request changed it first.
	 */
	public function remove( int $target_id, int $actor_id ): Outcome {
		$target = $this->targets->find( $target_id );
		if ( null === $target ) {
			return Outcome::refused( Outcome::DENIED );
		}
		if ( State::Draft !== $target->state ) {
			// Say "wrong state" only to someone allowed to see the target at all.
			if ( $this->auth->can( $actor_id, TargetAbility::ViewContent, $target ) ) {
				return Outcome::refused( Outcome::INVALID_STATE );
			}
			return Outcome::refused( Outcome::DENIED );
		}
		if ( ! $this->auth->can( $actor_id, TargetAbility::Remove, $target ) ) {
			$this->audit->record( 'target.remove', 'denied', $actor_id, $target );
			return Outcome::refused( Outcome::DENIED );
		}
		if ( $this->platform->holds( $target->id ) ) {
			return Outcome::refused( Outcome::GUARD_FAILED, 'still_on_platform' );
		}

		$ok = $this->targets->atomically(
			function () use ( $target, $actor_id ): bool {
				// The claim: a draft that was sent or submitted a moment ago is no longer one, and stays.
				if ( ! $this->targets->delete_if_state( $target->id, State::Draft ) ) {
					return false;
				}
				$this->platform->forget( $target->id );
				$this->audit->record( 'target.remove', 'ok', $actor_id, $target );
				return true;
			}
		);

		if ( ! $ok ) {
			return Outcome::refused( Outcome::CONFLICT );
		}
		$this->listener->removed( $target, $actor_id );
		return Outcome::ok( $target );
	}

	/**
	 * Applies a user-started transition (T2 to T8, T13, T14, T16, T19).
	 *
	 * Arguments by transition:
	 * - send, reschedule: `scheduled_at` (Unix time; send defaults to now);
	 * - submit: `scheduled_at`, the time the author wants it sent once it is
	 *   approved (since 2.2.0; without it, as soon as it is approved);
	 * - reject: `comment` (required);
	 * - edit: `override` (the new override array);
	 * - delete_and_repost: `confirm` (must be true);
	 * - send, approve, edit, delete_and_repost: `seen_hash`, the hash of the
	 *   content the user was shown (for an edit: before the change). When
	 *   given, the transition is refused unless that is still the content
	 *   (since 2.0.0).
	 *
	 * @since 0.2.0
	 * @since 2.2.0 Submit takes `scheduled_at`.
	 *
	 * @param int                  $target_id  The target.
	 * @param Transition           $transition The transition.
	 * @param int                  $actor_id   The acting user.
	 * @param array<string, mixed> $args       Transition arguments.
	 * @return Outcome What happened.
	 */
	public function apply( int $target_id, Transition $transition, int $actor_id, array $args = array() ): Outcome {
		$ability = $transition->ability();
		$target  = $this->targets->find( $target_id );
		if ( null === $ability || null === $target ) {
			return Outcome::refused( Outcome::DENIED );
		}

		if ( ! $transition->leaves( $target->state ) ) {
			// Say "wrong state" only to someone allowed to see the target at all.
			if ( $this->auth->can( $actor_id, TargetAbility::ViewContent, $target ) ) {
				return Outcome::refused( Outcome::INVALID_STATE );
			}
			return Outcome::refused( Outcome::DENIED );
		}

		if ( ! $this->auth->can( $actor_id, $ability, $target ) ) {
			$this->audit->record( 'target.' . $transition->value, 'denied', $actor_id, $target, array( 'state' => $target->state->value ) );
			return Outcome::refused( Outcome::DENIED );
		}

		$plan = $this->plan_user_transition( $transition, $target, $actor_id, $args );
		if ( $plan instanceof Outcome ) {
			return $plan;
		}

		return $this->commit( $target, $transition, $actor_id, $plan['changes'], $plan['jobs'], $plan['context'] );
	}

	/**
	 * Changes the content of a draft or pending target, without a state change.
	 *
	 * Rule: an edit counts as an author's edit (and so blocks approval under
	 * the different-approver rule) when it is made in draft, or in pending by
	 * someone without Approve. An Approve holder's edit of a pending target is
	 * a review edit (section 4.2).
	 *
	 * @since 0.2.0
	 *
	 * @param int                  $target_id The target.
	 * @param int                  $actor_id  The editing user.
	 * @param array<string, mixed> $override  The new override.
	 * @return Outcome What happened.
	 */
	public function edit_content( int $target_id, int $actor_id, array $override ): Outcome {
		$target = $this->targets->find( $target_id );
		if ( null === $target ) {
			return Outcome::refused( Outcome::DENIED );
		}
		if ( State::Draft !== $target->state && State::PendingApproval !== $target->state ) {
			if ( $this->auth->can( $actor_id, TargetAbility::ViewContent, $target ) ) {
				return Outcome::refused( Outcome::INVALID_STATE );
			}
			return Outcome::refused( Outcome::DENIED );
		}
		if ( ! $this->auth->can( $actor_id, TargetAbility::EditContent, $target ) ) {
			$this->audit->record( 'target.edit_content', 'denied', $actor_id, $target );
			return Outcome::refused( Outcome::DENIED );
		}

		$review  = State::PendingApproval === $target->state && $this->auth->holds( $actor_id, $target->account_id, Action::Approve );
		$changes = array( 'override' => $override );
		if ( ! $review ) {
			$changes['last_draft_editor_id'] = $actor_id;
		}

		$ok = $this->targets->atomically(
			function () use ( $target, $actor_id, $changes, $review ): bool {
				if ( ! $this->targets->update_if_state( $target->id, $target->state, $changes ) ) {
					return false;
				}
				$this->audit->record( 'target.edit_content', 'ok', $actor_id, $target, array( 'review_edit' => $review ) );
				return true;
			}
		);

		return $ok ? Outcome::ok( $this->targets->find( $target_id ) ) : Outcome::refused( Outcome::CONFLICT );
	}

	/**
	 * T9 and T9a: what a send job does first.
	 *
	 * Claims the target for sending when its authoriser still holds the right
	 * and its content still matches what was authorised. Otherwise the target
	 * returns to pending approval (T9a). On an account that is no longer
	 * active it is claimed and failed at once (T9 then T12).
	 *
	 * @since 0.2.0
	 *
	 * @param int $target_id The target.
	 * @return Outcome OK with the target in `sending` (or `pending_approval`, `failed`); invalid_state when the job is stale.
	 */
	public function begin_send( int $target_id ): Outcome {
		$target = $this->targets->find( $target_id );
		if ( null === $target ) {
			return Outcome::refused( Outcome::DENIED );
		}
		if ( State::Scheduled !== $target->state ) {
			return Outcome::refused( Outcome::INVALID_STATE );
		}

		$authoriser = $target->authorized_by ?? 0;
		$right      = 'send' === $target->authorized_via ? Action::Send : Action::Approve;

		if ( ! $this->auth->account_active( $target->account_id ) ) {
			$claimed = $this->commit( $target, Transition::Claim, $authoriser, array( 'attempts' => $target->attempts + 1 ), array(), array() );
			if ( ! $claimed->is_ok() || null === $claimed->target ) {
				return $claimed;
			}
			return $this->commit( $claimed->target, Transition::Fail, 0, array( 'last_error' => 'account_not_active' ), array(), array( 'reason' => 'account_not_active' ) );
		}

		if ( $authoriser <= 0 || ! $this->auth->holds( $authoriser, $target->account_id, $right ) ) {
			return $this->revoke( $target, 'authorization_revoked' );
		}

		if ( null === $target->authorized_hash || ! hash_equals( $target->authorized_hash, $this->content->hash( $target ) ) ) {
			return $this->revoke( $target, 'content_changed' );
		}

		return $this->commit( $target, Transition::Claim, $authoriser, array( 'attempts' => $target->attempts + 1 ), array(), array() );
	}

	/**
	 * Records what a job found: T10, T11, T12, T15, T17, T18 and T19's repost.
	 *
	 * Arguments by transition:
	 * - publish: `remote_id`, `remote_url`;
	 * - requeue: `retry_at` (Unix time), `error`;
	 * - fail, delete_failed: `error`;
	 * - edit_synced: `ok` (bool), `error` when not ok;
	 * - deleted: none;
	 * - repost: `agreed_hash`, the hash of the content when the user asked
	 *   (since 2.0.0), which the new authorisation is for. Repost needs
	 *   `$actor_id` to be the user who asked.
	 *
	 * @since 0.2.0
	 *
	 * @param int                  $target_id  The target.
	 * @param Transition           $transition The transition.
	 * @param int                  $actor_id   The user the job acts for; 0 for the system.
	 * @param array<string, mixed> $args       Transition arguments.
	 * @return Outcome What happened.
	 */
	public function record( int $target_id, Transition $transition, int $actor_id, array $args = array() ): Outcome {
		$target = $this->targets->find( $target_id );
		if ( null === $target || null !== $transition->ability() || Transition::Claim === $transition || Transition::Revoke === $transition ) {
			return Outcome::refused( Outcome::DENIED );
		}
		if ( ! $transition->leaves( $target->state ) ) {
			return Outcome::refused( Outcome::INVALID_STATE );
		}

		$now     = $this->clock->now();
		$error   = self::string_arg( $args, 'error' );
		$changes = array();
		$jobs    = array();
		$context = array();

		switch ( $transition ) {
			case Transition::Publish:
				$changes = array(
					'remote_id'    => self::string_arg( $args, 'remote_id' ),
					'remote_url'   => self::string_arg( $args, 'remote_url' ),
					'remote_state' => null,
					'last_error'   => null,
					'sent_at'      => $now,
				);
				break;

			case Transition::Requeue:
				if ( $target->attempts >= self::MAX_ATTEMPTS ) {
					return Outcome::refused( Outcome::GUARD_FAILED, 'attempts_exhausted' );
				}
				$retry_at = max( $now, self::int_arg( $args, 'retry_at' ) ?? $now );
				$changes  = array( 'last_error' => $error );
				$jobs[]   = array( 'send', $target->authorized_by ?? 0, $retry_at );
				$context  = array( 'retry_at' => $retry_at );
				break;

			case Transition::Fail:
			case Transition::DeleteFailed:
				$changes = array( 'last_error' => $error );
				break;

			case Transition::EditSynced:
				$synced  = true === ( $args['ok'] ?? false );
				$changes = array(
					'remote_state' => null,
					'last_error'   => $synced ? null : $error,
				);
				if ( ! $synced ) {
					// The platform still shows the old content, so the target must too.
					$previous            = $target->remote_state['previous_override'] ?? null;
					$changes['override'] = is_array( $previous ) ? $previous : null;
				}
				$context = array( 'synced' => $synced );
				break;

			case Transition::Deleted:
				$changes = array(
					'deleted_at' => $now,
					'last_error' => null,
				);
				break;

			case Transition::Repost:
				$plan = $this->plan_repost( $target, $actor_id, $now, self::string_arg( $args, 'agreed_hash' ) );
				if ( $plan instanceof Outcome ) {
					return $plan;
				}
				$changes = $plan['changes'];
				$jobs    = $plan['jobs'];
				break;
		}

		return $this->commit( $target, $transition, $actor_id, $changes, $jobs, $context );
	}

	/**
	 * Works out the changes and jobs for a user transition, or why it is refused.
	 *
	 * @since 0.2.0
	 *
	 * @param Transition           $transition The transition.
	 * @param Target               $target     The target.
	 * @param int                  $actor_id   The acting user.
	 * @param array<string, mixed> $args       Transition arguments.
	 * @return array{changes: array<string, mixed>, jobs: list<array{0: string, 1: int, 2?: int|bool}>, context: array<string, mixed>}|Outcome The plan, or a refusal.
	 */
	private function plan_user_transition( Transition $transition, Target $target, int $actor_id, array $args ): array|Outcome {
		$now     = $this->clock->now();
		$changes = array();
		$jobs    = array();
		$context = array();

		switch ( $transition ) {
			case Transition::Submit:
				$problem = $this->content->problem( $target );
				if ( null !== $problem ) {
					return Outcome::refused( Outcome::GUARD_FAILED, 'content_invalid', $problem );
				}
				// Since 2.2.0 the author says when it should go out, as for a send (T3). The time waits with the target, and the approval schedules it (T4). Without one it goes as soon as it is approved, whatever time an earlier round left behind.
				$when = self::int_arg( $args, 'scheduled_at' );
				if ( null !== $when && $when < $now - self::PAST_GRACE ) {
					return Outcome::refused( Outcome::GUARD_FAILED, 'time_in_past' );
				}
				$changes = array(
					'rejection_comment' => null,
					'scheduled_at'      => $when,
				);
				break;

			case Transition::Send:
			case Transition::Approve:
				$problem = $this->content->problem( $target );
				if ( null !== $problem ) {
					return Outcome::refused( Outcome::GUARD_FAILED, 'content_invalid', $problem );
				}
				if ( Transition::Send === $transition ) {
					$when = self::int_arg( $args, 'scheduled_at' ) ?? $now;
					if ( $when < $now - self::PAST_GRACE ) {
						return Outcome::refused( Outcome::GUARD_FAILED, 'time_in_past' );
					}
				} else {
					$when = $target->scheduled_at ?? $now;
				}
				$hash = $this->content->hash( $target );
				// Threat 6: an authorisation is for the content its giver was shown, not for whatever the content has become since.
				if ( ! self::as_seen( $args, $hash ) ) {
					return $this->not_as_seen( $transition, $target, $actor_id );
				}
				$when    = max( $when, $now );
				$changes = array(
					'scheduled_at'    => $when,
					'authorized_by'   => $actor_id,
					'authorized_via'  => Transition::Send === $transition ? 'send' : 'approve',
					'authorized_hash' => $hash,
					'attempts'        => 0,
					'last_error'      => null,
				);
				$jobs[]  = array( 'send', $actor_id, $when );
				break;

			case Transition::Reject:
				$comment = trim( self::string_arg( $args, 'comment' ) ?? '' );
				if ( '' === $comment ) {
					return Outcome::refused( Outcome::GUARD_FAILED, 'comment_required' );
				}
				$changes = array( 'rejection_comment' => $comment );
				break;

			case Transition::Withdraw:
				$changes = self::cleared_authorisation();
				if ( State::Scheduled === $target->state ) {
					$jobs[] = array( 'cancel_send', 0 );
				}
				break;

			case Transition::Unschedule:
				$jobs[] = array( 'cancel_send', 0 );
				break;

			case Transition::Reschedule:
				$when = self::int_arg( $args, 'scheduled_at' );
				if ( null === $when || $when < $now - self::PAST_GRACE ) {
					return Outcome::refused( Outcome::GUARD_FAILED, 'time_in_past' );
				}
				$when    = max( $when, $now );
				$changes = array( 'scheduled_at' => $when );
				if ( State::Scheduled === $target->state ) {
					$jobs[] = array( 'cancel_send', 0 );
				}
				// The job re-checks the authoriser, not whoever moved the time.
				$jobs[] = array( 'send', $target->authorized_by ?? 0, $when );
				break;

			case Transition::Retry:
				if ( null === $target->authorized_hash || ! hash_equals( $target->authorized_hash, $this->content->hash( $target ) ) ) {
					return Outcome::refused( Outcome::GUARD_FAILED, 'content_changed' );
				}
				$changes = array(
					'attempts'   => 0,
					'last_error' => null,
				);
				$jobs[]  = array( 'send', $target->authorized_by ?? 0, $now );
				break;

			case Transition::Edit:
				$override = self::array_arg( $args, 'override' );
				if ( null === $override ) {
					return Outcome::refused( Outcome::GUARD_FAILED, 'content_invalid' );
				}
				// The live post gets the stored content with this change. A user who was shown other content than is stored has not seen what they are about to publish (threat 6).
				if ( ! self::as_seen( $args, $this->content->hash( $target ) ) ) {
					return $this->not_as_seen( $transition, $target, $actor_id );
				}
				$problem = $this->content->problem( $target->with_override( $override ) );
				if ( null !== $problem ) {
					return Outcome::refused( Outcome::GUARD_FAILED, 'content_invalid', $problem );
				}
				$changes = array(
					'override'     => $override,
					'remote_state' => array(
						'previous_override' => $target->override,
						// Since 2.0.1: what this edit is for, and when it was agreed. The job carries it out later, perhaps hours later on another try, and does not send what somebody else changed in between (threat 6).
						'edit'              => $this->content->snapshot( $target->with_override( $override ) ) + array( 'at' => $now ),
					),
				);
				$jobs[]  = array( 'edit', $actor_id );
				break;

			case Transition::Delete:
			case Transition::DeleteAndRepost:
				$repost = Transition::DeleteAndRepost === $transition;
				if ( $repost && true !== ( $args['confirm'] ?? false ) ) {
					return Outcome::refused( Outcome::GUARD_FAILED, 'confirmation_required' );
				}
				if ( $repost ) {
					$hash = $this->content->hash( $target );
					if ( ! self::as_seen( $args, $hash ) ) {
						return $this->not_as_seen( $transition, $target, $actor_id );
					}
					// T19 authorises the content again once the live post is gone. What the user agreed to is the content as it is now, so its hash waits with the delete and becomes the hash of that authorisation.
					$changes = array( 'remote_state' => array( 'repost_hash' => $hash ) );
				}
				$jobs[]  = array( 'delete', $actor_id, $repost );
				$context = array( 'repost' => $repost );
				break;
		}

		return array(
			'changes' => $changes,
			'jobs'    => $jobs,
			'context' => $context,
		);
	}

	/**
	 * Works out T19's second half: a new authorisation after the delete.
	 *
	 * @since 0.2.0
	 *
	 * @param Target      $target   The deleted target.
	 * @param int         $actor_id The user who asked to delete and repost.
	 * @param int         $now      Current time.
	 * @param string|null $agreed   The hash of the content when the user asked (since 2.0.0); null for a delete queued by an older version.
	 * @return array{changes: array<string, mixed>, jobs: list<array{0: string, 1: int, 2?: int|bool}>}|Outcome The plan, or a refusal.
	 */
	private function plan_repost( Target $target, int $actor_id, int $now, ?string $agreed = null ): array|Outcome {
		$send = $this->auth->holds( $actor_id, $target->account_id, Action::Send );
		// Through Approve alone the repost is an approval, which the different-approver rule keeps from the author of the content (threat 5). The request was checked for it. It is asked again here because the delete ran in the background, and the Send that let an author through may be gone by now (threat 7).
		$approve = $send || ( $this->auth->holds( $actor_id, $target->account_id, Action::Approve ) && ! $this->auth->blocked_as_approver( $actor_id, $target ) );
		if ( $actor_id <= 0 || ! $approve ) {
			$this->audit->record( 'target.repost', 'denied', $actor_id, $target );
			return Outcome::refused( Outcome::DENIED );
		}
		$problem = $this->content->problem( $target );
		if ( null !== $problem ) {
			return Outcome::refused( Outcome::GUARD_FAILED, 'content_invalid', $problem );
		}
		return array(
			'changes' => array(
				'scheduled_at'    => $now,
				'authorized_by'   => $actor_id,
				'authorized_via'  => $send ? 'send' : 'approve',
				// The delete ran in the background. The authorisation is for the content the user agreed to post again: when it changed meanwhile, the send job finds the difference and sends the target back for approval (T9a, threat 6).
				'authorized_hash' => $agreed ?? $this->content->hash( $target ),
				'attempts'        => 0,
				'remote_id'       => null,
				'remote_url'      => null,
				'last_error'      => null,
			),
			'jobs'    => array( array( 'send', $actor_id, $now ) ),
		);
	}

	/**
	 * T9a: returns a scheduled target to pending approval.
	 *
	 * @since 0.2.0
	 *
	 * @param Target $target The scheduled target.
	 * @param string $reason Why: "authorization_revoked" or "content_changed".
	 * @return Outcome What happened.
	 */
	private function revoke( Target $target, string $reason ): Outcome {
		return $this->commit( $target, Transition::Revoke, 0, self::cleared_authorisation(), array(), array( 'reason' => $reason ) );
	}

	/**
	 * Writes a transition: conditional state update, audit entry and jobs, in one transaction.
	 *
	 * @since 0.2.0
	 *
	 * @param Target                                       $target     The target as read.
	 * @param Transition                                   $transition The transition.
	 * @param int                                          $actor_id   Acting user; 0 for the system.
	 * @param array<string, mixed>                         $changes    Column changes besides the state.
	 * @param list<array{0: string, 1: int, 2?: int|bool}> $jobs       Jobs to queue or cancel.
	 * @param array<string, mixed>                         $context    Extra audit details.
	 * @return Outcome OK, or conflict when another worker changed the target first.
	 */
	private function commit( Target $target, Transition $transition, int $actor_id, array $changes, array $jobs, array $context ): Outcome {
		$changes['state'] = $transition->to();

		$ok = $this->targets->atomically(
			function () use ( $target, $transition, $actor_id, $changes, $jobs, $context ): bool {
				if ( ! $this->targets->update_if_state( $target->id, $target->state, $changes ) ) {
					return false;
				}
				foreach ( $jobs as $job ) {
					$this->run_job_change( $target->id, $job );
				}
				$context['from'] = $target->state->value;
				$context['to']   = $transition->to()->value;
				$this->audit->record( 'target.' . $transition->value, 'ok', $actor_id, $target, $context );
				return true;
			}
		);

		if ( ! $ok ) {
			return Outcome::refused( Outcome::CONFLICT );
		}

		$after = $this->targets->find( $target->id );
		if ( null !== $after ) {
			$this->listener->transitioned( $target, $after, $transition, $actor_id );
		}
		return Outcome::ok( $after );
	}

	/**
	 * Queues or cancels one job.
	 *
	 * @since 0.2.0
	 *
	 * @param int                                    $target_id The target.
	 * @param array{0: string, 1: int, 2?: int|bool} $job       Kind, actor and, for send, the time or, for delete, the repost flag.
	 * @return void
	 */
	private function run_job_change( int $target_id, array $job ): void {
		$extra = $job[2] ?? null;
		switch ( $job[0] ) {
			case 'send':
				$this->queue->queue_send( $target_id, $job[1], is_int( $extra ) ? $extra : $this->clock->now() );
				break;
			case 'cancel_send':
				$this->queue->cancel_send( $target_id );
				break;
			case 'edit':
				$this->queue->queue_edit( $target_id, $job[1] );
				break;
			case 'delete':
				$this->queue->queue_delete( $target_id, $job[1], true === $extra );
				break;
		}
	}

	/**
	 * The column values that clear an authorisation.
	 *
	 * @since 0.2.0
	 *
	 * @return array<string, mixed> The changes.
	 */
	private static function cleared_authorisation(): array {
		return array(
			'authorized_by'   => null,
			'authorized_via'  => null,
			'authorized_hash' => null,
			'attempts'        => 0,
		);
	}

	/**
	 * Tells whether the content is still what the acting user was shown.
	 *
	 * A caller that names no hash is taken at its word, as before 2.0.0: the
	 * screens always name one, and a script that does not has seen nothing
	 * it could be held to.
	 *
	 * @since 2.0.0
	 *
	 * @param array<string, mixed> $args The transition's arguments; `seen_hash` is the hash of the content the user was shown.
	 * @param string               $hash The hash of the content as it is now.
	 * @return bool False only when a hash was named and it is not the content's.
	 */
	private static function as_seen( array $args, string $hash ): bool {
		$seen = self::string_arg( $args, 'seen_hash' );
		return null === $seen || hash_equals( $hash, $seen );
	}

	/**
	 * Refuses a transition because the content is not what the acting user was shown.
	 *
	 * The refusal is audited: it is what an attempt to slip a change past an
	 * approver looks like (threat 6), though it also happens when two people
	 * simply work on the same post at once.
	 *
	 * @since 2.0.0
	 *
	 * @param Transition $transition The transition that was asked for.
	 * @param Target     $target     The target as read.
	 * @param int        $actor_id   The acting user.
	 * @return Outcome The refusal, with the reason `content_not_as_seen`.
	 */
	private function not_as_seen( Transition $transition, Target $target, int $actor_id ): Outcome {
		$this->audit->record(
			'target.' . $transition->value,
			'denied',
			$actor_id,
			$target,
			array(
				'state'  => $target->state->value,
				'reason' => 'content_not_as_seen',
			)
		);
		return Outcome::refused( Outcome::GUARD_FAILED, 'content_not_as_seen' );
	}

	/**
	 * Reads a string argument.
	 *
	 * @since 0.2.0
	 *
	 * @param array<string, mixed> $args The arguments.
	 * @param string               $name The argument name.
	 * @return string|null The value, or null when missing or not a string.
	 */
	private static function string_arg( array $args, string $name ): ?string {
		$value = $args[ $name ] ?? null;
		return is_string( $value ) ? $value : null;
	}

	/**
	 * Reads an array argument with string keys.
	 *
	 * @since 0.2.0
	 *
	 * @param array<string, mixed> $args The arguments.
	 * @param string               $name The argument name.
	 * @return array<string, mixed>|null The value, or null when missing or not an array.
	 */
	private static function array_arg( array $args, string $name ): ?array {
		$value = $args[ $name ] ?? null;
		if ( ! is_array( $value ) ) {
			return null;
		}
		$clean = array();
		foreach ( $value as $key => $item ) {
			$clean[ (string) $key ] = $item;
		}
		return $clean;
	}

	/**
	 * Reads an integer argument.
	 *
	 * @since 0.2.0
	 *
	 * @param array<string, mixed> $args The arguments.
	 * @param string               $name The argument name.
	 * @return int|null The value, or null when missing or not an integer.
	 */
	private static function int_arg( array $args, string $name ): ?int {
		$value = $args[ $name ] ?? null;
		return is_int( $value ) ? $value : null;
	}
}
