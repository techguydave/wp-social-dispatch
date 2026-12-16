<?php
/**
 * Unit tests for the wait a platform states.
 *
 * @package SocialDispatch\Tests
 * @since   2.0.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Unit\Adapters;

use PHPUnit\Framework\TestCase;
use SocialDispatch\Adapters\Api;
use SocialDispatch\Queue\Backoff;
use SocialDispatch\Queue\SyncJob;

/**
 * Protects threat 22 of docs/ARCHITECTURE.md, section 10, for the one number every platform sends with a rate limit.
 *
 * @since 2.0.0
 * @covers \SocialDispatch\Adapters\Api::wait
 */
final class ApiTest extends TestCase {

	/**
	 * Rule (threat 22, finding 9 of the second review): a stated wait is whole seconds from one to a week, whatever number the platform sends, and nothing at all when it sends no number.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_a_stated_wait_is_whole_seconds_within_a_week(): void {
		$this->assertSame( 7, Api::wait( '7' ) );
		$this->assertSame( 7, Api::wait( 7 ) );
		$this->assertSame( 3, Api::wait( 2.4 ), 'A fraction of a second is waited out.' );
		$this->assertSame( 3, Api::wait( '2.4' ) );
		$this->assertSame( 1, Api::wait( 0 ) );
		$this->assertSame( 1, Api::wait( '0.0' ) );
		$this->assertSame( 1, Api::wait( -5 ) );
		$this->assertSame( 1, Api::wait( '-99999999999999999999' ) );
		$this->assertSame( 1, Api::wait( PHP_INT_MIN ) );
		$this->assertSame( 1, Api::wait( -INF ) );

		$this->assertSame( Api::WAIT_MAX, Api::wait( Api::WAIT_MAX ) );
		$this->assertSame( Api::WAIT_MAX, Api::wait( Api::WAIT_MAX - 0.5 ) );
		foreach ( array( Api::WAIT_MAX + 1, PHP_INT_MAX, 1.0e30, '1e30', '99999999999999999999', INF, '1e999' ) as $stated ) {
			$this->assertSame( Api::WAIT_MAX, Api::wait( $stated ), self::shown( $stated ) );
		}

		foreach ( array( null, '', 'soon', 'Wed, 16 Dec 2026 07:28:00 GMT', array( 7 ), true, NAN ) as $stated ) {
			$this->assertNull( Api::wait( $stated ), self::shown( $stated ) );
		}
	}

	/**
	 * Rule: the bound is above every wait the queue acts on, so it changes no decision the queue makes (docs/ARCHITECTURE.md, section 5).
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_the_bound_is_above_every_wait_the_queue_acts_on(): void {
		$this->assertGreaterThan( Backoff::MAX_WAIT, Api::WAIT_MAX );
		$this->assertGreaterThan( SyncJob::MAX_WAIT, Api::WAIT_MAX );
	}

	/**
	 * Names a stated value in a failure message.
	 *
	 * @since 2.0.0
	 *
	 * @param mixed $stated What the platform stated.
	 * @return string The value when it can be written out, its type otherwise.
	 */
	private static function shown( mixed $stated ): string {
		if ( is_float( $stated ) && ! is_finite( $stated ) ) {
			// Not written out by PHP itself: since PHP 8.5 turning "not a number" into text warns.
			return is_nan( $stated ) ? 'not a number' : 'infinity';
		}
		return is_string( $stated ) || is_int( $stated ) || is_float( $stated ) ? gettype( $stated ) . ' ' . $stated : gettype( $stated );
	}
}
