<?php
/**
 * Unit tests for Resolver.
 *
 * @package SocialDispatch\Tests
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Unit\Permissions;

use PHPUnit\Framework\TestCase;
use SocialDispatch\Permissions\Action;
use SocialDispatch\Permissions\GrantSource;
use SocialDispatch\Permissions\Resolver;
use SocialDispatch\Permissions\UserDirectory;

/**
 * Protects how effective grants are resolved (section 4.1).
 *
 * @since 0.2.0
 * @covers \SocialDispatch\Permissions\Resolver
 */
final class ResolverTest extends TestCase {

	/**
	 * Grant rows by account.
	 *
	 * @since 0.2.0
	 * @var array<int, list<array{principal_type: string, principal: string, action: string}>>
	 */
	private array $rows = array();

	/**
	 * Roles by user.
	 *
	 * @since 0.2.0
	 * @var array<int, list<string>>
	 */
	private array $roles = array();

	/**
	 * Users with socdis_manage_settings.
	 *
	 * @since 0.2.0
	 * @var list<int>
	 */
	private array $managers = array();

	/**
	 * Users who are not members of the site, as on a network.
	 *
	 * @since 2.0.1
	 * @var list<int>
	 */
	private array $outsiders = array();

	/**
	 * How many times grants were read, to prove caching.
	 *
	 * @since 0.2.0
	 * @var int
	 */
	public int $reads = 0;

	/**
	 * How many times the accounts of a user were looked up.
	 *
	 * @since 2.0.0
	 * @var int
	 */
	public int $lookups = 0;

	/**
	 * Adds a grant row.
	 *
	 * @since 0.2.0
	 *
	 * @param int    $account   Account.
	 * @param string $type      'user' or 'role'.
	 * @param string $principal User ID or role slug.
	 * @param string $action    Action name.
	 * @return void
	 */
	private function grant( int $account, string $type, string $principal, string $action ): void {
		$this->rows[ $account ][] = array(
			'principal_type' => $type,
			'principal'      => $principal,
			'action'         => $action,
		);
	}

	/**
	 * Builds a resolver over the test's data.
	 *
	 * @since 0.2.0
	 *
	 * @param bool $admins_get_all The setting.
	 * @return Resolver The resolver.
	 */
	private function resolver( bool $admins_get_all = true ): Resolver {
		$test   = $this;
		$source = new class( $test ) implements GrantSource {
			/**
			 * Builds the source.
			 *
			 * @since 0.2.0
			 *
			 * @param ResolverTest $test The test.
			 */
			public function __construct( private readonly ResolverTest $test ) {
			}

			/**
			 * Rows for an account.
			 *
			 * @since 0.2.0
			 *
			 * @param int $account_id Account.
			 * @return list<array{principal_type: string, principal: string, action: string}> Rows.
			 */
			public function grants_for_account( int $account_id ): array {
				++$this->test->reads;
				return $this->test->rows_for( $account_id );
			}

			/**
			 * Accounts with grants for the principals.
			 *
			 * @since 0.2.0
			 *
			 * @param int      $user_id User.
			 * @param string[] $roles   Roles.
			 * @return list<int> Accounts.
			 */
			public function accounts_granted_to( int $user_id, array $roles ): array {
				++$this->test->lookups;
				return $this->test->accounts_for( $user_id, $roles );
			}
		};
		$users  = new class( $this->roles, $this->managers, $test ) implements UserDirectory {
			/**
			 * Builds the directory.
			 *
			 * @since 0.2.0
			 * @since 2.0.1 Takes the test, which says who is a member of the site.
			 *
			 * @param array<int, list<string>> $roles    Roles by user.
			 * @param int[]                    $managers Settings managers.
			 * @param ResolverTest             $test     The test.
			 */
			public function __construct( private readonly array $roles, private readonly array $managers, private readonly ResolverTest $test ) {
			}

			/**
			 * Roles of a user.
			 *
			 * @since 0.2.0
			 *
			 * @param int $user_id User.
			 * @return list<string> Roles.
			 */
			public function roles( int $user_id ): array {
				return $this->roles[ $user_id ] ?? array();
			}

			/**
			 * Whether the user manages settings.
			 *
			 * @since 0.2.0
			 *
			 * @param int $user_id User.
			 * @return bool Whether.
			 */
			public function manages_settings( int $user_id ): bool {
				return in_array( $user_id, $this->managers, true );
			}

			/**
			 * Whether the user is a member of the site.
			 *
			 * @since 2.0.1
			 *
			 * @param int $user_id User.
			 * @return bool Whether.
			 */
			public function belongs( int $user_id ): bool {
				return $this->test->is_member( $user_id );
			}
		};
		return new Resolver( $source, $users, $admins_get_all );
	}

