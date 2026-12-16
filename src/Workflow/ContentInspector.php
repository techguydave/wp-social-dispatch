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

	/**
	 * Describes the content an edit of a live post is agreed for.
	 *
	 * The Workflow keeps it with the edit (T14), and the job that carries
	 * the edit out compares it with the content as it is then
	 * (`EffectiveContent::stands()`), so that what somebody else changed in
	 * between is not sent in the name of whoever agreed (threat 6).
	 *
	 * @since 2.0.1
	 *
	 * @param Target $target The target, with the content the edit gives it.
	 * @return array{hash: string, dates: array<int|string, array{0: int, 1: int}>} The content's hash and, for an event, the start and end of each of its dates by the date's key.
	 */
	public function snapshot( Target $target ): array;
}
