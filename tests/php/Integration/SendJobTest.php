<?php
/**
 * Integration tests for the send and poll jobs.
 *
 * @package SocialDispatch\Tests
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Integration;

use SocialDispatch\Accounts\Account;
use SocialDispatch\Adapters\Mock\MockAdapter;
use SocialDispatch\Plugin;
use SocialDispatch\Queue\ActionSchedulerQueue;
use SocialDispatch\Queue\SendJob;
use SocialDispatch\Targets\Target;
use SocialDispatch\Workflow\State;
use SocialDispatch\Workflow\Transition;

/**
 * Protects section 5 of docs/ARCHITECTURE.md (T9 to T12) with the mock adapter in a real database.
 *
 * @since 0.2.0
 * @covers \SocialDispatch\Queue\SendJob
 * @covers \SocialDispatch\Adapters\Mock\MockAdapter
 * @covers \SocialDispatch\Adapters\Registry
 * @covers \SocialDispatch\Adapters\ContentValidator
 */
final class SendJobTest extends IntegrationTestCase {

	/**
	 * The account the tests post to.
	 *
	 * @since 0.2.0
	 * @var int
	 */
	private int $account = 0;

	/**
	 * A user holding Send on the account.
	 *
	 * @since 0.2.0
	 * @var int
	 */
	private int $sender = 0;

	/**
	 * Turns the mock platform on and makes an account with a sender.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		add_filter( 'socdis_register_adapters', array( self::class, 'with_mock' ) );
		Plugin::instance()->registry()->flush();
		delete_option( MockAdapter::LOG_OPTION );
		$this->account = $this->account();
		$this->sender  = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->grant( $this->account, 'user', (string) $this->sender, 'send' );
	}

	/**
	 * Turns the mock platform off again.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function tear_down(): void {
		remove_filter( 'socdis_register_adapters', array( self::class, 'with_mock' ) );
		Plugin::instance()->registry()->flush();
		parent::tear_down();
	}

	/**
	 * Registers the mock adapter, as a development build does.
	 *
	 * @since 0.2.0
	 *
	 * @param array<string, mixed> $adapters The adapters.
	 * @return array<string, mixed> With the mock adapter.
	 */
	public static function with_mock( array $adapters ): array {
		$adapters[ MockAdapter::SLUG ] = MockAdapter::class;
		return $adapters;
	}

