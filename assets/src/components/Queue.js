/**
 * The Social Posts list: one row per post, with the accounts it goes to
 * inside the row, as a WordPress list table with state views, search, type
 * and account filters, actions per account, bulk actions and pages.
 *
 * Since 1.2.0 this is the one list of social posts; it replaced both the
 * Social Queue (one row per account) and WordPress's own list of standalone
 * social posts. Only accounts the user may view are shown (section 4.4).
 *
 * The markup and class names are those of WordPress's own list tables, so the
 * screen looks and behaves like Posts or Pages, down to the way a row folds
 * on a small screen. Every action is checked per target on the server, and a
 * bulk response lists what was done and what was skipped, with the reason
 * (docs/ARCHITECTURE.md, Example 15).
 */

/**
 * WordPress dependencies
 */
import { Spinner, TextareaControl } from '@wordpress/components';
import { useCallback, useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { boot, errorMessage, get, itemUrl, send } from '../api';
import {
	actionLabel,
	doneLabel,
	formatTime,
	stateLabel,
	stateOptions,
} from '../labels';
import { Confirm } from './Confirm';
import { useFeedback } from './Feedback';
import { Pagination } from './Pagination';
import { Checklist } from './Checklist';
import { AccountName } from './PlatformIcon';

/**
 * How many rows a page of the list holds.
 */
const PER_PAGE = 20;

/**
 * The most targets one bulk request may name (TargetsController::BULK_MAX).
 */
const BULK_MAX = 50;

/**
 * Names what a post is: a standalone social post, or the kind of content it announces.
 *
 * @param {Object} post A row of the list.
 * @return {string} Such as "Standalone" or "Post".
 */
export function typeLabel( post ) {
	if ( post.kind === 'standalone' ) {
		return __( 'Standalone', 'social-dispatch' );
	}
	return post.source_type || __( 'Deleted content', 'social-dispatch' );
}

/**
 * The time a post goes out next: the soonest scheduled account, else the soonest time of any account.
 *
 * @param {Object[]} targets The post's accounts.
 * @return {?string} An ISO time, or null when none has one.
 */
export function nextTime( targets ) {
	const times = ( list ) =>
		list
			.map( ( target ) => target.scheduled_at )
			.filter( Boolean )
			.sort();
	const scheduled = times(
		targets.filter( ( target ) => target.state === 'scheduled' )
	);
	return scheduled[ 0 ] || times( targets )[ 0 ] || null;
}

/**
 * The targets of the chosen posts, in batches a bulk request accepts.
 *
 * @param {Object[]} posts    The rows on the page.
 * @param {number[]} selected IDs of the chosen posts.
 * @return {number[][]} Target IDs, at most BULK_MAX to a batch.
 */
export function bulkBatches( posts, selected ) {
	const ids = posts
		.filter( ( post ) => selected.includes( post.item_id ) )
		.flatMap( ( post ) => post.targets.map( ( target ) => target.id ) );
	const batches = [];
	for ( let start = 0; start < ids.length; start += BULK_MAX ) {
		batches.push( ids.slice( start, start + BULK_MAX ) );
	}
	return batches;
}

/**
 * The hash of each chosen target's content as the list shows it.
 *
 * The server compares it with the content as it is when an approval or a
 * send arrives, and refuses what the user was not shown.
 *
 * @param {Object[]} posts The rows on the page.
 * @param {number[]} ids   IDs of the targets a request names.
 * @return {Object<string, string>} Hash by target ID.
 */
export function seenHashes( posts, ids ) {
	const hashes = {};
	posts.forEach( ( post ) =>
		post.targets.forEach( ( target ) => {
			if ( ids.includes( target.id ) && target.content_hash ) {
				hashes[ target.id ] = target.content_hash;
			}
		} )
	);
	return hashes;
}

/**
 * The transitions offered as bulk actions.
 *
 * @return {string[]} Transition names.
 */
export function bulkActions() {
	return [ 'approve', 'reject', 'submit', 'withdraw', 'unschedule', 'retry' ];
}

/**
 * The actions offered under a row, out of those the server allows on it.
 *
 * Rescheduling needs a time and "delete and repost" a longer warning, so both
 * are left to the post's own screen.
 *
 * @param {string[]} allowed The actions the API listed for the row.
 * @return {string[]} The row actions, in the order they are shown.
 */
export function rowActions( allowed ) {
	return [
		'approve',
		'reject',
		'submit',
		'send',
		'withdraw',
		'unschedule',
		'retry',
		'delete',
	].filter( ( action ) => allowed.includes( action ) );
}

/**
 * The accounts of a post where it waits for the user's approval and they may reject it (since 2.1.0).
 *
 * @param {Object} post A row of the list, with its targets.
 * @return {Object[]} Those targets.
 */
export function rejectableIn( post ) {
	return post.targets.filter(
		( target ) =>
			target.state === 'pending_approval' &&
			( target.actions || [] ).includes( 'reject' )
	);
}

/**
 * The question the rejection dialog asks: about one account, a whole post (since 2.1.0) or the chosen posts.
 *
 * @param {{row: ?Object, post: ?Object}} asking   What the dialog is about.
 * @param {number}                        selected How many posts are chosen for a bulk action.
 * @return {string} The dialog's title.
 */
export function rejectTitle( asking, selected ) {
	if ( asking.post ) {
		const count = rejectableIn( asking.post ).length;
		return sprintf(
			/* translators: %d: number of accounts. */
			_n(
				'Reject this post on %d account?',
				'Reject this post on all %d accounts?',
				count,
				'social-dispatch'
			),
			count
		);
	}
	if ( asking.row ) {
		return __( 'Reject this post?', 'social-dispatch' );
	}
	return sprintf(
		/* translators: %d: number of posts. */
		_n(
			'Reject %d post?',
			'Reject %d posts?',
			selected,
			'social-dispatch'
		),
		selected
	);
}

/**
 * Describes a bulk result, for a notice.
 *
 * @param {Object} result The API response, with `done` and `skipped` lists.
 * @return {string} One or more sentences.
 */
export function bulkSummary( result ) {
	const parts = [
		sprintf(
			/* translators: %d: number of posts changed. */
			_n(
				'%d changed.',
				'%d changed.',
				result.done.length,
				'social-dispatch'
			),
			result.done.length
		),
	];
	if ( result.skipped.length ) {
		parts.push(
			sprintf(
				/* translators: 1: number of posts skipped, 2: the reasons. */
				_n(
					'%1$d skipped: %2$s',
					'%1$d skipped: %2$s',
					result.skipped.length,
					'social-dispatch'
				),
				result.skipped.length,
				[
					...new Set( result.skipped.map( ( row ) => row.message ) ),
				].join( ' ' )
			)
		);
	}
	return parts.join( ' ' );
}

/**
 * Says what to do next when the queue has nothing to show.
 *
 * @param {Object}  props          Component props.
 * @param {boolean} props.filtered Whether a state, account or search narrows the list.
 * @return {Element} The message.
 */
export function EmptyQueue( { filtered } ) {
	const { canCompose, manageSettings, urls } = boot();
	if ( filtered ) {
		return (
			<p>
				{ __(
					'No posts match. Try another state, type, account or search.',
					'social-dispatch'
				) }
			</p>
		);
	}
	return (
		<div className="socdis-empty">
			<p>
				<strong>
					{ __( 'Nothing has been shared yet.', 'social-dispatch' ) }
				</strong>
			</p>
			<p>
				{ __(
					'Posts appear here once they are shared to an account, with one row for each post and its accounts inside it.',
					'social-dispatch'
				) }
			</p>
			<ul>
				{ manageSettings && (
					<li>
						<a href={ urls.accounts }>
							{ __(
								'Connect an account and decide who may post to it',
								'social-dispatch'
							) }
						</a>
					</li>
				) }
				{ canCompose && (
					<li>
						<a href={ urls.newPost }>
							{ __( 'Write a social post', 'social-dispatch' ) }
						</a>
					</li>
				) }
				<li>
					{ __(
						'Or open a post in the editor and choose Social Dispatch from the menu at the top right to share it.',
						'social-dispatch'
					) }
				</li>
			</ul>
		</div>
	);
}

/**
 * One account of a post in the list: its name, state, link to the live post and the actions the user may take.
 *
 * @param {Object}                                   props          Component props.
 * @param {Object}                                   props.target   The account's target.
 * @param {string}                                   props.title    The post's title, for screen readers.
 * @param {boolean}                                  props.busy     Whether a request is running.
 * @param {(target: Object, action: string) => void} props.onAction Called with the target and the action chosen.
 * @return {Element} The line.
 */
export function AccountLine( { target, title, busy, onAction } ) {
	const actions = rowActions( target.actions || [] );
	return (
		<li className="socdis-accounts-list__item">
			<AccountName
				platform={ target.platform }
				label={ target.account_label }
			/>{ ' ' }
			<span className={ `socdis-state socdis-state--${ target.state }` }>
				{ stateLabel( target.state ) }
			</span>
			{ target.state === 'scheduled' && target.scheduled_at && (
				<span className="socdis-muted">
					{ ' ' }
					{ formatTime( target.scheduled_at ) }
				</span>
			) }
			{ ( actions.length > 0 ||
				( target.remote_url && target.state !== 'deleted' ) ) && (
				<span className="socdis-accounts-list__actions">
					{ target.remote_url && target.state !== 'deleted' && (
						<a
							href={ target.remote_url }
							target="_blank"
							rel="noopener noreferrer"
						>
							{ sprintf(
								/* translators: %s: platform name, such as "Bluesky". */
								__( 'View on %s', 'social-dispatch' ),
								target.platform_name
							) }
							<span className="screen-reader-text">
								{ ' ' }
								{ __(
									'(opens in a new tab)',
									'social-dispatch'
								) }
							</span>
						</a>
					) }
					{ actions.map( ( action ) => (
						<button
							key={ action }
							type="button"
							className={ `button-link${
								action === 'delete' || action === 'reject'
									? ' submitdelete'
									: ''
							}` }
							disabled={ busy }
							aria-label={ sprintf(
								/* translators: 1: action such as "Approve", 2: post title, 3: account label. */
								__( '%1$s: %2$s on %3$s', 'social-dispatch' ),
								actionLabel( action ),
								title,
								target.account_label
							) }
							onClick={ () => onAction( target, action ) }
						>
							{ actionLabel( action ) }
						</button>
					) ) }
				</span>
			) }
		</li>
	);
}

/**
 * Shows the list of social posts.
 *
 * @param {Object}                   props        Component props.
 * @param {(itemId: number) => void} props.onOpen Called with an item ID when the user opens a row.
 * @return {Element} The screen.
 */
export function Queue( { onOpen } ) {
	const [ data, setData ] = useState( null );
	const [ accounts, setAccounts ] = useState( [] );
	// The dashboard links to the queue with one state already chosen.
	const [ state, setState ] = useState(
		() =>
			new URLSearchParams( window.location.search ).get(
				'socdis_state'
			) || ''
	);
	const [ account, setAccount ] = useState( '' );
	const [ kind, setKind ] = useState( '' );
	const [ search, setSearch ] = useState( '' );
	const [ typed, setTyped ] = useState( '' );
	const [ page, setPage ] = useState( 1 );
	const [ selected, setSelected ] = useState( [] );
	const [ bulk, setBulk ] = useState( '' );
	const [ asking, setAsking ] = useState( null );
	const [ comment, setComment ] = useState( '' );
	const [ expanded, setExpanded ] = useState( [] );
	const [ busy, setBusy ] = useState( false );
	const { element: notice, notify, clear } = useFeedback();

	const load = useCallback( async () => {
		try {
			setData(
				await get( '/queue', {
					group: 'post',
					state,
					account,
					kind,
					search,
					page,
					per_page: PER_PAGE,
				} )
			);
		} catch ( e ) {
			setData( { posts: [], total: 0, pages: 0, counts: {}, all: 0 } );
			notify(
				'error',
				errorMessage(
					e,
					__( 'The list could not be loaded.', 'social-dispatch' )
				)
			);
		}
	}, [ state, account, kind, search, page, notify ] );

	useEffect( () => {
		setSelected( [] );
		load();
	}, [ load ] );

	useEffect( () => {
		// WordPress comes back here after moving a post to the trash.
		const { location, history } = window;
		const params = new URLSearchParams( location.search );
		if ( params.get( 'trashed' ) ) {
			notify(
				'success',
				__(
					'Moved to the trash. Nothing was removed from any platform.',
					'social-dispatch'
				)
			);
			params.delete( 'trashed' );
			params.delete( 'ids' );
			history.replaceState(
				null,
				'',
				`${ location.pathname }?${ params.toString() }`
			);
		}
	}, [ notify ] );

	useEffect( () => {
		get( '/accounts' )
			.then( setAccounts )
			.catch( () => setAccounts( [] ) );
	}, [] );

	/**
	 * Runs a request, reports its outcome and reloads the list.
	 *
	 * @param {() => Promise<Object>}                              work    Returns the request's promise.
	 * @param {(result: Object) => {status: string, text: string}} outcome Builds the notice from the response.
	 * @return {Promise<void>} Settles when the list has reloaded.
	 */
	const run = async ( work, outcome ) => {
		setBusy( true );
		clear();
		try {
			const report = outcome( await work() );
			notify( report.status, report.text );
			setSelected( [] );
		} catch ( e ) {
			notify(
				'error',
				errorMessage(
					e,
					__( 'That did not work. Try again.', 'social-dispatch' )
				)
			);
		}
		await load();
		setBusy( false );
	};

	/**
	 * Applies an action to one row.
	 *
	 * @param {Object} row    The row's target.
	 * @param {string} action The action name.
	 * @param {Object} body   The request body.
	 * @return {Promise<void>} Settles when the list has reloaded.
	 */
	const applyOne = ( row, action, body = {} ) =>
		run(
			() =>
				send( `/targets/${ row.id }/${ action }`, {
					...body,
					content_hash: row.content_hash,
				} ),
			() => ( { status: 'success', text: doneLabel( action ) } )
		);

	/**
	 * Applies the chosen bulk action to every account of the selected posts.
	 *
	 * The server checks each account on its own and says which it skipped.
	 *
	 * @param {Object} body Extra fields for the request, such as the comment of a rejection.
	 * @return {Promise<void>} Settles when the list has reloaded.
	 */
	const applyBulk = ( body = {} ) =>
		run(
			async () => {
				const merged = { done: [], skipped: [] };
				for ( const ids of bulkBatches( rows, selected ) ) {
					const result = await send( '/targets/bulk', {
						ids,
						transition: bulk,
						content_hashes: seenHashes( rows, ids ),
						...body,
					} );
					merged.done.push( ...result.done );
					merged.skipped.push( ...result.skipped );
				}
				return merged;
			},
			( result ) => ( {
				status: result.skipped.length ? 'warning' : 'success',
				text: bulkSummary( result ),
			} )
		);

	/**
	 * Rejects a post on every account where it waits for the user's approval (since 2.1.0).
	 *
	 * @param {Object} post   The post's row.
	 * @param {string} reason Why, for its author.
	 * @return {Promise<void>} Settles when the list has reloaded.
	 */
	const rejectPost = ( post, reason ) =>
		run(
			() =>
				send( `/items/${ post.item_id }/reject`, { comment: reason } ),
			( result ) => ( {
				status: result.skipped.length ? 'warning' : 'success',
				text: bulkSummary( result ),
			} )
		);

	/**
	 * Starts a row action; reject and delete ask first.
	 *
	 * @param {Object} row    The row's target.
	 * @param {string} action The action name.
	 * @return {void}
	 */
	const start = ( row, action ) => {
		if ( action === 'reject' || action === 'delete' ) {
			setComment( '' );
			setAsking( { action, row } );
			return;
		}
		applyOne( row, action );
	};

	/**
	 * Goes ahead with what the open dialog asked about.
	 *
	 * @return {void}
	 */
	const confirm = () => {
		const { action, row, post } = asking;
		setAsking( null );
		const body = action === 'reject' ? { comment } : {};
		if ( post ) {
			rejectPost( post, comment );
		} else if ( row ) {
			applyOne( row, action, body );
		} else {
			applyBulk( body );
		}
	};

	/**
	 * Shows the list from its first page with a different filter.
	 *
	 * @param {(value: string) => void} set   The filter's setter.
	 * @param {string}                  value Its new value.
	 * @return {void}
	 */
	const filter = ( set, value ) => {
		set( value );
		setPage( 1 );
	};

	const rows = data ? data.posts : [];
	const counts = data ? data.counts : {};
	const all = data ? data.all : 0;
	const allSelected = rows.length > 0 && selected.length === rows.length;
	const { canCompose, urls } = boot();
	const views = [
		{ value: '', label: __( 'All', 'social-dispatch' ), count: all },
		...stateOptions()
			.filter( ( option ) => counts[ option.value ] > 0 )
			.map( ( option ) => ( {
				...option,
				count: counts[ option.value ],
			} ) ),
	];

	return (
		<div className="socdis-queue">
			{ notice }
			{ data !== null && ! account && ! kind && ! search && (
				<Checklist hasPosts={ all > 0 } />
			) }
			<h2 className="screen-reader-text">
				{ __( 'Filter the list', 'social-dispatch' ) }
			</h2>
			<ul className="subsubsub">
				{ views.map( ( view, index ) => (
					<li key={ view.value || 'all' }>
						<button
							type="button"
							className={ `button-link socdis-view${
								state === view.value ? ' current' : ''
							}` }
							aria-current={
								state === view.value ? 'page' : undefined
							}
							onClick={ () => filter( setState, view.value ) }
						>
							{ view.label }{ ' ' }
							<span className="count">({ view.count })</span>
						</button>
						{ ( index < views.length - 1 || canCompose ) && ' | ' }
					</li>
				) ) }
				{ canCompose && urls.trash && (
					<li>
						<a href={ urls.trash }>
							{ __( 'Trash', 'social-dispatch' ) }
						</a>
					</li>
				) }
			</ul>
			<form
				onSubmit={ ( event ) => {
					event.preventDefault();
					filter( setSearch, typed.trim() );
				} }
			>
				<p className="search-box">
					<label
						className="screen-reader-text"
						htmlFor="socdis-queue-search"
					>
						{ __( 'Search posts', 'social-dispatch' ) }
					</label>
					<input
						type="search"
						id="socdis-queue-search"
						value={ typed }
						onChange={ ( event ) => setTyped( event.target.value ) }
					/>{ ' ' }
					<button type="submit" className="button">
						{ __( 'Search posts', 'social-dispatch' ) }
					</button>
				</p>
			</form>
			<div className="tablenav top">
				<div className="alignleft actions bulkactions">
					<label
						className="screen-reader-text"
						htmlFor="socdis-queue-bulk"
					>
						{ __( 'Select bulk action', 'social-dispatch' ) }
					</label>
					<select
						id="socdis-queue-bulk"
						value={ bulk }
						onChange={ ( event ) => setBulk( event.target.value ) }
					>
						<option value="">
							{ __( 'Bulk actions', 'social-dispatch' ) }
						</option>
						{ bulkActions().map( ( value ) => (
							<option key={ value } value={ value }>
								{ actionLabel( value ) }
							</option>
						) ) }
					</select>{ ' ' }
					<button
						type="button"
						className="button action"
						disabled={ busy || ! bulk || selected.length === 0 }
						onClick={ () => {
							if ( bulk === 'reject' ) {
								setComment( '' );
								setAsking( { action: 'reject', row: null } );
								return;
							}
							applyBulk();
						} }
					>
						{ __( 'Apply', 'social-dispatch' ) }
					</button>
				</div>
				<div className="alignleft actions">
					<label
						className="screen-reader-text"
						htmlFor="socdis-queue-kind"
					>
						{ __( 'Filter by type', 'social-dispatch' ) }
					</label>
					<select
						id="socdis-queue-kind"
						value={ kind }
						onChange={ ( event ) =>
							filter( setKind, event.target.value )
						}
					>
						<option value="">
							{ __( 'All types', 'social-dispatch' ) }
						</option>
						<option value="standalone">
							{ __( 'Standalone', 'social-dispatch' ) }
						</option>
						<option value="attached">
							{ __( 'Shared from content', 'social-dispatch' ) }
						</option>
					</select>{ ' ' }
					<label
						className="screen-reader-text"
						htmlFor="socdis-queue-account"
					>
						{ __( 'Filter by account', 'social-dispatch' ) }
					</label>
					<select
						id="socdis-queue-account"
						value={ account }
						onChange={ ( event ) =>
							filter( setAccount, event.target.value )
						}
					>
						<option value="">
							{ __( 'All accounts', 'social-dispatch' ) }
						</option>
						{ accounts.map( ( one ) => (
							<option key={ one.id } value={ String( one.id ) }>
								{ one.label }
							</option>
						) ) }
					</select>
				</div>
				{ data && (
					<Pagination
						total={ data.total }
						page={ page }
						pages={ data.pages }
						onPage={ setPage }
					/>
				) }
				<br className="clear" />
			</div>
			{ data && data.capped && (
				<p className="socdis-muted">
					{ __(
						'Only the most recent posts are counted and listed here. Narrow the list by account or search to reach older ones.',
						'social-dispatch'
					) }
				</p>
			) }
			<table className="wp-list-table widefat fixed striped table-view-list socdis-queue-table">
				<caption className="screen-reader-text">
					{ __(
						'Posts and the accounts they are shared to',
						'social-dispatch'
					) }
				</caption>
				<thead>
					<tr>
						<td className="manage-column column-cb check-column">
							<input
								type="checkbox"
								aria-label={ __(
									'Select all',
									'social-dispatch'
								) }
								checked={ allSelected }
								onChange={ ( event ) =>
									setSelected(
										event.target.checked
											? rows.map( ( row ) => row.item_id )
											: []
									)
								}
							/>
						</td>
						<th
							scope="col"
							className="manage-column column-title column-primary"
						>
							{ __( 'Post', 'social-dispatch' ) }
						</th>
						<th scope="col" className="manage-column">
							{ __( 'Type', 'social-dispatch' ) }
						</th>
						<th
							scope="col"
							className="manage-column socdis-queue-table__accounts"
						>
							{ __( 'Accounts', 'social-dispatch' ) }
						</th>
						<th scope="col" className="manage-column">
							{ __( 'Scheduled', 'social-dispatch' ) }
						</th>
						<th scope="col" className="manage-column">
							{ __( 'Author', 'social-dispatch' ) }
						</th>
					</tr>
				</thead>
				<tbody>
					{ data === null && (
						<tr>
							<td colSpan="6">
								<Spinner />
							</td>
						</tr>
					) }
					{ data !== null && rows.length === 0 && (
						<tr className="no-items">
							<td className="colspanchange" colSpan="6">
								<EmptyQueue
									filtered={
										!! (
											state ||
											account ||
											kind ||
											search
										)
									}
								/>
							</td>
						</tr>
					) }
					{ rows.map( ( post ) => {
						const title =
							post.title || __( '(no title)', 'social-dispatch' );
						const open = ( event ) => {
							event.preventDefault();
							onOpen( post.item_id );
						};
						const authors = [
							...new Set(
								post.targets.map(
									( target ) => target.author_name
								)
							),
						];
						return (
							<tr
								key={ post.item_id }
								className={
									expanded.includes( post.item_id )
										? 'is-expanded'
										: undefined
								}
							>
								<th scope="row" className="check-column">
									<input
										type="checkbox"
										aria-label={ sprintf(
											/* translators: %s: post title. */
											__(
												'Select %s',
												'social-dispatch'
											),
											title
										) }
										checked={ selected.includes(
											post.item_id
										) }
										onChange={ ( event ) =>
											setSelected( ( current ) =>
												event.target.checked
													? [
															...current,
															post.item_id,
														]
													: current.filter(
															( id ) =>
																id !==
																post.item_id
														)
											)
										}
									/>
								</th>
								<td className="title column-title has-row-actions column-primary">
									<strong>
										<a
											className="row-title"
											href={ itemUrl( post.item_id ) }
											onClick={ open }
										>
											{ title }
										</a>
										{ post.item_status !== 'present' && (
											<span className="post-state">
												{ ' — ' }
												{ post.item_status === 'trash'
													? __(
															'Its content is in the trash',
															'social-dispatch'
														)
													: __(
															'Its content was deleted',
															'social-dispatch'
														) }
											</span>
										) }
									</strong>
									<div className="row-actions">
										<span className="edit">
											<a
												href={ itemUrl( post.item_id ) }
												onClick={ open }
												aria-label={ sprintf(
													/* translators: %s: post title. */
													__(
														'Open %s',
														'social-dispatch'
													),
													title
												) }
											>
												{ __(
													'Open',
													'social-dispatch'
												) }
											</a>
										</span>
										{ rejectableIn( post ).length > 0 && (
											<span className="trash">
												{ ' | ' }
												<button
													type="button"
													className="button-link submitdelete"
													disabled={ busy }
													aria-label={ sprintf(
														/* translators: %s: post title. */
														__(
															'Reject %s on every account that waits for you',
															'social-dispatch'
														),
														title
													) }
													onClick={ () => {
														setComment( '' );
														setAsking( {
															action: 'reject',
															row: null,
															post,
														} );
													} }
												>
													{ __(
														'Reject',
														'social-dispatch'
													) }
												</button>
											</span>
										) }
										{ post.trash_url && (
											<span className="trash">
												{ ' | ' }
												<a
													className="submitdelete"
													href={ post.trash_url }
													aria-label={ sprintf(
														/* translators: %s: post title. */
														__(
															'Move %s to the trash',
															'social-dispatch'
														),
														title
													) }
												>
													{ __(
														'Trash',
														'social-dispatch'
													) }
												</a>
											</span>
										) }
									</div>
									<button
										type="button"
										className="toggle-row"
										onClick={ () =>
											setExpanded( ( current ) =>
												current.includes( post.item_id )
													? current.filter(
															( id ) =>
																id !==
																post.item_id
														)
													: [
															...current,
															post.item_id,
														]
											)
										}
									>
										<span className="screen-reader-text">
											{ __(
												'Show more details',
												'social-dispatch'
											) }
										</span>
									</button>
								</td>
								<td
									data-colname={ __(
										'Type',
										'social-dispatch'
									) }
								>
									{ typeLabel( post ) }
								</td>
								<td
									className="socdis-queue-table__accounts"
									data-colname={ __(
										'Accounts',
										'social-dispatch'
									) }
								>
									<ul className="socdis-accounts-list">
										{ post.targets.map( ( target ) => (
											<AccountLine
												key={ target.id }
												target={ target }
												title={ title }
												busy={ busy }
												onAction={ start }
											/>
										) ) }
									</ul>
								</td>
								<td
									data-colname={ __(
										'Scheduled',
										'social-dispatch'
									) }
								>
									{ formatTime(
										nextTime( post.targets )
									) || <span aria-hidden="true">—</span> }
								</td>
								<td
									data-colname={ __(
										'Author',
										'social-dispatch'
									) }
								>
									{ authors.join( ', ' ) }
								</td>
							</tr>
						);
					} ) }
				</tbody>
			</table>
			<div className="tablenav bottom">
				{ data && (
					<Pagination
						total={ data.total }
						page={ page }
						pages={ data.pages }
						onPage={ setPage }
					/>
				) }
				<br className="clear" />
			</div>
			{ asking && asking.action === 'reject' && (
				<Confirm
					title={ rejectTitle( asking, selected.length ) }
					confirmLabel={ __( 'Reject', 'social-dispatch' ) }
					isDestructive
					disabled={ comment.trim() === '' }
					onConfirm={ confirm }
					onCancel={ () => setAsking( null ) }
				>
					<TextareaControl
						__nextHasNoMarginBottom
						label={ __(
							'Why is it rejected? The author sees this.',
							'social-dispatch'
						) }
						value={ comment }
						onChange={ setComment }
					/>
				</Confirm>
			) }
			{ asking && asking.action === 'delete' && (
				<Confirm
					title={ __(
						'Delete the live post from the platform?',
						'social-dispatch'
					) }
					confirmLabel={ __(
						'Delete from platform',
						'social-dispatch'
					) }
					isDestructive
					onConfirm={ confirm }
					onCancel={ () => setAsking( null ) }
				>
					<p>
						{ sprintf(
							/* translators: 1: post title, 2: account label. */
							__(
								'This removes “%1$s” from %2$s. It cannot be undone; the post stays in WordPress.',
								'social-dispatch'
							),
							asking.row.item_title,
							asking.row.account_label
						) }
					</p>
				</Confirm>
			) }
		</div>
	);
}
