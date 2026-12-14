<?php
/**
 * Outcome of a publish or poll call.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Adapters;

/**
 * Done, still pending on the platform, or failed.
 *
 * @since 0.2.0
 */
final class PublishResult {

	/**
	 * Builds a result.
	 *
	 * @since 0.2.0
	 *
	 * @param string               $remote_id    The post's ID on the platform, when done.
	 * @param string               $remote_url   Its public URL, when the platform has one.
	 * @param array<string, mixed> $remote_state What a later poll needs (container IDs), when pending.
	 * @param int                  $delay        Seconds until the next poll, when pending.
	 * @param Failure|null         $failure      Set when the call failed.
	 */
	private function __construct(
		public readonly string $remote_id = '',
		public readonly string $remote_url = '',
		public readonly array $remote_state = array(),
		public readonly int $delay = 0,
		public readonly ?Failure $failure = null,
	) {
	}

	/**
	 * The post is live.
	 *
	 * @since 0.2.0
	 *
	 * @param string $remote_id  The post's ID on the platform.
	 * @param string $remote_url Its public URL; empty when there is none.
	 * @return PublishResult The result.
	 */
	public static function done( string $remote_id, string $remote_url = '' ): PublishResult {
		return new self( $remote_id, $remote_url );
	}

	/**
	 * The platform is still processing; poll again later.
	 *
	 * @since 0.2.0
	 *
	 * @param array<string, mixed> $remote_state What the poll needs.
	 * @param int                  $delay        Seconds until the next poll.
	 * @return PublishResult The result.
	 */
	public static function pending( array $remote_state, int $delay = 30 ): PublishResult {
		return new self( '', '', $remote_state, max( 1, $delay ) );
	}

	/**
	 * The call failed.
	 *
	 * @since 0.2.0
	 *
	 * @param Failure $failure Why.
	 * @return PublishResult The result.
	 */
	public static function failed( Failure $failure ): PublishResult {
		return new self( '', '', array(), 0, $failure );
	}

	/**
	 * Whether the post is live.
	 *
	 * @since 0.2.0
	 *
	 * @return bool True when done.
	 */
	public function is_done(): bool {
		return null === $this->failure && '' !== $this->remote_id;
	}

	/**
	 * Whether the platform is still processing.
	 *
	 * @since 0.2.0
	 *
	 * @return bool True when pending.
	 */
	public function is_pending(): bool {
		return null === $this->failure && '' === $this->remote_id;
	}
}
