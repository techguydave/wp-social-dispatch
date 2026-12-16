<?php
/**
 * Configurable Authorizer for Workflow unit tests.
 *
 * @package SocialDispatch\Tests
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Unit\Workflow\Fake;

use SocialDispatch\Permissions\Action;
use SocialDispatch\Permissions\TargetAbility;
use SocialDispatch\Targets\Target;
use SocialDispatch\Workflow\Authorizer;

/**
 * Allows exactly what a test lists.
 *
 * @since 0.2.0
 */
final class FakeAuthorizer implements Authorizer {

	/**
	 * Allowed abilities, as "user:ability".
	 *
	 * @since 0.2.0
	 * @var array<string, true>
	 */
	public array $abilities = array();

	/**
	 * Held actions, as "user:account:action".
	 *
	 * @since 0.2.0
	 * @var array<string, true>
	 */
	public array $actions = array();

	/**
	 * Users who may create targets.
	 *
	 * @since 0.2.0
	 * @var array<int, true>
	 */
	public array $creators = array();

	/**
	 * Users the different-approver rule keeps from approving, by user ID.
	 *
	 * @since 2.0.1
	 * @var array<int, true>
	 */
	public array $blocked = array();

	/**
	 * Whether accounts are active.
	 *
	 * @since 0.2.0
	 * @var bool
	 */
	public bool $active = true;

	/**
	 * Allows abilities for a user.
	 *
	 * @since 0.2.0
	 *
	 * @param int           $user_id   The user.
	 * @param TargetAbility ...$allowed The abilities.
	 * @return void
	 */
	public function allow( int $user_id, TargetAbility ...$allowed ): void {
		foreach ( $allowed as $ability ) {
			$this->abilities[ $user_id . ':' . $ability->value ] = true;
		}
	}

	/**
	 * Grants actions on an account.
	 *
	 * @since 0.2.0
	 *
	 * @param int    $user_id    The user.
	 * @param int    $account_id The account.
	 * @param Action ...$held      The actions.
	 * @return void
	 */
	public function grant( int $user_id, int $account_id, Action ...$held ): void {
		foreach ( $held as $action ) {
			$this->actions[ $user_id . ':' . $account_id . ':' . $action->value ] = true;
		}
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.2.0
	 *
	 * @param int           $user_id User.
	 * @param TargetAbility $ability Ability.
	 * @param Target        $target  Target.
	 * @return bool Whether allowed.
	 */
	public function can( int $user_id, TargetAbility $ability, Target $target ): bool {
		return isset( $this->abilities[ $user_id . ':' . $ability->value ] );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 2.0.1
	 *
	 * @param int    $user_id User.
	 * @param Target $target  Target.
	 * @return bool Whether the rule blocks the user.
	 */
	public function blocked_as_approver( int $user_id, Target $target ): bool {
		return isset( $this->blocked[ $user_id ] );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.2.0
	 *
	 * @param int    $user_id    User.
	 * @param int    $account_id Account.
	 * @param Action $action     Action.
	 * @return bool Whether held.
	 */
	public function holds( int $user_id, int $account_id, Action $action ): bool {
		return $this->active && isset( $this->actions[ $user_id . ':' . $account_id . ':' . $action->value ] );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.2.0
	 *
	 * @param int $user_id    User.
	 * @param int $account_id Account.
	 * @param int $item_id    Item.
	 * @return bool Whether allowed.
	 */
	public function can_create( int $user_id, int $account_id, int $item_id ): bool {
		return isset( $this->creators[ $user_id ] );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.2.0
	 *
	 * @param int $account_id Account.
	 * @return bool Whether active.
	 */
	public function account_active( int $account_id ): bool {
		return $this->active;
	}
}
