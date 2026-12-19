/**
 * Words for states, actions and times, shared by every screen.
 */

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';
import { dateI18n, getDate, getSettings } from '@wordpress/date';

/**
 * Returns the label of a target state (docs/ARCHITECTURE.md, section 3).
 *
 * @param {string} state The state name.
 * @return {string} The translated label; the name itself when unknown.
 */
export function stateLabel( state ) {
	const labels = {
		draft: __( 'Draft', 'social-dispatch' ),
		pending_approval: __( 'Waiting for approval', 'social-dispatch' ),
		approved: __( 'Approved, not scheduled', 'social-dispatch' ),
		scheduled: __( 'Scheduled', 'social-dispatch' ),
		sending: __( 'Sending', 'social-dispatch' ),
		sent: __( 'Sent', 'social-dispatch' ),
		failed: __( 'Failed', 'social-dispatch' ),
		syncing_edit: __( 'Updating the live post', 'social-dispatch' ),
		deleting: __( 'Deleting', 'social-dispatch' ),
		deleted: __( 'Deleted', 'social-dispatch' ),
		delete_failed: __( 'Delete failed', 'social-dispatch' ),
	};
	return labels[ state ] || state;
}

/**
 * Lists every state with its label, for filters.
 *
 * @return {Array<{value: string, label: string}>} Options in workflow order.
 */
export function stateOptions() {
	return [
		'draft',
		'pending_approval',
		'approved',
		'scheduled',
		'sending',
		'sent',
		'failed',
		'syncing_edit',
		'deleting',
		'deleted',
		'delete_failed',
	].map( ( value ) => ( { value, label: stateLabel( value ) } ) );
}

/**
 * Returns the button label of a target action.
 *
 * @param {string} action The action name, as the API lists it.
 * @return {string} The translated label; the name itself when unknown.
 */
export function actionLabel( action ) {
	const labels = {
		submit: __( 'Submit for approval', 'social-dispatch' ),
		send: __( 'Send', 'social-dispatch' ),
		approve: __( 'Approve', 'social-dispatch' ),
		reject: __( 'Reject', 'social-dispatch' ),
		withdraw: __( 'Withdraw to draft', 'social-dispatch' ),
		unschedule: __( 'Unschedule', 'social-dispatch' ),
		reschedule: __( 'Reschedule', 'social-dispatch' ),
		retry: __( 'Retry', 'social-dispatch' ),
		delete: __( 'Delete from platform', 'social-dispatch' ),
		delete_and_repost: __( 'Delete and repost', 'social-dispatch' ),
	};
	return labels[ action ] || action;
}

/**
 * Returns the label of a grant action (docs/ARCHITECTURE.md, section 4.1).
 *
 * @param {string} action The action name.
 * @return {string} The translated label; the name itself when unknown.
 */
export function grantLabel( action ) {
	const labels = {
		view: __( 'View only', 'social-dispatch' ),
		create: __( 'Create', 'social-dispatch' ),
		send: __( 'Send', 'social-dispatch' ),
		approve: __( 'Approve', 'social-dispatch' ),
		manage: __( 'Manage', 'social-dispatch' ),
		delete: __( 'Delete', 'social-dispatch' ),
	};
	return labels[ action ] || action;
}

/**
 * Formats a UTC date-time from the API in the site's timezone and format.
 *
 * @param {?string} iso An RFC 3339 date-time, or null.
 * @return {string} The formatted time; an empty string for null.
 */
export function formatTime( iso ) {
	return iso ? dateI18n( getSettings().formats.datetime, iso ) : '';
}

/**
 * Converts the value of a date-time field, entered in the site's timezone, to
 * the UTC date-time the API takes.
 *
 * @param {string} local A "YYYY-MM-DDTHH:MM" value, or an empty string.
 * @return {?string} The RFC 3339 date-time, or null for an empty or invalid value.
 */
export function toUtc( local ) {
	if ( ! local ) {
		return null;
	}
	const date = getDate( local );
	return Number.isNaN( date.getTime() ) ? null : date.toISOString();
}

/**
 * Returns the sentence shown after a target action succeeded.
 *
 * @param {string} action The action name, as the API lists it.
 * @return {string} The translated sentence.
 */
export function doneLabel( action ) {
	const labels = {
		submit: __( 'Submitted for approval.', 'social-dispatch' ),
		send: __( 'Scheduled to send.', 'social-dispatch' ),
		approve: __( 'Approved and scheduled to send.', 'social-dispatch' ),
		reject: __( 'Rejected. The author has been told.', 'social-dispatch' ),
		withdraw: __( 'Withdrawn to draft.', 'social-dispatch' ),
		unschedule: __( 'Taken off the schedule.', 'social-dispatch' ),
		reschedule: __( 'Rescheduled.', 'social-dispatch' ),
		retry: __( 'Queued to send again.', 'social-dispatch' ),
		delete: __(
			'The live post is being deleted from the platform.',
			'social-dispatch'
		),
		delete_and_repost: __(
			'The live post is being deleted and will be posted again.',
			'social-dispatch'
		),
	};
	return labels[ action ] || __( 'Done.', 'social-dispatch' );
}

/**
 * Measures a text the way a platform counts it (SocialDispatch\Adapters\TextMeter).
 *
 * The count drives the counters only; the server measures again before
 * anything is submitted or sent.
 *
 * @param {string} text The text.
 * @param {string} unit "characters", "graphemes" or "threads".
 * @return {number} The length in that unit.
 */
export function textLength( text, unit ) {
	if ( unit === 'graphemes' ) {
		return typeof Intl !== 'undefined' && Intl.Segmenter
			? Array.from( new Intl.Segmenter().segment( text ) ).length
			: Array.from( text ).length;
	}
	if ( unit === 'threads' ) {
		// Threads counts an emoji as the bytes it takes, and everything else as one.
		const emoji =
			text.match(
				/[\u200D\u20E3\uFE0F\u2190-\u21FF\u2300-\u23FF\u2460-\u24FF\u25A0-\u27BF\u2900-\u297F\u2B00-\u2BFF\u3030\u303D\u3297\u3299\u{1F000}-\u{1FAFF}\u{E0020}-\u{E007F}]/gu
			) || [];
		const bytes = emoji.reduce(
			( sum, character ) =>
				sum + new TextEncoder().encode( character ).length,
			0
		);
		return Array.from( text ).length - emoji.length + bytes;
	}
	// UTF-16 units: a character outside the Basic Multilingual Plane counts as two.
	return text.length;
}

/**
 * Names the site's time zone, for labels beside times.
 *
 * @return {string} Such as "Europe/Berlin" or "UTC+2".
 */
export function siteTimeZone() {
	const zone = getSettings().timezone || {};
	if ( zone.string ) {
		return zone.string.replace( /_/g, ' ' );
	}
	return zone.offsetFormatted && String( zone.offset ) !== '0'
		? `UTC${ Number( zone.offset ) > 0 ? '+' : '' }${
				zone.offsetFormatted
			}`
		: 'UTC';
}

/**
 * Formats a date-time typed in the site's time zone, for display.
 *
 * @param {string} local A "YYYY-MM-DDTHH:MM" or "YYYY-MM-DDTHH:MM:SS" value.
 * @return {string} The formatted time; an empty string for an empty or invalid value.
 */
export function formatLocal( local ) {
	const utc = toUtc( local );
	return utc ? formatTime( utc ) : '';
}
