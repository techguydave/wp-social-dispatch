<?php
/**
 * Security tests for the address a platform sends the user back to.
 *
 * @package SocialDispatch\Tests
 * @since   2.0.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Security;

use SocialDispatch\Accounts\ConnectService;
use SocialDispatch\Admin\OAuthCallback;
use SocialDispatch\Plugin;
use SocialDispatch\Support\RateLimiter;
use SocialDispatch\Tests\Integration\Adapters\FakeOAuthAdapter;
use SocialDispatch\Tests\Integration\IntegrationTestCase;
use WPDieException;

/**
 * Protects threat 10 of docs/ARCHITECTURE.md, section 10, at the callback itself (section 9, "Admin").
 *
 * `ConnectTest` checks the state record. These tests arrive at
 * `admin-post.php` the way a browser does and check what the handler asks
 * for before it lets a code near a platform: a logged-in user who may manage
 * the settings, the nonce inside `state`, and a code. They also check that
 * nothing a URL carries is shown to the user.
 *
 * @since 2.0.0
 * @group security
 * @covers \SocialDispatch\Admin\OAuthCallback
 * @covers \SocialDispatch\Accounts\ConnectService
 * @covers \SocialDispatch\Plugin
 */
final class OAuthCallbackTest extends IntegrationTestCase {

	/**
	 * An administrator.
	 *
	 * @since 2.0.0
	 * @var int
	 */
	private int $admin = 0;

	/**
	 * Registers the fake OAuth platform and serves admin URLs over HTTPS.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		add_filter( 'socdis_register_adapters', array( self::class, 'adapters' ) );
		add_filter( 'admin_url', array( ConnectTest::class, 'https' ) );
		Plugin::instance()->registry()->flush();
		$this->admin                 = self::factory()->user->create( array( 'role' => 'administrator' ) );
		FakeOAuthAdapter::$completed = null;
	}

	/**
	 * Removes the fake platform and what a flow left behind.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function tear_down(): void {
		remove_filter( 'socdis_register_adapters', array( self::class, 'adapters' ) );
		remove_filter( 'admin_url', array( ConnectTest::class, 'https' ) );
		Plugin::instance()->registry()->flush();
		delete_transient( 'socdis_rl_' . RateLimiter::CONNECT . '_' . $this->admin );
		delete_transient( 'socdis_oauth_' . $this->admin );
		// WordPress's test case empties the request data itself before each test.
		parent::tear_down();
	}

	/**
	 * Adds the fake OAuth platform.
	 *
	 * @since 2.0.0
	 *
	 * @param array<string, mixed> $adapters The adapters.
	 * @return array<string, mixed> With `fakeoauth`.
	 */
	public static function adapters( array $adapters ): array {
		$adapters['fakeoauth'] = FakeOAuthAdapter::class;
		return $adapters;
	}

	/**
	 * Starts a flow as the administrator and returns the `state` the platform hands back.
	 *
	 * @since 2.0.0
	 *
	 * @return string The random part and the nonce, joined by a dot.
	 */
	private function start(): string {
		wp_set_current_user( $this->admin );
		$started = Plugin::instance()->connect_service()->start( 'fakeoauth', $this->admin, array() );
		wp_parse_str( (string) wp_parse_url( $started['redirect'], PHP_URL_QUERY ), $query );
		$state = $query['state'] ?? '';
		$this->assertIsString( $state );
		$this->assertStringContainsString( '.', $state );
		return $state;
	}

