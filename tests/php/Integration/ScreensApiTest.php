<?php
/**
 * Integration tests for the routes behind the Phase 7 screens.
 *
 * @package SocialDispatch\Tests
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Integration;

use SocialDispatch\Adapters\Data;
use SocialDispatch\Plugin;

/**
 * Protects the queue's search and counts, the one-request save of the permissions screen and the audit log route (docs/ARCHITECTURE.md, section 9).
 *
 * @since 0.2.0
 * @group integration
 * @covers \SocialDispatch\Rest\TargetsController::queue
 * @covers \SocialDispatch\Rest\GrantsController::batch
 * @covers \SocialDispatch\Rest\AuditController
 * @covers \SocialDispatch\Rest\TargetPresenter
 * @covers \SocialDispatch\Audit\AuditLog::search
 * @covers \SocialDispatch\Targets\TargetRepository::search
 * @covers \SocialDispatch\Targets\TargetRepository::count_pending
 * @covers \SocialDispatch\Targets\EffectiveContent::inherited
 * @covers \SocialDispatch\Plugin::pending_approvals
 */
final class ScreensApiTest extends IntegrationTestCase {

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
	 * @return int The target ID.
	 */
	private function compose( int $author, int $account, string $text ): int {
		$item = self::body( $this->rest( $author, 'POST', '/items', array( 'text' => $text ) ) );
		$with = self::body( $this->rest( $author, 'POST', '/items/' . Data::int( $item, 'id' ) . '/targets', array( 'account_id' => $account ) ) );
		return Data::int( $with, 'targets', '0', 'id' );
	}

	/**
	 * The IDs of the targets in a queue response.
	 *
	 * @since 0.2.0
	 *
	 * @param array<mixed> $body The response.
	 * @return list<int> The IDs, in the order returned.
	 */
	private static function ids( array $body ): array {
		$ids = array();
		foreach ( self::rows( $body['targets'] ?? null ) as $row ) {
			$ids[] = Data::int( $row, 'id' );
		}
		return $ids;
	}

