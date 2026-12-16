<?php
/**
 * The edit and delete job handlers.
 *
 * See docs/ARCHITECTURE.md, section 5: T14 to T19. They call the platform
 * outside any database transaction and hand the result to the Workflow. A
 * delete whose actor has lost the Delete right ends in `delete_failed`; a
 * repost (T19) authorises the content its actor agreed to when asking
 * (`remote_state.repost_hash`, since 2.0.0), so content changed in between is
 * sent back for approval by the send job instead of going out.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Queue;

use SocialDispatch\Accounts\AccountRepository;
use SocialDispatch\Adapters\Adapter;
use SocialDispatch\Adapters\Connection;
use SocialDispatch\Adapters\ContentBuilder;
use SocialDispatch\Adapters\Failure;
use SocialDispatch\Adapters\Registry;
use SocialDispatch\Adapters\Result;
use SocialDispatch\Audit\AuditLog;
use SocialDispatch\Crypto\Scrubber;
use SocialDispatch\Events\EventSync;
use SocialDispatch\Health\AccountMonitor;
use SocialDispatch\Permissions\Action;
use SocialDispatch\Targets\Target;
use SocialDispatch\Targets\TargetRepository;
use SocialDispatch\Workflow\Authorizer;
use SocialDispatch\Workflow\Clock;
use SocialDispatch\Workflow\State;
use SocialDispatch\Workflow\Transition;
use SocialDispatch\Workflow\Workflow;

/**
 * Carries an edit or a delete of a live post to its platform
 * (docs/ARCHITECTURE.md, section 5; T15, T17, T18 and the second half of T19).
 *
 * The Workflow put the target in `syncing_edit` or `deleting` and records how
 * it ends; this class only talks to the adapter in between. Before it does, it
 * checks again that the user who asked still holds the right (threat 7). Both
 * calls are safe to repeat: an edit sends the same text again, and a post that
 * is already gone counts as deleted.
 *
 * @since 0.2.0
 */
final class SyncJob {

	/**
	 * Tries of one edit or delete: the first and three retries, at about 1, 5 and 15 minutes.
	 *
	 * Fewer than a send gets, because the target is locked while it waits.
	 *
	 * @since 0.2.0
	 * @var int
	 */
	public const MAX_ATTEMPTS = 4;

	/**
	 * Longest wait, in seconds, a platform may ask for before the job gives up instead.
	 *
	 * A used-up daily quota can ask for most of a day. The target is better
	 * off unlocked, with the reason shown, than `deleting` until tomorrow.
	 *
	 * @since 0.2.0
	 * @var int
	 */
	public const MAX_WAIT = 3600;

	/**
	 * Seconds after which an edit or delete that never reported back is released.
	 *
	 * Longer than every retry of one job put together.
	 *
	 * @since 0.2.0
	 * @var int
	 */
	public const STUCK_AFTER = 7200;

	/**
	 * Builds the handler.
	 *
	 * @since 0.2.0
	 *
	 * @param Workflow             $workflow The state machine.
	 * @param TargetRepository     $targets  Target storage.
	 * @param AccountRepository    $accounts Account storage.
	 * @param Registry             $registry The adapters.
	 * @param ContentBuilder       $builder  Resolves a target's content.
	 * @param ActionSchedulerQueue $queue    Schedules retries.
	 * @param Authorizer           $auth     Permission checks.
	 * @param AccountMonitor       $monitor  Account health.
	 * @param AuditLog             $audit    The audit log.
	 * @param Clock                $clock    Time source.
	 * @param EventSync|null       $events   Changes and removes the events of an event target, one per date; since 2.0.0.
	 */
	public function __construct(
		private readonly Workflow $workflow,
		private readonly TargetRepository $targets,
		private readonly AccountRepository $accounts,
		private readonly Registry $registry,
		private readonly ContentBuilder $builder,
		private readonly ActionSchedulerQueue $queue,
		private readonly Authorizer $auth,
		private readonly AccountMonitor $monitor,
		private readonly AuditLog $audit,
		private readonly Clock $clock,
		private readonly ?EventSync $events = null,
	) {
	}

