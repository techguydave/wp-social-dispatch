/**
 * An item and its targets: the heart of the social post edit screen and of the
 * block editor sidebar.
 *
 * Shows every account the item is shared to, lets the user add accounts they
 * hold Create on, and "publishes" the item: each draft is sent where the user
 * holds Send and submitted for approval where they hold only Create
 * (docs/ARCHITECTURE.md, Example 3).
 *
 * Where there is room (the edit screen) it is laid out in two columns: Write
 * and Check on the left, Send and Accounts on the right. In a narrow place
 * (the block editor sidebar) the same sections stack, accounts first after the
 * text.
 *
 * Everything the user types, here and on each account's card, is held by this
 * panel and stored by one Save button. Any other action stores it first, so
 * nothing typed is lost and nothing unsaved is sent.
 */

/**
 * WordPress dependencies
 */
import {
	Button,
	Notice,
	SelectControl,
	Spinner,
	TabPanel,
	Tooltip,
	TextareaControl,
} from '@wordpress/components';
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { boot, errorMessage, get, platformFacts, send } from '../api';
import { doneLabel, toUtc } from '../labels';
import { useFeedback } from './Feedback';
import { SchedulePicker } from './SchedulePicker';
import { AccountRow } from './AccountRow';
import { Confirm } from './Confirm';
import { PlatformIcon } from './PlatformIcon';
import { Counter, strictestPlatform } from './Counter';
import { TargetCard, isChanged, overrideFor, storedEdit } from './TargetCard';

/**
 * The name of the event the panel fires on `window` whenever it has loaded or
 * changed its item, so other parts of the screen can show the same facts.
 */
export const ITEM_EVENT = 'socdis-item-changed';

/**
 * Loads the accounts a post is shared to, and keeps them current while an
 * item panel on the same screen changes them.
 *
 * @param {number}  postId  The post.
 * @param {boolean} isNew   Whether the post was never saved, so it cannot be shared yet.
 * @param {number}  refresh Change it to load the accounts again.
 * @return {?Object[]} The targets; null while loading, or when the user may not see the item.
 */
export function useItemTargets( postId, isNew = false, refresh = 0 ) {
	const [ targets, setTargets ] = useState( null );

	useEffect( () => {
		if ( isNew || ! postId ) {
			return undefined;
		}
		let current = true;
		get( `/items/${ postId }` )
			.then( ( item ) => current && setTargets( item.targets ) )
			.catch( () => current && setTargets( null ) );
		/**
		 * Takes the item from the panel when it loads or changes it.
		 *
		 * @param {Event} event The panel's event, carrying the item.
		 * @return {void}
		 */
		const follow = ( event ) => {
			const { detail } = event;
			if (
				detail &&
				( detail.id === postId || detail.source_id === postId )
			) {
				setTargets( detail.targets );
			}
		};
		window.addEventListener( ITEM_EVENT, follow );
		return () => {
			current = false;
			window.removeEventListener( ITEM_EVENT, follow );
		};
	}, [ postId, isNew, refresh ] );

	return targets;
}

/**
 * Describes what "publish" did, for a notice.
 *
 * @param {Object} result The API response, with `done` and `skipped` lists.
 * @return {string} One sentence.
 */
