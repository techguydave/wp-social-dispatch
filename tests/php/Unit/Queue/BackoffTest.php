<?php
/**
 * Unit tests for retry delays.
 *
 * @package SocialDispatch\Tests
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Unit\Queue;

use PHPUnit\Framework\TestCase;
use SocialDispatch\Queue\Backoff;

/**
 * Protects "Retry and backoff" in docs/ARCHITECTURE.md, section 5.
 *
 * @since 0.2.0
 * @covers \SocialDispatch\Queue\Backoff
 */
final class BackoffTest extends TestCase {

	/**
	 * Rule: retries wait 1, 5, 15, 60 and 180 minutes.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_delays_follow_the_documented_steps(): void {
		$this->assertSame( 60, Backoff::delay( 1, 0.0 ) );
		$this->assertSame( 300, Backoff::delay( 2, 0.0 ) );
		$this->assertSame( 900, Backoff::delay( 3, 0.0 ) );
		$this->assertSame( 3600, Backoff::delay( 4, 0.0 ) );
		$this->assertSame( 10800, Backoff::delay( 5, 0.0 ) );
	}

	/**
	 * Rule: attempts outside the table use its nearest step instead of failing.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_out_of_range_attempts_are_clamped(): void {
		$this->assertSame( 60, Backoff::delay( 0, 0.0 ) );
		$this->assertSame( 60, Backoff::delay( -3, 0.0 ) );
		$this->assertSame( 10800, Backoff::delay( 9, 0.0 ) );
	}

	/**
	 * Rule: jitter adds up to 20% and never shortens a delay.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_jitter_adds_up_to_a_fifth(): void {
		$this->assertSame( 72, Backoff::delay( 1, 1.0 ) );
		$this->assertSame( 66, Backoff::delay( 1, 0.5 ) );
		$this->assertSame( 72, Backoff::delay( 1, 7.0 ) );
		$this->assertSame( 60, Backoff::delay( 1, -1.0 ) );
	}

	/**
	 * Rule: a 429 uses the platform's own wait when it is longer, capped at a day.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_the_platforms_wait_wins_when_longer(): void {
		$this->assertSame( 600, Backoff::delay( 1, 0.0, 600 ) );
		$this->assertSame( 60, Backoff::delay( 1, 0.0, 5 ) );
		$this->assertSame( 86400, Backoff::delay( 1, 0.0, 999999 ) );
		$this->assertSame( 60, Backoff::delay( 1, 0.0, null ) );
	}
}
