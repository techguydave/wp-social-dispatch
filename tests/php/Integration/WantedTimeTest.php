<?php
/**
 * Tests for the time an author chooses for a post that needs approval.
 *
 * @package SocialDispatch\Tests
 * @since   2.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Integration;

use SocialDispatch\Adapters\Data;
use SocialDispatch\Plugin;
use SocialDispatch\Queue\ActionSchedulerQueue;
use SocialDispatch\Rest\TargetPresenter;
use SocialDispatch\Targets\Target;
use SocialDispatch\Workflow\State;

/**
 * Protects docs/ARCHITECTURE.md, section 5, T2 and T4 (since 2.2.0): the
 * time chosen when a post is submitted waits with it, and the approval
 * schedules the post for that time.
 *
 * @since 2.2.0
 * @covers \SocialDispatch\Rest\ItemsController
 * @covers \SocialDispatch\Rest\TargetsController
 * @covers \SocialDispatch\Workflow\Workflow
 */
final class WantedTimeTest extends IntegrationTestCase {

	/**
	 * The author, who holds Create.
	 *
	 * @since 2.2.0
	 * @var int
	 */
	private int $author;

	/**
	 * The approver, who holds Approve.
	 *
	 * @since 2.2.0
	 * @var int
	 */
	private int $approver;

	/**
	 * The account both work on.
	 *
	 * @since 2.2.0
	 * @var int
	 */
	private int $account;

	/**
	 * Connects an account and gives out the rights.
	 *
	 * @since 2.2.0
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		$this->account  = $this->account();
		$this->author   = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->approver = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->grant( $this->account, 'user', (string) $this->author, 'create' );
		$this->grant( $this->account, 'user', (string) $this->approver, 'approve' );
	}

	/**
	 * Shares a new post of the author to an account, as a draft.
	 *
	 * @since 2.2.0
	 *
	 * @param int $account The account.
	 * @param int $post    A post to add the account to; 0 for a new one.
	 * @return array{0: int, 1: int} The post and the target.
	 */
	private function draft( int $account, int $post = 0 ): array {
		$post = $post > 0 ? $post : self::factory()->post->create( array( 'post_author' => $this->author ) );
		$body = self::body( $this->rest( $this->author, 'POST', '/items/' . $post . '/targets', array( 'account_id' => $account ) ) );
		$ids  = array_column( self::rows( $body['targets'] ?? null ), 'id' );
		return array( $post, Data::int( array( 'id' => end( $ids ) ), 'id' ) );
	}

	/**
	 * Reads a target as it is stored now.
	 *
	 * @since 2.2.0
	 *
	 * @param int $id The target.
	 * @return Target The target.
	 */
	private function target( int $id ): Target {
		$target = Plugin::instance()->targets()->find( $id );
		$this->assertNotNull( $target );
		return $target;
	}

	/**
	 * Rule (T2, T4): the time the author chooses is stored with the submitted post and shown to the approver, and approving schedules the post and its job for that time, not for the moment of the approval.
	 *
	 * @since 2.2.0
	 *
	 * @return void
	 */
	public function test_approval_schedules_for_the_time_the_author_chose(): void {
		list( $post, $target ) = $this->draft( $this->account );
		$when                  = time() + 86400;

		$published = self::body( $this->rest( $this->author, 'POST', '/items/' . $post . '/publish', array( 'scheduled_at' => TargetPresenter::date( $when ) ) ) );
		$this->assertSame(
			array(
				array(
					'id'         => $target,
					'transition' => 'submit',
				),
			),
			$published['done'] ?? null
		);
		$stored = $this->target( $target );
		$this->assertSame( State::PendingApproval, $stored->state );
		$this->assertSame( $when, $stored->scheduled_at, 'The time waits with the post.' );

		$shown = self::body( $this->rest( $this->approver, 'GET', '/targets/' . $target ) );
		$this->assertSame( TargetPresenter::date( $when ), $shown['scheduled_at'] ?? null, 'The approver sees what an approval will do.' );

		$approved = $this->rest( $this->approver, 'POST', '/targets/' . $target . '/approve', array( 'content_hash' => $shown['content_hash'] ?? '' ) );
		$this->assertSame( 200, $approved->get_status() );
		$stored = $this->target( $target );
		$this->assertSame( State::Scheduled, $stored->state );
		$this->assertSame( $when, $stored->scheduled_at );
		$job = as_next_scheduled_action( ActionSchedulerQueue::SEND, array( $target, $this->approver ), ActionSchedulerQueue::GROUP );
		as_unschedule_all_actions( ActionSchedulerQueue::SEND, array( $target, $this->approver ), ActionSchedulerQueue::GROUP );
		$this->assertSame( $when, $job, 'The job waits for the chosen time.' );
	}

