<?php
/**
 * Security tests for capability checks and grant changes.
 *
 * @package SocialDispatch\Tests
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Security;

use SocialDispatch\Access\MetaCapabilities;
use SocialDispatch\Permissions\TargetAbility;
use SocialDispatch\Plugin;
use SocialDispatch\Tests\Integration\IntegrationTestCase;
use SocialDispatch\Workflow\Transition;

/**
 * Protects the required examples that involve WordPress roles and users.
 *
 * @since 0.2.0
 * @group security
 * @covers \SocialDispatch\Access\MetaCapabilities
 * @covers \SocialDispatch\Access\TargetAuthorizer
 * @covers \SocialDispatch\Grants\GrantService
 */
final class PermissionsTest extends IntegrationTestCase {

	/**
	 * Example 11 and threat 2: with no grants, every plugin capability is refused, for real and made-up IDs alike.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_no_grants_means_nothing(): void {
		$account = $this->account();
		$author  = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->grant( $account, 'user', (string) $author, 'create' );
		$post    = self::factory()->post->create( array( 'post_author' => $author ) );
		$created = Plugin::instance()->workflow()->create( $post, $account, $author, 'Author' );
		$this->assertNotNull( $created->target );

		$nobody = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->assertFalse( user_can( $nobody, MetaCapabilities::USE_PLUGIN ) );
		$this->assertFalse( user_can( $nobody, 'socdis_create', $account ) );
		foreach ( array( $created->target->id, 999999 ) as $target_id ) {
			foreach ( TargetAbility::cases() as $ability ) {
				$this->assertFalse( user_can( $nobody, $ability->capability(), $target_id ) );
			}
		}
		$this->assertFalse( user_can( $nobody, 'socdis_made_up' ) );

		$real    = Plugin::instance()->workflow()->apply( $created->target->id, Transition::Submit, $nobody );
		$missing = Plugin::instance()->workflow()->apply( 999999, Transition::Submit, $nobody );
		$this->assertEquals( $missing, $real, 'Uniform denial.' );
	}

	/**
	 * Example 1 (Bob) and threat 20: Create lets a contributor see their own drafts, not another author's.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_create_is_tied_to_the_item(): void {
		$account = $this->account();
		$bob     = self::factory()->user->create( array( 'role' => 'contributor' ) );
		$alice   = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->grant( $account, 'role', 'contributor', 'create' );
		$this->grant( $account, 'role', 'author', 'create' );

		$alice_post = self::factory()->post->create(
			array(
				'post_author' => $alice,
				'post_status' => 'draft',
			)
		);
		$bob_post   = self::factory()->post->create(
			array(
				'post_author' => $bob,
				'post_status' => 'draft',
			)
		);

		$this->assertTrue( user_can( $bob, MetaCapabilities::USE_PLUGIN ) );
		$this->assertTrue( user_can( $bob, 'socdis_create', $account ) );
		$this->assertFalse( user_can( $bob, 'socdis_send', $account ) );

		$theirs = Plugin::instance()->workflow()->create( $alice_post, $account, $alice, 'Alice' );
		$this->assertNotNull( $theirs->target );
		$this->assertFalse( user_can( $bob, TargetAbility::ViewContent->capability(), $theirs->target->id ) );
		$this->assertFalse( Plugin::instance()->workflow()->create( $alice_post, $account, $bob, 'Bob' )->is_ok() );

		$mine = Plugin::instance()->workflow()->create( $bob_post, $account, $bob, 'Bob' );
		$this->assertNotNull( $mine->target );
		$this->assertTrue( user_can( $bob, TargetAbility::ViewContent->capability(), $mine->target->id ) );
		$this->assertTrue( user_can( $bob, TargetAbility::Submit->capability(), $mine->target->id ) );
		$this->assertFalse( user_can( $bob, TargetAbility::Send->capability(), $mine->target->id ) );
	}

	/**
	 * Example 8 (Omar): with the setting on, an author holding Approve cannot approve their own target.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_different_approver_rule(): void {
		$account = $this->account();
		$omar    = self::factory()->user->create( array( 'role' => 'author' ) );
		$sara    = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->grant( $account, 'user', (string) $omar, 'create', 'approve' );
		$this->grant( $account, 'user', (string) $sara, 'approve' );
		$post     = self::factory()->post->create( array( 'post_author' => $omar ) );
		$workflow = Plugin::instance()->workflow();
		$created  = $workflow->create( $post, $account, $omar, 'Omar' );
		$this->assertNotNull( $created->target );
		$id = $created->target->id;
		$workflow->apply( $id, Transition::Submit, $omar );

		$this->assertFalse( user_can( $omar, TargetAbility::Approve->capability(), $id ) );
		$this->assertTrue( user_can( $sara, TargetAbility::Approve->capability(), $id ) );
		$this->assertTrue( $workflow->edit_content( $id, $sara, array( 'text' => 'Reviewed' ) )->is_ok(), 'Example 2: approvers may fix and approve.' );
		$this->assertTrue( $workflow->apply( $id, Transition::Approve, $sara )->is_ok() );
	}

	/**
	 * Example 16 and threat 4: only settings managers change grants; attempts are audited.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_no_self_escalation(): void {
		$account = $this->account();
		$editor  = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->grant( $account, 'user', (string) $editor, 'approve' );

		$this->assertFalse( Plugin::instance()->grant_service()->grant( $editor, $account, 'user', (string) $editor, 'send' ) );
		$this->assertFalse( user_can( $editor, 'socdis_send', $account ) );
		$this->assertContains(
			array(
				'event'  => 'grant.add',
				'result' => 'denied',
			),
			$this->audit_events()
		);

		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->assertFalse( Plugin::instance()->grant_service()->grant( $admin, $account, 'user', (string) $editor, 'manage_settings' ), 'Not an action.' );
		$this->assertFalse( Plugin::instance()->grant_service()->grant( $admin, $account, 'role', 'no_such_role', 'send' ) );
		$this->assertFalse( Plugin::instance()->grant_service()->grant( $admin, $account, 'user', '999999', 'send' ) );
		$this->assertFalse( Plugin::instance()->grant_service()->grant( $admin, 999999, 'user', (string) $editor, 'send' ) );
	}

	/**
	 * Rule: on a disconnected account only viewing remains, and nothing new can be created.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_disconnected_account_is_read_only(): void {
		$account = $this->account();
		$user    = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->grant( $account, 'user', (string) $user, 'send' );
		$post    = self::factory()->post->create( array( 'post_author' => $user ) );
		$created = Plugin::instance()->workflow()->create( $post, $account, $user, 'User' );
		$this->assertNotNull( $created->target );

		Plugin::instance()->accounts()->disconnect( $account );

		$this->assertTrue( user_can( $user, TargetAbility::ViewContent->capability(), $created->target->id ) );
		$this->assertFalse( user_can( $user, TargetAbility::Send->capability(), $created->target->id ) );
		$this->assertFalse( user_can( $user, 'socdis_send', $account ) );
	}
}
