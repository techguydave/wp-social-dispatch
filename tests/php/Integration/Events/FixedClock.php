<?php
/**
 * A clock a test sets.
 *
 * @package SocialDispatch\Tests
 * @since   1.6.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Integration\Events;

use SocialDispatch\Workflow\Clock;

/**
 * Tells the time a test gave it, so "dates to come" can be moved without waiting.
 *
 * @since 1.6.0
 */
final class FixedClock implements Clock {

	/**
	 * Sets the clock.
	 *
	 * @since 1.6.0
	 *
	 * @param int $time The Unix time it tells.
	 */
	public function __construct( public int $time ) {
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 1.6.0
	 */
	public function now(): int {
		return $this->time;
	}
}
