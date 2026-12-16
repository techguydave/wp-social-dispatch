<?php
/**
 * Integration tests for the core flow: accounts, grants, workflow, jobs and audit.
 *
 * @package SocialDispatch\Tests
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Integration;

use SocialDispatch\Accounts\Account;
use SocialDispatch\Audit\AuditLog;
use SocialDispatch\Database\Schema;
use SocialDispatch\Plugin;
use SocialDispatch\Queue\ActionSchedulerQueue;
use SocialDispatch\Workflow\Outcome;
use SocialDispatch\Workflow\State;
use SocialDispatch\Workflow\Transition;

/**
 * Protects the pieces working together in a real WordPress.
 *
 * @since 0.2.0
 * @group integration
 * @covers \SocialDispatch\Accounts\AccountRepository
 * @covers \SocialDispatch\Targets\TargetRepository
 * @covers \SocialDispatch\Targets\EffectiveContent
 * @covers \SocialDispatch\Grants\GrantRepository
 * @covers \SocialDispatch\Grants\GrantService
 * @covers \SocialDispatch\Access\TargetAuthorizer
 * @covers \SocialDispatch\Queue\ActionSchedulerQueue
 * @covers \SocialDispatch\Audit\AuditLog
 */
final class CoreFlowTest extends IntegrationTestCase {

