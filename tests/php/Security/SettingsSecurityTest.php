<?php
/**
 * Security tests for the settings routes, key rotation, the namespace gate and uninstall.
 *
 * @package SocialDispatch\Tests
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Security;

use SocialDispatch\Access\WpUserDirectory;
use SocialDispatch\Accounts\AccountRepository;
use SocialDispatch\Adapters\AppCredentials;
use SocialDispatch\Crypto\Cipher;
use SocialDispatch\Crypto\KeyRing;
use SocialDispatch\Crypto\Rotator;
use SocialDispatch\Crypto\Secret;
use SocialDispatch\Permissions\Resolver;
use SocialDispatch\Database\Migrator;
use SocialDispatch\Database\Schema;
use SocialDispatch\Events\LastSave;
use SocialDispatch\Events\UpdateRequests;
use SocialDispatch\Admin\RightsPrompt;
use SocialDispatch\Plugin;
use SocialDispatch\PostTypes\Records;
use SocialDispatch\PostTypes\SocialPost;
use SocialDispatch\Settings;
use SocialDispatch\Support\RateLimiter;
use SocialDispatch\Tests\Integration\IntegrationTestCase;
use SocialDispatch\Uninstaller;
use SocialDispatch\Media\Collection;
use SocialDispatch\Media\Preparer;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Protects the Phase 8 hardening rules (docs/ARCHITECTURE.md, sections 7 and 9; threats 1, 14, 15, 18 and 24).
 *
 * @since 0.2.0
 * @group security
 * @covers \SocialDispatch\Rest\SettingsController
 * @covers \SocialDispatch\Rest\Gate
 * @covers \SocialDispatch\Settings
 * @covers \SocialDispatch\Crypto\Rotator
 * @covers \SocialDispatch\Uninstaller
 * @covers \SocialDispatch\Media\Collection
 */
final class SettingsSecurityTest extends IntegrationTestCase {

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
	 * The Administrator role.
	 *
	 * @since 0.2.0
	 *
	 * @return \WP_Role The role.
	 */
	private static function administrators(): \WP_Role {
		$role = get_role( 'administrator' );
		self::assertInstanceOf( \WP_Role::class, $role );
		return $role;
	}

