<?php
/**
 * One event made on a platform.
 *
 * @package SocialDispatch
 * @since   2.0.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Events;

/**
 * A row of `socdis_event_occurrences`: one date of a target's event, as it stands on the platform.
 *
 * @since 2.0.0
 */
final class OccurrenceRow {

	/**
	 * The event exists on the platform.
	 *
	 * @since 2.0.0
	 * @var string
	 */
	public const LIVE = 'live';

	/**
	 * The plugin deleted the event from the platform.
	 *
	 * @since 2.0.0
	 * @var string
	 */
	public const DELETED = 'deleted';

	/**
	 * The date is gone from WordPress but its event was left on the platform,
	 * because nobody with the Delete right has asked for it to go (threat 23).
	 *
	 * @since 2.0.0
	 * @var string
	 */
	public const ORPHANED = 'orphaned';

	/**
	 * The key of the row that is not a date: the message posted beside the
	 * event, on an account that does both and whose author chose both.
	 *
	 * No date has this key: a date's key is "single" or starts with "d".
	 *
	 * @since 2.0.0
	 * @var string
	 */
	public const MESSAGE = 'message';

	/**
	 * Builds a row.
	 *
	 * @since 2.0.0
	 *
	 * @param int         $id         Row ID.
	 * @param int         $target_id  The target.
	 * @param string      $key        Which date of the event this is.
	 * @param int         $start      Start as last sent, as Unix time.
	 * @param int         $end        End as last sent.
	 * @param string|null $remote_id  The platform's ID of the event.
	 * @param string|null $remote_url Its address.
	 * @param string      $status     One of the constants.
	 * @param string      $hash       The hash of the target's content when the event was last sent.
	 */
	public function __construct(
		public readonly int $id,
		public readonly int $target_id,
		public readonly string $key,
		public readonly int $start,
		public readonly int $end,
		public readonly ?string $remote_id,
		public readonly ?string $remote_url,
		public readonly string $status,
		public readonly string $hash,
	) {
	}

	/**
	 * Tells whether the event exists on the platform.
	 *
	 * @since 2.0.0
	 *
	 * @return bool True for a live row with a platform ID.
	 */
	public function is_live(): bool {
		return self::LIVE === $this->status && null !== $this->remote_id && '' !== $this->remote_id;
	}
}
