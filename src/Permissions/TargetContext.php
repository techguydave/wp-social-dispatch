<?php
/**
 * Facts about one user and one target that a permission decision needs.
 *
 * Part of the permissions model (docs/ARCHITECTURE.md, sections 4.2 and 4.3).
 * The WordPress-facing authoriser gathers these facts; Policy turns them and
 * the user's grants into a yes or no without touching WordPress.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Permissions;

/**
 * Immutable inputs to Policy::allows() besides grants, ability and state.
 *
 * @since 0.2.0
 */
final class TargetContext {

	/**
	 * Builds the context.
	 *
	 * @since 0.2.0
	 *
	 * @param bool $account_active      Whether the target's account is active. On any other account only viewing remains.
	 * @param bool $can_edit_item       Whether the user has `edit_post` on the target's WordPress item.
	 * @param bool $blocked_as_approver Whether the different-approver rule stops this user approving: the account has the rule on and the user is the author or the last editor under Create rights.
	 * @param bool $platform_can_edit   Whether the account's platform supports editing a published post.
	 * @param bool $platform_can_delete Whether the account's platform supports deleting a published post.
	 */
	public function __construct(
		public readonly bool $account_active,
		public readonly bool $can_edit_item,
		public readonly bool $blocked_as_approver,
		public readonly bool $platform_can_edit,
		public readonly bool $platform_can_delete,
	) {
	}
}
