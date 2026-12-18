/**
 * Connects an account: pick a platform, give what it needs, and either the
 * account is connected at once (a form) or the browser goes to the platform
 * to approve access (OAuth) and comes back to this screen.
 *
 * Only users with `socdis_manage_settings` reach this, and the server checks
 * that on every request. Secrets typed here are sent once and never come
 * back: the API returns only whether an app secret is stored
 * (docs/ARCHITECTURE.md, sections 7 and 9).
 */

/**
 * WordPress dependencies
 */
import {
	Button,
	Card,
	CardBody,
	CardHeader,
	ExternalLink,
	Notice,
	SelectControl,
	TextControl,
} from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { errorMessage, get, send } from '../api';
import { PlatformIcon } from './PlatformIcon';

/**
 * Shows a platform's setup steps: the same ones as its section of
 * docs/CONNECTING-ACCOUNTS.md, with a direct link to where its developer app or credential is created.
 *
 * @param {Object} props          Component props.
 * @param {Object} props.platform The platform, as `GET /platforms` lists it.
 * @return {?Element} The steps; nothing when the platform has none.
 */
export function SetupGuide( { platform } ) {
	const setup = platform.setup;
	if ( ! setup || ( ! setup.intro && setup.steps.length === 0 ) ) {
		return null;
	}

	return (
		<div className="socdis-connect-setup">
			<p>{ setup.intro }</p>
			{ setup.link && (
				<p>
					<ExternalLink href={ setup.link.url }>
						{ setup.link.label }
					</ExternalLink>
				</p>
			) }
			{ setup.steps.length > 0 && (
				<ol>
					{ setup.steps.map( ( step ) => (
						<li key={ step }>{ step }</li>
					) ) }
				</ol>
			) }
			{ platform.redirect_uri && (
				<p>
					{ __( 'Redirect address:', 'social-dispatch' ) }{ ' ' }
					<code className="socdis-connect-uri">
						{ platform.redirect_uri }
					</code>
				</p>
			) }
			{ setup.notes.map( ( note ) => (
				<p key={ note } className="socdis-muted">
					{ note }
				</p>
			) ) }
		</div>
	);
}

/**
 * Shows the form that stores a platform app's ID and secret, and the one
 * extra setting some apps have (Instagram's configuration ID).
 *
 * @param {Object}                props          Component props.
 * @param {Object}                props.platform The platform, as `GET /platforms` lists it.
 * @param {boolean}               props.busy     Whether a request is running.
 * @param {(app: Object) => void} props.onSave   Called with `{ app, app_id, app_secret, app_config }`.
 * @return {Element} The form.
 */
export function AppForm( { platform, busy, onSave } ) {
	const [ appId, setAppId ] = useState( platform.app.app_id || '' );
	const [ secret, setSecret ] = useState( '' );
	const extra = platform.app.config;
	const [ config, setConfig ] = useState( extra ? extra.value || '' : '' );

	return (
		<div className="socdis-connect-app">
			<p>
				{ platform.app.configured
					? __(
							'An app ID and secret are stored. Enter every field again to replace them.',
							'social-dispatch'
						)
					: sprintf(
							/* translators: %s: platform name. */
							__(
								'%s needs an app of your own first. Create it as the steps above describe, then enter its ID and secret here. They are stored encrypted.',
								'social-dispatch'
							),
							platform.name
						) }
			</p>
			<div className="socdis-row">
				<TextControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={ __( 'App ID', 'social-dispatch' ) }
					value={ appId }
					onChange={ setAppId }
					autoComplete="off"
				/>
				<TextControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={ __( 'App secret', 'social-dispatch' ) }
					type="password"
					value={ secret }
					onChange={ setSecret }
					autoComplete="new-password"
				/>
				{ extra && (
					<TextControl
						__next40pxDefaultSize
						__nextHasNoMarginBottom
						label={ extra.label }
						help={ extra.help }
						value={ config }
						onChange={ setConfig }
						autoComplete="off"
					/>
				) }
				<Button
					variant="secondary"
					disabled={
						busy ||
						appId.trim() === '' ||
						secret.trim() === '' ||
						( extra && config.trim() === '' )
					}
					onClick={ () =>
						onSave( {
							app: platform.app.key,
							app_id: appId.trim(),
							app_secret: secret.trim(),
							app_config: config.trim(),
						} )
					}
				>
					{ __( 'Save app', 'social-dispatch' ) }
				</Button>
			</div>
		</div>
	);
}

