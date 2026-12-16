<?php
/**
 * Security tests for who may post their own content again through "delete and repost".
 *
 * @package SocialDispatch\Tests
 * @since   2.0.1
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Security;

use SocialDispatch\Adapters\Mock\MockAdapter;
use SocialDispatch\Plugin;
use SocialDispatch\Tests\Integration\IntegrationTestCase;
use SocialDispatch\Tests\Integration\SendJobTest;
use SocialDispatch\Workflow\State;

/**
 * Protects threat 5 of docs/ARCHITECTURE.md, section 10, for T19 (Example 8, section 4.2, "require a different approver").
 *
 * Delete and repost needs Delete and either Send or Approve. Through
 * Approve alone it is an approval: the post goes out again on the word of
 * whoever asked. Before 2.0.1 the rule that keeps an author from approving
 * their own content was applied to the Approve button (T4) and not here. An
 * author who held Approve and Delete could have one post approved by a
 * colleague, change its text, and post the change through delete and repost
 * with nobody else having seen it.
 *
 * @since 2.0.1
 * @group security
 * @covers \SocialDispatch\Permissions\Policy
 * @covers \SocialDispatch\Access\TargetAuthorizer
 * @covers \SocialDispatch\Workflow\Workflow
 */
final class RepostApprovalTest extends IntegrationTestCase {

	/**
	 * The account the tests post to; it requires a different approver, as every account does unless that is turned off.
	 *
	 * @since 2.0.1
	 * @var int
	 */
	private int $account = 0;

	/**
	 * Omar: an author who holds Create, Approve and Delete, and not Send.
	 *
	 * @since 2.0.1
	 * @var int
	 */
	private int $omar = 0;

	/**
	 * Sara: an editor who holds Approve and Delete.
	 *
	 * @since 2.0.1
	 * @var int
	 */
	private int $sara = 0;

	/**
	 * Turns the mock platform on and gives Omar and Sara their rights.
	 *
	 * @since 2.0.1
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		add_filter( 'socdis_register_adapters', array( SendJobTest::class, 'with_mock' ) );
		Plugin::instance()->registry()->flush();
		delete_option( MockAdapter::LOG_OPTION );
		$this->account = $this->account();
		$this->omar    = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->sara    = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->grant( $this->account, 'user', (string) $this->omar, 'create', 'approve', 'delete' );
		$this->grant( $this->account, 'user', (string) $this->sara, 'approve', 'delete' );
	}

	/**
	 * Turns the mock platform off again.
	 *
	 * @since 2.0.1
	 *
	 * @return void
	 */
	public function tear_down(): void {
		remove_filter( 'socdis_register_adapters', array( SendJobTest::class, 'with_mock' ) );
		Plugin::instance()->registry()->flush();
		parent::tear_down();
	}

	/**
	 * The texts that are live on the mock platform.
	 *
	 * @since 2.0.1
	 *
	 * @return list<string> One per post.
	 */
	private static function live(): array {
		$log   = get_option( MockAdapter::LOG_OPTION, array() );
		$texts = array();
		foreach ( is_array( $log ) ? $log : array() as $entry ) {
			if ( is_array( $entry ) && is_string( $entry['text'] ?? null ) ) {
				$texts[] = $entry['text'];
			}
		}
		return $texts;
	}

	/**
	 * Reads a target's state.
	 *
	 * @since 2.0.1
	 *
	 * @param int $id The target.
	 * @return State Its state.
	 */
	private function state( int $id ): State {
		$target = Plugin::instance()->targets()->find( $id );
		$this->assertNotNull( $target );
		return $target->state;
	}

