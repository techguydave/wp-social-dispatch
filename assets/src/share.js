/**
 * What the account list, the one button and the short summaries work out from
 * an item: a row for every account, where each stands, and what "Share" will
 * do.
 *
 * Everything here is read off what the API answered. The server decides again
 * when something is done (docs/ARCHITECTURE.md, section 4.4).
 *
 * @since 2.2.0
 */

/**
 * WordPress dependencies
 */
import { dateI18n, getSettings } from '@wordpress/date';
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { platformFacts } from './api';
import {
	contentOf,
	isChanged,
	shapeOf,
	storedEdit,
} from './components/AccountFields';
import { formatLocal, formatTime, stateLabel } from './labels';

/**
 * The sign shown in place of a tick box for an account that can no longer be
 * ticked: a Dashicon by state.
 */
export const GLYPHS = {
	draft: 'edit',
	pending_approval: 'hourglass',
	approved: 'yes',
	scheduled: 'clock',
	sending: 'update',
	sent: 'yes-alt',
	failed: 'warning',
	syncing_edit: 'update',
	deleting: 'trash',
	deleted: 'trash',
	delete_failed: 'warning',
};

/**
 * Tells whether an event on its platform is behind the event in WordPress.
 *
 * @param {Object} target A target of the post.
 * @return {boolean} True when it is live and differs from what WordPress now holds.
 */
export function isBehind( target ) {
	return (
		target.state === 'sent' &&
		!! target.event &&
		!! target.event.out_of_date
	);
}

/**
 * Says why a platform does not show the event's latest changes yet.
 *
 * @param {Object} event The target's event summary, as the API gives it.
 * @return {string} One sentence: the update is on its way by itself, waits for approval, was rejected (since 2.1.0), or is simply not there yet.
 */
export function behindText( event ) {
	if ( event.sending ) {
		return __(
			'Your latest changes are on their way to the platform.',
			'social-dispatch'
		);
	}
	if ( event.rejected ) {
		return __(
			'The latest changes were rejected and are not on the platform. Open the post to see why.',
			'social-dispatch'
		);
	}
	if ( event.requested ) {
		return __(
			'The latest changes are waiting for approval before they go to the platform.',
			'social-dispatch'
		);
	}
	return __(
		'Your latest changes are not on the platform yet.',
		'social-dispatch'
	);
}

/**
 * Whether an account can still be ticked or unticked: it is not shared yet, or
 * it is a draft the user sees.
 *
 * @param {Object} row A row of the account list, as `rowsOf()` builds it.
 * @return {boolean} True for an account that is offered or a draft.
 */
export function isOpen( row ) {
	return (
		row.state === 'none' ||
		( row.state === 'draft' && ! row.target.partial )
	);
}

/**
 * Tells whether a row's target allows an action.
 *
 * @param {Object} row    A row of the account list.
 * @param {string} action The action, as the API lists it.
 * @return {boolean} True when the server says the user may take it.
 */
export function allows( row, action ) {
	return (
		!! row.target &&
		! row.target.partial &&
		( row.target.actions || [] ).includes( action )
	);
}

/**
 * Builds the rows of the account list: one for every account the item is
 * shared to, then one for every account it can still be shared to.
 *
 * A row keeps its key when its account is ticked or unticked, so the tick box
 * the user is on stays where it is.
 *
 * @param {Object}    item      The item, as the API returned it.
 * @param {Object}    edits     What the user chose for each target so far, by target ID.
 * @param {?string}   itemText  The item's text as typed so far, when it is edited on the same screen; otherwise null.
 * @param {Object}    mediaInfo What is known about attachments, by ID.
 * @param {?number[]} itemMedia The item's shared media as chosen so far, when it is edited on the same screen; otherwise null (since 2.3.0).
 * @return {Object[]} The rows: those on their way or out in the item's order, then those that can be ticked in the order of their accounts. Each has `key`, `target` (null when not shared), `account` (null when shared), `accountId`, `platform`, `name`, `state` ("none" when not shared), `custom` and `needsMedia`.
 */
