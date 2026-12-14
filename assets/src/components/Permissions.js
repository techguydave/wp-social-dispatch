/**
 * The permissions matrix: who may do what on each account.
 *
 * Only users with `socdis_manage_settings` reach this screen, and the server
 * checks that again on every request (docs/ARCHITECTURE.md, sections 4.2 and
 * 9). Grants go to roles and to single users; a user's rights are the union of
 * both.
 */

/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import {
	Button,
	Card,
	CardBody,
	CardHeader,
	CheckboxControl,
	Notice,
	Spinner,
	TextControl,
	ToggleControl,
} from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { addQueryArgs } from '@wordpress/url';

/**
 * Internal dependencies
 */
import { boot, errorMessage, get, send } from '../api';
import { grantLabel } from '../labels';
import { AccountHealth } from './AccountHealth';
import { ConnectAccount } from './ConnectAccount';

/**
 * Lists the rows of one account's matrix: every role, then every user who
 * holds a grant there or was just added by the administrator.
 *
 * @param {Object}   matrix    The API's matrix data.
 * @param {number}   accountId The account.
 * @param {Object[]} extra     Users added on this screen who hold no grant yet.
 * @return {Array<{type: string, principal: string, name: string}>} The rows.
 */
export function principalRows( matrix, accountId, extra ) {
	const rows = matrix.roles.map( ( role ) => ( {
		type: 'role',
		principal: role.slug,
		name: role.name,
	} ) );
	const seen = new Set();
	const users = [
		...matrix.grants
			.filter(
				( grant ) =>
					grant.account_id === accountId &&
					grant.principal_type === 'user'
			)
			.map( ( grant ) => ( {
				principal: grant.principal,
				name: grant.name,
			} ) ),
		...extra,
	];
	users.forEach( ( user ) => {
		if ( ! seen.has( user.principal ) ) {
			seen.add( user.principal );
			rows.push( { type: 'user', ...user } );
		}
	} );
	return rows;
}

/**
 * Shows one account: its settings and its grants.
 *
 * @param {Object}                                           props             Component props.
 * @param {Object}                                           props.account     The account.
 * @param {Object}                                           props.matrix      The API's matrix data.
 * @param {(change: () => Promise<Object>) => Promise<void>} props.request     Runs a request and reloads; takes a function returning a promise.
 * @param {boolean}                                          props.busy        Whether a request is running.
 * @param {(account: Object) => void}                        props.onReconnect Opens the reconnect form for the account.
 * @return {Element} The card.
 */
