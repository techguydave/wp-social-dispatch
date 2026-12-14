<?php
/**
 * The real clock.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Support;

use SocialDispatch\Workflow\Clock;

/**
 * Returns time().
 *
 * @since 0.2.0
 */
final class SystemClock implements Clock {

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.2.0
	 *
	 * @return int The current Unix time.
	 */
	#[\Override]
	public function now(): int {
		return time();
	}
}
