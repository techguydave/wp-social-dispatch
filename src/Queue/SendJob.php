<?php
/**
 * The send and poll job handlers.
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
use SocialDispatch\Adapters\PublishResult;
use SocialDispatch\Adapters\Registry;
use SocialDispatch\Crypto\Scrubber;
use SocialDispatch\Events\EventSync;
use SocialDispatch\Health\AccountMonitor;
use SocialDispatch\Targets\ItemState;
use SocialDispatch\Targets\Target;
use SocialDispatch\Workflow\Clock;
use SocialDispatch\Workflow\State;
use SocialDispatch\Workflow\TargetStore;
use SocialDispatch\Workflow\Transition;
use SocialDispatch\Workflow\Workflow;

/**
 * Publishes a scheduled target (docs/ARCHITECTURE.md, section 5; T9 to T12).
 *
 * The Workflow decides whether a target may be sent and records every state
 * change; this class only talks to the adapter in between. It never trusts
 * its arguments beyond the target ID: who authorised the send is read from
 * the target row and re-checked by Workflow::begin_send() (threat 7).
 *
 * @since 0.2.0
 */
final class SendJob {

	/**
	 * Most polls of a pending container, as Meta recommends.
	 *
	 * @since 0.2.0
	 * @var int
	 */
	public const POLL_LIMIT = 5;

	/**
	 * Seconds between polls after the first.
	 *
	 * @since 0.2.0
	 * @var int
	 */
	public const POLL_INTERVAL = 60;

	/**
	 * Seconds after which a send that never reported back is given up on.
	 *
	 * Far longer than any request timeout, so a send still marked "request
	 * sent" by then died mid-call.
	 *
	 * @since 0.2.0
	 * @var int
	 */
	public const WATCHDOG_DELAY = 900;

	/**
	 * Builds the handler.
	 *
	 * @since 0.2.0
	 *
	 * @param Workflow             $workflow The state machine.
	 * @param TargetStore          $targets  Target storage.
	 * @param AccountRepository    $accounts Account storage.
	 * @param Registry             $registry The adapters.
	 * @param ContentBuilder       $builder  Resolves a target's content.
	 * @param ActionSchedulerQueue $queue    Schedules polls.
	 * @param AccountMonitor       $monitor  Account health.
	 * @param Clock                $clock    Time source.
	 * @param EventSync|null       $events   Makes the events of an event target, one per date; since 2.0.0.
	 */
	public function __construct(
		private readonly Workflow $workflow,
		private readonly TargetStore $targets,
		private readonly AccountRepository $accounts,
		private readonly Registry $registry,
		private readonly ContentBuilder $builder,
		private readonly ActionSchedulerQueue $queue,
		private readonly AccountMonitor $monitor,
		private readonly Clock $clock,
		private readonly ?EventSync $events = null,
	) {
	}

	/**
	 * Runs a send job.
	 *
	 * @since 0.2.0
	 *
	 * @param mixed $target_id The target ID, as Action Scheduler stored it.
	 * @return void
	 */
	public function send( $target_id ): void {
		$target_id = is_numeric( $target_id ) ? (int) $target_id : 0;

		// T9: claims the row, or sends the target back for approval (T9a), or fails it on an inactive account.
		$claimed = $this->workflow->begin_send( $target_id );
		$target  = $claimed->target;
		if ( ! $claimed->is_ok() || null === $target || State::Sending !== $target->state ) {
			return;
		}

		// Threat 23: nothing is published from a post that has since been trashed or deleted. Restoring the post and retrying sends it.
		$gone = ItemState::problem( $target->item_id );
		if ( null !== $gone ) {
			$this->fail( $target, $gone );
			return;
		}

		$ready = $this->prepare( $target );
		if ( null === $ready ) {
			return;
		}
		list( $adapter, $connection ) = $ready;

		$content  = $this->builder->build( $target, $adapter->capabilities() );
		$problems = $adapter->validate( $content );
		if ( array() !== $problems ) {
			$this->fail( $target, implode( ' ', $problems ) );
			return;
		}

		// Section 5, idempotency: written before the call, so a job that dies mid-call leaves a trace the watchdog can act on.
		$this->targets->update_if_state( $target->id, State::Sending, array( 'remote_state' => array( 'request_sent' => $this->clock->now() ) ) );
		$this->queue->schedule_poll( $target->id, 0, $this->clock->now() + self::WATCHDOG_DELAY );

		// An event target makes one event per date; which dates still need making is EventSync's to say.
		$result = null !== $content->event && null !== $this->events
			? $this->events->publish( $adapter, $target, $content, $connection )
			: $adapter->publish( $content, $connection );
		$this->finish( $target, $result, 0 );
	}

