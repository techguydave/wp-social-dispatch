<?php
/**
 * Security tests for connecting accounts.
 *
 * @package SocialDispatch\Tests
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Security;

use SocialDispatch\Accounts\Account;
use SocialDispatch\Accounts\ConnectService;
use SocialDispatch\Adapters\AppCredentials;
use SocialDispatch\Adapters\ConnectException;
use SocialDispatch\Adapters\Data;
use SocialDispatch\Adapters\Discord\DiscordAdapter;
use SocialDispatch\Adapters\Mock\MockAdapter;
use SocialDispatch\Crypto\Secret;
use SocialDispatch\Database\Schema;
use SocialDispatch\Plugin;
use SocialDispatch\Support\RateLimiter;
use SocialDispatch\Tests\Integration\Adapters\FakeOAuthAdapter;
use SocialDispatch\Tests\Integration\Adapters\FakeRequester;
use SocialDispatch\Tests\Integration\IntegrationTestCase;

/**
 * Protects threats 10 (OAuth callback), 15 (secrets in responses) and 18 (flooding), and section 9's connect routes.
 *
 * @since 0.2.0
 * @group security
 * @covers \SocialDispatch\Accounts\ConnectService
 * @covers \SocialDispatch\Rest\ConnectController
 * @covers \SocialDispatch\Adapters\AppCredentials
 * @covers \SocialDispatch\Admin\OAuthCallback
 */
final class ConnectTest extends IntegrationTestCase {

	/**
	 * A made-up bot token shaped like Discord's: three runs of URL-safe characters with dots between.
	 *
	 * Built from repeated letters so the secret scan does not take it for a real one.
	 *
	 * @since 0.2.0
	 * @since 2.0.0 A bot's token; it was a webhook's before.
	 *
	 * @return string The token.
	 */
	private static function token(): string {
		return str_repeat( 'a', 24 ) . '.' . str_repeat( 'B', 6 ) . '.' . str_repeat( 'c', 36 );
	}

	/**
	 * The scripted transport the Discord adapter uses in these tests.
	 *
	 * @since 0.2.0
	 * @var FakeRequester
	 */
	private static FakeRequester $http;

	/**
	 * An administrator.
	 *
	 * @since 0.2.0
	 * @var int
	 */
	private int $admin = 0;

	/**
	 * Registers test adapters and serves admin URLs over HTTPS.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		self::$http = new FakeRequester();
		add_filter( 'socdis_register_adapters', array( self::class, 'adapters' ) );
		add_filter( 'admin_url', array( self::class, 'https' ) );
		Plugin::instance()->registry()->flush();
		$this->admin                 = self::factory()->user->create( array( 'role' => 'administrator' ) );
		FakeOAuthAdapter::$completed = null;
	}

	/**
	 * Removes the test adapters.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function tear_down(): void {
		remove_filter( 'socdis_register_adapters', array( self::class, 'adapters' ) );
		remove_filter( 'admin_url', array( self::class, 'https' ) );
		Plugin::instance()->registry()->flush();
		Plugin::instance()->app_credentials()->forget( 'fakeapp' );
		delete_transient( 'socdis_rl_' . RateLimiter::CONNECT . '_' . $this->admin );
		parent::tear_down();
	}

	/**
	 * Swaps in a Discord adapter with a scripted transport, a fake OAuth platform and the mock platform.
	 *
	 * @since 0.2.0
	 *
	 * @param array<string, mixed> $adapters The adapters.
	 * @return array<string, mixed> The test set.
	 */
	public static function adapters( array $adapters ): array {
		$adapters['discord']   = static fn (): DiscordAdapter => new DiscordAdapter( self::$http );
		$adapters['fakeoauth'] = FakeOAuthAdapter::class;
		$adapters['mock']      = MockAdapter::class;
		return $adapters;
	}

	/**
	 * Makes admin URLs HTTPS, as on a real site.
	 *
	 * @since 0.2.0
	 *
	 * @param string $url A URL.
	 * @return string The URL over HTTPS.
	 */
	public static function https( string $url ): string {
		return (string) preg_replace( '#^http://#', 'https://', $url );
	}

