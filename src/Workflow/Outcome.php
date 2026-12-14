<?php
/**
 * The result of asking the Workflow to change a target.
 *
 * Part of the per-target state machine (docs/ARCHITECTURE.md, section 3).
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Workflow;

use SocialDispatch\Targets\Target;

/**
 * Immutable outcome: done, or why not.
 *
 * "Denied" covers both a missing target and a forbidden one, so that callers
 * answer both the same way (section 4.4, uniform denial).
 *
 * @since 0.2.0
 */
final class Outcome {

	/**
	 * The change was committed.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const OK = 'ok';

	/**
	 * The target does not exist, or the user may not do this.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const DENIED = 'denied';

	/**
	 * The target is not in a state this transition leaves from.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const INVALID_STATE = 'invalid_state';

	/**
	 * A guard failed, such as invalid content or a time in the past.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const GUARD_FAILED = 'guard_failed';

	/**
	 * Another request or job changed the target first.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const CONFLICT = 'conflict';

	/**
	 * Builds an outcome.
	 *
	 * @since 0.2.0
	 *
	 * @param string      $status The constant above that applies.
	 * @param Target|null $target The target after a successful change.
	 * @param string|null $reason A machine-readable reason for a refusal, such as "comment_required"; callers translate it.
	 * @param string|null $detail For "content_invalid", the validator's user-safe message.
	 */
	private function __construct(
		public readonly string $status,
		public readonly ?Target $target = null,
		public readonly ?string $reason = null,
		public readonly ?string $detail = null,
	) {
	}

	/**
	 * A committed change.
	 *
	 * @since 0.2.0
	 *
	 * @param Target|null $target The target after the change.
	 * @return Outcome The outcome.
	 */
	public static function ok( ?Target $target ): Outcome {
		return new self( self::OK, $target );
	}

	/**
	 * A refusal, for any reason.
	 *
	 * @since 0.2.0
	 *
	 * @param string      $status One of the non-OK constants.
	 * @param string|null $reason A machine-readable reason.
	 * @param string|null $detail A user-safe detail, if any.
	 * @return Outcome The outcome.
	 */
	public static function refused( string $status, ?string $reason = null, ?string $detail = null ): Outcome {
		return new self( $status, null, $reason, $detail );
	}

	/**
	 * Whether the change was committed.
	 *
	 * @since 0.2.0
	 *
	 * @return bool True for OK.
	 */
	public function is_ok(): bool {
		return self::OK === $this->status;
	}
}
