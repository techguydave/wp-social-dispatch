/**
 * The audit log: who did what and when, newest first.
 *
 * Read-only, and only for users with the Administrator role; the server
 * checks that on every request and has no route that changes an entry
 * (docs/ARCHITECTURE.md, threat 19). Entries were scrubbed of secrets when
 * they were written.
 */

/**
 * WordPress dependencies
 */
import { Spinner } from '@wordpress/components';
import { useCallback, useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { addQueryArgs } from '@wordpress/url';

/**
 * Internal dependencies
 */
import { boot, errorMessage, get, itemUrl, platformFacts } from '../api';
import { formatTime } from '../labels';
import { useFeedback } from './Feedback';
import { Pagination } from './Pagination';
import { AccountName } from './PlatformIcon';

/**
 * Returns the label of an entry's result.
 *
 * @param {string} result "ok", "denied" or "error".
 * @return {string} The translated label; the value itself when unknown.
 */
export function resultLabel( result ) {
	const labels = {
		ok: __( 'Done', 'social-dispatch' ),
		denied: __( 'Refused', 'social-dispatch' ),
		error: __( 'Failed', 'social-dispatch' ),
	};
	return labels[ result ] || result;
}

/**
 * Writes an entry's extra details as "name: value" pairs.
 *
 * @param {Object} context The details stored with the entry.
 * @return {string} The pairs, separated by semicolons; empty when there are none.
 */
export function contextText( context ) {
	return Object.entries( context || {} )
		.map(
			( [ name, value ] ) =>
				`${ name }: ${
					value !== null && typeof value === 'object'
						? JSON.stringify( value )
						: String( value )
				}`
		)
		.join( '; ' );
}

/**
 * The columns the log can be sorted by, in the order they are shown.
 *
 * @return {Array<{key: string, label: string}>} The API's name for each and its heading.
 */
export function sortableColumns() {
	return [
		{ key: 'time', label: __( 'Time', 'social-dispatch' ) },
		{ key: 'user', label: __( 'User', 'social-dispatch' ) },
		{ key: 'event', label: __( 'Event', 'social-dispatch' ) },
		{ key: 'result', label: __( 'Result', 'social-dispatch' ) },
		{ key: 'account', label: __( 'Account', 'social-dispatch' ) },
	];
}

/**
 * Reads the order the address asks for (`orderby=user&order=asc`).
 *
 * @return {{orderby: string, order: string}} A column the log can be sorted by and a direction; time, newest first, by default.
 */
export function sortFromAddress() {
	const params = new URLSearchParams( window.location.search );
	const orderby = params.get( 'orderby' );
	return {
		orderby: sortableColumns().some( ( column ) => column.key === orderby )
			? orderby
			: 'time',
		order: params.get( 'order' ) === 'asc' ? 'asc' : 'desc',
	};
}

/**
 * Shows the log.
 *
 * @return {Element} The screen.
 */
export function AuditLog() {
	const [ data, setData ] = useState( null );
	const [ accounts, setAccounts ] = useState( [] );
	const [ event, setEvent ] = useState( '' );
	const [ typed, setTyped ] = useState( '' );
	const [ result, setResult ] = useState( '' );
	const [ account, setAccount ] = useState( '' );
	const [ user, setUser ] = useState( '' );
	const [ platform, setPlatform ] = useState( '' );
	const [ sort, setSort ] = useState( sortFromAddress );
	const [ page, setPage ] = useState( 1 );
	const [ expanded, setExpanded ] = useState( [] );
	const { element: notice, notify } = useFeedback();

	const load = useCallback( async () => {
		try {
			setData(
				await get( '/audit', {
					event,
					result,
					account,
					user,
					platform,
					...sort,
					page,
				} )
			);
		} catch ( e ) {
			setData( { entries: [], total: 0, pages: 0, users: [] } );
			notify(
				'error',
				errorMessage(
					e,
					__(
						'The audit log could not be loaded.',
						'social-dispatch'
					)
				)
			);
		}
	}, [ event, result, account, user, platform, sort, page, notify ] );

	useEffect( () => {
		load();
	}, [ load ] );

	useEffect( () => {
		get( '/accounts' )
			.then( setAccounts )
			.catch( () => setAccounts( [] ) );
	}, [] );

	/**
	 * Shows the log from its first page with a different filter.
	 *
	 * @param {(value: string) => void} set   The filter's setter.
	 * @param {string}                  value Its new value.
	 * @return {void}
	 */
	const filter = ( set, value ) => {
		set( value );
		setPage( 1 );
	};

	/**
	 * Builds the address of the log sorted by a column.
	 *
	 * Selecting the column the log is already sorted by turns the order round.
	 *
	 * @param {string} key The column.
	 * @return {{orderby: string, order: string, href: string}} The new order and its address.
	 */
	const sortedBy = ( key ) => {
		let order = key === 'time' ? 'desc' : 'asc';
		if ( sort.orderby === key ) {
			order = sort.order === 'asc' ? 'desc' : 'asc';
		}
		return {
			orderby: key,
			order,
			href: addQueryArgs( window.location.href, { orderby: key, order } ),
		};
	};

	const entries = data ? data.entries : [];
	const users = data ? data.users || [] : [];
	const usersUrl = boot().urls.users;
	const platforms = Object.keys( boot().platforms );

	return (
		<div className="socdis-audit">
			{ notice }
			<div className="tablenav top">
				<form
					className="alignleft actions"
					onSubmit={ ( submitted ) => {
						submitted.preventDefault();
						filter( setEvent, typed.trim() );
					} }
				>
					<label
						className="screen-reader-text"
						htmlFor="socdis-audit-event"
					>
						{ __( 'Event name starts with', 'social-dispatch' ) }
					</label>
					<input
						type="search"
						id="socdis-audit-event"
						placeholder={ __(
							'Event, such as grant or target',
							'social-dispatch'
						) }
						value={ typed }
						onChange={ ( change ) =>
							setTyped( change.target.value )
						}
					/>{ ' ' }
					<label
						className="screen-reader-text"
						htmlFor="socdis-audit-result"
					>
						{ __( 'Filter by result', 'social-dispatch' ) }
					</label>
					<select
						id="socdis-audit-result"
						value={ result }
						onChange={ ( change ) =>
							filter( setResult, change.target.value )
						}
					>
						<option value="">
							{ __( 'All results', 'social-dispatch' ) }
						</option>
						{ [ 'ok', 'denied', 'error' ].map( ( value ) => (
							<option key={ value } value={ value }>
								{ resultLabel( value ) }
							</option>
						) ) }
					</select>{ ' ' }
					<label
						className="screen-reader-text"
						htmlFor="socdis-audit-account"
					>
						{ __( 'Filter by account', 'social-dispatch' ) }
					</label>
					<select
						id="socdis-audit-account"
						value={ account }
						onChange={ ( change ) =>
							filter( setAccount, change.target.value )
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
					</select>{ ' ' }
					<label
						className="screen-reader-text"
						htmlFor="socdis-audit-user"
					>
						{ __( 'Filter by user', 'social-dispatch' ) }
					</label>
					<select
						id="socdis-audit-user"
						value={ user }
						onChange={ ( change ) =>
							filter( setUser, change.target.value )
						}
					>
						<option value="">
							{ __( 'All users', 'social-dispatch' ) }
						</option>
						{ users.map( ( one ) => (
							<option key={ one.id } value={ String( one.id ) }>
								{ one.login }
							</option>
						) ) }
					</select>{ ' ' }
					<label
						className="screen-reader-text"
						htmlFor="socdis-audit-platform"
					>
						{ __( 'Filter by platform', 'social-dispatch' ) }
					</label>
					<select
						id="socdis-audit-platform"
						value={ platform }
						onChange={ ( change ) =>
							filter( setPlatform, change.target.value )
						}
					>
						<option value="">
							{ __( 'All platforms', 'social-dispatch' ) }
						</option>
						{ platforms.map( ( slug ) => (
							<option key={ slug } value={ slug }>
								{ platformFacts( slug ).name }
							</option>
						) ) }
					</select>{ ' ' }
					<button type="submit" className="button">
						{ __( 'Filter', 'social-dispatch' ) }
					</button>
				</form>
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
			<table className="wp-list-table widefat fixed striped table-view-list socdis-audit-table">
				<caption className="screen-reader-text">
					{ __( 'Audit log entries', 'social-dispatch' ) }
				</caption>
				<thead>
					<tr>
						{ sortableColumns().map( ( column ) => {
							const next = sortedBy( column.key );
							const sorted = sort.orderby === column.key;
							return (
								<th
									key={ column.key }
									scope="col"
									className={ [
										'manage-column',
										column.key === 'time'
											? 'column-primary'
											: '',
										sorted ? 'sorted' : 'sortable',
										sorted ? sort.order : next.order,
									]
										.join( ' ' )
										.trim() }
									aria-sort={
										sorted
											? `${ sort.order }ending`
											: undefined
									}
								>
									<a
										href={ next.href }
										onClick={ ( click ) => {
											click.preventDefault();
											window.history.replaceState(
												null,
												'',
												next.href
											);
											setSort( {
												orderby: next.orderby,
												order: next.order,
											} );
											setPage( 1 );
										} }
									>
										<span>{ column.label }</span>
										<span className="sorting-indicators">
											<span
												className="sorting-indicator asc"
												aria-hidden="true"
											/>
											<span
												className="sorting-indicator desc"
												aria-hidden="true"
											/>
										</span>
										{ ! sorted && (
											<span className="screen-reader-text">
												{ next.order === 'asc'
													? __(
															'Sort ascending.',
															'social-dispatch'
														)
													: __(
															'Sort descending.',
															'social-dispatch'
														) }
											</span>
										) }
									</a>
								</th>
							);
						} ) }
						<th scope="col" className="socdis-audit-details">
							{ __( 'Details', 'social-dispatch' ) }
						</th>
						<th scope="col" className="socdis-audit-post">
							{ __( 'Post', 'social-dispatch' ) }
						</th>
					</tr>
				</thead>
				<tbody>
					{ data === null && (
						<tr>
							<td colSpan="7">
								<Spinner />
							</td>
						</tr>
					) }
					{ data !== null && entries.length === 0 && (
						<tr className="no-items">
							<td className="colspanchange" colSpan="7">
								{ event || result || account || user || platform
									? __(
											'No entries match.',
											'social-dispatch'
										)
									: __(
											'Nothing has been recorded yet. Entries appear as accounts are connected, rights are changed and posts move through the queue.',
											'social-dispatch'
										) }
							</td>
						</tr>
					) }
					{ entries.map( ( entry ) => (
						<tr
							key={ entry.id }
							className={
								expanded.includes( entry.id )
									? 'is-expanded'
									: undefined
							}
						>
							<td className="column-primary">
								{ formatTime( entry.created_at ) }
								<span className="socdis-audit-brief">
									{ entry.event }
								</span>
								<button
									type="button"
									className="toggle-row"
									onClick={ () =>
										setExpanded( ( current ) =>
											current.includes( entry.id )
												? current.filter(
														( id ) =>
															id !== entry.id
													)
												: [ ...current, entry.id ]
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
								data-colname={ __( 'User', 'social-dispatch' ) }
							>
								{ ! entry.user_login &&
									__( '(system)', 'social-dispatch' ) }
								{ entry.user_login && usersUrl && (
									<a
										href={ addQueryArgs( usersUrl, {
											s: entry.user_login,
										} ) }
									>
										{ entry.user_login }
									</a>
								) }
								{ entry.user_login &&
									! usersUrl &&
									entry.user_login }
							</td>
							<td
								data-colname={ __(
									'Event',
									'social-dispatch'
								) }
							>
								<code>{ entry.event }</code>
							</td>
							<td
								data-colname={ __(
									'Result',
									'social-dispatch'
								) }
							>
								<span
									className={ `socdis-state socdis-result--${ entry.result }` }
								>
									{ resultLabel( entry.result ) }
								</span>
							</td>
							<td
								data-colname={ __(
									'Account',
									'social-dispatch'
								) }
							>
								{ entry.account_id > 0 &&
									( entry.platform ? (
										<AccountName
											platform={ entry.platform }
											label={
												entry.account_label ||
												`#${ entry.account_id }`
											}
										/>
									) : (
										// The account is gone, so its platform is no longer known.
										entry.account_label ||
										`#${ entry.account_id }`
									) ) }
							</td>
							<td
								className="socdis-audit-details"
								data-colname={ __(
									'Details',
									'social-dispatch'
								) }
							>
								{ contextText( entry.context ) }
							</td>
							<td
								className="socdis-audit-post"
								data-colname={ __( 'Post', 'social-dispatch' ) }
							>
								{ entry.item_id && (
									<a
										href={ itemUrl( entry.item_id ) }
										aria-label={ __(
											'Open the post',
											'social-dispatch'
										) }
										title={ __(
											'Open the post',
											'social-dispatch'
										) }
									>
										<span
											className="dashicons dashicons-admin-links"
											aria-hidden="true"
										/>
									</a>
								) }
							</td>
						</tr>
					) ) }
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
		</div>
	);
}