	/**
	 * Reads the query arguments of a URL.
	 *
	 * @since 0.2.0
	 *
	 * @param string $url A URL.
	 * @return array<string, string> Its arguments.
	 */
	private static function query( string $url ): array {
		$out = array();
		wp_parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $parsed );
		foreach ( $parsed as $name => $value ) {
			if ( is_string( $value ) ) {
				$out[ (string) $name ] = $value;
			}
		}
		return $out;
	}

	/**
	 * Starts an OAuth flow as the administrator and returns the state sent to the platform.
	 *
	 * @since 0.2.0
	 *
	 * @return array{state: string, nonce: string, challenge: string, redirect_uri: string} What the platform was sent.
	 */
	private function start_oauth(): array {
		wp_set_current_user( $this->admin );
		$started = Plugin::instance()->connect_service()->start( 'fakeoauth', $this->admin, array() );
		$this->assertSame( array(), $started['accounts'] );
		$query = self::query( $started['redirect'] );
		$parts = explode( '.', $query['state'] ?? '', 2 );
		$this->assertCount( 2, $parts );
		return array(
			'state'        => $parts[0],
			'nonce'        => $parts[1],
			'challenge'    => $query['code_challenge'] ?? '',
			'redirect_uri' => $query['redirect_uri'] ?? '',
		);
	}

	/**
	 * Threat 15: connecting Discord through REST stores the token encrypted and returns no secret; the platform list shows no secret either.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_connecting_through_rest_never_returns_the_credential(): void {
		$wpdb = Schema::db();
		self::$http
			->answer(
				200,
				array(
					'id'       => '123456789012345678',
					'type'     => 0,
					'name'     => 'news',
					'guild_id' => '222222222222222222',
				)
			)
			->answer( 200, array( 'name' => 'Wheelers' ) );
		$response = $this->rest(
			$this->admin,
			'POST',
			'/accounts/connect',
			array(
				'platform' => 'discord',
				'fields'   => array(
					'bot_token'  => self::token(),
					'channel_id' => '123456789012345678',
				),
			)
		);
		$this->assertSame( 200, $response->get_status() );
		$body = self::body( $response );
		$this->assertSame( '', $body['redirect'] );
		$account = self::rows( $body['accounts'] )[0];
		$this->assertSame( 'discord', $account['platform'] );
		$this->assertSame( '#news in Wheelers', $account['label'] );
		$this->assertSame( array( 'id', 'platform', 'label', 'remote_name', 'status' ), array_keys( $account ) );

		$stored = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT credentials FROM %i WHERE platform = %s', Schema::accounts(), 'discord' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test read.
		$this->assertStringStartsWith( 'sd1:', $stored );

		Plugin::instance()->app_credentials()->save( 'fakeapp', '1234567890', new Secret( 'app-secret-value-123456' ) );
		$platforms = $this->rest( $this->admin, 'GET', '/platforms' );
		$audit     = $wpdb->get_col( $wpdb->prepare( 'SELECT context FROM %i', Schema::audit_log() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test read.
		$haystack  = wp_json_encode( array( $body, self::body( $platforms ), $stored, $audit, get_option( AppCredentials::option( 'fakeapp' ) ) ) );
		$this->assertIsString( $haystack );
		$this->assertStringNotContainsString( self::token(), $haystack );
		$this->assertStringNotContainsString( 'app-secret-value-123456', $haystack );
		$this->assertStringContainsString( '1234567890', $haystack, 'The app ID is not a secret and is shown.' );
	}

	/**
	 * Threat 15 and backlog B1: the Discord server and channel lists are read only for someone who manages settings, through a POST that stores nothing and never returns the token, and only for a field that has a list.
	 *
	 * @since 2.4.0
	 *
	 * @return void
	 */
	public function test_listing_channels_returns_names_and_never_the_token(): void {
		$wpdb = Schema::db();
		self::$http
			->answer(
				200,
				array(
					array(
						'id'   => '222222222222222222',
						'name' => 'Wheelers',
					),
				)
			)
			->answer( 200, array( 'id' => '111111111111111111' ) )
			->answer(
				200,
				array(
					array(
						'id'          => '222222222222222222',
						'permissions' => '3072',
					),
				)
			)
			->answer( 200, array( 'roles' => array() ) )
			->answer(
				200,
				array(
					array(
						'id'       => '123456789012345678',
						'name'     => 'news',
						'type'     => 0,
						'position' => 0,
					),
				)
			)
			->answer( 200, array( 'threads' => array() ) );
		$params = array(
			'platform' => 'discord',
			'field'    => 'guild_id',
			'fields'   => array( 'bot_token' => self::token() ),
		);
		$author = self::factory()->user->create( array( 'role' => 'author' ) );

		$this->assertSame( 403, $this->rest( $author, 'POST', '/accounts/connect/choices', $params )->get_status() );
		$this->assertSame( array(), self::$http->requests, 'Nothing is asked of Discord for someone who may not connect accounts.' );

		$response = $this->rest( $this->admin, 'POST', '/accounts/connect/choices', $params );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			array(
				'choices' => array(
					array(
						'value' => '222222222222222222',
						'label' => 'Wheelers',
						'group' => '',
					),
				),
				'more'    => false,
			),
			$response->get_data()
		);

		$params   = array(
			'field'  => 'channel_id',
			'fields' => array(
				'bot_token' => self::token(),
				'guild_id'  => '222222222222222222',
			),
		) + $params;
		$response = $this->rest( $this->admin, 'POST', '/accounts/connect/choices', $params );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			array(
				'choices' => array(
					array(
						'value' => '123456789012345678',
						'label' => '#news',
						'group' => '',
					),
				),
				'more'    => false,
			),
			$response->get_data()
		);
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', Schema::accounts() ) ), 'Listing connects nothing.' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test read.
		$audit = wp_json_encode( $wpdb->get_col( $wpdb->prepare( 'SELECT context FROM %i', Schema::audit_log() ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test read.
		$this->assertIsString( $audit );
		$this->assertStringNotContainsString( self::token(), $audit );

		$this->assertSame( 422, $this->rest( $this->admin, 'POST', '/accounts/connect/choices', array( 'field' => 'bot_token' ) + $params )->get_status(), 'A field without a list.' );
		$this->assertSame( 422, $this->rest( $this->admin, 'POST', '/accounts/connect/choices', array( 'platform' => 'mock' ) + $params )->get_status(), 'A platform without lists.' );
		$this->assertSame( 422, $this->rest( $this->admin, 'POST', '/accounts/connect/choices', array( 'platform' => 'nowhere' ) + $params )->get_status(), 'A platform that does not exist.' );
	}

	/**
	 * Dave's ask 2026-12-18: a Discord account changes channel without being reconnected, but never server; the server is shown read-only to settings managers; only they may list or move, the token never comes back, and a reconnect keeps the server too.
	 *
	 * @since 2.4.0
	 *
	 * @return void
	 */
	public function test_an_account_changes_channel_but_never_server(): void {
		$wpdb      = Schema::db();
		$channel   = static fn ( string $id, string $server ): array => array(
			'id'       => $id,
			'type'     => 0,
			'name'     => 'channel-' . substr( $id, 0, 1 ),
			'guild_id' => $server,
		);
		self::$http->answer( 200, $channel( '111111111111111111', '222222222222222222' ) )->answer( 200, array( 'name' => 'Wheelers' ) );
		$connected = $this->rest(
			$this->admin,
			'POST',
			'/accounts/connect',
			array(
				'platform' => 'discord',
				'fields'   => array(
					'bot_token'  => self::token(),
					'guild_id'   => '222222222222222222',
					'channel_id' => '111111111111111111',
				),
			)
		);
		$id        = self::rows( self::body( $connected )['accounts'] )[0]['id'];
		$this->assertIsInt( $id );
		$place = array(
			'label'   => 'Server',
			'id'      => '222222222222222222',
			'name'    => 'Wheelers',
			'moves'   => 'Channel',
			'setting' => 'guild_id',
		);
		$this->assertSame( $place, self::rows( self::body( $this->rest( $this->admin, 'GET', '/accounts' ) ) )[0]['place'] ?? null, 'Settings managers see the server.' );
		$this->assertSame( $place, self::rows( self::body( $this->rest( $this->admin, 'GET', '/grants' ) )['accounts'] )[0]['place'] ?? null, 'The Settings screen reads accounts from the grants route.' );
		$fixed = array();
		foreach ( self::rows( self::body( $this->rest( $this->admin, 'GET', '/platforms' ) ) ) as $row ) {
			$fixed[ Data::str( $row, 'slug' ) ] = $row['fixed'] ?? null;
		}
		$this->assertSame( 'guild_id', $fixed['discord'], 'The reconnect form keeps the server as it is.' );
		$this->assertSame( '', $fixed['mock'] );
		self::$http->requests = array();

		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->assertSame( 403, $this->rest( $author, 'GET', "/accounts/{$id}/places" )->get_status() );
		$this->assertSame( 403, $this->rest( $author, 'POST', "/accounts/{$id}/move", array( 'remote_id' => '666666666666666666' ) )->get_status() );
		$this->assertSame( 403, $this->rest( $this->admin, 'GET', '/accounts/987654/places' )->get_status(), 'An account that does not exist gets the uniform denial.' );
		$this->assertSame( array(), self::$http->requests, 'Nothing is asked of Discord for someone who may not manage accounts.' );

		self::$http
			->answer( 200, array( 'id' => '999000999000999000' ) )
			->answer(
				200,
				array(
					array(
						'id'          => '222222222222222222',
						'permissions' => '3072',
					),
				)
			)
			->answer( 200, array( 'roles' => array() ) )
			->answer(
				200,
				array(
					array(
						'id'       => '666666666666666666',
						'name'     => 'events',
						'type'     => 0,
						'position' => 0,
					),
				)
			)
			->answer( 200, array( 'threads' => array() ) )
			->answer( 200, array( 'name' => 'Wheelers Club' ) );
		$listed = $this->rest( $this->admin, 'GET', "/accounts/{$id}/places" );
		$this->assertSame( 200, $listed->get_status() );
		$this->assertSame(
			array(
				'choices' => array(
					array(
						'value' => '666666666666666666',
						'label' => '#events',
						'group' => '',
					),
				),
				'more'    => false,
				'name'    => 'Wheelers Club',
			),
			$listed->get_data()
		);
		$account = Plugin::instance()->accounts()->find( $id );
		$this->assertSame( 'Wheelers Club', $account?->settings['guild_name'] ?? null, 'A renamed server is shown by its new name.' );

		self::$http->answer( 200, $channel( '666666666666666666', '222222222222222222' ) )->answer( 200, array( 'name' => 'Wheelers Club' ) );
		$moved = $this->rest( $this->admin, 'POST', "/accounts/{$id}/move", array( 'remote_id' => '666666666666666666' ) );
		$this->assertSame( 200, $moved->get_status() );
		$body = self::body( $moved );
		$this->assertSame( $id, $body['id'] );
		$this->assertSame( '#channel-6 in Wheelers Club', $body['label'], 'A label that was the channel\'s name follows the channel.' );
		$account = Plugin::instance()->accounts()->find( $id );
		$this->assertSame( '666666666666666666', $account?->remote_id );
		$this->assertSame( '222222222222222222', $account?->settings['guild_id'] ?? null );
		$this->assertContains(
			array(
				'event'  => 'account.move',
				'result' => 'ok',
			),
			$this->audit_events()
		);

		self::$http->requests = array();
		$this->assertSame( 422, $this->rest( $this->admin, 'POST', "/accounts/{$id}/move", array( 'remote_id' => '../users/@me' ) )->get_status() );
		$this->assertSame( array(), self::$http->requests, 'An ID of the wrong shape is refused before anything is requested.' );

		self::$http->answer( 200, $channel( '777777777777777777', '999999999999999999' ) );
		$elsewhere = $this->rest( $this->admin, 'POST', "/accounts/{$id}/move", array( 'remote_id' => '777777777777777777' ) );
		$this->assertSame( 422, $elsewhere->get_status() );
		$this->assertStringContainsString( 'another server', Data::str( self::body( $elsewhere ), 'message' ) );

		$reconnect = function ( array $fields ) use ( $id ) {
			return $this->rest(
				$this->admin,
				'POST',
				'/accounts/connect',
				array(
					'platform'   => 'discord',
					'account_id' => $id,
					'fields'     => $fields + array(
						'bot_token'  => self::token(),
						'channel_id' => '777777777777777777',
					),
				)
			);
		};
		self::$http->answer( 200, $channel( '777777777777777777', '999999999999999999' ) )->answer( 200, array( 'name' => 'Elsewhere' ) );
		$this->assertSame( 422, $reconnect( array() )->get_status(), 'A reconnect cannot take the account to another server.' );
		self::$http->answer( 200, $channel( '777777777777777777', '999999999999999999' ) )->answer( 200, array( 'name' => 'Elsewhere' ) );
		$this->assertSame( 422, $reconnect( array( 'guild_id' => '999999999999999999' ) )->get_status(), 'Not even when that server is the one picked.' );
		$account = Plugin::instance()->accounts()->find( $id );
		$this->assertSame( '666666666666666666', $account?->remote_id );

		$this->assertSame( 422, $this->rest( $this->admin, 'GET', '/accounts/' . $this->account() . '/places' )->get_status(), 'Accounts of a platform without places do not move.' );

		$haystack = wp_json_encode( array( $listed->get_data(), $body, $wpdb->get_col( $wpdb->prepare( 'SELECT context FROM %i', Schema::audit_log() ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test read.
		$this->assertIsString( $haystack );
		$this->assertStringNotContainsString( self::token(), $haystack );
	}

	/**
	 * Rule (fourth review): a disconnect, or a refused token, that lands while an account is being moved stands. The account stays as it is then, where it was, and keeps no credentials once disconnected.
	 *
	 * Discord is asked about the new channel before anything is written. Until
	 * the fourth review the move then wrote the account back as active, with
	 * the token it had read before the disconnect.
	 *
	 * @since 2.4.0
	 *
	 * @return void
	 */
	public function test_a_move_never_undoes_a_disconnect(): void {
		$accounts = Plugin::instance()->accounts();
		$cases    = array(
			'disconnected'      => array( '111111111111111111', Account::DISCONNECTED, static fn ( int $id ) => $accounts->disconnect( $id ) ),
			'refused meanwhile' => array( '333333333333333333', Account::NEEDS_RECONNECT, static fn ( int $id ) => $accounts->set_status( $id, Account::NEEDS_RECONNECT ) ),
		);
		foreach ( $cases as $case => list( $remote_id, $status, $meanwhile ) ) {
			$json = wp_json_encode( array( 'token' => self::token() ) );
			$id   = $accounts->connect(
				DiscordAdapter::SLUG,
				$remote_id,
				'#general in Wheelers',
				'#general in Wheelers',
				new Secret( false === $json ? '{}' : $json ),
				null,
				$this->admin,
				array(
					'kind'       => 'bot',
					'guild_id'   => '222222222222222222',
					'guild_name' => 'Wheelers',
				)
			);
			self::$http
				->meanwhile( static fn () => $meanwhile( $id ) )
				->answer(
					200,
					array(
						'id'       => '666666666666666666',
						'type'     => 0,
						'name'     => 'events',
						'guild_id' => '222222222222222222',
					)
				)
				->answer( 200, array( 'name' => 'Wheelers' ) );

			$moved = $this->rest( $this->admin, 'POST', "/accounts/{$id}/move", array( 'remote_id' => '666666666666666666' ) );

			$this->assertSame( 422, $moved->get_status(), $case );
			$this->assertStringContainsString( 'while it was being moved', Data::str( self::body( $moved ), 'message' ), $case );
			$now = $accounts->find( $id );
			$this->assertNotNull( $now );
			$this->assertSame( $status, $now->status, $case );
			$this->assertSame( $remote_id, $now->remote_id, $case . ': it stays where it was.' );
			$this->assertSame( '#general in Wheelers', $now->label, $case );
			$this->assertSame( Account::DISCONNECTED === $status, ! array_key_exists( $id, $accounts->stored_credentials() ), $case . ': a disconnected account keeps no credentials.' );
			$this->assertNotContains(
				array(
					'event'  => 'account.move',
					'result' => 'ok',
				),
				$this->audit_events(),
				$case
			);
		}
	}

	/**
	 * Section 9: the platform list says how each platform connects, and for OAuth the exact callback URL to register.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_the_platform_list_describes_each_platform(): void {
		$platforms = array();
		foreach ( self::rows( self::body( $this->rest( $this->admin, 'GET', '/platforms' ) ) ) as $row ) {
			$platforms[ Data::str( $row, 'slug' ) ] = $row;
		}
		$this->assertSame( 'form', $platforms['discord']['auth'] );
		$this->assertNull( $platforms['discord']['app'] );
		$this->assertSame( array( 'bot_token', 'guild_id', 'channel_id' ), array_column( self::rows( $platforms['discord']['fields'] ), 'name' ) );
		$this->assertSame( 'password', self::rows( $platforms['discord']['fields'] )[0]['type'] );
		$this->assertSame( 2000, self::body_of( $platforms['discord']['capabilities'] )['text_limit'] );
		$this->assertSame( 'oauth2', $platforms['fakeoauth']['auth'] );
		$this->assertSame(
			array(
				'key'        => 'fakeapp',
				'app_id'     => '',
				'configured' => false,
				// No extra setting: only Instagram's app has one.
				'config'     => null,
			),
			$platforms['fakeoauth']['app']
		);
		$this->assertSame( admin_url( 'admin-post.php' ) . '?action=socdis_oauth_callback&platform=fakeoauth', $platforms['fakeoauth']['redirect_uri'] );
		$this->assertStringStartsWith( 'https://', (string) $platforms['fakeoauth']['redirect_uri'] );
	}

	/**
	 * Reads an array field.
	 *
	 * @since 0.2.0
	 *
	 * @param mixed $value The field.
	 * @return array<mixed> It, or an empty array.
	 */
	private static function body_of( $value ): array {
		return is_array( $value ) ? $value : array();
	}

	/**
	 * App credentials: saved only for a known app and in a plausible shape, readable again by the plugin, and never by a user without the settings capability.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_app_credentials_are_validated_and_stored_encrypted(): void {
		$good   = array(
			'app'        => 'fakeapp',
			'app_id'     => '1234567890',
			// Made up, and built at run time so secret scanners do not mistake it for a real one.
			'app_secret' => str_repeat( 'ab12', 8 ),
		);
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->assertSame( 403, $this->rest( $editor, 'POST', '/platforms/app', $good )->get_status() );
		$this->assertSame( 400, $this->rest( $this->admin, 'POST', '/platforms/app', array( 'app' => 'unknown' ) + $good )->get_status() );
		$this->assertSame( 400, $this->rest( $this->admin, 'POST', '/platforms/app', array( 'app_id' => '<script>' ) + $good )->get_status() );
		$this->assertSame( 400, $this->rest( $this->admin, 'POST', '/platforms/app', array( 'app_secret' => 'short' ) + $good )->get_status() );
		$this->assertFalse( Plugin::instance()->app_credentials()->has( 'fakeapp' ) );

		$saved = $this->rest( $this->admin, 'POST', '/platforms/app', array( 'app_config' => '<script>' ) + $good );
		$this->assertSame( 200, $saved->get_status() );
		$this->assertSame(
			array(
				'key'        => 'fakeapp',
				'app_id'     => '1234567890',
				'configured' => true,
				// An app with no extra setting stores none, whatever is sent.
				'app_config' => '',
			),
			self::body( $saved )
		);
		$apps = Plugin::instance()->app_credentials();
		$this->assertTrue( $apps->has( 'fakeapp' ) );
		$this->assertSame( '1234567890', $apps->id( 'fakeapp' ) );
		$this->assertSame( $good['app_secret'], $apps->secret( 'fakeapp' )->reveal() );
		$this->assertSame( '', $apps->config( 'fakeapp' ) );
		$stored = get_option( AppCredentials::option( 'fakeapp' ) );
		$this->assertIsString( $stored );
		$this->assertStringStartsWith( 'sd1:', $stored );

		// A ciphertext copied to another option does not decrypt there (section 7: bound to its location).
		update_option( AppCredentials::option( 'other' ), $stored, false );
		$this->assertFalse( $apps->has( 'other' ) );
		$apps->forget( 'other' );
	}

	/**
	 * Rule: Instagram's callback address has one parameter, because Meta's unified login cuts a redirect address at its first "&" and then refuses it as not registered; the other platforms keep the address sites have already registered.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_instagram_has_a_callback_address_without_an_ampersand(): void {
		$this->assertSame( admin_url( 'admin-post.php' ) . '?action=socdis_oauth_callback_instagram', ConnectService::redirect_uri( 'instagram' ) );
		$this->assertStringNotContainsString( '&', ConnectService::redirect_uri( 'instagram' ) );
		$this->assertSame( admin_url( 'admin-post.php' ) . '?action=socdis_oauth_callback&platform=facebook', ConnectService::redirect_uri( 'facebook' ) );

		$this->assertSame( 'instagram', ConnectService::callback_platform( 'socdis_oauth_callback_instagram', '' ) );
		// The action decides: a platform parameter added to Instagram's address changes nothing.
		$this->assertSame( 'instagram', ConnectService::callback_platform( 'socdis_oauth_callback_instagram', 'facebook' ) );
		$this->assertSame( 'facebook', ConnectService::callback_platform( 'socdis_oauth_callback', 'facebook' ) );
		$this->assertSame( '', ConnectService::callback_platform( 'socdis_oauth_callback', 'instagram' ), 'Instagram is not accepted on the shared address.' );
		$this->assertSame( '', ConnectService::callback_platform( 'socdis_oauth_callback_facebook', 'facebook' ) );

		foreach ( ConnectService::callback_actions() as $action ) {
			$this->assertNotFalse( has_action( 'admin_post_' . $action ), $action );
		}
		$this->assertContains( 'socdis_oauth_callback_instagram', ConnectService::callback_actions() );
	}

	/**
	 * Threat 10: the OAuth flow sends a PKCE challenge and the fixed HTTPS redirect URI, stores only a hash of the state, and completes once.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_an_oauth_flow_completes_once(): void {
		$sent = $this->start_oauth();
		$this->assertMatchesRegularExpression( '/\A[0-9a-f]{64}\z/', $sent['state'] );
		$this->assertSame( ConnectService::redirect_uri( 'fakeoauth' ), $sent['redirect_uri'] );
		$this->assertSame( 1, wp_verify_nonce( $sent['nonce'], 'socdis_oauth_callback_fakeoauth' ) );
		$record = get_transient( 'socdis_oauth_' . $this->admin );
		$this->assertIsArray( $record );
		$this->assertStringNotContainsString( $sent['state'], (string) wp_json_encode( $record ), 'Only the hash of the state is stored.' );

		$service = Plugin::instance()->connect_service();
		$ids     = $service->finish( 'fakeoauth', $this->admin, $sent['state'], 'good' );
		$this->assertCount( 2, $ids );
		$request = FakeOAuthAdapter::$completed;
		$this->assertNotNull( $request );
		$this->assertSame( $sent['challenge'], $request->challenge(), 'The verifier handed to the exchange matches the challenge sent.' );
		$this->assertSame( $sent['redirect_uri'], $request->redirect_uri );

		$first = Plugin::instance()->accounts()->find( $ids[0] );
		$this->assertNotNull( $first );
		$this->assertSame( 'First Page', $first->label, 'Markup in a platform-supplied name is stripped (threat 11).' );
		$this->assertSame( Account::ACTIVE, $first->status );
		$this->assertNotNull( $first->token_expires_at );

		try {
			$service->finish( 'fakeoauth', $this->admin, $sent['state'], 'good' );
			$this->fail( 'A replayed callback was accepted.' );
		} catch ( ConnectException $e ) {
			$this->assertStringContainsString( 'expired', $e->getMessage() );
		}
	}

	/**
	 * Threat 10: a callback with the wrong state, for another user, for another platform, or with no code is refused, and each attempt burns the stored state.
	 *
	 * @since 0.2.0
	 *
	 * @dataProvider forged_callbacks
	 *
	 * @param string $what What is wrong with the callback.
	 * @return void
	 */
	public function test_a_forged_callback_is_refused( string $what ): void {
		$sent    = $this->start_oauth();
		$other   = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$service = Plugin::instance()->connect_service();
		try {
			match ( $what ) {
				'wrong state'    => $service->finish( 'fakeoauth', $this->admin, str_repeat( 'a', 64 ), 'good' ),
				'empty state'    => $service->finish( 'fakeoauth', $this->admin, '', 'good' ),
				'other user'     => $service->finish( 'fakeoauth', $other, $sent['state'], 'good' ),
				'other platform' => $service->finish( 'discord', $this->admin, $sent['state'], 'good' ),
				default          => $service->finish( 'fakeoauth', $this->admin, $sent['state'], '' ),
			};
			$this->fail( "Accepted: $what" );
		} catch ( ConnectException $e ) {
			$this->assertStringContainsString( 'expired', $e->getMessage() );
		}
		$this->assertNull( FakeOAuthAdapter::$completed, 'The code is never sent to the platform.' );
		$this->assertSame( array(), Plugin::instance()->accounts()->all() );
		if ( 'other user' !== $what ) {
			$this->assertFalse( get_transient( 'socdis_oauth_' . $this->admin ), 'A failed attempt uses up the state.' );
		}
	}

	/**
	 * Ways to forge a callback.
	 *
	 * @since 0.2.0
	 *
	 * @return array<string, array{string}> Cases.
	 */
	public static function forged_callbacks(): array {
		return array(
			'wrong state'    => array( 'wrong state' ),
			'empty state'    => array( 'empty state' ),
			'other user'     => array( 'other user' ),
			'other platform' => array( 'other platform' ),
			'no code'        => array( 'no code' ),
		);
	}

	/**
	 * Section 9: OAuth needs HTTPS; a site on plain HTTP is told so and no state is stored.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_oauth_is_refused_without_https(): void {
		remove_filter( 'admin_url', array( self::class, 'https' ) );
		$response = $this->rest( $this->admin, 'POST', '/accounts/connect', array( 'platform' => 'fakeoauth' ) );
		$this->assertSame( 422, $response->get_status() );
		$this->assertStringContainsString( 'HTTPS', Data::str( self::body( $response ), 'message' ) );
		$this->assertFalse( get_transient( 'socdis_oauth_' . $this->admin ) );
	}

	/**
	 * Section 11: reconnecting a Discord account with another channel keeps the account ID, which is also how an account that was connected with a webhook moves to a bot; a channel of another account, or an account of another platform, is refused.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_reconnecting_in_place_keeps_the_account(): void {
		$connect = function ( string $channel, int $account_id ) {
			self::$http
				->answer(
					200,
					array(
						'id'       => $channel,
						'type'     => 0,
						'name'     => 'channel-' . $channel,
						'guild_id' => '999999999999999999',
					)
				)
				->answer( 200, array( 'name' => 'Wheelers' ) );
			return $this->rest(
				$this->admin,
				'POST',
				'/accounts/connect',
				array(
					'platform'   => 'discord',
					'account_id' => $account_id,
					'fields'     => array(
						'bot_token'  => self::token(),
						'channel_id' => $channel,
					),
				)
			);
		};
		$first   = self::rows( self::body( $connect( '111111111111111111', 0 ) )['accounts'] )[0]['id'];
		$second  = self::rows( self::body( $connect( '222222222222222222', 0 ) )['accounts'] )[0]['id'];
		$this->assertNotSame( $first, $second );
		$this->assertIsInt( $first );
		Plugin::instance()->accounts()->set_status( $first, Account::NEEDS_RECONNECT );

		$again = $connect( '333333333333333333', $first );
		$this->assertSame( 200, $again->get_status() );
		$this->assertSame( $first, self::rows( self::body( $again )['accounts'] )[0]['id'] );
		$account = Plugin::instance()->accounts()->find( $first );
		$this->assertNotNull( $account );
		$this->assertSame( '333333333333333333', $account->remote_id );
		$this->assertSame( Account::ACTIVE, $account->status );

		$this->assertSame( 422, $connect( '222222222222222222', $first )->get_status(), 'Another account already posts in that channel.' );

		// Since 2.0.0: an account as earlier versions stored it, with a webhook's ID and token, becomes a bot's in place.
		$json  = wp_json_encode( array( 'token' => 'a-webhook-token' ) );
		$hook  = Plugin::instance()->accounts()->connect(
			'discord',
			str_repeat( '8', 18 ),
			'News hook',
			'News',
			new Secret( false === $json ? '{}' : $json ),
			null,
			$this->admin,
			array(
				'guild_id'  => '888888888888888888',
				'thread_id' => '777777777777777777',
			)
		);
		$moved = $connect( '555555555555555555', $hook );
		$this->assertSame( 200, $moved->get_status() );
		$this->assertSame( $hook, self::rows( self::body( $moved )['accounts'] )[0]['id'] );
		$account = Plugin::instance()->accounts()->find( $hook );
		$this->assertNotNull( $account );
		$this->assertSame( '555555555555555555', $account->remote_id );
		$this->assertSame( 'News', $account->label, 'The label the site gave the account stays.' );
		$this->assertSame( 'bot', $account->settings['kind'] ?? null );
		$this->assertSame( '999999999999999999', $account->settings['guild_id'] ?? null );
		$this->assertSame( '', $account->settings['thread_id'] ?? null, 'A bot posts in a thread by its ID as the channel, so the webhook\'s thread is forgotten.' );

		$mock = $this->account();
		$this->assertSame( 422, $connect( '444444444444444444', $mock )->get_status(), 'An account of another platform cannot be reconnected as Discord.' );
		$this->assertSame( 422, $this->rest( $this->admin, 'POST', '/accounts/connect', array( 'platform' => 'nope' ) )->get_status() );
	}

	/**
	 * Threat 18: connect attempts are limited per user, and going over is audited.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_connect_attempts_are_rate_limited(): void {
		$limit = RateLimiter::limit( RateLimiter::CONNECT );
		for ( $i = 0; $i < $limit; $i++ ) {
			$this->assertSame( 422, $this->rest( $this->admin, 'POST', '/accounts/connect', array( 'platform' => 'discord' ) )->get_status() );
		}
		$this->assertSame( 429, $this->rest( $this->admin, 'POST', '/accounts/connect', array( 'platform' => 'discord' ) )->get_status() );
		$this->assertSame( 429, $this->rest( $this->admin, 'POST', '/platforms/app', array( 'app' => 'fakeapp' ) )->get_status() );
		$this->assertSame( 429, $this->rest( $this->admin, 'POST', '/accounts/connect/choices', array( 'platform' => 'discord' ) )->get_status(), 'Since 2.4.0 listing channels counts against the same limit.' );
		$mock = $this->account();
		$this->assertSame( 429, $this->rest( $this->admin, 'GET', "/accounts/{$mock}/places" )->get_status(), 'So does listing where an account may move.' );
		$this->assertSame( 429, $this->rest( $this->admin, 'POST', "/accounts/{$mock}/move", array( 'remote_id' => '1' ) )->get_status(), 'And moving it.' );
		$this->assertContains(
			array(
				'event'  => 'account.connect',
				'result' => 'denied',
			),
			$this->audit_events()
		);
		$this->assertSame( array(), self::$http->requests );
	}
}
