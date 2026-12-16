<?php
/**
 * Permission checks, as the Workflow needs them.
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

use SocialDispatch\Permissions\Action;
use SocialDispatch\Permissions\TargetAbility;
use SocialDispatch\Targets\Target;

/**
 * Answers permission questions about users, accounts and targets.
 *
 * @since 0.2.0
 */
interface Authorizer {

	/**
	 * Whether the user may use an ability on the target now.
	 *
	 * @since 0.2.0
	 *
	 * @param int           $user_id The user.
	 * @param TargetAbility $ability The ability.
	 * @param Target        $target  The target, in its current state.
	 * @return bool True when allowed.
	 */
	public function can( int $user_id, TargetAbility $ability, Target $target ): bool;

	/**
	 * Whether the different-approver rule keeps the user from approving the target.
	 *
	 * @since 2.0.1
	 *
	 * @param int    $user_id The user.
	 * @param Target $target  The target.
	 * @return bool True when the target's account requires a different approver and the user wrote the target, or was the last to edit it as an author.
	 */
	public function blocked_as_approver( int $user_id, Target $target ): bool;

	/**
	 * Whether the user holds an action on an active account.
	 *
	 * @since 0.2.0
	 *
	 * @param int    $user_id    The user.
	 * @param int    $account_id The account.
	 * @param Action $action     The action.
	 * @return bool True when held and the account is active.
	 */
	public function holds( int $user_id, int $account_id, Action $action ): bool;

	/**
	 * Whether the user may create a target for the item on the account (T1).
	 *
	 * @since 0.2.0
	 *
	 * @param int $user_id    The user.
	 * @param int $account_id The account.
	 * @param int $item_id    The WordPress item.
	 * @return bool True with Create on an active account and edit_post on the item.
	 */
	public function can_create( int $user_id, int $account_id, int $item_id ): bool;

	/**
	 * Whether the account is active.
	 *
	 * @since 0.2.0
	 *
	 * @param int $account_id The account.
	 * @return bool True when its status is active.
	 */
	public function account_active( int $account_id ): bool;
}