	/**
	 * Test helper for the fake source.
	 *
	 * @since 0.2.0
	 *
	 * @param int $account_id Account.
	 * @return list<array{principal_type: string, principal: string, action: string}> Rows.
	 */
	public function rows_for( int $account_id ): array {
		return $this->rows[ $account_id ] ?? array();
	}

	/**
	 * Test helper for the fake directory: whether the user is a member of the site, as the test has it now.
	 *
	 * @since 2.0.1
	 *
	 * @param int $user_id User.
	 * @return bool Whether.
	 */
	public function is_member( int $user_id ): bool {
		return ! in_array( $user_id, $this->outsiders, true );
	}

	/**
	 * Test helper for the fake source: accounts with any row naming the user or a role (deliberately loose).
	 *
	 * @since 0.2.0
	 *
	 * @param int      $user_id User.
	 * @param string[] $roles   Roles.
	 * @return list<int> Accounts.
	 */
	public function accounts_for( int $user_id, array $roles ): array {
		$ids = array();
		foreach ( $this->rows as $account => $rows ) {
			foreach ( $rows as $row ) {
				if ( (string) $user_id === $row['principal'] || in_array( $row['principal'], $roles, true ) ) {
					$ids[] = $account;
					break;
				}
			}
		}
		return $ids;
	}

	/**
	 * Example 7 (Maya): effective rights are the union of role and user grants.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_union_of_role_and_user_grants(): void {
		$this->roles[5] = array( 'author' );
		$this->grant( 1, 'role', 'author', 'create' );
		$this->grant( 1, 'user', '5', 'send' );
		$this->grant( 1, 'role', 'editor', 'approve' );
		$this->grant( 1, 'user', '6', 'manage' );
		$this->grant( 1, 'user', '55', 'delete' );

		$this->assertSame( array( 'view', 'create', 'send' ), $this->resolver()->effective( 5, 1 )->names() );
	}

	/**
	 * Rule: grants never carry over between accounts.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_grants_do_not_carry_over(): void {
		$this->grant( 1, 'user', '5', 'send' );
		$resolver = $this->resolver();
		$this->assertTrue( $resolver->holds( 5, 1, Action::Send ) );
		$this->assertFalse( $resolver->holds( 5, 2, Action::Send ) );
		$this->assertTrue( $resolver->effective( 5, 2 )->is_empty() );
	}

	/**
	 * Rule: unknown principal types and logged-out users never match.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_unknown_principals_and_logged_out_users(): void {
		$this->grant( 1, 'group', '5', 'send' );
		$this->grant( 1, 'user', '0', 'send' );
		$resolver = $this->resolver();
		$this->assertTrue( $resolver->effective( 5, 1 )->is_empty() );
		$this->assertTrue( $resolver->effective( 0, 1 )->is_empty() );
		$this->assertTrue( $resolver->effective( 5, 0 )->is_empty() );
		$this->assertSame( 1, $this->reads, 'Only the valid lookup reads storage.' );
		$this->assertSame( array(), $resolver->granted_account_ids( 0 ) );
		$this->assertSame( array(), $resolver->granted_account_ids( -1 ) );
		$this->assertSame( 0, $this->lookups, 'A logged-out user is answered without asking storage.' );
	}

	/**
	 * Example 10: administrators hold everything only while the setting is on.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_admins_get_all_setting(): void {
		$this->managers = array( 1 );
		$this->assertSame( array( 'view', 'create', 'send', 'approve', 'manage', 'delete' ), $this->resolver( true )->effective( 1, 9 )->names() );
		$this->assertTrue( $this->resolver( true )->manages_all( 1 ) );
		$this->assertFalse( $this->resolver( true )->manages_all( 2 ) );
		$this->assertFalse( $this->resolver( true )->manages_all( 0 ) );
		// Even if something answered "yes" for nobody: user 0 is logged out and manages nothing.
		$this->managers = array( 0, 1 );
		$this->assertFalse( $this->resolver( true )->manages_all( 0 ) );
		$this->assertTrue( $this->resolver( true )->effective( 0, 9 )->is_empty() );
		$this->managers = array( 1 );

		$off = $this->resolver( false );
		$this->assertTrue( $off->effective( 1, 9 )->is_empty() );
		$this->assertFalse( $off->manages_all( 1 ) );
	}

	/**
	 * Rule (section 4.1, since 2.0.1): on a network, someone who is not a member of the site holds nothing on it: not what is stored for them, not what a role of theirs is given, and not what administrators get.
	 *
	 * @since 2.0.1
	 *
	 * @return void
	 */
	public function test_someone_outside_the_site_holds_nothing(): void {
		$this->grant( 1, 'user', '5', 'manage' );
		$this->grant( 1, 'role', 'editor', 'approve' );
		$this->grant( 2, 'user', '5', 'delete' );
		$this->roles[5]  = array( 'editor' );
		$this->managers  = array( 5 );
		$this->outsiders = array( 5 );

		foreach ( array( true, false ) as $admins_get_all ) {
			$resolver = $this->resolver( $admins_get_all );
			$this->assertTrue( $resolver->effective( 5, 1 )->is_empty() );
			$this->assertFalse( $resolver->holds( 5, 1, Action::Manage ) );
			$this->assertFalse( $resolver->holds( 5, 2, Action::Delete ) );
			$this->assertSame( array(), $resolver->granted_account_ids( 5 ) );
			$this->assertFalse( $resolver->manages_all( 5 ) );
		}
		$this->assertSame( 0, $this->reads, 'Their rows are not read.' );
		$this->assertSame( 0, $this->lookups, 'Nor are their accounts looked up.' );

		// The same rows count again for a member: the rule is about the person's place on the site, not about the rows.
		$this->outsiders = array( 6 );
		$this->managers  = array();
		$member          = $this->resolver( false );
		$this->assertSame( array( 'view', 'approve', 'manage' ), $member->effective( 5, 1 )->names() );
		$this->assertSame( array( 1, 2 ), $member->granted_account_ids( 5 ) );
		$this->managers = array( 5 );
		$this->assertTrue( $this->resolver( true )->manages_all( 5 ) );
	}