	/**
	 * Runs a poll job: follows up on a target that is still `sending`.
	 *
	 * @since 0.2.0
	 *
	 * @param mixed $target_id The target ID, as Action Scheduler stored it.
	 * @param mixed $attempt   0 for the watchdog; otherwise which poll of a pending container this is.
	 * @return void
	 */
	public function poll( $target_id, $attempt = 1 ): void {
		$target  = $this->targets->find( is_numeric( $target_id ) ? (int) $target_id : 0 );
		$attempt = is_numeric( $attempt ) ? (int) $attempt : 1;
		if ( null === $target || State::Sending !== $target->state ) {
			return;
		}
		$state   = $target->remote_state ?? array();
		$pending = true === ( $state['pending'] ?? false );

		if ( $attempt <= 0 ) {
			$sent = $state['request_sent'] ?? null;
			// A marker with no result this long after the call means the job died. The post may exist, so it is not sent again.
			if ( ! $pending && is_int( $sent ) && $this->clock->now() - $sent >= self::WATCHDOG_DELAY - 60 ) {
				$this->fail( $target, __( 'The send was interrupted and this post may have been published. Check the platform before retrying.', 'social-dispatch' ) );
			}
			return;
		}
		if ( ! $pending ) {
			return;
		}

		$ready = $this->prepare( $target );
		if ( null === $ready ) {
			return;
		}
		list( $adapter, $connection ) = $ready;
		$this->finish( $target, $adapter->poll_status( $target, $connection ), $attempt );
	}

	/**
	 * Finds the adapter and credentials for a target, failing the target when either is missing.
	 *
	 * @since 0.2.0
	 *
	 * @param Target $target The target, in `sending`.
	 * @return array{0: Adapter, 1: Connection}|null Both, or null when the target was failed.
	 */
	private function prepare( Target $target ): ?array {
		$account = $this->accounts->find( $target->account_id );
		$adapter = null === $account ? null : $this->registry->get( $account->platform );
		if ( null === $adapter ) {
			$this->fail( $target, __( 'This account\'s platform is not available on this site.', 'social-dispatch' ) );
			return null;
		}
		$connection = $this->accounts->connection( $target->account_id );
		if ( null === $connection ) {
			$this->needs_reconnect( $target, __( 'The stored credentials of this account cannot be read. Reconnect the account.', 'social-dispatch' ) );
			return null;
		}
		return array( $adapter, $connection );
	}

	/**
	 * Records what the adapter reported.
	 *
	 * @since 0.2.0
	 *
	 * @param Target        $target  The target, in `sending`.
	 * @param PublishResult $result  The adapter's result.
	 * @param int           $attempt 0 after publish(); otherwise which poll this was.
	 * @return void
	 */
	private function finish( Target $target, PublishResult $result, int $attempt ): void {
		$failure = $result->failure;
		// A poll that could not reach the platform says nothing about the container, so it is simply polled again.
		$again = $result->is_pending() || ( $attempt > 0 && null !== $failure && Failure::RETRYABLE === $failure->kind );

		if ( $result->is_done() ) {
			$this->queue->cancel_watchdog( $target->id );
			// T10.
			$this->workflow->record(
				$target->id,
				Transition::Publish,
				0,
				array(
					'remote_id'  => $result->remote_id,
					'remote_url' => esc_url_raw( $result->remote_url, array( 'https' ) ),
				)
			);
			return;
		}

		if ( $again && $attempt >= self::POLL_LIMIT ) {
			$this->fail( $target, __( 'The platform was still processing this post after five checks. It may yet appear; check the platform before retrying.', 'social-dispatch' ) );
			return;
		}
		if ( $again ) {
			$state = $result->is_pending() ? $result->remote_state : ( $target->remote_state ?? array() );
			$delay = $result->is_pending() ? $result->delay : self::POLL_INTERVAL;
			$this->targets->update_if_state( $target->id, State::Sending, array( 'remote_state' => array( 'pending' => true ) + $state ) );
			$this->queue->cancel_watchdog( $target->id );
			$this->queue->schedule_poll( $target->id, $attempt + 1, $this->clock->now() + ( $attempt > 0 ? max( $delay, self::POLL_INTERVAL ) : $delay ) );
			return;
		}
		if ( null === $failure ) {
			return;
		}

		$message = Scrubber::shared()->scrub( $failure->message );
		if ( Failure::AUTH === $failure->kind ) {
			$this->needs_reconnect( $target, $message );
			return;
		}
		if ( Failure::RETRYABLE === $failure->kind ) {
			$this->queue->cancel_watchdog( $target->id );
			$this->targets->update_if_state( $target->id, State::Sending, array( 'remote_state' => null ) );
			// T11; refused once the attempts are used up, and then the target fails below.
			$requeued = $this->workflow->record(
				$target->id,
				Transition::Requeue,
				0,
				array(
					'error'    => $message,
					'retry_at' => $this->clock->now() + Backoff::delay( $target->attempts, wp_rand( 0, 1000 ) / 1000, $failure->retry_after ),
				)
			);
			if ( $requeued->is_ok() ) {
				return;
			}
		}
		$this->fail( $target, $message );
	}

	/**
	 * Fails a target because its account's credentials no longer work.
	 *
	 * @since 0.2.0
	 *
	 * @param Target $target  The target, in `sending`.
	 * @param string $message User-safe reason.
	 * @return void
	 */
	private function needs_reconnect( Target $target, string $message ): void {
		$this->monitor->needs_reconnect( $target->account_id, $message, $target );
		$this->fail( $target, $message );
	}

	/**
	 * T12: fails a target.
	 *
	 * @since 0.2.0
	 *
	 * @param Target $target  The target, in `sending`.
	 * @param string $message User-safe reason.
	 * @return void
	 */
	private function fail( Target $target, string $message ): void {
		$this->queue->cancel_watchdog( $target->id );
		$this->targets->update_if_state( $target->id, State::Sending, array( 'remote_state' => null ) );
		$this->workflow->record( $target->id, Transition::Fail, 0, array( 'error' => Scrubber::shared()->scrub( $message ) ) );
	}
}
