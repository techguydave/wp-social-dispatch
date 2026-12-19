/**
 * The Settings screen: the general settings, then the accounts with their
 * permissions matrix (who may do what on each account), then one Save bar.
 *
 * Only users with `socdis_manage_settings` reach this screen, and the server
 * checks that again on every request (docs/ARCHITECTURE.md, sections 4.2 and
 * 9). Grants go to roles and to single users; a user's rights are the union of
 * both.
 *
 * Nothing typed or ticked here is stored until "Save changes": general
 * settings, labels, the different-approver setting and grants are held on the
 * screen, sent when it is pressed, and the browser asks before unsaved changes
 * are left behind.
 * Connecting, reconnecting, checking and disconnecting an account are actions,
 * not edits, and happen at once.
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
	ComboboxControl,
	Spinner,
	TextControl,
	ToggleControl,
} from '@wordpress/components';
import { useCallback, useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { addQueryArgs } from '@wordpress/url';

/**
 * Internal dependencies
 */
import { errorMessage, get, platformFacts, send } from '../api';
import { grantLabel } from '../labels';
import { AccountHealth } from './AccountHealth';
import { AccountPlace } from './AccountPlace';
import { Confirm } from './Confirm';
import { ConnectAccount } from './ConnectAccount';
import { useFeedback } from './Feedback';
import {
	GeneralSettings,
	pendingSettings,
	rotatedText,
} from './GeneralSettings';
import { PlatformIcon } from './PlatformIcon';

/**
 * Builds the key one grant is held under among the unsaved changes.
 *
 * @param {number} accountId The account.
 * @param {Object} row       The matrix row, with `type` and `principal`.
 * @param {string} action    The action.
 * @return {string} The key.
 */
export function grantKey( accountId, row, action ) {
	return [ accountId, row.type, row.principal, action ].join( '|' );
}

/**
 * Explains each right in a sentence (docs/ARCHITECTURE.md, section 4).
 *
 * @return {Array<{action: string, text: string}>} The rights, in matrix order.
 */
export function rightsExplained() {
	return [
		{
			action: 'view',
			text: __(
				'See the account and its posts once they are submitted, on every screen, and change nothing. Every other right includes it.',
				'social-dispatch'
			),
		},
		{
			action: 'create',
			text: __(
				'Write a post for the account and submit it for approval. Also needs the right to edit the WordPress post.',
				'social-dispatch'
			),
		},
		{
			action: 'send',
			text: __(
				'Send or schedule a post without anyone else approving it.',
				'social-dispatch'
			),
		},
		{
			action: 'approve',
			text: __(
				'Approve or reject posts that others submitted, and edit them while they wait.',
				'social-dispatch'
			),
		},
		{
			action: 'manage',
			text: __(
				'Reschedule, unschedule and retry posts, and edit a live post where the platform allows it.',
				'social-dispatch'
			),
		},
		{
			action: 'delete',
			text: __(
				'Remove a live post from the platform.',
				'social-dispatch'
			),
		},
	];
}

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
 * Finds users by name, login or email and adds the chosen one to a matrix.
 *
 * @param {Object}                 props         Component props.
 * @param {Object}                 props.account The account whose matrix gets the user.
 * @param {(user: Object) => void} props.onAdd   Called with `{ principal, name }`.
 * @return {Element} The search field.
 */
