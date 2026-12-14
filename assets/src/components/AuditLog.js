/**
 * The audit log: who did what and when, newest first.
 *
 * Read-only, and only for users with `socdis_manage_settings`; the server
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

/**
 * Internal dependencies
 */
import { errorMessage, get, itemUrl } from '../api';
import { formatTime } from '../labels';
import { useFeedback } from './Feedback';
import { Pagination } from './Pagination';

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
	const [ page, setPage ] = useState( 1 );
	const [ expanded, setExpanded ] = useState( [] );
	const { element: notice, notify } = useFeedback();

	const load = useCallback( async () => {
		try {
			setData( await get( '/audit', { event, result, account, page } ) );
		} catch ( e ) {
			setData( { entries: [], total: 0, pages: 0 } );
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
	}, [ event, result, account, page, notify ] );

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

	const entries = data ? data.entries : [];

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
						<th scope="col" className="column-primary">
							{ __( 'Time', 'social-dispatch' ) }
						</th>
						<th scope="col">{ __( 'User', 'social-dispatch' ) }</th>
						<th scope="col">
							{ __( 'Event', 'social-dispatch' ) }
						</th>
						<th scope="col">
							{ __( 'Result', 'social-dispatch' ) }
						</th>
						<th scope="col">
							{ __( 'Account', 'social-dispatch' ) }
						</th>
						<th scope="col" className="socdis-audit-details">
							{ __( 'Details', 'social-dispatch' ) }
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
					{ data !== null && entries.length === 0 && (
						<tr className="no-items">
							<td className="colspanchange" colSpan="6">
								{ event || result || account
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
								{ entry.user_login ||
									__( '(system)', 'social-dispatch' ) }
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
								{ entry.account_label ||
									( entry.account_id
										? `#${ entry.account_id }`
										: '' ) }
							</td>
							<td
								className="socdis-audit-details"
								data-colname={ __(
									'Details',
									'social-dispatch'
								) }
							>
								{ entry.item_id && (
									<>
										<a href={ itemUrl( entry.item_id ) }>
											{ __(
												'Open the post',
												'social-dispatch'
											) }
										</a>{ ' ' }
									</>
								) }
								{ contextText( entry.context ) }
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
