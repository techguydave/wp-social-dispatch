<?php
/**
 * The single place that decides whether a user may act on a target.
 *
 * Part of the permissions model (docs/ARCHITECTURE.md, section 4.3): the
 * truth table plus the preconditions listed above it.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Permissions;

use SocialDispatch\Workflow\State;

/**
 * Pure decision function for target-level abilities.
 *
 * @since 0.2.0
 */
final class Policy {

	/**
	 * Whether a user with these grants may use an ability on a target.
	 *
	 * Preconditions applied on top of the truth table:
	 * - on an account that is not active only `view_content` remains;
	 * - `approve` fails when the different-approver rule blocks the user;
	 * - so does `delete_and_repost` for a user without Send (since 2.0.1):
	 *   through Approve alone it is an approval of what is posted again;
	 * - `edit_content` on a sent target needs a platform that can edit;
	 * - `delete` and `delete_and_repost` need a platform that can delete.
	 *
	 * The authorisation-hash check for `retry` needs the target's content, so
	 * the Workflow applies it as a transition guard.
	 *
	 * @since 0.2.0
	 * @since 2.0.1 The different-approver rule also covers delete and repost through Approve.
	 *
	 * @param GrantSet      $grants  The user's effective grants on the target's account.
	 * @param TargetAbility $ability The ability asked for.
	 * @param State         $state   The target's current state.
	 * @param TargetContext $context Facts about the user, target and account.
	 * @return bool True when allowed.
	 */
	public static function allows( GrantSet $grants, TargetAbility $ability, State $state, TargetContext $context ): bool {
		if ( ! $context->account_active && TargetAbility::ViewContent !== $ability ) {
			return false;
		}
		if ( TargetAbility::Approve === $ability && $context->blocked_as_approver ) {
			return false;
		}
		// T19 records a new authorisation for whoever asked. With Send that is theirs to give for their own content (T3); through Approve alone it is the approval the rule keeps from an author (threat 5).
		if ( TargetAbility::DeleteAndRepost === $ability && $context->blocked_as_approver && ! $grants->has( Action::Send ) ) {
			return false;
		}
		if ( TargetAbility::EditContent === $ability && State::Sent === $state && ! $context->platform_can_edit ) {
			return false;
		}
		if ( ( TargetAbility::Delete === $ability || TargetAbility::DeleteAndRepost === $ability ) && ! $context->platform_can_delete ) {
			return false;
		}
		return TruthTable::allows( $grants, $ability, $state, $context->can_edit_item );
	}
}
