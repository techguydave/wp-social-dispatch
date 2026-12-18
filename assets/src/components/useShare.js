/**
 * The state behind every place a post is shared from: the block editor's
 * sidebar, the box on a classic edit screen and the composer.
 *
 * It holds the item as the API returned it, everything the user typed or
 * chose since, and the requests that store, share and change it. The short
 * account list and the composer draw the same state, so what is typed in one
 * is what the other shares.
 *
 * Everything the user types, for the post and for each account, is held here
 * and stored by one Save button. Any other action stores it first, so nothing
 * typed is lost and nothing unsaved is sent.
 *
 * @since 2.2.0
 */

/**
 * WordPress dependencies
 */
import { useEvent } from '@wordpress/compose';
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { errorMessage, get, send } from '../api';
import { doneLabel, toUtc } from '../labels';
import {
	approveSummary,
	asksOf,
	publishSummary,
	rejectSummary,
	rowsOf,
	wantedTime,
} from '../share';
import { overrideFor, storedEdit } from './AccountFields';
import { useFeedback } from './Feedback';

/**
 * Loads an item and keeps what the user does with it.
 *
 * @param {number}                    itemId          The WordPress post ID of the item.
 * @param {Object}                    options         What the place that shows the item needs.
 * @param {boolean}                   options.enabled False while the post cannot be shared yet (it was never saved), so nothing is loaded.
 * @param {number}                    options.refresh Change it when the post itself was saved elsewhere on the screen: the item is then loaded again, unless that would lose something typed here.
 * @param {?(item: Object) => void}   options.onSaved Called with the item after each change that was stored.
 * @param {?(dirty: boolean) => void} options.onDirty Called when unsaved changes appear or are gone.
 * @return {Object} The item (`null` while loading, `false` when there is nothing the user may see), its rows, what was typed, and the functions that change it.
 */
