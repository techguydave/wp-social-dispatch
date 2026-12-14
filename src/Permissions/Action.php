<?php
/**
 * The five per-account permission actions.
 *
 * Part of the permissions model (docs/ARCHITECTURE.md, section 4.1). Grants
 * stored in the socdis_grants table name one of these actions for one account.
 *
 * @package SocialDispatch
 * @since   0.1.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Permissions;

/**
 * A per-account action that a role or user can be granted.
 *
 * @since 0.1.0
 */
enum Action: string {

	/**
	 * Create and edit drafts for the account, and submit them for approval.
	 *
	 * @since 0.1.0
	 */
	case Create = 'create';

	/**
	 * Send or schedule directly, skipping approval. Includes Create.
	 *
	 * @since 0.1.0
	 */
	case Send = 'send';

	/**
	 * View, edit, approve or reject the account's pending targets.
	 *
	 * @since 0.1.0
	 */
	case Approve = 'approve';

	/**
	 * Edit sent targets, retry failures, reschedule and unschedule.
	 *
	 * @since 0.1.0
	 */
	case Manage = 'manage';

	/**
	 * Delete the account's posts from the platform.
	 *
	 * @since 0.1.0
	 */
	case Delete = 'delete';

	/**
	 * Returns the meta capability name used with current_user_can().
	 *
	 * For example `current_user_can( 'socdis_send', $account_id )`.
	 *
	 * @since 0.1.0
	 *
	 * @return string The capability name.
	 */
	public function capability(): string {
		return 'socdis_' . $this->value;
	}

	/**
	 * Returns the actions this action implies on the same account.
	 *
	 * Send implies Create: a user who may publish directly could always
	 * publish a draft of their own, so withholding Create would add friction
	 * without adding safety (docs/ARCHITECTURE.md, section 4.2). No other
	 * action implies anything; in particular Approve does not imply Create.
	 *
	 * @since 0.1.0
	 *
	 * @return list<Action> The implied actions, excluding this one.
	 */
	public function implies(): array {
		return match ( $this ) {
			self::Send => array( self::Create ),
			default    => array(),
		};
	}
}
