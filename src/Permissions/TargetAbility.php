<?php
/**
 * The things a user can try to do with one target.
 *
 * Part of the permissions model (docs/ARCHITECTURE.md, section 4.3). The
 * truth table's columns are pairs of one of these abilities and a target
 * state; Policy decides each pair from the user's grants on the account.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Permissions;

/**
 * A target-level ability, checked through a target meta capability.
 *
 * @since 0.2.0
 */
enum TargetAbility: string {

	/**
	 * See the target's text, media, schedule, author and errors.
	 *
	 * @since 0.2.0
	 */
	case ViewContent = 'view_content';

	/**
	 * Change the target's override content.
	 *
	 * @since 0.2.0
	 */
	case EditContent = 'edit_content';

	/**
	 * Submit a draft for approval (T2).
	 *
	 * @since 0.2.0
	 */
	case Submit = 'submit';

	/**
	 * Return a target to draft, clearing its authorisation (T6).
	 *
	 * @since 0.2.0
	 */
	case Withdraw = 'withdraw';

	/**
	 * Send or schedule a draft directly, skipping approval (T3).
	 *
	 * @since 0.2.0
	 */
	case Send = 'send';

	/**
	 * Approve a pending target (T4).
	 *
	 * @since 0.2.0
	 */
	case Approve = 'approve';

	/**
	 * Reject a pending target back to draft (T5).
	 *
	 * @since 0.2.0
	 */
	case Reject = 'reject';

	/**
	 * Move an authorised target to a new time (T8).
	 *
	 * @since 0.2.0
	 */
	case Reschedule = 'reschedule';

	/**
	 * Cancel the queued send of a scheduled target (T7).
	 *
	 * @since 0.2.0
	 */
	case Unschedule = 'unschedule';

	/**
	 * Queue a failed target again (T13).
	 *
	 * @since 0.2.0
	 */
	case Retry = 'retry';

	/**
	 * Remove a sent post from the platform (T16).
	 *
	 * @since 0.2.0
	 */
	case Delete = 'delete';

	/**
	 * Remove a sent post and publish it again (T19).
	 *
	 * @since 0.2.0
	 */
	case DeleteAndRepost = 'delete_and_repost';

	/**
	 * Take a draft off its item again, with what was written for it (T20).
	 *
	 * @since 2.2.0
	 */
	case Remove = 'remove';

	/**
	 * Returns the meta capability name used with current_user_can().
	 *
	 * For example `current_user_can( 'socdis_approve_target', $target_id )`.
	 *
	 * @since 0.2.0
	 *
	 * @return string The capability name.
	 */
	public function capability(): string {
		return 'socdis_' . $this->value . '_target';
	}

	/**
	 * Finds the ability for a target meta capability name.
	 *
	 * @since 0.2.0
	 *
	 * @param string $capability A capability such as 'socdis_send_target'.
	 * @return TargetAbility|null The ability, or null when the name is not one.
	 */
	public static function from_capability( string $capability ): ?TargetAbility {
		foreach ( self::cases() as $ability ) {
			if ( $ability->capability() === $capability ) {
				return $ability;
			}
		}
		return null;
	}
}