export function UserSearch( { account, onAdd } ) {
	const [ found, setFound ] = useState( [] );

	/**
	 * Looks users up through WordPress's own users route.
	 *
	 * @param {string} term What was typed.
	 * @return {Promise<void>} Settles when the search has finished.
	 */
	const search = async ( term ) => {
		if ( term.trim().length < 2 ) {
			setFound( [] );
			return;
		}
		try {
			setFound(
				await apiFetch( {
					path: addQueryArgs( '/wp/v2/users', {
						search: term,
						per_page: 10,
						context: 'edit',
					} ),
				} )
			);
		} catch {
			setFound( [] );
		}
	};

	return (
		<div className="socdis-user-search">
			<ComboboxControl
				__next40pxDefaultSize
				__nextHasNoMarginBottom
				label={ sprintf(
					/* translators: %s: account label. */
					__( 'Add a person to %s', 'social-dispatch' ),
					account.label
				) }
				help={ __(
					'Type a name, login or email address, then choose the person. They get a row of their own in the table above.',
					'social-dispatch'
				) }
				value={ null }
				options={ found.map( ( user ) => ( {
					value: String( user.id ),
					label: user.email
						? `${ user.name } (${ user.email })`
						: user.name,
				} ) ) }
				onFilterValueChange={ search }
				onChange={ ( value ) => {
					const user = found.find(
						( one ) => String( one.id ) === value
					);
					if ( user ) {
						onAdd( {
							principal: String( user.id ),
							name: user.name,
						} );
						setFound( [] );
					}
				} }
			/>
		</div>
	);
}

/**
 * Shows one account: its settings and its grants.
 *
 * @param {Object}                                           props             Component props.
 * @param {Object}                                           props.account     The account.
 * @param {Object}                                           props.matrix      The API's matrix data.
 * @param {Object}                                           props.draft       The unsaved changes: `labels`, `approver` and `grants`.
 * @param {(change: Object) => void}                         props.onDraft     Called with the part of the unsaved changes that is replaced.
 * @param {(change: () => Promise<Object>) => Promise<void>} props.request     Runs an immediate action and reloads.
 * @param {boolean}                                          props.busy        Whether a request is running.
 * @param {(account: Object) => void}                        props.onReconnect Opens the reconnect form for the account.
 * @return {Element} The card.
 */
