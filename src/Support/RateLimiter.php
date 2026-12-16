<?php
/**
 * Per-user sliding-window rate limits.
 *
 * See docs/ARCHITECTURE.md, section 9 and threat 18: grant changes and bulk
 * actions each have a sliding-window counter per user, kept in a transient.
 * The same counter bounds how many refused grant changes of one user are
 * written to the audit log (threat 19, since 2.0.0).
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Support;

use SocialDispatch\Workflow\Clock;

/**
 * Counts a user's recent requests in a bucket and says when there are too many.
 *
 * @since 0.2.0
 */
final class RateLimiter {

	/**
	 * Bucket: grant changes.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const GRANTS = 'grants';

	/**
	 * Bucket: bulk target actions.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const BULK = 'bulk';

	/**
	 * Bucket for connect attempts and app credential changes.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const CONNECT = 'connect';

	/**
	 * Bucket for on-demand account health checks, each of which calls a platform.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const HEALTH = 'health';

	/**
	 * Bucket for saving the global settings and re-encrypting stored credentials.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const SETTINGS = 'settings';

	/**
	 * Bucket for the audit entries of refused grant changes: how many of one user's refusals are written down.
	 *
	 * @since 2.0.0
	 * @var string
	 */
	public const REFUSALS = 'refusals';

	/**
	 * Requests allowed per window, by bucket.
	 *
	 * @since 0.2.0
	 * @var array<string, int>
	 */
	private const LIMITS = array(
		self::GRANTS   => 60,
		self::BULK     => 10,
		self::CONNECT  => 10,
		self::HEALTH   => 10,
		self::SETTINGS => 10,
		self::REFUSALS => 20,
	);

	/**
	 * Length of the window, in seconds.
	 *
	 * @since 0.2.0
	 * @var int
	 */
	public const WINDOW = 60;

	/**
	 * Builds the limiter.
	 *
	 * @since 0.2.0
	 *
	 * @param Clock $clock Current time.
	 */
	public function __construct( private readonly Clock $clock ) {
	}

	/**
	 * The number of requests a bucket allows per window.
	 *
	 * @since 0.2.0
	 *
	 * @param string $bucket One of the bucket constants.
	 * @return int The limit; 0 for an unknown bucket, which therefore allows nothing.
	 */
	public static function limit( string $bucket ): int {
		return self::LIMITS[ $bucket ] ?? 0;
	}

	/**
	 * Counts one request and says whether it is within the limit.
	 *
	 * A refused request is not counted, so a blocked user is let back in as
	 * soon as their earlier requests leave the window.
	 *
	 * @since 0.2.0
	 *
	 * @param string $bucket  One of the bucket constants.
	 * @param int    $user_id The user.
	 * @return bool True when the request may go ahead.
	 */
	public function allow( string $bucket, int $user_id ): bool {
		$now    = $this->clock->now();
		$key    = 'socdis_rl_' . $bucket . '_' . $user_id;
		$stored = get_transient( $key );
		$recent = array();
		foreach ( is_array( $stored ) ? $stored : array() as $time ) {
			if ( is_int( $time ) && $time > $now - self::WINDOW ) {
				$recent[] = $time;
			}
		}

		if ( count( $recent ) >= self::limit( $bucket ) ) {
			return false;
		}

		$recent[] = $now;
		set_transient( $key, $recent, self::WINDOW );
		return true;
	}
}
