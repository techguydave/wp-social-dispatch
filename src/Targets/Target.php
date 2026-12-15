<?php
/**
 * A target: one WordPress item shared to one account.
 *
 * Mirrors a row of the socdis_targets table (docs/ARCHITECTURE.md, section 2).
 * Read-only: only Workflow changes state, through the TargetStore.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Targets;

use SocialDispatch\Workflow\State;

/**
 * Immutable snapshot of a target row.
 *
 * @since 0.2.0
 */
final class Target {

	/**
	 * Builds the snapshot.
	 *
	 * @since 0.2.0
	 *
	 * @param int                       $id                   Row ID.
	 * @param int                       $item_id              WordPress post ID.
	 * @param int                       $account_id           Account ID.
	 * @param int                       $author_id            User who created the target; 0 when orphaned.
	 * @param string                    $author_name          Author display name snapshot.
	 * @param int|null                  $last_draft_editor_id Last user who edited under Create rights.
	 * @param State                     $state                Workflow state.
	 * @param array<string, mixed>|null $override             Per-target content override.
	 * @param int|null                  $scheduled_at         Unix time of the send, or null to inherit.
	 * @param int|null                  $authorized_by        User whose approval or send authorised publication.
	 * @param string|null               $authorized_via       'approve' or 'send'.
	 * @param string|null               $authorized_hash      SHA-256 of the content at authorisation.
	 * @param int                       $attempts             Attempts in the current run.
	 * @param string|null               $remote_id            Platform post ID once sent.
	 * @param string|null               $remote_url           Platform post URL once sent.
	 * @param string|null               $last_error           Scrubbed, user-safe error.
	 * @param string|null               $rejection_comment    Approver's comment on rejection.
	 * @param array<string, mixed>|null $remote_state         Job progress: container IDs while sending, the last synced override while an edit syncs.
	 */
	public function __construct(
		public readonly int $id,
		public readonly int $item_id,
		public readonly int $account_id,
		public readonly int $author_id,
		public readonly string $author_name,
		public readonly ?int $last_draft_editor_id,
		public readonly State $state,
		public readonly ?array $override,
		public readonly ?int $scheduled_at,
		public readonly ?int $authorized_by,
		public readonly ?string $authorized_via,
		public readonly ?string $authorized_hash,
		public readonly int $attempts = 0,
		public readonly ?string $remote_id = null,
		public readonly ?string $remote_url = null,
		public readonly ?string $last_error = null,
		public readonly ?string $rejection_comment = null,
		public readonly ?array $remote_state = null,
	) {
	}

	/**
	 * Returns a copy with a different override, for validating proposed content.
	 *
	 * @since 0.2.0
	 *
	 * @param array<string, mixed>|null $override The proposed override.
	 * @return Target The copy; the stored target is unchanged.
	 */
	public function with_override( ?array $override ): Target {
		return new self(
			$this->id,
			$this->item_id,
			$this->account_id,
			$this->author_id,
			$this->author_name,
			$this->last_draft_editor_id,
			$this->state,
			$override,
			$this->scheduled_at,
			$this->authorized_by,
			$this->authorized_via,
			$this->authorized_hash,
			$this->attempts,
			$this->remote_id,
			$this->remote_url,
			$this->last_error,
			$this->rejection_comment,
			$this->remote_state
		);
	}

	/**
	 * A copy of the target that points at another live post or event.
	 *
	 * An event target can have several events on a platform, one per date; an
	 * adapter is handed the target as if the date in hand were its only one.
	 *
	 * @since 1.6.0
	 *
	 * @param string|null $remote_id  The platform's ID of the post or event.
	 * @param string|null $remote_url Its address.
	 * @return Target The copy.
	 */
	public function with_remote( ?string $remote_id, ?string $remote_url ): Target {
		return new self(
			$this->id,
			$this->item_id,
			$this->account_id,
			$this->author_id,
			$this->author_name,
			$this->last_draft_editor_id,
			$this->state,
			$this->override,
			$this->scheduled_at,
			$this->authorized_by,
			$this->authorized_via,
			$this->authorized_hash,
			$this->attempts,
			$remote_id,
			$remote_url,
			$this->last_error,
			$this->rejection_comment,
			$this->remote_state
		);
	}
}
