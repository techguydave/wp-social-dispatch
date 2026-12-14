<?php
/**
 * The states a target can be in.
 *
 * Part of the per-target state machine (docs/ARCHITECTURE.md, section 3). Only
 * the Workflow service may change a target's state; this enum just names the
 * states and the properties that other code needs to ask about them.
 *
 * @package SocialDispatch
 * @since   0.1.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Workflow;

/**
 * A target's workflow state.
 *
 * @since 0.1.0
 */
enum State: string {

	/**
	 * Being written; not yet submitted or authorised.
	 *
	 * @since 0.1.0
	 */
	case Draft = 'draft';

	/**
	 * Submitted and waiting for someone with Approve on the account.
	 *
	 * @since 0.1.0
	 */
	case PendingApproval = 'pending_approval';

	/**
	 * Authorised, with no send job queued (for example after unscheduling).
	 *
	 * @since 0.1.0
	 */
	case Approved = 'approved';

	/**
	 * Authorised, with a send job queued for its time (which may be now).
	 *
	 * @since 0.1.0
	 */
	case Scheduled = 'scheduled';

	/**
	 * A send job has claimed the target and is talking to the platform.
	 *
	 * @since 0.1.0
	 */
	case Sending = 'sending';

	/**
	 * Live on the platform.
	 *
	 * @since 0.1.0
	 */
	case Sent = 'sent';

	/**
	 * Sending failed permanently or ran out of retries.
	 *
	 * @since 0.1.0
	 */
	case Failed = 'failed';

	/**
	 * An edit to a sent post is being pushed to the platform.
	 *
	 * @since 0.1.0
	 */
	case SyncingEdit = 'syncing_edit';

	/**
	 * A delete job is removing the post from the platform.
	 *
	 * @since 0.1.0
	 */
	case Deleting = 'deleting';

	/**
	 * Removed from the platform. The record is kept for the audit trail.
	 *
	 * @since 0.1.0
	 */
	case Deleted = 'deleted';

	/**
	 * The platform refused or failed the delete; the reason is recorded.
	 *
	 * @since 0.1.0
	 */
	case DeleteFailed = 'delete_failed';

	/**
	 * Whether a background job currently owns the target.
	 *
	 * While a job owns it, no user action may change it; this is what stops
	 * two requests from sending or deleting the same post twice.
	 *
	 * @since 0.1.0
	 *
	 * @return bool True for sending, syncing_edit and deleting.
	 */
	public function is_in_flight(): bool {
		return match ( $this ) {
			self::Sending, self::SyncingEdit, self::Deleting => true,
			default => false,
		};
	}

	/**
	 * Whether a post exists on the platform in this state.
	 *
	 * Used to warn before trashing a WordPress item that still has live
	 * social posts (threat model, threat 23).
	 *
	 * @since 0.1.0
	 *
	 * @return bool True when a remote post is believed to exist.
	 */
	public function has_live_post(): bool {
		return match ( $this ) {
			self::Sent, self::SyncingEdit, self::Deleting, self::DeleteFailed => true,
			default => false,
		};
	}

	/**
	 * Whether the target carries a valid publishing authorisation.
	 *
	 * Authorisation comes from an approval or a direct send, and is cleared
	 * whenever a target is withdrawn to draft or returned to pending.
	 *
	 * @since 0.1.0
	 *
	 * @return bool True for approved, scheduled, sending and failed.
	 */
	public function is_authorised(): bool {
		return match ( $this ) {
			self::Approved, self::Scheduled, self::Sending, self::Failed => true,
			default => false,
		};
	}
}