export function AccountCard( { account, matrix, request, busy, onReconnect } ) {
	const [ label, setLabel ] = useState( account.label );
	const [ find, setFind ] = useState( '' );
	const [ found, setFound ] = useState( [] );
	const [ extra, setExtra ] = useState( [] );
	const [ armed, setArmed ] = useState( false );
	const active = account.status === 'active';

	/**
	 * Tells whether a role or user holds an action on this account.
	 *
	 * @param {Object} row    The matrix row.
	 * @param {string} action The action.
	 * @return {boolean} True when the grant is stored.
	 */
	const holds = ( row, action ) =>
		matrix.grants.some(
			( grant ) =>
				grant.account_id === account.id &&
				grant.principal_type === row.type &&
				grant.principal === row.principal &&
				grant.action === action
		);

	/**
	 * Looks users up by name, login or email, through WordPress's own users route.
	 *
	 * @return {Promise<void>} Settles when the search has finished.
	 */
	const search = async () => {
		try {
			const users = await apiFetch( {
				path: addQueryArgs( '/wp/v2/users', {
					search: find,
					per_page: 5,
					context: 'edit',
				} ),
			} );
			setFound( users );
		} catch {
			setFound( [] );
		}
	};

	return (
		<Card className="socdis-account">
			<CardHeader>
				<strong>{ account.label }</strong>
				<span className="socdis-muted">
					{ account.platform }
					{ account.status === 'disconnected' &&
						` · ${ __( 'Disconnected', 'social-dispatch' ) }` }
					{ account.status === 'needs_reconnect' &&
						` · ${ __(
							'Needs reconnecting',
							'social-dispatch'
						) }` }
				</span>
			</CardHeader>
			<CardBody>
				{ account.status !== 'disconnected' && (
					<AccountHealth
						account={ account }
						request={ request }
						busy={ busy }
					/>
				) }
				{ active && (
					<>
						<div className="socdis-row">
							<TextControl
								__next40pxDefaultSize
								__nextHasNoMarginBottom
								label={ __( 'Label', 'social-dispatch' ) }
								value={ label }
								onChange={ setLabel }
							/>
							<Button
								variant="secondary"
								disabled={
									busy ||
									label === account.label ||
									label.trim() === ''
								}
								onClick={ () =>
									request( () =>
										send( `/accounts/${ account.id }`, {
											label,
										} )
									)
								}
							>
								{ __( 'Rename', 'social-dispatch' ) }
							</Button>
						</div>
						<ToggleControl
							__nextHasNoMarginBottom
							label={ __(
								'Require a different approver',
								'social-dispatch'
							) }
							help={ __(
								'When on, nobody can approve a post they wrote or edited as its author.',
								'social-dispatch'
							) }
							checked={ account.require_different_approver }
							disabled={ busy }
							onChange={ ( on ) =>
								request( () =>
									send( `/accounts/${ account.id }`, {
										require_different_approver: on,
									} )
								)
							}
						/>
						<table className="wp-list-table widefat striped socdis-table socdis-matrix">
							<thead>
								<tr>
									<th scope="col">
										{ __(
											'Role or user',
											'social-dispatch'
										) }
									</th>
									{ matrix.actions.map( ( action ) => (
										<th scope="col" key={ action }>
											{ grantLabel( action ) }
										</th>
									) ) }
								</tr>
							</thead>
							<tbody>
								{ principalRows(
									matrix,
									account.id,
									extra
								).map( ( row ) => (
									<tr
										key={ `${ row.type }:${ row.principal }` }
									>
										<th scope="row">
											{ row.name }
											{ row.type === 'user' && (
												<span className="socdis-muted">
													{ ` (${ __(
														'user',
														'social-dispatch'
													) })` }
												</span>
											) }
										</th>
										{ matrix.actions.map( ( action ) => (
											<td key={ action }>
												<CheckboxControl
													__nextHasNoMarginBottom
													aria-label={ sprintf(
														/* translators: 1: action such as "Approve", 2: role or user name, 3: account label. */
														__(
															'%1$s for %2$s on %3$s',
															'social-dispatch'
														),
														grantLabel( action ),
														row.name,
														account.label
													) }
													checked={ holds(
														row,
														action
													) }
													disabled={ busy }
													onChange={ ( on ) =>
														request( () =>
															send(
																'/grants',
																{
																	account_id:
																		account.id,
																	principal_type:
																		row.type,
																	principal:
																		row.principal,
																	action,
																},
																on
																	? 'POST'
																	: 'DELETE'
															)
														)
													}
												/>
											</td>
										) ) }
									</tr>
								) ) }
							</tbody>
						</table>
						<div className="socdis-row">
							<TextControl
								__next40pxDefaultSize
								__nextHasNoMarginBottom
								label={ __(
									'Add a user by name or email',
									'social-dispatch'
								) }
								value={ find }
								onChange={ setFind }
							/>
							<Button
								variant="secondary"
								disabled={ find.trim() === '' }
								onClick={ search }
							>
								{ __( 'Find', 'social-dispatch' ) }
							</Button>
							{ found.map( ( user ) => (
								<Button
									key={ user.id }
									variant="tertiary"
									onClick={ () => {
										setExtra( [
											...extra,
											{
												principal: String( user.id ),
												name: user.name,
											},
										] );
										setFound( [] );
										setFind( '' );
									} }
								>
									{ sprintf(
										/* translators: %s: user name. */
										__( 'Add %s', 'social-dispatch' ),
										user.name
									) }
								</Button>
							) ) }
						</div>
						<p>
							<Button
								variant="secondary"
								isDestructive
								disabled={ busy }
								onClick={ () => {
									if ( ! armed ) {
										setArmed( true );
										return;
									}
									request( () =>
										send(
											`/accounts/${ account.id }/disconnect`
										)
									);
								} }
							>
								{ armed
									? __(
											'Confirm: disconnect and wipe its credentials',
											'social-dispatch'
										)
									: __( 'Disconnect', 'social-dispatch' ) }
							</Button>
						</p>
					</>
				) }
				{ ! active && (
					<>
						<p className="socdis-muted">
							{ account.status === 'needs_reconnect'
								? __(
										'The platform rejected this account’s credentials, so nothing can be sent to it. Reconnect it to carry on; its posts and grants are kept.',
										'social-dispatch'
									)
								: __(
										'This account is disconnected. Its posts stay visible, and its grants are kept but ignored.',
										'social-dispatch'
									) }
						</p>
						{ account.platform !== 'mock' && (
							<p>
								<Button
									variant="secondary"
									onClick={ () => onReconnect( account ) }
								>
									{ __( 'Reconnect', 'social-dispatch' ) }
								</Button>
							</p>
						) }
					</>
				) }
			</CardBody>
		</Card>
	);
}

