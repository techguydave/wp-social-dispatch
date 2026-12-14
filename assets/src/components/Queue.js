/**
 * The Social Queue: every target the user may view, as a WordPress list
 * table with state views, search, an account filter, row actions, bulk
 * actions and pages.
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
 * How many rows a page of the queue holds.
 */
const PER_PAGE = 20;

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
					'No posts match. Try another state, account or search.',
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
					'Posts appear here once they are shared to an account, with one row for each account.',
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
 * Shows the queue.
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
					state,
					account,
					search,
					page,
					per_page: PER_PAGE,
				} )
			);
		} catch ( e ) {
			setData( { targets: [], total: 0, pages: 0, counts: {} } );
			notify(
				'error',
				errorMessage(
					e,
					__( 'The queue could not be loaded.', 'social-dispatch' )
				)
			);
		}
	}, [ state, account, search, page, notify ] );

	useEffect( () => {
		setSelected( [] );
		load();
	}, [ load ] );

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
			() => send( `/targets/${ row.id }/${ action }`, body ),
			() => ( { status: 'success', text: doneLabel( action ) } )
		);

	/**
	 * Applies the chosen bulk action to the selected rows.
	 *
	 * @param {Object} body Extra fields for the request, such as the comment of a rejection.
	 * @return {Promise<void>} Settles when the list has reloaded.
	 */
	const applyBulk = ( body = {} ) =>
		run(
			() =>
				send( '/targets/bulk', {
					ids: selected,
					transition: bulk,
					...body,
				} ),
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
		const { action, row } = asking;
		setAsking( null );
		const body = action === 'reject' ? { comment } : {};
		if ( row ) {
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

	const rows = data ? data.targets : [];
	const counts = data ? data.counts : {};
	const all = Object.values( counts ).reduce( ( sum, n ) => sum + n, 0 );
	const allSelected = rows.length > 0 && selected.length === rows.length;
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
			{ data !== null && ! account && ! search && (
				<Checklist hasPosts={ all > 0 } />
			) }
			<h2 className="screen-reader-text">
				{ __( 'Filter the queue', 'social-dispatch' ) }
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
						{ index < views.length - 1 && ' | ' }
					</li>
				) ) }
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
											? rows.map( ( row ) => row.id )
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
							{ __( 'Account', 'social-dispatch' ) }
						</th>
						<th scope="col" className="manage-column">
							{ __( 'State', 'social-dispatch' ) }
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
										!! ( state || account || search )
									}
								/>
							</td>
						</tr>
					) }
					{ rows.map( ( row ) => {
						const title =
							row.item_title ||
							__( '(no title)', 'social-dispatch' );
						const actions = rowActions( row.actions || [] );
						return (
							<tr
								key={ row.id }
								className={
									expanded.includes( row.id )
										? 'is-expanded'
										: undefined
								}
							>
								<th scope="row" className="check-column">
									<input
										type="checkbox"
										aria-label={ sprintf(
											/* translators: 1: post title, 2: account label. */
											__(
												'Select %1$s on %2$s',
												'social-dispatch'
											),
											title,
											row.account_label
										) }
										checked={ selected.includes( row.id ) }
										onChange={ ( event ) =>
											setSelected( ( current ) =>
												event.target.checked
													? [ ...current, row.id ]
													: current.filter(
															( id ) =>
																id !== row.id
														)
											)
										}
									/>
								</th>
								<td className="title column-title has-row-actions column-primary">
									<strong>
										<a
											className="row-title"
											href={ itemUrl( row.item_id ) }
											onClick={ ( event ) => {
												event.preventDefault();
												onOpen( row.item_id );
											} }
										>
											{ title }
										</a>
									</strong>
									<div className="row-actions">
										<span className="edit">
											<a
												href={ itemUrl( row.item_id ) }
												onClick={ ( event ) => {
													event.preventDefault();
													onOpen( row.item_id );
												} }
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
										{ actions.map( ( action ) => (
											<span
												key={ action }
												className={
													action === 'delete' ||
													action === 'reject'
														? 'trash'
														: action
												}
											>
												{ ' | ' }
												<button
													type="button"
													className={ `button-link${
														action === 'delete' ||
														action === 'reject'
															? ' submitdelete'
															: ''
													}` }
													disabled={ busy }
													aria-label={ sprintf(
														/* translators: 1: action such as "Approve", 2: post title, 3: account label. */
														__(
															'%1$s: %2$s on %3$s',
															'social-dispatch'
														),
														actionLabel( action ),
														title,
														row.account_label
													) }
													onClick={ () =>
														start( row, action )
													}
												>
													{ actionLabel( action ) }
												</button>
											</span>
										) ) }
									</div>
									<button
										type="button"
										className="toggle-row"
										onClick={ () =>
											setExpanded( ( current ) =>
												current.includes( row.id )
													? current.filter(
															( id ) =>
																id !== row.id
														)
													: [ ...current, row.id ]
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
										'Account',
										'social-dispatch'
									) }
								>
									<AccountName
										platform={ row.platform }
										label={ row.account_label }
									/>
									{ row.remote_url &&
										row.state !== 'deleted' && (
											<div>
												<a
													href={ row.remote_url }
													target="_blank"
													rel="noopener noreferrer"
												>
													{ __(
														'View post',
														'social-dispatch'
													) }
													<span className="screen-reader-text">
														{ ' ' }
														{ __(
															'(opens in a new tab)',
															'social-dispatch'
														) }
													</span>
												</a>
											</div>
										) }
								</td>
								<td
									data-colname={ __(
										'State',
										'social-dispatch'
									) }
								>
									<span
										className={ `socdis-state socdis-state--${ row.state }` }
									>
										{ stateLabel( row.state ) }
									</span>
								</td>
								<td
									data-colname={ __(
										'Scheduled',
										'social-dispatch'
									) }
								>
									{ formatTime( row.scheduled_at ) || (
										<span aria-hidden="true">—</span>
									) }
								</td>
								<td
									data-colname={ __(
										'Author',
										'social-dispatch'
									) }
								>
									{ row.author_name }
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
					title={
						asking.row
							? __( 'Reject this post?', 'social-dispatch' )
							: sprintf(
									/* translators: %d: number of posts. */
									_n(
										'Reject %d post?',
										'Reject %d posts?',
										selected.length,
										'social-dispatch'
									),
									selected.length
								)
					}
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
