/**
 * The reminder about wording written for one account.
 *
 * When an event changes in WordPress, its date, time and place are updated on
 * the platforms by themselves. A name, description or message written for one
 * account is that account's own and is sent again as it is, so the person who
 * changed the event is told once that it may need the new details too.
 *
 * @since 2.0.0
 */

/**
 * WordPress dependencies
 */
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Where the browser keeps which reminder a tab has already shown, by post.
 */
const SEEN_PREFIX = 'socdis-wording-';

/**
 * Finds the accounts whose own wording did not follow a change of the event.
 *
 * @param {?Object[]} targets The post's targets, or null when unknown.
 * @return {?{token: number, accounts: string[]}} The accounts' labels and the change they belong to; null when there is nothing to say.
 */
export function wordingToReview( targets ) {
	const stale = ( targets || [] ).filter(
		( target ) =>
			target.state === 'sent' &&
			!! target.event &&
			target.event.review > 0
	);
	if ( stale.length === 0 ) {
		return null;
	}
	return {
		token: Math.max( ...stale.map( ( target ) => target.event.review ) ),
		accounts: stale.map( ( target ) => target.account_label ),
	};
}

/**
 * Tells whether a reminder is new to this tab, and remembers it when so.
 *
 * Without this the reminder would come back with every reload and every look
 * at the platform's state for as long as the change is fresh.
 *
 * @param {number} postId The post being edited.
 * @param {number} token  The change the reminder belongs to.
 * @return {boolean} True the first time it is asked about this change.
 */
export function firstSight( postId, token ) {
	const key = SEEN_PREFIX + postId;
	try {
		if ( window.sessionStorage.getItem( key ) === String( token ) ) {
			return false;
		}
		window.sessionStorage.setItem( key, String( token ) );
	} catch {
		// A browser that keeps nothing shows the reminder again, which is the safer mistake.
	}
	return true;
}

/**
 * The reminder's text.
 *
 * @param {string[]} accounts The labels of the accounts with wording of their own.
 * @return {string} One or two sentences.
 */
export function wordingMessage( accounts ) {
	if ( accounts.length === 1 ) {
		return sprintf(
			/* translators: %s: the name of a connected account. */
			__(
				'The event changed. The wording written for %s was kept as it is: update it with the new details.',
				'social-dispatch'
			),
			accounts[ 0 ]
		);
	}
	return sprintf(
		/* translators: %d: number of accounts. */
		_n(
			'The event changed. The wording written for %d account was kept as it is: update it with the new details.',
			'The event changed. The wording written for %d accounts was kept as it is: update it with the new details.',
			accounts.length,
			'social-dispatch'
		),
		accounts.length
	);
}

/**
 * The label of the button that leads to the wording.
 *
 * @return {string} The label.
 */
export function wordingAction() {
	return __( 'Review the wording', 'social-dispatch' );
}
