<?php
/**
 * Security tests for a network of sites: what a user keeps on a site they were taken off.
 *
 * @package SocialDispatch\Tests
 * @since   2.0.1
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Security;

use SocialDispatch\Access\WpUserDirectory;
use SocialDispatch\Adapters\Mock\MockAdapter;
use SocialDispatch\Notifications\Recipients;
use SocialDispatch\Permissions\Action;
use SocialDispatch\Plugin;
use SocialDispatch\Tests\Integration\IntegrationTestCase;
use SocialDispatch\Tests\Integration\SendJobTest;
use SocialDispatch\Workflow\State;
use SocialDispatch\Workflow\Transition;

/**
 * Protects threats 3 and 7 of docs/ARCHITECTURE.md, section 10, on a network (section 4.1, "Networks").
 *
 * Grants name a user by ID. On a network, taking a user off a site deletes
 * nothing but their roles there: the account, the ID and the right to sign
 * in stay, and WordPress lets every signed-in user of the network reach
 * every site's REST API. Before 2.0.1 the plugin only listened for a deleted
 * user, so someone taken off a site went on approving, sending and deleting
 * on it for as long as their network account lived.
 *
 * Runs only when the suite is started as a network (`WP_MULTISITE=1`), as
 * CI does in a step of its own; on a single site the tests are skipped.
 *
 * @since 2.0.1
 * @group security
 * @group ms-required
 * @covers \SocialDispatch\Access\WpUserDirectory
 * @covers \SocialDispatch\Permissions\Resolver
 * @covers \SocialDispatch\Grants\GrantService
 * @covers \SocialDispatch\Grants\GrantRepository
 * @covers \SocialDispatch\Notifications\Recipients
 * @covers \SocialDispatch\Plugin
 */
final class NetworkMembershipTest extends IntegrationTestCase {

	/**
	 * The account the tests share to.
	 *
	 * @since 2.0.1
	 * @var int
	 */
	private int $account = 0;

	/**
	 * A member of the site who holds Send, Approve, Manage and Delete on the account in their own name.
	 *
	 * @since 2.0.1
	 * @var int
	 */
	private int $member = 0;

	/**
	 * An administrator of the site.
	 *
	 * @since 2.0.1
	 * @var int
	 */
	private int $admin = 0;

	/**
	 * Other sites of the network that a test made, to be deleted after it.
	 *
	 * @since 2.0.1
	 * @var list<int>
	 */
	private array $sites = array();

	/**
	 * Turns the mock platform on and makes an account, a member with rights of their own, and an administrator.
	 *
	 * @since 2.0.1
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		// On a single site everybody is a member and none of this can happen; CI runs the suites a second time as a network.
		$this->skipWithoutMultisite();
		add_filter( 'socdis_register_adapters', array( SendJobTest::class, 'with_mock' ) );
		Plugin::instance()->registry()->flush();
		delete_option( MockAdapter::LOG_OPTION );
		$this->account = $this->account();
		$this->member  = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->admin   = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->grant( $this->account, 'user', (string) $this->member, 'send', 'approve', 'manage', 'delete' );
	}

	/**
	 * Turns the mock platform off again and deletes the sites the test made.
	 *
	 * @since 2.0.1
	 *
	 * @return void
	 */
	public function tear_down(): void {
		remove_filter( 'socdis_register_adapters', array( SendJobTest::class, 'with_mock' ) );
		Plugin::instance()->registry()->flush();
		// A site a test made would outlive it, because the plugin's tests commit; later tests would find a site without tables.
		foreach ( $this->sites as $site ) {
			wpmu_delete_blog( $site, true );
		}
		$this->sites = array();
		parent::tear_down();
	}

	/**
	 * Takes the member off the site the way WordPress's Users screen does.
	 *
	 * @since 2.0.1
	 *
	 * @param bool $seen Whether the plugin is there to see it; false stands for a removal made from a screen of another site.
	 * @return void
	 */
	private function take_off( bool $seen = true ): void {
		$hook = array( Plugin::instance(), 'forget_removed_user' );
		if ( ! $seen ) {
			$this->assertNotFalse( has_action( 'remove_user_from_blog', $hook ) );
			remove_action( 'remove_user_from_blog', $hook );
		}
		try {
			$this->assertTrue( remove_user_from_blog( $this->member, get_current_blog_id() ) );
		} finally {
			if ( ! $seen ) {
				add_action( 'remove_user_from_blog', $hook );
			}
		}
		if ( ! $seen ) {
			// What the plugin had read stays read for the rest of a request; the member's next request starts without it.
			Plugin::instance()->resolver()->flush();
		}
	}