	/**
	 * Rule (T2 guard): a time in the past is refused for a submit as it is for a send, and the post stays a draft.
	 *
	 * @since 2.2.0
	 *
	 * @return void
	 */
	public function test_a_time_in_the_past_is_refused(): void {
		list( $post, $target ) = $this->draft( $this->account );

		$published = self::body( $this->rest( $this->author, 'POST', '/items/' . $post . '/publish', array( 'scheduled_at' => TargetPresenter::date( time() - 3600 ) ) ) );
		$this->assertSame( array(), $published['done'] ?? null );
		$skipped = self::rows( $published['skipped'] ?? null );
		$this->assertSame( array( $target ), array_column( $skipped, 'id' ) );
		$this->assertSame( array( 'time_in_past' ), array_column( $skipped, 'reason' ) );
		$this->assertSame( State::Draft, $this->target( $target )->state );

		$alone = $this->rest( $this->author, 'POST', '/targets/' . $target . '/submit', array( 'scheduled_at' => TargetPresenter::date( time() - 3600 ) ) );
		$this->assertSame( 422, $alone->get_status() );
		$this->assertSame( State::Draft, $this->target( $target )->state );
	}

	/**
	 * Rule (T2): a post submitted without a time goes out as soon as it is approved, whatever time an earlier round left on it.
	 *
	 * @since 2.2.0
	 *
	 * @return void
	 */
	public function test_submitting_without_a_time_forgets_an_earlier_one(): void {
		list( $post, $target ) = $this->draft( $this->account );
		$when                  = time() + 86400;

		$this->assertSame( 200, $this->rest( $this->author, 'POST', '/targets/' . $target . '/submit', array( 'scheduled_at' => TargetPresenter::date( $when ) ) )->get_status(), 'One account alone takes a time as well.' );
		$this->assertSame( $when, $this->target( $target )->scheduled_at );
		$this->assertSame( 200, $this->rest( $this->author, 'POST', '/targets/' . $target . '/withdraw' )->get_status() );
		$withdrawn = $this->target( $target );
		$this->assertSame( State::Draft, $withdrawn->state );
		$this->assertSame( $when, $withdrawn->scheduled_at, 'A withdrawn post remembers its time, so the screens can offer it again.' );

		$this->assertSame( 200, $this->rest( $this->author, 'POST', '/items/' . $post . '/publish' )->get_status() );
		$stored = $this->target( $target );
		$this->assertSame( State::PendingApproval, $stored->state );
		$this->assertNull( $stored->scheduled_at, 'Submitted again with "immediately", the earlier time is gone.' );

		$before = time();
		$this->assertSame( 200, $this->rest( $this->approver, 'POST', '/targets/' . $target . '/approve' )->get_status() );
		as_unschedule_all_actions( ActionSchedulerQueue::SEND, array( $target, $this->approver ), ActionSchedulerQueue::GROUP );
		$stored = $this->target( $target );
		$this->assertSame( State::Scheduled, $stored->state );
		$this->assertGreaterThanOrEqual( $before, $stored->scheduled_at );
		$this->assertLessThanOrEqual( time(), $stored->scheduled_at, 'Approved, it goes out right away.' );
	}

	/**
	 * Rule (Example 3 with a time): one time for the whole post. Where the user holds Send the account is scheduled for it; where they hold only Create it is submitted and keeps the same time for its approval.
	 *
	 * @since 2.2.0
	 *
	 * @return void
	 */
	public function test_one_time_serves_the_accounts_sent_and_the_accounts_submitted(): void {
		$direct = $this->account( 'page-2' );
		$this->grant( $direct, 'user', (string) $this->author, 'send' );
		list( $post, $waits ) = $this->draft( $this->account );
		list( , $goes )       = $this->draft( $direct, $post );
		$when                 = time() + 7200;

		$published = self::body( $this->rest( $this->author, 'POST', '/items/' . $post . '/publish', array( 'scheduled_at' => TargetPresenter::date( $when ) ) ) );
		as_unschedule_all_actions( ActionSchedulerQueue::SEND, array( $goes, $this->author ), ActionSchedulerQueue::GROUP );
		$done = array_column( self::rows( $published['done'] ?? null ), 'transition', 'id' );
		$this->assertSame( 'submit', $done[ $waits ] ?? null );
		$this->assertSame( 'send', $done[ $goes ] ?? null );
		$this->assertSame( array(), $published['skipped'] ?? null );

		$sent = $this->target( $goes );
		$this->assertSame( State::Scheduled, $sent->state );
		$this->assertSame( $when, $sent->scheduled_at );
		$submitted = $this->target( $waits );
		$this->assertSame( State::PendingApproval, $submitted->state );
		$this->assertSame( $when, $submitted->scheduled_at );
	}
}
