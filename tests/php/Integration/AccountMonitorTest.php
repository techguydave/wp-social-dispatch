<?php
/**
 * Integration tests for account health checks.
 *
 * @package SocialDispatch\Tests
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Integration;

use SocialDispatch\Accounts\Account;
use SocialDispatch\Adapters\Data;
use SocialDispatch\Adapters\Discord\DiscordAdapter;
use SocialDispatch\Adapters\Mock\MockAdapter;
use SocialDispatch\Crypto\Secret;
use SocialDispatch\Database\Schema;
use SocialDispatch\Notifications\NoticeStore;
use SocialDispatch\Plugin;
use SocialDispatch\Tests\Integration\Adapters\FakeRequester;

/**
 * Protects section 11 of docs/ARCHITECTURE.md: the daily health job, revoked-access detection, expiry warnings and quota snapshots.
 *
 * The Discord adapter stands in for "a real platform" because its health
 * check is a single request, answered here by a script.
 *
 * @since 0.2.0
 * @covers \SocialDispatch\Health\AccountMonitor
 * @covers \SocialDispatch\Notifications\Notifier
 * @covers \SocialDispatch\Notifications\Recipients
 */
final class AccountMonitorTest extends IntegrationTestCase {

	/**
	 * A token that must never appear in stored health facts.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	private const TOKEN = 'bot-token-that-is-secret-0123456789';

	/**
	 * Scripted answers of the platform.
	 *
	 * @since 0.2.0
	 * @var FakeRequester
	 */
	private FakeRequester $http;

	/**
	 * A settings manager, who is told about account trouble.
	 *
	 * @since 0.2.0
	 * @var int
	 */
	private int $admin = 0;

	/**
	 * Registers a Discord adapter that talks to the script, and the mock adapter.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		$this->http  = new FakeRequester();
		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		add_filter( 'socdis_register_adapters', array( $this, 'adapters' ) );
		Plugin::instance()->registry()->flush();
		delete_option( MockAdapter::LOG_OPTION );
		delete_option( MockAdapter::DELETES_OPTION );
		reset_phpmailer_instance();
	}

	/**
	 * Removes the test adapters.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function tear_down(): void {
		remove_filter( 'socdis_register_adapters', array( $this, 'adapters' ) );
		Plugin::instance()->registry()->flush();
		parent::tear_down();
	}

	/**
	 * Swaps in the scripted Discord adapter and adds the mock adapter.
	 *
	 * @since 0.2.0
	 *
	 * @param array<string, mixed> $adapters The adapters.
	 * @return array<string, mixed> The adapters for this test.
	 */
	public function adapters( array $adapters ): array {
		$adapters[ DiscordAdapter::SLUG ] = fn (): DiscordAdapter => new DiscordAdapter( $this->http );
		$adapters[ MockAdapter::SLUG ]    = MockAdapter::class;
		return $adapters;
	}

	/**
	 * Connects a Discord account whose requests the script answers.
	 *
	 * @since 0.2.0
	 * @since 2.0.0 Connected with a bot, unless asked for one still on a webhook.
	 *
	 * @param int|null $expires_at When its token expires, if it does.
	 * @param bool     $bot        False for an account as versions before 2.0.0 stored it: a webhook, with no `kind`.
	 * @return int The account ID.
	 */
	private function discord( ?int $expires_at = null, bool $bot = true ): int {
		$json     = wp_json_encode( array( 'token' => self::TOKEN ) );
		$settings = array( 'guild_id' => '2222222222' ) + ( $bot ? array( 'kind' => 'bot' ) : array() );
		return Plugin::instance()->accounts()->connect( 'discord', '1234567890', 'Announcements', 'News channel', new Secret( false === $json ? '{}' : $json ), $expires_at, $this->admin, $settings );
	}

