<?php
/**
 * An OAuth platform that exists only in tests.
 *
 * @package SocialDispatch\Tests
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Integration\Adapters;

use SocialDispatch\Adapters\Adapter;
use SocialDispatch\Adapters\AuthStrategy;
use SocialDispatch\Adapters\Capabilities;
use SocialDispatch\Adapters\ConnectedAccount;
use SocialDispatch\Adapters\ConnectException;
use SocialDispatch\Adapters\Connection;
use SocialDispatch\Adapters\ConnectRequest;
use SocialDispatch\Adapters\Content;
use SocialDispatch\Adapters\PublishResult;
use SocialDispatch\Adapters\Result;
use SocialDispatch\Targets\Target;

/**
 * Lets the connect flow's own rules (state, redirect URI, PKCE) be tested without a real platform.
 *
 * @since 0.2.0
 */
final class FakeOAuthAdapter implements Adapter, AuthStrategy {

	/**
	 * The last request complete() was given.
	 *
	 * @since 0.2.0
	 * @var ConnectRequest|null
	 */
	public static ?ConnectRequest $completed = null;

	/**
	 * The platform's slug.
	 *
	 * @since 0.2.0
	 *
	 * @return string "fakeoauth".
	 */
	public function slug(): string {
		return 'fakeoauth';
	}

	/**
	 * The platform's name.
	 *
	 * @since 0.2.0
	 *
	 * @return string The name.
	 */
	public function name(): string {
		return 'Fake OAuth';
	}

	/**
	 * Its limits.
	 *
	 * @since 0.2.0
	 *
	 * @return Capabilities A minimal row.
	 */
	public function capabilities(): Capabilities {
		return new Capabilities( 100 );
	}

	/**
	 * Its connect strategy.
	 *
	 * @since 0.2.0
	 *
	 * @return AuthStrategy This object.
	 */
	public function auth(): AuthStrategy {
		return $this;
	}

	/**
	 * The strategy type.
	 *
	 * @since 0.2.0
	 *
	 * @return string OAuth.
	 */
	public function type(): string {
		return AuthStrategy::OAUTH;
	}

	/**
	 * No form fields.
	 *
	 * @since 0.2.0
	 *
	 * @return list<array{name: string, label: string, type: string, help: string, required: bool}> Empty.
	 */
	public function fields(): array {
		return array();
	}

	/**
	 * How to set this platform up.
	 *
	 * @since 0.2.0
	 *
	 * @return array{intro: string, steps: list<string>, notes: list<string>, link: array{url: string, label: string}|null} Nothing: a test double.
	 */
	public function setup(): array {
		return array(
			'intro' => '',
			'steps' => array(),
			'notes' => array(),
			'link'  => null,
		);
	}

	/**
	 * The app credentials it needs.
	 *
	 * @since 0.2.0
	 *
	 * @return string "fakeapp".
	 */
	public function app(): string {
		return 'fakeapp';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.2.0
	 */
	public function app_config(): ?array {
		return null;
	}

	/**
	 * Builds the authorisation URL from the request, so tests can read it back.
	 *
	 * @since 0.2.0
	 *
	 * @param ConnectRequest $request The request.
	 * @return string The URL.
	 */
	public function authorize_url( ConnectRequest $request ): string {
		return add_query_arg(
			array(
				'state'          => rawurlencode( $request->state ),
				'redirect_uri'   => rawurlencode( $request->redirect_uri ),
				'code_challenge' => $request->challenge(),
			),
			'https://oauth.example.test/authorize'
		);
	}

	/**
	 * "Exchanges" a code: the code "good" yields two accounts.
	 *
	 * @since 0.2.0
	 *
	 * @param ConnectRequest $request The request.
	 * @return list<ConnectedAccount> The accounts.
	 *
	 * @throws ConnectException For any other code.
	 */
	public function complete( ConnectRequest $request ): array {
		self::$completed = $request;
		if ( 'good' !== $request->input( 'code' ) ) {
			throw new ConnectException( 'The platform refused the code.' );
		}
		return array(
			new ConnectedAccount( 'remote-1', 'First <b>Page</b>', array( 'access_token' => 'EAAfaketokenfaketokenfaketoken1' ), time() + 3600 ),
			new ConnectedAccount( 'remote-2', 'Second Page', array( 'access_token' => 'EAAfaketokenfaketokenfaketoken2' ) ),
		);
	}

	/**
	 * Accepts anything.
	 *
	 * @since 0.2.0
	 *
	 * @param Content $content The content.
	 * @return list<string> No problems.
	 */
	public function validate( Content $content ): array {
		unset( $content );
		return array();
	}

	/**
	 * Publishes nothing.
	 *
	 * @since 0.2.0
	 *
	 * @param Content    $content    The content.
	 * @param Connection $connection The account.
	 * @return PublishResult Done.
	 */
	public function publish( Content $content, Connection $connection ): PublishResult {
		unset( $content, $connection );
		return PublishResult::done( 'fake-1' );
	}

	/**
	 * Polls nothing.
	 *
	 * @since 0.2.0
	 *
	 * @param Target     $target     The target.
	 * @param Connection $connection The account.
	 * @return PublishResult Done.
	 */
	public function poll_status( Target $target, Connection $connection ): PublishResult {
		unset( $target, $connection );
		return PublishResult::done( 'fake-1' );
	}

	/**
	 * Edits nothing.
	 *
	 * @since 0.2.0
	 *
	 * @param Target     $target     The target.
	 * @param Content    $content    The content.
	 * @param Connection $connection The account.
	 * @return Result Success.
	 */
	public function edit( Target $target, Content $content, Connection $connection ): Result {
		unset( $target, $content, $connection );
		return Result::ok();
	}

	/**
	 * Deletes nothing.
	 *
	 * @since 0.2.0
	 *
	 * @param Target     $target     The target.
	 * @param Connection $connection The account.
	 * @return Result Success.
	 */
	public function delete( Target $target, Connection $connection ): Result {
		unset( $target, $connection );
		return Result::ok();
	}

	/**
	 * Always healthy.
	 *
	 * @since 0.2.0
	 *
	 * @param Connection $connection The account.
	 * @return Result Success.
	 */
	public function check_health( Connection $connection ): Result {
		unset( $connection );
		return Result::ok();
	}
}