export function rowsOf(
	item,
	edits = {},
	itemText = null,
	mediaInfo = {},
	itemMedia = null
) {
	const rows = item.targets.map( ( target, index ) => {
		const row = {
			key: `partial-${ index }`,
			target,
			account: null,
			accountId: 0,
			platform: target.platform,
			name: target.account_label,
			state: target.state,
			custom: false,
			needsMedia: false,
		};
		if ( target.partial ) {
			return row;
		}
		const edit = edits[ target.id ] || storedEdit( target );
		const { facts } = shapeOf( target, edit );
		return {
			...row,
			key: `account-${ target.account_id }`,
			accountId: target.account_id,
			custom: isChanged( edit ),
			needsMedia:
				target.state === 'draft' &&
				!! facts.requires_media &&
				contentOf( target, edit, itemText, mediaInfo, itemMedia ).media
					.length === 0,
		};
	} );
	( item.available_accounts || [] ).forEach( ( account ) =>
		rows.push( {
			key: `account-${ account.id }`,
			target: null,
			account,
			accountId: account.id,
			platform: account.platform,
			name: account.label,
			state: 'none',
			custom: false,
			needsMedia: false,
		} )
	);
	return [
		...rows.filter( ( row ) => ! isOpen( row ) ),
		...rows.filter( isOpen ).sort( ( a, b ) => a.accountId - b.accountId ),
	];
}

/**
 * A short date and time in the site's time zone and time format.
 *
 * @param {string} iso An RFC 3339 date-time.
 * @return {string} Such as "23 Dec, 19:33".
 */
export function shortTime( iso ) {
	return sprintf(
		/* translators: 1: day and month, such as "23 Dec", 2: time of day. */
		__( '%1$s, %2$s', 'social-dispatch' ),
		dateI18n( 'j M', iso ),
		dateI18n( getSettings().formats.time, iso )
	);
}

/**
 * The line under an account's name: where it stands.
 *
 * @param {Object} row A row of the account list.
 * @return {{text: string, full: string, tone: string}} The words as shown, the whole sentence where the shown words are short for it (otherwise empty), and whether they are "plain", "good", report a "problem", or "ask" the reader for something.
 */
export function statusOf( row ) {
	const name = platformFacts( row.platform ).name;
	const plain = ( text ) => ( { text, full: '', tone: 'plain' } );
	const { target } = row;
	if ( ! target ) {
		return plain( name );
	}
	if ( target.partial ) {
		return plain( stateLabel( row.state ) );
	}
	switch ( row.state ) {
		case 'draft':
			if ( target.rejection_comment ) {
				return {
					text: __( 'Rejected', 'social-dispatch' ),
					full: '',
					tone: 'problem',
				};
			}
			if ( row.needsMedia ) {
				return {
					text: __( 'Needs an image or a video', 'social-dispatch' ),
					full: '',
					tone: 'problem',
				};
			}
			if ( ! allows( row, 'remove' ) ) {
				// No tick box says that it is ticked, so the words do.
				return plain( stateLabel( row.state ) );
			}
			return plain(
				row.custom
					? sprintf(
							/* translators: %s: platform name. */
							__( '%s · Customised', 'social-dispatch' ),
							name
						)
					: name
			);
		case 'pending_approval':
			if ( allows( row, 'approve' ) || allows( row, 'reject' ) ) {
				return {
					text: __( 'Waiting for your approval', 'social-dispatch' ),
					full: '',
					tone: 'ask',
				};
			}
			return plain( stateLabel( row.state ) );
		case 'scheduled':
			if ( ! target.scheduled_at ) {
				return plain( stateLabel( row.state ) );
			}
			return {
				text: shortTime( target.scheduled_at ),
				full: sprintf(
					/* translators: %s: date and time. */
					__( 'Scheduled for %s', 'social-dispatch' ),
					formatTime( target.scheduled_at )
				),
				tone: 'plain',
			};
		case 'sent':
			if ( isBehind( target ) ) {
				if ( target.event.sending ) {
					return plain( __( 'Sent, updating', 'social-dispatch' ) );
				}
				return {
					text: target.event.requested
						? __( 'Sent, an update is waiting', 'social-dispatch' )
						: __( 'Sent, not up to date', 'social-dispatch' ),
					full: '',
					tone:
						target.event.requested && allows( row, 'edit_content' )
							? 'ask'
							: 'problem',
				};
			}
			return {
				text: stateLabel( row.state ),
				full: '',
				tone: 'good',
			};
		case 'failed':
		case 'delete_failed':
			return {
				text: stateLabel( row.state ),
				full: '',
				tone: 'problem',
			};
		default:
			return plain( stateLabel( row.state ) );
	}
}

/**
 * The drafts the one button will share, split by what happens to each.
 *
 * "Share" sends a draft where the user holds Send and submits it for approval
 * where they hold only Create (docs/ARCHITECTURE.md, Example 3).
 *
 * @param {Object[]} rows The rows of the account list.
 * @return {{sends: Object[], submits: Object[]}} The rows that are sent or scheduled, and those that go to approval.
 */