	/**
	 * Threat 14: credentials are stored encrypted, decrypt for their own row, and are wiped on disconnect.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_credentials_are_encrypted_and_wiped(): void {
		$wpdb   = Schema::db();
		$id     = $this->account();
		$stored = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT credentials FROM %i WHERE id = %d', Schema::accounts(), $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test read.

		$this->assertStringStartsWith( 'sd1:', $stored );
		$this->assertStringNotContainsString( 'EAAtesttoken', $stored );
		$credentials = Plugin::instance()->accounts()->credentials( $id );
		$this->assertNotNull( $credentials );
		$this->assertSame( '{"token":"EAAtesttokenpage-1"}', $credentials->reveal() );

		$again = $this->account();
		$this->assertSame( $id, $again, 'Reconnecting keeps the account ID.' );

		Plugin::instance()->accounts()->disconnect( $id );
		$account = Plugin::instance()->accounts()->find( $id );
		$this->assertNotNull( $account );
		$this->assertSame( Account::DISCONNECTED, $account->status );
		$this->assertNull( Plugin::instance()->accounts()->credentials( $id ) );
		$this->assertSame( array( 'id', 'platform', 'label', 'remote_name', 'status' ), array_keys( $account->to_public_array() ) );
	}

	/**
	 * End to end: author drafts and submits, an approver approves, the send job is queued, the job claims it.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_draft_submit_approve_and_claim(): void {
		$account  = $this->account();
		$author   = self::factory()->user->create( array( 'role' => 'author' ) );
		$approver = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->grant( $account, 'role', 'author', 'create' );
		$this->grant( $account, 'user', (string) $approver, 'approve' );

		$post     = self::factory()->post->create(
			array(
				'post_author' => $author,
				'post_title'  => 'Hello world',
			)
		);
		$workflow = Plugin::instance()->workflow();

		$created = $workflow->create( $post, $account, $author, 'Author' );
		$this->assertTrue( $created->is_ok() );
		$this->assertNotNull( $created->target );
		$id = $created->target->id;

		$this->assertSame( Outcome::CONFLICT, $workflow->create( $post, $account, $author, 'Author' )->status );
		$this->assertTrue( $workflow->edit_content( $id, $author, array( 'text' => 'Custom text' ) )->is_ok() );
		$this->assertTrue( $workflow->apply( $id, Transition::Submit, $author )->is_ok() );

		$this->assertSame( Outcome::DENIED, $workflow->apply( $id, Transition::Approve, $author )->status, 'Authors cannot approve.' );
		$this->assertTrue( $workflow->apply( $id, Transition::Approve, $approver )->is_ok() );

		$target = Plugin::instance()->targets()->find( $id );
		$this->assertNotNull( $target );
		$this->assertSame( State::Scheduled, $target->state );
		$this->assertSame( 'approve', $target->authorized_via );
		$this->assertSame( array( 'text' => 'Custom text' ), $target->override );
		$this->assertTrue( as_has_scheduled_action( ActionSchedulerQueue::SEND, array( $id, $approver ), ActionSchedulerQueue::GROUP ) );

		$this->assertTrue( $workflow->begin_send( $id )->is_ok() );
		$claimed = Plugin::instance()->targets()->find( $id );
		$this->assertNotNull( $claimed );
		$this->assertSame( State::Sending, $claimed->state );
		$this->assertSame( Outcome::INVALID_STATE, $workflow->begin_send( $id )->status, 'A duplicate job exits quietly.' );

		$events = array_column( $this->audit_events(), 'event' );
		foreach ( array( 'grant.add', 'target.create', 'target.edit_content', 'target.submit', 'target.approve', 'target.claim' ) as $event ) {
			$this->assertContains( $event, $events );
		}
	}

	/**
	 * Rule T6: withdrawing a scheduled target cancels its queued send.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_withdraw_cancels_the_send_job(): void {
		$account = $this->account();
		$sender  = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->grant( $account, 'user', (string) $sender, 'send' );
		$post     = self::factory()->post->create( array( 'post_author' => $sender ) );
		$workflow = Plugin::instance()->workflow();

		$created = $workflow->create( $post, $account, $sender, 'Sender' );
		$this->assertNotNull( $created->target );
		$id = $created->target->id;
		$this->assertTrue( $workflow->apply( $id, Transition::Send, $sender, array( 'scheduled_at' => time() + DAY_IN_SECONDS ) )->is_ok() );
		$this->assertTrue( as_has_scheduled_action( ActionSchedulerQueue::SEND, array( $id, $sender ), ActionSchedulerQueue::GROUP ) );

		$this->assertTrue( $workflow->apply( $id, Transition::Withdraw, $sender )->is_ok() );
		$this->assertFalse( as_has_scheduled_action( ActionSchedulerQueue::SEND, array( $id, $sender ), ActionSchedulerQueue::GROUP ) );
	}

	/**
	 * Example 13: an approver who lost Approve before the job ran sends the target back to pending.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_revoked_approver_returns_target_to_pending(): void {
		$account  = $this->account();
		$author   = self::factory()->user->create( array( 'role' => 'author' ) );
		$approver = self::factory()->user->create( array( 'role' => 'editor' ) );
		$admin    = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->grant( $account, 'user', (string) $author, 'create' );
		$this->grant( $account, 'user', (string) $approver, 'approve' );
		$post     = self::factory()->post->create( array( 'post_author' => $author ) );
		$workflow = Plugin::instance()->workflow();

		$created = $workflow->create( $post, $account, $author, 'Author' );
		$this->assertNotNull( $created->target );
		$id = $created->target->id;
		$workflow->apply( $id, Transition::Submit, $author );
		$workflow->apply( $id, Transition::Approve, $approver );

		$this->assertTrue( Plugin::instance()->grant_service()->revoke( $admin, $account, 'user', (string) $approver, 'approve' ) );
		$this->assertTrue( $workflow->begin_send( $id )->is_ok() );

		$target = Plugin::instance()->targets()->find( $id );
		$this->assertNotNull( $target );
		$this->assertSame( State::PendingApproval, $target->state );
		$this->assertNull( $target->authorized_by );
	}

	/**
	 * Threat 19: pruning removes only old entries and records itself.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_audit_prune(): void {
		$wpdb  = Schema::db();
		$audit = Plugin::instance()->audit();
		$audit->log( 'test.old', 'ok', 0, null, null, null );
		$audit->log( 'test.new', 'ok', 0, null, null, null, array( 'access_token' => 'EAAsecret' ) );
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET created_at = %s WHERE event = %s', Schema::audit_log(), Schema::to_datetime( time() - 40 * DAY_IN_SECONDS ), 'test.old' ) ?? '' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test setup.

		$this->assertSame( 1, $audit->prune( 30 ) );
		$this->assertSame( array( 'test.new', 'audit.prune' ), array_column( $this->audit_events(), 'event' ) );

		$context = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT context FROM %i WHERE event = %s', Schema::audit_log(), 'test.new' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test read.
		$this->assertStringNotContainsString( 'EAAsecret', $context );
	}

	/**
	 * Threat 19: the details of one entry stay small whoever wrote them. A long text is cut and marked, a level holds a fixed number of details, and what nests too deep is left out.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_audit_details_are_bounded(): void {
		$wpdb = Schema::db();
		$long = str_repeat( 'né ', 400 );
		$many = array();
		for ( $i = 0; $i < AuditLog::DETAILS_MAX + 10; $i++ ) {
			$many[ 'detail_' . $i ] = $i;
		}

		Plugin::instance()->audit()->log(
			'test.bounds',
			'ok',
			0,
			null,
			null,
			null,
			array(
				'long'                 => $long,
				'exact'                => str_repeat( 'a ', AuditLog::TEXT_MAX / 2 ),
				'deep'                 => array(
					'two' => array(
						'three' => array( 'four' => 'too deep' ),
						'kept'  => 'yes',
					),
				),
				str_repeat( 'k', 100 ) => 'under a long name',
				'many'                 => $many,
				'number'               => 7,
				'flag'                 => true,
				'none'                 => null,
			)
		);

		$context = json_decode( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT context FROM %i WHERE event = %s', Schema::audit_log(), 'test.bounds' ) ), true ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test read.
		$this->assertIsArray( $context );
		$this->assertSame( mb_substr( $long, 0, AuditLog::TEXT_MAX ) . '…', $context['long'] ?? null );
		$this->assertSame( str_repeat( 'a ', AuditLog::TEXT_MAX / 2 ), $context['exact'] ?? null, 'A text of exactly the limit is kept whole.' );
		$this->assertSame( array( 'two' => array( 'kept' => 'yes' ) ), $context['deep'] ?? null );
		$this->assertSame( 'under a long name', $context[ str_repeat( 'k', 64 ) ] ?? null );
		$this->assertSame( array_slice( $many, 0, AuditLog::DETAILS_MAX, true ), $context['many'] ?? null );
		$this->assertSame( 7, $context['number'] ?? null );
		$this->assertTrue( $context['flag'] ?? null );
		$this->assertArrayHasKey( 'none', $context );
		$this->assertNull( $context['none'] );
	}

	/**
	 * Example 17: deleting a user orphans their targets and removes their user grants.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_deleted_user(): void {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		$account = $this->account();
		$author  = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->grant( $account, 'user', (string) $author, 'create' );
		$post    = self::factory()->post->create( array( 'post_author' => $author ) );
		$created = Plugin::instance()->workflow()->create( $post, $account, $author, 'Gone Author' );
		$this->assertNotNull( $created->target );

		wp_delete_user( $author );

		$target = Plugin::instance()->targets()->find( $created->target->id );
		$this->assertNotNull( $target );
		$this->assertSame( 0, $target->author_id );
		$this->assertSame( 'Gone Author', $target->author_name );
		$this->assertSame( array(), Plugin::instance()->grants()->grants_for_account( $account ) );
	}
}
