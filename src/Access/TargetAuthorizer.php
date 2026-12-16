<?php
/**
 * Permission checks for the Workflow, backed by WordPress.
 *
 * Gathers the facts Policy needs (account status, edit_post on the item, the
 * different-approver rule, platform support) and asks it.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Access;

use SocialDispatch\Accounts\Account;
use SocialDispatch\Accounts\AccountRepository;
use SocialDispatch\Permissions\Action;
use SocialDispatch\Permissions\Policy;
use SocialDispatch\Permissions\Resolver;
use SocialDispatch\Permissions\TargetAbility;
use SocialDispatch\Permissions\TargetContext;
use SocialDispatch\Targets\Target;
use SocialDispatch\Workflow\Authorizer;

/**
 * The Authorizer used in production.
 *
 * @since 0.2.0
 */
final class TargetAuthorizer implements Authorizer {

	/**
	 * Builds the authoriser.
	 *
	 * @since 0.2.0
	 *
	 * @param Resolver          $resolver Effective grants.
	 * @param AccountRepository $accounts Accounts.
	 * @param PlatformFeatures  $features Platform support.
	 */
	public function __construct(
		private readonly Resolver $resolver,
		private readonly AccountRepository $accounts,
		private readonly PlatformFeatures $features,
	) {
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.2.0
	 *
	 * @param int           $user_id The user.
	 * @param TargetAbility $ability The ability.
	 * @param Target        $target  The target.
	 * @return bool Whether allowed.
	 */
	public function can( int $user_id, TargetAbility $ability, Target $target ): bool {
		$account = $this->accounts->find( $target->account_id );
		if ( null === $account || $user_id <= 0 ) {
			return false;
		}
		$context = new TargetContext(
			$account->is_active(),
			user_can( $user_id, 'edit_post', $target->item_id ),
			self::own_content( $account, $user_id, $target ),
			$this->features->can_edit( $account->platform ),
			$this->features->can_delete( $account->platform )
		);
		return Policy::allows( $this->resolver->effective( $user_id, $account->id ), $ability, $target->state, $context );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 2.0.1
	 *
	 * @param int    $user_id The user.
	 * @param Target $target  The target.
	 * @return bool Whether the rule keeps the user from approving it.
	 */
	public function blocked_as_approver( int $user_id, Target $target ): bool {
		$account = $this->accounts->find( $target->account_id );
		return null !== $account && self::own_content( $account, $user_id, $target );
	}

	/**
	 * The different-approver rule (docs/ARCHITECTURE.md, section 4.2): nobody approves a target they wrote, or were the last to edit as an author, on an account that has the rule on.
	 *
	 * @since 2.0.1
	 *
	 * @param Account $account The target's account.
	 * @param int     $user_id The user.
	 * @param Target  $target  The target.
	 * @return bool True when the rule keeps the user from approving the target.
	 */
	private static function own_content( Account $account, int $user_id, Target $target ): bool {
		return $account->requires_different_approver() && ( $target->author_id === $user_id || $target->last_draft_editor_id === $user_id );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.2.0
	 *
	 * @param int    $user_id    The user.
	 * @param int    $account_id The account.
	 * @param Action $action     The action.
	 * @return bool Whether held on an active account.
	 */
	public function holds( int $user_id, int $account_id, Action $action ): bool {
		return $this->account_active( $account_id ) && $this->resolver->holds( $user_id, $account_id, $action );
	}

	/**
	 * Whether the user holds an action on at least one active account.
	 *
	 * Goes through every account, not only those with a stored grant, so that
	 * the "administrators get all grants" setting counts.
	 *
	 * @since 0.2.0
	 *
	 * @param int    $user_id The user.
	 * @param Action $action  The action.
	 * @return bool Whether held anywhere.
	 */
	public function holds_anywhere( int $user_id, Action $action ): bool {
		foreach ( $this->accounts->all() as $account ) {
			if ( $this->holds( $user_id, $account->id, $action ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.2.0
	 *
	 * @param int $user_id    The user.
	 * @param int $account_id The account.
	 * @param int $item_id    The item.
	 * @return bool Whether allowed.
	 */
	public function can_create( int $user_id, int $account_id, int $item_id ): bool {
		return $this->holds( $user_id, $account_id, Action::Create ) && get_post( $item_id ) instanceof \WP_Post && user_can( $user_id, 'edit_post', $item_id );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.2.0
	 *
	 * @param int $account_id The account.
	 * @return bool Whether active.
	 */
	public function account_active( int $account_id ): bool {
		$account = $this->accounts->find( $account_id );
		return null !== $account && $account->is_active();
	}
}
