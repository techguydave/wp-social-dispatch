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
