<?php
/**
 * Tests for taking an account off a post again while its target is a draft.
 *
 * @package SocialDispatch\Tests
 * @since   2.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Security;

use SocialDispatch\Adapters\Data;
use SocialDispatch\Database\Schema;
use SocialDispatch\Events\Occurrence;
use SocialDispatch\Events\OccurrenceRepository;
use SocialDispatch\Events\OccurrenceRow;
use SocialDispatch\Plugin;
use SocialDispatch\PostTypes\Records;
use SocialDispatch\Targets\Target;
use SocialDispatch\Tests\Integration\IntegrationTestCase;
use SocialDispatch\Workflow\State;

/**
 * Protects docs/ARCHITECTURE.md, section 5, T20 (since 2.2.0): a draft is
 * taken off its post by whoever could have added it, and by nobody else;
 * nothing further along is removed, and nothing that still has an event on
 * its platform.
 *
 * @since 2.2.0
 * @covers \SocialDispatch\Rest\ItemsController
 * @covers \SocialDispatch\Workflow\Workflow
 * @covers \SocialDispatch\Targets\TargetRepository
 * @covers \SocialDispatch\Targets\TransitionHooks
 * @covers \SocialDispatch\Events\OccurrenceRepository
 * @covers \SocialDispatch\Permissions\TruthTable
 */
final class RemoveDraftTest extends IntegrationTestCase {

