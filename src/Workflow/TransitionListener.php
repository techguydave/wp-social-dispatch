<?php
/**
 * Receives completed transitions.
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

use SocialDispatch\Targets\Target;

/**
 * Told about every committed transition, for notifications and hooks.
 *
 * @since 0.2.0
 * @since 2.2.0 Also told when a draft is removed.
 */
interface TransitionListener {

	/**
	 * Called after a transition has been committed.
	 *
	 * @since 0.2.0
	 *
	 * @param Target     $before     The target before the change.
	 * @param Target     $after      The target after the change.
	 * @param Transition $transition The transition.
	 * @param int        $actor_id   Acting user; 0 for the system.
	 * @return void
	 */
	public function transitioned( Target $before, Target $after, Transition $transition, int $actor_id ): void;

	/**
	 * Called after a draft was taken off its item (T20) and its row is gone.
	 *
	 * @since 2.2.0
	 *
	 * @param Target $target   The target as it was.
	 * @param int    $actor_id The user who removed it.
	 * @return void
	 */
	public function removed( Target $target, int $actor_id ): void;
}
