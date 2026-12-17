<?php
/**
 * Tests for the View only right and for rejecting a whole post.
 *
 * @package SocialDispatch\Tests
 * @since   2.1.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Security;

use SocialDispatch\Access\MetaCapabilities;
use SocialDispatch\Adapters\Data;
use SocialDispatch\Database\Schema;
use SocialDispatch\Notifications\NoticeStore;
use SocialDispatch\Plugin;
use SocialDispatch\Tests\Integration\IntegrationTestCase;
use SocialDispatch\Workflow\State;

/**
 * Protects docs/ARCHITECTURE.md, section 4.2, addition 5 (View only) and the
 * whole-post rejection of backlog B5 (since 2.1.0).
 *
 * @since 2.1.0
 * @covers \SocialDispatch\Rest\ItemsController
 * @covers \SocialDispatch\Rest\TargetsController
 * @covers \SocialDispatch\Access\MetaCapabilities
 * @covers \SocialDispatch\Permissions\TruthTable
 */
final class ViewOnlyTest extends IntegrationTestCase {

	/**
	 * Creates a user with a role.
	 *
	 * @since 2.1.0
	 *
	 * @param string $role The role.
	 * @return int The user ID.
	 */
	private function user( string $role ): int {
		return self::factory()->user->create( array( 'role' => $role ) );
	}

	/**
	 * Shares a new post of an author to accounts, as drafts.
	 *
	 * @since 2.1.0
	 *
	 * @param int $author   The author, who holds Create on the accounts.
	 * @param int ...$accounts The accounts.
	 * @return array{0: int, 1: list<int>} The post and its targets, in the order of the accounts.
	 */
	private function shared( int $author, int ...$accounts ): array {
		$post    = self::factory()->post->create( array( 'post_author' => $author ) );
		$targets = array();
		foreach ( $accounts as $account ) {
			$body      = self::body( $this->rest( $author, 'POST', '/items/' . $post . '/targets', array( 'account_id' => $account ) ) );
			$ids       = array_column( self::rows( $body['targets'] ?? null ), 'id' );
			$targets[] = Data::int( array( 'id' => end( $ids ) ), 'id' );
		}
		return array( $post, $targets );
	}