	/**
	 * What the API shows a user of a target: the actions it offers them and the hash of the content on their screen.
	 *
	 * @since 2.0.1
	 *
	 * @param int $user_id The user.
	 * @param int $id      The target.
	 * @return array{actions: list<mixed>, hash: string} The actions and the content's hash.
	 */
	private function shown( int $user_id, int $id ): array {
		$body    = self::body( $this->rest( $user_id, 'GET', '/targets/' . $id ) );
		$actions = $body['actions'] ?? null;
		$hash    = $body['content_hash'] ?? null;
		$this->assertIsArray( $actions );
		$this->assertIsString( $hash );
		return array(
			'actions' => array_values( $actions ),
			'hash'    => $hash,
		);
	}

	/**
	 * Asks for delete and repost of the content on the user's screen, as the button does.
	 *
	 * @since 2.0.1
	 *
	 * @param int $user_id The user.
	 * @param int $id      The target.
	 * @return int The HTTP status of the answer.
	 */
	private function repost( int $user_id, int $id ): int {
		return $this->rest(
			$user_id,
			'POST',
			'/targets/' . $id . '/delete_and_repost',
			array(
				'confirm'      => true,
				'content_hash' => $this->shown( $user_id, $id )['hash'],
			)
		)->get_status();
	}

	/**
	 * Omar writes a social post, cannot approve it himself, Sara approves it, and it goes out.
	 *
	 * @since 2.0.1
	 *
	 * @return array{item: int, target: int} The social post and its target, which is `sent`.
	 */
	private function sent(): array {
		$item = self::body( $this->rest( $this->omar, 'POST', '/items', array( 'text' => 'Approved wording' ) ) )['id'] ?? null;
		$this->assertIsInt( $item );
		$rows = self::rows( self::body( $this->rest( $this->omar, 'POST', '/items/' . $item . '/targets', array( 'account_id' => $this->account ) ) )['targets'] ?? null );
		$id   = $rows[0]['id'] ?? null;
		$this->assertIsInt( $id );
		$this->assertSame( 200, $this->rest( $this->omar, 'POST', '/targets/' . $id . '/submit' )->get_status() );
		$this->assertSame( 403, $this->rest( $this->omar, 'POST', '/targets/' . $id . '/approve' )->get_status(), 'Example 8: Omar cannot approve what he wrote.' );
		$this->assertSame( 200, $this->rest( $this->sara, 'POST', '/targets/' . $id . '/approve', array( 'content_hash' => $this->shown( $this->sara, $id )['hash'] ) )->get_status() );
		Plugin::instance()->send_job()->send( $id );
		$this->assertSame( State::Sent, $this->state( $id ) );
		$this->assertSame( array( 'Approved wording' ), self::live() );
		return array(
			'item'   => $item,
			'target' => $id,
		);
	}

	/**
	 * Rule (threat 5, T19): through Approve alone, delete and repost follows the different-approver rule. The author of a post is not offered it and is refused when he asks, so a change he made after the approval is not posted on his own word. He may still delete the post, and someone else who holds Approve and Delete may post it again after seeing what it says now.
	 *
	 * @since 2.0.1
	 *
	 * @return void
	 */
	public function test_an_author_cannot_post_their_own_change_again_by_themselves(): void {
		$ids = $this->sent();
		$this->assertSame( 200, $this->rest( $this->omar, 'POST', '/items/' . $ids['item'], array( 'text' => 'Wording nobody else saw' ) )->get_status(), 'The text is his to change; nothing of it reaches the platform by itself.' );

		$offered = $this->shown( $this->omar, $ids['target'] )['actions'];
		$this->assertNotContains( 'delete_and_repost', $offered );
		$this->assertContains( 'delete', $offered, 'Deleting his post is not approving anything.' );
		$this->assertSame( 403, $this->repost( $this->omar, $ids['target'] ) );
		$this->assertSame( State::Sent, $this->state( $ids['target'] ) );
		$this->assertSame( array( 'Approved wording' ), self::live(), 'Nothing was deleted and nothing was posted.' );

		$this->assertContains( 'delete_and_repost', $this->shown( $this->sara, $ids['target'] )['actions'] );
		$this->assertSame( 200, $this->repost( $this->sara, $ids['target'] ) );
		Plugin::instance()->sync_job()->delete( $ids['target'], $this->sara, true );
		Plugin::instance()->send_job()->send( $ids['target'] );
		$this->assertSame( State::Sent, $this->state( $ids['target'] ) );
		$this->assertSame( array( 'Wording nobody else saw' ), self::live(), 'Sara saw the new wording and agreed to it.' );
	}

