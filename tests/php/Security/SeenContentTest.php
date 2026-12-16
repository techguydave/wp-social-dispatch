<?php
/**
 * Security tests for approving, sending and reposting content that changed after it was shown.
 *
 * @package SocialDispatch\Tests
 * @since   2.0.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Security;

use SocialDispatch\Adapters\Mock\MockAdapter;
use SocialDispatch\Plugin;
use SocialDispatch\PostTypes\SocialPost;
use SocialDispatch\Queue\ActionSchedulerQueue;
use SocialDispatch\Targets\Target;
use SocialDispatch\Tests\Integration\IntegrationTestCase;
use SocialDispatch\Tests\Integration\SendJobTest;
use SocialDispatch\Workflow\State;
use SocialDispatch\Workflow\Transition;

/**
 * Protects threat 6 of docs/ARCHITECTURE.md, section 10: an authorisation is for the content its giver was shown.
 *
 * The screens name that content by the `content_hash` of a target's
 * response. Whoever changes the content between the moment an approver
 * looks and the moment they press the button gets the approval refused,
 * not the changed content approved.
 *
 * @since 2.0.0
 * @group security
 * @covers \SocialDispatch\Rest\Controller
 * @covers \SocialDispatch\Rest\ItemsController
 * @covers \SocialDispatch\Rest\TargetsController
 * @covers \SocialDispatch\Rest\TargetPresenter
 * @covers \SocialDispatch\Queue\SyncJob
 * @covers \SocialDispatch\Targets\EffectiveContent
 */
final class SeenContentTest extends IntegrationTestCase {

	/**
	 * The account the tests post to.
	 *
	 * @since 2.0.0
	 * @var int
	 */
	private int $account = 0;

	/**
	 * An author who holds Create on the account.
	 *
	 * @since 2.0.0
	 * @var int
	 */
	private int $author = 0;

	/**
	 * A user who holds Approve, Send, Manage and Delete on the account, and writes nothing there.
	 *
	 * @since 2.0.0
	 * @var int
	 */
	private int $approver = 0;

	/**
	 * Turns the mock platform on and makes an account with an author and an approver.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		add_filter( 'socdis_register_adapters', array( SendJobTest::class, 'with_mock' ) );
		Plugin::instance()->registry()->flush();
		delete_option( MockAdapter::LOG_OPTION );
		$this->account  = $this->account();
		$this->author   = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->approver = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->grant( $this->account, 'user', (string) $this->author, 'create' );
		$this->grant( $this->account, 'user', (string) $this->approver, 'approve', 'send', 'manage', 'delete' );
	}

	/**
	 * Turns the mock platform off again.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function tear_down(): void {
		remove_filter( 'socdis_register_adapters', array( SendJobTest::class, 'with_mock' ) );
		Plugin::instance()->registry()->flush();
		parent::tear_down();
	}

	/**
	 * Writes a social post with one draft target, as the author.
	 *
	 * @since 2.0.0
	 *
	 * @param string $text The post text.
	 * @return array{item: int, target: int} The new IDs.
	 */
	private function compose( string $text ): array {
		$item = self::body( $this->rest( $this->author, 'POST', '/items', array( 'text' => $text ) ) );
		$this->assertIsInt( $item['id'] ?? null );
		$with = self::body( $this->rest( $this->author, 'POST', '/items/' . $item['id'] . '/targets', array( 'account_id' => $this->account ) ) );
		$rows = self::rows( $with['targets'] ?? null );
		$this->assertIsInt( $rows[0]['id'] ?? null );
		return array(
			'item'   => $item['id'],
			'target' => $rows[0]['id'],
		);
	}

	/**
	 * Reads the hash a user is shown for a target.
	 *
	 * @since 2.0.0
	 *
	 * @param int $user_id   The user.
	 * @param int $target_id The target.
	 * @return string The `content_hash` of the target's response.
	 */
	private function shown( int $user_id, int $target_id ): string {
		$hash = self::body( $this->rest( $user_id, 'GET', '/targets/' . $target_id ) )['content_hash'] ?? null;
		$this->assertIsString( $hash );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{64}$/', $hash );
		return $hash;
	}

