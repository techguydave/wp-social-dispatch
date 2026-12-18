<?php
/**
 * Storage of targets, as the Workflow sees it.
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
 * Reads targets and changes them only from a known state.
 *
 * @since 0.2.0
 */
interface TargetStore {

	/**
	 * Loads a target.
	 *
	 * @since 0.2.0
	 *
	 * @param int $target_id The target.
	 * @return Target|null The target, or null when it does not exist.
	 */
	public function find( int $target_id ): ?Target;

	/**
	 * Inserts a new draft target.
	 *
	 * @since 0.2.0
	 *
	 * @param int    $item_id     WordPress item.
	 * @param int    $account_id  Account.
	 * @param int    $author_id   Creating user.
	 * @param string $author_name Creating user display name, kept if the user is deleted.
	 * @return int The new ID, or 0 when the item already has a target on the account.
	 */
	public function insert_draft( int $item_id, int $account_id, int $author_id, string $author_name ): int;

	/**
	 * Updates a target only if it is still in the expected state.
	 *
	 * This conditional update is how a job or request claims a target: when
	 * another worker changed it first, zero rows match and this returns false.
	 *
	 * @since 0.2.0
	 *
	 * @param int                  $target_id The target.
	 * @param State                $expected  The state the caller saw.
	 * @param array<string, mixed> $changes   Column values to write; `state` holds a State.
	 * @return bool True when the row was updated.
	 */
	public function update_if_state( int $target_id, State $expected, array $changes ): bool;

	/**
	 * Deletes a target only if it is still in the expected state.
	 *
	 * The same conditional claim as update_if_state(): when another request
	 * changed the target first, nothing is deleted.
	 *
	 * @since 2.2.0
	 *
	 * @param int   $target_id The target.
	 * @param State $expected  The state the caller saw.
	 * @return bool True when the row was deleted.
	 */
	public function delete_if_state( int $target_id, State $expected ): bool;

	/**
	 * Runs work in one database transaction.
	 *
	 * @since 0.2.0
	 *
	 * @param callable(): bool $work Returns true to commit, false to roll back.
	 * @return bool The result of the work, false when it threw or was rolled back.
	 */
	public function atomically( callable $work ): bool;
}
