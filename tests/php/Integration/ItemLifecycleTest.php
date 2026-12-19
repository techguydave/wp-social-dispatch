<?php
/**
 * Integration tests for what happens to an item's targets when its post is trashed or deleted.
 *
 * @package SocialDispatch\Tests
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Integration;

use SocialDispatch\Adapters\Mock\MockAdapter;
use SocialDispatch\Notifications\NoticeStore;
use SocialDispatch\Plugin;
use SocialDispatch\PostTypes\Records;
use SocialDispatch\PostTypes\SocialPost;
use SocialDispatch\Targets\ItemState;
use SocialDispatch\Targets\Target;
use SocialDispatch\Workflow\State;
use SocialDispatch\Workflow\Transition;

/**
 * Protects threat 23 of docs/ARCHITECTURE.md: a trashed or deleted post publishes nothing, and its live social posts stay visible and removable.
 *
 * @since 0.2.0
 * @covers \SocialDispatch\Admin\ItemLifecycle
 * @covers \SocialDispatch\Targets\ItemState
 * @covers \SocialDispatch\Adapters\ContentValidator
 * @covers \SocialDispatch\Queue\SendJob
 * @covers \SocialDispatch\Rest\ItemsController
 */
final class ItemLifecycleTest extends IntegrationTestCase {

	/**
	 * The account the tests post to.
	 *
	 * @since 0.2.0
	 * @var int
	 */
	private int $account = 0;

	/**
	 * A user holding every right on the account.
	 *
	 * @since 0.2.0
	 * @var int
	 */
	private int $user = 0;