	/**
	 * Reads a target.
	 *
	 * @since 2.0.0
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
	 * Reads why a request was refused.
	 *
	 * @since 2.0.0
	 *
	 * @param \WP_REST_Response $response The response.
	 * @return string|null The Workflow's reason, when the response carries one.
	 */
	private static function reason( \WP_REST_Response $response ): ?string {
		$data   = self::body( $response )['data'] ?? null;
		$reason = is_array( $data ) ? ( $data['reason'] ?? null ) : null;
		return is_string( $reason ) ? $reason : null;
	}

	/**
	 * Reads the texts that are live on the mock platform.
	 *
	 * @since 2.0.0
	 *
	 * @return list<string> One text per live post.
	 *
	 * @phpstan-impure
	 */
	private static function live(): array {
		$texts = array();
		foreach ( self::rows( get_option( MockAdapter::LOG_OPTION, array() ) ) as $entry ) {
			$texts[] = is_string( $entry['text'] ?? null ) ? $entry['text'] : '';
		}
		return $texts;
	}

	/**
	 * Makes a social post by the author that is live on the mock platform.
	 *
	 * @since 2.0.0
	 *
	 * @param string $text The post text.
	 * @return array{item: int, target: int} The IDs; the target is in `sent`.
	 */
	private function sent( string $text ): array {
		$ids = $this->compose( $text );
		$this->assertTrue( Plugin::instance()->workflow()->apply( $ids['target'], Transition::Submit, $this->author )->is_ok() );
		$this->assertTrue( Plugin::instance()->workflow()->apply( $ids['target'], Transition::Approve, $this->approver )->is_ok() );
		Plugin::instance()->send_job()->send( $ids['target'] );
		$this->assertSame( State::Sent, $this->target( $ids['target'] )->state );
		return $ids;
	}

