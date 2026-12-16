<?php
/**
 * Unit tests for Policy.
 *
 * @package SocialDispatch\Tests
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Unit\Permissions;

use PHPUnit\Framework\TestCase;
use SocialDispatch\Permissions\Action;
use SocialDispatch\Permissions\GrantSet;
use SocialDispatch\Permissions\Policy;
use SocialDispatch\Permissions\TargetAbility;
use SocialDispatch\Permissions\TargetContext;
use SocialDispatch\Workflow\State;

/**
 * Protects the preconditions listed above the truth table (section 4.3).
 *
 * @since 0.2.0
 * @covers \SocialDispatch\Permissions\Policy
 * @covers \SocialDispatch\Permissions\TargetContext
 */
final class PolicyTest extends TestCase {

	/**
	 * A context with everything allowed, except the named facts.
	 *
	 * @since 0.2.0
	 *
	 * @param array<string, bool> $facts Facts to change.
	 * @return TargetContext The context.
	 */
	private static function context( array $facts = array() ): TargetContext {
		return new TargetContext(
			$facts['account_active'] ?? true,
			$facts['can_edit_item'] ?? true,
			$facts['blocked_as_approver'] ?? false,
			$facts['platform_can_edit'] ?? true,
			$facts['platform_can_delete'] ?? true
		);
	}

	/**
	 * Rule: on an account that is not active, only viewing remains.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_inactive_account_allows_only_viewing(): void {
		$all     = new GrantSet( ...Action::cases() );
		$context = self::context( array( 'account_active' => false ) );
		$this->assertTrue( Policy::allows( $all, TargetAbility::ViewContent, State::Sent, $context ) );
		$this->assertTrue( Policy::allows( $all, TargetAbility::ViewContent, State::Draft, $context ) );
		foreach ( TargetAbility::cases() as $ability ) {
			if ( TargetAbility::ViewContent !== $ability ) {
				foreach ( State::cases() as $state ) {
					$this->assertFalse( Policy::allows( $all, $ability, $state, $context ), $ability->value . '@' . $state->value );
				}
			}
		}
	}

	/**
	 * Example 8 (Omar): the different-approver rule blocks approval only.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_different_approver_rule_blocks_approval_only(): void {
		$grants  = new GrantSet( Action::Create, Action::Approve );
		$blocked = self::context( array( 'blocked_as_approver' => true ) );
		$this->assertFalse( Policy::allows( $grants, TargetAbility::Approve, State::PendingApproval, $blocked ) );
		$this->assertTrue( Policy::allows( $grants, TargetAbility::Reject, State::PendingApproval, $blocked ) );
		$this->assertTrue( Policy::allows( $grants, TargetAbility::EditContent, State::PendingApproval, $blocked ) );
		$this->assertTrue( Policy::allows( $grants, TargetAbility::Approve, State::PendingApproval, self::context() ) );
	}

	/**
	 * Example 8 and threat 5, for T19: through Approve alone, delete and repost is an approval of what is posted again, so the different-approver rule blocks it as well. With Send the user could post the content themselves, and a plain delete approves nothing.
	 *
	 * @since 2.0.1
	 *
	 * @return void
	 */
	public function test_different_approver_rule_covers_repost_through_approve(): void {
		$blocked   = self::context( array( 'blocked_as_approver' => true ) );
		$approving = new GrantSet( Action::Create, Action::Approve, Action::Delete );
		$sending   = new GrantSet( Action::Send, Action::Approve, Action::Delete );
		$this->assertFalse( Policy::allows( $approving, TargetAbility::DeleteAndRepost, State::Sent, $blocked ) );
		$this->assertTrue( Policy::allows( $approving, TargetAbility::DeleteAndRepost, State::Sent, self::context() ), 'Somebody else wrote it.' );
		$this->assertTrue( Policy::allows( $sending, TargetAbility::DeleteAndRepost, State::Sent, $blocked ), 'Send posts one\'s own content.' );
		$this->assertTrue( Policy::allows( new GrantSet( Action::Send, Action::Delete ), TargetAbility::DeleteAndRepost, State::Sent, $blocked ) );
		$this->assertTrue( Policy::allows( $approving, TargetAbility::Delete, State::Sent, $blocked ), 'Deleting approves nothing.' );
	}

	/**
	 * Rule: editing a sent post needs a platform that can edit; drafts do not.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_editing_sent_posts_needs_platform_support(): void {
		$grants  = new GrantSet( Action::Create, Action::Manage );
		$no_edit = self::context( array( 'platform_can_edit' => false ) );
		$this->assertFalse( Policy::allows( $grants, TargetAbility::EditContent, State::Sent, $no_edit ) );
		$this->assertTrue( Policy::allows( $grants, TargetAbility::EditContent, State::Draft, $no_edit ) );
		$this->assertTrue( Policy::allows( $grants, TargetAbility::EditContent, State::Sent, self::context() ) );
	}

	/**
	 * Rule: delete and delete-and-repost need a platform that can delete.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_deleting_needs_platform_support(): void {
		$grants    = new GrantSet( Action::Send, Action::Delete );
		$no_delete = self::context( array( 'platform_can_delete' => false ) );
		$this->assertFalse( Policy::allows( $grants, TargetAbility::Delete, State::Sent, $no_delete ) );
		$this->assertFalse( Policy::allows( $grants, TargetAbility::DeleteAndRepost, State::Sent, $no_delete ) );
		$this->assertTrue( Policy::allows( $grants, TargetAbility::ViewContent, State::Sent, $no_delete ) );
		$this->assertTrue( Policy::allows( $grants, TargetAbility::Delete, State::Sent, self::context() ) );
		$this->assertTrue( Policy::allows( $grants, TargetAbility::DeleteAndRepost, State::Sent, self::context() ) );
	}

	/**
	 * Rule: Create-based access follows edit_post on the item (Bob cannot read others' drafts).
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_item_edit_is_passed_to_the_table(): void {
		$grants = new GrantSet( Action::Create );
		$this->assertTrue( Policy::allows( $grants, TargetAbility::ViewContent, State::Draft, self::context() ) );
		$this->assertFalse( Policy::allows( $grants, TargetAbility::ViewContent, State::Draft, self::context( array( 'can_edit_item' => false ) ) ) );
		$this->assertFalse( Policy::allows( new GrantSet(), TargetAbility::ViewContent, State::Draft, self::context() ) );
	}
}
