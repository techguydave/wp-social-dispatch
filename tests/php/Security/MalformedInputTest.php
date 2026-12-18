<?php
/**
 * Security tests for malformed REST input.
 *
 * @package SocialDispatch\Tests
 * @since   2.0.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Security;

use SocialDispatch\Adapters\Meta\MetaLogin;
use SocialDispatch\Database\Schema;
use SocialDispatch\Plugin;
use SocialDispatch\Rest\TargetsController;
use SocialDispatch\Settings;
use SocialDispatch\Support\RateLimiter;
use SocialDispatch\Tests\Integration\IntegrationTestCase;
use SocialDispatch\Tests\Integration\RecordingRequest;
use SocialDispatch\Tests\Integration\SendJobTest;
use Throwable;

/**
 * Protects the rule that no request ends in a PHP error, whatever it sends (docs/ARCHITECTURE.md, section 10, finding 8 of the second review).
 *
 * The plugin's code is strictly typed, so a value of an unexpected shape
 * that reaches a typed call is a fatal error, not a warning. Every route is
 * therefore asked with each parameter it reads, declared or not, in shapes
 * it does not expect, by a user whom no permission check stops. The routes
 * come from the REST server and the parameters from what each handler asks
 * the request for, so a new route or parameter is covered as it is added.
 *
 * @since 2.0.0
 * @group security
 * @covers \SocialDispatch\Audit\AuditLog::search
 * @covers \SocialDispatch\Rest\AccountsController
 * @covers \SocialDispatch\Rest\AuditController
 * @covers \SocialDispatch\Rest\ConnectController
 * @covers \SocialDispatch\Rest\Controller
 * @covers \SocialDispatch\Rest\GrantsController
 * @covers \SocialDispatch\Rest\ItemsController
 * @covers \SocialDispatch\Rest\MediaController
 * @covers \SocialDispatch\Rest\SettingsController
 * @covers \SocialDispatch\Rest\TargetsController
 * @covers \SocialDispatch\Targets\OverrideInput
 */
final class MalformedInputTest extends IntegrationTestCase {

	/**
	 * A number as text that is below every integer PHP can hold.
	 *
	 * @since 2.0.0
	 * @var string
	 */
	private const BELOW = '-99999999999999999999';

	/**
	 * A number as text that is above every integer PHP can hold.
	 *
	 * @since 2.0.0
	 * @var string
	 */
	private const ABOVE = '99999999999999999999';

	/**
	 * Turns the mock platform on, so nothing real is called.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		add_filter( 'socdis_register_adapters', array( SendJobTest::class, 'with_mock' ) );
		Plugin::instance()->registry()->flush();
	}

	/**
	 * Turns the mock platform off again.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function tear_down(): void {
		remove_filter( 'socdis_register_adapters', array( SendJobTest::class, 'with_mock' ) );
		Plugin::instance()->registry()->flush();
		Schema::db()->suppress_errors( false );
		parent::tear_down();
	}

	/**
	 * Values of shapes a handler may not expect.
	 *
	 * The numbers are the ones PHP itself trips over: the smallest integer
	 * has no positive counterpart, so its absolute value is a float, and a
	 * large integer times a page size is a float too. A float handed to a
	 * typed call is an error.
	 *
	 * @since 2.0.0
	 *
	 * @param int $image An image in the Media Library, so that what is said about it is read.
	 * @return array<string, mixed> The values, by a name for the failure message.
	 */
	private static function odd_values( int $image ): array {
		$hash = str_repeat( 'a', 64 );
		return array(
			'an empty text'                    => '',
			'markup'                           => '<script>alert(1)</script>"\'%s',
			'true'                             => true,
			'a fraction'                       => 0.5,
			'minus one'                        => -1,
			'the largest integer'              => PHP_INT_MAX,
			'the smallest integer'             => PHP_INT_MIN,
			'a number above every integer'     => self::ABOVE,
			'a number below every integer'     => self::BELOW,
			'a float above every integer'      => 1.0e30,
			'a list'                           => array( 'x', -1, PHP_INT_MIN, self::BELOW, self::ABOVE, 1.0e30, array( 'y' => array( 'z' ) ) ),
			'a list of maps'                   => array(
				array(
					'id'             => PHP_INT_MIN,
					'label'          => 'x',
					'account_id'     => PHP_INT_MIN,
					'principal_type' => 'role',
					'principal'      => 'subscriber',
					'action'         => 'send',
					'granted'        => true,
				),
				array(
					'id'             => self::BELOW,
					'label'          => 'x',
					'account_id'     => self::BELOW,
					'principal_type' => 'user',
					'principal'      => self::BELOW,
					'action'         => 'send',
					'granted'        => false,
				),
				array(
					'id'             => 1.0e30,
					'label'          => 'x',
					'account_id'     => 1.0e30,
					'principal_type' => 'user',
					'principal'      => self::ABOVE,
					'action'         => 'send',
					'granted'        => true,
				),
				array(
					'id'             => array(),
					'label'          => array(),
					'account_id'     => array(),
					'principal_type' => array(),
					'principal'      => array(),
					'action'         => array(),
					'granted'        => 'yes',
				),
				'x',
			),
			'a map of wrong shapes'            => array(
				'text'             => array( 'x' ),
				'link'             => array( 'x' ),
				'media'            => 'x',
				'alt'              => array( 'x' => array() ),
				'edits'            => array( (string) $image => 'crop' ),
				'embed'            => array(
					'title' => array(),
					'color' => array(),
				),
				'event'            => array(
					'as'          => array(),
					'routes'      => 'x',
					'description' => array(),
				),
				'id'               => array(),
				'account_id'       => 'x',
				'post_types'       => 'x',
				'0'                => null,
				'9007199254740993' => $hash,
			),
			'a map of numbers PHP cannot hold' => array(
				'media'              => array( PHP_INT_MIN, self::BELOW, self::ABOVE, 1.0e30, $image ),
				'alt'                => array(
					self::BELOW          => 'x',
					self::ABOVE          => 'x',
					(string) PHP_INT_MIN => 'x',
					(string) $image      => 'x',
				),
				'edits'              => array(
					self::BELOW          => array( 'fit' => true ),
					(string) PHP_INT_MIN => array( 'fit' => true ),
					(string) $image      => array(
						'fit'  => true,
						'crop' => array( 1.0e300, -1.0e300, PHP_INT_MIN, PHP_INT_MAX ),
					),
				),
				'embed'              => array(
					'title' => self::ABOVE,
					'color' => PHP_INT_MIN,
				),
				'event'              => array(
					'as'          => 'both',
					'routes'      => array( PHP_INT_MIN, self::BELOW, self::ABOVE, 1.0e30 ),
					'description' => self::BELOW,
				),
				'label'              => self::BELOW,
				self::BELOW          => $hash,
				self::ABOVE          => $hash,
				(string) PHP_INT_MIN => $hash,
				'1.0e30'             => $hash,
			),
		);
	}

