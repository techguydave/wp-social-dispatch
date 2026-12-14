<?php
/**
 * A connect step failed.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Adapters;

/**
 * Thrown by an AuthStrategy. Its message is translated and safe to show.
 *
 * @since 0.2.0
 */
final class ConnectException extends \RuntimeException {

	/**
	 * Wraps a platform failure.
	 *
	 * @since 0.2.0
	 *
	 * @param Failure $failure The failure.
	 * @return ConnectException The exception.
	 */
	public static function from( Failure $failure ): ConnectException {
		return new self( $failure->message );
	}
}