	/**
	 * Rule: the queue's search looks in the text of the WordPress item and narrows the list and the counts alike.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_queue_search_narrows_list_and_counts(): void {
		$account = $this->account();
		$author  = $this->user( 'author' );
		$this->grant( $account, 'user', (string) $author, 'create' );
		$launch = $this->compose( $author, $account, 'Launch day is here' );
		$other  = $this->compose( $author, $account, 'Weekly roundup' );
		$this->rest( $author, 'POST', '/targets/' . $other . '/submit' );

		$found = self::body( $this->rest( $author, 'GET', '/queue', array( 'search' => 'launch' ) ) );
		$this->assertSame( array( $launch ), self::ids( $found ) );
		$this->assertSame( 1, $found['total'] ?? null );
		$this->assertEquals( array( 'draft' => 1 ), (array) ( $found['counts'] ?? null ) );

		$none = self::body( $this->rest( $author, 'GET', '/queue', array( 'search' => 'nothing like this%' ) ) );
		$this->assertSame( array(), self::ids( $none ) );
		$this->assertSame( 0, $none['pages'] ?? null );
	}

	/**
	 * Rule (section 4.4): the queue's counts cover only targets whose content the user may view, so they tell nobody how much others have written.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_queue_counts_leave_out_what_the_user_may_not_view(): void {
		$account = $this->account();
		$first   = $this->user( 'author' );
		$second  = $this->user( 'author' );
		$this->grant( $account, 'role', 'author', 'create' );
		$this->compose( $first, $account, 'First author, one' );
		$this->compose( $first, $account, 'First author, two' );
		$mine = $this->compose( $second, $account, 'Second author' );

		$queue = self::body( $this->rest( $second, 'GET', '/queue' ) );
		$this->assertSame( array( $mine ), self::ids( $queue ) );
		$this->assertSame( 1, $queue['total'] ?? null );
		$this->assertEquals( array( 'draft' => 1 ), (array) ( $queue['counts'] ?? null ), 'Another author\'s drafts are not counted.' );
	}

	/**
	 * Rule: the calendar's date range returns only targets scheduled inside it.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_queue_narrows_by_scheduled_time(): void {
		$account = $this->account();
		$sender  = $this->user( 'editor' );
		$this->grant( $account, 'user', (string) $sender, 'create', 'send' );
		$soon  = $this->compose( $sender, $account, 'Soon' );
		$later = $this->compose( $sender, $account, 'Later' );
		$this->compose( $sender, $account, 'Never scheduled' );
		$this->assertSame( 200, $this->rest( $sender, 'POST', '/targets/' . $soon . '/send', array( 'scheduled_at' => gmdate( 'c', time() + DAY_IN_SECONDS ) ) )->get_status() );
		$this->assertSame( 200, $this->rest( $sender, 'POST', '/targets/' . $later . '/send', array( 'scheduled_at' => gmdate( 'c', time() + 40 * DAY_IN_SECONDS ) ) )->get_status() );

		$week = self::body(
			$this->rest(
				$sender,
				'GET',
				'/queue',
				array(
					'from' => gmdate( 'c', time() ),
					'to'   => gmdate( 'c', time() + 7 * DAY_IN_SECONDS ),
				)
			)
		);
		$this->assertSame( array( $soon ), self::ids( $week ) );
	}

	/**
	 * Rule: a target shown in full says what it inherits from the item, so the composer can tell inherited text from text changed for one account.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_full_target_carries_inherited_content_and_platform_name(): void {
		$account = $this->account();
		$author  = $this->user( 'author' );
		$this->grant( $account, 'user', (string) $author, 'create' );
		$target = $this->compose( $author, $account, 'Text of the item' );
		$this->assertSame( array(), self::body( $this->rest( $author, 'GET', '/targets/' . $target ) )['media_preview'] ?? null );
		$image = self::factory()->attachment->create(
			array(
				'post_mime_type' => 'image/jpeg',
				'post_title'     => 'Launch photo',
				'post_author'    => $author,
			)
		);
		$this->rest(
			$author,
			'POST',
			'/targets/' . $target,
			array(
				'override' => array(
					'text'  => 'Text for this account',
					'media' => array( $image ),
				),
			)
		);

		$shown = self::body( $this->rest( $author, 'GET', '/targets/' . $target ) );
		$this->assertSame( 'Text for this account', Data::str( $shown, 'content', 'text' ) );
		$this->assertSame( 'Text of the item', Data::str( $shown, 'inherited', 'text' ) );
		$previews = self::rows( $shown['media_preview'] ?? null );
		$this->assertCount( 1, $previews );
		$this->assertSame( $image, Data::int( $previews, '0', 'id' ) );
		$this->assertSame( 'Launch photo', Data::str( $previews, '0', 'title' ) );
		$this->assertSame( 'image/jpeg', Data::str( $previews, '0', 'mime' ) );
		$this->assertSame( 'mock', $shown['platform_name'] ?? null, 'Without an adapter for the platform, its slug stands in for the name.' );
	}

	/**
	 * Rule: one save of the permissions screen applies grant changes, labels and the different-approver setting together, each audited as its own route would.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_batch_save_applies_every_change_and_audits_each(): void {
		$account = $this->account();
		$admin   = $this->user( 'administrator' );
		$editor  = $this->user( 'editor' );
		$this->grant( $account, 'role', 'author', 'create' );

		$saved = $this->rest(
			$admin,
			'POST',
			'/grants/batch',
			array(
				'accounts' => array(
					array(
						'id'                         => $account,
						'label'                      => 'Renamed page',
						'require_different_approver' => true,
					),
				),
				'grants'   => array(
					array(
						'account_id'     => $account,
						'principal_type' => 'user',
						'principal'      => (string) $editor,
						'action'         => 'approve',
						'granted'        => true,
					),
					array(
						'account_id'     => $account,
						'principal_type' => 'role',
						'principal'      => 'author',
						'action'         => 'create',
						'granted'        => false,
					),
				),
			)
		);
		$this->assertSame( 200, $saved->get_status() );
		$body = self::body( $saved );
		$this->assertSame( 0, $body['failed'] ?? null );
		$this->assertIsArray( $body['accounts'] ?? null, 'The save answers with the matrix as it now stands.' );

		$stored = Plugin::instance()->accounts()->find( $account );
		$this->assertNotNull( $stored );
		$this->assertSame( 'Renamed page', $stored->label );
		$this->assertTrue( $stored->requires_different_approver() );

		Plugin::instance()->resolver()->flush();
		$this->assertSame( array( 'view', 'approve' ), Plugin::instance()->resolver()->effective( $editor, $account )->names() );
		$this->assertSame( array(), Plugin::instance()->resolver()->effective( $this->user( 'author' ), $account )->names() );

		$events = array_column( $this->audit_events(), 'event' );
		$this->assertContains( 'account.update', $events );
		$this->assertContains( 'grant.add', $events );
		$this->assertContains( 'grant.remove', $events );
	}

	/**
	 * Rule: a change in a save that names an unknown account or principal, or empties a label, is skipped and counted, and the valid changes still apply.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_batch_save_counts_what_it_could_not_apply(): void {
		$account = $this->account();
		$admin   = $this->user( 'administrator' );

		$body = self::body(
			$this->rest(
				$admin,
				'POST',
				'/grants/batch',
				array(
					'accounts' => array(
						array(
							'id'    => $account + 999,
							'label' => 'No such account',
						),
						array(
							'id'    => $account,
							'label' => '',
						),
					),
					'grants'   => array(
						array(
							'account_id'     => $account,
							'principal_type' => 'role',
							'principal'      => 'no_such_role',
							'action'         => 'create',
							'granted'        => true,
						),
						array(
							'account_id'     => $account,
							'principal_type' => 'role',
							'principal'      => 'editor',
							'action'         => 'create',
							'granted'        => true,
						),
					),
				)
			)
		);
		$this->assertSame( 3, $body['failed'] ?? null );

		$stored = Plugin::instance()->accounts()->find( $account );
		$this->assertNotNull( $stored );
		$this->assertSame( 'Test', $stored->label, 'An empty label is not saved.' );
		Plugin::instance()->resolver()->flush();
		$this->assertSame( array( 'view', 'create' ), Plugin::instance()->resolver()->effective( $this->user( 'editor' ), $account )->names() );
	}

	/**
	 * Rule: a save naming an action that does not exist is refused whole by the route's schema, so nothing of it applies.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_batch_save_with_an_unknown_action_applies_nothing(): void {
		$account = $this->account();
		$admin   = $this->user( 'administrator' );

		$refused = $this->rest(
			$admin,
			'POST',
			'/grants/batch',
			array(
				'grants' => array(
					array(
						'account_id'     => $account,
						'principal_type' => 'role',
						'principal'      => 'editor',
						'action'         => 'create',
						'granted'        => true,
					),
					array(
						'account_id'     => $account,
						'principal_type' => 'role',
						'principal'      => 'editor',
						'action'         => 'own_everything',
						'granted'        => true,
					),
				),
			)
		);
		$this->assertSame( 400, $refused->get_status() );
		Plugin::instance()->resolver()->flush();
		$this->assertSame( array(), Plugin::instance()->resolver()->effective( $this->user( 'editor' ), $account )->names() );
	}

	/**
	 * Rule: the audit log route returns entries newest first unless asked otherwise, narrowed by event prefix, result, account, user and platform, without the hashed address.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_audit_route_lists_and_filters(): void {
		$account = $this->account();
		$admin   = $this->user( 'administrator' );
		$author  = $this->user( 'author' );
		$this->grant( $account, 'user', (string) $author, 'create' );
		$this->rest(
			$author,
			'POST',
			'/grants',
			array(
				'account_id'     => $account,
				'principal_type' => 'user',
				'principal'      => (string) $author,
				'action'         => 'send',
			)
		);

		$all     = self::body( $this->rest( $admin, 'GET', '/audit' ) );
		$entries = self::rows( $all['entries'] ?? null );
		$this->assertSame( count( $entries ), $all['total'] ?? null );
		$this->assertSame( 1, $all['pages'] ?? null );
		$this->assertSame( 'grant.change', Data::str( $entries, '0', 'event' ), 'Newest first.' );
		$this->assertSame( 'denied', Data::str( $entries, '0', 'result' ) );
		$this->assertSame( 'Test', Data::str( $entries, '0', 'account_label' ) );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2}T/', Data::str( $entries, '0', 'created_at' ) );
		foreach ( $entries as $entry ) {
			$this->assertArrayNotHasKey( 'ip_hash', $entry );
		}

		$denied = self::rows( self::body( $this->rest( $admin, 'GET', '/audit', array( 'result' => 'denied' ) ) )['entries'] ?? null );
		$this->assertCount( 1, $denied );

		$grants = self::rows( self::body( $this->rest( $admin, 'GET', '/audit', array( 'event' => 'grant.a' ) ) )['entries'] ?? null );
		$this->assertNotSame( array(), $grants );
		foreach ( $grants as $entry ) {
			$this->assertSame( 'grant.add', Data::str( $entry, 'event' ) );
		}

		$elsewhere = self::body( $this->rest( $admin, 'GET', '/audit', array( 'account' => $account + 999 ) ) );
		$this->assertSame( 0, $elsewhere['total'] ?? null );

		$this->assertSame( 'mock', Data::str( $entries, '0', 'platform' ) );
		$this->assertSame( count( $entries ), self::body( $this->rest( $admin, 'GET', '/audit', array( 'platform' => 'mock' ) ) )['total'] ?? null, 'Every entry so far is about the mock account.' );
		$this->assertSame( 0, self::body( $this->rest( $admin, 'GET', '/audit', array( 'platform' => 'discord' ) ) )['total'] ?? null );

		$by_author = self::rows( self::body( $this->rest( $admin, 'GET', '/audit', array( 'user' => $author ) ) )['entries'] ?? null );
		$this->assertCount( 1, $by_author );
		$this->assertSame( 'grant.change', Data::str( $by_author, '0', 'event' ) );

		$logins = array();
		foreach ( self::rows( $all['users'] ?? null ) as $user ) {
			$logins[ Data::int( $user, 'id' ) ] = Data::str( $user, 'login' );
		}
		$this->assertSame( get_userdata( $author )->user_login ?? '', $logins[ $author ] ?? null, 'The user filter lists who appears in the log.' );

		$oldest_first = self::rows(
			self::body(
				$this->rest(
					$admin,
					'GET',
					'/audit',
					array(
						'orderby' => 'time',
						'order'   => 'asc',
					)
				)
			)['entries'] ?? null
		);
		$this->assertSame( array_reverse( array_column( $entries, 'id' ) ), array_column( $oldest_first, 'id' ) );

		$by_event = array();
		foreach ( self::rows(
			self::body(
				$this->rest(
					$admin,
					'GET',
					'/audit',
					array(
						'orderby' => 'event',
						'order'   => 'desc',
					)
				)
			)['entries'] ?? null
		) as $entry ) {
			$by_event[] = Data::str( $entry, 'event' );
		}
		$sorted = $by_event;
		rsort( $sorted );
		$this->assertSame( $sorted, $by_event, 'Sorted by event name, Z to A.' );

		$paged = self::body(
			$this->rest(
				$admin,
				'GET',
				'/audit',
				array(
					'per_page' => 1,
					'page'     => 2,
				)
			)
		);
		$this->assertSame( count( $entries ), $paged['pages'] ?? null );
		$this->assertSame( Data::int( $entries, '1', 'id' ), Data::int( self::rows( $paged['entries'] ?? null ), '0', 'id' ) );
	}

	/**
	 * Rule: the menu's count is the posts waiting for approval on accounts where the user holds Approve, and nothing for anyone else.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_pending_count_follows_the_approve_right(): void {
		$mine     = $this->account( 'page-a' );
		$theirs   = $this->account( 'page-b' );
		$author   = $this->user( 'author' );
		$approver = $this->user( 'editor' );
		$this->grant( $mine, 'user', (string) $author, 'create' );
		$this->grant( $theirs, 'user', (string) $author, 'create' );
		$this->grant( $mine, 'user', (string) $approver, 'approve' );
		$this->rest( $author, 'POST', '/targets/' . $this->compose( $author, $mine, 'One' ) . '/submit' );
		$this->rest( $author, 'POST', '/targets/' . $this->compose( $author, $theirs, 'Two' ) . '/submit' );
		$this->compose( $author, $mine, 'Still a draft' );

		$this->assertSame( 1, Plugin::instance()->pending_approvals( $approver ) );
		$this->assertSame( 0, Plugin::instance()->pending_approvals( $author ) );
	}
}
