<?php
/**
 * Security tests for the REST API.
 *
 * @package SocialDispatch\Tests
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Security;

use SocialDispatch\Database\Schema;
use SocialDispatch\Support\RateLimiter;
use SocialDispatch\Tests\Integration\IntegrationTestCase;

/**
 * Protects the threat model's REST rules (docs/ARCHITECTURE.md, section 10, threats 1 to 4, 15, 18, 19 and 20).
 *
 * @since 0.2.0
 * @group security
 * @covers \SocialDispatch\Rest\Controller
 * @covers \SocialDispatch\Rest\AccountsController
 * @covers \SocialDispatch\Rest\GrantsController
 * @covers \SocialDispatch\Rest\ItemsController
 * @covers \SocialDispatch\Rest\TargetsController
 * @covers \SocialDispatch\Rest\TargetPresenter
 * @covers \SocialDispatch\Support\RateLimiter
 */
final class RestSecurityTest extends IntegrationTestCase {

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
	 * Creates a draft target on a post by an author who holds Create.
	 *
	 * @since 0.2.0
	 *
	 * @param int $author  The author.
	 * @param int $account The account.
	 * @return array{item: int, target: int} The new IDs.
	 */
	private function draft( int $author, int $account ): array {
		$item = self::factory()->post->create(
			array(
				'post_author' => $author,
				'post_title'  => 'Secret launch plan',
			)
		);
		$body = self::body( $this->rest( $author, 'POST', '/items/' . $item . '/targets', array( 'account_id' => $account ) ) );
		$this->assertIsArray( $body['targets'] ?? null );
		$this->assertIsArray( $body['targets'][0] ?? null );
		$this->assertIsInt( $body['targets'][0]['id'] ?? null );
		return array(
			'item'   => $item,
			'target' => $body['targets'][0]['id'],
		);
	}

	/**
	 * One request for every method of every route, with IDs filled in.
	 *
	 * Built from the routes the server really registered, so a route added
	 * later is covered without touching this test.
	 *
	 * @since 0.2.0
	 *
	 * @param int $target A target ID to use in paths.
	 * @param int $item   An item ID to use in paths.
	 * @return list<array{0: string, 1: string}> Method and path pairs.
	 */
	private function every_route( int $target, int $item ): array {
		$requests = array();
		foreach ( rest_get_server()->get_routes( 'social-dispatch/v1' ) as $route => $handlers ) {
			if ( '/social-dispatch/v1' === $route ) {
				continue;
			}
			$path = (string) preg_replace( '#^/social-dispatch/v1#', '', $route );
			$path = str_replace( '(?P<transition>[a-z_]+)', 'approve', $path );
			$path = str_replace( '(?P<id>\d+)', str_contains( $path, '/items/' ) ? (string) $item : (string) $target, $path );
			// Since 2.2.0 a route can name an item and one of its targets.
			$path = str_replace( '(?P<target>\d+)', (string) $target, $path );
			$this->assertStringNotContainsString( '(?P<', $path, 'A new kind of address needs a value here.' );
			foreach ( $handlers as $handler ) {
				$this->assertIsCallable( $handler['permission_callback'] ?? null, $route . ' has no permission callback.' );
				foreach ( array_keys( $handler['methods'] ) as $method ) {
					if ( in_array( $method, array( 'GET', 'POST', 'DELETE' ), true ) ) {
						$requests[] = array( $method, $path );
					}
				}
			}
		}
		return $requests;
	}

	/**
	 * Parameters that satisfy every route's schema, so a refusal can only come from the permission check.
	 *
	 * @since 0.2.0
	 *
	 * @param int $account An account ID.
	 * @param int $target  A target ID.
	 * @return array<string, mixed> The parameters.
	 */
	private static function valid_params( int $account, int $target ): array {
		return array(
			'account_id'     => $account,
			'principal_type' => 'role',
			'principal'      => 'subscriber',
			'action'         => 'send',
			'ids'            => array( $target ),
			'transition'     => 'approve',
			'text'           => 'Text',
			'label'          => 'Label',
			'override'       => array( 'text' => 'Text' ),
			'comment'        => 'Reason',
		);
	}