	/**
	 * A share by someone else that waits for approval on the account.
	 *
	 * @since 2.0.1
	 *
	 * @return int The target ID.
	 */
	private function pending(): int {
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->grant( $this->account, 'user', (string) $author, 'create' );
		$post     = self::factory()->post->create( array( 'post_author' => $author ) );
		$workflow = Plugin::instance()->workflow();
		$created  = $workflow->create( $post, $this->account, $author, 'Author' );
		$this->assertNotNull( $created->target );
		$this->assertTrue( $workflow->apply( $created->target->id, Transition::Submit, $author )->is_ok() );
		return $created->target->id;
	}

	/**
	 * The state of a target.
	 *
	 * @since 2.0.1
	 *
	 * @param int $id The target.
	 * @return State Its state.
	 */
	private static function state( int $id ): State {
		$target = Plugin::instance()->targets()->find( $id );
		self::assertNotNull( $target );
		return $target->state;
	}

	/**
	 * Asserts that the member holds nothing on the account and gets nowhere through the API.
	 *
	 * @since 2.0.1
	 *
	 * @param int $pending A target that waits for approval.
	 * @return void
	 */
	private function assert_holds_nothing( int $pending ): void {
		$plugin = Plugin::instance();
		$this->assertTrue( $plugin->resolver()->effective( $this->member, $this->account )->is_empty() );
		$this->assertSame( array(), $plugin->resolver()->granted_account_ids( $this->member ) );
		foreach ( array( 'socdis_send', 'socdis_approve', 'socdis_manage', 'socdis_delete' ) as $capability ) {
			$this->assertFalse( user_can( $this->member, $capability, $this->account ), $capability );
		}
		$this->assertFalse( user_can( $this->member, 'socdis_approve_target', $pending ) );

		$this->assertSame( 403, $this->rest( $this->member, 'GET', '/accounts' )->get_status() );
		$this->assertSame( 403, $this->rest( $this->member, 'GET', '/queue' )->get_status() );
		$this->assertSame( 403, $this->rest( $this->member, 'GET', '/targets/' . $pending )->get_status() );
		$this->assertSame( 403, $this->rest( $this->member, 'POST', '/targets/' . $pending . '/approve' )->get_status() );
		$this->assertSame( State::PendingApproval, self::state( $pending ) );

		$recipients = new Recipients( $plugin->grants(), $plugin->resolver() );
		$this->assertNotContains( $this->member, $recipients->approvers( $this->account ), 'Nor are they written to about what waits there.' );
		$this->assertNotContains( $this->member, $recipients->holders( $this->account, Action::Manage ) );
	}

	/**
	 * Rule (threat 3): a user who is taken off the site holds nothing there from that moment, their grants are removed, and adding them again later brings nothing back.
	 *
	 * @since 2.0.1
	 *
	 * @return void
	 */
	public function test_a_user_taken_off_the_site_holds_nothing_and_their_grants_go(): void {
		$pending = $this->pending();
		$plugin  = Plugin::instance();
		$this->assertTrue( WpUserDirectory::is_member( $this->member ) );
		$this->assertTrue( user_can( $this->member, 'socdis_approve_target', $pending ), 'A member with Approve may approve it.' );
		$this->assertSame( 200, $this->rest( $this->member, 'GET', '/accounts' )->get_status() );
		$this->assertContains( $this->member, $plugin->grants()->granted_users() );

		$this->take_off();

		$this->assertFalse( WpUserDirectory::is_member( $this->member ) );
		$this->assert_holds_nothing( $pending );
		$this->assertNotContains( $this->member, $plugin->grants()->granted_users(), 'The rows that named them are gone.' );
		$this->assertContains(
			array(
				'event'  => 'user.removed',
				'result' => 'ok',
			),
			$this->audit_events()
		);
		$this->assertNotFalse( get_userdata( $this->member ), 'Their network account is untouched.' );

		$this->assertTrue( add_user_to_blog( get_current_blog_id(), $this->member, 'editor' ) );
		$this->assertTrue( WpUserDirectory::is_member( $this->member ) );
		$this->assertTrue( $plugin->resolver()->effective( $this->member, $this->account )->is_empty(), 'Coming back starts from nothing.' );
		$this->assertSame( 403, $this->rest( $this->member, 'POST', '/targets/' . $pending . '/approve' )->get_status() );
	}