	/**
	 * Runs an edit job: pushes the target's new content to the live post (T15).
	 *
	 * @since 0.2.0
	 * @since 2.0.1 Sends nothing when the content is no longer what the edit was agreed for.
	 *
	 * @param mixed $target_id The target ID, as Action Scheduler stored it.
	 * @param mixed $actor_id  The user who saved the edit.
	 * @return void
	 */
	public function edit( $target_id, $actor_id = 0 ): void {
		$target   = $this->targets->find( is_numeric( $target_id ) ? (int) $target_id : 0 );
		$actor_id = is_numeric( $actor_id ) ? (int) $actor_id : 0;
		// A stale or repeated job finds the target in another state and has nothing to do.
		if ( null === $target || State::SyncingEdit !== $target->state ) {
			return;
		}

		// Asked before the right: on an account that is not connected nobody holds one, and "you may no longer manage posts" would be the wrong thing to tell the user and to write in the audit log.
		if ( ! $this->auth->account_active( $target->account_id ) ) {
			$this->end_edit( $target, $actor_id, self::not_connected() );
			return;
		}

		if ( ! $this->auth->holds( $actor_id, $target->account_id, Action::Manage ) ) {
			$this->audit->record( 'target.edit', 'denied', $actor_id, $target, array( 'reason' => 'right_revoked' ) );
			$this->end_edit( $target, $actor_id, __( 'The change was not applied: the person who made it may no longer manage posts on this account.', 'social-dispatch' ) );
			return;
		}

		// Since 2.0.1 (threat 6): the edit is for the content its giver agreed to (T14). This job may run long after, on another try hours on, and what somebody else changed meanwhile is not theirs to send.
		$now = $this->clock->now();
		if ( ! $this->builder->edit_stands( $target, $now ) || ( null !== $this->events && $this->events->date_returned( $target, $now ) ) ) {
			$this->audit->record( 'target.edit', 'denied', $actor_id, $target, array( 'reason' => 'content_changed' ) );
			$this->end_edit( $target, $actor_id, __( 'The change was not applied: the content changed after the change was made. Look at it again, then make your change once more.', 'social-dispatch' ) );
			return;
		}

		$ready = $this->prepare( $target );
		if ( is_string( $ready ) ) {
			$this->end_edit( $target, $actor_id, $ready );
			return;
		}
		list( $adapter, $connection ) = $ready;

		$content  = $this->builder->build( $target, $adapter->capabilities() );
		$problems = $adapter->validate( $content );
		if ( array() !== $problems ) {
			$this->end_edit( $target, $actor_id, implode( ' ', $problems ) );
			return;
		}

		// An event target has one event per date; EventSync works out which of them changed.
		$failure = null !== $content->event && null !== $this->events
			? $this->events->edit( $adapter, $target, $content, $connection, $actor_id )->failure
			: $adapter->edit( $target, $content, $connection )->failure;
		if ( null === $failure ) {
			$this->end_edit( $target, $actor_id, null );
			return;
		}

		$wait = $this->retry_wait( $target, $failure );
		if ( null !== $wait ) {
			$this->queue->schedule_edit( $target->id, $actor_id, $this->clock->now() + $wait );
			return;
		}
		$this->end_edit( $target, $actor_id, $this->explain( $target, $failure ) );
	}