export function publishSummary( result ) {
	const sent = result.done.filter(
		( row ) => row.transition === 'send'
	).length;
	const submitted = result.done.length - sent;
	const parts = [];
	if ( sent ) {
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
		: __( 'There were no drafts to publish.', 'social-dispatch' );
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
 * Shows an item's text (for social posts), its targets and the publish controls.
 *
 * @param {Object}                    props         Component props.
 * @param {number}                    props.itemId  The WordPress post ID of the item.
 * @param {?(item: Object) => void}   props.onSaved Called with the item after each change that was stored.
 * @param {?(dirty: boolean) => void} props.onDirty Called when the panel gains or loses unsaved changes.
 * @param {number}                    props.refresh Change it when the post itself was saved elsewhere on the screen: the panel then loads the item again, unless that would lose something typed here.
 * @return {Element} The panel.
 */
export function ItemPanel( {
	itemId,
	onSaved = null,
	onDirty = null,
	refresh = 0,
} ) {
	const [ item, setItem ] = useState( null );
	const [ text, setText ] = useState( '' );
	const [ edits, setEdits ] = useState( {} );
	const [ mediaInfo, setMediaInfo ] = useState( {} );
	const [ account, setAccount ] = useState( '' );
	const [ when, setWhen ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ open, setOpen ] = useState( '' );
	const [ jump, setJump ] = useState( 0 );
	const [ rejecting, setRejecting ] = useState( false );
	const [ reason, setReason ] = useState( '' );
	const { element: notice, notify, clear } = useFeedback();
	const top = useRef( null );
	const check = useRef( null );
	const loadedFor = useRef( refresh );

	/**
	 * Stores a freshly loaded item, and starts again from what it holds.
	 *
	 * @param {Object} loaded The item, as the API returned it.
	 * @return {void}
	 */
	const accept = useCallback( ( loaded ) => {
		const fresh = {};
		const known = {};
		loaded.targets.forEach( ( target ) => {
			if ( ! target.partial ) {
				fresh[ target.id ] = storedEdit( target );
				( target.media_preview || [] ).forEach( ( media ) => {
					known[ media.id ] = media;
				} );
			}
		} );
		setItem( loaded );
		setText( loaded.text ?? '' );
		setEdits( fresh );
		setMediaInfo( ( current ) => ( { ...current, ...known } ) );
		setAccount( '' );
		window.dispatchEvent(
			new window.CustomEvent( ITEM_EVENT, { detail: loaded } )
		);
	}, [] );

	const load = useCallback( async () => {
		try {
			accept( await get( `/items/${ itemId }` ) );
		} catch {
			setItem( false );
		}
	}, [ itemId, accept ] );

	useEffect( () => {
		load();
	}, [ load ] );

	const targets = item ? item.targets.filter( ( one ) => ! one.partial ) : [];
	const textDirty = !! item && item.can_edit && text !== ( item.text ?? '' );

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
	const dirty = textDirty || targets.some( changed );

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
		// The post was saved outside the panel, so what the panel shows of it may be out of date, and the server refuses to approve or send content the screen did not show. With unsaved changes the next action stores them and loads the item again.
		if ( ! dirty && ! busy ) {
			load();
		}
	}, [ refresh, dirty, busy, load ] );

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
	 * @return {Promise<Object<string, string>>} The hash of each target's content as this screen shows it, by target ID; rejects with the first failure.
	 */
	const store = async () => {
		const seen = Object.fromEntries(
			targets.map( ( target ) => [ target.id, target.content_hash ] )
		);
		if ( textDirty ) {
			const saved = await send( `/items/${ itemId }`, { text } );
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
	 * Loads the item again after a change, and tells whoever embeds the panel.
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
	 * @param {?(result: Object) => string}                        success Builds the success message from the response.
	 * @return {Promise<void>} Settles when the item has reloaded.
	 */
	const run = async ( work, success ) => {
		setBusy( true );
		clear();
		let stored = false;
		try {
			const seen = await store();
			stored = true;
			const result = work ? await work( seen ) : null;
			if ( result?.item_hidden ) {
				// Rejecting can leave nothing here the user may see (since 2.1.0): the drafts are back with their authors.
				setItem( false );
				notify( 'success', success( result ) );
				setBusy( false );
				return;
			}
			await reload();
			// "Publish all drafts" answers with the accounts it left alone and why, which is not plain success.
			notify(
				result?.skipped?.length ? 'warning' : 'success',
				success( result )
			);
		} catch ( e ) {
			if ( stored && e?.data?.reason === 'content_not_as_seen' ) {
				// The content is not what this screen showed, so show it as it is now. What was typed is stored already, so nothing is lost.
				await reload().catch( () => {} );
			}
			notify(
				'error',
				errorMessage(
					e,
					__( 'That did not work. Try again.', 'social-dispatch' )
				)
			);
		}
		setBusy( false );
		top.current?.scrollIntoView( { block: 'nearest' } );
	};

	if ( item === null ) {
		return <Spinner />;
	}
	if ( item === false ) {
		return (
			<>
				{ notice }
				<Notice status="warning" isDismissible={ false }>
					{ __(
						'There is nothing here that you are allowed to see.',
						'social-dispatch'
					) }
				</Notice>
			</>
		);
	}

	const hasDrafts = item.targets.some(
		( target ) => ! target.partial && target.state === 'draft'
	);
	const editsText = item.is_social_post && item.can_edit;
	const canSave =
		editsText ||
		targets.some(
			( target ) =>
				target.state !== 'sent' &&
				( target.actions || [] ).includes( 'edit_content' )
		);
	const itemTitle = item.kind === 'attached' ? item.title || '' : '';
	const strictest = strictestPlatform(
		targets.map( ( target ) => target.platform )
	);
	const shown = targets.find( ( target ) => String( target.id ) === open )
		? open
		: String( targets[ 0 ]?.id ?? '' );

	/**
	 * Shows one account's version in the Check section and moves to it.
	 *
	 * @param {Object} target The target.
	 * @return {void}
	 */
	const openTarget = ( target ) => {
		setOpen( String( target.id ) );
		setJump( ( count ) => count + 1 );
		window.setTimeout(
			() => check.current?.scrollIntoView( { block: 'start' } ),
			0
		);
	};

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

	const write = (
		<section
			className="socdis-panel socdis-item__write"
			aria-labelledby={ `socdis-item-${ itemId }-write` }
		>
			<h3 id={ `socdis-item-${ itemId }-write` }>
				{ __( 'Write', 'social-dispatch' ) }
			</h3>
			{ item.kind === 'attached' && item.source_id !== item.id && (
				<p className="socdis-item__source">
					{ sprintf(
						/* translators: %s: title of the post being shared. */
						__(
							'Shares “%s”: its title, image and link are what each account posts unless changed for that account.',
							'social-dispatch'
						),
						item.title || __( '(no title)', 'social-dispatch' )
					) }
					{ item.source_edit_url && (
						<>
							{ ' ' }
							<a href={ item.source_edit_url }>
								{ __( 'Edit the post', 'social-dispatch' ) }
							</a>
						</>
					) }
				</p>
			) }
			{ editsText && (
				<>
					<TextareaControl
						__nextHasNoMarginBottom
						label={ __( 'Post text', 'social-dispatch' ) }
						help={ __(
							'Every account posts this text unless you change it for that account.',
							'social-dispatch'
						) }
						value={ text }
						onChange={ setText }
						rows={ 5 }
					/>
					{ strictest && (
						<p className="socdis-under">
							<span className="socdis-muted">
								{ sprintf(
									/* translators: %s: platform name. */
									__(
										'Shortest limit: %s',
										'social-dispatch'
									),
									platformFacts( strictest ).name
								) }
							</span>
							<Counter platform={ strictest } text={ text } />
						</p>
					) }
				</>
			) }
			{ ! editsText && item.kind !== 'attached' && (
				<p className="socdis-muted">
					{ __(
						'Each account’s text is shown under Check.',
						'social-dispatch'
					) }
				</p>
			) }
		</section>
	);

	const checkSection = targets.length > 0 && (
		<section
			className="socdis-panel socdis-item__check"
			aria-labelledby={ `socdis-item-${ itemId }-check` }
			ref={ check }
		>
			<h3 id={ `socdis-item-${ itemId }-check` }>
				{ __( 'Check', 'social-dispatch' ) }
			</h3>
			<TabPanel
				key={ jump }
				className="socdis-tabs"
				initialTabName={ shown }
				onSelect={ setOpen }
				tabs={ targets.map( ( target ) => ( {
					name: String( target.id ),
					title: (
						<>
							<PlatformIcon
								platform={ target.platform }
								size={ 16 }
								decorative
							/>
							<span>{ target.account_label }</span>
						</>
					),
				} ) ) }
			>
				{ ( tab ) => {
					const target = targets.find(
						( one ) => String( one.id ) === tab.name
					);
					return (
						target && (
							<TargetCard
								target={ target }
								edit={
									edits[ target.id ] || storedEdit( target )
								}
								itemText={ editsText ? text : null }
								itemTitle={ itemTitle }
								mediaInfo={ mediaInfo }
								busy={ busy }
								onEdit={ ( change ) =>
									editTarget( target, change )
								}
								onMedia={ ( items ) =>
									setMediaInfo( ( current ) => ( {
										...current,
										...Object.fromEntries(
											items.map( ( media ) => [
												media.id,
												media,
											] )
										),
									} ) )
								}
								onSaveLive={ () =>
									run(
										( seen ) =>
											send( `/targets/${ target.id }`, {
												override: overrideFor(
													target,
													edits[ target.id ]
												),
												content_hash: seen[ target.id ],
											} ),
										() =>
											__(
												'Saved. The live post is being updated.',
												'social-dispatch'
											)
									)
								}
								onRejectUpdate={ ( why ) =>
									run(
										() =>
											send(
												`/targets/${ target.id }/update-request/reject`,
												{ comment: why }
											),
										() =>
											__(
												'Update rejected. Whoever made the change is told why.',
												'social-dispatch'
											)
									)
								}
							/>
						)
					);
				} }
			</TabPanel>
		</section>
	);

	const sendBox = ( canSave || hasDrafts ) && (
		<section
			className="socdis-panel socdis-item__send"
			aria-labelledby={ `socdis-item-${ itemId }-send` }
		>
			<h3 id={ `socdis-item-${ itemId }-send` }>
				{ __( 'Send', 'social-dispatch' ) }
			</h3>
			<p className="socdis-muted" aria-live="polite">
				{ dirty
					? __( 'You have unsaved changes.', 'social-dispatch' )
					: __( 'Everything is saved.', 'social-dispatch' ) }
			</p>
			{ hasDrafts && (
				<SchedulePicker
					id={ `socdis-item-${ itemId }-when` }
					value={ when }
					onChange={ setWhen }
				/>
			) }
			<div className="socdis-row socdis-row--tight">
				{ canSave && (
					<Button
						__next40pxDefaultSize
						variant={ hasDrafts ? 'secondary' : 'primary' }
						disabled={
							busy || ( ! textDirty && saveable.length === 0 )
						}
						onClick={ () =>
							run( null, () => __( 'Saved.', 'social-dispatch' ) )
						}
					>
						{ __( 'Save changes', 'social-dispatch' ) }
					</Button>
				) }
				{ hasDrafts && (
					<Tooltip
						text={ __(
							'Unsaved changes are saved first. Drafts are then sent where you may send, and submitted for approval elsewhere.',
							'social-dispatch'
						) }
					>
						<Button
							__next40pxDefaultSize
							variant="primary"
							disabled={ busy }
							onClick={ () =>
								run(
									( seen ) =>
										send( `/items/${ itemId }/publish`, {
											...( toUtc( when )
												? {
														scheduled_at:
															toUtc( when ),
													}
												: {} ),
											content_hashes: seen,
										} ),
									publishSummary
								)
							}
						>
							{ __( 'Publish all drafts', 'social-dispatch' ) }
						</Button>
					</Tooltip>
				) }
			</div>
		</section>
	);

	// Since 2.1.0: the whole post can be rejected on every account where the user may reject it, with one reason.
	const rejectable = targets.filter(
		( target ) =>
			target.state === 'pending_approval' &&
			( target.actions || [] ).includes( 'reject' )
	);
	const reviewBox = rejectable.length > 0 && (
		<section
			className="socdis-panel socdis-item__review"
			aria-labelledby={ `socdis-item-${ itemId }-review` }
		>
			<h3 id={ `socdis-item-${ itemId }-review` }>
				{ __( 'Review', 'social-dispatch' ) }
			</h3>
			<p className="socdis-muted">
				{ sprintf(
					/* translators: %d: number of accounts. */
					_n(
						'This post waits for your approval on %d account. Approve or reject it there, or reject the whole post here.',
						'This post waits for your approval on %d accounts. Approve or reject each one there, or reject the whole post here.',
						rejectable.length,
						'social-dispatch'
					),
					rejectable.length
				) }
			</p>
			<Button
				__next40pxDefaultSize
				variant="secondary"
				isDestructive
				disabled={ busy }
				onClick={ () => {
					setReason( '' );
					setRejecting( true );
				} }
			>
				{ __( 'Reject the whole post', 'social-dispatch' ) }
			</Button>
			{ rejecting && (
				<Confirm
					title={ sprintf(
						/* translators: %d: number of accounts. */
						_n(
							'Reject this post on %d account?',
							'Reject this post on all %d accounts?',
							rejectable.length,
							'social-dispatch'
						),
						rejectable.length
					) }
					confirmLabel={ __( 'Reject', 'social-dispatch' ) }
					isDestructive
					disabled={ reason.trim() === '' }
					onConfirm={ () => {
						setRejecting( false );
						run(
							() =>
								send( `/items/${ itemId }/reject`, {
									comment: reason,
								} ),
							rejectSummary
						);
					} }
					onCancel={ () => setRejecting( false ) }
				>
					<p>
						{ __(
							'Each account goes back to its author as a draft, with your reason.',
							'social-dispatch'
						) }
					</p>
					<TextareaControl
						__nextHasNoMarginBottom
						label={ __(
							'Why is it rejected? The author sees this.',
							'social-dispatch'
						) }
						value={ reason }
						onChange={ setReason }
					/>
				</Confirm>
			) }
		</section>
	);

	const accounts = (
		<section
			className="socdis-panel socdis-item__accounts"
			aria-labelledby={ `socdis-item-${ itemId }-accounts` }
		>
			<h3 id={ `socdis-item-${ itemId }-accounts` }>
				{ __( 'Accounts', 'social-dispatch' ) }
			</h3>
			{ item.targets.length === 0 && (
				<p className="socdis-muted">
					{ item.available_accounts.length > 0
						? __(
								'This is not shared to any account yet. Choose an account below to start.',
								'social-dispatch'
							)
						: __(
								'This is not shared to any account yet, and there is no account you may post it to. Ask an administrator for the Create right on an account.',
								'social-dispatch'
							) }{ ' ' }
					{ item.available_accounts.length === 0 &&
						boot().manageSettings && (
							<a href={ boot().urls.accounts }>
								{ __( 'Open Settings', 'social-dispatch' ) }
							</a>
						) }
				</p>
			) }
			{ item.targets.length > 0 && (
				<ul className="socdis-account-list">
					{ item.targets.map( ( target, index ) => (
						<AccountRow
							key={ target.id ?? `partial-${ index }` }
							target={ target }
							changed={
								! target.partial &&
								isChanged(
									edits[ target.id ] || storedEdit( target )
								)
							}
							busy={ busy }
							onOpen={
								target.partial
									? null
									: () => openTarget( target )
							}
							onAction={ ( action, body ) =>
								run(
									( seen ) =>
										send(
											`/targets/${ target.id }/${ action }`,
											{
												...body,
												content_hash: seen[ target.id ],
											}
										),
									() => doneLabel( action )
								)
							}
						/>
					) ) }
				</ul>
			) }
			{ item.available_accounts.length > 0 && (
				<div className="socdis-row">
					<SelectControl
						__next40pxDefaultSize
						__nextHasNoMarginBottom
						label={ __( 'Add an account', 'social-dispatch' ) }
						value={ account }
						onChange={ setAccount }
						options={ [
							{
								value: '',
								label: __(
									'Choose an account',
									'social-dispatch'
								),
							},
							...item.available_accounts.map( ( option ) => ( {
								value: String( option.id ),
								label: sprintf(
									/* translators: 1: account label, 2: platform name. */
									__( '%1$s (%2$s)', 'social-dispatch' ),
									option.label,
									platformFacts( option.platform ).name
								),
							} ) ),
						] }
					/>
					<Button
						__next40pxDefaultSize
						variant="secondary"
						disabled={ busy || ! account }
						onClick={ () =>
							run(
								() =>
									send( `/items/${ itemId }/targets`, {
										account_id: Number( account ),
									} ),
								() =>
									__(
										'Account added as a draft.',
										'social-dispatch'
									)
							)
						}
					>
						{ __( 'Add', 'social-dispatch' ) }
					</Button>
				</div>
			) }
		</section>
	);

	return (
		<div className="socdis-item" ref={ top }>
			{ item.status && item.status !== 'present' && (
				<Notice status="warning" isDismissible={ false }>
					{ item.status === 'trash'
						? __(
								'The WordPress post these belong to is in the trash. Nothing more is sent from it until it is restored. Posts that are already live stay on their platforms unless you delete them here.',
								'social-dispatch'
							)
						: __(
								'The WordPress post these belonged to was deleted. Posts that are already live stay on their platforms unless you delete them here.',
								'social-dispatch'
							) }
				</Notice>
			) }
			{ notice }
			<div className="socdis-item__layout">
				<div className="socdis-item__main">
					{ write }
					{ checkSection }
				</div>
				<div className="socdis-item__side">
					{ reviewBox }
					{ sendBox }
					{ accounts }
				</div>
			</div>
		</div>
	);
}
