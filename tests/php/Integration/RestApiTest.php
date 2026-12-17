<?php
/**
 * Integration tests for the REST API the screens use.
 *
 * @package SocialDispatch\Tests
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Integration;

use SocialDispatch\Database\Schema;
use SocialDispatch\Plugin;
use SocialDispatch\PostTypes\SocialPost;
use SocialDispatch\Queue\ActionSchedulerQueue;
use SocialDispatch\Rest\TargetsController;

/**
 * Protects the routes of docs/ARCHITECTURE.md, section 9, working against a real WordPress.
 *
 * @since 0.2.0
 * @group integration
 * @covers \SocialDispatch\Rest\Controller
 * @covers \SocialDispatch\Rest\AccountsController
 * @covers \SocialDispatch\Rest\GrantsController
 * @covers \SocialDispatch\Rest\ItemsController
 * @covers \SocialDispatch\Rest\TargetsController
 * @covers \SocialDispatch\Rest\TargetPresenter
 * @covers \SocialDispatch\Targets\OverrideInput
 * @covers \SocialDispatch\Targets\TargetRepository::search
 * @covers \SocialDispatch\Accounts\AccountRepository::update
 */
final class RestApiTest extends IntegrationTestCase {

	/**
	 * Creates a user.
	 *
	 * @since 0.2.0
	 *
	 * @param string $role The role.
	 * @return int The user ID.
	 */
	private function user( string $role ): int {
		return self::factory()->user->create( array( 'role' => $role ) );
	}

	/**
	 * Writes a social post with one draft target, through the API.
	 *
	 * @since 0.2.0
	 *
	 * @param int    $author  The author.
	 * @param int    $account The account.
	 * @param string $text    The post text.
	 * @return array{item: int, target: int} The new IDs.
	 */
	private function compose( int $author, int $account, string $text = 'Hello from the composer' ): array {
		$item = self::body( $this->rest( $author, 'POST', '/items', array( 'text' => $text ) ) );
		$this->assertIsInt( $item['id'] ?? null );
		$with = self::body( $this->rest( $author, 'POST', '/items/' . $item['id'] . '/targets', array( 'account_id' => $account ) ) );
		$this->assertIsArray( $with['targets'] ?? null );
		$this->assertIsArray( $with['targets'][0] ?? null );
		$this->assertIsInt( $with['targets'][0]['id'] ?? null );
		return array(
			'item'   => $item['id'],
			'target' => $with['targets'][0]['id'],
		);
	}

