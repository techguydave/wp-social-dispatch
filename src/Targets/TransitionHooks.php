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
 * Fires the socdis_target_transitioned action.
 *
 * @since 0.2.0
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
	#[\Override]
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
}