	/**
	 * Runs a delete job: removes the live post (T17 or T18) and, when asked, sends it again (T19).
	 *
	 * @since 0.2.0
	 *
	 * @param mixed $target_id The target ID, as Action Scheduler stored it.
	 * @param mixed $actor_id  The user who asked for the delete.
	 * @param mixed $repost    Whether to publish the target again once the post is gone.
	 * @return void
	 */
	public function delete( $target_id, $actor_id = 0, $repost = false ): void {
		$target   = $this->targets->find( is_numeric( $target_id ) ? (int) $target_id : 0 );
		$actor_id = is_numeric( $actor_id ) ? (int) $actor_id : 0;
		$repost   = true === $repost || 1 === $repost || '1' === $repost;
		if ( null === $target || State::Deleting !== $target->state ) {
			return;
		}

		// As for an edit: an account that is not connected is not a right its user lost.
		if ( ! $this->auth->account_active( $target->account_id ) ) {
			$this->fail_delete( $target, $actor_id, self::not_connected() );
			return;
		}

		if ( ! $this->auth->holds( $actor_id, $target->account_id, Action::Delete ) ) {
			$this->audit->record( 'target.delete', 'denied', $actor_id, $target, array( 'reason' => 'right_revoked' ) );
			$this->fail_delete( $target, $actor_id, __( 'The post was not deleted: the person who asked may no longer delete posts on this account.', 'social-dispatch' ) );
			return;
		}

		$ready = $this->prepare( $target );
		if ( is_string( $ready ) ) {
			$this->fail_delete( $target, $actor_id, $ready );
			return;
		}
		list( $adapter, $connection ) = $ready;

		$failure = $this->delete_remote( $adapter, $target, $connection )->failure;
		if ( null !== $failure ) {
			$wait = $this->retry_wait( $target, $failure );
			if ( null !== $wait ) {
				$this->queue->schedule_delete( $target->id, $actor_id, $repost, $this->clock->now() + $wait );
				return;
			}
			$this->fail_delete( $target, $actor_id, $this->explain( $target, $failure ) );
			return;
		}

		$this->targets->update_if_state( $target->id, State::Deleting, array( 'remote_state' => null ) );
		// T17.
		$deleted = $this->workflow->record( $target->id, Transition::Deleted, $actor_id );
		$quota   = $connection->account->health['quota'] ?? null;
		if ( is_array( $quota ) && isset( $quota['deletes_total'] ) ) {
			// The delete just used one of the day's allowance, and the next delete button should say so.
			$this->monitor->check( $target->account_id );
		}
		if ( ! $repost || ! $deleted->is_ok() ) {
			return;
		}

		// T19, second half: the Workflow checks that the actor may still send or approve and that the content is still valid, and authorises the content the actor agreed to when asking.
		$agreed   = $target->remote_state['repost_hash'] ?? null;
		$reposted = $this->workflow->record( $target->id, Transition::Repost, $actor_id, is_string( $agreed ) ? array( 'agreed_hash' => $agreed ) : array() );
		if ( ! $reposted->is_ok() ) {
			$this->audit->record( 'target.repost', 'error', $actor_id, $target, array( 'reason' => $reposted->reason ?? $reposted->status ) );
			$this->targets->update_if_state( $target->id, State::Deleted, array( 'last_error' => __( 'The post was deleted but could not be sent again: you may no longer send or approve on this account, or its content is no longer valid.', 'social-dispatch' ) ) );
		}
	}

	/**
	 * Releases targets whose edit or delete job never reported back.
	 *
	 * A job can die mid-call, or its queue entry can be lost. The target
	 * would then stay locked for good, so the daily job ends such an edit as
	 * failed and such a delete as `delete_failed`, both of which can be tried again.
	 *
	 * @since 0.2.0
	 *
	 * @return int How many targets were released.
	 */
	public function release_stuck(): int {
		$before   = $this->clock->now() - self::STUCK_AFTER;
		$released = 0;
		foreach ( $this->targets->stale( State::SyncingEdit, $before ) as $target ) {
			$this->end_edit( $target, 0, __( 'The change did not finish. The live post may or may not show it; check the platform and save the change again if needed.', 'social-dispatch' ) );
			++$released;
		}
		foreach ( $this->targets->stale( State::Deleting, $before ) as $target ) {
			$this->fail_delete( $target, 0, __( 'The delete did not finish. Check the platform, then try again.', 'social-dispatch' ) );
			++$released;
		}
		return $released;
	}

	/**
	 * Asks the adapter to delete, unless the target has nothing live to delete.
	 *
	 * @since 0.2.0
	 *
	 * @param Adapter    $adapter    The adapter.
	 * @param Target     $target     The target.
	 * @param Connection $connection The account.
	 * @return Result The outcome.
	 */
	private function delete_remote( Adapter $adapter, Target $target, Connection $connection ): Result {
		// Told by what was made, not by what the item is now: the events must go even if the WordPress event no longer exists.
		if ( null !== $this->events && $this->events->tracks( $target->id ) ) {
			return $this->events->delete( $adapter, $target, $connection );
		}
		if ( null === $target->remote_id || '' === $target->remote_id ) {
			return Result::failed( Failure::permanent( __( 'This target has no record of a live post to delete.', 'social-dispatch' ) ) );
		}
		return $adapter->delete( $target, $connection );
	}

