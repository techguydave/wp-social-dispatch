<?php
/**
 * Unit tests for GrantSet.
 *
 * @package SocialDispatch\Tests
 * @since   0.1.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Unit\Permissions;

use PHPUnit\Framework\TestCase;
use SocialDispatch\Permissions\Action;
use SocialDispatch\Permissions\GrantSet;

/**
 * Protects how effective grants are built: implications, unions, and the
 * handling of unknown stored names.
 *
 * @since 0.1.0
 * @covers \SocialDispatch\Permissions\GrantSet
 */
final class GrantSetTest extends TestCase {

	/**
	 * An empty set grants nothing, so the account stays invisible.
	 *
	 * @since 0.1.0
	 *
	 * @return void
	 */
	public function test_empty_set_grants_nothing(): void {
		$set = new GrantSet();
		$this->assertTrue( $set->is_empty() );
		$this->assertSame( array(), $set->names() );
		foreach ( Action::cases() as $action ) {
			$this->assertFalse( $set->has( $action ), $action->value );
		}
		$this->assertFalse( $set->has_any( ...Action::cases() ) );
	}

	/**
	 * Rule: Send includes Create, even when Create was never granted directly.
	 *
	 * @since 0.1.0
	 *
	 * @return void
	 */
	public function test_send_grant_adds_create(): void {
		$set = new GrantSet( Action::Send );
		$this->assertTrue( $set->has( Action::Send ) );
		$this->assertTrue( $set->has( Action::Create ) );
		$this->assertFalse( $set->has( Action::Approve ) );
		$this->assertSame( array( 'view', 'create', 'send' ), $set->names() );
		$this->assertFalse( $set->is_empty() );
	}

	/**
	 * Rule: Approve alone does not allow creating.
	 *
	 * @since 0.1.0
	 *
	 * @return void
	 */
	public function test_approve_grant_does_not_add_create(): void {
		$set = new GrantSet( Action::Approve );
		$this->assertSame( array( 'view', 'approve' ), $set->names() );
	}

	/**
	 * Example 7: Maya's role grant (Create) and user grant (Send) combine.
	 *
	 * @since 0.1.0
	 *
	 * @return void
	 */
	public function test_union_combines_role_and_user_grants(): void {
		$role  = new GrantSet( Action::Create );
		$user  = new GrantSet( Action::Send );
		$union = $role->union( $user );

		$this->assertSame( array( 'view', 'create', 'send' ), $union->names() );
		// Unions return a new set and leave both inputs unchanged.
		$this->assertSame( array( 'view', 'create' ), $role->names() );
		$this->assertSame( array( 'view', 'create', 'send' ), $user->names() );
	}

	/**
	 * A union keeps every action from both sides, in enum order, and an empty side adds nothing.
	 *
	 * Rule: effective rights are the union of role and user grants; neither side can remove the other's.
	 *
	 * @since 0.1.0
	 *
	 * @return void
	 */
	public function test_union_keeps_all_actions_from_both_sides(): void {
		$role = new GrantSet( Action::Delete, Action::Approve );
		$user = new GrantSet( Action::Manage, Action::Send );

		$this->assertSame( array( 'view', 'create', 'send', 'approve', 'manage', 'delete' ), $role->union( $user )->names() );
		$this->assertSame( array( 'view', 'create', 'send', 'approve', 'manage', 'delete' ), $user->union( $role )->names() );
		$this->assertSame( array( 'view', 'approve', 'delete' ), $role->union( new GrantSet() )->names() );
		$this->assertSame( array( 'view', 'approve', 'delete' ), ( new GrantSet() )->union( $role )->names() );
		$this->assertTrue( ( new GrantSet() )->union( new GrantSet() )->is_empty() );
	}

	/**
	 * Unknown or malformed stored names grant nothing.
	 *
	 * @since 0.1.0
	 *
	 * @return void
	 */
	public function test_from_names_ignores_unknown_and_non_string_names(): void {
		$set = GrantSet::from_names( array( 'delete', 'superpower', 7, null, 'manage', 'delete' ) );
		$this->assertSame( array( 'view', 'manage', 'delete' ), $set->names() );
	}

	/**
	 * The has_any() check is true as soon as one of the actions is held.
	 *
	 * Example 9: "delete and repost" needs Delete AND (Send or Approve).
	 *
	 * @since 0.1.0
	 *
	 * @return void
	 */
	public function test_has_any_matches_one_of_several(): void {
		$pat  = new GrantSet( Action::Manage, Action::Delete );
		$sara = new GrantSet( Action::Approve, Action::Delete );

		$this->assertFalse( $pat->has_any( Action::Send, Action::Approve ) );
		$this->assertTrue( $sara->has_any( Action::Send, Action::Approve ) );
		$this->assertTrue( $sara->has_any( Action::Approve ) );
		$this->assertFalse( $sara->has_any() );
	}

	/**
	 * Names come back in the enum's order, whatever order they were granted in.
	 *
	 * @since 0.1.0
	 *
	 * @return void
	 */
	public function test_names_are_in_a_stable_order(): void {
		$set = new GrantSet( Action::Delete, Action::Approve, Action::Create );
		$this->assertSame( array( 'view', 'create', 'approve', 'delete' ), $set->names() );
	}
}