	/**
	 * Rule (threat 3): rows left behind by a removal the plugin did not see count for nothing, and the daily run removes them, so that they cannot come back to life when the user is added again.
	 *
	 * @since 2.0.1
	 *
	 * @return void
	 */
	public function test_rows_left_behind_count_for_nothing_and_the_daily_run_removes_them(): void {
		$pending = $this->pending();
		$plugin  = Plugin::instance();

		$this->take_off( false );

		$this->assertContains( $this->member, $plugin->grants()->granted_users(), 'Nobody removed the rows.' );
		$this->assert_holds_nothing( $pending );

		$plugin->forget_departed_users();

		$this->assertNotContains( $this->member, $plugin->grants()->granted_users() );
		$this->assertContains(
			array(
				'event'  => 'user.removed',
				'result' => 'ok',
			),
			$this->audit_events()
		);
		$this->assertTrue( add_user_to_blog( get_current_blog_id(), $this->member, 'editor' ) );
		$this->assertTrue( $plugin->resolver()->effective( $this->member, $this->account )->is_empty() );
	}

	/**
	 * Rule: the daily run deletes rows only for a user who is known to have left. When a user's records cannot be read, as when the database fails for a moment, the user holds nothing for that moment, and their rows stay.
	 *
	 * @since 2.0.1
	 *
	 * @return void
	 */
	public function test_the_daily_run_deletes_nothing_when_a_user_cannot_be_read(): void {
		$plugin = Plugin::instance();
		// What WordPress hands back when it could read nothing about a user: no value for one key, no keys at all for all of them.
		$nothing = static fn ( mixed $value, mixed $user_id, mixed $key, mixed $single ): mixed => true === $single ? '' : array();
		add_filter( 'get_user_metadata', $nothing, 10, 4 );
		try {
			$this->assertFalse( WpUserDirectory::is_member( $this->member ), 'Unreadable is not a member, for now.' );
			$this->assertFalse( WpUserDirectory::has_left( $this->member ), 'But nobody knows that they left.' );
			$plugin->forget_departed_users();
		} finally {
			remove_filter( 'get_user_metadata', $nothing );
		}

		$plugin->resolver()->flush();
		$this->assertContains( $this->member, $plugin->grants()->granted_users(), 'The rows are still there.' );
		$this->assertTrue( $plugin->resolver()->holds( $this->member, $this->account, Action::Manage ) );
		$this->assertNotContains(
			array(
				'event'  => 'user.removed',
				'result' => 'ok',
			),
			$this->audit_events()
		);

		$this->assertFalse( WpUserDirectory::has_left( 0 ) );
		$this->assertFalse( WpUserDirectory::has_left( 999999 ), 'A user who does not exist was deleted, which another hook handles.' );
	}

	/**
	 * Rule: the daily run leaves members alone, whatever their role on the site, and a super admin of the network too.
	 *
	 * @since 2.0.1
	 *
	 * @return void
	 */
	public function test_the_daily_run_leaves_members_and_super_admins_alone(): void {
		$plugin  = Plugin::instance();
		$no_role = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->grant( $this->account, 'user', (string) $no_role, 'create' );
		$user = get_userdata( $no_role );
		$this->assertNotFalse( $user );
		// "No role for this site": still a member, with an empty roles record.
		$user->set_role( '' );
		$this->assertTrue( WpUserDirectory::is_member( $no_role ) );

		$super = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->grant( $this->account, 'user', (string) $super, 'send' );
		grant_super_admin( $super );
		$this->assertTrue( remove_user_from_blog( $super, get_current_blog_id() ) );
		// The removal took the super admin's own rows, as it takes anybody's; a row given to them afterwards is theirs to keep.
		$this->assertTrue( $plugin->grant_service()->grant( $this->admin, $this->account, 'user', (string) $super, 'delete' ) );

		$plugin->forget_departed_users();

		$this->assertSame( array( $this->member, $no_role, $super ), $plugin->grants()->granted_users() );
		$this->assertTrue( $plugin->resolver()->holds( $this->member, $this->account, Action::Manage ) );
		$this->assertTrue( $plugin->resolver()->holds( $no_role, $this->account, Action::Create ) );
		$this->assertTrue( $plugin->resolver()->holds( $super, $this->account, Action::Approve ), 'A super admin manages every site, so the administrators setting covers them.' );
		revoke_super_admin( $super );
	}