	/**
	 * Threat 1: a logged-out request gets 401 from every route even with no or invalid arguments, so the argument checks tell it nothing.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_logged_out_requests_get_401_before_arguments_are_checked(): void {
		$paths = array(
			array( 'GET', '' ),
			array( 'POST', '/grants' ),
			array( 'DELETE', '/grants' ),
			array( 'POST', '/grants/batch' ),
			array( 'POST', '/targets/bulk' ),
			array( 'POST', '/targets/1' ),
			array( 'POST', '/items/1' ),
			array( 'POST', '/items/1/targets' ),
			array( 'POST', '/accounts/mock' ),
			array( 'GET', '/settings' ),
			array( 'POST', '/settings' ),
			array( 'POST', '/tools/rotate-key' ),
			array( 'GET', '/no-such-route' ),
		);
		foreach ( $paths as list( $method, $path ) ) {
			foreach ( array(
				array(),
				array(
					'audit_retention_days' => 'x',
					'ids'                  => 'x',
					'state'                => 'x',
				),
			) as $params ) {
				$response = $this->rest( 0, $method, $path, $params );
				$this->assertSame( 401, $response->get_status(), "$method $path" );
				$this->assertSame( 'socdis_forbidden', self::body( $response )['code'] ?? null, "$method $path" );
			}
		}

		// A logged-in user still gets WordPress's own answers, so the gate changes nothing for them.
		$this->assertSame( 404, $this->rest( $this->user( 'administrator' ), 'GET', '/no-such-route' )->get_status() );
	}

	/**
	 * Threat 1: WordPress matches a route without regard to case and lets a line break end it, so the gate does too. An address spelled another way used to pass the gate and have its arguments checked for a logged-out caller.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_logged_out_requests_get_401_however_the_address_is_spelled(): void {
		$requests = array(
			array( 'GET', '/Social-Dispatch/v1/queue', array( 'state' => 'x' ) ),
			array( 'POST', '/SOCIAL-DISPATCH/V1/grants', array() ),
			array( 'POST', '/social-dispatch/V1/targets/bulk', array( 'ids' => 'x' ) ),
			array( 'GET', '/SOCIAL-dispatch/v1', array() ),
			array( 'GET', "/social-dispatch/v1\n", array() ),
			array( 'GET', "/Social-dispatch/v1/settings\n", array() ),
		);
		wp_set_current_user( 0 );
		foreach ( $requests as list( $method, $route, $params ) ) {
			$request = new WP_REST_Request( $method, $route );
			if ( 'GET' === $method ) {
				$request->set_query_params( $params );
			} else {
				$request->set_body_params( $params );
			}
			$response = rest_get_server()->dispatch( $request );
			$this->assertSame( 401, $response->get_status(), $method . ' ' . wp_json_encode( $route ) );
			$this->assertSame( 'socdis_forbidden', self::body( $response )['code'] ?? null, $method . ' ' . wp_json_encode( $route ) );
		}

		// An address that only begins alike is someone else's, and is left to WordPress.
		foreach ( array( '/social-dispatch/v10/queue', '/social-dispatch/v1x', '/social-dispatch' ) as $route ) {
			$response = rest_get_server()->dispatch( new WP_REST_Request( 'GET', $route ) );
			$this->assertSame( 404, $response->get_status(), $route );
			$this->assertSame( 'rest_no_route', self::body( $response )['code'] ?? null, $route );
		}

		// Spelled the same way by someone who is logged in, the route answers as it always did.
		wp_set_current_user( $this->user( 'administrator' ) );
		$this->assertSame( 200, rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/Social-Dispatch/V1/settings' ) )->get_status() );
	}

	/**
	 * Threat 1: WordPress's batch route is one more way to name an address. A logged-out visitor gets the same 401 for each of the plugin's addresses there, route or not, and the request ends properly: the gate used to answer with an error object, which the batch route hands on as it is to code that takes only responses, and the request died of a PHP error.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_logged_out_requests_get_401_through_the_batch_route(): void {
		// WordPress 7 hooks code of its own here that takes nothing but a response; this stands for it on any version.
		$typed = static fn ( WP_REST_Response $response ): WP_REST_Response => $response;
		add_filter( 'rest_post_dispatch', $typed );
		wp_set_current_user( 0 );

		$batch = new WP_REST_Request( 'POST', '/batch/v1' );
		$batch->set_header( 'Content-Type', 'application/json' );
		$batch->set_body(
			(string) wp_json_encode(
				array(
					'requests' => array(
						array(
							'method' => 'POST',
							'path'   => '/social-dispatch/v1/targets/bulk',
							'body'   => array( 'ids' => 'x' ),
						),
						array(
							'method' => 'POST',
							'path'   => '/SOCIAL-DISPATCH/v1/grants',
						),
						array(
							'method' => 'DELETE',
							'path'   => '/social-dispatch/v1/no-such-route',
						),
					),
				)
			)
		);
		$response = rest_get_server()->dispatch( $batch );
		remove_filter( 'rest_post_dispatch', $typed );

		$this->assertSame( 207, $response->get_status() );
		$answers = self::body( $response )['responses'] ?? null;
		$this->assertIsArray( $answers );
		$this->assertCount( 3, $answers );
		foreach ( $answers as $answer ) {
			$this->assertIsArray( $answer );
			$this->assertSame( 401, $answer['status'] ?? null );
			$this->assertSame( 'socdis_forbidden', is_array( $answer['body'] ?? null ) ? $answer['body']['code'] ?? null : null );
		}
	}

	/**
	 * Threat 1: the REST index does not list the plugin's namespace or routes to logged-out visitors, and does to logged-in users.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_index_hides_the_namespace_from_logged_out_visitors(): void {
		wp_set_current_user( 0 );
		$index = self::body( rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/' ) ) );
		$this->assertIsArray( $index['namespaces'] ?? null );
		$this->assertIsArray( $index['routes'] ?? null );
		$this->assertNotContains( 'social-dispatch/v1', $index['namespaces'] );
		$this->assertContains( 'wp/v2', $index['namespaces'], 'Other namespaces are left alone.' );
		foreach ( array_keys( $index['routes'] ) as $route ) {
			$this->assertStringNotContainsString( 'social-dispatch', (string) $route );
		}

		wp_set_current_user( $this->user( 'administrator' ) );
		$index = self::body( rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/' ) ) );
		$this->assertIsArray( $index['namespaces'] ?? null );
		$this->assertContains( 'social-dispatch/v1', $index['namespaces'] );
	}

	/**
	 * Section 9: only settings managers read or change the settings; a grant holder who is not one is refused and nothing changes.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_settings_are_for_settings_managers_only(): void {
		$account = $this->account();
		$editor  = $this->user( 'editor' );
		$this->grant( $account, 'user', (string) $editor, 'create', 'send', 'approve', 'manage', 'delete' );

		foreach ( array( array( 'GET', '/settings' ), array( 'POST', '/settings' ), array( 'POST', '/tools/rotate-key' ) ) as list( $method, $path ) ) {
			$response = $this->rest( $editor, $method, $path, array( 'remove_data_on_uninstall' => true ) );
			$this->assertSame( 403, $response->get_status(), "$method $path" );
			$this->assertSame( 'socdis_forbidden', self::body( $response )['code'] ?? null );
		}
		$this->assertFalse( Settings::remove_data_on_uninstall() );
		$this->assertNotContains( 'settings.update', array_column( $this->audit_events(), 'event' ) );
	}

	/**
	 * Section 9: a save stores known settings of the right type only, keeps the others, clamps the retention, takes only public post types, and is audited.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_settings_save_takes_known_values_only_and_is_audited(): void {
		$admin = $this->user( 'administrator' );
		register_post_type( 'socdis_test_hidden', array( 'public' => false ) );

		$shown = self::body( $this->rest( $admin, 'GET', '/settings' ) );
		$this->assertSame( Settings::to_array(), $shown['settings'] ?? null );
		$names = array_column( self::rows( $shown['post_types'] ?? null ), 'name' );
		$this->assertContains( 'post', $names );
		$this->assertContains( 'page', $names );
		$this->assertNotContains( 'attachment', $names );
		$this->assertNotContains( SocialPost::TYPE, $names );
		$this->assertNotContains( 'socdis_test_hidden', $names );

		$saved = $this->rest(
			$admin,
			'POST',
			'/settings',
			array(
				'admins_get_all'       => false,
				'audit_retention_days' => 90,
				'post_types'           => array( 'page', 'socdis_test_hidden', 'no_such_type', SocialPost::TYPE, 'page' ),
				'unknown_setting'      => 'x',
			)
		);
		$this->assertSame( 200, $saved->get_status() );
		$settings = self::body( $saved )['settings'] ?? null;
		$this->assertSame(
			array(
				'admins_get_all'           => false,
				'audit_retention_days'     => 90,
				'remove_data_on_uninstall' => false,
				'email_notifications'      => true,
				'post_types'               => array( 'page' ),
				'event_window'             => 4,
			),
			$settings
		);
		$stored = get_option( Settings::OPTION );
		$this->assertIsArray( $stored );
		$this->assertArrayNotHasKey( 'unknown_setting', $stored );
		$this->assertContains( 'settings.update', array_column( $this->audit_events(), 'event' ) );

		// Out of range is refused by the schema; the stored value stays.
		$this->assertSame( 400, $this->rest( $admin, 'POST', '/settings', array( 'audit_retention_days' => 1 ) )->get_status() );
		$this->assertSame( 90, Settings::audit_retention_days() );

		// A save that changes nothing writes no audit entry.
		$before = count( $this->audit_events() );
		$this->rest( $admin, 'POST', '/settings', array( 'audit_retention_days' => 90 ) );
		$this->assertCount( $before, $this->audit_events() );

		unregister_post_type( 'socdis_test_hidden' );
	}

	/**
	 * Rule: turning off "managers hold every right" takes those rights away from the next request on, and managing settings does not depend on them.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_admins_get_all_setting_changes_effective_rights(): void {
		$account = $this->account();
		$admin   = $this->user( 'administrator' );
		$this->assertNotSame( array(), Plugin::instance()->resolver()->effective( $admin, $account )->names() );

		$this->rest( $admin, 'POST', '/settings', array( 'admins_get_all' => false ) );
		// The plugin builds its resolver once per request with the setting as it was; a new request builds it like this.
		$next = new Resolver( Plugin::instance()->grants(), new WpUserDirectory(), Settings::admins_get_all() );
		$this->assertSame( array(), $next->effective( $admin, $account )->names() );
		$this->assertSame( 200, $this->rest( $admin, 'GET', '/settings' )->get_status() );
	}

	/**
	 * Threat 18: settings saves and key rotation are rate limited per user and a refusal is audited.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_settings_routes_are_rate_limited(): void {
		$admin = $this->user( 'administrator' );
		$limit = RateLimiter::limit( RateLimiter::SETTINGS );
		$this->assertGreaterThan( 0, $limit );
		for ( $i = 0; $i < $limit; $i++ ) {
			$this->assertSame( 200, $this->rest( $admin, 'POST', '/tools/rotate-key' )->get_status() );
		}
		$this->assertSame( 429, $this->rest( $admin, 'POST', '/tools/rotate-key' )->get_status() );
		$this->assertSame( 429, $this->rest( $admin, 'POST', '/settings', array( 'email_notifications' => false ) )->get_status() );
		$this->assertTrue( Settings::email_notifications() );
		$this->assertContains( 'rate_limited', array_column( $this->audit_events(), 'event' ) );
	}

	/**
	 * Section 7 (rotation) and threat 15: the tool moves values from the previous key to the current one, leaves what it cannot read untouched, and its answers hold no key or credential.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_rotation_reencrypts_and_never_destroys_or_reveals(): void {
		$old_key  = KeyRing::generate();
		$new_key  = KeyRing::generate();
		$lost_key = KeyRing::generate();
		$old      = new Cipher( new KeyRing( $old_key ) );
		$lost     = new Cipher( new KeyRing( $lost_key ) );

		$first  = ( new AccountRepository( $old ) )->connect( 'mock', 'old-1', 'Old', 'Old', new Secret( '{"token":"EAAoldsecrettoken1"}' ), null, 1 );
		$second = ( new AccountRepository( $lost ) )->connect( 'mock', 'lost-1', 'Lost', 'Lost', new Secret( '{"token":"EAAlostsecrettoken2"}' ), null, 1 );
		( new AppCredentials( $old ) )->save( 'meta', '123456', new Secret( str_repeat( 'a', 32 ) ) );

		$ring     = new KeyRing( $new_key, $old_key );
		$cipher   = new Cipher( $ring );
		$accounts = new AccountRepository( $cipher );
		$rotator  = new Rotator( $cipher, $ring, $accounts, array( 'meta', 'threads' ) );

		$status = $rotator->status();
		$this->assertTrue( $status['ready'] );
		$this->assertSame( 2, $status['pending'] );
		$this->assertSame( 1, $status['unreadable'] );

		$before = $accounts->stored_credentials();
		$result = $rotator->rotate();
		$this->assertSame(
			array(
				'rotated' => 2,
				'failed'  => 1,
			),
			$result
		);
		$after = $accounts->stored_credentials();
		$this->assertSame( $before[ $second ], $after[ $second ], 'A value that cannot be read is left exactly as it was.' );
		$this->assertStringStartsWith( 'sd1:' . $ring->current_id() . ':', $after[ $first ] );

		// The new key alone now reads what was rotated.
		$alone = new Cipher( new KeyRing( $new_key ) );
		$this->assertSame( '{"token":"EAAoldsecrettoken1"}', ( new AccountRepository( $alone ) )->credentials( $first )?->reveal() );
		$this->assertSame( str_repeat( 'a', 32 ), ( new AppCredentials( $alone ) )->secret( 'meta' )->reveal() );

		$status = $rotator->status();
		$this->assertSame( 0, $status['pending'] );
		$this->assertSame( 1, $status['unreadable'] );
		$this->assertSame(
			array(
				'rotated' => 0,
				'failed'  => 1,
			),
			$rotator->rotate(),
			'Running it again changes nothing.'
		);

		// The route answers with counts and the kind of key only.
		$admin    = $this->user( 'administrator' );
		$response = $this->rest( $admin, 'POST', '/tools/rotate-key' );
		$this->assertSame( 200, $response->get_status() );
		$json     = (string) wp_json_encode( $response->get_data() );
		$site_key = constant( 'SOCDIS_ENCRYPTION_KEY' );
		$this->assertIsString( $site_key );
		foreach ( array( $old_key, $new_key, $site_key, 'EAAoldsecrettoken1', 'EAAlostsecrettoken2', 'sd1:' ) as $secret ) {
			$this->assertStringNotContainsString( $secret, $json );
		}
		$this->assertContains( 'key.rotate', array_column( $this->audit_events(), 'event' ) );
		delete_option( AppCredentials::option( 'meta' ) );
	}

	/**
	 * Threat 24: uninstalling keeps everything unless the setting is on, and with it on removes every option, transient, social post and capability, the Instagram app secret included.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_uninstall_removes_everything_only_when_asked(): void {
		$admin = $this->user( 'administrator' );
		$apps  = Plugin::instance()->app_credentials();
		foreach ( array( 'meta', 'instagram', 'threads' ) as $app ) {
			$apps->save( $app, '123456', new Secret( str_repeat( 'b', 32 ) ), '1234567' );
		}
		set_transient( 'socdis_rl_grants_' . $admin, array( time() ), 60 );
		update_user_meta( $admin, 'socdis_notices', array( array( 'id' => 'n1' ) ) );
		// Since 2.1.0: a dismissed prompt to give rights.
		update_user_option( $admin, RightsPrompt::OPTION, '1' );
		update_option( 'socdis_other_plugins_adapter', 'x' );
		$site_name = get_bloginfo( 'name' );
		$trashed   = self::factory()->post->create(
			array(
				'post_type'   => SocialPost::TYPE,
				'post_status' => 'trash',
			)
		);
		$draft     = self::factory()->post->create(
			array(
				'post_type'   => SocialPost::TYPE,
				'post_status' => 'draft',
			)
		);
		$other     = self::factory()->post->create();
		$attached  = Records::ensure( $other, $admin );
		update_option( Migrator::LOCK_OPTION, '1' );
		// A kind left on a post that is not a record, such as one whose type was changed by hand.
		update_post_meta( $other, Records::KIND_META, Records::ATTACHED );
		// Since 2.0.0: an event's update that was waiting for approval, likewise left on such a post.
		update_post_meta( $other, UpdateRequests::META, '{"1":{"by":1,"at":1}}' );
		// Since 2.0.1: who saved a shared event last.
		update_post_meta( $other, LastSave::META, '{"by":1,"at":1}' );
		// Since 1.4.0: the media collection and the prepared files.
		$picked = self::factory()->attachment->create( array( 'post_mime_type' => 'image/jpeg' ) );
		( new Collection() )->add( array( $picked ) );
		$folder = Preparer::dir();
		$this->assertNotNull( $folder );
		$prepared = $folder['path'] . '/' . str_repeat( 'a', 32 ) . '.jpg';
		$theirs   = $folder['path'] . '/notes.txt';
		file_put_contents( $prepared, 'x' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test fixture.
		file_put_contents( $theirs, 'x' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test fixture.

		// Setting off: nothing goes.
		$this->assertFalse( Uninstaller::run() );
		$this->assertTrue( $apps->has( 'instagram' ) );
		$this->assertNotNull( get_post( $draft ) );
		$this->assertTrue( self::administrators()->has_cap( Plugin::CAP_MANAGE_SETTINGS ) );
		$this->assertNotSame( '', get_user_meta( $admin, 'socdis_notices', true ) );

		Settings::update( array( 'remove_data_on_uninstall' => true ) );
		// Jobs wait in the queue with their arguments; none may outlive the tables it would read.
		as_schedule_single_action( time() + 3600, 'socdis_job_send', array( 5 ), 'social-dispatch' );
		as_schedule_single_action( time() + 3600, 'socdis_job_events', array( 5, 6 ), 'social-dispatch' );
		// The test framework turns DROP TABLE into a no-op on these tables, so the statements themselves are checked.
		$dropped = array();
		$watch   = static function ( $query ) use ( &$dropped ) {
			if ( is_string( $query ) && str_starts_with( ltrim( $query ), 'DROP ' ) ) {
				$dropped[] = $query;
			}
			return $query;
		};
		add_filter( 'query', $watch, 1 );
		$this->assertTrue( Uninstaller::run() );
		remove_filter( 'query', $watch, 1 );
		foreach ( Schema::all() as $table ) {
			$this->assertStringContainsString( '`' . $table . '`', implode( "\n", $dropped ), 'Every table the plugin made is dropped, the event dates (since 2.0.0) included.' );
		}
		$this->assertSame( '', get_user_meta( $admin, 'socdis_notices', true ) );
		wp_cache_flush();
		$this->assertFalse( get_user_option( RightsPrompt::OPTION, $admin ), 'The dismissed prompt goes with the site\'s data (since 2.1.0).' );

		foreach ( array( 'socdis_settings', 'socdis_db_version', 'socdis_migration_lock', 'socdis_app_meta', 'socdis_app_instagram', 'socdis_app_threads', 'socdis_other_plugins_adapter' ) as $option ) {
			$this->assertFalse( get_option( $option ), $option );
		}
		$this->assertFalse( get_transient( 'socdis_rl_grants_' . $admin ) );
		$this->assertNotSame( '', $site_name );
		$this->assertSame( $site_name, get_bloginfo( 'name' ), 'Options of WordPress and of other plugins are left alone.' );
		$this->assertNull( get_post( $trashed ) );
		$this->assertNull( get_post( $draft ) );
		$this->assertNotNull( get_post( $other ) );
		$this->assertNull( get_post( $attached ), 'Attached records go with the standalone ones.' );
		$this->assertSame( '', get_post_meta( $other, Records::KIND_META, true ) );
		$this->assertSame( '', get_post_meta( $other, UpdateRequests::META, true ) );
		$this->assertSame( '', get_post_meta( $other, LastSave::META, true ) );
		$this->assertFalse( self::administrators()->has_cap( Plugin::CAP_MANAGE_SETTINGS ) );
		$this->assertFileDoesNotExist( $prepared );
		$this->assertFileExists( $theirs, 'Only files the plugin names itself are deleted.' );
		unlink( $theirs ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- test cleanup.
		wp_cache_flush();
		$this->assertNull( term_exists( Collection::TERM, Collection::TAXONOMY ) );
		$this->assertSame( array(), wp_get_object_terms( $picked, Collection::TAXONOMY, array( 'fields' => 'ids' ) ) );
		$this->assertFalse( as_has_scheduled_action( 'socdis_job_send' ), 'A queued job with arguments is cancelled too.' );
		$this->assertFalse( as_has_scheduled_action( 'socdis_job_events' ) );

		// The role object outlives the test's database rollback, so the capability is put back by hand.
		self::administrators()->add_cap( Plugin::CAP_MANAGE_SETTINGS );
		Migrator::migrate();
	}
}
