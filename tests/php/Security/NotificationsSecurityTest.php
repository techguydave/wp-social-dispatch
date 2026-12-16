<?php
/**
 * Security tests for notices, notification emails and the account check route.
 *
 * @package SocialDispatch\Tests
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Security;

use SocialDispatch\Admin\Notices;
use SocialDispatch\Notifications\NoticeStore;
use SocialDispatch\Plugin;
use SocialDispatch\PostTypes\SocialPost;
use SocialDispatch\Support\RateLimiter;
use SocialDispatch\Tests\Integration\IntegrationTestCase;
use SocialDispatch\Tests\Integration\SendJobTest;
use WPDieException;

/**
 * Notices belong to one user and are escaped when shown; a check is for
 * managers only and is rate limited.
 *
 * @since 0.2.0
 * @group security
 * @covers \SocialDispatch\Admin\Notices
 * @covers \SocialDispatch\Notifications\NoticeStore
 * @covers \SocialDispatch\Rest\AccountsController
 */
final class NotificationsSecurityTest extends IntegrationTestCase {

	/**
	 * Turns the mock platform on, so a check calls nothing real.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		add_filter( 'socdis_register_adapters', array( SendJobTest::class, 'with_mock' ) );
		Plugin::instance()->registry()->flush();
	}

	/**
	 * Leaves the admin screen and the request the tests set up.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function tear_down(): void {
		// WordPress's test case empties the request data itself before each test.
		unset( $GLOBALS['current_screen'] );
		remove_filter( 'socdis_register_adapters', array( SendJobTest::class, 'with_mock' ) );
		Plugin::instance()->registry()->flush();
		parent::tear_down();
	}

	/**
	 * Makes the current request a press of a notice's Dismiss button.
	 *
	 * @since 0.2.0
	 *
	 * @param int         $user_id The logged-in user.
	 * @param string|null $nonce   The nonce the form sends; null for none.
	 * @param string      $notice  The notice to dismiss; empty for all.
	 * @param string      $from    The page the form says it was pressed on; empty for none.
	 * @return bool Whether WordPress accepts the nonce for this user, so a test can tell a refusal for the nonce from any other.
	 */
	private function press_dismiss( int $user_id, ?string $nonce, string $notice, string $from = '' ): bool {
		wp_set_current_user( $user_id );
		$this->assertTrue( current_user_can( 'read' ), 'The user may use the admin, so only the nonce can refuse the request.' );
		$_POST    = array( 'notice' => $notice );
		$_REQUEST = null === $nonce ? array() : array( '_wpnonce' => $nonce );
		if ( '' !== $from ) {
			$_REQUEST['_wp_http_referer'] = $from;
		}
		return null !== $nonce && false !== wp_verify_nonce( $nonce, Notices::ACTION );
	}