/**
 * Shows one field of the connect form: a text box, or, for a field the
 * platform can list (a Discord server or channel, since 2.4.0), a button that reads the
 * list with what was typed, then a list to pick from. The field can always
 * be typed instead.
 *
 * @param {Object}                                   props          Component props.
 * @param {Object}                                   props.field    The field, as `GET /platforms` lists it.
 * @param {string}                                   props.value    What the field holds.
 * @param {(value: string, picked: boolean) => void} props.onChange Called with the new value, and `true` when it was picked from the list.
 * @param {?Object}                                  props.list     The list read for it: `choices` and `more`; null before one was read.
 * @param {boolean}                                  props.typing   Whether the user chose to type it instead of picking.
 * @param {(on: boolean) => void}                    props.onTyping Called to switch between typing and picking.
 * @param {boolean}                                  props.canList  Whether the fields the list needs are filled in.
 * @param {boolean}                                  props.busy     Whether a request is running.
 * @param {() => void}                               props.onList   Called to read the list.
 * @return {Element} The field.
 */
export function ConnectField( {
	field,
	value,
	onChange,
	list,
	typing,
	onTyping,
	canList,
	busy,
	onList,
} ) {
	const picking = field.choices && list && list.choices.length > 0;
	if ( picking && ! typing ) {
		const groups = [];
		list.choices.forEach( ( choice ) => {
			if ( choice.group && ! groups.includes( choice.group ) ) {
				groups.push( choice.group );
			}
		} );
		/**
		 * Draws one entry of the list.
		 *
		 * @param {Object} choice The entry: `value` and `label`.
		 * @return {Element} The option.
		 */
		const option = ( choice ) => (
			<option key={ choice.value } value={ choice.value }>
				{ choice.label }
			</option>
		);
		return (
			<div className="socdis-connect-choices">
				<SelectControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={ field.label }
					value={ value }
					onChange={ ( chosen ) => onChange( chosen, true ) }
				>
					<option value="">
						{ __( 'Choose from the list', 'social-dispatch' ) }
					</option>
					{ list.choices
						.filter( ( choice ) => ! choice.group )
						.map( option ) }
					{ groups.map( ( group ) => (
						<optgroup key={ group } label={ group }>
							{ list.choices
								.filter( ( choice ) => choice.group === group )
								.map( option ) }
						</optgroup>
					) ) }
				</SelectControl>
				{ list.more && (
					<p className="socdis-muted">
						{ __(
							'Not everything could be listed. If yours is missing, type it instead.',
							'social-dispatch'
						) }
					</p>
				) }
				<div className="socdis-row">
					<Button variant="link" onClick={ () => onTyping( true ) }>
						{ __( 'Type it instead', 'social-dispatch' ) }
					</Button>
					<Button
						variant="link"
						disabled={ busy || ! canList }
						onClick={ onList }
					>
						{ __( 'Read the list again', 'social-dispatch' ) }
					</Button>
				</div>
			</div>
		);
	}

	return (
		<div className="socdis-connect-choices">
			<TextControl
				__next40pxDefaultSize
				__nextHasNoMarginBottom
				label={ field.label }
				help={ field.help }
				type={ field.type === 'password' ? 'password' : 'text' }
				autoComplete={
					field.type === 'password' ? 'new-password' : 'off'
				}
				value={ value }
				onChange={ onChange }
			/>
			{ field.choices && list && list.choices.length === 0 && (
				<Notice status="warning" isDismissible={ false }>
					{ __(
						'Nothing was found that can be chosen. Check what the steps above ask for, then read the list again, or type it instead.',
						'social-dispatch'
					) }
				</Notice>
			) }
			{ field.choices && (
				<div className="socdis-row">
					<Button
						variant="secondary"
						disabled={ busy || ! canList }
						onClick={ picking ? () => onTyping( false ) : onList }
					>
						{ picking
							? __( 'Choose from the list', 'social-dispatch' )
							: field.choices.button }
					</Button>
				</div>
			) }
		</div>
	);
}

/**
 * Names a place for reading: its name and ID, or its ID alone while the name is not known.
 *
 * @param {Object} place The account's place: `id` and `name`.
 * @return {string} The words.
 */
export function placeName( place ) {
	return place.name
		? sprintf(
				/* translators: 1: server name, 2: server ID. */
				__( '%1$s (ID %2$s)', 'social-dispatch' ),
				place.name,
				place.id
			)
		: sprintf(
				/* translators: %s: server ID. */
				__( 'ID %s', 'social-dispatch' ),
				place.id
			);
}

/**
 * Shows the connect card.
 *
 * @param {Object}     props           Component props.
 * @param {?Object}    props.reconnect An existing account to reconnect, or null for a new connection.
 * @param {() => void} props.onDone    Called after accounts were connected, and when a reconnect is cancelled.
 * @return {?Element} The card; nothing when no platform can be connected.
 */