	/**
	 * Threat 6, T4: an author who swaps the text while the approver is reading gets the approval refused and recorded, and nothing is queued; the approver approves what they then see.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_an_approval_is_for_the_content_the_approver_was_shown(): void {
		$ids = $this->compose( 'A harmless announcement' );
		$this->assertSame( 200, $this->rest( $this->author, 'POST', '/targets/' . $ids['target'] . '/submit' )->get_status() );
		$shown = $this->shown( $this->approver, $ids['target'] );

		$this->assertSame( 200, $this->rest( $this->author, 'POST', '/items/' . $ids['item'], array( 'text' => 'Something the approver never saw' ) )->get_status() );

		$refused = $this->rest( $this->approver, 'POST', '/targets/' . $ids['target'] . '/approve', array( 'content_hash' => $shown ) );
		$this->assertSame( 422, $refused->get_status() );
		$this->assertSame( 'content_not_as_seen', self::reason( $refused ) );
		$this->assertSame( State::PendingApproval, $this->target( $ids['target'] )->state );
		$this->assertNull( $this->target( $ids['target'] )->authorized_hash );
		$this->assertFalse( as_has_scheduled_action( ActionSchedulerQueue::SEND, array( $ids['target'], $this->approver ), ActionSchedulerQueue::GROUP ) );
		$this->assertContains(
			array(
				'event'  => 'target.approve',
				'result' => 'denied',
			),
			$this->audit_events(),
			'The refusal is what an attempt to slip a change past an approver looks like, so it is recorded.'
		);

		$now = $this->shown( $this->approver, $ids['target'] );
		$this->assertNotSame( $shown, $now );
		$this->assertSame( 200, $this->rest( $this->approver, 'POST', '/targets/' . $ids['target'] . '/approve', array( 'content_hash' => $now ) )->get_status() );
		$this->assertSame( State::Scheduled, $this->target( $ids['target'] )->state );
		$this->assertSame( $now, $this->target( $ids['target'] )->authorized_hash, 'What is authorised is exactly what the approver named.' );
		$this->assertTrue( as_has_scheduled_action( ActionSchedulerQueue::SEND, array( $ids['target'], $this->approver ), ActionSchedulerQueue::GROUP ) );
	}

	/**
	 * Threat 6: the hash is a fixed shape, so anything else fails the route's schema, and a caller that names none is taken at its word as before.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_the_hash_is_optional_and_checked_for_shape(): void {
		$ids = $this->compose( 'Plain' );
		$this->rest( $this->author, 'POST', '/targets/' . $ids['target'] . '/submit' );

		foreach ( array( 'not-a-hash', str_repeat( 'A', 64 ), str_repeat( 'a', 63 ), str_repeat( 'a', 65 ) ) as $bad ) {
			$this->assertSame( 400, $this->rest( $this->approver, 'POST', '/targets/' . $ids['target'] . '/approve', array( 'content_hash' => $bad ) )->get_status() );
		}
		$this->assertSame(
			400,
			$this->rest(
				$this->approver,
				'POST',
				'/targets/bulk',
				array(
					'ids'            => array( $ids['target'] ),
					'transition'     => 'approve',
					'content_hashes' => array( $ids['target'] => 'nope' ),
				)
			)->get_status()
		);
		$this->assertSame( 400, $this->rest( $this->approver, 'POST', '/items/' . $ids['item'] . '/publish', array( 'content_hashes' => array( $ids['target'] => 'nope' ) ) )->get_status() );
		$this->assertSame( State::PendingApproval, $this->target( $ids['target'] )->state );

		$this->assertSame( 200, $this->rest( $this->approver, 'POST', '/targets/' . $ids['target'] . '/approve' )->get_status() );
	}

	/**
	 * Section 4.4 and threat 6: only someone who sees the content gets its hash, which would otherwise confirm a guess at it.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_a_partial_view_carries_no_hash(): void {
		$ids      = $this->compose( 'Only for those who may read it' );
		$onlooker = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->grant( $this->account, 'user', (string) $onlooker, 'approve' );

		// A draft is not shown to someone who only approves. An editor may open the post all the same, and gets the draft in part.
		$item = self::body( $this->rest( $onlooker, 'GET', '/items/' . $ids['item'] ) );
		$rows = self::rows( $item['targets'] ?? null );
		$this->assertCount( 1, $rows );
		$this->assertTrue( $rows[0]['partial'] ?? null );
		$this->assertArrayNotHasKey( 'content_hash', $rows[0] );
		$this->assertArrayNotHasKey( 'content', $rows[0] );
		$this->assertSame( 403, $this->rest( $onlooker, 'GET', '/targets/' . $ids['target'] )->get_status() );

		$own = self::body( $this->rest( $this->author, 'GET', '/targets/' . $ids['target'] ) );
		$this->assertFalse( $own['partial'] ?? null );
		$this->assertSame( hash( 'sha256', (string) wp_json_encode( $own['content'] ?? null ) ), $own['content_hash'] ?? null, 'The hash names exactly the content that is shown beside it.' );
	}

	/**
	 * Threat 6: a save answers with the hash of the content it replaced, so a screen that saves and approves in one go can tell that someone else had changed the content it showed.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_a_save_reports_the_content_it_replaced(): void {
		$ids    = $this->compose( 'First wording' );
		$before = $this->shown( $this->author, $ids['target'] );

		$saved = self::body( $this->rest( $this->author, 'POST', '/targets/' . $ids['target'], array( 'override' => array( 'text' => 'Second wording' ) ) ) );
		$this->assertSame( $before, $saved['previous_content_hash'] ?? null );
		$this->assertSame( $this->shown( $this->author, $ids['target'] ), $saved['content_hash'] ?? null );
		$this->assertNotSame( $before, $saved['content_hash'] ?? null );

		$second = $this->rest( $this->author, 'POST', '/items/' . $ids['item'] . '/targets', array( 'account_id' => $this->account( 'page-2' ) ) );
		$this->assertSame( 403, $second->get_status(), 'The author holds nothing on the second account, so it adds no target.' );

		$middle = $this->shown( $this->author, $ids['target'] );
		$item   = self::body( $this->rest( $this->author, 'POST', '/items/' . $ids['item'], array( 'text' => 'Other base text' ) ) );
		$this->assertEquals( (object) array( $ids['target'] => $middle ), $item['previous_content_hashes'] ?? null );

		// An editor who only approves may change the post's text but sees its draft in part, and learns nothing about the draft's content from the save.
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->grant( $this->account, 'user', (string) $editor, 'approve' );
		$as_editor = self::body( $this->rest( $editor, 'POST', '/items/' . $ids['item'], array( 'text' => 'Changed by an editor' ) ) );
		$this->assertEquals( (object) array(), $as_editor['previous_content_hashes'] ?? null );
		$this->assertTrue( self::rows( $as_editor['targets'] ?? null )[0]['partial'] ?? null );
	}

	/**
	 * Threat 6, T3 and Example 3: "publish item" sends a draft only when its content is what the screen showed, and leaves alone a draft the screen never showed.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_publish_sends_only_what_the_screen_showed(): void {
		$this->grant( $this->account, 'user', (string) $this->author, 'send' );
		$ids   = $this->compose( 'Ready to go' );
		$shown = $this->shown( $this->author, $ids['target'] );

		// The same post is changed from another window after this one loaded it.
		$this->rest( $this->author, 'POST', '/items/' . $ids['item'], array( 'text' => 'Changed elsewhere' ) );

		$stale = self::body( $this->rest( $this->author, 'POST', '/items/' . $ids['item'] . '/publish', array( 'content_hashes' => array( $ids['target'] => $shown ) ) ) );
		$this->assertSame( array(), $stale['done'] ?? null );
		$this->assertSame( 'content_not_as_seen', self::rows( $stale['skipped'] ?? null )[0]['reason'] ?? null );
		$this->assertSame( State::Draft, $this->target( $ids['target'] )->state );

		// An account added by someone else in the meantime is not among what this screen showed.
		$other = $this->account( 'page-2' );
		$this->grant( $other, 'user', (string) $this->author, 'create', 'send' );
		$added = self::rows( self::body( $this->rest( $this->author, 'POST', '/items/' . $ids['item'] . '/targets', array( 'account_id' => $other ) ) )['targets'] ?? null );
		$this->assertCount( 2, $added );
		$unseen = $added[1]['id'] ?? null;
		$this->assertIsInt( $unseen );

		$fresh = self::body( $this->rest( $this->author, 'POST', '/items/' . $ids['item'] . '/publish', array( 'content_hashes' => array( $ids['target'] => $this->shown( $this->author, $ids['target'] ) ) ) ) );
		$this->assertSame(
			array(
				array(
					'id'         => $ids['target'],
					'transition' => 'send',
				),
			),
			$fresh['done'] ?? null
		);
		$skipped = self::rows( $fresh['skipped'] ?? null );
		$this->assertCount( 1, $skipped );
		$this->assertSame( $unseen, $skipped[0]['id'] ?? null );
		$this->assertSame( 'content_not_as_seen', $skipped[0]['reason'] ?? null );
		$this->assertSame( State::Draft, $this->target( $unseen )->state );

		// A caller that names no hashes publishes every draft, as before.
		$plain = self::body( $this->rest( $this->author, 'POST', '/items/' . $ids['item'] . '/publish' ) );
		$this->assertSame( $unseen, self::rows( $plain['done'] ?? null )[0]['id'] ?? null );
	}

	/**
	 * Threat 6 and Example 15: a bulk approval checks each target against its own hash, and one changed target does not stop the others.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_bulk_approve_checks_each_target_against_its_own_hash(): void {
		$kept    = $this->compose( 'Stays as it is' );
		$changed = $this->compose( 'Will change' );
		$this->rest( $this->author, 'POST', '/targets/' . $kept['target'] . '/submit' );
		$this->rest( $this->author, 'POST', '/targets/' . $changed['target'] . '/submit' );
		$hashes = array(
			$kept['target']    => $this->shown( $this->approver, $kept['target'] ),
			$changed['target'] => $this->shown( $this->approver, $changed['target'] ),
		);
		$this->rest( $this->author, 'POST', '/items/' . $changed['item'], array( 'text' => 'Changed after the list loaded' ) );

		$body = self::body(
			$this->rest(
				$this->approver,
				'POST',
				'/targets/bulk',
				array(
					'ids'            => array( $kept['target'], $changed['target'] ),
					'transition'     => 'approve',
					'content_hashes' => $hashes,
				)
			)
		);

		$this->assertSame(
			array(
				array(
					'id'    => $kept['target'],
					'state' => 'scheduled',
				),
			),
			$body['done'] ?? null
		);
		$skipped = self::rows( $body['skipped'] ?? null );
		$this->assertCount( 1, $skipped );
		$this->assertSame( $changed['target'], $skipped[0]['id'] ?? null );
		$this->assertSame( 'content_not_as_seen', $skipped[0]['reason'] ?? null );
		$this->assertStringContainsString( 'changed after you opened it', is_string( $skipped[0]['message'] ?? null ) ? $skipped[0]['message'] : '' );
		$this->assertSame( State::PendingApproval, $this->target( $changed['target'] )->state );
	}

	/**
	 * Threat 6, T14: a change to a live post is refused when the stored content is not what the screen showed before the change, so the platform never gets text its sender did not see.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_a_live_edit_is_made_on_the_content_that_was_shown(): void {
		$ids   = $this->sent( 'Live wording' );
		$shown = $this->shown( $this->approver, $ids['target'] );
		$this->assertSame( array( 'Live wording' ), self::live() );

		// The author changes the post's own text, which a live post does not follow until someone with Manage saves it.
		$this->rest( $this->author, 'POST', '/items/' . $ids['item'], array( 'text' => 'Slipped in by the author' ) );
		$this->assertSame( array( 'Live wording' ), self::live() );

		$refused = $this->rest(
			$this->approver,
			'POST',
			'/targets/' . $ids['target'],
			array(
				'override'     => array( 'link' => 'https://example.org/more' ),
				'content_hash' => $shown,
			)
		);
		$this->assertSame( 422, $refused->get_status() );
		$this->assertSame( 'content_not_as_seen', self::reason( $refused ) );
		$this->assertSame( State::Sent, $this->target( $ids['target'] )->state );
		$this->assertSame( array( 'Live wording' ), self::live() );

		$saved = $this->rest(
			$this->approver,
			'POST',
			'/targets/' . $ids['target'],
			array(
				'override'     => array( 'text' => 'Wording the manager typed' ),
				'content_hash' => $this->shown( $this->approver, $ids['target'] ),
			)
		);
		$this->assertSame( 200, $saved->get_status() );
		$this->assertSame( State::SyncingEdit, $this->target( $ids['target'] )->state );
	}

	/**
	 * Threat 6, T19: delete and repost is refused for content the user was not shown; and content that changes while the delete runs in the background is not posted again but sent back for approval (T9a).
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_delete_and_repost_posts_only_what_was_agreed(): void {
		$ids   = $this->sent( 'Approved wording' );
		$shown = $this->shown( $this->approver, $ids['target'] );

		$this->rest( $this->author, 'POST', '/items/' . $ids['item'], array( 'text' => 'Changed before the click' ) );
		$refused = $this->rest(
			$this->approver,
			'POST',
			'/targets/' . $ids['target'] . '/delete_and_repost',
			array(
				'confirm'      => true,
				'content_hash' => $shown,
			)
		);
		$this->assertSame( 'content_not_as_seen', self::reason( $refused ) );
		$this->assertSame( State::Sent, $this->target( $ids['target'] )->state );
		$this->assertSame( array( 'Approved wording' ), self::live(), 'Nothing was deleted.' );

		$agreed = $this->shown( $this->approver, $ids['target'] );
		$this->assertSame(
			200,
			$this->rest(
				$this->approver,
				'POST',
				'/targets/' . $ids['target'] . '/delete_and_repost',
				array(
					'confirm'      => true,
					'content_hash' => $agreed,
				)
			)->get_status()
		);
		$this->assertSame( array( 'repost_hash' => $agreed ), $this->target( $ids['target'] )->remote_state );

		// The delete has not run yet. The author watches for `deleting` and changes the text once more.
		$this->rest( $this->author, 'POST', '/items/' . $ids['item'], array( 'text' => 'Changed after the click' ) );

		Plugin::instance()->sync_job()->delete( $ids['target'], $this->approver, true );
		$target = $this->target( $ids['target'] );
		$this->assertSame( State::Scheduled, $target->state );
		$this->assertSame( $agreed, $target->authorized_hash, 'The new authorisation is for the content the user agreed to post again.' );
		$this->assertNull( $target->remote_state );

		Plugin::instance()->send_job()->send( $ids['target'] );
		$this->assertSame( State::PendingApproval, $this->target( $ids['target'] )->state, 'The send job found other content than was authorised and sent the target back for approval.' );
		$this->assertSame( array(), self::live(), 'The changed text never reached the platform.' );
	}
}
