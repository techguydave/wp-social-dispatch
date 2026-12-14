<?php
/**
 * Content checks the Workflow needs before authorising.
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
 * Resolves, validates and fingerprints a target's effective content.
 *
 * @since 0.2.0
 */
interface ContentInspector {

	/**
	 * Returns the SHA-256 of the target's effective content (base merged with override).
	 *
	 * @since 0.2.0
	 *
	 * @param Target $target The target.
	 * @return string 64 hex characters.
	 */
	public function hash( Target $target ): string;

	/**
	 * Checks the effective content against the platform's rules.
	 *
	 * @since 0.2.0
	 *
	 * @param Target $target The target.
	 * @return string|null A user-safe reason it is invalid, or null when valid.
	 */
	public function problem( Target $target ): ?string;
}