	/**
	 * Rule (threat 4): a grant is given only to a member of the site, because one given to anybody else would lie in wait until they join; taking a grant away from someone who has left stays possible.
	 *
	 * @since 2.0.1
	 *
	 * @return void
	 */
	public function test_a_grant_is_given_only_to_a_member_of_the_site(): void {
		$plugin = Plugin::instance();
		$this->take_off( false );

		$this->assertFalse( $plugin->grant_service()->grant( $this->admin, $this->account, 'user', (string) $this->member, 'create' ) );
		$this->assertContains(
			array(
				'event'  => 'grant.add',
				'result' => 'error',
			),
			$this->audit_events()
		);
		$this->assertSame(
			400,
			$this->rest(
				$this->admin,
				'POST',
				'/grants',
				array(
					'account_id'     => $this->account,
					'principal_type' => 'user',
					'principal'      => (string) $this->member,
					'action'         => 'create',
				)
			)->get_status()
		);

		$this->assertTrue( $plugin->grant_service()->revoke( $this->admin, $this->account, 'user', (string) $this->member, 'delete' ), 'A row that was left behind can be taken away by hand.' );
		$left = array();
		foreach ( $plugin->grants()->grants_for_account( $this->account ) as $row ) {
			if ( (string) $this->member === $row['principal'] ) {
				$left[] = $row['action'];
			}
		}
		sort( $left );
		$this->assertSame( array( 'approve', 'manage', 'send' ), $left );
	}

	/**
	 * Rule (threat 7, T9a): what a user scheduled before they were taken off the site is not sent in their name; it waits for approval.
	 *
	 * @since 2.0.1
	 *
	 * @return void
	 */
	public function test_what_a_removed_user_scheduled_is_not_sent(): void {
		$plugin   = Plugin::instance();
		$post     = self::factory()->post->create( array( 'post_author' => $this->member ) );
		$workflow = $plugin->workflow();
		$created  = $workflow->create( $post, $this->account, $this->member, 'Member' );
		$this->assertNotNull( $created->target );
		$id = $created->target->id;
		$this->assertTrue( $workflow->apply( $id, Transition::Send, $this->member )->is_ok() );
		$this->assertSame( State::Scheduled, self::state( $id ) );

		$this->take_off();
		$plugin->send_job()->send( $id );

		$this->assertSame( State::PendingApproval, self::state( $id ) );
		$this->assertSame( array(), get_option( MockAdapter::LOG_OPTION, array() ), 'Nothing reached the platform.' );
	}

	/**
	 * Rule: being taken off another site of the network changes nothing here, and the plugin does not reach for tables that site does not have.
	 *
	 * @since 2.0.1
	 *
	 * @return void
	 */
	public function test_leaving_another_site_changes_nothing_here(): void {
		$plugin = Plugin::instance();
		$other  = self::factory()->blog->create();
		$this->assertIsInt( $other );
		$this->sites[] = $other;
		$this->assertTrue( add_user_to_blog( $other, $this->member, 'editor' ) );
		$errors = count( is_array( $GLOBALS['EZSQL_ERROR'] ?? null ) ? $GLOBALS['EZSQL_ERROR'] : array() );

		$this->assertTrue( remove_user_from_blog( $this->member, $other ) );

		$this->assertCount( $errors, is_array( $GLOBALS['EZSQL_ERROR'] ?? null ) ? $GLOBALS['EZSQL_ERROR'] : array(), 'No query was sent to a table the other site lacks.' );
		$this->assertTrue( WpUserDirectory::is_member( $this->member ) );
		$this->assertContains( $this->member, $plugin->grants()->granted_users() );
		$this->assertTrue( $plugin->resolver()->holds( $this->member, $this->account, Action::Delete ) );
		$this->assertSame( 200, $this->rest( $this->member, 'GET', '/accounts' )->get_status() );
	}
}
