<?php
/**
 * Integration tests for notifications.
 *
 * @package SocialDispatch\Tests
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Integration;

use SocialDispatch\Adapters\Mock\MockAdapter;
use SocialDispatch\Notifications\NoticeStore;
use SocialDispatch\Plugin;
use SocialDispatch\PostTypes\SocialPost;
use SocialDispatch\Workflow\Transition;

/**
 * Protects section 11 of docs/ARCHITECTURE.md: who is told what, by notice and by email.
 *
 * @since 0.2.0
 * @covers \SocialDispatch\Notifications\Notifier
 * @covers \SocialDispatch\Notifications\Recipients
 * @covers \SocialDispatch\Notifications\NoticeStore
 */
final class NotifierTest extends IntegrationTestCase {

	/**
	 * The account.
	 *
	 * @since 0.2.0
	 * @var int
	 */
	private int $account = 0;

	/**
	 * An author holding Create.
	 *
	 * @since 0.2.0
	 * @var int
	 */
	private int $author = 0;

	/**
	 * An approver holding Approve through a user grant.
	 *
	 * @since 0.2.0
	 * @var int
	 */
	private int $approver = 0;

	/**
	 * Sets up an author and an approver on a mock account.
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
		$this->account  = $this->account();
		$this->author   = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->approver = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->grant( $this->account, 'user', (string) $this->author, 'create' );
		$this->grant( $this->account, 'user', (string) $this->approver, 'approve' );
		reset_phpmailer_instance();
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
		remove_all_filters( 'socdis_notification_email' );
		Plugin::instance()->registry()->flush();
		parent::tear_down();
	}

	/**
	 * Makes a draft target by the author.
	 *
	 * @since 0.2.0
	 *
	 * @param string $text The post text.
	 * @return int The target ID.
	 */
	private function draft( string $text ): int {
		$post    = self::factory()->post->create(
			array(
				'post_author'  => $this->author,
				'post_type'    => SocialPost::TYPE,
				'post_title'   => '',
				'post_content' => $text,
			)
		);
		$created = Plugin::instance()->workflow()->create( $post, $this->account, $this->author, 'Author' );
		$this->assertNotNull( $created->target );
		return $created->target->id;
	}

	/**
	 * The messages of a user's notices.
	 *
	 * @since 0.2.0
	 *
	 * @param int $user_id The user.
	 * @return list<string> The messages.
	 */
	private static function notices( int $user_id ): array {
		return array_column( ( new NoticeStore() )->all( $user_id ), 'message' );
	}

	/**
	 * The addresses emailed so far.
	 *
	 * @since 0.2.0
	 *
	 * @return list<string> Recipient addresses, in order.
	 */
	private static function mailed(): array {
		return array_column( self::mails(), 'to' );
	}

	/**
	 * A user's email address.
	 *
	 * @since 0.2.0
	 *
	 * @param int $user_id The user.
	 * @return string The address.
	 */
	private static function address( int $user_id ): string {
		$user = get_userdata( $user_id );
		return false === $user ? '' : $user->user_email;
	}