	/**
	 * What a job stores when its account is no longer connected.
	 *
	 * @since 2.0.0
	 *
	 * @return string The reason, in user-safe words.
	 */
	private static function not_connected(): string {
		return __( 'This account is not connected. Reconnect it and try again.', 'social-dispatch' );
	}

	/**
	 * Finds the adapter and credentials for a target whose account is connected.
	 *
	 * @since 0.2.0
	 * @since 2.0.0 The callers check that the account is connected before they ask about rights, so this no longer does.
	 *
	 * @param Target $target The target.
	 * @return array{0: Adapter, 1: Connection}|string Both, or why the job cannot run, in user-safe words.
	 */
	private function prepare( Target $target ): array|string {
		$account = $this->accounts->find( $target->account_id );
		$adapter = null === $account ? null : $this->registry->get( $account->platform );
		if ( null === $adapter ) {
			return __( 'This account\'s platform is not available on this site.', 'social-dispatch' );
		}
		$connection = $this->accounts->connection( $target->account_id );
		if ( null === $connection ) {
			$message = __( 'The stored credentials of this account cannot be read. Reconnect the account.', 'social-dispatch' );
			$this->monitor->needs_reconnect( $target->account_id, $message, $target );
			return $message;
		}
		return array( $adapter, $connection );
	}

	/**
	 * Decides whether a failed call is tried again, and counts the try.
	 *
	 * @since 0.2.0
	 *
	 * @param Target  $target  The target, in `syncing_edit` or `deleting`.
	 * @param Failure $failure Why the call failed.
	 * @return int|null Seconds to wait before the next try; null to give up.
	 */
	private function retry_wait( Target $target, Failure $failure ): ?int {
		$state    = $target->remote_state ?? array();
		$attempts = 1 + ( is_int( $state['attempts'] ?? null ) ? $state['attempts'] : 0 );
		if ( Failure::RETRYABLE !== $failure->kind || $attempts >= self::MAX_ATTEMPTS || ( $failure->retry_after ?? 0 ) > self::MAX_WAIT ) {
			return null;
		}
		// Kept beside what the Workflow stored there (an edit's previous content), which the last attempt still needs.
		if ( ! $this->targets->update_if_state( $target->id, $target->state, array( 'remote_state' => array( 'attempts' => $attempts ) + $state ) ) ) {
			return null;
		}
		return Backoff::delay( $attempts, wp_rand( 0, 1000 ) / 1000, $failure->retry_after );
	}

	/**
	 * Turns a final failure into the message stored on the target, and flags the account when its credentials were refused.
	 *
	 * @since 0.2.0
	 *
	 * @param Target  $target  The target.
	 * @param Failure $failure Why the call failed.
	 * @return string User-safe reason.
	 */
	private function explain( Target $target, Failure $failure ): string {
		$message = Scrubber::shared()->scrub( $failure->message );
		if ( Failure::AUTH === $failure->kind ) {
			$this->monitor->needs_reconnect( $target->account_id, $message, $target );
		}
		return $message;
	}

	/**
	 * T15: ends an edit. On failure the Workflow puts the earlier content back.
	 *
	 * @since 0.2.0
	 *
	 * @param Target      $target   The target, in `syncing_edit`.
	 * @param int         $actor_id The user who saved the edit; 0 for the system.
	 * @param string|null $error    Why the edit failed; null when the platform took it.
	 * @return void
	 */
	private function end_edit( Target $target, int $actor_id, ?string $error ): void {
		$this->workflow->record(
			$target->id,
			Transition::EditSynced,
			$actor_id,
			null === $error ? array( 'ok' => true ) : array(
				'ok'    => false,
				'error' => Scrubber::shared()->scrub( $error ),
			)
		);
	}

	/**
	 * T18: ends a delete as failed.
	 *
	 * @since 0.2.0
	 *
	 * @param Target $target   The target, in `deleting`.
	 * @param int    $actor_id The user who asked; 0 for the system.
	 * @param string $error    User-safe reason.
	 * @return void
	 */
	private function fail_delete( Target $target, int $actor_id, string $error ): void {
		$this->targets->update_if_state( $target->id, State::Deleting, array( 'remote_state' => null ) );
		$this->workflow->record( $target->id, Transition::DeleteFailed, $actor_id, array( 'error' => Scrubber::shared()->scrub( $error ) ) );
	}
}