	/**
	 * Rule: like a changed grant, a user leaving the site is seen after a flush, and joining it is seen at once: "holds nothing" is never the answer that is kept.
	 *
	 * @since 2.0.1
	 *
	 * @return void
	 */
	public function test_leaving_the_site_is_seen_after_a_flush(): void {
		$this->grant( 1, 'user', '5', 'send' );
		$resolver = $this->resolver();
		$this->assertTrue( $resolver->holds( 5, 1, Action::Send ) );

		$this->outsiders = array( 5 );
		$resolver->flush();
		$this->assertFalse( $resolver->holds( 5, 1, Action::Send ) );
		$this->assertSame( array(), $resolver->granted_account_ids( 5 ) );

		$this->outsiders = array();
		$this->assertTrue( $resolver->holds( 5, 1, Action::Send ), 'Nothing was kept for the time they were outside.' );
	}

	/**
	 * Rule: results are cached per request and flushed on change.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_cache_and_flush(): void {
		$this->grant( 1, 'user', '5', 'create' );
		$resolver = $this->resolver();
		$resolver->effective( 5, 1 );
		$resolver->effective( 5, 1 );
		$this->assertSame( 1, $this->reads );
		$resolver->effective( 6, 1 );
		$this->assertSame( 2, $this->reads );

		$this->managers = array( 1 );
		$admin          = $this->resolver();
		$admin->effective( 1, 1 );
		$admin->effective( 1, 1 );
		$this->assertSame( 2, $this->reads, 'Administrators never read grant rows.' );

		$resolver->flush();
		$resolver->effective( 5, 1 );
		$this->assertSame( 3, $this->reads );
	}

	/**
	 * Section 4.4: visible accounts are those where effective grants are not empty.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_granted_account_ids(): void {
		$this->roles[5] = array( 'author' );
		$this->grant( 1, 'role', 'author', 'create' );
		$this->grant( 2, 'user', '5', 'retired_action' );
		$this->grant( 3, 'user', '6', 'send' );
		$this->assertSame( array( 1 ), $this->resolver()->granted_account_ids( 5 ) );

		$this->grant( 4, 'user', '5', 'approve' );
		$this->grant( 7, 'role', 'author', 'delete' );
		$this->assertSame( array( 1, 4, 7 ), $this->resolver()->granted_account_ids( 5 ), 'Every account, not only the first.' );
	}

	/**
	 * Rule: grants never carry over between users or accounts, also in the per-request cache. User 1 on account 23 and user 12 on account 3 are different questions, though their numbers read the same side by side.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_the_cache_keeps_users_and_accounts_apart(): void {
		$this->grant( 23, 'user', '1', 'send' );
		$this->grant( 3, 'user', '12', 'delete' );
		$this->grant( 1, 'user', '23', 'approve' );

		$resolver = $this->resolver();
		$this->assertSame( array( 'view', 'create', 'send' ), $resolver->effective( 1, 23 )->names(), 'Send brings Create with it.' );
		$this->assertSame( array( 'view', 'delete' ), $resolver->effective( 12, 3 )->names() );
		$this->assertTrue( $resolver->effective( 123, 1 )->is_empty() );
		$this->assertTrue( $resolver->effective( 1, 123 )->is_empty() );
		$this->assertSame( array( 'view', 'approve' ), $resolver->effective( 23, 1 )->names() );
		$this->assertTrue( $resolver->effective( 2, 31 )->is_empty() );
	}
}