	/**
	 * Sets up a mock account and its user.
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
		$this->grant( $this->account, 'user', (string) $this->user, 'create', 'send', 'manage', 'delete' );
		wp_set_current_user( $this->user );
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
	 * Makes a social post with one draft target.
	 *
	 * @since 0.2.0
	 *
	 * @param string $text The text.
	 * @return array{item: int, target: int} The new IDs.
	 */
	private function draft( string $text ): array {
		$item    = self::factory()->post->create(
			array(
				'post_author'  => $this->user,
				'post_type'    => SocialPost::TYPE,
				'post_title'   => 'Spring sale',
				'post_content' => $text,
			)
		);
		$created = Plugin::instance()->workflow()->create( $item, $this->account, $this->user, 'User' );
		$this->assertNotNull( $created->target );
		return array(
			'item'   => $item,
			'target' => $created->target->id,
		);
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
	 * The warnings waiting for the test's user (a published post also leaves a success notice, which is not the subject here).
	 *
	 * @since 0.2.0
	 *
	 * @return list<array{message: string, url: string}> The warning notices.
	 */
	private function notices(): array {
		$warnings = array();
		foreach ( ( new NoticeStore() )->all( $this->user ) as $notice ) {
			if ( 'warning' === $notice['type'] ) {
				$warnings[] = array(
					'message' => $notice['message'],
					'url'     => $notice['url'],
				);
			}
		}
		return $warnings;
	}

	/**
	 * Threat 23: trashing a post with a live social post is audited with the counts, and the user is told the live post was not removed, with a link to review it.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_trashing_a_post_with_a_live_target_is_audited_and_warned(): void {
		$ids      = $this->draft( 'Live one' );
		$workflow = Plugin::instance()->workflow();
		$this->assertTrue( $workflow->apply( $ids['target'], Transition::Send, $this->user )->is_ok() );
		Plugin::instance()->send_job()->send( $ids['target'] );
		$this->assertSame( State::Sent, $this->target( $ids['target'] )->state );

		wp_trash_post( $ids['item'] );

		$this->assertSame( ItemState::TRASHED, ItemState::of( $ids['item'] ) );
		$this->assertSame( State::Sent, $this->target( $ids['target'] )->state, 'Nothing is deleted from a platform without someone asking.' );
		$events = array_values( array_filter( $this->audit_events(), static fn ( array $entry ): bool => 'item.trashed' === $entry['event'] ) );
		$this->assertCount( 1, $events );
		$this->assertSame( 'ok', $events[0]['result'] );

		$notices = $this->notices();
		$this->assertCount( 1, $notices );
		$this->assertStringContainsString( '1 social post made from it is still live', $notices[0]['message'] );
		$this->assertStringContainsString( 'socdis_item=' . $ids['item'], $notices[0]['url'] );

		// The live post can still be found and removed from the trashed item.
		$body = self::body( $this->rest( $this->user, 'GET', '/items/' . $ids['item'] ) );
		$this->assertSame( ItemState::TRASHED, $body['status'] ?? null );
		$shown = self::rows( $body['targets'] ?? null )[0] ?? array();
		$this->assertSame( $ids['target'], $shown['id'] ?? null );
		$this->assertSame( ItemState::TRASHED, $shown['item_status'] ?? null );
		$this->assertSame( array(), $body['available_accounts'] ?? null, 'Nothing new can be started from a trashed post.' );

		$this->assertTrue( $workflow->apply( $ids['target'], Transition::Delete, $this->user )->is_ok() );
		Plugin::instance()->sync_job()->delete( $ids['target'], $this->user, false );
		$this->assertSame( State::Deleted, $this->target( $ids['target'] )->state );
		$this->assertSame( array(), get_option( MockAdapter::LOG_OPTION, array() ) );
	}

	/**
	 * Threat 23: a queued target of a trashed post is not sent; it fails with the reason, and restoring the post and retrying sends it.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_nothing_is_sent_from_a_trashed_post(): void {
		$ids      = $this->draft( 'Queued one' );
		$workflow = Plugin::instance()->workflow();
		$this->assertTrue( $workflow->apply( $ids['target'], Transition::Send, $this->user )->is_ok() );

		wp_trash_post( $ids['item'] );
		$this->assertStringContainsString( 'will not be sent while it is in the trash', $this->notices()[0]['message'] ?? '' );

		Plugin::instance()->send_job()->send( $ids['target'] );

		$failed = $this->target( $ids['target'] );
		$this->assertSame( State::Failed, $failed->state );
		$this->assertStringContainsString( 'in the trash', (string) $failed->last_error );
		$this->assertSame( array(), get_option( MockAdapter::LOG_OPTION, array() ), 'Nothing reached the platform.' );
		// A retry while the post is still in the trash ends the same way.
		$this->assertTrue( $workflow->apply( $ids['target'], Transition::Retry, $this->user )->is_ok() );
		Plugin::instance()->send_job()->send( $ids['target'] );
		$this->assertSame( State::Failed, $this->target( $ids['target'] )->state );
		$this->assertSame( array(), get_option( MockAdapter::LOG_OPTION, array() ) );

		wp_untrash_post( $ids['item'] );
		$this->assertTrue( $workflow->apply( $ids['target'], Transition::Retry, $this->user )->is_ok() );
		Plugin::instance()->send_job()->send( $ids['target'] );
		$this->assertSame( State::Sent, $this->target( $ids['target'] )->state );
	}

	/**
	 * Threat 23: a draft of a trashed post cannot be submitted or sent, and a post with only drafts raises no warning.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_a_draft_of_a_trashed_post_goes_nowhere(): void {
		$ids = $this->draft( 'Draft one' );

		wp_trash_post( $ids['item'] );

		$this->assertSame( array(), $this->notices(), 'Drafts are neither live nor queued.' );
		$this->assertCount( 1, array_filter( $this->audit_events(), static fn ( array $entry ): bool => 'item.trashed' === $entry['event'] ) );
		foreach ( array( Transition::Submit, Transition::Send ) as $transition ) {
			$this->assertFalse( Plugin::instance()->workflow()->apply( $ids['target'], $transition, $this->user )->is_ok() );
		}
		$this->assertSame( State::Draft, $this->target( $ids['target'] )->state );
	}

	/**
	 * Threat 23: deleting a post for good is audited, and its live social post stays visible to those who could see it, and to nobody else.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_a_deleted_posts_live_target_stays_reachable(): void {
		$ids = $this->draft( 'Gone one' );
		$this->assertTrue( Plugin::instance()->workflow()->apply( $ids['target'], Transition::Send, $this->user )->is_ok() );
		Plugin::instance()->send_job()->send( $ids['target'] );
		$untouched = self::factory()->post->create();

		wp_delete_post( $ids['item'], true );
		wp_delete_post( $untouched, true );

		$this->assertSame( ItemState::DELETED, ItemState::of( $ids['item'] ) );
		$events = array_values( array_filter( $this->audit_events(), static fn ( array $entry ): bool => 'item.deleted' === $entry['event'] ) );
		$this->assertCount( 1, $events, 'A post that was never shared is not audited.' );
		$this->assertStringContainsString( 'was deleted', $this->notices()[0]['message'] ?? '' );

		$body = self::body( $this->rest( $this->user, 'GET', '/items/' . $ids['item'] ) );
		$this->assertSame( ItemState::DELETED, $body['status'] ?? null );
		$this->assertSame( 'sent', ( self::rows( $body['targets'] ?? null )[0] ?? array() )['state'] ?? null );
		$this->assertFalse( $body['can_edit'] ?? null );

		$outsider = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->assertSame( 403, $this->rest( $outsider, 'GET', '/items/' . $ids['item'] )->get_status() );
		$this->assertSame( 403, $this->rest( $this->user, 'GET', '/items/' . $untouched )->get_status(), 'A deleted post without targets looks like any missing one.' );
	}

	/**
	 * Threat 23: while the attached record of a blog post is in the trash, no account is added to the post and it shows as removed, though the post itself is not in the trash; restoring the record undoes both.
	 *
	 * @since 2.4.0
	 *
	 * @return void
	 */
	public function test_a_post_whose_record_is_in_the_trash_takes_no_new_account(): void {
		$second = $this->account( 'page-2' );
		$this->grant( $second, 'user', (string) $this->user, 'create' );
		$post = self::factory()->post->create(
			array(
				'post_author' => $this->user,
				'post_title'  => 'Spring sale',
			)
		);
		$this->assertSame( 201, $this->rest( $this->user, 'POST', '/items/' . $post . '/targets', array( 'account_id' => $this->account ) )->get_status() );
		$record = Records::item_for( $post );
		$this->assertNotSame( $post, $record );
		$this->assertCount( 1, Plugin::instance()->targets()->for_item( $record ) );

		wp_trash_post( $record );

		$added = $this->rest( $this->user, 'POST', '/items/' . $post . '/targets', array( 'account_id' => $second ) );
		$this->assertSame( 403, $added->get_status() );
		$missing = $this->rest( $this->user, 'POST', '/items/999999/targets', array( 'account_id' => $second ) );
		$this->assertSame( self::body( $missing ), self::body( $added ), 'The same answer as for a post that does not exist.' );
		$this->assertCount( 1, Plugin::instance()->targets()->for_item( $record ), 'Nothing was added to the record in the trash.' );
		$this->assertSame( $record, Records::item_for( $post ), 'No second record was made for the post.' );

		$body = self::body( $this->rest( $this->user, 'GET', '/items/' . $post ) );
		$this->assertSame( ItemState::TRASHED, $body['status'] ?? null );
		$this->assertFalse( $body['can_edit'] ?? null );
		$this->assertSame( array(), $body['available_accounts'] ?? null, 'Nothing new can be started from it.' );
		$this->assertCount( 1, self::rows( $body['targets'] ?? null ) );
		// An editor who could edit the post, but sees none of its targets, gets the uniform denial.
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->grant( $second, 'user', (string) $editor, 'create' );
		$this->assertTrue( user_can( $editor, 'edit_post', $post ) );
		$this->assertSame( 403, $this->rest( $editor, 'GET', '/items/' . $post )->get_status() );

		wp_untrash_post( $record );

		$this->assertSame( 201, $this->rest( $this->user, 'POST', '/items/' . $post . '/targets', array( 'account_id' => $second ) )->get_status() );
		$this->assertCount( 2, Plugin::instance()->targets()->for_item( $record ) );
		$this->assertSame( ItemState::PRESENT, self::body( $this->rest( $this->user, 'GET', '/items/' . $post ) )['status'] ?? null );
	}
}
