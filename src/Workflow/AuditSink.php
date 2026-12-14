<?php
/**
 * Where the Workflow records what happened.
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
 * Writes audit entries.
 *
 * @since 0.2.0
 */
interface AuditSink {

	/**
	 * Records one event.
	 *
	 * @since 0.2.0
	 *
	 * @param string               $event   Event name, such as "transition.approve".
	 * @param string               $result  "ok", "denied" or "error".
	 * @param int                  $user_id Acting user; 0 for the system.
	 * @param Target|null          $target  The target concerned, if any.
	 * @param array<string, mixed> $context Extra details; scrubbed before storage.
	 * @return void
	 */
	public function record( string $event, string $result, int $user_id, ?Target $target, array $context = array() ): void;
}