export function draftsOf( rows ) {
	const drafts = rows.filter(
		( row ) => row.state === 'draft' && isOpen( row )
	);
	return {
		sends: drafts.filter( ( row ) => allows( row, 'send' ) ),
		submits: drafts.filter(
			( row ) => ! allows( row, 'send' ) && allows( row, 'submit' )
		),
	};
}

/**
 * What the one button does, worked out from the accounts and the time.
 *
 * @param {Object[]} rows The rows of the account list.
 * @param {string}   when The chosen time; empty for at once.
 * @return {{count: number, label: string, enabled: boolean, line: string, note: string}} How many accounts it shares, the button's label, whether it can be pressed, a line that says where things stand, and a note when some accounts go to approval and others do not.
 */
export function plan( rows, when ) {
	const { sends, submits } = draftsOf( rows );
	const count = sends.length + submits.length;
	let label = when
		? __( 'Schedule', 'social-dispatch' )
		: __( 'Share now', 'social-dispatch' );
	if ( count > 0 && sends.length === 0 ) {
		label = __( 'Submit for approval', 'social-dispatch' );
	}
	return {
		count,
		label,
		enabled: count > 0,
		line:
			count === 0
				? __( 'Tick the accounts to share to.', 'social-dispatch' )
				: sprintf(
						/* translators: %d: number of accounts. */
						_n(
							'%d account ready to share.',
							'%d accounts ready to share.',
							count,
							'social-dispatch'
						),
						count
					),
		note:
			sends.length > 0 && submits.length > 0
				? sprintf(
						/* translators: %d: number of accounts. */
						_n(
							'%d of them goes to approval first.',
							'%d of them go to approval first.',
							submits.length,
							'social-dispatch'
						),
						submits.length
					)
				: '',
	};
}

/**
 * The accounts on which the post waits for this reader's decision.
 *
 * @param {Object[]} rows The rows of the account list.
 * @return {{approvable: Object[], rejectable: Object[], all: Object[]}} The rows the reader may approve, those they may reject, and both together.
 */
export function asksOf( rows ) {
	const pending = rows.filter( ( row ) => row.state === 'pending_approval' );
	const approvable = pending.filter( ( row ) => allows( row, 'approve' ) );
	const rejectable = pending.filter( ( row ) => allows( row, 'reject' ) );
	return {
		approvable,
		rejectable,
		all: pending.filter(
			( row ) => approvable.includes( row ) || rejectable.includes( row )
		),
	};
}

/**
 * Tells whether the reader can do anything at all with the post here.
 *
 * @param {Object[]} rows The rows of the account list.
 * @return {boolean} True when an account can be ticked, or a shared one allows an action.
 */
export function canAct( rows ) {
	return rows.some(
		( row ) =>
			isOpen( row ) ||
			( !! row.target &&
				! row.target.partial &&
				( row.target.actions || [] ).length > 0 )
	);
}

/**
 * A few words on where the post stands, for the editor's summary and the
 * checks around publishing.
 *
 * @param {?Object[]} rows The rows of the account list; null while unknown.
 * @return {string} Such as "3 accounts, 1 not shared yet".
 */
export function summaryOf( rows ) {
	const shared = ( rows || [] ).filter( ( row ) => !! row.target );
	if ( shared.length === 0 ) {
		return __( 'Not shared', 'social-dispatch' );
	}
	const accounts = sprintf(
		/* translators: %d: number of accounts. */
		_n( '%d account', '%d accounts', shared.length, 'social-dispatch' ),
		shared.length
	);
	const problems = shared.filter(
		( row ) => statusOf( row ).tone === 'problem'
	).length;
	const drafts = shared.filter( ( row ) => row.state === 'draft' ).length;
	// Two numbers, each with its own plural, so each half is worded by itself.
	let rest = '';
	if ( problems ) {
		rest = sprintf(
			/* translators: %d: number of accounts that need attention. Follows the number of accounts, as in "5 accounts, 1 needs attention". */
			_n(
				'%d needs attention',
				'%d need attention',
				problems,
				'social-dispatch'
			),
			problems
		);
	} else if ( drafts ) {
		rest = sprintf(
			/* translators: %d: number of accounts not shared yet. Follows the number of accounts, as in "3 accounts, 1 not shared yet". */
			_n(
				'%d not shared yet',
				'%d not shared yet',
				drafts,
				'social-dispatch'
			),
			drafts
		);
	}
	return rest
		? sprintf(
				/* translators: 1: the number of accounts, such as "5 accounts". 2: what stands out about them, such as "1 needs attention". */
				__( '%1$s, %2$s', 'social-dispatch' ),
				accounts,
				rest
			)
		: accounts;
}