	/**
	 * Threat 1 and Example 11: logged-out visitors get 401 and users with no grants get 403 from every route, and nothing changes.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_every_route_refuses_outsiders(): void {
		$account = $this->account();
		$author  = $this->user( 'author' );
		$this->grant( $account, 'user', (string) $author, 'create' );
		$ids        = $this->draft( $author, $account );
		$subscriber = $this->user( 'subscriber' );
		$editor     = $this->user( 'editor' );
		$routes     = $this->every_route( $ids['target'], $ids['item'] );
		$this->assertGreaterThanOrEqual( 14, count( $routes ) );

		foreach ( $routes as list( $method, $path ) ) {
			$params = self::valid_params( $account, $ids['target'] );
			$this->assertSame( 401, $this->rest( 0, $method, $path, $params )->get_status(), "Logged out: $method $path" );
			foreach ( array( $subscriber, $editor ) as $user ) {
				$response = $this->rest( $user, $method, $path, $params );
				$this->assertSame( 403, $response->get_status(), "No grants: $method $path" );
				$this->assertSame( 'socdis_forbidden', self::body( $response )['code'] ?? null );
			}
		}

		$target = self::body( $this->rest( $author, 'GET', '/targets/' . $ids['target'] ) );
		$this->assertSame( 'draft', $target['state'] ?? null );
		$grants = self::body( $this->rest( $this->user( 'administrator' ), 'GET', '/grants' ) )['grants'] ?? null;
		$this->assertIsArray( $grants );
		$this->assertCount( 1, $grants, 'Only the grant this test set up exists.' );
		$this->assertSame( 'active', self::rows( self::body( $this->rest( $author, 'GET', '/accounts' ) ) )[0]['status'] ?? null, 'The account was not disconnected.' );
	}

	/**
	 * Threat 2 (uniform denial): a missing object and a forbidden one get the same answer.
	 *
	 * @since 0.2.0
	 * @since 2.4.0 Also for edits, rejecting an event's update, changing an item, adding an account and rejecting a whole post.
	 *
	 * @return void
	 */
	public function test_missing_and_forbidden_are_indistinguishable(): void {
		$account = $this->account( 'page-a' );
		$other   = $this->account( 'page-b' );
		$author  = $this->user( 'author' );
		$prying  = $this->user( 'author' );
		$this->grant( $account, 'user', (string) $author, 'create' );
		$this->grant( $other, 'user', (string) $prying, 'create', 'send', 'approve', 'manage', 'delete' );
		$ids = $this->draft( $author, $account );

		$pairs = array(
			array( 'GET', '/targets/%d', $ids['target'], array() ),
			array( 'POST', '/targets/%d', $ids['target'], array( 'override' => array( 'text' => 'Changed' ) ) ),
			array( 'POST', '/targets/%d/approve', $ids['target'], array() ),
			array( 'POST', '/targets/%d/update-request/reject', $ids['target'], array( 'comment' => 'No' ) ),
			array( 'GET', '/items/%d', $ids['item'], array() ),
			array( 'POST', '/items/%d', $ids['item'], array( 'text' => 'Changed' ) ),
			array( 'POST', '/items/%d/targets', $ids['item'], array( 'account_id' => $other ) ),
			array( 'POST', '/items/%d/publish', $ids['item'], array() ),
			array( 'POST', '/items/%d/reject', $ids['item'], array( 'comment' => 'No' ) ),
		);
		foreach ( $pairs as list( $method, $pattern, $real, $params ) ) {
			$forbidden = $this->rest( $prying, $method, sprintf( $pattern, $real ), $params );
			$missing   = $this->rest( $prying, $method, sprintf( $pattern, 999999 ), $params );
			$this->assertSame( 403, $forbidden->get_status(), $pattern );
			$this->assertSame( $forbidden->get_status(), $missing->get_status(), $pattern );
			$this->assertSame( self::body( $forbidden ), self::body( $missing ), $pattern );
		}

		// Threat 3: a full set of grants on one account gives nothing on another.
		$this->assertSame( 403, $this->rest( $prying, 'POST', '/items/' . $ids['item'] . '/targets', array( 'account_id' => $other ) )->get_status() );
		$this->assertSame( array(), self::body( $this->rest( $prying, 'GET', '/queue' ) )['targets'] ?? null );
	}