export function ConnectAccount( { reconnect, onDone } ) {
	const [ platforms, setPlatforms ] = useState( null );
	const [ slug, setSlug ] = useState( '' );
	const [ fields, setFields ] = useState( {} );
	const [ lists, setLists ] = useState( {} );
	const [ typing, setTyping ] = useState( {} );
	const [ editApp, setEditApp ] = useState( false );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ done, setDone ] = useState( '' );

	/**
	 * Loads the platforms.
	 *
	 * @return {Promise<void>} Settles when they have loaded.
	 */
	const load = async () => {
		try {
			// The mock platform is listed only where the server turned it on (docs/ARCHITECTURE.md, section 6).
			setPlatforms( await get( '/platforms' ) );
		} catch ( e ) {
			setError(
				errorMessage(
					e,
					__(
						'The platforms could not be loaded.',
						'social-dispatch'
					)
				)
			);
		}
	};

	useEffect( () => {
		load();
	}, [] );

	useEffect( () => {
		if ( reconnect ) {
			setSlug( reconnect.platform );
			// A reconnect keeps the account's fixed place (a Discord account's server), so it is filled in and not offered.
			setFields(
				reconnect.place
					? { [ reconnect.place.setting ]: reconnect.place.id }
					: {}
			);
			setLists( {} );
			setTyping( {} );
			setDone( '' );
		}
	}, [ reconnect ] );

	if ( platforms === null || platforms.length === 0 ) {
		return error ? <Notice status="error">{ error }</Notice> : null;
	}

	const platform =
		platforms.find( ( candidate ) => candidate.slug === slug ) || null;
	const needsApp = platform && platform.app && ! platform.app.configured;
	const fixed =
		reconnect &&
		reconnect.place &&
		platform &&
		platform.fixed === reconnect.place.setting
			? reconnect.place
			: null;

	/**
	 * Runs a request, showing its error if it fails.
	 *
	 * @param {() => Promise<void>} work The request and what follows it.
	 * @return {Promise<void>} Settles when it has finished.
	 */
	const run = async ( work ) => {
		setBusy( true );
		setError( '' );
		setDone( '' );
		try {
			await work();
		} catch ( e ) {
			setError(
				errorMessage(
					e,
					__( 'That did not work. Try again.', 'social-dispatch' )
				)
			);
		}
		setBusy( false );
	};

	/**
	 * Connects from the form, or leaves for the platform's approval screen.
	 *
	 * @return {Promise<void>} Settles when it has finished.
	 */
	const connect = () =>
		run( async () => {
			const result = await send( '/accounts/connect', {
				platform: platform.slug,
				fields,
				account_id: reconnect ? reconnect.id : 0,
			} );
			if ( result.redirect ) {
				window.location.assign( result.redirect );
				return;
			}
			setFields( {} );
			setLists( {} );
			setTyping( {} );
			setDone(
				sprintf(
					/* translators: %s: account name. */
					__( 'Connected %s.', 'social-dispatch' ),
					result.accounts
						.map( ( account ) => account.label )
						.join( ', ' )
				)
			);
			onDone();
		} );

	/**
	 * Reads the list a field can be picked from, with what was typed.
	 *
	 * @param {Object} field  The field, as `GET /platforms` lists it.
	 * @param {Object} values What was typed, when it is newer than what is shown.
	 * @return {Promise<void>} Settles when it has finished.
	 */
	const readList = ( field, values = fields ) =>
		run( async () => {
			const result = await send( '/accounts/connect/choices', {
				platform: platform.slug,
				field: field.name,
				fields: values,
			} );
			setLists( ( shown ) => ( { ...shown, [ field.name ]: result } ) );
			setTyping( ( shown ) => ( { ...shown, [ field.name ]: false } ) );
		} );

	/**
	 * Changes a field, and forgets every list read with its old value and
	 * what was picked from it. A value picked from a list (a Discord server)
	 * reads at once the list that needs it (that server's channels).
	 *
	 * @param {string}  name   The field's name.
	 * @param {string}  value  Its new value.
	 * @param {boolean} picked Whether it was picked from a list.
	 * @return {void}
	 */
	const change = ( name, value, picked ) => {
		const stale = platform.fields.filter(
			( field ) => field.choices && field.choices.needs.includes( name )
		);
		const next = { ...fields, [ name ]: value };
		stale.forEach( ( field ) => {
			if ( lists[ field.name ] ) {
				next[ field.name ] = '';
			}
		} );
		setFields( next );
		if ( stale.length === 0 ) {
			return;
		}
		const kept = { ...lists };
		stale.forEach( ( field ) => delete kept[ field.name ] );
		setLists( kept );
		if ( picked && value ) {
			stale
				.filter( ( field ) =>
					field.choices.needs.every( ( need ) =>
						( next[ need ] || '' ).trim()
					)
				)
				.forEach( ( field ) => readList( field, next ) );
		}
	};

	const missing =
		platform &&
		platform.fields.some(
			( field ) =>
				field.required && ! ( fields[ field.name ] || '' ).trim()
		);

	return (
		<Card className="socdis-connect">
			<CardHeader>
				<strong>
					{ reconnect
						? sprintf(
								/* translators: %s: account label. */
								__( 'Reconnect %s', 'social-dispatch' ),
								reconnect.label
							)
						: __( 'Connect an account', 'social-dispatch' ) }
				</strong>
				{ reconnect && (
					<Button variant="link" onClick={ onDone }>
						{ __( 'Cancel', 'social-dispatch' ) }
					</Button>
				) }
			</CardHeader>
			<CardBody>
				{ error && (
					<Notice status="error" onRemove={ () => setError( '' ) }>
						{ error }
					</Notice>
				) }
				{ done && (
					<Notice status="success" onRemove={ () => setDone( '' ) }>
						{ done }
					</Notice>
				) }
				{ ! reconnect && (
					<SelectControl
						__next40pxDefaultSize
						__nextHasNoMarginBottom
						label={ __( 'Platform', 'social-dispatch' ) }
						value={ slug }
						options={ [
							{
								value: '',
								label: __(
									'Choose a platform',
									'social-dispatch'
								),
							},
							...platforms.map( ( candidate ) => ( {
								value: candidate.slug,
								label: candidate.name,
							} ) ),
						] }
						onChange={ ( value ) => {
							setSlug( value );
							setFields( {} );
							setLists( {} );
							setTyping( {} );
							setEditApp( false );
						} }
					/>
				) }
				{ platform && (
					<p className="socdis-connect-platform">
						<PlatformIcon
							platform={ platform.slug }
							size={ 24 }
							decorative
						/>
						<strong>{ platform.name }</strong>
					</p>
				) }
				{ platform && platform.slug === 'mock' && (
					<p className="socdis-muted">
						{ __(
							'A mock account is a stand-in for trying out permissions, approvals and the queue. It is not connected to Facebook, Instagram, Threads, Bluesky, Discord or any other network, and nothing shared to it leaves this site. Type any name you will recognise it by, such as "Test page". The name is only a label: it is not a handle, so it needs no @ and does not have to match a real account. You can add as many as you like.',
							'social-dispatch'
						) }
					</p>
				) }
				{ platform && <SetupGuide platform={ platform } /> }
				{ platform && platform.app && ( needsApp || editApp ) && (
					<AppForm
						key={ platform.app.key }
						platform={ platform }
						busy={ busy }
						onSave={ ( app ) =>
							run( async () => {
								await send( '/platforms/app', app );
								setEditApp( false );
								await load();
							} )
						}
					/>
				) }
				{ platform && ! needsApp && (
					<>
						{ platform.fields.map( ( field ) =>
							fixed && fixed.setting === field.name ? (
								<p
									key={ field.name }
									className="socdis-connect-fixed"
								>
									{ sprintf(
										/* translators: 1: what the place is ("Server"), 2: its name and ID. */
										__( '%1$s: %2$s', 'social-dispatch' ),
										fixed.label,
										placeName( fixed )
									) }
									<br />
									<span className="socdis-muted">
										{ __(
											'A reconnected account stays where it is. To post somewhere else, connect a new account.',
											'social-dispatch'
										) }
									</span>
								</p>
							) : (
								<ConnectField
									key={ field.name }
									field={ field }
									value={ fields[ field.name ] || '' }
									onChange={ ( value, picked ) =>
										change( field.name, value, picked )
									}
									list={ lists[ field.name ] || null }
									typing={ !! typing[ field.name ] }
									onTyping={ ( on ) =>
										setTyping( {
											...typing,
											[ field.name ]: on,
										} )
									}
									canList={
										!! field.choices &&
										field.choices.needs.every( ( name ) =>
											( fields[ name ] || '' ).trim()
										)
									}
									busy={ busy }
									onList={ () => readList( field ) }
								/>
							)
						) }
						{ platform.auth === 'oauth2' && (
							<p className="socdis-muted">
								{ sprintf(
									/* translators: %s: platform name. */
									__(
										'You will be sent to %s to approve access, and brought back here.',
										'social-dispatch'
									),
									platform.name
								) }
							</p>
						) }
						<div className="socdis-row">
							<Button
								variant="primary"
								disabled={ busy || missing }
								onClick={ connect }
							>
								{ platform.auth === 'oauth2'
									? sprintf(
											/* translators: %s: platform name. */
											__(
												'Continue to %s',
												'social-dispatch'
											),
											platform.name
										)
									: __( 'Connect', 'social-dispatch' ) }
							</Button>
							{ platform.app && ! editApp && (
								<Button
									variant="tertiary"
									onClick={ () => setEditApp( true ) }
								>
									{ __(
										'Change app settings',
										'social-dispatch'
									) }
								</Button>
							) }
						</div>
					</>
				) }
			</CardBody>
		</Card>
	);
}
