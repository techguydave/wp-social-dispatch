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
	 * Audit retention job hook.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const PRUNE_AUDIT = 'socdis_job_prune_audit';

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
	#[\Override]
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
	#[\Override]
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
	#[\Override]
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
	#[\Override]
	public function queue_delete( int $target_id, int $actor_id, bool $repost ): void {
		as_enqueue_async_action( self::DELETE, array( $target_id, $actor_id, $repost ), self::GROUP );
	}

	/**
	 * Makes sure the daily audit pruning job is scheduled.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public static function ensure_recurring(): void {
		if ( false === as_has_scheduled_action( self::PRUNE_AUDIT, array(), self::GROUP ) ) {
			as_schedule_recurring_action( time() + HOUR_IN_SECONDS, DAY_IN_SECONDS, self::PRUNE_AUDIT, array(), self::GROUP );
		}
	}
}