	/**
	 * Every method of every route, as the REST server holds them.
	 *
	 * @since 2.0.0
	 *
	 * @return list<array{0: string, 1: string, 2: list<string>}> Method, the route's pattern below the namespace, and the parameters the route declares.
	 */
	private static function routes(): array {
		$routes = array();
		foreach ( rest_get_server()->get_routes( 'social-dispatch/v1' ) as $route => $handlers ) {
			$pattern = (string) preg_replace( '#^/social-dispatch/v1#', '', $route );
			foreach ( '' === $pattern ? array() : $handlers as $handler ) {
				foreach ( array_keys( $handler['methods'] ) as $method ) {
					$routes[] = array( (string) $method, $pattern, array_map( 'strval', array_keys( is_array( $handler['args'] ?? null ) ? $handler['args'] : array() ) ) );
				}
			}
		}
		return $routes;
	}

	/**
	 * Sends one request and says how it ended.
	 *
	 * @since 2.0.0
	 *
	 * @param int                  $user_id The requesting user.
	 * @param string               $method  HTTP method.
	 * @param string               $path    Path below the plugin's namespace.
	 * @param array<string, mixed> $params  Query or body parameters.
	 * @return array{0: string, 1: list<string>} What went wrong, empty when nothing did, and the parameters that were read.
	 */
	private function ask( int $user_id, string $method, string $path, array $params ): array {
		$errors = count( self::database_errors() );
		wp_set_current_user( $user_id );
		$request = new RecordingRequest( $method, '/social-dispatch/v1' . $path );
		if ( 'GET' === $method ) {
			$request->set_query_params( $params );
		} else {
			$request->set_body_params( $params );
		}
		try {
			$status = rest_get_server()->dispatch( $request )->get_status();
		} catch ( Throwable $error ) {
			// WordPress checks and casts the arguments a route declares before any of the plugin's code runs, and on PHP 8.5 its cast of a number PHP cannot hold warns, as it does on WordPress's own routes. Only what goes wrong in the plugin's code, or in what that code calls, counts here.
			return array( self::in_plugin( $error ) ? sprintf( '%s in %s:%d', $error->getMessage(), basename( $error->getFile() ), $error->getLine() ) : '', $request->read() );
		}
		$problem = $status >= 500 ? 'status ' . $status : '';
		$errors  = array_slice( self::database_errors(), $errors );
		if ( '' === $problem && array() !== $errors ) {
			$problem = 'the database answered: ' . $errors[0];
		}
		return array( $problem, $request->read() );
	}

