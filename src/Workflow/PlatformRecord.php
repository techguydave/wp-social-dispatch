<?php
/**
 * What a target has made on its platform, as the Workflow needs to know it.
 *
 * Part of the per-target state machine (docs/ARCHITECTURE.md, section 3).
 * Workflow depends on this interface, not on WordPress, so that its rules can
 * be unit- and mutation-tested.
 *
 * @package SocialDispatch
 * @since   2.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Workflow;

/**
 * The plugin's own record of the things a target made besides its one post.
 *
 * A target that makes events keeps a row per event it made. A draft can hold
 * such rows: the send of a repeating event failed half-way, and the target
 * was withdrawn afterwards. Taking that draft off its item (T20) would leave
 * the events on the platform with nothing in WordPress that knows them, so
 * the Workflow asks here first.
 *
 * @since 2.2.0
 */
interface PlatformRecord {

	/**
	 * Whether anything the target made is still on its platform.
	 *
	 * @since 2.2.0
	 *
	 * @param int $target_id The target.
	 * @return bool True while the record names something that was made and has not been deleted there.
	 */
	public function holds( int $target_id ): bool;

	/**
	 * Drops what is recorded for a target that is being removed.
	 *
	 * Only called once holds() said no, so what goes is the record of things
	 * that were deleted from the platform before.
	 *
	 * @since 2.2.0
	 *
	 * @param int $target_id The target.
	 * @return void
	 */
	public function forget( int $target_id ): void;
}
