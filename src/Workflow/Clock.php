<?php
/**
 * The current time, as the Workflow reads it.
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
 * Gives the current Unix time; tests use a fixed clock.
 *
 * @since 0.2.0
 */
interface Clock {

	/**
	 * Returns the current Unix time.
	 *
	 * @since 0.2.0
	 *
	 * @return int Seconds since the epoch, UTC.
	 */
	public function now(): int;
}