	/**
	 * Whether an error was raised in the plugin's code or passed through it.
	 *
	 * @since 2.0.0
	 *
	 * @param Throwable $error The error.
	 * @return bool Whether a file under `src/` raised it or is on its way.
	 */
	private static function in_plugin( Throwable $error ): bool {
		$src   = dirname( __DIR__, 3 ) . '/src/';
		$files = array( $error->getFile() );
		foreach ( $error->getTrace() as $frame ) {
			$files[] = $frame['file'] ?? '';
		}
		foreach ( $files as $file ) {
			if ( str_starts_with( $file, $src ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * What the database has refused so far.
	 *
	 * WordPress lists every failed query, shown or not, and forgets the last
	 * error with the next query, so the list is the only place where a
	 * failure in the middle of a request can still be seen.
	 *
	 * @since 2.0.0
	 *
	 * @return list<string> The error messages, oldest first.
	 */
	private static function database_errors(): array {
		$errors = array();
		foreach ( is_array( $GLOBALS['EZSQL_ERROR'] ?? null ) ? $GLOBALS['EZSQL_ERROR'] : array() as $error ) {
			$errors[] = is_array( $error ) && is_string( $error['error_str'] ?? null ) ? $error['error_str'] : 'an error';
		}
		return $errors;
	}

	/**
	 * Second review, finding 8: whatever a request sends, the answer is a response. No parameter in an unexpected shape ends a request in a PHP error, a failed query or a `500`.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_no_route_ends_in_an_error_whatever_it_is_sent(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$image = self::factory()->attachment->create( array( 'post_mime_type' => 'image/jpeg' ) );
		$this->assertIsInt( $image );
		// Without the rate limits, which would answer before a handler reads anything.
		foreach ( array( RateLimiter::GRANTS, RateLimiter::BULK, RateLimiter::CONNECT, RateLimiter::HEALTH, RateLimiter::SETTINGS ) as $bucket ) {
			add_filter( 'pre_transient_socdis_rl_' . $bucket . '_' . $admin, '__return_empty_array' );
		}
		// A failed query is looked for after every request instead of being printed.
		Schema::db()->suppress_errors( true );

		$values = self::odd_values( $image );
		$failed = array();
		$asked  = 0;
		$varied = array();
		foreach ( self::routes() as $number => list( $method, $pattern, $declared ) ) {
			$transitions = str_contains( $pattern, '(?P<transition>' ) ? TargetsController::user_transitions() : array( 'approve' );
			foreach ( $transitions as $transition ) {
				// The settings as installed and a new account, post and target for every route, so that what the route before it did (a disconnect, a delete, no content type left to share) does not stop this one early.
				delete_option( Settings::OPTION );
				Plugin::instance()->resolver()->flush();
				$account = $this->account( 'page-' . $number . '-' . $transition );
				$item    = self::factory()->post->create( array( 'post_author' => $admin ) );
				$made    = self::body( $this->rest( $admin, 'POST', '/items/' . $item . '/targets', array( 'account_id' => $account ) ) );
				$target  = is_array( $made['targets'] ?? null ) && is_array( $made['targets'][0] ?? null ) ? Schema::int( $made['targets'][0]['id'] ?? 0 ) : 0;
				$this->assertGreaterThan( 0, $target );

				$id = $target;
				if ( '/items/(?P<id>\d+)' === $pattern && 'POST' === $method ) {
					// Only a social post written on its own has text to change.
					$id = Schema::int( self::body( $this->rest( $admin, 'POST', '/items', array( 'text' => 'Text' ) ) )['id'] ?? 0 );
				} elseif ( str_contains( $pattern, '/items/' ) ) {
					$id = $item;
				} elseif ( str_contains( $pattern, '/accounts/' ) ) {
					$id = $account;
				} elseif ( str_contains( $pattern, '/users/' ) ) {
					$id = $admin;
				}
				$path = str_replace( array( '(?P<id>\d+)', '(?P<transition>[a-z_]+)', '(?P<target>\d+)' ), array( (string) $id, $transition, (string) $target ), $pattern );
				$this->assertStringNotContainsString( '(?P<', $path, 'A new kind of address needs a value here.' );

				$usual = array(
					'account_id'     => $account,
					'ids'            => array( $target ),
					'transition'     => $transition,
					'principal_type' => 'role',
					'principal'      => 'subscriber',
					'action'         => 'send',
					'text'           => 'Text',
					'label'          => 'Label',
					'override'       => array( 'text' => 'Text' ),
					'comment'        => 'No.',
					'confirm'        => true,
					'platform'       => 'mock',
					'fields'         => array( 'label' => 'Label' ),
					'app'            => MetaLogin::APP,
					'app_id'         => '1234567890',
					'app_secret'     => str_repeat( 'x', 16 ),
				);

				// What the route reads when all is well comes first; what it reads only on another path is added as it shows.
				list( $problem, $names ) = $this->ask( $admin, $method, $path, $usual );
				if ( '' !== $problem ) {
					$failed[] = sprintf( '%s %s as usual: %s', $method, $path, $problem );
				}
				$waiting = array_values( array_unique( array_merge( $declared, $names ) ) );
				$known   = array_fill_keys( $waiting, true );
				while ( array() !== $waiting ) {
					$name = array_shift( $waiting );
					if ( str_starts_with( $name, '_' ) ) {
						// WordPress's own parameters, such as `_fields`.
						continue;
					}
					$varied[ $method . ' ' . $pattern ][ $name ] = true;
					foreach ( $values as $what => $value ) {
						++$asked;
						list( $problem, $read ) = $this->ask( $admin, $method, $path, array( $name => $value ) + $usual );
						if ( '' !== $problem ) {
							$failed[] = sprintf( '%s %s with %s as %s: %s', $method, $path, $name, $what, $problem );
						}
						foreach ( $read as $other ) {
							if ( ! isset( $known[ $other ] ) ) {
								$known[ $other ] = true;
								$waiting[]       = $other;
							}
						}
					}
				}
			}
		}

		// The sweep reaches the parameters no route declares: the ID in an address can be sent as a parameter too, and wins.
		$this->assertArrayHasKey( 'id', $varied['GET /targets/(?P<id>\d+)'] ?? array() );
		$this->assertArrayHasKey( 'page', $varied['GET /queue'] ?? array() );
		$this->assertGreaterThanOrEqual( 20, count( $varied ) );
		$this->assertSame( array(), array_slice( $failed, 0, 25 ), count( $failed ) . ' of ' . $asked . ' requests ended in an error.' );
	}

	/**
	 * Second review, finding 8: a page number past the last page is an empty page, however large. Multiplied by the page size, a huge one is no longer an integer: it ended the list of posts in a PHP error and reached the audit log's query as a negative offset.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_a_page_number_past_the_last_page_is_an_empty_page(): void {
		$admin   = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$account = $this->account();
		$item    = self::factory()->post->create( array( 'post_author' => $admin ) );
		$this->assertSame( 201, $this->rest( $admin, 'POST', '/items/' . $item . '/targets', array( 'account_id' => $account ) )->get_status() );
		Schema::db()->suppress_errors( true );
		$errors = count( self::database_errors() );

		foreach ( array( PHP_INT_MAX, self::ABOVE, PHP_INT_MAX - 1, 3 ) as $page ) {
			// Page sizes whose product with the page number lands on either side of zero when it is cut to an integer.
			foreach ( array( 1, 3, 20, 25, 100 ) as $per_page ) {
				$asked = array(
					'page'     => $page,
					'per_page' => $per_page,
				);
				$what  = wp_json_encode( $asked );

				$targets = $this->rest( $admin, 'GET', '/queue', $asked );
				$this->assertSame( 200, $targets->get_status(), (string) $what );
				$this->assertSame( array(), self::body( $targets )['targets'] ?? null, (string) $what );
				$this->assertSame( 1, self::body( $targets )['total'] ?? null, (string) $what );

				$posts = $this->rest( $admin, 'GET', '/queue', $asked + array( 'group' => 'post' ) );
				$this->assertSame( 200, $posts->get_status(), (string) $what );
				$this->assertSame( array(), self::body( $posts )['posts'] ?? null, (string) $what );
				$this->assertSame( 1, self::body( $posts )['total'] ?? null, (string) $what );

				$audit = $this->rest( $admin, 'GET', '/audit', $asked );
				$this->assertSame( 200, $audit->get_status(), (string) $what );
				$this->assertSame( array(), array_slice( self::database_errors(), $errors ), (string) $what );
				$this->assertSame( array(), self::body( $audit )['entries'] ?? null, (string) $what );
				$this->assertGreaterThan( 0, self::body( $audit )['total'] ?? 0, (string) $what );
			}
		}

		// The pages that exist are still served.
		$this->assertCount( 1, self::rows( self::body( $this->rest( $admin, 'GET', '/queue', array( 'page' => 1 ) ) )['targets'] ?? null ) );
		$this->assertCount(
			1,
			self::rows(
				self::body(
					$this->rest(
						$admin,
						'GET',
						'/queue',
						array(
							'page'  => 1,
							'group' => 'post',
						)
					)
				)['posts'] ?? null
			)
		);
		$this->assertNotSame( array(), self::body( $this->rest( $admin, 'GET', '/audit', array( 'page' => 1 ) ) )['entries'] ?? null );
	}
}
