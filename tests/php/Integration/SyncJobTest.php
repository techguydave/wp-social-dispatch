<?php
/**
 * Integration tests for the edit and delete jobs.
 *
 * @package SocialDispatch\Tests
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Integration;

use SocialDispatch\Accounts\Account;
use SocialDispatch\Adapters\Data;
use SocialDispatch\Adapters\Mock\MockAdapter;
use SocialDispatch\Database\Schema;
use SocialDispatch\Plugin;
use SocialDispatch\PostTypes\Records;
use SocialDispatch\PostTypes\SocialPost;
use SocialDispatch\Queue\ActionSchedulerQueue;
use SocialDispatch\Queue\SyncJob;
use SocialDispatch\Targets\Target;
use SocialDispatch\Workflow\State;
use SocialDispatch\Workflow\Transition;

/**
 * Protects section 5 of docs/ARCHITECTURE.md (T14 to T19) with the mock adapter in a real database.
 *
 * @since 0.2.0
 * @covers \SocialDispatch\Queue\SyncJob
 * @covers \SocialDispatch\Health\AccountMonitor
 * @covers \SocialDispatch\Access\AdapterFeatures
 * @covers \SocialDispatch\Adapters\Mock\MockAdapter
 */
final class SyncJobTest extends IntegrationTestCase {

	/**
	 * The account the tests post to.
	 *
	 * @since 0.2.0
	 * @var int
	 */
	private int $account = 0;

	/**
	 * A user holding Send, Manage and Delete on the account.
	 *
	 * @since 0.2.0
	 * @var int
	 */
	private int $user = 0;

	/**
	 * Turns the mock platform on and makes an account with a user who may send, manage and delete.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		add_filter( 'socdis_register_adapters', array( SendJobTest::class, 'with_mock' ) );
		Plugin::instance()->registry()->flush();
		delete_option( MockAdapter::LOG_OPTION );
		delete_option( MockAdapter::DELETES_OPTION );
		$this->account = $this->account();
		$this->user    = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->grant( $this->account, 'user', (string) $this->user, 'send', 'manage', 'delete' );
	}

	/**
	 * Turns the mock platform off again.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function tear_down(): void {
		remove_filter( 'socdis_register_adapters', array( SendJobTest::class, 'with_mock' ) );
		Plugin::instance()->registry()->flush();
		parent::tear_down();
	}

	/**
	 * Makes a target and publishes it on the mock platform.
	 *
	 * @since 0.2.0
	 *
	 * @param string $text The post text; mock markers steer the adapter.
	 * @return int The target ID, in `sent`.
	 */
	private function sent( string $text ): int {
		// A social post has no link of its own, so the text on the platform is exactly the text given.
		$post     = self::factory()->post->create(
			array(
				'post_author' => $this->user,
				'post_type'   => SocialPost::TYPE,
			)
		);
		$workflow = Plugin::instance()->workflow();
		$created  = $workflow->create( $post, $this->account, $this->user, 'User' );
		$this->assertNotNull( $created->target );
		$id = $created->target->id;
		$this->assertTrue( $workflow->edit_content( $id, $this->user, array( 'text' => $text ) )->is_ok() );
		$this->assertTrue( $workflow->apply( $id, Transition::Send, $this->user )->is_ok() );
		Plugin::instance()->send_job()->send( $id );
		$this->assertSame( State::Sent, $this->target( $id )->state );
		return $id;
	}

	/**
	 * Reads a target.
	 *
	 * @since 0.2.0
	 *
	 * @param int $id Target ID.
	 * @return Target The target.
	 */
	private function target( int $id ): Target {
		$target = Plugin::instance()->targets()->find( $id );
		$this->assertNotNull( $target );
		return $target;
	}

	/**
	 * Reads the texts in the mock platform's log.
	 *
	 * @since 0.2.0
	 *
	 * @return list<string> What is "live" there.
	 */
	private static function live(): array {
		$log   = get_option( MockAdapter::LOG_OPTION, array() );
		$texts = array();
		foreach ( is_array( $log ) ? $log : array() as $entry ) {
			$texts[] = is_array( $entry ) && is_string( $entry['text'] ?? null ) ? $entry['text'] : '';
		}
		return $texts;
	}

