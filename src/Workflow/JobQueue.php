<?php
/**
 * Background jobs, as the Workflow queues them.
 *
 * Part of the per-target state machine (docs/ARCHITECTURE.md, section 3).
 * Workflow depends on this interface, not on WordPress, so that its rules can
 * be unit- and mutation-tested.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Workflow;

/**
 * Queues and cancels the per-target jobs listed in section 5.
 *
 * @since 0.2.0
 */
interface JobQueue {

	/**
	 * Queues the send job.
	 *
	 * @since 0.2.0
	 *
	 * @param int $target_id The target.
	 * @param int $actor_id  The user whose authorisation the job relies on.
	 * @param int $timestamp Unix time to run at.
	 * @return void
	 */
	public function queue_send( int $target_id, int $actor_id, int $timestamp ): void;

	/**
	 * Cancels any queued send job for the target.
	 *
	 * @since 0.2.0
	 *
	 * @param int $target_id The target.
	 * @return void
	 */
	public function cancel_send( int $target_id ): void;

	/**
	 * Queues the job that pushes an edit to the platform.
	 *
	 * @since 0.2.0
	 *
	 * @param int $target_id The target.
	 * @param int $actor_id  The editing user.
	 * @return void
	 */
	public function queue_edit( int $target_id, int $actor_id ): void;

	/**
	 * Queues the job that deletes the post from the platform.
	 *
	 * @since 0.2.0
	 *
	 * @param int  $target_id The target.
	 * @param int  $actor_id  The deleting user.
	 * @param bool $repost    Whether to publish again after the delete (T19).
	 * @return void
	 */
	public function queue_delete( int $target_id, int $actor_id, bool $repost ): void;
}