	/**
	 * Puts a target in a state, as if it had got there.
	 *
	 * @since 2.1.0
	 *
	 * @param int   $target The target.
	 * @param State $state  The state.
	 * @return void
	 */
	private static function set_state( int $target, State $state ): void {
		Schema::db()->update( Schema::targets(), array( 'state' => $state->value ), array( 'id' => $target ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test setup in the plugin's own table.
	}

	/**
	 * Rule (addition 5): someone with View alone opens the plugin and sees an account's posts from the moment they are submitted, never a draft, and can change nothing; another account stays hidden.
	 *
	 * @since 2.1.0
	 *
	 * @return void
	 */
	public function test_view_only_sees_submitted_posts_and_changes_nothing(): void {
		$account = $this->account();
		$other   = $this->account( 'page-2' );
		$author  = $this->user( 'author' );
		$viewer  = $this->user( 'subscriber' );
		$this->grant( $account, 'user', (string) $author, 'create' );
		$this->grant( $other, 'user', (string) $author, 'create' );
		$this->assertFalse( user_can( $viewer, MetaCapabilities::USE_PLUGIN ), 'Without a right the menu stays hidden.' );
		$this->grant( $account, 'role', 'subscriber', 'view' );
		Plugin::instance()->resolver()->flush();

		$this->assertTrue( user_can( $viewer, MetaCapabilities::USE_PLUGIN ), 'A right handed out to a role opens the plugin.' );
		$this->assertFalse( user_can( $viewer, MetaCapabilities::COMPOSE ), 'View writes nothing.' );
		$this->assertSame( array( 'view' ), Plugin::instance()->resolver()->effective( $viewer, $account )->names() );

		list( $post, $targets ) = $this->shared( $author, $account, $other );
		list( $here, $there )   = $targets;

		$this->assertSame( 403, $this->rest( $viewer, 'GET', '/targets/' . $here )->get_status(), 'A draft is still its author\'s own.' );
		$this->assertSame( 403, $this->rest( $viewer, 'GET', '/items/' . $post )->get_status(), 'A post with drafts only is not shown at all.' );

		self::set_state( $here, State::PendingApproval );
		self::set_state( $there, State::PendingApproval );
		$shown = self::body( $this->rest( $viewer, 'GET', '/targets/' . $here ) );
		$this->assertFalse( $shown['partial'] ?? null );
		$this->assertSame( array(), $shown['actions'] ?? null, 'Looking is all View does.' );
		$item = self::rows( self::body( $this->rest( $viewer, 'GET', '/items/' . $post ) )['targets'] ?? null );
		$this->assertCount( 2, $item, 'Once submitted, the post opens; the other account shows only its label and state.' );
		$this->assertSame( array( false, true ), array_column( $item, 'partial' ) );
		$this->assertSame( 403, $this->rest( $viewer, 'GET', '/targets/' . $there )->get_status(), 'A right on one account shows nothing on another.' );

		foreach ( array( 'approve', 'reject', 'withdraw' ) as $transition ) {
			$this->assertSame( 403, $this->rest( $viewer, 'POST', '/targets/' . $here . '/' . $transition, array( 'comment' => 'No.' ) )->get_status(), $transition );
		}
		$this->assertSame( 403, $this->rest( $viewer, 'POST', '/targets/' . $here, array( 'override' => array( 'text' => 'Mine now' ) ) )->get_status() );
		$this->assertSame( State::PendingApproval, Plugin::instance()->targets()->find( $here )?->state );

		foreach ( array( State::Scheduled, State::Sent, State::Failed, State::Deleted ) as $state ) {
			self::set_state( $here, $state );
			$shown = self::body( $this->rest( $viewer, 'GET', '/targets/' . $here ) );
			$this->assertFalse( $shown['partial'] ?? null, $state->value );
			$this->assertSame( array(), $shown['actions'] ?? null, $state->value );
		}

		$queue = self::body( $this->rest( $viewer, 'GET', '/queue' ) );
		$this->assertSame( array( $here ), array_column( self::rows( $queue['targets'] ?? null ), 'id' ), 'The list and the calendar show what View shows, and only that.' );
		$accounts = self::rows( self::body( $this->rest( $viewer, 'GET', '/accounts' ) ) );
		$this->assertSame( array( $account ), array_column( $accounts, 'id' ) );
	}

	/**
	 * Rule (B5): a post is rejected on every account where it waits for the user's approval, with one required reason; an account the user may only look at is left alone, and one they may not see is not mentioned.
	 *
	 * @since 2.1.0
	 *
	 * @return void
	 */
	public function test_a_whole_post_is_rejected_with_one_reason(): void {
		$first    = $this->account();
		$second   = $this->account( 'page-2' );
		$watched  = $this->account( 'page-3' );
		$hidden   = $this->account( 'page-4' );
		$author   = $this->user( 'author' );
		$approver = $this->user( 'editor' );
		foreach ( array( $first, $second, $watched, $hidden ) as $account ) {
			$this->grant( $account, 'user', (string) $author, 'create' );
		}
		$this->grant( $first, 'user', (string) $approver, 'approve' );
		$this->grant( $second, 'user', (string) $approver, 'approve' );
		$this->grant( $watched, 'user', (string) $approver, 'view' );

		list( $post, $targets ) = $this->shared( $author, $first, $second, $watched, $hidden );
		$published              = self::body( $this->rest( $author, 'POST', '/items/' . $post . '/publish' ) );
		$this->assertCount( 4, self::rows( $published['done'] ?? null ) );
		( new NoticeStore() )->dismiss( $author );
		$path = '/items/' . $post . '/reject';

		$blank = $this->rest( $approver, 'POST', $path, array( 'comment' => ' ' ) );
		$this->assertSame( 422, $blank->get_status() );
		$this->assertSame( 'comment_required', Data::arr( self::body( $blank ), 'data' )['reason'] ?? null );
		$this->assertSame( 400, $this->rest( $approver, 'POST', $path )->get_status(), 'The reason is a required field.' );
		foreach ( $targets as $target ) {
			$this->assertSame( State::PendingApproval, Plugin::instance()->targets()->find( $target )?->state, 'A missing reason rejects nothing.' );
		}
		$this->assertSame( 403, $this->rest( $this->user( 'editor' ), 'POST', $path, array( 'comment' => 'No.' ) )->get_status(), 'Uniform denial for someone with no right.' );

		$body = self::body( $this->rest( $approver, 'POST', $path, array( 'comment' => 'Wrong date in the text.' ) ) );
		$this->assertEqualsCanonicalizing( array( $targets[0], $targets[1] ), array_column( self::rows( $body['done'] ?? null ), 'id' ) );
		$skipped = self::rows( $body['skipped'] ?? null );
		$this->assertSame( array( $targets[2] ), array_column( $skipped, 'id' ), 'The account the approver only views is listed as left alone; the hidden one is not named.' );
		$this->assertSame( 'not_allowed', $skipped[0]['reason'] ?? null );

		foreach ( array( 0, 1 ) as $i ) {
			$target = Plugin::instance()->targets()->find( $targets[ $i ] );
			$this->assertNotNull( $target );
			$this->assertSame( State::Draft, $target->state );
			$this->assertSame( 'Wrong date in the text.', $target->rejection_comment );
		}
		foreach ( array( 2, 3 ) as $i ) {
			$this->assertSame( State::PendingApproval, Plugin::instance()->targets()->find( $targets[ $i ] )?->state );
		}
		$notices = array_column( ( new NoticeStore() )->all( $author ), 'message' );
		$this->assertCount( 2, $notices, 'The author hears of each account.' );
		foreach ( $notices as $notice ) {
			$this->assertStringContainsString( 'Comment: Wrong date in the text.', $notice );
		}
		$this->assertContains(
			array(
				'event'  => 'target.reject',
				'result' => 'ok',
			),
			$this->audit_events()
		);
		$this->assertNotContains(
			array(
				'event'  => 'target.reject',
				'result' => 'denied',
			),
			$this->audit_events(),
			'Accounts the approver may not reject on are not tried, so no refusal is logged.'
		);
	}

	/**
	 * Rule (B5): rejecting every account an approver can see leaves them nothing to see, and the answer still says what was done instead of a denial.
	 *
	 * @since 2.1.0
	 *
	 * @return void
	 */
	public function test_rejecting_all_an_approver_sees_answers_with_what_was_done(): void {
		$account  = $this->account();
		$author   = $this->user( 'author' );
		$approver = $this->user( 'author' );
		$this->grant( $account, 'user', (string) $author, 'create' );
		$this->grant( $account, 'user', (string) $approver, 'approve' );
		list( $post, $targets ) = $this->shared( $author, $account );
		$this->rest( $author, 'POST', '/items/' . $post . '/publish' );

		$response = $this->rest( $approver, 'POST', '/items/' . $post . '/reject', array( 'comment' => 'Not this week.' ) );
		$this->assertSame( 200, $response->get_status() );
		$body = self::body( $response );
		$this->assertTrue( $body['item_hidden'] ?? null );
		$this->assertSame( $targets, array_column( self::rows( $body['done'] ?? null ), 'id' ) );
		$this->assertArrayNotHasKey( 'targets', $body, 'Nothing of the post itself is shown to someone who may no longer see it.' );
		$this->assertSame( 403, $this->rest( $approver, 'GET', '/items/' . $post )->get_status() );
	}
}