	/**
	 * End-to-end test 1: an author composes and submits, an approver fixes the text and approves, and the send is queued.
	 *
	 * Rule: approvers may edit a pending target and then approve it (section 4.2).
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_compose_submit_review_edit_and_approve(): void {
		$account  = $this->account();
		$author   = $this->user( 'author' );
		$approver = $this->user( 'editor' );
		$this->grant( $account, 'role', 'author', 'create' );
		$this->grant( $account, 'user', (string) $approver, 'approve' );

		$ids  = $this->compose( $author, $account );
		$post = get_post( $ids['item'] );
		$this->assertNotNull( $post );
		$this->assertSame( SocialPost::TYPE, $post->post_type );
		$this->assertSame( 'draft', $post->post_status );

		$published = self::body( $this->rest( $author, 'POST', '/items/' . $ids['item'] . '/publish' ) );
		$this->assertSame(
			array(
				array(
					'id'         => $ids['target'],
					'transition' => 'submit',
				),
			),
			$published['done'] ?? null,
			'With Create only, "publish item" submits for approval.'
		);

		$this->assertSame( 403, $this->rest( $author, 'POST', '/targets/' . $ids['target'] . '/approve' )->get_status(), 'Authors cannot approve.' );

		$queue = self::body( $this->rest( $approver, 'GET', '/queue', array( 'state' => 'pending_approval' ) ) );
		$this->assertIsArray( $queue['targets'] ?? null );
		$this->assertCount( 1, $queue['targets'] );
		$this->assertIsArray( $queue['targets'][0] );
		$this->assertSame( $ids['target'], $queue['targets'][0]['id'] ?? null );
		$this->assertEqualsCanonicalizing( array( 'edit_content', 'approve', 'reject' ), $queue['targets'][0]['actions'] ?? null );

		$edited = $this->rest( $approver, 'POST', '/targets/' . $ids['target'], array( 'override' => array( 'text' => 'Fixed by the approver' ) ) );
		$this->assertSame( 200, $edited->get_status() );

		$approved = self::body( $this->rest( $approver, 'POST', '/targets/' . $ids['target'] . '/approve' ) );
		$this->assertSame( 'scheduled', $approved['state'] ?? null );
		$this->assertFalse( $approved['partial'] ?? null, 'Since 2.1.0 Approve includes View, which shows a submitted post in every later state (truth table row A).' );
		$this->assertSame( array(), $approved['actions'] ?? null, 'Seeing it is all Approve does with a scheduled post.' );

		$seen = self::body( $this->rest( $author, 'GET', '/targets/' . $ids['target'] ) );
		$this->assertIsArray( $seen['content'] ?? null );
		$this->assertSame( 'Fixed by the approver', $seen['content']['text'] ?? null );
		$this->assertSame( array( 'withdraw' ), $seen['actions'] ?? null );
		$this->assertTrue( as_has_scheduled_action( ActionSchedulerQueue::SEND, array( $ids['target'], $approver ), ActionSchedulerQueue::GROUP ) );
	}

	/**
	 * Example 3 (Jane): "publish item" sends where she holds Send and submits where she holds only Create.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_publish_item_applies_the_best_transition_per_target(): void {
		$facebook = $this->account( 'page-a' );
		$bluesky  = $this->account( 'did-b' );
		$jane     = $this->user( 'author' );
		$this->grant( $facebook, 'user', (string) $jane, 'create', 'send' );
		$this->grant( $bluesky, 'user', (string) $jane, 'create' );

		$ids   = $this->compose( $jane, $facebook );
		$added = $this->rest( $jane, 'POST', '/items/' . $ids['item'] . '/targets', array( 'account_id' => $bluesky ) );
		$this->assertSame( 201, $added->get_status() );

		$body   = self::body( $this->rest( $jane, 'POST', '/items/' . $ids['item'] . '/publish' ) );
		$states = array();
		foreach ( self::rows( $body['targets'] ?? null ) as $target ) {
			$states[ Schema::int( $target['account_id'] ?? 0 ) ] = $target['state'] ?? null;
		}
		$this->assertSame(
			array(
				$facebook => 'scheduled',
				$bluesky  => 'pending_approval',
			),
			$states
		);
		$this->assertSame( array(), $body['skipped'] ?? null );
	}

	/**
	 * Example 15: a bulk approve checks each target alone and reports what was done and what was skipped, with reasons.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_bulk_approve_reports_done_and_skipped(): void {
		$allowed  = $this->account( 'page-a' );
		$other    = $this->account( 'page-b' );
		$author   = $this->user( 'author' );
		$approver = $this->user( 'editor' );
		$this->grant( $allowed, 'user', (string) $author, 'create' );
		$this->grant( $other, 'user', (string) $author, 'create' );
		$this->grant( $allowed, 'user', (string) $approver, 'approve' );

		$pending = $this->compose( $author, $allowed );
		$foreign = $this->compose( $author, $other );
		$draft   = $this->compose( $author, $allowed );
		$this->rest( $author, 'POST', '/targets/' . $pending['target'] . '/submit' );
		$this->rest( $author, 'POST', '/targets/' . $foreign['target'] . '/submit' );

		$body = self::body(
			$this->rest(
				$approver,
				'POST',
				'/targets/bulk',
				array(
					'ids'        => array( $pending['target'], $foreign['target'], $draft['target'], 999999 ),
					'transition' => 'approve',
				)
			)
		);

		$this->assertSame(
			array(
				array(
					'id'    => $pending['target'],
					'state' => 'scheduled',
				),
			),
			$body['done'] ?? null
		);
		$skipped = array();
		foreach ( self::rows( $body['skipped'] ?? null ) as $row ) {
			$skipped[ Schema::int( $row['id'] ?? 0 ) ] = $row['reason'] ?? null;
		}
		$this->assertSame(
			array(
				$foreign['target'] => 'denied',
				$draft['target']   => 'denied',
				999999             => 'denied',
			),
			$skipped,
			'A target on another account, a draft the approver may not see and a missing target are all refused the same way.'
		);
	}

	/**
	 * Guards answer with a reason the screen can show: 422 for a rejection without a comment, 409 for the wrong state.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_guard_and_state_errors(): void {
		$account = $this->account();
		$user    = $this->user( 'editor' );
		$this->grant( $account, 'user', (string) $user, 'create', 'approve' );
		Plugin::instance()->accounts()->update( $account, null, array( 'require_different_approver' => false ) );
		$ids = $this->compose( $user, $account );

		$this->assertSame( 409, $this->rest( $user, 'POST', '/targets/' . $ids['target'] . '/approve' )->get_status(), 'A draft cannot be approved.' );

		$this->rest( $user, 'POST', '/targets/' . $ids['target'] . '/submit' );
		$rejected = $this->rest( $user, 'POST', '/targets/' . $ids['target'] . '/reject', array( 'comment' => '  ' ) );
		$this->assertSame( 422, $rejected->get_status() );
		$this->assertSame( 'socdis_guard_failed', self::body( $rejected )['code'] ?? null );

		$with_comment = self::body( $this->rest( $user, 'POST', '/targets/' . $ids['target'] . '/reject', array( 'comment' => 'Needs a photo' ) ) );
		$this->assertSame( 'draft', $with_comment['state'] ?? null );
		$this->assertSame( 'Needs a photo', $with_comment['rejection_comment'] ?? null );

		$past = $this->rest( $user, 'POST', '/targets/' . $ids['target'] . '/bogus' );
		$this->assertSame( 400, $past->get_status(), 'An unknown transition fails the route schema.' );
		$this->assertNotContains( 'edit', TargetsController::user_transitions() );
	}

	/**
	 * Threats 11 and 16: an override is stored as plain text, with http(s) links and Media Library attachments only.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_override_input_is_sanitised(): void {
		$account = $this->account();
		$author  = $this->user( 'author' );
		$this->grant( $account, 'user', (string) $author, 'create' );
		$ids        = $this->compose( $author, $account );
		$attachment = self::factory()->attachment->create( array( 'post_mime_type' => 'image/jpeg' ) );
		$not_media  = self::factory()->post->create();

		$body = self::body(
			$this->rest(
				$author,
				'POST',
				'/targets/' . $ids['target'],
				array(
					'override' => array(
						'text'    => "Line one\n<script>alert(1)</script>Line two",
						'link'    => 'javascript:alert(1)',
						'media'   => array( $attachment, $not_media, $attachment, 'nope' ),
						'alt'     => array(
							$attachment => '<b>A photo</b>',
							$not_media  => 'Not media',
						),
						'unknown' => 'dropped',
					),
				)
			)
		);

		$this->assertSame(
			array(
				'text'  => "Line one\nLine two",
				'link'  => '',
				'media' => array( $attachment ),
				'alt'   => array( (string) $attachment => 'A photo' ),
			),
			$body['override'] ?? null
		);
	}

	/**
	 * The queue pages by ID and can be narrowed by state and account.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_queue_filters_and_pages(): void {
		$first  = $this->account( 'page-a' );
		$second = $this->account( 'page-b' );
		$author = $this->user( 'author' );
		$this->grant( $first, 'user', (string) $author, 'create' );
		$this->grant( $second, 'user', (string) $author, 'create' );
		$a = $this->compose( $author, $first );
		$b = $this->compose( $author, $first );
		$c = $this->compose( $author, $second );
		$this->rest( $author, 'POST', '/targets/' . $b['target'] . '/submit' );

		$page = self::body( $this->rest( $author, 'GET', '/queue', array( 'per_page' => 2 ) ) );
		$this->assertSame( array( $c['target'], $b['target'] ), array_column( is_array( $page['targets'] ?? null ) ? $page['targets'] : array(), 'id' ) );
		$this->assertSame( 3, $page['total'] ?? null );
		$this->assertSame( 2, $page['pages'] ?? null );
		$this->assertFalse( $page['capped'] ?? null );
		$this->assertEquals(
			array(
				'draft'            => 2,
				'pending_approval' => 1,
			),
			(array) ( $page['counts'] ?? null ),
			'The counts are per state, over everything the user may view.'
		);

		$rest = self::body(
			$this->rest(
				$author,
				'GET',
				'/queue',
				array(
					'per_page' => 2,
					'page'     => 2,
				)
			)
		);
		$this->assertSame( array( $a['target'] ), array_column( is_array( $rest['targets'] ?? null ) ? $rest['targets'] : array(), 'id' ) );

		$pending = self::body( $this->rest( $author, 'GET', '/queue', array( 'state' => 'pending_approval' ) ) );
		$this->assertSame( array( $b['target'] ), array_column( is_array( $pending['targets'] ?? null ) ? $pending['targets'] : array(), 'id' ) );

		$by_account = self::body( $this->rest( $author, 'GET', '/queue', array( 'account' => $second ) ) );
		$this->assertSame( array( $c['target'] ), array_column( is_array( $by_account['targets'] ?? null ) ? $by_account['targets'] : array(), 'id' ) );
	}

	/**
	 * Accounts: holders see only their accounts and their own actions; managers can rename, change the approver rule and disconnect.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_accounts_list_update_and_disconnect(): void {
		$mine   = $this->account( 'page-a' );
		$theirs = $this->account( 'page-b' );
		$holder = $this->user( 'author' );
		$admin  = $this->user( 'administrator' );
		$this->grant( $mine, 'user', (string) $holder, 'send' );

		$listed = self::body( $this->rest( $holder, 'GET', '/accounts' ) );
		$this->assertCount( 1, $listed );
		$this->assertSame(
			array(
				'id'          => $mine,
				'platform'    => 'mock',
				'label'       => 'Test',
				'remote_name' => 'Test page',
				'status'      => 'active',
				'grants'      => array( 'view', 'create', 'send' ),
			),
			$listed[0],
			'Send includes Create, and nothing but the public fields is returned.'
		);
		$this->assertCount( 2, self::body( $this->rest( $admin, 'GET', '/accounts' ) ) );

		$this->assertSame( 403, $this->rest( $holder, 'POST', '/accounts/' . $mine, array( 'label' => 'Mine now' ) )->get_status() );
		$updated = self::body(
			$this->rest(
				$admin,
				'POST',
				'/accounts/' . $theirs,
				array(
					'label'                      => 'Renamed <b>page</b>',
					'require_different_approver' => false,
				)
			)
		);
		$this->assertSame( 'Renamed page', $updated['label'] ?? null );
		$this->assertFalse( $updated['require_different_approver'] ?? null );

		$gone = self::body( $this->rest( $admin, 'POST', '/accounts/' . $mine . '/disconnect' ) );
		$this->assertSame( 'disconnected', $gone['status'] ?? null );
		$this->assertSame( array(), $gone['grants'] ?? null );
		$this->assertSame( 403, $this->rest( $admin, 'POST', '/accounts/999999/disconnect' )->get_status() );
		$this->assertSame( 404, $this->rest( $admin, 'POST', '/accounts/mock', array( 'label' => 'Mock' ) )->get_status(), 'The mock platform is off unless a developer turns it on.' );

		$events = array_column( $this->audit_events(), 'event' );
		$this->assertContains( 'account.update', $events );
		$this->assertContains( 'account.disconnect', $events );
	}

	/**
	 * The permissions matrix: managers grant and revoke for roles and users, and can read one user's grants.
	 *
	 * Rule: effective rights are the union of role and user grants (Example 7).
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_grants_matrix(): void {
		$account = $this->account();
		$admin   = $this->user( 'administrator' );
		$maya    = $this->user( 'author' );

		$added = $this->rest(
			$admin,
			'POST',
			'/grants',
			array(
				'account_id'     => $account,
				'principal_type' => 'role',
				'principal'      => 'author',
				'action'         => 'create',
			)
		);
		$this->assertSame( 200, $added->get_status() );
		$this->rest(
			$admin,
			'POST',
			'/grants',
			array(
				'account_id'     => $account,
				'principal_type' => 'user',
				'principal'      => (string) $maya,
				'action'         => 'delete',
			)
		);

		$matrix = self::body( $this->rest( $admin, 'GET', '/grants' ) );
		$this->assertSame( array( 'view', 'create', 'send', 'approve', 'manage', 'delete' ), $matrix['actions'] ?? null );
		$this->assertCount( 2, is_array( $matrix['grants'] ?? null ) ? $matrix['grants'] : array() );
		$this->assertContains( 'author', array_column( is_array( $matrix['roles'] ?? null ) ? $matrix['roles'] : array(), 'slug' ) );

		$for_user = self::body( $this->rest( $admin, 'GET', '/users/' . $maya . '/grants' ) );
		$this->assertSame(
			array(
				array(
					'account_id' => $account,
					'direct'     => array( 'delete' ),
					'effective'  => array( 'view', 'create', 'delete' ),
				),
			),
			$for_user['accounts'] ?? null
		);

		$removed = self::body(
			$this->rest(
				$admin,
				'DELETE',
				'/grants',
				array(
					'account_id'     => $account,
					'principal_type' => 'role',
					'principal'      => 'author',
					'action'         => 'create',
				)
			)
		);
		$this->assertCount( 1, is_array( $removed['grants'] ?? null ) ? $removed['grants'] : array() );

		$invalid = $this->rest(
			$admin,
			'POST',
			'/grants',
			array(
				'account_id'     => $account,
				'principal_type' => 'role',
				'principal'      => 'no-such-role',
				'action'         => 'create',
			)
		);
		$this->assertSame( 400, $invalid->get_status() );
		$this->assertSame( 403, $this->rest( $admin, 'GET', '/users/999999/grants' )->get_status() );
	}

	/**
	 * Rule: a post begun on the "Add Social Post" screen exists once its text or an account is saved, and saving needs the right to compose.
	 *
	 * WordPress starts the screen with an auto-draft, which it hides from
	 * lists and deletes after a week. Section 4.2, addition 1: Create is tied
	 * to the item, so a user without Create cannot turn one into a post.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_post_begun_on_the_add_screen_is_kept_on_first_save(): void {
		$account  = $this->account();
		$author   = $this->user( 'author' );
		$approver = $this->user( 'editor' );
		$this->grant( $account, 'role', 'author', 'create' );
		$this->grant( $account, 'role', 'editor', 'approve' );

		$begin = static fn( int $user ): int => self::factory()->post->create(
			array(
				'post_type'    => SocialPost::TYPE,
				'post_status'  => 'auto-draft',
				'post_author'  => $user,
				'post_content' => '',
			)
		);

		$by_text = $begin( $author );
		$saved   = self::body( $this->rest( $author, 'POST', '/items/' . $by_text, array( 'text' => 'First words' ) ) );
		$this->assertSame( 'First words', $saved['text'] ?? null );
		$this->assertSame( 'draft', get_post_status( $by_text ) );

		$by_account = $begin( $author );
		$this->assertSame( 201, $this->rest( $author, 'POST', '/items/' . $by_account . '/targets', array( 'account_id' => $account ) )->get_status() );
		$this->assertSame( 'draft', get_post_status( $by_account ) );

		$refused = $begin( $approver );
		$this->assertSame( 403, $this->rest( $approver, 'POST', '/items/' . $refused, array( 'text' => 'No Create right' ) )->get_status() );
		$this->assertSame( 'auto-draft', get_post_status( $refused ) );
		$this->assertSame( '', get_post_field( 'post_content', $refused ) );
	}

	/**
	 * A social post's text can be changed by its editors only, and shared posts expose no text through the item.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_item_text_and_shared_posts(): void {
		$account = $this->account();
		$author  = $this->user( 'author' );
		$other   = $this->user( 'author' );
		$this->grant( $account, 'role', 'author', 'create' );
		$ids = $this->compose( $author, $account );

		$updated = self::body( $this->rest( $author, 'POST', '/items/' . $ids['item'], array( 'text' => 'New <em>text</em>' ) ) );
		$this->assertSame( 'New text', $updated['text'] ?? null );
		$this->assertSame( 403, $this->rest( $other, 'POST', '/items/' . $ids['item'], array( 'text' => 'Hijacked' ) )->get_status() );

		$post   = self::factory()->post->create(
			array(
				'post_author' => $author,
				'post_title'  => 'A blog post',
			)
		);
		$shared = self::body( $this->rest( $author, 'GET', '/items/' . $post ) );
		$this->assertFalse( $shared['is_social_post'] ?? null );
		$this->assertNull( $shared['text'] ?? null );
		$this->assertSame( 'A blog post', $shared['title'] ?? null );
		$this->assertSame( array( $account ), array_column( is_array( $shared['available_accounts'] ?? null ) ? $shared['available_accounts'] : array(), 'id' ) );
		$this->assertSame( 403, $this->rest( $author, 'POST', '/items/' . $post, array( 'text' => 'Not a social post' ) )->get_status() );

		$page = self::factory()->post->create(
			array(
				'post_author' => $author,
				'post_type'   => 'page',
			)
		);
		$this->assertSame( 403, $this->rest( $this->user( 'administrator' ), 'GET', '/items/' . $page )->get_status(), 'Pages are not shareable unless the setting says so.' );
	}
}
