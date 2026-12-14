<?php
/**
 * Why a platform call did not succeed.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Adapters;

/**
 * A classified failure (docs/ARCHITECTURE.md, section 5, "Retry and backoff").
 *
 * The message is safe to show to users: adapters build it from their own
 * words plus platform text that has been through the scrubber.
 *
 * @since 0.2.0
 */
final class Failure {

	/**
	 * Worth trying again: network error, 5xx, 429.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const RETRYABLE = 'retryable';

	/**
	 * The platform rejected the credentials; the account needs reconnecting.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const AUTH = 'auth';

	/**
	 * Trying again will not help: validation and other 4xx errors.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const PERMANENT = 'permanent';

	/**
	 * Builds a failure.
	 *
	 * @since 0.2.0
	 *
	 * @param string   $kind        One of the class constants.
	 * @param string   $message     User-safe description.
	 * @param int|null $retry_after Seconds the platform asked us to wait, if it said.
	 */
	public function __construct(
		public readonly string $kind,
		public readonly string $message,
		public readonly ?int $retry_after = null,
	) {
	}

	/**
	 * A failure worth retrying.
	 *
	 * @since 0.2.0
	 *
	 * @param string   $message     User-safe description.
	 * @param int|null $retry_after Seconds to wait, if the platform said.
	 * @return Failure The failure.
	 */
	public static function retryable( string $message, ?int $retry_after = null ): Failure {
		return new self( self::RETRYABLE, $message, $retry_after );
	}

	/**
	 * A rejected credential.
	 *
	 * @since 0.2.0
	 *
	 * @param string $message User-safe description.
	 * @return Failure The failure.
	 */
	public static function auth( string $message ): Failure {
		return new self( self::AUTH, $message );
	}

	/**
	 * A failure that retrying cannot fix.
	 *
	 * @since 0.2.0
	 *
	 * @param string $message User-safe description.
	 * @return Failure The failure.
	 */
	public static function permanent( string $message ): Failure {
		return new self( self::PERMANENT, $message );
	}
}