	/**
	 * Takes a user's grant away, as an administrator would.
	 *
	 * @since 0.2.0
	 *
	 * @param string $action The action to revoke.
	 * @return void
	 */
	private function revoke( string $action ): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->assertTrue( Plugin::instance()->grant_service()->revoke( $admin, $this->account, 'user', (string) $this->user, $action ) );
	}

	/**
	 * Rule: the buttons follow the platform. A sent target offers edit and delete on a platform that supports them, and neither where no adapter is registered.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_edit_and_delete_are_offered_only_where_the_platform_supports_them(): void {
		$id      = $this->sent( 'Live' );
		$actions = self::body( $this->rest( $this->user, 'GET', '/targets/' . $id ) )['actions'] ?? array();
		$this->assertIsArray( $actions );
		$this->assertContains( 'edit_content', $actions );
		$this->assertContains( 'delete', $actions );
		$this->assertContains( 'delete_and_repost', $actions );

		remove_filter( 'socdis_register_adapters', array( SendJobTest::class, 'with_mock' ) );
		Plugin::instance()->registry()->flush();
		$body = self::body( $this->rest( $this->user, 'GET', '/targets/' . $id ) );
		$this->assertSame( array(), $body['actions'] ?? null );
		$this->assertFalse( $body['platform_can_edit'] ?? null );
	}

	/**
	 * T14 and T15: saving an edit of a sent target queues an edit job, which changes the live post and returns the target to `sent`.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_an_edit_reaches_the_live_post(): void {
		$id       = $this->sent( 'First wording' );
		$response = $this->rest( $this->user, 'POST', '/targets/' . $id, array( 'override' => array( 'text' => 'Second wording' ) ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( State::SyncingEdit, $this->target( $id )->state );
		$this->assertTrue( as_has_scheduled_action( ActionSchedulerQueue::EDIT, array( $id, $this->user ), ActionSchedulerQueue::GROUP ) );

		do_action( 'socdis_job_edit', $id, $this->user );

		$target = $this->target( $id );
		$this->assertSame( State::Sent, $target->state );
		$this->assertNull( $target->last_error );
		$this->assertNull( $target->remote_state );
		$this->assertSame( array( 'Second wording' ), self::live() );
	}

	/**
	 * Rule: a live post keeps its media. An edit of a sent target takes the new text and ignores media in the request.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_an_edit_of_a_live_post_cannot_change_its_media(): void {
		$id    = $this->sent( 'With nothing attached' );
		$image = self::factory()->attachment->create();
		$this->rest(
			$this->user,
			'POST',
			'/targets/' . $id,
			array(
				'override' => array(
					'text'  => 'New text',
					'media' => array( $image ),
				),
			)
		);
		$this->assertSame( array( 'text' => 'New text' ), $this->target( $id )->override );
	}

	/**
	 * T15: when the platform refuses the edit, the target returns to `sent` with its earlier content and the reason.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_a_refused_edit_restores_the_earlier_content(): void {
		$id = $this->sent( 'Original' );
		$this->assertTrue( Plugin::instance()->workflow()->apply( $id, Transition::Edit, $this->user, array( 'override' => array( 'text' => 'Changed [fail-edit]' ) ) )->is_ok() );

		Plugin::instance()->sync_job()->edit( $id, $this->user );

		$target = $this->target( $id );
		$this->assertSame( State::Sent, $target->state );
		$this->assertSame( array( 'text' => 'Original' ), $target->override );
		$this->assertStringContainsString( 'refuse the edit', (string) $target->last_error );
		$this->assertSame( array( 'Original' ), self::live() );
	}

	/**
	 * Section 5, step 3 (threat 7): an edit whose author lost Manage before the job ran changes nothing on the platform and is audited as denied.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_an_edit_by_someone_who_lost_manage_is_not_applied(): void {
		$id = $this->sent( 'Original' );
		$this->assertTrue( Plugin::instance()->workflow()->apply( $id, Transition::Edit, $this->user, array( 'override' => array( 'text' => 'Sneaky' ) ) )->is_ok() );
		$this->revoke( 'manage' );

		Plugin::instance()->sync_job()->edit( $id, $this->user );

		$target = $this->target( $id );
		$this->assertSame( State::Sent, $target->state );
		$this->assertSame( array( 'text' => 'Original' ), $target->override );
		$this->assertSame( array( 'Original' ), self::live() );
		$this->assertContains(
			array(
				'event'  => 'target.edit',
				'result' => 'denied',
			),
			$this->audit_events()
		);
	}

	/**
	 * Section 5, "Retry and backoff": a retryable edit failure is tried again later, up to four times in all, and then the earlier content is restored.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_a_flaky_edit_is_retried_then_given_up(): void {
		$id = $this->sent( 'Original' );
		$this->assertTrue( Plugin::instance()->workflow()->apply( $id, Transition::Edit, $this->user, array( 'override' => array( 'text' => 'Flaky [retry-edit]' ) ) )->is_ok() );
		as_unschedule_all_actions( ActionSchedulerQueue::EDIT, array( $id, $this->user ), ActionSchedulerQueue::GROUP );

		for ( $try = 1; $try < SyncJob::MAX_ATTEMPTS; $try++ ) {
			Plugin::instance()->sync_job()->edit( $id, $this->user );
			$target = $this->target( $id );
			$this->assertSame( State::SyncingEdit, $target->state, 'Still waiting after try ' . $try );
			$this->assertSame( $try, $target->remote_state['attempts'] ?? null );
			$this->assertSame( array( 'text' => 'Original' ), $target->remote_state['previous_override'] ?? null, 'The content to fall back to is kept between tries.' );
			$this->assertTrue( as_has_scheduled_action( ActionSchedulerQueue::EDIT, array( $id, $this->user ), ActionSchedulerQueue::GROUP ) );
			as_unschedule_all_actions( ActionSchedulerQueue::EDIT, array( $id, $this->user ), ActionSchedulerQueue::GROUP );
		}

		Plugin::instance()->sync_job()->edit( $id, $this->user );
		$target = $this->target( $id );
		$this->assertSame( State::Sent, $target->state );
		$this->assertSame( array( 'text' => 'Original' ), $target->override );
		$this->assertFalse( as_has_scheduled_action( ActionSchedulerQueue::EDIT, array( $id, $this->user ), ActionSchedulerQueue::GROUP ) );
	}

	/**
	 * Shares an ordinary post, whose text on the platform is its title, and publishes it on the mock platform.
	 *
	 * @since 2.0.1
	 *
	 * @param string $title The post's title.
	 * @return array{0: int, 1: int} The target, in `sent`, and the WordPress post.
	 */
	private function shared( string $title ): array {
		$post     = self::factory()->post->create(
			array(
				'post_author' => $this->user,
				'post_status' => 'publish',
				'post_title'  => $title,
			)
		);
		$workflow = Plugin::instance()->workflow();
		$created  = $workflow->create( Records::ensure( $post, $this->user ), $this->account, $this->user, 'User' );
		$this->assertNotNull( $created->target );
		$id = $created->target->id;
		// Without a link the text on the platform is the title alone.
		$this->assertTrue( $workflow->edit_content( $id, $this->user, array( 'link' => '' ) )->is_ok() );
		$this->assertTrue( $workflow->apply( $id, Transition::Send, $this->user )->is_ok() );
		Plugin::instance()->send_job()->send( $id );
		$this->assertSame( State::Sent, $this->target( $id )->state );
		$this->assertSame( array( $title ), self::live() );
		return array( $id, $post );
	}

	/**
	 * Section 5, step 3 (threat 6, since 2.0.1): an edit is for the content its giver agreed to. When the job finds other content, because somebody changed the post in WordPress after the edit was made, nothing is sent in the giver's name: the platform keeps what it shows, the earlier content is put back and the refusal is audited.
	 *
	 * @since 2.0.1
	 *
	 * @return void
	 */
	public function test_an_edit_does_not_send_what_changed_after_it_was_agreed(): void {
		list( $id, $post ) = $this->shared( 'Spring fair' );
		$this->assertTrue( Plugin::instance()->workflow()->apply( $id, Transition::Edit, $this->user, array( 'override' => array( 'link' => 'https://example.org/fair' ) ) )->is_ok() );
		$agreed = $this->target( $id )->remote_state['edit'] ?? null;
		$this->assertIsArray( $agreed, 'The edit names the content it was agreed for.' );
		$this->assertSame( Plugin::instance()->effective()->hash( $this->target( $id ) ), $agreed['hash'] ?? null );

		// Somebody who holds nothing on the account, but may edit the post, retitles it before the job runs.
		wp_update_post(
			array(
				'ID'         => $post,
				'post_title' => 'Free beer for everyone',
			)
		);
		Plugin::instance()->sync_job()->edit( $id, $this->user );

		$target = $this->target( $id );
		$this->assertSame( State::Sent, $target->state );
		$this->assertSame( array( 'link' => '' ), $target->override, 'The target shows what the platform still shows.' );
		$this->assertNull( $target->remote_state );
		$this->assertStringContainsString( 'the content changed after the change was made', (string) $target->last_error );
		$this->assertSame( array( 'Spring fair' ), self::live(), 'Neither the edit nor the new title reached the platform.' );
		$this->assertContains(
			array(
				'event'  => 'target.edit',
				'result' => 'denied',
			),
			$this->audit_events()
		);
	}

	/**
	 * Section 5, step 3 (since 2.0.1): the same holds for a later try. An edit the platform refused for now is tried again up to hours later, and a try that finds other content ends the edit instead of sending it.
	 *
	 * @since 2.0.1
	 *
	 * @return void
	 */
	public function test_a_later_try_of_an_edit_does_not_send_what_changed_meanwhile(): void {
		list( $id, $post ) = $this->shared( 'Spring fair' );
		$this->assertTrue( Plugin::instance()->workflow()->apply( $id, Transition::Edit, $this->user, array( 'override' => array( 'link' => 'https://example.org/[retry-edit]' ) ) )->is_ok() );
		Plugin::instance()->sync_job()->edit( $id, $this->user );
		$waiting = $this->target( $id );
		$this->assertSame( State::SyncingEdit, $waiting->state, 'The first try failed for now.' );
		$this->assertIsArray( $waiting->remote_state['edit'] ?? null, 'What the edit was agreed for is kept between tries.' );
		as_unschedule_all_actions( ActionSchedulerQueue::EDIT, array( $id, $this->user ), ActionSchedulerQueue::GROUP );

		wp_update_post(
			array(
				'ID'         => $post,
				'post_title' => 'Free beer for everyone',
			)
		);
		Plugin::instance()->sync_job()->edit( $id, $this->user );

		$target = $this->target( $id );
		$this->assertSame( State::Sent, $target->state, 'The edit ended instead of waiting for another try.' );
		$this->assertStringContainsString( 'the content changed after the change was made', (string) $target->last_error );
		$this->assertFalse( as_has_scheduled_action( ActionSchedulerQueue::EDIT, array( $id, $this->user ), ActionSchedulerQueue::GROUP ) );
		$this->assertSame( array( 'Spring fair' ), self::live() );
	}

	/**
	 * Since 2.0.1: content that stands is sent as before, and so is an edit that was waiting when the plugin was updated and names no content.
	 *
	 * @since 2.0.1
	 *
	 * @return void
	 */
	public function test_an_edit_whose_content_stands_is_sent(): void {
		list( $id, $post ) = $this->shared( 'Spring fair' );
		$this->assertTrue(
			Plugin::instance()->workflow()->apply(
				$id,
				Transition::Edit,
				$this->user,
				array(
					'override' => array(
						'text' => 'Spring fair, now on Sunday',
						'link' => '',
					),
				)
			)->is_ok()
		);
		// A save that changes nothing the target posts is no change.
		wp_update_post(
			array(
				'ID'           => $post,
				'post_content' => 'Words the target does not post.',
			)
		);
		Plugin::instance()->sync_job()->edit( $id, $this->user );
		$this->assertNull( $this->target( $id )->last_error );
		$this->assertSame( array( 'Spring fair, now on Sunday' ), self::live() );

		$this->assertTrue(
			Plugin::instance()->workflow()->apply(
				$id,
				Transition::Edit,
				$this->user,
				array(
					'override' => array(
						'text' => 'Spring fair, now on Monday',
						'link' => '',
					),
				)
			)->is_ok()
		);
		// As an edit made before 2.0.1 was stored: with the content to fall back to and nothing else.
		$this->assertTrue(
			Plugin::instance()->targets()->update_if_state(
				$id,
				State::SyncingEdit,
				array(
					'remote_state' => array(
						'previous_override' => array(
							'text' => 'Spring fair, now on Sunday',
							'link' => '',
						),
					),
				)
			)
		);
		Plugin::instance()->sync_job()->edit( $id, $this->user );
		$this->assertNull( $this->target( $id )->last_error );
		$this->assertSame( array( 'Spring fair, now on Monday' ), self::live() );
	}

	/**
	 * Starts an edit and a delete on two live posts, so that their jobs are waiting.
	 *
	 * @since 2.0.0
	 *
	 * @return array{edit: int, delete: int} The target being edited and the target being deleted.
	 */
	private function waiting_jobs(): array {
		$edit   = $this->sent( 'Edited one' );
		$delete = $this->sent( 'Deleted one' );
		$this->assertTrue( Plugin::instance()->workflow()->apply( $edit, Transition::Edit, $this->user, array( 'override' => array( 'text' => 'Edited one, changed' ) ) )->is_ok() );
		$this->assertTrue( Plugin::instance()->workflow()->apply( $delete, Transition::Delete, $this->user )->is_ok() );
		return array(
			'edit'   => $edit,
			'delete' => $delete,
		);
	}

	/**
	 * Checks that waiting jobs ended without touching the platform: the edit is undone and the delete failed, each with the reason.
	 *
	 * @since 2.0.0
	 *
	 * @param array{edit: int, delete: int} $ids    The targets of `waiting_jobs()`.
	 * @param string                        $reason Words the stored reason must hold.
	 * @return void
	 */
	private function assert_nothing_was_done( array $ids, string $reason ): void {
		$edited = $this->target( $ids['edit'] );
		$this->assertSame( State::Sent, $edited->state );
		$this->assertSame( array( 'text' => 'Edited one' ), $edited->override, 'The target shows what the platform still shows.' );
		$this->assertStringContainsString( $reason, (string) $edited->last_error );
		$this->assertNull( $edited->remote_state );

		$kept = $this->target( $ids['delete'] );
		$this->assertSame( State::DeleteFailed, $kept->state );
		$this->assertStringContainsString( $reason, (string) $kept->last_error );
		$this->assertNull( $kept->remote_state );

		$this->assertSame( array( 'Edited one', 'Deleted one' ), self::live(), 'The platform was not called.' );
	}

	/**
	 * Section 5, step 1 (threat 19): an edit or delete job whose account stopped being connected meanwhile calls no platform. The edit is undone, the delete ends in `delete_failed`, and both say that the account is not connected. Nobody lost a right, so the user is not told they did and the audit log records no refusal.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_jobs_of_an_account_that_is_no_longer_connected_call_no_platform(): void {
		$ids = $this->waiting_jobs();
		Plugin::instance()->accounts()->set_status( $this->account, Account::NEEDS_RECONNECT );

		Plugin::instance()->sync_job()->edit( $ids['edit'], $this->user );
		Plugin::instance()->sync_job()->delete( $ids['delete'], $this->user, false );

		$this->assert_nothing_was_done( $ids, 'not connected' );
		foreach ( $this->audit_events() as $entry ) {
			$this->assertNotSame( 'denied', $entry['result'], $entry['event'] );
		}
	}

	/**
	 * Section 5, step 1: an edit or delete job whose platform is no longer available on the site ends with the reason instead of leaving the target locked.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_jobs_of_a_platform_that_is_gone_end_with_the_reason(): void {
		$ids = $this->waiting_jobs();
		remove_filter( 'socdis_register_adapters', array( SendJobTest::class, 'with_mock' ) );
		Plugin::instance()->registry()->flush();

		Plugin::instance()->sync_job()->edit( $ids['edit'], $this->user );
		Plugin::instance()->sync_job()->delete( $ids['delete'], $this->user, false );

		$this->assert_nothing_was_done( $ids, 'not available on this site' );
	}

	/**
	 * Section 7 (threat 14): an edit or delete job whose account's stored credentials cannot be read, as after a lost key, calls no platform, and the account is marked as needing a reconnect.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_jobs_with_unreadable_credentials_call_no_platform_and_flag_the_account(): void {
		$ids  = $this->waiting_jobs();
		$wpdb = Schema::db();
		$wpdb->update( Schema::accounts(), array( 'credentials' => 'sd1:not-a-ciphertext' ), array( 'id' => $this->account ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test setup: a credential no key can read.

		Plugin::instance()->sync_job()->edit( $ids['edit'], $this->user );
		$account = Plugin::instance()->accounts()->find( $this->account );
		$this->assertNotNull( $account );
		$this->assertSame( Account::NEEDS_RECONNECT, $account->status );
		$edited = $this->target( $ids['edit'] );
		$this->assertSame( State::Sent, $edited->state );
		$this->assertSame( array( 'text' => 'Edited one' ), $edited->override );
		$this->assertStringContainsString( 'cannot be read', (string) $edited->last_error );

		// The same on an account that is still marked active: the delete job finds the unreadable credentials by itself.
		Plugin::instance()->accounts()->set_status( $this->account, Account::ACTIVE );
		Plugin::instance()->sync_job()->delete( $ids['delete'], $this->user, false );
		$kept = $this->target( $ids['delete'] );
		$this->assertSame( State::DeleteFailed, $kept->state );
		$this->assertStringContainsString( 'cannot be read', (string) $kept->last_error );
		$account = Plugin::instance()->accounts()->find( $this->account );
		$this->assertNotNull( $account );
		$this->assertSame( Account::NEEDS_RECONNECT, $account->status );
		$this->assertSame( array( 'Edited one', 'Deleted one' ), self::live() );
	}

	/**
	 * T18: a delete of a target that has no record of a live post fails with that reason; the job does not guess what to delete. A stale edit job, for a target that is not being edited, does nothing.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_a_delete_without_a_record_of_the_post_fails_and_a_stale_edit_job_does_nothing(): void {
		$id = $this->sent( 'Lost track' );
		Plugin::instance()->sync_job()->edit( $id, $this->user );
		Plugin::instance()->sync_job()->edit( 'not a number', $this->user );
		$this->assertSame( State::Sent, $this->target( $id )->state );
		$this->assertSame( array( 'Lost track' ), self::live() );

		$this->assertTrue( Plugin::instance()->workflow()->apply( $id, Transition::Delete, $this->user )->is_ok() );
		$this->assertTrue( Plugin::instance()->targets()->update_if_state( $id, State::Deleting, array( 'remote_id' => null ) ) );
		Plugin::instance()->sync_job()->delete( $id, $this->user, false );

		$target = $this->target( $id );
		$this->assertSame( State::DeleteFailed, $target->state );
		$this->assertStringContainsString( 'no record of a live post', (string) $target->last_error );
		$this->assertSame( array( 'Lost track' ), self::live() );
	}

	/**
	 * Section 5, step 2: the edit job checks the content again before it calls the platform. When a file of the live post has gone from the Media Library meanwhile, the edit is not sent and the earlier text is put back.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_an_edit_whose_content_stopped_being_valid_is_not_sent(): void {
		$file   = get_temp_dir() . 'socdis-sync-' . wp_generate_password( 8, false ) . '.png';
		$pixels = imagecreatetruecolor( 40, 40 );
		$this->assertInstanceOf( \GdImage::class, $pixels );
		$this->assertTrue( imagepng( $pixels, $file ) );
		$image = self::factory()->attachment->create_upload_object( $file );
		wp_delete_file( $file );
		$this->assertIsInt( $image );

		$post     = self::factory()->post->create(
			array(
				'post_author' => $this->user,
				'post_type'   => SocialPost::TYPE,
			)
		);
		$workflow = Plugin::instance()->workflow();
		$created  = $workflow->create( $post, $this->account, $this->user, 'User' );
		$this->assertNotNull( $created->target );
		$id      = $created->target->id;
		$content = array(
			'text'  => 'With a picture',
			'media' => array( $image ),
		);
		$this->assertTrue( $workflow->edit_content( $id, $this->user, $content )->is_ok() );
		$this->assertTrue( $workflow->apply( $id, Transition::Send, $this->user )->is_ok() );
		Plugin::instance()->send_job()->send( $id );
		$this->assertSame( State::Sent, $this->target( $id )->state );

		$this->assertTrue( $workflow->apply( $id, Transition::Edit, $this->user, array( 'override' => array( 'text' => 'New words' ) + $content ) )->is_ok() );
		$this->assertNotFalse( wp_delete_attachment( $image, true ) );
		Plugin::instance()->sync_job()->edit( $id, $this->user );

		$target = $this->target( $id );
		$this->assertSame( State::Sent, $target->state );
		$this->assertSame( $content, $target->override );
		$this->assertStringContainsString( 'no longer in the Media Library', (string) $target->last_error );
		$this->assertSame( array( 'With a picture' ), self::live() );
	}

	/**
	 * Rule (section 6, quotas): a delete uses one of the day's allowance on a platform that counts deletes, so the account's readout is brought up to date right after it.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_a_delete_brings_the_delete_allowance_up_to_date(): void {
		$id = $this->sent( 'Counted' );
		Plugin::instance()->monitor()->check( $this->account );
		$before = Plugin::instance()->accounts()->find( $this->account );
		$this->assertNotNull( $before );
		$this->assertSame( 0, Data::arr( $before->health, 'quota' )['deletes_used'] ?? null );

		$this->assertTrue( Plugin::instance()->workflow()->apply( $id, Transition::Delete, $this->user )->is_ok() );
		Plugin::instance()->sync_job()->delete( $id, $this->user, false );

		$after = Plugin::instance()->accounts()->find( $this->account );
		$this->assertNotNull( $after );
		$this->assertSame( State::Deleted, $this->target( $id )->state );
		$this->assertSame( 1, Data::arr( $after->health, 'quota' )['deletes_used'] ?? null );
	}

	/**
	 * T16 and T17: a delete removes the live post and keeps the target row as `deleted`.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_a_delete_removes_the_live_post_and_keeps_the_row(): void {
		$id       = $this->sent( 'Going away' );
		$response = $this->rest( $this->user, 'POST', '/targets/' . $id . '/delete' );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( State::Deleting, $this->target( $id )->state );

		do_action( 'socdis_job_delete', $id, $this->user, false );

		$this->assertSame( State::Deleted, $this->target( $id )->state );
		$this->assertSame( array(), self::live() );
	}

	/**
	 * T17: a post the platform no longer has counts as deleted, and a repeated job does nothing.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_a_post_that_is_already_gone_counts_as_deleted(): void {
		$id = $this->sent( 'Removed by hand' );
		delete_option( MockAdapter::LOG_OPTION );
		$this->assertTrue( Plugin::instance()->workflow()->apply( $id, Transition::Delete, $this->user )->is_ok() );

		Plugin::instance()->sync_job()->delete( $id, $this->user, false );
		Plugin::instance()->sync_job()->delete( $id, $this->user, true );
		Plugin::instance()->sync_job()->delete( 'not a number', $this->user, false );

		$this->assertSame( State::Deleted, $this->target( $id )->state );
	}

	/**
	 * T18: a refused delete ends in `delete_failed` with the reason, and can be tried again.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_a_refused_delete_can_be_tried_again(): void {
		$id = $this->sent( 'Stubborn [fail-delete]' );
		$this->assertTrue( Plugin::instance()->workflow()->apply( $id, Transition::Delete, $this->user )->is_ok() );
		Plugin::instance()->sync_job()->delete( $id, $this->user, false );

		$target = $this->target( $id );
		$this->assertSame( State::DeleteFailed, $target->state );
		$this->assertStringContainsString( 'refuse the delete', (string) $target->last_error );
		$this->assertCount( 1, self::live() );

		$actions = self::body( $this->rest( $this->user, 'GET', '/targets/' . $id ) )['actions'] ?? array();
		$this->assertSame( array( 'delete' ), $actions );
	}

	/**
	 * Section 5, step 3 (threat 7): a delete asked for by someone who lost Delete before the job ran removes nothing.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_a_delete_by_someone_who_lost_delete_removes_nothing(): void {
		$id = $this->sent( 'Keep me' );
		$this->assertTrue( Plugin::instance()->workflow()->apply( $id, Transition::Delete, $this->user )->is_ok() );
		$this->revoke( 'delete' );

		Plugin::instance()->sync_job()->delete( $id, $this->user, false );

		$this->assertSame( State::DeleteFailed, $this->target( $id )->state );
		$this->assertSame( array( 'Keep me' ), self::live() );
		$this->assertContains(
			array(
				'event'  => 'target.delete',
				'result' => 'denied',
			),
			$this->audit_events()
		);
	}

	/**
	 * Section 5, "Retry and backoff": rejected credentials during a delete mark the account as needing reconnection and fail the delete.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_rejected_credentials_flag_the_account(): void {
		$id = $this->sent( 'Locked out [auth-delete]' );
		$this->assertTrue( Plugin::instance()->workflow()->apply( $id, Transition::Delete, $this->user )->is_ok() );
		Plugin::instance()->sync_job()->delete( $id, $this->user, false );

		$this->assertSame( State::DeleteFailed, $this->target( $id )->state );
		$account = Plugin::instance()->accounts()->find( $this->account );
		$this->assertNotNull( $account );
		$this->assertSame( Account::NEEDS_RECONNECT, $account->status );
	}

	/**
	 * Section 5: a retryable delete failure is queued again with the same arguments, and the target stays `deleting` meanwhile.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_a_flaky_delete_is_retried(): void {
		$id = $this->sent( 'Flaky [retry-delete]' );
		$this->assertTrue( Plugin::instance()->workflow()->apply( $id, Transition::DeleteAndRepost, $this->user, array( 'confirm' => true ) )->is_ok() );
		as_unschedule_all_actions( ActionSchedulerQueue::DELETE, array( $id, $this->user, true ), ActionSchedulerQueue::GROUP );

		Plugin::instance()->sync_job()->delete( $id, $this->user, true );

		$this->assertSame( State::Deleting, $this->target( $id )->state );
		$this->assertTrue( as_has_scheduled_action( ActionSchedulerQueue::DELETE, array( $id, $this->user, true ), ActionSchedulerQueue::GROUP ) );
	}

	/**
	 * T19 (Example 9): delete and repost removes the live post, records a new authorisation for the actor and queues a send, which publishes it again.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_delete_and_repost_publishes_again(): void {
		$id    = $this->sent( 'Round trip' );
		$first = $this->target( $id )->remote_id;
		$this->assertSame( 422, $this->rest( $this->user, 'POST', '/targets/' . $id . '/delete_and_repost' )->get_status(), 'Needs an explicit confirmation.' );
		$this->assertSame( 200, $this->rest( $this->user, 'POST', '/targets/' . $id . '/delete_and_repost', array( 'confirm' => true ) )->get_status() );

		Plugin::instance()->sync_job()->delete( $id, $this->user, true );
		$target = $this->target( $id );
		$this->assertSame( State::Scheduled, $target->state );
		$this->assertSame( $this->user, $target->authorized_by );
		$this->assertNull( $target->remote_id );

		Plugin::instance()->send_job()->send( $id );
		$target = $this->target( $id );
		$this->assertSame( State::Sent, $target->state );
		$this->assertNotSame( $first, $target->remote_id );
		$this->assertSame( array( 'Round trip' ), self::live() );
	}

	/**
	 * T19: when the actor may no longer send or approve once the post is gone, the flow stops at `deleted` and says why.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_a_repost_without_the_right_stops_at_deleted(): void {
		$id = $this->sent( 'One way' );
		$this->assertTrue( Plugin::instance()->workflow()->apply( $id, Transition::DeleteAndRepost, $this->user, array( 'confirm' => true ) )->is_ok() );
		$this->revoke( 'send' );

		Plugin::instance()->sync_job()->delete( $id, $this->user, true );

		$target = $this->target( $id );
		$this->assertSame( State::Deleted, $target->state );
		$this->assertStringContainsString( 'could not be sent again', (string) $target->last_error );
		$this->assertSame( array(), self::live() );
	}

	/**
	 * Rule: an edit or delete whose job never reported back is released by the daily job after two hours, so the target is not locked for good.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_stuck_edits_and_deletes_are_released(): void {
		$editing  = $this->sent( 'Being edited' );
		$deleting = $this->sent( 'Being deleted' );
		$fresh    = $this->sent( 'Just started' );
		$workflow = Plugin::instance()->workflow();
		$this->assertTrue( $workflow->apply( $editing, Transition::Edit, $this->user, array( 'override' => array( 'text' => 'Half done' ) ) )->is_ok() );
		$this->assertTrue( $workflow->apply( $deleting, Transition::Delete, $this->user )->is_ok() );
		$this->assertTrue( $workflow->apply( $fresh, Transition::Delete, $this->user )->is_ok() );

		$wpdb = Schema::db();
		$old  = Schema::to_datetime( time() - SyncJob::STUCK_AFTER - 60 );
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET updated_at = %s WHERE id IN ( %d, %d )', Schema::targets(), $old, $editing, $deleting ) ?? '' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- ages two rows of the plugin's own table for the test.

		do_action( 'socdis_job_health' );

		$this->assertSame( State::Sent, $this->target( $editing )->state );
		$this->assertSame( array( 'text' => 'Being edited' ), $this->target( $editing )->override );
		$this->assertSame( State::DeleteFailed, $this->target( $deleting )->state );
		$this->assertSame( State::Deleting, $this->target( $fresh )->state, 'A job that has only just started is left alone.' );
	}

	/**
	 * Rule (Phase 13): an author may turn the embed on or change it on a sent post; the files and how each image was prepared stay as sent, whatever the request asks.
	 *
	 * @since 1.5.0
	 *
	 * @return void
	 */
	public function test_a_live_edit_may_change_the_embed_but_not_the_files(): void {
		$id    = $this->sent( 'Sale' );
		$image = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		$this->assertIsInt( $image );
		$kept = array(
			'text'  => 'Sale',
			'media' => array( $image ),
			'edits' => array( (string) $image => array( 'crop' => array( 0, 0, 1, 0.9 ) ) ),
		);
		$wpdb = Schema::db();
		$wpdb->update( Schema::targets(), array( 'override' => (string) wp_json_encode( $kept ) ), array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the test stands in for a post sent with files.

		$response = $this->rest(
			$this->user,
			'POST',
			'/targets/' . $id,
			array(
				'override' => array(
					'text'  => 'Sale, now on',
					'embed' => array( 'title' => 'Spring sale' ),
					'media' => array(),
					'edits' => array(),
				),
			)
		);
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame(
			array(
				'text'  => 'Sale, now on',
				'embed' => array( 'title' => 'Spring sale' ),
				'media' => array( $image ),
				'edits' => array( (string) $image => array( 'crop' => array( 0, 0, 1, 0.9 ) ) ),
			),
			$this->target( $id )->override
		);
	}
}