/**
 * Shows the matrix for every account.
 *
 * @return {Element} The screen.
 */
export function Permissions() {
	const [ matrix, setMatrix ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ mockLabel, setMockLabel ] = useState( '' );
	const [ reconnect, setReconnect ] = useState( null );

	/**
	 * Loads the matrix.
	 *
	 * @return {Promise<void>} Settles when it has loaded.
	 */
	const load = async () => {
		try {
			setMatrix( await get( '/grants' ) );
		} catch ( e ) {
			setError(
				errorMessage(
					e,
					__(
						'The permissions could not be loaded.',
						'social-dispatch'
					)
				)
			);
		}
	};

	useEffect( () => {
		load();
	}, [] );

	/**
	 * Runs a change, then reloads the matrix so the screen shows what is stored.
	 *
	 * @param {() => Promise<Object>} change Returns the request's promise.
	 * @return {Promise<void>} Settles when the reload has finished.
	 */
	const request = async ( change ) => {
		setBusy( true );
		setError( '' );
		try {
			await change();
		} catch ( e ) {
			setError(
				errorMessage(
					e,
					__( 'That did not work. Try again.', 'social-dispatch' )
				)
			);
		}
		await load();
		setBusy( false );
	};

	return (
		<div className="socdis-permissions">
			{ error && (
				<Notice status="error" onRemove={ () => setError( '' ) }>
					{ error }
				</Notice>
			) }
			{ matrix === null && ! error && <Spinner /> }
			{ matrix !== null && matrix.accounts.length === 0 && (
				<p className="socdis-muted">
					{ __(
						'No accounts are connected yet. Connect one below.',
						'social-dispatch'
					) }
				</p>
			) }
			{ matrix !== null &&
				matrix.accounts.map( ( account ) => (
					<AccountCard
						key={ `${ account.id }:${ account.label }:${ account.status }` }
						account={ account }
						matrix={ matrix }
						request={ request }
						busy={ busy }
						onReconnect={ setReconnect }
					/>
				) ) }
			{ matrix !== null && (
				<ConnectAccount
					reconnect={ reconnect }
					onDone={ () => {
						setReconnect( null );
						load();
					} }
				/>
			) }
			{ boot().mockEnabled && (
				<p className="socdis-muted">
					{ __(
						'A mock account is a stand-in for trying out permissions, approvals and the queue. It is not connected to Facebook, Instagram, Threads, Bluesky, Discord or any other network, and nothing shared to it leaves this site. Type any name you will recognise it by, such as "Test page". The name is only a label: it is not a handle, so it needs no @ and does not have to match a real account. You can add as many as you like.',
						'social-dispatch'
					) }
				</p>
			) }
			{ boot().mockEnabled && (
				<div className="socdis-row">
					<TextControl
						__next40pxDefaultSize
						__nextHasNoMarginBottom
						label={ __(
							'New mock account (for testing)',
							'social-dispatch'
						) }
						placeholder={ __( 'Test page', 'social-dispatch' ) }
						value={ mockLabel }
						onChange={ setMockLabel }
					/>
					<Button
						variant="secondary"
						disabled={ busy || mockLabel.trim() === '' }
						onClick={ () =>
							request( async () => {
								await send( '/accounts/mock', {
									label: mockLabel,
								} );
								setMockLabel( '' );
							} )
						}
					>
						{ __( 'Add mock account', 'social-dispatch' ) }
					</Button>
				</div>
			) }
		</div>
	);
}
