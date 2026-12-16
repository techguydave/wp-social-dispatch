<?php
/**
 * Stands for a redirect in tests.
 *
 * @package SocialDispatch\Tests
 * @since   2.0.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Integration;

use RuntimeException;

/**
 * Thrown in place of a redirect, so that the `exit` after it is never reached.
 *
 * It carries the address the browser was sent to
 * (`IntegrationTestCase::redirect_of()`).
 *
 * @since 2.0.0
 */
final class Redirected extends RuntimeException {

	/**
	 * Makes the stand-in for one redirect.
	 *
	 * @since 2.0.0
	 *
	 * @param string $location Where the browser was sent, as the code under test gave it to WordPress.
	 */
	public function __construct(
		/**
		 * Where the browser was sent.
		 *
		 * @since 2.0.0
		 * @var string
		 */
		public readonly string $location,
	) {
		parent::__construct( 'The code under test answered with a redirect.' );
	}
}
