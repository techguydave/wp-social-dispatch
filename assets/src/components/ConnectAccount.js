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
 * Shows a platform's setup steps: the same ones as its README section, with a
 * direct link to where its developer app or credential is created.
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
	const [ editApp, setEditApp ] = useState( false );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ done, setDone ] = useState( '' );
	const [ away, setAway ] = useState( '' );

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
		if ( ! away ) {
			return undefined;
		}
		// The login finishes in the other tab, so this one refreshes its accounts when the user comes back to it.
		const back = () => {
			if ( document.visibilityState === 'visible' ) {
				setAway( '' );
				onDone();
			}
		};
		document.addEventListener( 'visibilitychange', back );
		return () => document.removeEventListener( 'visibilitychange', back );
	}, [ away, onDone ] );

	useEffect( () => {
		if ( reconnect ) {
			setSlug( reconnect.platform );
			setFields( {} );
			setDone( '' );
		}
	}, [ reconnect ] );

	if ( platforms === null || platforms.length === 0 ) {
		return error ? <Notice status="error">{ error }</Notice> : null;
	}

	const platform =
		platforms.find( ( candidate ) => candidate.slug === slug ) || null;
	const needsApp = platform && platform.app && ! platform.app.configured;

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
	 * Connects from the form, or opens the platform's approval screen in a new tab.
	 *
	 * @return {Promise<void>} Settles when it has finished.
	 */
	const connect = () => {
		// Browsers only allow a new tab during the click itself, so it is opened empty now and pointed at the platform once the address is known.
		const tab =
			platform.auth === 'oauth2' ? window.open( '', '_blank' ) : null;
		return run( async () => {
			let result;
			try {
				result = await send( '/accounts/connect', {
					platform: platform.slug,
					fields,
					account_id: reconnect ? reconnect.id : 0,
				} );
			} catch ( e ) {
				if ( tab ) {
					tab.close();
				}
				throw e;
			}
			if ( result.redirect ) {
				if ( ! tab ) {
					// The browser blocked the new tab; the login still works in this one.
					window.location.assign( result.redirect );
					return;
				}
				// The platform's page must not be able to reach back into this one.
				tab.opener = null;
				tab.location.replace( result.redirect );
				setAway( platform.name );
				return;
			}
			if ( tab ) {
				tab.close();
			}
			setFields( {} );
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
				{ away && (
					<Notice status="info" isDismissible={ false }>
						{ sprintf(
							/* translators: %s: platform name. */
							__(
								'%s opened in a new tab. Approve access there; the result is shown in that tab, and this page updates when you come back to it.',
								'social-dispatch'
							),
							away
						) }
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
						{ platform.fields.map( ( field ) => (
							<TextControl
								__next40pxDefaultSize
								key={ field.name }
								label={ field.label }
								help={ field.help }
								type={
									field.type === 'password'
										? 'password'
										: 'text'
								}
								autoComplete={
									field.type === 'password'
										? 'new-password'
										: 'off'
								}
								value={ fields[ field.name ] || '' }
								onChange={ ( value ) =>
									setFields( {
										...fields,
										[ field.name ]: value,
									} )
								}
							/>
						) ) }
						{ platform.auth === 'oauth2' && (
							<p className="socdis-muted">
								{ sprintf(
									/* translators: %s: platform name. */
									__(
										'%s opens in a new tab for you to approve access, and brings you back to this screen there.',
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