export function AccountCard( {
	account,
	matrix,
	draft,
	onDraft,
	request,
	busy,
	onReconnect,
} ) {
	// Cards start folded, so a site with many accounts opens on a list of them.
	const [ open, setOpen ] = useState( false );
	const [ extra, setExtra ] = useState( [] );
	const [ asking, setAsking ] = useState( false );
	const active = account.status === 'active';
	const label = draft.labels[ account.id ] ?? account.label;
	const approver =
		draft.approver[ account.id ] ?? account.require_different_approver;
	const bodyId = `socdis-account-${ account.id }`;

	/**
	 * Tells whether a role or user holds an action on this account in what is stored.
	 *
	 * @param {Object} row    The matrix row.
	 * @param {string} action The action.
	 * @return {boolean} True when the grant is stored.
	 */
	const stored = ( row, action ) =>
		matrix.grants.some(
			( grant ) =>
				grant.account_id === account.id &&
				grant.principal_type === row.type &&
				grant.principal === row.principal &&
				grant.action === action
		);

	/**
	 * Ticks or clears a grant among the unsaved changes.
	 *
	 * @param {Object}  row    The matrix row.
	 * @param {string}  action The action.
	 * @param {boolean} on     Whether the grant should exist.
	 * @return {void}
	 */
	const toggle = ( row, action, on ) => {
		const key = grantKey( account.id, row, action );
		const grants = { ...draft.grants };
		// Back to what is stored is not a change.
		if ( on === stored( row, action ) ) {
			delete grants[ key ];
		} else {
			grants[ key ] = {
				account_id: account.id,
				principal_type: row.type,
				principal: row.principal,
				action,
				granted: on,
			};
		}
		onDraft( { grants } );
	};

	/**
	 * Holds or drops one account setting among the unsaved changes.
	 *
	 * @param {string}         field "labels" or "approver".
	 * @param {string|boolean} value The value the user chose.
	 * @param {string|boolean} saved The value that is stored.
	 * @return {void}
	 */
	const setting = ( field, value, saved ) => {
		const values = { ...draft[ field ] };
		if ( value === saved ) {
			delete values[ account.id ];
		} else {
			values[ account.id ] = value;
		}
		onDraft( { [ field ]: values } );
	};

	const unsaved =
		account.id in draft.labels ||
		account.id in draft.approver ||
		Object.values( draft.grants ).some(
			( change ) => change.account_id === account.id
		);
	let status = '';
	if ( account.status === 'disconnected' ) {
		status = __( 'Disconnected', 'social-dispatch' );
	} else if ( account.status === 'needs_reconnect' ) {
		status = __( 'Needs reconnecting', 'social-dispatch' );
	}

	return (
		<Card className="socdis-account">
			<CardHeader>
				<h3 className="socdis-account__title">
					{ /* The button fills the header, so a click anywhere on it folds or unfolds the card. */ }
					<button
						type="button"
						className="socdis-account__toggle"
						aria-expanded={ open }
						aria-controls={ bodyId }
						onClick={ () => setOpen( ! open ) }
					>
						<span
							className={ `dashicons dashicons-arrow-${
								open ? 'down' : 'right'
							}-alt2` }
							aria-hidden="true"
						/>
						<PlatformIcon
							platform={ account.platform }
							decorative
						/>
						<span>{ account.label }</span>
						<span className="socdis-muted socdis-account__facts">
							{ platformFacts( account.platform ).name }
							{ status && (
								<>
									{ ' · ' }
									<strong>{ status }</strong>
								</>
							) }
							{ unsaved &&
								` · ${ __(
									'Unsaved changes',
									'social-dispatch'
								) }` }
						</span>
					</button>
				</h3>
			</CardHeader>
			<CardBody id={ bodyId } hidden={ ! open }>
				{ account.status !== 'disconnected' && (
					<AccountHealth
						account={ account }
						request={ request }
						busy={ busy }
					/>
				) }
				{ active && (
					<>
						<AccountPlace
							account={ account }
							request={ request }
							busy={ busy }
						/>
						<div className="socdis-row">
							<TextControl
								__next40pxDefaultSize
								__nextHasNoMarginBottom
								label={ __( 'Label', 'social-dispatch' ) }
								help={
									label.trim() === ''
										? __(
												'A label is needed.',
												'social-dispatch'
											)
										: undefined
								}
								value={ label }
								onChange={ ( value ) =>
									setting( 'labels', value, account.label )
								}
							/>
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
							checked={ approver }
							onChange={ ( on ) =>
								setting(
									'approver',
									on,
									account.require_different_approver
								)
							}
						/>
						<div className="socdis-scroll">
							<table className="wp-list-table widefat striped socdis-table socdis-matrix">
								<caption className="screen-reader-text">
									{ sprintf(
										/* translators: %s: account label. */
										__(
											'Who may do what on %s',
											'social-dispatch'
										),
										account.label
									) }
								</caption>
								<thead>
									<tr>
										<th scope="col">
											{ __(
												'Role or person',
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
															'person',
															'social-dispatch'
														) })` }
													</span>
												) }
											</th>
											{ matrix.actions.map(
												( action ) => {
													const key = grantKey(
														account.id,
														row,
														action
													);
													return (
														<td
															key={ action }
															className={
																key in
																draft.grants
																	? 'socdis-matrix__changed'
																	: undefined
															}
														>
															<CheckboxControl
																__nextHasNoMarginBottom
																aria-label={ sprintf(
																	/* translators: 1: action such as "Approve", 2: role or user name, 3: account label. */
																	__(
																		'%1$s for %2$s on %3$s',
																		'social-dispatch'
																	),
																	grantLabel(
																		action
																	),
																	row.name,
																	account.label
																) }
																checked={
																	key in
																	draft.grants
																		? draft
																				.grants[
																				key
																			]
																				.granted
																		: stored(
																				row,
																				action
																			)
																}
																onChange={ (
																	on
																) =>
																	toggle(
																		row,
																		action,
																		on
																	)
																}
															/>
														</td>
													);
												}
											) }
										</tr>
									) ) }
								</tbody>
							</table>
						</div>
						<UserSearch
							account={ account }
							onAdd={ ( user ) =>
								setExtra( ( current ) => [ ...current, user ] )
							}
						/>
						<p>
							<Button
								variant="secondary"
								isDestructive
								disabled={ busy }
								onClick={ () => setAsking( true ) }
							>
								{ __( 'Disconnect', 'social-dispatch' ) }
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
			{ asking && (
				<Confirm
					title={ sprintf(
						/* translators: %s: account label. */
						__( 'Disconnect %s?', 'social-dispatch' ),
						account.label
					) }
					confirmLabel={ __( 'Disconnect', 'social-dispatch' ) }
					isDestructive
					onConfirm={ () => {
						setAsking( false );
						request(
							() =>
								send( `/accounts/${ account.id }/disconnect` ),
							sprintf(
								/* translators: %s: account label. */
								__( 'Disconnected %s.', 'social-dispatch' ),
								account.label
							)
						);
					} }
					onCancel={ () => setAsking( false ) }
				>
					<p>
						{ __(
							'Its stored credentials are wiped and nothing more is sent to it. Its posts stay visible, and its grants are kept for when it is reconnected. Posts that are already live stay on the platform.',
							'social-dispatch'
						) }
					</p>
				</Confirm>
			) }
		</Card>
	);
}

/**
 * Shows the Settings screen: general settings, the accounts and one Save bar.
 *
 * @return {Element} The screen.
 */
export function Permissions() {
	const empty = { labels: {}, approver: {}, grants: {} };
	const [ matrix, setMatrix ] = useState( null );
	const [ draft, setDraft ] = useState( empty );
	const [ settings, setSettings ] = useState( null );
	const [ settingsDraft, setSettingsDraft ] = useState( {} );
	const [ busy, setBusy ] = useState( false );
	const [ reconnect, setReconnect ] = useState( null );
	// The connect form stays out of the way until it is asked for; reconnecting an account opens it.
	const [ connectOpen, setConnectOpen ] = useState( false );
	const { element: notice, notify, clear } = useFeedback();

	const load = useCallback( async () => {
		try {
			setMatrix( await get( '/grants' ) );
		} catch ( e ) {
			notify(
				'error',
				errorMessage(
					e,
					__(
						'The permissions could not be loaded.',
						'social-dispatch'
					)
				)
			);
		}
	}, [ notify ] );

	useEffect( () => {
		load();
	}, [ load ] );

	useEffect( () => {
		get( '/settings' )
			.then( ( loaded ) => {
				setSettings( loaded );
				setSettingsDraft( loaded.settings );
			} )
			.catch( ( e ) =>
				notify(
					'error',
					errorMessage(
						e,
						__(
							'The settings could not be loaded.',
							'social-dispatch'
						)
					)
				)
			);
	}, [ notify ] );

	const pending =
		settings === null
			? { changed: {}, valid: true }
			: pendingSettings( settings, settingsDraft );
	const settingChanges = Object.keys( pending.changed ).length;
	const accountChanges =
		Object.keys( draft.labels ).length +
		Object.keys( draft.approver ).length +
		Object.keys( draft.grants ).length;
	const changes = settingChanges + accountChanges;
	const invalid =
		! pending.valid ||
		Object.values( draft.labels ).some( ( label ) => label.trim() === '' );

	useEffect( () => {
		if ( changes === 0 ) {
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
	}, [ changes ] );

	/**
	 * Runs an immediate action, then reloads the matrix so the screen shows what is stored.
	 *
	 * Unsaved changes stay as they are: an action on one account does not
	 * touch what was ticked or typed.
	 *
	 * @param {() => Promise<Object>} change  Returns the request's promise.
	 * @param {string}                success The sentence to show when it worked; empty for none.
	 * @return {Promise<void>} Settles when the reload has finished.
	 */
	const request = async ( change, success = '' ) => {
		setBusy( true );
		clear();
		try {
			await change();
			if ( success ) {
				notify( 'success', success );
			}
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
	 * Re-encrypts stored secrets with the current key, at once.
	 *
	 * Unsaved settings on the screen stay as they are.
	 *
	 * @return {Promise<void>} Settles when the request has finished.
	 */
	const rotate = async () => {
		setBusy( true );
		clear();
		try {
			const result = await send( '/tools/rotate-key', {} );
			setSettings( result );
			notify(
				result.failed ? 'warning' : 'success',
				rotatedText( result )
			);
		} catch ( e ) {
			notify(
				'error',
				errorMessage(
					e,
					__(
						'Re-encrypting did not work. Try again.',
						'social-dispatch'
					)
				)
			);
		}
		setBusy( false );
	};

	/**
	 * Stores the general settings that changed.
	 *
	 * @return {Promise<?string>} Null when stored, or the reason it was not.
	 */
	const saveSettings = async () => {
		try {
			const result = await send( '/settings', pending.changed );
			setSettings( result );
			setSettingsDraft( result.settings );
			return null;
		} catch ( e ) {
			return errorMessage(
				e,
				__(
					'The general settings could not be saved.',
					'social-dispatch'
				)
			);
		}
	};

	/**
	 * Stores every account change in one request.
	 *
	 * @return {Promise<{error: ?string, failed: number}>} The reason nothing was stored, if so, and how many changes no longer applied.
	 */
	const saveAccounts = async () => {
		const ids = [
			...new Set( [
				...Object.keys( draft.labels ),
				...Object.keys( draft.approver ),
			] ),
		];
		try {
			const result = await send( '/grants/batch', {
				grants: Object.values( draft.grants ),
				accounts: ids.map( ( id ) => ( {
					id: Number( id ),
					...( id in draft.labels
						? { label: draft.labels[ id ].trim() }
						: {} ),
					...( id in draft.approver
						? { require_different_approver: draft.approver[ id ] }
						: {} ),
				} ) ),
			} );
			setMatrix( result );
			setDraft( empty );
			return { error: null, failed: result.failed || 0 };
		} catch ( e ) {
			return {
				error: errorMessage(
					e,
					__(
						'The account changes could not be saved.',
						'social-dispatch'
					)
				),
				failed: 0,
			};
		}
	};

	/**
	 * Stores every unsaved change: the general settings, then the accounts.
	 *
	 * Each part is kept on the screen until it is stored, so a part that
	 * failed can be saved again without typing it twice.
	 *
	 * @return {Promise<void>} Settles when the save has finished.
	 */
	const save = async () => {
		setBusy( true );
		clear();
		const errors = [];
		let saved = 0;
		let failed = 0;
		if ( settingChanges > 0 ) {
			const error = await saveSettings();
			if ( error ) {
				errors.push( error );
			} else {
				saved++;
			}
		}
		if ( accountChanges > 0 ) {
			const result = await saveAccounts();
			if ( result.error ) {
				errors.push( result.error );
			} else {
				saved++;
				failed = result.failed;
			}
		}
		if ( errors.length > 0 ) {
			notify(
				'error',
				[
					...errors,
					saved > 0
						? __(
								'Everything else was saved. Try again for what is still unsaved.',
								'social-dispatch'
							)
						: __( 'Try again.', 'social-dispatch' ),
				].join( ' ' )
			);
		} else if ( failed > 0 ) {
			notify(
				'warning',
				sprintf(
					/* translators: %d: number of changes. */
					_n(
						'Saved, except %d change that no longer applies. The screen shows what is stored.',
						'Saved, except %d changes that no longer apply. The screen shows what is stored.',
						failed,
						'social-dispatch'
					),
					failed
				)
			);
		} else {
			notify( 'success', __( 'Changes saved.', 'social-dispatch' ) );
		}
		setBusy( false );
	};

	/**
	 * Drops every unsaved change on the screen.
	 *
	 * @return {void}
	 */
	const discard = () => {
		setDraft( empty );
		setSettingsDraft( settings ? settings.settings : {} );
		notify( 'info', __( 'Unsaved changes discarded.', 'social-dispatch' ) );
	};

	return (
		<div className="socdis-permissions">
			{ notice }
			{ settings === null ? (
				<Spinner />
			) : (
				<GeneralSettings
					data={ settings }
					draft={ settingsDraft }
					busy={ busy }
					onChange={ ( name, value ) =>
						setSettingsDraft( ( current ) => ( {
							...current,
							[ name ]: value,
						} ) )
					}
					onRotate={ rotate }
				/>
			) }
			<section
				className="socdis-accounts"
				aria-labelledby="socdis-accounts-title"
			>
				<h2 id="socdis-accounts-title">
					{ __( 'Accounts', 'social-dispatch' ) }
				</h2>
				{ matrix === null && <Spinner /> }
				{ matrix !== null && matrix.accounts.length === 0 && (
					<div className="socdis-empty">
						<p>
							<strong>
								{ __(
									'No accounts are connected yet.',
									'social-dispatch'
								) }
							</strong>
						</p>
						<p>
							{ __(
								'Use “Connect an account” below. Then decide here who may write, approve and send posts for it.',
								'social-dispatch'
							) }
						</p>
					</div>
				) }
				{ matrix !== null && matrix.accounts.length > 0 && (
					<details className="socdis-legend">
						<summary>
							{ __( 'What the rights mean', 'social-dispatch' ) }
						</summary>
						<dl>
							{ rightsExplained().map( ( right ) => (
								<div key={ right.action }>
									<dt>{ grantLabel( right.action ) }</dt>
									<dd>{ right.text }</dd>
								</div>
							) ) }
						</dl>
						<p className="socdis-muted">
							{ __(
								'A person’s rights on an account are those of their role plus those given to them by name. Nothing changes until you save.',
								'social-dispatch'
							) }
						</p>
					</details>
				) }
				{ matrix !== null &&
					matrix.accounts.map( ( account ) => (
						<AccountCard
							key={ `${ account.id }:${ account.status }` }
							account={ account }
							matrix={ matrix }
							draft={ draft }
							onDraft={ ( change ) =>
								setDraft( ( current ) => ( {
									...current,
									...change,
								} ) )
							}
							request={ request }
							busy={ busy }
							onReconnect={ setReconnect }
						/>
					) ) }
				{ matrix !== null && ! reconnect && (
					<p className="socdis-connect-toggle">
						<Button
							variant="secondary"
							aria-expanded={ connectOpen }
							onClick={ () => setConnectOpen( ! connectOpen ) }
						>
							{ __( 'Connect an account', 'social-dispatch' ) }
						</Button>
					</p>
				) }
				{ matrix !== null && ( connectOpen || reconnect ) && (
					<ConnectAccount
						reconnect={ reconnect }
						onDone={ () => {
							setReconnect( null );
							load();
						} }
					/>
				) }
			</section>
			{ ( matrix !== null || settings !== null ) && (
				<div className="socdis-savebar socdis-savebar--sticky">
					<Button
						variant="primary"
						disabled={ busy || changes === 0 || invalid }
						onClick={ save }
					>
						{ __( 'Save changes', 'social-dispatch' ) }
					</Button>
					<Button
						variant="tertiary"
						disabled={ busy || changes === 0 }
						onClick={ discard }
					>
						{ __( 'Discard changes', 'social-dispatch' ) }
					</Button>
					<span className="socdis-muted" aria-live="polite">
						{ changes > 0 &&
							sprintf(
								/* translators: %d: number of changes. */
								_n(
									'%d unsaved change.',
									'%d unsaved changes.',
									changes,
									'social-dispatch'
								),
								changes
							) }
					</span>
				</div>
			) }
		</div>
	);
}