	/**
	 * Threat 6: dismissing a notice needs the form's nonce; without it nothing is removed.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_dismissing_needs_a_nonce(): void {
		$store = new NoticeStore();
		$user  = self::factory()->user->create( array( 'role' => 'editor' ) );
		$store->add( $user, 'info', 'Hello' );

		foreach ( array( null, 'wrong', wp_create_nonce( 'some-other-action' ) ) as $nonce ) {
			$this->assertFalse( $this->press_dismiss( $user, $nonce, '' ) );
			try {
				( new Notices( $store ) )->dismiss_requested();
				$this->fail( 'A request without a valid nonce was accepted.' );
			} catch ( WPDieException $refused ) {
				$this->assertCount( 1, $store->all( $user ) );
			}
		}

		wp_set_current_user( $user );
		$this->assertTrue( $this->press_dismiss( $user, wp_create_nonce( Notices::ACTION ), '' ) );
		( new Notices( $store ) )->dismiss_requested();
		$this->assertSame( array(), $store->all( $user ) );
	}

	/**
	 * Threat 6: dismissing a notice in the background needs the same nonce as the form; without it nothing is removed.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_dismissing_in_place_needs_a_nonce(): void {
		$store = new NoticeStore();
		$user  = self::factory()->user->create( array( 'role' => 'editor' ) );
		$store->add( $user, 'info', 'Hello' );
		$this->assertNotFalse( has_action( 'wp_ajax_' . Notices::ACTION ), 'The background route is registered for logged-in users only.' );
		$this->assertFalse( has_action( 'wp_ajax_nopriv_' . Notices::ACTION ) );

		$this->assertFalse( $this->press_dismiss( $user, 'wrong', '' ) );
		try {
			( new Notices( $store ) )->dismiss_in_place();
			$this->fail( 'A background request without a valid nonce was accepted.' );
		} catch ( WPDieException $refused ) {
			$this->assertCount( 1, $store->all( $user ) );
		}
	}

	/**
	 * Threat 6 and rule: without JavaScript the Dismiss form answers with a redirect back to the page it was pressed on. An address on another site is never followed: the user lands on the dashboard instead. Without the nonce there is no redirect at all.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_the_dismiss_form_returns_to_the_same_site_only(): void {
		$store = new NoticeStore();
		$user  = self::factory()->user->create( array( 'role' => 'editor' ) );
		foreach ( array( 'One', 'Two', 'Three', 'Four' ) as $message ) {
			$store->add( $user, 'info', $message );
		}
		wp_set_current_user( $user );
		$nonce   = wp_create_nonce( Notices::ACTION );
		$notices = new Notices( $store );
		$dismiss = static function () use ( $notices ): void {
			$notices->dismiss();
		};
		$here    = '/wp-admin/edit.php?post_type=page';

		$this->assertTrue( $this->press_dismiss( $user, $nonce, $store->all( $user )[0]['id'] ?? '?', $here ) );
		$this->assertSame( $here, $this->redirect_of( $dismiss ) );
		$this->assertCount( 3, $store->all( $user ) );

		foreach ( array( 'https://elsewhere.example/wp-admin/', '//elsewhere.example/wp-admin/' ) as $left => $elsewhere ) {
			$this->assertTrue( $this->press_dismiss( $user, $nonce, $store->all( $user )[0]['id'] ?? '?', $elsewhere ) );
			$this->assertSame( admin_url(), $this->redirect_of( $dismiss ), $elsewhere );
			$this->assertCount( 2 - $left, $store->all( $user ) );
		}

		$this->assertTrue( $this->press_dismiss( $user, $nonce, $store->all( $user )[0]['id'] ?? '?' ) );
		$this->assertSame( admin_url(), $this->redirect_of( $dismiss ), 'No page named: the dashboard.' );
		$this->assertSame( array(), $store->all( $user ) );

		$store->add( $user, 'info', 'Kept' );
		$this->assertFalse( $this->press_dismiss( $user, 'wrong', '', $here ) );
		try {
			$went = $this->redirect_of( $dismiss );
			$this->fail( 'A request without the nonce was answered with a redirect to "' . $went . '".' );
		} catch ( WPDieException $refused ) {
			$this->assertCount( 1, $store->all( $user ) );
		}
	}

	/**
	 * Rule: a user can only dismiss their own notices, one at a time or all at once; the ID of someone else's notice does nothing.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_only_your_own_notices_are_dismissed(): void {
		$store = new NoticeStore();
		$mine  = self::factory()->user->create( array( 'role' => 'editor' ) );
		$other = self::factory()->user->create( array( 'role' => 'editor' ) );
		$store->add( $mine, 'info', 'Mine 1' );
		$store->add( $mine, 'info', 'Mine 2' );
		$store->add( $other, 'info', 'Theirs' );
		wp_set_current_user( $mine );
		$nonce = wp_create_nonce( Notices::ACTION );

		$this->assertTrue( $this->press_dismiss( $mine, $nonce, $store->all( $other )[0]['id'] ?? '?' ) );
		( new Notices( $store ) )->dismiss_requested();
		$this->assertCount( 1, $store->all( $other ) );
		$this->assertCount( 2, $store->all( $mine ) );

		$this->assertTrue( $this->press_dismiss( $mine, $nonce, $store->all( $mine )[0]['id'] ?? '?' ) );
		( new Notices( $store ) )->dismiss_requested();
		$this->assertSame( array( 'Mine 2' ), array_column( $store->all( $mine ), 'message' ) );

		$this->assertTrue( $this->press_dismiss( $mine, $nonce, '' ) );
		( new Notices( $store ) )->dismiss_requested();
		$this->assertSame( array(), $store->all( $mine ) );
		$this->assertCount( 1, $store->all( $other ) );
	}

	/**
	 * Threat 11: a notice's message can hold a rejection comment or a platform's words, so it is escaped when shown, and the list is capped.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_notices_are_escaped_capped_and_shown_only_where_expected(): void {
		$store = new NoticeStore();
		$user  = self::factory()->user->create( array( 'role' => 'editor' ) );
		$other = self::factory()->user->create( array( 'role' => 'editor' ) );
		$store->add( $user, 'error', 'Rejected: <script>alert(1)</script>', 'javascript:alert(2)', '<b>Open</b>' );
		$store->add( $user, 'made-up-type', 'Second' );
		$store->add( $other, 'info', 'Not for this user' );
		wp_set_current_user( $user );

		set_current_screen( 'dashboard' );
		ob_start();
		( new Notices( $store ) )->render();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( '&lt;script&gt;alert(1)&lt;/script&gt;', $html );
		$this->assertStringNotContainsString( '<script', $html );
		$this->assertStringNotContainsString( 'javascript:', $html );
		$this->assertStringNotContainsString( 'made-up-type', $html );
		$this->assertStringNotContainsString( 'Not for this user', $html );
		$this->assertStringContainsString( 'name="_wpnonce"', $html );

		set_current_screen( 'options-general' );
		ob_start();
		( new Notices( $store ) )->render();
		$this->assertSame( '', ob_get_clean(), 'Other screens stay clean.' );

		$this->assertTrue( Notices::shows_on( 'edit', 'page' ) );
		$this->assertTrue( Notices::shows_on( 'toplevel_page_' . Plugin::MENU_SLUG, '' ) );
		$this->assertTrue( Notices::shows_on( 'post', SocialPost::TYPE ) );
		$this->assertFalse( Notices::shows_on( 'post', 'post' ) );
		$this->assertFalse( Notices::shows_on( 'plugins', '' ) );

		for ( $i = 0; $i < NoticeStore::LIMIT + 5; $i++ ) {
			$store->add( $other, 'info', 'Notice ' . $i );
		}
		$kept = $store->all( $other );
		$this->assertCount( NoticeStore::LIMIT, $kept );
		$this->assertSame( 'Notice ' . ( NoticeStore::LIMIT + 4 ), $kept[ NoticeStore::LIMIT - 1 ]['message'], 'The oldest are dropped first.' );
		$store->add( 0, 'info', 'Nobody' );
		$this->assertSame( array(), $store->all( 0 ) );
	}

	/**
	 * Threats 1 and 18: only a settings manager may check an account, however many grants a user holds there; checks are rate limited per user and audited.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_checking_an_account_is_for_managers_and_rate_limited(): void {
		$account = $this->account();
		$editor  = self::factory()->user->create( array( 'role' => 'editor' ) );
		$admin   = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->grant( $account, 'user', (string) $editor, 'create', 'send', 'approve', 'manage', 'delete' );

		$refused = $this->rest( $editor, 'POST', '/accounts/' . $account . '/check' );
		$this->assertSame( 403, $refused->get_status() );
		$this->assertSame( 'socdis_forbidden', self::body( $refused )['code'] ?? null );
		$this->assertSame( 401, $this->rest( 0, 'POST', '/accounts/' . $account . '/check' )->get_status() );
		$missing = $this->rest( $admin, 'POST', '/accounts/999999/check' );
		$this->assertSame( 403, $missing->get_status(), 'A missing account looks like a forbidden one (threat 2).' );

		$limit = RateLimiter::limit( RateLimiter::HEALTH );
		$used  = 0;
		while ( $used < $limit && 200 === $this->rest( $admin, 'POST', '/accounts/' . $account . '/check' )->get_status() ) {
			++$used;
		}
		$this->assertSame( 429, $this->rest( $admin, 'POST', '/accounts/' . $account . '/check' )->get_status() );
		$this->assertLessThanOrEqual( $limit, $used );
		$this->assertGreaterThan( 0, $used );

		$events = array_column( $this->audit_events(), 'event' );
		$this->assertContains( 'account.check', $events );
		$this->assertContains( 'rate_limited', $events );
	}
}