	/**
	 * Arrives at the callback address as the current user, the way a browser comes back from a platform.
	 *
	 * Fires the `admin_post_` action WordPress would fire, so the test also
	 * shows that the plugin listens there. The test itself asks for a nonce
	 * and a capability before it fills in the request, as the repository's
	 * rule for every function that touches request input requires.
	 *
	 * @since 2.0.0
	 *
	 * @param array<string, string> $query The address's query arguments.
	 * @return string Where the handler sent the browser.
	 */
	private function arrive( array $query ): string {
		$nonce = wp_create_nonce( 'socdis_test_arrive' );
		if ( 1 !== wp_verify_nonce( $nonce, 'socdis_test_arrive' ) || ! current_user_can( 'read' ) ) {
			$this->fail( 'The test user cannot make a request.' );
		}
		$_GET   = $query;
		$action = $query['action'] ?? '';
		return $this->redirect_of(
			static function () use ( $action ): void {
				/**
				 * WordPress's own action for a logged-in request to admin-post.php.
				 *
				 * @since 2.0.0
				 */
				do_action( 'admin_post_' . $action ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's hook, fired as admin-post.php fires it.
			}
		);
	}

	/**
	 * Threat 10 and section 9: a callback with the state, the nonce and a code connects the accounts once and leaves a notice that is shown once; the code cannot be used again.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_a_genuine_callback_connects_once_and_returns_to_settings(): void {
		$state = $this->start();
		$query = array(
			'action'   => 'socdis_oauth_callback',
			'platform' => 'fakeoauth',
			'state'    => $state,
			'code'     => 'good',
		);

		$this->assertSame( Plugin::screen_url( Plugin::ACCOUNTS_SLUG ), $this->arrive( $query ) );
		$this->assertCount( 2, Plugin::instance()->accounts()->all() );
		$this->assertNotNull( FakeOAuthAdapter::$completed );
		$this->assertSame(
			array(
				'type'    => 'success',
				'message' => '2 accounts connected.',
			),
			OAuthCallback::take_notice( $this->admin )
		);
		$this->assertNull( OAuthCallback::take_notice( $this->admin ), 'The notice is shown once.' );

		// The same address again, as from the browser's history: the state is used up.
		FakeOAuthAdapter::$completed = null;
		$this->assertSame( Plugin::screen_url( Plugin::ACCOUNTS_SLUG ), $this->arrive( $query ) );
		$this->assertNull( FakeOAuthAdapter::$completed, 'A replayed code is never sent to the platform.' );
		$this->assertCount( 2, Plugin::instance()->accounts()->all() );
		$notice = OAuthCallback::take_notice( $this->admin );
		$this->assertNotNull( $notice );
		$this->assertSame( 'error', $notice['type'] );
		$this->assertStringContainsString( 'expired', $notice['message'] );
	}

	/**
	 * Threat 10: the callback is for settings managers only, and only for logged-in users. Anyone else is refused before anything is read, and the flow in progress is left alone.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_the_callback_is_for_settings_managers_only(): void {
		$state  = $this->start();
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor );
		try {
			$this->arrive(
				array(
					'action'   => 'socdis_oauth_callback',
					'platform' => 'fakeoauth',
					'state'    => $state,
					'code'     => 'good',
				)
			);
			$this->fail( 'An editor reached the callback.' );
		} catch ( WPDieException $refused ) {
			$this->assertSame( 403, $refused->getCode() );
		}
		$this->assertNull( FakeOAuthAdapter::$completed );
		$this->assertSame( array(), Plugin::instance()->accounts()->all() );
		$this->assertNull( OAuthCallback::take_notice( $editor ) );
		$this->assertIsArray( get_transient( 'socdis_oauth_' . $this->admin ), 'The administrator can still finish.' );

		foreach ( ConnectService::callback_actions() as $action ) {
			$this->assertNotFalse( has_action( 'admin_post_' . $action ), $action );
			$this->assertFalse( has_action( 'admin_post_nopriv_' . $action ), "Logged-out visitors have no handler for $action." );
		}
	}

	/**
	 * Threat 10: a callback without the nonce the flow was started with, or for another platform than it was started for, is refused before the code goes anywhere, and does not end the flow in progress: a forged address cannot cancel a genuine one.
	 *
	 * @since 2.0.0
	 *
	 * @dataProvider forged
	 *
	 * @param string $what What is wrong with the address.
	 * @return void
	 */
	public function test_a_callback_without_its_nonce_is_refused( string $what ): void {
		$state = $this->start();
		$parts = explode( '.', $state, 2 );
		$query = array(
			'action'   => 'socdis_oauth_callback',
			'platform' => 'fakeoauth',
			'state'    => $state,
			'code'     => 'good',
		);
		$query = match ( $what ) {
			'no state'              => array_diff_key( $query, array( 'state' => true ) ),
			'no nonce'              => array( 'state' => $parts[0] ) + $query,
			'wrong nonce'           => array( 'state' => $parts[0] . '.0123456789' ) + $query,
			'another platform'      => array( 'platform' => 'discord' ) + $query,
			'no platform'           => array_diff_key( $query, array( 'platform' => true ) ),
			default                 => array( 'action' => 'socdis_oauth_callback_instagram' ) + $query,
		};

		$this->assertSame( Plugin::screen_url( Plugin::ACCOUNTS_SLUG ), $this->arrive( $query ), $what );
		$this->assertNull( FakeOAuthAdapter::$completed, 'The code is never sent to the platform.' );
		$this->assertSame( array(), Plugin::instance()->accounts()->all() );
		$notice = OAuthCallback::take_notice( $this->admin );
		$this->assertNotNull( $notice );
		$this->assertSame( 'error', $notice['type'] );
		$this->assertStringContainsString( 'expired or was not started here', $notice['message'] );
		$this->assertIsArray( get_transient( 'socdis_oauth_' . $this->admin ), 'The genuine flow can still finish.' );
	}

	/**
	 * Addresses that do not carry what the flow was started with.
	 *
	 * @since 2.0.0
	 *
	 * @return array<string, array{string}> Cases.
	 */
	public static function forged(): array {
		return array(
			'no state'              => array( 'no state' ),
			'no nonce'              => array( 'no nonce' ),
			'wrong nonce'           => array( 'wrong nonce' ),
			'another platform'      => array( 'another platform' ),
			'no platform'           => array( 'no platform' ),
			'the Instagram address' => array( 'the Instagram address' ),
		);
	}

	/**
	 * Threats 10 and 11: when the user pressed Cancel the platform sends no code. Nothing is connected, and the error text in the address is not shown, because anyone can put text in a URL.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_a_cancelled_sign_in_shows_none_of_the_address(): void {
		$state = $this->start();
		$this->arrive(
			array(
				'action'            => 'socdis_oauth_callback',
				'platform'          => 'fakeoauth',
				'state'             => $state,
				'error'             => 'access_denied',
				'error_description' => 'Call 555-0100 to restore your <b>account</b>',
			)
		);
		$this->assertNull( FakeOAuthAdapter::$completed );
		$this->assertSame( array(), Plugin::instance()->accounts()->all() );
		$this->assertSame(
			array(
				'type'    => 'error',
				'message' => 'The platform did not grant access. Nothing was connected.',
			),
			OAuthCallback::take_notice( $this->admin )
		);
	}

	/**
	 * Section 9: when the platform refuses the code the user is told so on the Settings screen, nothing is connected and the state is used up.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_a_code_the_platform_refuses_connects_nothing(): void {
		$state = $this->start();
		$this->arrive(
			array(
				'action'   => 'socdis_oauth_callback',
				'platform' => 'fakeoauth',
				'state'    => $state,
				'code'     => 'stale',
			)
		);
		$this->assertNotNull( FakeOAuthAdapter::$completed );
		$this->assertSame( array(), Plugin::instance()->accounts()->all() );
		$this->assertSame(
			array(
				'type'    => 'error',
				'message' => 'The platform refused the code.',
			),
			OAuthCallback::take_notice( $this->admin )
		);
		$this->assertFalse( get_transient( 'socdis_oauth_' . $this->admin ) );
	}

	/**
	 * Threat 11: the notice left for the Settings screen is read as data. A stored value of another shape shows nothing, an unknown type is shown as an error, and the screen prints the message as text.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_the_notice_is_read_as_data_and_printed_as_text(): void {
		$key = 'socdis_connect_notice_' . $this->admin;
		set_transient( $key, 'connected', 60 );
		$this->assertNull( OAuthCallback::take_notice( $this->admin ) );
		set_transient( $key, array( 'message' => array( 'x' ) ), 60 );
		$this->assertNull( OAuthCallback::take_notice( $this->admin ) );

		set_transient(
			$key,
			array(
				'type'    => 'success" onmouseover="x',
				'message' => 'Bad <script>alert(1)</script> name',
			),
			60
		);
		wp_set_current_user( $this->admin );
		set_current_screen( 'social-dispatch_page_' . Plugin::ACCOUNTS_SLUG );
		ob_start();
		Plugin::instance()->render_accounts_page();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'notice notice-error inline', $html );
		$this->assertStringContainsString( 'Bad &lt;script&gt;alert(1)&lt;/script&gt; name', $html );
		$this->assertStringNotContainsString( '<script>alert(1)', $html );
		$this->assertStringNotContainsString( 'onmouseover', $html );
		$this->assertFalse( get_transient( $key ), 'Shown once.' );
	}
}
