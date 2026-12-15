<?php
/**
 * A clock a test sets.
 *
 * @package SocialDispatch\Tests
 * @since   2.0.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Integration\Events;

use SocialDispatch\Workflow\Clock;

/**
 * Tells the time a test gave it, so "dates to come" can be moved without waiting.
 *
 * @since 2.0.0
 */
final class FixedClock implements Clock {

	/**
	 * Sets the clock.
	 *
	 * @since 2.0.0
	 *
	 * @param int $time The Unix time it tells.
	 */
	public function __construct( public int $time ) {
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 2.0.0
	 */
	public function now(): int {
		return $this->time;
	}
}
