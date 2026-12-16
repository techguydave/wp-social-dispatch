<?php
/**
 * Shared setup for tests that use the plugin's tables.
 *
 * @package SocialDispatch\Tests
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Integration;

use SocialDispatch\Adapters\Data;
use SocialDispatch\Crypto\Secret;
use SocialDispatch\Database\Schema;
use SocialDispatch\Plugin;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * Empties the plugin's tables around each test.
 *
 * The Workflow commits its own transactions, which also commits the test
 * framework's per-test transaction; emptying the tables keeps tests apart.
 *
 * @since 0.2.0
 */
abstract class IntegrationTestCase extends WP_UnitTestCase {

	/**
	 * Empties the tables and forgets cached grants.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		self::empty_tables();
		Plugin::instance()->resolver()->flush();
	}

	/**
	 * Empties the tables again.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function tear_down(): void {
		self::empty_tables();
		parent::tear_down();
	}

	/**
	 * Deletes every row from the plugin's tables.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	private static function empty_tables(): void {
		$wpdb = Schema::db();
		foreach ( Schema::all() as $table ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $table ) ?? '' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test cleanup of the plugin's own tables.
		}
		// The test framework rolls back at the end of each test. Once the Workflow has committed, that rollback would undo this cleanup instead, and the next test class would inherit the rows.
		$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- transaction control.
	}

	/**
	 * Connects a test account.
	 *
	 * @since 0.2.0
	 *
	 * @param string $remote_id Platform-side ID.
	 * @return int The account ID.
	 */
	protected function account( string $remote_id = 'page-1' ): int {
		return Plugin::instance()->accounts()->connect( 'mock', $remote_id, 'Test page', 'Test', new Secret( '{"token":"EAAtesttoken' . $remote_id . '"}' ), null, 1 );
	}

	/**
	 * Gives a principal actions on an account, as an administrator would.
	 *
	 * @since 0.2.0
	 *
	 * @param int    $account_id Account.
	 * @param string $type       'role' or 'user'.
	 * @param string $principal  Role slug or user ID.
	 * @param string ...$actions  Action names.
	 * @return void
	 */
	protected function grant( int $account_id, string $type, string $principal, string ...$actions ): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		foreach ( $actions as $action ) {
			$this->assertTrue( Plugin::instance()->grant_service()->grant( $admin, $account_id, $type, $principal, $action ) );
		}
	}

	/**
	 * Sends a request to the plugin's REST API as a user.
	 *
	 * Goes through the real REST server, so the route's argument schema and
	 * permission callback run exactly as they do for a browser.
	 *
	 * @since 0.2.0
	 *
	 * @param int                  $user_id The requesting user; 0 for logged out.
	 * @param string               $method  HTTP method.
	 * @param string               $path    Path below the plugin's namespace, such as "/queue".
	 * @param array<string, mixed> $params  Query or body parameters.
	 * @return WP_REST_Response The response.
	 */
	protected function rest( int $user_id, string $method, string $path, array $params = array() ): WP_REST_Response {
		wp_set_current_user( $user_id );
		$request = new WP_REST_Request( $method, '/social-dispatch/v1' . $path );
		if ( 'GET' === $method ) {
			$request->set_query_params( $params );
		} else {
			$request->set_body_params( $params );
		}
		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Runs code that answers with a redirect and `exit`, and returns where it sent the browser.
	 *
	 * WordPress filters the address before it sends the header. Throwing
	 * there stops the code under test before its `exit`, which would end the
	 * whole test run.
	 *
	 * @since 2.0.0
	 *
	 * @param callable(): mixed $run The code under test.
	 * @return string The address; empty when the code returned without redirecting.
	 */
	protected function redirect_of( callable $run ): string {
		$stop = static function ( mixed $location ): never {
			$redirected = new Redirected( is_string( $location ) ? $location : '' );
			throw $redirected;
		};
		// PHPStan's WordPress rule expects every filter callback to return a value. This one must not: it stops the code under test before its `exit`.
		add_filter( 'wp_redirect', $stop, 1 ); // @phpstan-ignore return.missing
		try {
			$run();
		} catch ( Redirected $redirected ) {
			return $redirected->location;
		} finally {
			remove_filter( 'wp_redirect', $stop, 1 );
		}
		return '';
	}

	/**
	 * Reads a response body as an array.
	 *
	 * @since 0.2.0
	 *
	 * @param WP_REST_Response $response The response.
	 * @return array<mixed> The decoded body.
	 */
	protected static function body( WP_REST_Response $response ): array {
		$data = $response->get_data();
		return is_array( $data ) ? $data : array();
	}

	/**
	 * Reads a list of rows from a response field.
	 *
	 * @since 0.2.0
	 *
	 * @param mixed $value The field.
	 * @return list<array<mixed>> Its array entries.
	 */
	protected static function rows( $value ): array {
		$rows = array();
		foreach ( is_array( $value ) ? $value : array() as $row ) {
			if ( is_array( $row ) ) {
				$rows[] = $row;
			}
		}
		return $rows;
	}

	/**
	 * The emails WordPress "sent" since the mailer was last reset, oldest first.
	 *
	 * @since 0.2.0
	 *
	 * @return list<array{to: string, body: string}> First recipient and body of each.
	 */
	protected static function mails(): array {
		$mailer = tests_retrieve_phpmailer_instance();
		$mails  = array();
		foreach ( self::rows( $mailer instanceof \MockPHPMailer ? $mailer->mock_sent : array() ) as $mail ) {
			$mails[] = array(
				'to'   => Data::str( $mail, 'to', '0', '0' ),
				'body' => Data::str( $mail, 'body' ),
			);
		}
		return $mails;
	}

	/**
	 * Reads audit events, oldest first.
	 *
	 * @since 0.2.0
	 *
	 * @return list<array{event: string, result: string}> The entries.
	 */
	protected function audit_events(): array {
		$wpdb = Schema::db();
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT event, result FROM %i ORDER BY id', Schema::audit_log() ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test read of the plugin's own table.
		$out  = array();
		foreach ( Schema::rows( $rows ) as $row ) {
			$out[] = array(
				'event'  => is_string( $row['event'] ?? null ) ? $row['event'] : '',
				'result' => is_string( $row['result'] ?? null ) ? $row['result'] : '',
			);
		}
		return $out;
	}
}
