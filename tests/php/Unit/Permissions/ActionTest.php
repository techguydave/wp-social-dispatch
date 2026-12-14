<?php
/**
 * Unit tests for the Action enum.
 *
 * @package SocialDispatch\Tests
 * @since   0.1.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Unit\Permissions;

use PHPUnit\Framework\TestCase;
use SocialDispatch\Permissions\Action;

/**
 * Protects the action names and the implication rules between actions.
 *
 * @since 0.1.0
 * @covers \SocialDispatch\Permissions\Action
 */
final class ActionTest extends TestCase {

	/**
	 * The stored names never change: they are persisted in the grants table.
	 *
	 * @since 0.1.0
	 *
	 * @return void
	 */
	public function test_action_values_match_the_stored_grant_names(): void {
		$this->assertSame(
			array( 'create', 'send', 'approve', 'manage', 'delete' ),
			array_map( static fn ( Action $a ): string => $a->value, Action::cases() )
		);
	}

	/**
	 * Capabilities read like current_user_can( 'socdis_send', $account_id ).
	 *
	 * @since 0.1.0
	 *
	 * @return void
	 */
	public function test_capability_names_are_prefixed(): void {
		$this->assertSame( 'socdis_create', Action::Create->capability() );
		$this->assertSame( 'socdis_send', Action::Send->capability() );
		$this->assertSame( 'socdis_delete', Action::Delete->capability() );
	}

	/**
	 * Rule: Send includes Create for the same account.
	 *
	 * @since 0.1.0
	 *
	 * @return void
	 */
	public function test_send_implies_create(): void {
		$this->assertSame( array( Action::Create ), Action::Send->implies() );
	}

	/**
	 * Rule: Approve lets a user review pending targets but not create new ones,
	 * and no other action implies anything.
	 *
	 * @since 0.1.0
	 *
	 * @return void
	 */
	public function test_other_actions_imply_nothing(): void {
		foreach ( array( Action::Create, Action::Approve, Action::Manage, Action::Delete ) as $action ) {
			$this->assertSame( array(), $action->implies(), $action->value );
		}
	}
}