	/**
	 * Creates a user with a role.
	 *
	 * @since 2.2.0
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
	 * @since 2.2.0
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
	 * @since 2.2.0
	 *
	 * @param int   $target The target.
	 * @param State $state  The state.
	 * @return void
	 */
	private static function set_state( int $target, State $state ): void {
		Schema::db()->update( Schema::targets(), array( 'state' => $state->value ), array( 'id' => $target ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test setup in the plugin's own table.
	}

	/**
	 * Asks to take a target off a post.
	 *
	 * @since 2.2.0
	 *
	 * @param int $user   Who asks.
	 * @param int $post   The post.
	 * @param int $target The target.
	 * @return \WP_REST_Response The answer.
	 */
	private function remove( int $user, int $post, int $target ): \WP_REST_Response {
		return $this->rest( $user, 'POST', '/items/' . $post . '/targets/' . $target . '/remove' );
	}

	/**
	 * How often an audit entry was written.
	 *
	 * @since 2.2.0
	 *
	 * @param string $result `ok` or `denied`.
	 * @return int The number of `target.remove` entries with that result.
	 */
	private function removals( string $result ): int {
		$entry = array(
			'event'  => 'target.remove',
			'result' => $result,
		);
		return count( array_keys( $this->audit_events(), $entry, true ) );
	}

	/**
	 * Rule (T20): the author takes an account off their post while it is a draft; the row and what was written for the account go, the account can be added again, the removal is audited and `socdis_target_removed` fires once.
	 *
	 * @since 2.2.0
	 *
	 * @return void
	 */
	public function test_the_author_takes_a_draft_off_the_post(): void {
		$account = $this->account();
		$other   = $this->account( 'page-2' );
		$author  = $this->user( 'author' );
		$this->grant( $account, 'user', (string) $author, 'create' );
		$this->grant( $other, 'user', (string) $author, 'create' );
		list( $post, $targets ) = $this->shared( $author, $account, $other );
		list( $gone, $kept )    = $targets;
		$this->assertSame( 200, $this->rest( $author, 'POST', '/targets/' . $gone, array( 'override' => array( 'text' => 'Written for this account' ) ) )->get_status() );

		$shown = self::body( $this->rest( $author, 'GET', '/targets/' . $gone ) );
		$this->assertContains( 'remove', is_array( $shown['actions'] ?? null ) ? $shown['actions'] : array(), 'The screens learn from the target that it can be taken off.' );

		$heard  = array();
		$listen = static function ( mixed $target, mixed $actor ) use ( &$heard ): void {
			$heard[] = array( $target instanceof Target ? $target->id : 0, $actor );
		};
		add_action( 'socdis_target_removed', $listen, 10, 2 );
		try {
			$response = $this->remove( $author, $post, $gone );
		} finally {
			remove_action( 'socdis_target_removed', $listen, 10 );
		}

		$this->assertSame( 200, $response->get_status() );
		$body = self::body( $response );
		$this->assertSame( array( $kept ), array_column( self::rows( $body['targets'] ?? null ), 'id' ), 'The answer is the post as it is now.' );
		$this->assertSame( array( $account ), array_column( self::rows( $body['available_accounts'] ?? null ), 'id' ), 'The account is offered again.' );
		$this->assertNull( Plugin::instance()->targets()->find( $gone ) );
		$this->assertNotNull( Plugin::instance()->targets()->find( $kept ), 'Only the one account goes.' );
		$this->assertSame( array( array( $gone, $author ) ), $heard, 'The hook fires once, with the target as it was and who removed it.' );
		$this->assertSame( 1, $this->removals( 'ok' ) );

		$again = self::rows( self::body( $this->rest( $author, 'POST', '/items/' . $post . '/targets', array( 'account_id' => $account ) ) )['targets'] ?? null );
		$fresh = array_values( array_filter( $again, static fn ( array $target ): bool => ( $target['id'] ?? 0 ) !== $kept ) );
		$this->assertCount( 1, $fresh );
		$this->assertNotSame( $gone, $fresh[0]['id'] ?? null );
		$this->assertSame( array(), $fresh[0]['override'] ?? null, 'Added again it starts empty: what was written went with the draft.' );

		$this->assertSame( 403, $this->remove( $author, $post, $gone )->get_status(), 'A second request finds nothing, and says no more than that.' );
	}

	/**
	 * Rule (truth table, column 30): only Create on the account together with the right to edit the post removes a draft. Every other right, Create on a post that is not one's own, and the right to edit alone are refused with the uniform denial, and the draft stays.
	 *
	 * @since 2.2.0
	 *
	 * @return void
	 */
	public function test_nobody_without_create_on_their_own_post_takes_a_draft_off(): void {
		$account   = $this->account();
		$author    = $this->user( 'author' );
		$colleague = $this->user( 'author' );
		$editor    = $this->user( 'editor' );
		$reviewer  = $this->user( 'editor' );
		$outsider  = $this->user( 'subscriber' );
		$this->grant( $account, 'user', (string) $author, 'create' );
		// Create on the account, but the post belongs to someone else and an author may not edit it.
		$this->grant( $account, 'user', (string) $colleague, 'create' );
		// May edit the post like any editor, and holds every right that does not include Create.
		$this->grant( $account, 'user', (string) $reviewer, 'approve', 'manage', 'delete', 'view' );
		list( $post, $targets ) = $this->shared( $author, $account );
		$target                 = $targets[0];

		foreach (
			array(
				'Create without the post' => $colleague,
				'the post without Create' => $editor,
				'every right but Create'  => $reviewer,
				'no right at all'         => $outsider,
			) as $who => $user
		) {
			$response = $this->remove( $user, $post, $target );
			$this->assertSame( 403, $response->get_status(), $who );
			$this->assertSame( 'socdis_forbidden', $response->as_error()?->get_error_code(), $who );
			$this->assertSame( State::Draft, Plugin::instance()->targets()->find( $target )?->state, $who );
		}
		$this->assertSame( 0, $this->removals( 'ok' ) );
		$this->assertGreaterThanOrEqual( 1, $this->removals( 'denied' ), 'A refusal on a draft that exists is written to the audit log.' );

		$this->assertSame( 401, $this->remove( 0, $post, $target )->get_status(), 'Logged out, the plugin answers nothing.' );

		// Someone who could have added the account may take it off, whoever added it.
		$this->grant( $account, 'user', (string) $editor, 'create' );
		Plugin::instance()->resolver()->flush();
		$this->assertSame( 200, $this->remove( $editor, $post, $target )->get_status() );
		$this->assertNull( Plugin::instance()->targets()->find( $target ) );
	}

	/**
	 * Rule (T20): the target has to belong to the post that is named, and both have to exist; anything else gets the uniform denial, which tells nothing about another post's targets.
	 *
	 * @since 2.2.0
	 *
	 * @return void
	 */
	public function test_a_target_of_another_post_is_not_taken_off(): void {
		$account = $this->account();
		$author  = $this->user( 'author' );
		$this->grant( $account, 'user', (string) $author, 'create' );
		list( $post, $targets )  = $this->shared( $author, $account );
		list( $second, $others ) = $this->shared( $author, $account );
		$never_shared            = self::factory()->post->create( array( 'post_author' => $author ) );
		$missing                 = max( $targets[0], $others[0] ) + 1000;

		$this->assertSame( 403, $this->remove( $author, $post, $others[0] )->get_status(), 'Another post\'s target.' );
		$this->assertSame( 403, $this->remove( $author, $never_shared, $targets[0] )->get_status(), 'A post that was never shared.' );
		$this->assertSame( 403, $this->remove( $author, $post, $missing )->get_status(), 'A target that does not exist.' );
		$this->assertSame( 403, $this->remove( $author, $missing, $targets[0] )->get_status(), 'A post that does not exist.' );
		$this->assertSame( 403, $this->remove( $author, $post, 0 )->get_status() );
		$this->assertNotNull( Plugin::instance()->targets()->find( $targets[0] ) );
		$this->assertNotNull( Plugin::instance()->targets()->find( $others[0] ) );
		$this->assertSame( 0, $this->removals( 'ok' ) );

		// The record's own ID names the same item as the post it is attached to.
		$record = Records::item_for( $second );
		$this->assertGreaterThan( 0, $record );
		$this->assertNotSame( $second, $record );
		$this->assertSame( 200, $this->remove( $author, $record, $others[0] )->get_status() );
		$this->assertNull( Plugin::instance()->targets()->find( $others[0] ) );
	}

	/**
	 * Rule (T20): only a draft goes. From the moment a target is submitted or sent it is withdrawn or deleted through its own transition, which keeps the row; its author is told the state is wrong, and someone who may not see it gets the uniform denial.
	 *
	 * @since 2.2.0
	 *
	 * @return void
	 */
	public function test_only_a_draft_is_taken_off(): void {
		$account  = $this->account();
		$author   = $this->user( 'author' );
		$stranger = $this->user( 'author' );
		$this->grant( $account, 'user', (string) $author, 'create', 'send', 'delete' );
		list( $post, $targets ) = $this->shared( $author, $account );
		$target                 = $targets[0];

		foreach ( State::cases() as $state ) {
			if ( State::Draft === $state ) {
				continue;
			}
			self::set_state( $target, $state );
			$response = $this->remove( $author, $post, $target );
			$this->assertSame( 409, $response->get_status(), $state->value );
			$this->assertSame( 'socdis_invalid_state', $response->as_error()?->get_error_code(), $state->value );
			$this->assertSame( 403, $this->remove( $stranger, $post, $target )->get_status(), $state->value );
			$this->assertSame( $state, Plugin::instance()->targets()->find( $target )?->state, $state->value );

			$shown = self::body( $this->rest( $author, 'GET', '/targets/' . $target ) );
			$this->assertNotContains( 'remove', is_array( $shown['actions'] ?? null ) ? $shown['actions'] : array(), $state->value );
		}
		$this->assertSame( 0, $this->removals( 'ok' ) );
		$this->assertSame( 0, $this->removals( 'denied' ), 'A wrong state is not a refusal of a right.' );

		self::set_state( $target, State::Draft );
		$this->assertSame( 200, $this->remove( $author, $post, $target )->get_status() );
	}

	/**
	 * Rule (threat 23): nothing is taken off a record that is in the trash until it is restored, as nothing is added to one.
	 *
	 * @since 2.2.0
	 *
	 * @return void
	 */
	public function test_a_record_in_the_trash_keeps_its_drafts(): void {
		$account = $this->account();
		$author  = $this->user( 'author' );
		$this->grant( $account, 'user', (string) $author, 'create' );
		list( $post, $targets ) = $this->shared( $author, $account );
		$target                 = $targets[0];
		$record                 = Records::item_for( $post );

		wp_trash_post( $record );
		$this->assertSame( 403, $this->remove( $author, $post, $target )->get_status() );
		$this->assertSame( 403, $this->remove( $author, $record, $target )->get_status() );
		$this->assertNotNull( Plugin::instance()->targets()->find( $target ) );

		wp_untrash_post( $record );
		$this->assertSame( 200, $this->remove( $author, $post, $target )->get_status() );
	}

	/**
	 * Rule (threat 23): a draft that still has an event on its platform stays, because its row is the only way to delete that event from here. Once the plugin knows the event is gone from the platform, the draft goes, and what was recorded for it goes with it.
	 *
	 * @since 2.2.0
	 *
	 * @return void
	 */
	public function test_a_draft_with_an_event_on_its_platform_stays(): void {
		$account = $this->account();
		$author  = $this->user( 'author' );
		$this->grant( $account, 'user', (string) $author, 'create' );
		list( $post, $targets ) = $this->shared( $author, $account );
		$target                 = $targets[0];
		$events                 = new OccurrenceRepository();
		$start                  = time() + 86400;
		// As after a send that made the first date of a series, failed on the second and was withdrawn to a draft.
		$events->save_live( $target, new Occurrence( Occurrence::SINGLE, $start, $start + 3600 ), 'event-1', 'https://example.org/events/1', str_repeat( 'a', 64 ) );

		$response = $this->remove( $author, $post, $target );
		$this->assertSame( 422, $response->get_status() );
		$refused = self::body( $response );
		$this->assertSame( 'socdis_guard_failed', $refused['code'] ?? null );
		$this->assertSame( 'still_on_platform', Data::arr( $refused, 'data' )['reason'] ?? null );
		$this->assertNotNull( Plugin::instance()->targets()->find( $target ) );
		$this->assertCount( 1, $events->for_target( $target ), 'The record of the event is untouched.' );
		$this->assertSame( 0, $this->removals( 'ok' ) );

		// An event the plugin no longer follows is still an event on the platform.
		$row = $events->for_target( $target )[ Occurrence::SINGLE ];
		$events->set_status( $row->id, OccurrenceRow::ORPHANED );
		$this->assertSame( 422, $this->remove( $author, $post, $target )->get_status() );

		$events->set_status( $row->id, OccurrenceRow::DELETED );
		$this->assertSame( 200, $this->remove( $author, $post, $target )->get_status() );
		$this->assertNull( Plugin::instance()->targets()->find( $target ) );
		$this->assertSame( array(), $events->for_target( $target ), 'Nothing is left pointing at a target that is gone.' );
	}

	/**
	 * Rule (T20): taking the last account off leaves the post as it was before it was shared: nothing to see for anyone else, and its author can share it again.
	 *
	 * @since 2.2.0
	 *
	 * @return void
	 */
	public function test_the_last_account_can_go_and_the_post_can_be_shared_again(): void {
		$account  = $this->account();
		$author   = $this->user( 'author' );
		$approver = $this->user( 'subscriber' );
		$this->grant( $account, 'user', (string) $author, 'create' );
		$this->grant( $account, 'user', (string) $approver, 'approve' );
		list( $post, $targets ) = $this->shared( $author, $account );
		$record                 = Records::item_for( $post );

		$body = self::body( $this->remove( $author, $post, $targets[0] ) );
		$this->assertSame( array(), $body['targets'] ?? null );
		$this->assertSame( $record, $body['record_id'] ?? null, 'The empty record stays and is used again.' );
		$this->assertSame( 403, $this->rest( $approver, 'GET', '/items/' . $post )->get_status() );
		$queue = self::body( $this->rest( $author, 'GET', '/queue', array( 'group' => 'post' ) ) );
		$this->assertSame( array(), $queue['posts'] ?? null, 'A post that is shared nowhere is not in the list.' );

		$again = self::body( $this->rest( $author, 'POST', '/items/' . $post . '/targets', array( 'account_id' => $account ) ) );
		$this->assertCount( 1, self::rows( $again['targets'] ?? null ) );
		$this->assertSame( $record, $again['record_id'] ?? null );
	}
}