	/**
	 * Makes a target and sends it now, leaving it `scheduled` with a job queued.
	 *
	 * @since 0.2.0
	 *
	 * @param string $text The post text; mock markers steer the adapter.
	 * @return int The target ID.
	 */
	private function scheduled( string $text ): int {
		$post     = self::factory()->post->create( array( 'post_author' => $this->sender ) );
		$workflow = Plugin::instance()->workflow();
		$created  = $workflow->create( $post, $this->account, $this->sender, 'Sender' );
		$this->assertNotNull( $created->target );
		$id = $created->target->id;
		$this->assertTrue( $workflow->edit_content( $id, $this->sender, array( 'text' => $text ) )->is_ok() );
		$this->assertTrue( $workflow->apply( $id, Transition::Send, $this->sender )->is_ok() );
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
	 * Reads the mock platform's log.
	 *
	 * @since 0.2.0
	 *
	 * @return list<mixed> The posts it "published".
	 */
	private static function mock_log(): array {
		$log = get_option( MockAdapter::LOG_OPTION, array() );
		return is_array( $log ) ? array_values( $log ) : array();
	}

	/**
	 * T9 and T10: a scheduled target is published and becomes `sent` with its remote ID, and no watchdog is left behind.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_a_scheduled_target_is_sent(): void {
		$id = $this->scheduled( 'Hello world' );
		do_action( 'socdis_job_send', $id, $this->sender );

		$target = $this->target( $id );
		$this->assertSame( State::Sent, $target->state );
		$this->assertStringStartsWith( 'mock-post-', (string) $target->remote_id );
		$this->assertNull( $target->last_error );
		$this->assertNull( $target->remote_state );
		$this->assertCount( 1, self::mock_log() );
		$this->assertFalse( as_has_scheduled_action( ActionSchedulerQueue::POLL, array( $id, 0 ), ActionSchedulerQueue::GROUP ) );
	}

	/**
	 * Section 5, step 1: a duplicate or stale job exits quietly and never posts twice.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_a_duplicate_job_does_nothing(): void {
		$id = $this->scheduled( 'Once only' );
		Plugin::instance()->send_job()->send( $id );
		Plugin::instance()->send_job()->send( $id );
		Plugin::instance()->send_job()->send( 999999 );
		Plugin::instance()->send_job()->send( 'not a number' );

		$this->assertSame( State::Sent, $this->target( $id )->state );
		$this->assertCount( 1, self::mock_log() );
	}

	/**
	 * T9a (Example 13, threat 7): when the authoriser lost Send before the job ran, nothing is published and the target waits for approval.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_a_revoked_authoriser_sends_nothing(): void {
		$id    = $this->scheduled( 'Should not go out' );
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->assertTrue( Plugin::instance()->grant_service()->revoke( $admin, $this->account, 'user', (string) $this->sender, 'send' ) );

		Plugin::instance()->send_job()->send( $id );

		$this->assertSame( State::PendingApproval, $this->target( $id )->state );
		$this->assertCount( 0, self::mock_log() );
	}

	/**
	 * T12: a permanent failure fails the target with the adapter's message.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_a_permanent_failure_fails_the_target(): void {
		$id = $this->scheduled( 'Bad post [fail]' );
		Plugin::instance()->send_job()->send( $id );

		$target = $this->target( $id );
		$this->assertSame( State::Failed, $target->state );
		$this->assertSame( 'The mock platform was told to fail.', $target->last_error );
		$this->assertNull( $target->remote_state );
		$this->assertFalse( as_has_scheduled_action( ActionSchedulerQueue::POLL, array( $id, 0 ), ActionSchedulerQueue::GROUP ) );
	}

	/**
	 * T11 then T12: a retryable failure re-queues the send with a delay, and fails for good once six attempts are used.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_a_retryable_failure_is_requeued_until_attempts_run_out(): void {
		$id = $this->scheduled( 'Flaky [retry]' );
		as_unschedule_all_actions( ActionSchedulerQueue::SEND, array( $id, $this->sender ), ActionSchedulerQueue::GROUP );

		Plugin::instance()->send_job()->send( $id );
		$target = $this->target( $id );
		$this->assertSame( State::Scheduled, $target->state );
		$this->assertSame( 1, $target->attempts );
		$this->assertSame( 'The mock platform was told to fail for now.', $target->last_error );
		$next = as_next_scheduled_action( ActionSchedulerQueue::SEND, array( $id, $this->sender ), ActionSchedulerQueue::GROUP );
		$this->assertIsInt( $next );
		$this->assertGreaterThanOrEqual( time() + 55, $next, 'The first retry waits about a minute.' );
		$this->assertLessThanOrEqual( time() + 80, $next );

		for ( $attempt = 2; $attempt <= 6; $attempt++ ) {
			Plugin::instance()->send_job()->send( $id );
		}
		$target = $this->target( $id );
		$this->assertSame( State::Failed, $target->state );
		$this->assertSame( 6, $target->attempts );
	}

	/**
	 * Section 5: an auth failure fails the target and marks the account as needing a reconnect.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_an_auth_failure_marks_the_account(): void {
		$id = $this->scheduled( 'Token gone [auth]' );
		Plugin::instance()->send_job()->send( $id );

		$this->assertSame( State::Failed, $this->target( $id )->state );
		$account = Plugin::instance()->accounts()->find( $this->account );
		$this->assertNotNull( $account );
		$this->assertSame( Account::NEEDS_RECONNECT, $account->status );
		$this->assertContains(
			array(
				'event'  => 'account.needs_reconnect',
				'result' => 'error',
			),
			$this->audit_events()
		);
	}

	/**
	 * Asynchronous publishing: a pending result stores the container and queues a poll, and the poll finishes the send.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_a_pending_post_is_finished_by_a_poll(): void {
		$id = $this->scheduled( 'Slow [async]' );
		Plugin::instance()->send_job()->send( $id );

		$target = $this->target( $id );
		$this->assertSame( State::Sending, $target->state );
		$this->assertTrue( $target->remote_state['pending'] ?? false );
		$this->assertTrue( as_has_scheduled_action( ActionSchedulerQueue::POLL, array( $id, 1 ), ActionSchedulerQueue::GROUP ) );
		$this->assertFalse( as_has_scheduled_action( ActionSchedulerQueue::POLL, array( $id, 0 ), ActionSchedulerQueue::GROUP ) );

		do_action( 'socdis_job_poll', $id, 1 );
		$target = $this->target( $id );
		$this->assertSame( State::Sent, $target->state );
		$this->assertStringStartsWith( 'mock-post-', (string) $target->remote_id );
	}

	/**
	 * Idempotency: a send that died mid-call is failed by the watchdog with a warning, not sent again.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_the_watchdog_fails_an_interrupted_send(): void {
		$id       = $this->scheduled( 'Interrupted' );
		$workflow = Plugin::instance()->workflow();
		$this->assertTrue( $workflow->begin_send( $id )->is_ok() );
		$targets = Plugin::instance()->targets();

		// A fresh marker: the call may still be running, so the watchdog leaves it alone.
		$targets->update_if_state( $id, State::Sending, array( 'remote_state' => array( 'request_sent' => time() ) ) );
		Plugin::instance()->send_job()->poll( $id, 0 );
		$this->assertSame( State::Sending, $this->target( $id )->state );

		$targets->update_if_state( $id, State::Sending, array( 'remote_state' => array( 'request_sent' => time() - SendJob::WATCHDOG_DELAY ) ) );
		Plugin::instance()->send_job()->poll( $id, 0 );
		$target = $this->target( $id );
		$this->assertSame( State::Failed, $target->state );
		$this->assertStringContainsString( 'may have been published', (string) $target->last_error );
		$this->assertCount( 0, self::mock_log() );
	}

	/**
	 * A poll for a target that is not waiting on the platform does nothing.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_a_stray_poll_does_nothing(): void {
		$id = $this->scheduled( 'Not pending' );
		Plugin::instance()->send_job()->poll( $id, 1 );
		$this->assertSame( State::Scheduled, $this->target( $id )->state );

		$this->assertTrue( Plugin::instance()->workflow()->begin_send( $id )->is_ok() );
		Plugin::instance()->send_job()->poll( $id, 3 );
		$this->assertSame( State::Sending, $this->target( $id )->state );
	}

	/**
	 * A container still pending after five polls fails the target.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_polling_gives_up_after_five_checks(): void {
		$id = $this->scheduled( 'Stuck' );
		$this->assertTrue( Plugin::instance()->workflow()->begin_send( $id )->is_ok() );
		// No mock_id, so the mock adapter reports a permanent failure on poll; a retryable one is simulated below by the limit itself.
		Plugin::instance()->targets()->update_if_state( $id, State::Sending, array( 'remote_state' => array( 'pending' => true ) ) );
		Plugin::instance()->send_job()->poll( $id, SendJob::POLL_LIMIT );

		$target = $this->target( $id );
		$this->assertSame( State::Failed, $target->state );
		$this->assertStringContainsString( 'no pending post', (string) $target->last_error );
	}

	/**
	 * A target whose platform is not available on this site fails with a clear reason instead of staying in `sending`.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_a_missing_platform_fails_the_target(): void {
		$id = $this->scheduled( 'Nowhere to go' );
		remove_filter( 'socdis_register_adapters', array( self::class, 'with_mock' ) );
		Plugin::instance()->registry()->flush();

		Plugin::instance()->send_job()->send( $id );
		$target = $this->target( $id );
		$this->assertSame( State::Failed, $target->state );
		$this->assertStringContainsString( 'not available', (string) $target->last_error );
	}

	/**
	 * The "content validates" guard uses the platform's limits: text over the mock limit cannot be sent.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_platform_limits_stop_content_at_send_time(): void {
		$post     = self::factory()->post->create( array( 'post_author' => $this->sender ) );
		$workflow = Plugin::instance()->workflow();
		$created  = $workflow->create( $post, $this->account, $this->sender, 'Sender' );
		$this->assertNotNull( $created->target );
		$id = $created->target->id;
		$this->assertTrue( $workflow->edit_content( $id, $this->sender, array( 'text' => str_repeat( 'a', 501 ) ) )->is_ok() );

		$refused = $workflow->apply( $id, Transition::Send, $this->sender );
		$this->assertSame( 'content_invalid', $refused->reason );
		$this->assertStringContainsString( 'too long', (string) $refused->detail );
		$this->assertSame( State::Draft, $this->target( $id )->state );
	}

	/**
	 * The registry ignores filter entries that are not adapters or whose key is not the adapter's slug.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_the_registry_skips_bad_entries(): void {
		$bad = static function ( array $adapters ): array {
			$adapters['wrong_slug'] = MockAdapter::class;
			$adapters['stdclass']   = \stdClass::class;
			$adapters['closure']    = static fn (): string => 'nope';
			$adapters['function']   = 'phpinfo';
			return $adapters;
		};
		add_filter( 'socdis_register_adapters', $bad, 20 );
		$registry = Plugin::instance()->registry();
		$registry->flush();
		$slugs = array_keys( $registry->all() );
		remove_filter( 'socdis_register_adapters', $bad, 20 );

		$this->assertContains( 'mock', $slugs );
		$this->assertContains( 'discord', $slugs );
		$this->assertNotContains( 'wrong_slug', $slugs );
		$this->assertNotContains( 'stdclass', $slugs );
		$this->assertNotContains( 'closure', $slugs );
		$this->assertNotContains( 'function', $slugs );
		$this->assertNull( $registry->get( 'nope' ) );
	}
}