	/**
	 * Example 14 and threat 20: on an item with mixed visibility, a target the user may not view shows label, platform and state only.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_partial_visibility_shows_label_and_state_only(): void {
		$instagram = $this->account( 'ig-1' );
		$threads   = $this->account( 'th-1' );
		$author    = $this->user( 'author' );
		$approver  = $this->user( 'subscriber' );
		$this->grant( $instagram, 'user', (string) $author, 'create' );
		$this->grant( $threads, 'user', (string) $author, 'create' );
		$this->grant( $instagram, 'user', (string) $approver, 'approve' );

		$ids   = $this->draft( $author, $instagram );
		$added = self::body( $this->rest( $author, 'POST', '/items/' . $ids['item'] . '/targets', array( 'account_id' => $threads ) ) );
		$this->assertCount( 2, is_array( $added['targets'] ?? null ) ? $added['targets'] : array() );
		$this->rest( $author, 'POST', '/items/' . $ids['item'] . '/publish' );

		$item = self::body( $this->rest( $approver, 'GET', '/items/' . $ids['item'] ) );
		$this->assertFalse( $item['can_edit'] ?? null );
		$this->assertNull( $item['text'] ?? null );
		$this->assertSame( array(), $item['available_accounts'] ?? null );
		$this->assertIsArray( $item['targets'] ?? null );
		$this->assertIsArray( $item['targets'][0] ?? null );
		$this->assertFalse( $item['targets'][0]['partial'] ?? null );
		$this->assertSame(
			array(
				'partial'       => true,
				'account_label' => 'Test',
				'platform'      => 'mock',
				'platform_name' => 'mock',
				'state'         => 'pending_approval',
			),
			$item['targets'][1] ?? null,
			'No ID, text, media, previews, schedule, author, error text, remote URL or actions.'
		);

		$queue = self::body( $this->rest( $approver, 'GET', '/queue' ) );
		$this->assertCount( 1, is_array( $queue['targets'] ?? null ) ? $queue['targets'] : array(), 'The queue lists only targets whose content the user may view.' );
	}

	/**
	 * Threat 20: an author with Create cannot read another author's draft through any route.
	 *
	 * Rule: Create is tied to the item (section 4.2, addition 1).
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_create_does_not_expose_other_authors_drafts(): void {
		$account = $this->account();
		$author  = $this->user( 'author' );
		$other   = $this->user( 'author' );
		$this->grant( $account, 'role', 'author', 'create' );
		$ids = $this->draft( $author, $account );

		foreach ( array( '/items/' . $ids['item'], '/targets/' . $ids['target'] ) as $path ) {
			$this->assertSame( 403, $this->rest( $other, 'GET', $path )->get_status(), $path );
		}
		$this->assertSame( 403, $this->rest( $other, 'POST', '/targets/' . $ids['target'], array( 'override' => array( 'text' => 'Mine' ) ) )->get_status() );
		$this->assertSame( array(), self::body( $this->rest( $other, 'GET', '/queue' ) )['targets'] ?? null );
		$encoded = wp_json_encode( self::body( $this->rest( $other, 'GET', '/queue' ) ) );
		$this->assertIsString( $encoded );
		$this->assertStringNotContainsString( 'Secret launch plan', $encoded );
	}

	/**
	 * Example 16 and threat 4: a user without `socdis_manage_settings` cannot change grants, even their own, and the attempt is audited.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_self_escalation_is_refused_and_audited(): void {
		$account = $this->account();
		$editor  = $this->user( 'editor' );
		$this->grant( $account, 'user', (string) $editor, 'create', 'send', 'approve', 'manage', 'delete' );

		foreach ( array( 'POST', 'DELETE' ) as $method ) {
			$response = $this->rest(
				$editor,
				$method,
				'/grants',
				array(
					'account_id'     => $account,
					'principal_type' => 'user',
					'principal'      => (string) $editor,
					'action'         => 'approve',
				)
			);
			$this->assertSame( 403, $response->get_status() );
		}
		$this->assertSame( 403, $this->rest( $editor, 'GET', '/grants' )->get_status() );
		$this->assertSame( 403, $this->rest( $editor, 'GET', '/users/' . $editor . '/grants' )->get_status() );

		$denied = array_filter( $this->audit_events(), static fn ( array $entry ): bool => 'grant.change' === $entry['event'] && 'denied' === $entry['result'] );
		$this->assertCount( 2, $denied );
		$this->assertSame( array( 'view', 'create', 'send', 'approve', 'manage', 'delete' ), self::rows( self::body( $this->rest( $editor, 'GET', '/accounts' ) ) )[0]['grants'] ?? null, 'Nothing was revoked.' );
	}

	/**
	 * Threat 19: a user who may not change grants cannot fill the audit log by trying. What they sent is recorded in short, and only so many refusals a minute are written down.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_refused_grant_changes_are_recorded_in_short_and_in_bounded_number(): void {
		$wpdb    = Schema::db();
		$account = $this->account();
		$editor  = $this->user( 'editor' );
		$other   = $this->user( 'editor' );
		$this->grant( $account, 'user', (string) $editor, 'create' );
		$limit = RateLimiter::limit( RateLimiter::REFUSALS );
		$this->assertGreaterThan( 0, $limit );
		$attempt = array(
			'account_id'     => $account,
			'principal_type' => 'user',
			'principal'      => str_repeat( 'x', 70 ) . '<b>' . str_repeat( 'y', 5000 ) . "</b>\nsecond line",
			'action'         => 'approve',
		);

		for ( $i = 0; $i < $limit + 5; $i++ ) {
			$this->assertSame( 403, $this->rest( $editor, 'POST', '/grants', $attempt )->get_status(), 'Every attempt is refused, recorded or not.' );
		}
		$this->assertSame( 403, $this->rest( $other, 'DELETE', '/grants', $attempt )->get_status() );

		$rows = Schema::rows( $wpdb->get_results( $wpdb->prepare( 'SELECT user_id, context FROM %i WHERE event = %s AND result = %s ORDER BY id', Schema::audit_log(), 'grant.change', 'denied' ), ARRAY_A ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test read of the plugin's own table.
		$this->assertCount( $limit + 1, $rows, 'The limit is per user: the second user\'s refusal is recorded too.' );
		$mine = array_values( array_filter( $rows, static fn ( array $row ): bool => Schema::int( $row['user_id'] ?? 0 ) === $editor ) );
		$this->assertCount( $limit, $mine );
		foreach ( $mine as $row ) {
			$context = json_decode( is_string( $row['context'] ?? null ) ? $row['context'] : '', true );
			$this->assertSame(
				array(
					'principal_type' => 'user',
					'principal'      => str_repeat( 'x', 64 ),
					'action'         => 'approve',
				),
				$context
			);
		}
	}

	/**
	 * Threat 18: bulk actions and grant changes are rate limited per user, a refusal is audited, and a bulk request is capped in size.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_rate_limits_and_bulk_cap(): void {
		$account = $this->account();
		$admin   = $this->user( 'administrator' );
		$other   = $this->user( 'administrator' );
		$bulk    = array(
			'ids'        => array( 1 ),
			'transition' => 'approve',
		);

		$bulk_limit = RateLimiter::limit( RateLimiter::BULK );
		for ( $i = 0; $i < $bulk_limit; $i++ ) {
			$this->assertSame( 200, $this->rest( $admin, 'POST', '/targets/bulk', $bulk )->get_status() );
		}
		$this->assertSame( 429, $this->rest( $admin, 'POST', '/targets/bulk', $bulk )->get_status() );
		$this->assertSame( 200, $this->rest( $other, 'POST', '/targets/bulk', $bulk )->get_status(), 'The limit is per user.' );

		$too_many = array(
			'ids'        => range( 1, 51 ),
			'transition' => 'approve',
		);
		$this->assertSame( 400, $this->rest( $other, 'POST', '/targets/bulk', $too_many )->get_status() );

		$grant       = array(
			'account_id'     => $account,
			'principal_type' => 'role',
			'principal'      => 'author',
			'action'         => 'create',
		);
		$grant_limit = RateLimiter::limit( RateLimiter::GRANTS );
		for ( $i = 0; $i < $grant_limit; $i++ ) {
			$this->assertSame( 200, $this->rest( $admin, 0 === $i % 2 ? 'POST' : 'DELETE', '/grants', $grant )->get_status() );
		}
		$this->assertSame( 429, $this->rest( $admin, 'POST', '/grants', $grant )->get_status() );

		$limited = array_filter( $this->audit_events(), static fn ( array $entry ): bool => 'rate_limited' === $entry['event'] && 'denied' === $entry['result'] );
		$this->assertCount( 2, $limited );
		$this->assertSame( 0, RateLimiter::limit( 'unknown' ) );
	}

	/**
	 * Threat 15: no response, for any user, contains a credential or the stored ciphertext.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_responses_never_contain_credentials(): void {
		$wpdb    = Schema::db();
		$account = $this->account();
		$admin   = $this->user( 'administrator' );
		$ids     = $this->draft( $admin, $account );
		$stored  = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT credentials FROM %i WHERE id = %d', Schema::accounts(), $account ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test read.
		$this->assertStringStartsWith( 'sd1:', $stored );

		$output = '';
		foreach ( array( '/accounts', '/grants', '/queue', '/items/' . $ids['item'], '/targets/' . $ids['target'], '/users/' . $admin . '/grants' ) as $path ) {
			$response = $this->rest( $admin, 'GET', $path );
			$this->assertSame( 200, $response->get_status(), $path );
			$output .= wp_json_encode( $response->get_data() );
		}
		$output .= wp_json_encode( $this->rest( $admin, 'POST', '/accounts/' . $account, array( 'label' => 'Renamed' ) )->get_data() );

		$this->assertStringNotContainsString( 'EAAtesttoken', $output );
		$this->assertStringNotContainsString( 'sd1:', $output );
		$this->assertStringNotContainsString( 'credentials', $output );
		$this->assertStringNotContainsString( 'page-1', $output, 'The platform-side ID is not part of the public fields either.' );
	}
}