	/**
	 * Reads an account.
	 *
	 * @since 0.2.0
	 *
	 * @param int $id Account ID.
	 * @return Account The account.
	 */
	private function read( int $id ): Account {
		$account = Plugin::instance()->accounts()->find( $id );
		$this->assertNotNull( $account );
		return $account;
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
	 * Rule: a passing check records when it ran and leaves the account active.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_a_working_account_is_recorded_as_working(): void {
		$id = $this->discord();
		$this->http->answer( 200, array( 'id' => '1234567890' ) );

		do_action( 'socdis_job_health' );

		$account = $this->read( $id );
		$this->assertSame( Account::ACTIVE, $account->status );
		$this->assertTrue( $account->health['ok'] ?? null );
		$this->assertNull( $account->health['error'] ?? null );
		$this->assertEqualsWithDelta( time(), $account->health['checked_at'] ?? 0, 5 );
		$this->assertSame( array(), self::notices( $this->admin ) );
	}

	/**
	 * Rule: revoked access is detected at once. The account needs reconnecting, managers get a notice and an email, and they are told once, not on every later check.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_revoked_access_flags_the_account_and_tells_managers_once(): void {
		$id     = $this->discord();
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->http->answer( 404, array( 'code' => 10003 ) )->answer( 404, array( 'code' => 10003 ) );

		Plugin::instance()->monitor()->run();
		Plugin::instance()->monitor()->run();

		$account = $this->read( $id );
		$this->assertSame( Account::NEEDS_RECONNECT, $account->status );
		$this->assertFalse( $account->health['ok'] ?? null );
		$this->assertCount( 1, self::notices( $this->admin ) );
		$this->assertStringContainsString( 'News channel', self::notices( $this->admin )[0] );
		$this->assertSame( array(), self::notices( $editor ), 'Only settings managers hear about accounts.' );

		// Every settings manager on the site is emailed, so look only at this test's administrator.
		$user = get_userdata( $this->admin );
		$this->assertNotFalse( $user );
		$mine = array();
		foreach ( self::mails() as $mail ) {
			if ( $mail['to'] === $user->user_email ) {
				$mine[] = $mail;
			}
			$this->assertStringNotContainsString( self::TOKEN, $mail['body'] );
		}
		$this->assertCount( 1, $mine );
		$this->assertStringContainsString( 'must be reconnected', $mine[0]['body'] );
	}

	/**
	 * Rule: only rejected credentials change an account's status. A platform that is down leaves the account usable and records the error, scrubbed.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_an_unreachable_platform_does_not_disable_the_account(): void {
		$id = $this->discord();
		$this->http->answer( 503, array( 'message' => 'Down for ' . self::TOKEN ) );

		Plugin::instance()->monitor()->check( $id );

		$account = $this->read( $id );
		$this->assertSame( Account::ACTIVE, $account->status );
		$this->assertFalse( $account->health['ok'] ?? null );
		$this->assertIsString( $account->health['error'] ?? null );
		$this->assertStringNotContainsString( self::TOKEN, (string) wp_json_encode( $account->health ) );
		$this->assertSame( array(), self::notices( $this->admin ) );
	}

	/**
	 * Rule: an account that needed reconnecting becomes active again when a check finds its credentials accepted.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_an_account_recovers_when_its_credentials_work_again(): void {
		$id = $this->discord();
		Plugin::instance()->monitor()->needs_reconnect( $id, 'Refused.' );
		$this->assertSame( Account::NEEDS_RECONNECT, $this->read( $id )->status );
		$this->http->answer( 200, array( 'id' => '1234567890' ) );

		Plugin::instance()->monitor()->check( $id );

		$this->assertSame( Account::ACTIVE, $this->read( $id )->status );
		$this->assertContains(
			array(
				'event'  => 'account.recovered',
				'result' => 'ok',
			),
			$this->audit_events()
		);
	}

	/**
	 * Rule (2.0.0): a Discord account that was connected with a webhook stops working. The daily check marks it as needing reconnection without calling Discord with its webhook token, and tells managers once to reconnect it with a bot.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_an_account_still_on_a_webhook_is_flagged_for_reconnection(): void {
		$id = $this->discord( null, false );

		Plugin::instance()->monitor()->run();
		Plugin::instance()->monitor()->run();

		$account = $this->read( $id );
		$this->assertSame( Account::NEEDS_RECONNECT, $account->status );
		$this->assertStringContainsString( 'connected with a webhook', Data::str( $account->health, 'error' ) );
		$this->assertSame( array(), $this->http->requests );
		$this->assertCount( 1, self::notices( $this->admin ) );
		$this->assertStringContainsString( 'Reconnect it with a bot token', self::notices( $this->admin )[0] );
	}

	/**
	 * Rule: a disconnected account is never checked, and never comes back by itself.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_a_disconnected_account_is_left_alone(): void {
		$id = $this->discord();
		Plugin::instance()->accounts()->disconnect( $id );

		Plugin::instance()->monitor()->run();
		Plugin::instance()->monitor()->needs_reconnect( $id, 'Refused.' );

		$this->assertSame( Account::DISCONNECTED, $this->read( $id )->status );
		$this->assertSame( array(), $this->http->requests );
	}

	/**
	 * Rule (fourth review): a disconnect that lands while an account is being checked stands. A check that passes does not make the account active again or record a recovery, and a refusal tells nobody.
	 *
	 * The platform is asked between reading the account and writing what the
	 * check learned. Until the fourth review a passing check wrote the
	 * account back as active.
	 *
	 * @since 2.4.0
	 *
	 * @return void
	 */
	public function test_a_check_under_way_never_brings_a_disconnected_account_back(): void {
		$accounts = Plugin::instance()->accounts();
		$id       = $this->discord();
		Plugin::instance()->monitor()->needs_reconnect( $id, 'Refused.' );
		$this->http->meanwhile( static fn () => $accounts->disconnect( $id ) )->answer( 200, array( 'id' => '1234567890' ) );

		Plugin::instance()->monitor()->check( $id );

		$this->assertSame( Account::DISCONNECTED, $this->read( $id )->status );
		$this->assertNotContains(
			array(
				'event'  => 'account.recovered',
				'result' => 'ok',
			),
			$this->audit_events()
		);

		// Another request disconnects it while this one still holds it as active, as two people on two screens can.
		$other = $accounts->connect( 'mock', 'checked', 'Page', 'Page', new Secret( '{}' ), null, $this->admin );
		$this->assertTrue( $this->read( $other )->is_active() );
		$wpdb = Schema::db();
		$wpdb->update( Schema::accounts(), array( 'status' => Account::DISCONNECTED ), array( 'id' => $other ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- stands for the other request's write, past this request's cache.
		$told = did_action( 'socdis_account_needs_reconnect' );

		Plugin::instance()->monitor()->needs_reconnect( $other, 'Refused.' );

		$this->assertSame( Account::DISCONNECTED, $this->read( $other )->status );
		$this->assertSame( $told, did_action( 'socdis_account_needs_reconnect' ), 'Nobody is told that a disconnected account needs reconnecting.' );
	}

	/**
	 * Rule (fourth review): only a reconnect brings back a disconnected account or its credentials. A status change or a token the platform renewed while the disconnect landed stores nothing; for a connected account both still do.
	 *
	 * @since 2.4.0
	 *
	 * @return void
	 */
	public function test_a_disconnected_account_keeps_no_renewed_token(): void {
		$accounts = Plugin::instance()->accounts();
		$id       = $this->discord();
		$open     = $accounts->connection( $id );
		$this->assertNotNull( $open );

		$open->update( array( 'token' => 'renewed-token-that-is-secret-0001' ), time() + HOUR_IN_SECONDS );
		$this->assertArrayHasKey( $id, $accounts->stored_credentials() );
		$this->assertEqualsWithDelta( time() + HOUR_IN_SECONDS, $this->read( $id )->token_expires_at, 5, 'A connected account keeps a renewed token and its expiry.' );
		$open->update( array( 'token' => 'renewed-token-that-is-secret-0002' ) );
		$this->assertNull( $this->read( $id )->token_expires_at, 'A token without a stated expiry has none.' );
		$this->assertSame( 'renewed-token-that-is-secret-0002', $accounts->connection( $id )?->credential( 'token' ) );

		$accounts->disconnect( $id );
		$open->update( array( 'token' => 'renewed-token-that-is-secret-0003' ), time() + HOUR_IN_SECONDS );
		$open->update( array( 'token' => 'renewed-token-that-is-secret-0004' ) );
		$accounts->set_status( $id, Account::ACTIVE );
		$accounts->set_status( $id, Account::NEEDS_RECONNECT );

		$account = $this->read( $id );
		$this->assertSame( Account::DISCONNECTED, $account->status );
		$this->assertNull( $account->token_expires_at );
		$this->assertArrayNotHasKey( $id, $accounts->stored_credentials() );
		$this->assertNull( $accounts->connection( $id ) );
	}

	/**
	 * Rule: managers are warned 14, 7 and 1 days before a known token expiry, once at each step.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_expiry_is_warned_of_at_14_7_and_1_days_once_each(): void {
		$id      = Plugin::instance()->accounts()->connect( 'mock', 'expiring', 'Insta', 'Insta', new Secret( '{}' ), time() + 20 * DAY_IN_SECONDS, $this->admin );
		$monitor = Plugin::instance()->monitor();

		$monitor->run();
		$this->assertSame( array(), self::notices( $this->admin ), 'Twenty days out is too early.' );

		foreach ( array( 13, 13, 6, 1 ) as $days ) {
			Plugin::instance()->accounts()->save_credentials( $id, new Secret( '{}' ), time() + $days * DAY_IN_SECONDS - 60 );
			$monitor->run();
		}
		$notices = self::notices( $this->admin );
		$this->assertCount( 3, $notices, 'The second run at 13 days did not warn again.' );
		$this->assertMatchesRegularExpression( '/13 days.*\n.*6 days.*\n.*1 day\./', implode( "\n", $notices ), 'One warning per step, in order.' );

		// A renewed token resets the steps.
		Plugin::instance()->accounts()->save_credentials( $id, new Secret( '{}' ), time() + 60 * DAY_IN_SECONDS );
		$monitor->run();
		$this->assertSame( 0, $this->read( $id )->health['expiry_warned'] ?? null );
	}

	/**
	 * Rule: a check stores the platform's quota figures, and the accounts route shows them to anyone who posts there; the error and expiry go to managers only.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_quota_is_stored_and_shown(): void {
		$id     = $this->account();
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->grant( $id, 'user', (string) $editor, 'create' );

		$response = $this->rest( $this->admin, 'POST', '/accounts/' . $id . '/check' );
		$this->assertSame( 200, $response->get_status() );
		$body = self::body( $response );
		$this->assertSame(
			array(
				'posts_used'    => 0,
				'posts_total'   => 50,
				'deletes_used'  => 0,
				'deletes_total' => 10,
			),
			$body['quota'] ?? null
		);
		$this->assertTrue( Data::arr( $body, 'health' )['ok'] ?? null, 'The check was recorded.' );
		$this->assertNull( Data::arr( $body, 'health' )['error'] ?? null );
		$this->assertArrayHasKey( 'token_expires_at', $body );

		$seen = self::rows( self::body( $this->rest( $editor, 'GET', '/accounts' ) ) )[0] ?? array();
		$this->assertSame( 50, Data::int( $seen, 'quota', 'posts_total' ) );
		$this->assertArrayNotHasKey( 'health', $seen );
		$this->assertArrayNotHasKey( 'token_expires_at', $seen );

		// The permissions screen reads its accounts from the matrix route, so the same figures are there.
		$matrix = self::rows( self::body( $this->rest( $this->admin, 'GET', '/grants' ) )['accounts'] ?? null )[0] ?? array();
		$this->assertTrue( Data::arr( $matrix, 'health' )['ok'] ?? null );
		$this->assertSame( 10, Data::int( $matrix, 'quota', 'deletes_total' ) );
		$this->assertArrayHasKey( 'token_expires_at', $matrix );
	}
}