	/**
	 * Rule: the same holds for whoever last edited the post as an author, and for a post left unchanged: the rule asks who approves, not what changed.
	 *
	 * @since 2.0.1
	 *
	 * @return void
	 */
	public function test_the_last_author_to_edit_is_held_to_the_same_rule(): void {
		$ids = $this->sent();
		$this->assertSame( 403, $this->repost( $this->omar, $ids['target'] ), 'Unchanged, it is still his own post that he would approve.' );

		// Kim also writes for the account, and holds Approve and Delete. She neither wrote nor edited this post.
		$kim = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->grant( $this->account, 'user', (string) $kim, 'create', 'approve', 'delete' );
		$this->assertContains( 'delete_and_repost', $this->shown( $kim, $ids['target'] )['actions'] );
		$this->assertSame( 200, $this->repost( $kim, $ids['target'] ) );
	}

	/**
	 * Rule: Send lets its holder post their own content without anyone's approval (T3), so an author who also holds Send reposts as before; and on an account whose "require a different approver" is off, so does an author with Approve.
	 *
	 * @since 2.0.1
	 *
	 * @return void
	 */
	public function test_send_or_the_setting_turned_off_let_the_author_repost(): void {
		$ids = $this->sent();
		$this->assertSame( 403, $this->repost( $this->omar, $ids['target'] ) );

		Plugin::instance()->accounts()->update( $this->account, null, array( 'require_different_approver' => false ) );
		$this->assertContains( 'delete_and_repost', $this->shown( $this->omar, $ids['target'] )['actions'], 'The account lets an author approve their own content.' );
		Plugin::instance()->accounts()->update( $this->account, null, array( 'require_different_approver' => true ) );
		$this->assertNotContains( 'delete_and_repost', $this->shown( $this->omar, $ids['target'] )['actions'] );

		$this->grant( $this->account, 'user', (string) $this->omar, 'send' );
		$this->assertSame( 200, $this->repost( $this->omar, $ids['target'] ), 'With Send he could post it himself in any case.' );
		Plugin::instance()->sync_job()->delete( $ids['target'], $this->omar, true );
		Plugin::instance()->send_job()->send( $ids['target'] );
		$this->assertSame( array( 'Approved wording' ), self::live() );
	}

	/**
	 * Rule (threats 5 and 7): the rule is asked again once the delete has run in the background. An author who asked while he held Send and lost it before the post was gone is not posted again on his own Approve: the flow stops at `deleted` and says why.
	 *
	 * @since 2.0.1
	 *
	 * @return void
	 */
	public function test_an_author_who_lost_send_meanwhile_is_not_posted_again(): void {
		$ids = $this->sent();
		$this->grant( $this->account, 'user', (string) $this->omar, 'send' );
		$this->assertSame( 200, $this->repost( $this->omar, $ids['target'] ) );

		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->assertTrue( Plugin::instance()->grant_service()->revoke( $admin, $this->account, 'user', (string) $this->omar, 'send' ) );
		Plugin::instance()->sync_job()->delete( $ids['target'], $this->omar, true );

		$target = Plugin::instance()->targets()->find( $ids['target'] );
		$this->assertNotNull( $target );
		$this->assertSame( State::Deleted, $target->state );
		$this->assertSame( $this->sara, $target->authorized_by, 'No authorisation of his own was recorded: the one on record is still Sara\'s, for the post that was deleted.' );
		$this->assertStringContainsString( 'could not be sent again', (string) $target->last_error );
		$this->assertSame( array(), self::live() );
	}
}
