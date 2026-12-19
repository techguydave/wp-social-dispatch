<?php
/**
 * Announces committed transitions to other code.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Targets;

use SocialDispatch\Workflow\Transition;
use SocialDispatch\Workflow\TransitionListener;

/**
 * Fires the socdis_target_transitioned and socdis_target_removed actions.
 *
 * @since 0.2.0
 * @since 2.2.0 `socdis_target_removed`.
 */
final class TransitionHooks implements TransitionListener {

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.2.0
	 *
	 * @param Target     $before     Before.
	 * @param Target     $after      After.
	 * @param Transition $transition Transition.
	 * @param int        $actor_id   Actor.
	 * @return void
	 */
	public function transitioned( Target $before, Target $after, Transition $transition, int $actor_id ): void {
		/**
		 * Fires after a target's state change has been committed.
		 *
		 * Notifications hang off this hook. It fires after the database
		 * transaction, so listeners see the new state; they cannot veto it.
		 *
		 * @since 0.2.0
		 *
		 * @param Target $after      The target after the change.
		 * @param Target $before     The target before the change.
		 * @param string $transition The transition, such as "approve" or "revoke".
		 * @param int    $actor_id   The acting user; 0 for the system.
		 */
		do_action( 'socdis_target_transitioned', $after, $before, $transition->value, $actor_id );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 2.2.0
	 *
	 * @param Target $target   The target as it was.
	 * @param int    $actor_id Actor.
	 * @return void
	 */
	public function removed( Target $target, int $actor_id ): void {
		/**
		 * Fires after a draft was taken off its post again and its row is gone.
		 *
		 * Only a draft can be removed, and only while nothing it made is on
		 * its platform, so nothing on a platform changes with it. It fires
		 * after the database transaction; listeners cannot veto it.
		 *
		 * @since 2.2.0
		 *
		 * @param Target $target   The target as it was just before it was removed.
		 * @param int    $actor_id The user who removed it.
		 */
		do_action( 'socdis_target_removed', $target, $actor_id );
	}
}