	/**
	 * T2: approvers of the account are told when a target becomes pending there; the author, who did it, is not.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_approvers_are_told_of_a_pending_target(): void {
		$outsider = self::factory()->user->create( array( 'role' => 'editor' ) );
		$other    = $this->account( 'page-2' );
		$this->grant( $other, 'user', (string) $outsider, 'approve' );
		$id = $this->draft( 'Please approve me' );

		$this->assertTrue( Plugin::instance()->workflow()->apply( $id, Transition::Submit, $this->author )->is_ok() );

		$this->assertCount( 1, self::notices( $this->approver ) );
		$this->assertStringContainsString( 'waiting for approval: Please approve me', self::notices( $this->approver )[0] );
		$this->assertSame( array(), self::notices( $this->author ) );
		$this->assertSame( array(), self::notices( $outsider ), 'Approve on another account earns no notice (grants never carry over).' );
		// Administrators hold every grant by default, so they are approvers too and are mailed as well.
		$this->assertContains( self::address( $this->approver ), self::mailed() );
		$this->assertNotContains( self::address( $this->author ), self::mailed() );
		$this->assertNotContains( self::address( $outsider ), self::mailed() );
		$this->assertStringContainsString( 'socdis_item=', self::mails()[0]['body'] ?? '' );
	}

	/**
	 * Rule: approvers through a role, and administrators when "administrators get all grants" is on, are found too.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_role_approvers_and_administrators_are_found(): void {
		$this->grant( $this->account, 'role', 'author', 'approve' );
		$by_role = self::factory()->user->create( array( 'role' => 'author' ) );
		$admin   = self::factory()->user->create( array( 'role' => 'administrator' ) );
		Plugin::instance()->resolver()->flush();
		$id = $this->draft( 'Many eyes' );

		$this->assertTrue( Plugin::instance()->workflow()->apply( $id, Transition::Submit, $this->author )->is_ok() );

		$this->assertCount( 1, self::notices( $by_role ) );
		$this->assertCount( 1, self::notices( $admin ) );
		$this->assertCount( 1, self::notices( $this->approver ) );
	}

	/**
	 * T5: the author is told of a rejection, with the comment.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_the_author_is_told_of_a_rejection_with_the_comment(): void {
		$id       = $this->draft( 'Not good enough' );
		$workflow = Plugin::instance()->workflow();
		$this->assertTrue( $workflow->apply( $id, Transition::Submit, $this->author )->is_ok() );
		reset_phpmailer_instance();

		$this->assertTrue( $workflow->apply( $id, Transition::Reject, $this->approver, array( 'comment' => 'Fix the typo' ) )->is_ok() );

		$this->assertStringContainsString( 'rejected', self::notices( $this->author )[0] ?? '' );
		$this->assertStringContainsString( 'Fix the typo', self::notices( $this->author )[0] ?? '' );
		$this->assertSame( array( self::address( $this->author ) ), self::mailed() );
	}

	/**
	 * T4, T10 and T12: the author is told of approval and of a failure by notice and email, and of a publish by notice only.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_the_author_is_told_of_approval_publish_and_failure(): void {
		$workflow = Plugin::instance()->workflow();
		$good     = $this->draft( 'Goes out' );
		$bad      = $this->draft( 'Breaks [fail]' );
		foreach ( array( $good, $bad ) as $id ) {
			$this->assertTrue( $workflow->apply( $id, Transition::Submit, $this->author )->is_ok() );
			$this->assertTrue( $workflow->apply( $id, Transition::Approve, $this->approver )->is_ok() );
		}
		$this->assertCount( 2, self::notices( $this->author ) );
		reset_phpmailer_instance();

		Plugin::instance()->send_job()->send( $good );
		$this->assertStringContainsString( 'was published', self::notices( $this->author )[2] ?? '' );
		$this->assertSame( array(), self::mailed(), 'A success leaves a notice but sends no email.' );

		Plugin::instance()->send_job()->send( $bad );
		$this->assertStringContainsString( 'could not be sent', self::notices( $this->author )[3] ?? '' );
		// The author wrote it and the approver authorised it; both hear that it failed.
		$this->assertEqualsCanonicalizing( array( self::address( $this->author ), self::address( $this->approver ) ), self::mailed() );
	}

	/**
	 * Section 4.2: the author is told when an approver changed their pending content; an author's own edit tells nobody.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_the_author_is_told_of_a_review_edit(): void {
		$id = $this->draft( 'Teh typo' );
		$this->assertSame( 200, $this->rest( $this->author, 'POST', '/targets/' . $id, array( 'override' => array( 'text' => 'Teh typo, still' ) ) )->get_status() );
		$this->assertTrue( Plugin::instance()->workflow()->apply( $id, Transition::Submit, $this->author )->is_ok() );
		$this->assertSame( array(), self::notices( $this->author ) );

		$this->assertSame( 200, $this->rest( $this->approver, 'POST', '/targets/' . $id, array( 'override' => array( 'text' => 'The typo, fixed' ) ) )->get_status() );

		$this->assertCount( 1, self::notices( $this->author ) );
		$this->assertStringContainsString( 'An approver changed your post', self::notices( $this->author )[0] );
	}

	/**
	 * Rule: the `socdis_notification_email` filter and the setting turn emails off; the notice is still left.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_emails_can_be_turned_off(): void {
		add_filter( 'socdis_notification_email', '__return_false' );
		$first = $this->draft( 'Quiet one' );
		$this->assertTrue( Plugin::instance()->workflow()->apply( $first, Transition::Submit, $this->author )->is_ok() );
		remove_all_filters( 'socdis_notification_email' );

		update_option( 'socdis_settings', array( 'email_notifications' => false ) );
		$second = $this->draft( 'Quiet two' );
		$this->assertTrue( Plugin::instance()->workflow()->apply( $second, Transition::Submit, $this->author )->is_ok() );
		delete_option( 'socdis_settings' );

		$this->assertCount( 2, self::notices( $this->approver ) );
		$this->assertSame( array(), self::mailed() );
	}

	/**
	 * Rule: a user keeps at most 20 notices, dismisses one by its ID, or all at once.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_the_notice_store_is_bounded_and_dismissible(): void {
		$store = new NoticeStore();
		for ( $i = 1; $i <= NoticeStore::LIMIT + 5; $i++ ) {
			$store->add( $this->author, 0 === $i % 2 ? 'warning' : 'made-up-type', 'Notice ' . $i );
		}
		$store->add( 0, 'info', 'For nobody' );
		$store->add( $this->author, 'info', '' );

		$all = $store->all( $this->author );
		$this->assertCount( NoticeStore::LIMIT, $all );
		$this->assertSame( 'Notice 6', $all[0]['message'] );
		$this->assertSame( 'info', $all[1]['type'], 'An unknown type becomes "info".' );

		$store->dismiss( $this->author, $all[0]['id'] );
		$store->dismiss( $this->author, 'no-such-id' );
		$this->assertCount( NoticeStore::LIMIT - 1, $store->all( $this->author ) );

		$store->dismiss( $this->author );
		$this->assertSame( array(), $store->all( $this->author ) );
	}
}
