<?php
/**
 * Outcome of an edit, delete or health call.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Adapters;

/**
 * Success, or a classified failure.
 *
 * @since 0.2.0
 */
final class Result {

	/**
	 * Builds a result.
	 *
	 * @since 0.2.0
	 *
	 * @param Failure|null         $failure Null on success.
	 * @param array<string, mixed> $data    Extra facts, such as a quota snapshot from a health check.
	 */
	private function __construct(
		public readonly ?Failure $failure,
		public readonly array $data = array(),
	) {
	}

	/**
	 * A success.
	 *
	 * @since 0.2.0
	 *
	 * @param array<string, mixed> $data Extra facts.
	 * @return Result The result.
	 */
	public static function ok( array $data = array() ): Result {
		return new self( null, $data );
	}

	/**
	 * A failure.
	 *
	 * @since 0.2.0
	 *
	 * @param Failure $failure Why.
	 * @return Result The result.
	 */
	public static function failed( Failure $failure ): Result {
		return new self( $failure );
	}

	/**
	 * Whether the call succeeded.
	 *
	 * @since 0.2.0
	 *
	 * @return bool True on success.
	 */
	public function is_ok(): bool {
		return null === $this->failure;
	}
}
