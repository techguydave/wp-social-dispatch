<?php
/**
 * Queues the per-target jobs with Action Scheduler.
 *
 * See docs/ARCHITECTURE.md, section 5. All actions use the `social-dispatch` group.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Queue;

use SocialDispatch\Workflow\JobQueue;

/**
 * JobQueue backed by Action Scheduler.
 *
 * @since 0.2.0
 */
final class ActionSchedulerQueue implements JobQueue {

	/**
	 * Action Scheduler group for every plugin action.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const GROUP = 'social-dispatch';

	/**
	 * Send job hook.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const SEND = 'socdis_job_send';

	/**
	 * Hook that follows up on a target in `sending`: polls a pending container, or notices a dead send.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const POLL = 'socdis_job_poll';

	/**
	 * Edit job hook.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const EDIT = 'socdis_job_edit';

	/**
	 * Delete job hook.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const DELETE = 'socdis_job_delete';

	/**
	 * Daily account health job hook.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const HEALTH = 'socdis_job_health';

	/**
	 * Audit retention job hook.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const PRUNE_AUDIT = 'socdis_job_prune_audit';

	/**
	 * Hook of the job that looks at a saved event's live targets.
	 *
	 * @since 2.0.0
	 * @var string
	 */
	public const EVENTS = 'socdis_job_events';

	/**
	 * Seconds between an event being saved and its targets being looked at.
	 *
	 * An events plugin may still be writing its dates when the post is saved.
	 *
	 * @since 2.0.0
	 * @var int
	 */
	public const EVENTS_DELAY = 20;

	/**
	 * Queues a look at the live targets of a saved event, once however often it is saved meanwhile.
	 *
	 * @since 2.0.0
	 *
	 * @param int $post_id  The event post.
	 * @param int $actor_id The user who saved it.
	 * @return void
	 */
	public function queue_event_check( int $post_id, int $actor_id ): void {
		$args = array( $post_id, $actor_id );
		if ( false === as_has_scheduled_action( self::EVENTS, $args, self::GROUP ) ) {
			as_schedule_single_action( time() + self::EVENTS_DELAY, self::EVENTS, $args, self::GROUP );
		}
	}

	/**
	 * Tells whether the look at a saved event's live targets is still to come.
	 *
	 * @since 2.0.0
	 *
	 * @param int $post_id  The event post.
	 * @param int $actor_id The user who saved it.
	 * @return bool True while the job that user's save queued is waiting or running.
	 */
	public static function event_check_queued( int $post_id, int $actor_id ): bool {
		return function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( self::EVENTS, array( $post_id, $actor_id ), self::GROUP );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.2.0
	 *
	 * @param int $target_id The target.
	 * @param int $actor_id  The authoriser.
	 * @param int $timestamp When to run.
	 * @return void
	 */
	public function queue_send( int $target_id, int $actor_id, int $timestamp ): void {
		as_schedule_single_action( $timestamp, self::SEND, array( $target_id, $actor_id ), self::GROUP );
	}

	/**
	 * {@inheritDoc}
	 *
	 * Send jobs carry the actor too, which the caller may not know, so pending
	 * send actions are matched on the target ID alone.
	 *
	 * @since 0.2.0
	 *
	 * @param int $target_id The target.
	 * @return void
	 */
	public function cancel_send( int $target_id ): void {
		$actions = as_get_scheduled_actions(
			array(
				'hook'     => self::SEND,
				'group'    => self::GROUP,
				'status'   => \ActionScheduler_Store::STATUS_PENDING,
				'per_page' => -1,
			),
			'ids'
		);
		$store   = \ActionScheduler::store();
		if ( ! $store instanceof \ActionScheduler_Store ) {
			return;
		}
		foreach ( $actions as $action_id ) {
			if ( ! is_int( $action_id ) && ! is_string( $action_id ) ) {
				continue;
			}
			$args = $store->fetch_action( (string) $action_id )->get_args();
			if ( is_array( $args ) && isset( $args[0] ) && is_numeric( $args[0] ) && $target_id === (int) $args[0] ) {
				$store->cancel_action( (string) $action_id );
			}
		}
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.2.0
	 *
	 * @param int $target_id The target.
	 * @param int $actor_id  The editor.
	 * @return void
	 */
	public function queue_edit( int $target_id, int $actor_id ): void {
		as_enqueue_async_action( self::EDIT, array( $target_id, $actor_id ), self::GROUP );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.2.0
	 *
	 * @param int  $target_id The target.
	 * @param int  $actor_id  The deleting user.
	 * @param bool $repost    Whether to repost after.
	 * @return void
	 */
	public function queue_delete( int $target_id, int $actor_id, bool $repost ): void {
		as_enqueue_async_action( self::DELETE, array( $target_id, $actor_id, $repost ), self::GROUP );
	}

	/**
	 * Queues another try of an edit job, after a wait.
	 *
	 * @since 0.2.0
	 *
	 * @param int $target_id The target.
	 * @param int $actor_id  The editor.
	 * @param int $timestamp When to run, as a Unix time.
	 * @return void
	 */
	public function schedule_edit( int $target_id, int $actor_id, int $timestamp ): void {
		as_schedule_single_action( $timestamp, self::EDIT, array( $target_id, $actor_id ), self::GROUP );
	}

	/**
	 * Queues another try of a delete job, after a wait.
	 *
	 * @since 0.2.0
	 *
	 * @param int  $target_id The target.
	 * @param int  $actor_id  The deleting user.
	 * @param bool $repost    Whether to repost after.
	 * @param int  $timestamp When to run, as a Unix time.
	 * @return void
	 */
	public function schedule_delete( int $target_id, int $actor_id, bool $repost, int $timestamp ): void {
		as_schedule_single_action( $timestamp, self::DELETE, array( $target_id, $actor_id, $repost ), self::GROUP );
	}

	/**
	 * Queues a follow-up check of a target that is being sent.
	 *
	 * Attempt 0 is the watchdog that notices a send job that died mid-call;
	 * attempts 1 and up poll a container the platform is still processing.
	 *
	 * @since 0.2.0
	 *
	 * @param int $target_id The target.
	 * @param int $attempt   Which check this is.
	 * @param int $timestamp When to run, as a Unix time.
	 * @return void
	 */
	public function schedule_poll( int $target_id, int $attempt, int $timestamp ): void {
		as_schedule_single_action( $timestamp, self::POLL, array( $target_id, $attempt ), self::GROUP );
	}

	/**
	 * Removes a target's pending watchdog, once its send has ended.
	 *
	 * @since 0.2.0
	 *
	 * @param int $target_id The target.
	 * @return void
	 */
	public function cancel_watchdog( int $target_id ): void {
		as_unschedule_all_actions( self::POLL, array( $target_id, 0 ), self::GROUP );
	}

	/**
	 * Makes sure the daily jobs are scheduled: audit pruning and the account health check.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public static function ensure_recurring(): void {
		if ( false === as_has_scheduled_action( self::PRUNE_AUDIT, array(), self::GROUP ) ) {
			as_schedule_recurring_action( time() + HOUR_IN_SECONDS, DAY_IN_SECONDS, self::PRUNE_AUDIT, array(), self::GROUP );
		}
		if ( false === as_has_scheduled_action( self::HEALTH, array(), self::GROUP ) ) {
			as_schedule_recurring_action( time() + 10 * MINUTE_IN_SECONDS, DAY_IN_SECONDS, self::HEALTH, array(), self::GROUP );
		}
	}
}