export function useShare(
	itemId,
	{ enabled = true, refresh = 0, onSaved = null, onDirty = null } = {}
) {
	const [ item, setItem ] = useState( null );
	const [ text, setText ] = useState( '' );
	const [ media, setMedia ] = useState( [] );
	const [ edits, setEdits ] = useState( {} );
	const [ mediaInfo, setMediaInfo ] = useState( {} );
	const [ chosenWhen, setChosenWhen ] = useState( undefined );
	const [ busy, setBusy ] = useState( false );
	const [ selected, setSelected ] = useState( null );
	const [ liveEdit, setLiveEdit ] = useState( null );
	const [ ticking, setTicking ] = useState( {} );
	const [ composing, setComposing ] = useState( false );
	const [ said, setSaid ] = useState( 0 );
	const { element: notice, notify: show, clear } = useFeedback();
	const loadedFor = useRef( refresh );
	// Set while a request runs, before the screen has drawn that one does, so that two can never start together.
	const working = useRef( false );

	/**
	 * Shows the outcome of what the user just did.
	 *
	 * Each place that draws the notice brings it into view when `said` changes.
	 *
	 * @param {string} status "success", "warning" or "error".
	 * @param {string} words  What to say.
	 * @return {void}
	 */
	const notify = useCallback(
		( status, words ) => {
			show( status, words );
			setSaid( ( count ) => count + 1 );
		},
		[ show ]
	);

	/**
	 * Stores a freshly loaded item, and starts again from what it holds.
	 *
	 * @param {Object} loaded The item, as the API returned it.
	 * @return {void}
	 */
	const accept = useCallback( ( loaded ) => {
		const fresh = {};
		const known = {};
		const shared = [];
		loaded.targets.forEach( ( target ) => {
			if ( ! target.partial ) {
				shared.push( `account-${ target.account_id }` );
				fresh[ target.id ] = storedEdit( target );
				( target.media_preview || [] ).forEach( ( one ) => {
					known[ one.id ] = one;
				} );
			}
		} );
		( loaded.media_preview || [] ).forEach( ( one ) => {
			known[ one.id ] = one;
		} );
		setItem( loaded );
		setText( loaded.text ?? '' );
		setMedia( loaded.media ?? [] );
		setEdits( fresh );
		setMediaInfo( ( current ) => ( { ...current, ...known } ) );
		// A tick that the item now shows is done; one that is still wished for stays, and its request follows.
		setTicking( ( current ) =>
			Object.fromEntries(
				Object.entries( current ).filter(
					( [ key, on ] ) => on !== shared.includes( key )
				)
			)
		);
		setLiveEdit( null );
	}, [] );

	const load = useCallback( async () => {
		try {
			accept( await get( `/items/${ itemId }` ) );
		} catch {
			setItem( false );
		}
	}, [ itemId, accept ] );

	useEffect( () => {
		if ( enabled ) {
			load();
		}
	}, [ enabled, load ] );

	const targets = item ? item.targets.filter( ( one ) => ! one.partial ) : [];
	const editsText = !! item && item.is_social_post && item.can_edit;
	const textDirty = !! item && item.can_edit && text !== ( item.text ?? '' );
	// Since 2.3.0 the post's editors choose the media every account gets; a shared post keeps it once it has a record, which its first account makes.
	const editsMedia = !! item && item.can_edit && Array.isArray( item.media );
	const mediaSavable = editsMedia && ( editsText || item.record_id > 0 );
	const mediaDirty =
		editsMedia &&
		JSON.stringify( media ) !== JSON.stringify( item.media ?? [] );

	/**
	 * Returns what the user chose for a target so far.
	 *
	 * @param {Object} target The target.
	 * @return {Object} The overridden fields, as `storedEdit()` shapes them.
	 */
	const editOf = ( target ) => edits[ target.id ] || storedEdit( target );

	/**
	 * Tells whether what the user chose for a target differs from what is stored.
	 *
	 * @param {Object} target The target.
	 * @return {boolean} True when there is something to save.
	 */
	const changed = ( target ) =>
		!! edits[ target.id ] &&
		JSON.stringify( edits[ target.id ] ) !==
			JSON.stringify( storedEdit( target ) );

	// A live post is updated by its own button, because saving it changes what the public sees.
	const saveable = targets.filter(
		( target ) =>
			target.state !== 'sent' &&
			( target.actions || [] ).includes( 'edit_content' ) &&
			changed( target )
	);
	const dirty = textDirty || mediaDirty || targets.some( changed );
	// The Social Posts list finds a post written for social accounts through the accounts it is shared to, so such a post is stored once it has one: ticking an account stores the text with it.
	const needsAccount = editsText && item.targets.length === 0;
	const canSave =
		editsText ||
		mediaSavable ||
		targets.some(
			( target ) =>
				target.state !== 'sent' &&
				( target.actions || [] ).includes( 'edit_content' )
		);

	useEffect( () => {
		if ( onDirty ) {
			onDirty( dirty );
		}
	}, [ dirty, onDirty ] );

	useEffect( () => {
		if ( loadedFor.current === refresh ) {
			return;
		}
		loadedFor.current = refresh;
		// The post was saved outside this state, so what is shown of it may be out of date, and the server refuses to approve or send content the screen did not show. With unsaved changes the next action stores them and loads the item again.
		if ( enabled && ! dirty && ! busy ) {
			load();
		}
	}, [ refresh, enabled, dirty, busy, load ] );

	useEffect( () => {
		if ( ! dirty ) {
			return undefined;
		}
		/**
		 * Asks the browser to confirm before unsaved changes are left behind.
		 *
		 * @param {Event} event The unload event.
		 * @return {void}
		 */
		const warn = ( event ) => {
			event.preventDefault();
			event.returnValue = '';
		};
		window.addEventListener( 'beforeunload', warn );
		return () => window.removeEventListener( 'beforeunload', warn );
	}, [ dirty ] );

	/**
	 * Stores the item's text and every changed draft or pending target.
	 *
	 * An approval, a send or a change to a live post names the content this
	 * screen showed by its hash, and the server refuses when the content is
	 * no longer that. A save changes the content, so its response says what
	 * the content was just before: when that is what this screen had, the
	 * new hash stands for what the screen shows now. When someone else had
	 * changed it meanwhile, the screen keeps the hash it had, which the
	 * server then refuses.
	 *
	 * @param {number} skip A target to leave as it is stored, because it is about to be removed; 0 for none.
	 * @return {Promise<Object<string, string>>} The hash of each target's content as this screen shows it, by target ID; rejects with the first failure.
	 */
	const store = async ( skip = 0 ) => {
		const seen = Object.fromEntries(
			targets.map( ( target ) => [ target.id, target.content_hash ] )
		);
		if ( textDirty || ( mediaDirty && mediaSavable ) ) {
			const saved = await send( `/items/${ itemId }`, {
				...( textDirty ? { text } : {} ),
				...( mediaDirty && mediaSavable ? { media } : {} ),
			} );
			const before = saved.previous_content_hashes || {};
			saved.targets.forEach( ( target ) => {
				if (
					! target.partial &&
					seen[ target.id ] &&
					before[ target.id ] === seen[ target.id ]
				) {
					seen[ target.id ] = target.content_hash;
				}
			} );
		}
		for ( const target of saveable ) {
			if ( target.id === skip ) {
				continue;
			}
			const saved = await send( `/targets/${ target.id }`, {
				override: overrideFor( target, edits[ target.id ] ),
			} );
			if ( saved.previous_content_hash === seen[ target.id ] ) {
				seen[ target.id ] = saved.content_hash;
			}
		}
		return seen;
	};

	/**
	 * Loads the item again after a change, and tells whoever shows it.
	 *
	 * @return {Promise<void>} Settles when the item is shown.
	 */
	const reload = async () => {
		const fresh = await get( `/items/${ itemId }` );
		accept( fresh );
		if ( onSaved ) {
			onSaved( fresh );
		}
	};

	/**
	 * Stores what was typed, runs a request, reloads the item and shows the outcome.
	 *
	 * @param {?(seen: Object<string, string>) => Promise<Object>} work    Returns the request's promise, given the hash of each target's content as this screen shows it; null to only save.
	 * @param {?(result: Object) => string}                        success Builds the success message from the response; null to say nothing when it worked, where the screen itself shows that it did.
	 * @param {number}                                             skip    A target whose unsaved changes are not stored first; 0 for none.
	 * @return {Promise<boolean>} Settles when the item has reloaded: true when the request went through.
	 */
	const run = async ( work, success, skip = 0 ) => {
		if ( working.current ) {
			return false;
		}
		working.current = true;
		setBusy( true );
		clear();
		let stored = false;
		let worked = false;
		try {
			const seen = await store( skip );
			stored = true;
			const result = work ? await work( seen ) : null;
			worked = true;
			if ( result?.item_hidden ) {
				// Rejecting can leave nothing here the user may see (since 2.1.0): the drafts are back with their authors.
				setItem( false );
				if ( success ) {
					notify( 'success', success( result ) );
				}
				working.current = false;
				setBusy( false );
				return true;
			}
			await reload();
			if ( success ) {
				// "Share" answers with the accounts it left alone and why, which is not plain success.
				notify(
					result?.skipped?.length ? 'warning' : 'success',
					success( result )
				);
			}
		} catch ( e ) {
			if ( stored && e?.data?.reason === 'content_not_as_seen' ) {
				// The content is not what this screen showed, so show it as it is now. What was typed is stored already, so nothing is lost.
				await reload().catch( () => {} );
			}
			setTicking( {} );
			notify(
				'error',
				errorMessage(
					e,
					__( 'That did not work. Try again.', 'social-dispatch' )
				)
			);
		}
		working.current = false;
		setBusy( false );
		return worked;
	};

	const rows = item
		? rowsOf(
				item,
				edits,
				editsText ? text : null,
				mediaInfo,
				editsMedia ? media : null
			)
		: [];
	const when = chosenWhen ?? wantedTime( rows );

	/**
	 * Holds a change the user made to one account's version.
	 *
	 * @param {Object} target The target.
	 * @param {Object} change The overridden fields that changed.
	 * @return {void}
	 */
	const editTarget = ( target, change ) =>
		setEdits( ( current ) => ( {
			...current,
			[ target.id ]: {
				...( current[ target.id ] || storedEdit( target ) ),
				...change,
			},
		} ) );

	/**
	 * Remembers attachments the user picked, so they can be shown.
	 *
	 * @param {Object[]} items The attachments, as the Media Library describes them.
	 * @return {void}
	 */
	const addMedia = ( items ) =>
		setMediaInfo( ( current ) => ( {
			...current,
			...Object.fromEntries( items.map( ( one ) => [ one.id, one ] ) ),
		} ) );

	/**
	 * Ticks or unticks an account: adds it to the post as a draft, or takes its draft off again.
	 *
	 * The tick box shows the new state at once. The request follows as soon
	 * as no other is running, so several accounts can be ticked one after
	 * the other without waiting; a refusal puts the box back.
	 *
	 * @param {Object}  row A row of the account list.
	 * @param {boolean} on  Whether the account is now ticked.
	 * @return {void}
	 */
	const toggle = ( row, on ) =>
		setTicking( ( current ) => ( { ...current, [ row.key ]: on } ) );

	/**
	 * Tells whether an account's tick box is ticked, counting a tick whose request has not ended yet.
	 *
	 * @param {Object} row A row of the account list.
	 * @return {boolean} True when ticked.
	 */
	const ticked = ( row ) => ticking[ row.key ] ?? row.state !== 'none';

	/**
	 * Sends the request for the next tick box whose state the item does not show yet.
	 *
	 * It reads what the screen holds when it is called, so each request
	 * stores what was typed until then and names the content shown then.
	 *
	 * @return {void}
	 */
	const next = useEvent( () => {
		if ( busy || working.current || ! item ) {
			return;
		}
		if ( Object.keys( ticking ).length === 0 ) {
			return;
		}
		const row = rows.find(
			( one ) =>
				ticking[ one.key ] !== undefined &&
				ticking[ one.key ] !== ( one.state !== 'none' )
		);
		if ( ! row ) {
			// Every wish is what the item shows already, or names an account that is no longer offered.
			setTicking( {} );
			return;
		}
		if ( ticking[ row.key ] ) {
			run(
				() =>
					send( `/items/${ itemId }/targets`, {
						account_id: row.accountId,
					} ),
				null
			);
			return;
		}
		// A post written for social accounts only keeps its last account: the Social Posts list finds a post through the accounts it is shared to. Accounts the user sees only in part count too.
		if ( item.is_social_post && item.targets.length < 2 ) {
			setTicking( {} );
			notify(
				'warning',
				__(
					'A social post is shared to at least one account. Tick another account first, or move the post to the trash from the Social Posts list.',
					'social-dispatch'
				)
			);
			return;
		}
		run(
			() =>
				send( `/items/${ itemId }/targets/${ row.target.id }/remove` ),
			null,
			row.target.id
		);
	} );

	useEffect( () => {
		// A request ended, a box was ticked or the item changed: any of them can leave a tick to act on.
		next();
	}, [ next, busy, ticking, item ] );

	/**
	 * Applies an action to one account.
	 *
	 * @param {Object} target The target.
	 * @param {string} action The action, as the API lists it.
	 * @param {Object} body   What the action takes: a time, a comment, a confirmation.
	 * @return {Promise<boolean>} Whether it went through.
	 */
	const act = ( target, action, body = {} ) =>
		run(
			( seen ) =>
				send( `/targets/${ target.id }/${ action }`, {
					...body,
					content_hash: seen[ target.id ],
				} ),
			() => doneLabel( action )
		);

	/**
	 * The time chosen in the "When" row, as the API takes it.
	 *
	 * @return {Object} `scheduled_at` when a time is chosen; otherwise nothing.
	 */
	const timing = () =>
		toUtc( when ) ? { scheduled_at: toUtc( when ) } : {};

	return {
		itemId,
		item,
		rows,
		targets,
		text,
		setText,
		editsText,
		media,
		setMedia,
		editsMedia,
		mediaSavable,
		mediaDirty,
		textDirty,

		/**
		 * Makes a shared post give its featured image again, instead of media chosen for it (since 2.3.0).
		 *
		 * @return {Promise<boolean>} Whether it went through.
		 */
		followFeatured: () =>
			run(
				() => send( `/items/${ itemId }`, { media_reset: true } ),
				() =>
					__(
						'Every account gets the featured image again.',
						'social-dispatch'
					)
			),
		itemTitle: item && item.kind === 'attached' ? item.title || '' : '',
		edits,
		editOf,
		editTarget,
		mediaInfo,
		addMedia,
		dirty,
		canSave,
		canStore:
			! needsAccount &&
			( textDirty ||
				( mediaDirty && mediaSavable ) ||
				saveable.length > 0 ),
		needsAccount,
		// A tick whose request has not ended counts: what "Share" would do is not known until it has.
		busy: busy || Object.keys( ticking ).length > 0,
		notice,
		said,
		notify,
		when,
		setWhen: setChosenWhen,
		selected,
		setSelected,
		composing,
		liveEdit,
		toggle,
		ticked,
		act,
		timing,

		/**
		 * Stores what was typed.
		 *
		 * @return {Promise<boolean>} Whether it went through.
		 */
		save: () => run( null, () => __( 'Saved.', 'social-dispatch' ) ),

		/**
		 * The one button: sends every draft where the user holds Send and submits it for approval elsewhere, at the chosen time.
		 *
		 * @return {Promise<boolean>} Whether it went through.
		 */
		shareAll: async () => {
			const at = when;
			const worked = await run(
				( seen ) =>
					send( `/items/${ itemId }/publish`, {
						...timing(),
						content_hashes: seen,
					} ),
				( result ) => publishSummary( result, at )
			);
			if ( worked ) {
				// The next drafts start from "immediately" again, or from a time of their own.
				setChosenWhen( undefined );
			}
			return worked;
		},

		/**
		 * Stores the change to a live post and updates it on its platform.
		 *
		 * @param {Object} target The target.
		 * @return {Promise<boolean>} Whether it went through.
		 */
		saveLive: ( target ) =>
			run(
				( seen ) =>
					send( `/targets/${ target.id }`, {
						override: overrideFor( target, editOf( target ) ),
						content_hash: seen[ target.id ],
					} ),
				() =>
					__(
						'Saved. The live post is being updated.',
						'social-dispatch'
					)
			),

		/**
		 * Rejects the waiting update of a live event, with a reason (since 2.1.0).
		 *
		 * @param {Object} target The target.
		 * @param {string} why    The reason.
		 * @return {Promise<boolean>} Whether it went through.
		 */
		rejectUpdate: ( target, why ) =>
			run(
				() =>
					send( `/targets/${ target.id }/update-request/reject`, {
						comment: why,
					} ),
				() =>
					__(
						'Update rejected. Whoever made the change is told why.',
						'social-dispatch'
					)
			),

		/**
		 * Rejects the post on every account where the user may reject it, with one reason (since 2.1.0).
		 *
		 * @param {string} reason The reason.
		 * @return {Promise<boolean>} Whether it went through.
		 */
		rejectAll: ( reason ) =>
			run(
				() => send( `/items/${ itemId }/reject`, { comment: reason } ),
				rejectSummary
			),

		/**
		 * Approves the post on every account where it waits for the user's approval.
		 *
		 * Each account is approved for the content this screen showed of it.
		 *
		 * @return {Promise<boolean>} Whether it went through.
		 */
		approveAll: () =>
			run( ( seen ) => {
				const ids = asksOf( rows ).approvable.map(
					( row ) => row.target.id
				);
				return send( '/targets/bulk', {
					ids,
					transition: 'approve',
					content_hashes: Object.fromEntries(
						ids.map( ( id ) => [ id, seen[ id ] ] )
					),
				} );
			}, approveSummary ),

		/**
		 * Opens the composer, on one account or on what the post gives every account.
		 *
		 * @param {?string} key The key of the account's row; null for the post itself.
		 * @return {void}
		 */
		compose: ( key = null ) => {
			setSelected( key );
			setComposing( true );
		},

		/**
		 * Closes the composer.
		 *
		 * @return {void}
		 */
		stopComposing: () => setComposing( false ),

		/**
		 * Opens the composer on the first account whose own wording a change of the event left behind, with its fields open where the user may change them.
		 *
		 * @return {void}
		 */
		review: () => {
			const row = rows.find(
				( one ) =>
					one.state === 'sent' &&
					! one.target.partial &&
					!! one.target.event &&
					one.target.event.review > 0
			);
			setSelected( row ? row.key : null );
			setComposing( true );
			if (
				row &&
				( row.target.actions || [] ).includes( 'edit_content' )
			) {
				setLiveEdit( row.target.id );
			}
		},

		/**
		 * Shows the fields of a live post, so its text can be changed.
		 *
		 * @param {Object} target The target.
		 * @return {void}
		 */
		startLiveEdit: ( target ) => setLiveEdit( target.id ),

		/**
		 * Hides the fields of a live post again and drops what was typed into them.
		 *
		 * @param {Object} target The target.
		 * @return {void}
		 */
		stopLiveEdit: ( target ) => {
			setLiveEdit( null );
			setEdits( ( current ) => ( {
				...current,
				[ target.id ]: storedEdit( target ),
			} ) );
		},

		/**
		 * Drops everything typed since the last save.
		 *
		 * @return {void}
		 */
		discard: () => {
			if ( item ) {
				accept( item );
			}
		},

		/**
		 * Looks at the item again without disturbing anything: skipped while something is unsaved or a request runs, and silent when it fails.
		 *
		 * @return {Promise<void>} Settles when the item was looked at.
		 */
		peek: async () => {
			if ( dirty || busy || ! item ) {
				return;
			}
			try {
				accept( await get( `/items/${ itemId }` ) );
			} catch {
				// The next look, or the next page load, shows where things stand.
			}
		},
	};
}
