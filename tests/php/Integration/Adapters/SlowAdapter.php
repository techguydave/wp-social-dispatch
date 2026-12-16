<?php
/**
 * A platform that never finishes processing a post, for tests.
 *
 * @package SocialDispatch\Tests
 * @since   2.0.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Integration\Adapters;

use SocialDispatch\Adapters\Adapter;
use SocialDispatch\Adapters\AuthStrategy;
use SocialDispatch\Adapters\Capabilities;
use SocialDispatch\Adapters\Connection;
use SocialDispatch\Adapters\Content;
use SocialDispatch\Adapters\Failure;
use SocialDispatch\Adapters\Mock\MockAdapter;
use SocialDispatch\Adapters\PublishResult;
use SocialDispatch\Adapters\Result;
use SocialDispatch\Targets\Target;

/**
 * The mock platform, except that a post is taken in and then stays "processing".
 *
 * It stands in for a platform that publishes in two steps (Instagram,
 * Threads), so the send job's polling rules can be tested: how often it
 * asks, and when it gives up. It takes the mock platform's slug, so accounts
 * made for the mock platform use it.
 *
 * @since 2.0.0
 */
final class SlowAdapter implements Adapter {

	/**
	 * What the next polls answer, in order: "pending", "unreachable" or "done". Pending once the list is used up.
	 *
	 * @since 2.0.0
	 * @var list<string>
	 */
	public static array $polls = array();

	/**
	 * The mock platform it borrows everything else from.
	 *
	 * @since 2.0.0
	 * @var MockAdapter
	 */
	private MockAdapter $mock;

	/**
	 * Builds the adapter.
	 *
	 * @since 2.0.0
	 */
	public function __construct() {
		$this->mock = new MockAdapter();
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 2.0.0
	 */
	public function slug(): string {
		return $this->mock->slug();
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 2.0.0
	 */
	public function name(): string {
		return $this->mock->name();
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 2.0.0
	 */
	public function capabilities(): Capabilities {
		return $this->mock->capabilities();
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 2.0.0
	 */
	public function auth(): AuthStrategy {
		return $this->mock->auth();
	}

	/**
	 * Applies the mock platform's rules.
	 *
	 * @since 2.0.0
	 *
	 * @param Content $content The content.
	 * @return list<string> Problems.
	 */
	public function validate( Content $content ): array {
		return $this->mock->validate( $content );
	}

	/**
	 * Takes the post in and reports it as still processing.
	 *
	 * @since 2.0.0
	 *
	 * @param Content    $content    The content.
	 * @param Connection $connection The account.
	 * @return PublishResult Pending, to be asked about again in 30 seconds.
	 */
	public function publish( Content $content, Connection $connection ): PublishResult {
		unset( $content, $connection );
		return PublishResult::pending( array( 'container' => 'c-1' ), 30 );
	}

	/**
	 * Answers a poll as the script says.
	 *
	 * @since 2.0.0
	 *
	 * @param Target     $target     The target.
	 * @param Connection $connection The account.
	 * @return PublishResult Pending, done, or a failure to reach the platform.
	 */
	public function poll_status( Target $target, Connection $connection ): PublishResult {
		unset( $connection );
		$container = $target->remote_state['container'] ?? '';
		return match ( array_shift( self::$polls ) ?? 'pending' ) {
			'done'        => PublishResult::done( 'slow-' . ( is_string( $container ) ? $container : '' ) ),
			'unreachable' => PublishResult::failed( Failure::retryable( 'The platform could not be reached.' ) ),
			default       => PublishResult::pending( array( 'container' => $container ), 5 ),
		};
	}

	/**
	 * Edits as the mock platform does.
	 *
	 * @since 2.0.0
	 *
	 * @param Target     $target     The target.
	 * @param Content    $content    The content.
	 * @param Connection $connection The account.
	 * @return Result The outcome.
	 */
	public function edit( Target $target, Content $content, Connection $connection ): Result {
		return $this->mock->edit( $target, $content, $connection );
	}

	/**
	 * Deletes as the mock platform does.
	 *
	 * @since 2.0.0
	 *
	 * @param Target     $target     The target.
	 * @param Connection $connection The account.
	 * @return Result The outcome.
	 */
	public function delete( Target $target, Connection $connection ): Result {
		return $this->mock->delete( $target, $connection );
	}

	/**
	 * Checks health as the mock platform does.
	 *
	 * @since 2.0.0
	 *
	 * @param Connection $connection The account.
	 * @return Result The outcome.
	 */
	public function check_health( Connection $connection ): Result {
		return $this->mock->check_health( $connection );
	}
}