/**
 * The time the drafts were last meant to go out, to offer it again.
 *
 * A post that was scheduled and then withdrawn, or submitted with a time and
 * then rejected, remembers its time (docs/ARCHITECTURE.md, T2). When every
 * draft that remembers one remembers the same, and it is still to come, the
 * "When" row starts on it, so a press of the button does not send at once
 * what was planned for later.
 *
 * @param {Object[]} rows The rows of the account list.
 * @param {number}   now  The current time in milliseconds.
 * @return {string} The time as "YYYY-MM-DDTHH:MM:SS" in the site's time zone; empty for none.
 */
export function wantedTime( rows, now = Date.now() ) {
	const times = rows
		.filter( ( row ) => row.state === 'draft' && isOpen( row ) )
		.map( ( row ) => row.target.scheduled_at )
		.filter( Boolean );
	const first = times[ 0 ];
	if (
		! first ||
		times.some( ( time ) => time !== first ) ||
		new Date( first ).getTime() <= now
	) {
		return '';
	}
	return dateI18n( 'Y-m-d\\TH:i:s', first );
}

/**
 * Describes what "Share" did, for a notice.
 *
 * @param {Object} result The API response, with `done` and `skipped` lists.
 * @param {string} when   The time that was chosen; empty for at once.
 * @return {string} One or more sentences.
 */
export function publishSummary( result, when = '' ) {
	const sent = result.done.filter(
		( row ) => row.transition === 'send'
	).length;
	const submitted = result.done.length - sent;
	const parts = [];
	if ( sent && when ) {
		parts.push(
			sprintf(
				/* translators: 1: number of accounts, 2: date and time. */
				_n(
					'%1$d account scheduled for %2$s.',
					'%1$d accounts scheduled for %2$s.',
					sent,
					'social-dispatch'
				),
				sent,
				formatLocal( when )
			)
		);
	} else if ( sent ) {
		parts.push(
			sprintf(
				/* translators: %d: number of accounts. */
				_n(
					'%d account scheduled to send.',
					'%d accounts scheduled to send.',
					sent,
					'social-dispatch'
				),
				sent
			)
		);
	}
	if ( submitted ) {
		parts.push(
			sprintf(
				/* translators: %d: number of accounts. */
				_n(
					'%d account submitted for approval.',
					'%d accounts submitted for approval.',
					submitted,
					'social-dispatch'
				),
				submitted
			)
		);
	}
	result.skipped.forEach( ( row ) => parts.push( row.message ) );
	return parts.length
		? parts.join( ' ' )
		: __( 'There was nothing to share.', 'social-dispatch' );
}

/**
 * Describes what rejecting the whole post did, for a notice (since 2.1.0).
 *
 * @param {Object} result The API response, with `done` and `skipped` lists.
 * @return {string} One or two sentences.
 */
export function rejectSummary( result ) {
	const parts = [
		sprintf(
			/* translators: %d: number of accounts. */
			_n(
				'Rejected on %d account.',
				'Rejected on %d accounts.',
				result.done.length,
				'social-dispatch'
			),
			result.done.length
		),
	];
	if ( result.skipped.length ) {
		parts.push(
			sprintf(
				/* translators: %d: number of accounts. */
				_n(
					'%d account was left as it was.',
					'%d accounts were left as they were.',
					result.skipped.length,
					'social-dispatch'
				),
				result.skipped.length
			)
		);
	}
	return parts.join( ' ' );
}

/**
 * Describes what approving every waiting account did, for a notice.
 *
 * @param {Object} result The API response, with `done` and `skipped` lists.
 * @return {string} One or more sentences.
 */
export function approveSummary( result ) {
	const parts = [];
	if ( result.done.length ) {
		parts.push(
			sprintf(
				/* translators: %d: number of accounts. */
				_n(
					'Approved on %d account and scheduled to send.',
					'Approved on %d accounts and scheduled to send.',
					result.done.length,
					'social-dispatch'
				),
				result.done.length
			)
		);
	}
	result.skipped.forEach( ( row ) => parts.push( row.message ) );
	return parts.length
		? parts.join( ' ' )
		: __( 'There was nothing to approve.', 'social-dispatch' );
}
