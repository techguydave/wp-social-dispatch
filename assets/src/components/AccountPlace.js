/**
 * Where a connected account posts, on the Settings screen: the fixed place it
 * belongs to (a Discord account's server), shown read-only, and where it posts
 * inside it (the channel), which can be changed without reconnecting
 * (docs/ARCHITECTURE.md, section 11).
 *
 * The list of channels is read with the account's stored credentials on the
 * server; nothing secret reaches the browser.
 */

/**
 * WordPress dependencies
 */
import { Button, Notice } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { errorMessage, get, send } from '../api';
import { ConnectField, placeName } from './ConnectAccount';

/**
 * Shows an account's server and channel, and lets a settings manager pick another channel of the same server.
 *
 * @param {Object}                                                            props         Component props.
 * @param {Object}                                                            props.account The account, with `place` as the API returns it.
 * @param {(change: () => Promise<Object>, success: string) => Promise<void>} props.request Runs an immediate action and reloads.
 * @param {boolean}                                                           props.busy    Whether a request is running.
 * @return {?Element} The rows; nothing for an account without a place.
 */
export function AccountPlace( { account, request, busy } ) {
	const [ open, setOpen ] = useState( false );
	const [ list, setList ] = useState( null );
	const [ typing, setTyping ] = useState( false );
	const [ chosen, setChosen ] = useState( '' );
	const [ reading, setReading ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ named, setNamed ] = useState( '' );
	const known = account.place ? account.place.name : '';
	const id = account.id;
	const nameless = !! account.place && ! known;

	// An account connected before the server's name was kept reads it once: the server stores it for the next visit.
	useEffect( () => {
		if ( ! nameless ) {
			return;
		}
		get( `/accounts/${ id }/places` )
			.then( ( found ) => setNamed( found.name || '' ) )
			.catch( () => {} );
	}, [ id, nameless ] );

	if ( ! account.place ) {
		return null;
	}
	const place = { ...account.place, name: known || named };

	/**
	 * Reads the channels the account may move to.
	 *
	 * @return {Promise<void>} Settles when the list has been read.
	 */
	const readList = async () => {
		setReading( true );
		setError( '' );
		try {
			const found = await get( `/accounts/${ account.id }/places` );
			setList( found );
			setNamed( found.name || '' );
			setTyping( false );
		} catch ( e ) {
			setError(
				errorMessage(
					e,
					__( 'The list could not be read.', 'social-dispatch' )
				)
			);
		}
		setReading( false );
	};

	/**
	 * Closes the picker and forgets what was read.
	 *
	 * @return {void}
	 */
	const close = () => {
		setOpen( false );
		setList( null );
		setChosen( '' );
		setError( '' );
	};

	const field = {
		name: 'remote_id',
		label: place.moves,
		choices: { needs: [], button: __( 'List them', 'social-dispatch' ) },
	};

	return (
		<div className="socdis-place">
			<ul className="socdis-facts">
				<li>
					{ sprintf(
						/* translators: 1: what the place is ("Server"), 2: its name and ID. */
						__( '%1$s: %2$s', 'social-dispatch' ),
						place.label,
						placeName( place )
					) }
					<span className="socdis-muted">
						{ ' ' }
						{ __(
							'(stays as it is: connect a new account for another one)',
							'social-dispatch'
						) }
					</span>
				</li>
				<li>
					{ sprintf(
						/* translators: 1: what the account posts in ("Channel"), 2: its name. */
						__( '%1$s: %2$s', 'social-dispatch' ),
						place.moves,
						account.remote_name
					) }{ ' ' }
					{ ! open && (
						<Button
							variant="link"
							disabled={ busy }
							onClick={ () => {
								setOpen( true );
								readList();
							} }
						>
							{ __( 'Change', 'social-dispatch' ) }
						</Button>
					) }
				</li>
			</ul>
			{ open && (
				<div className="socdis-place-picker">
					{ error && (
						<Notice status="error" isDismissible={ false }>
							{ error }
						</Notice>
					) }
					<ConnectField
						field={ field }
						value={ chosen }
						onChange={ ( value ) => setChosen( value ) }
						list={ list }
						typing={ typing }
						onTyping={ setTyping }
						canList
						busy={ busy || reading }
						onList={ readList }
					/>
					<p className="socdis-muted">
						{ __(
							'Posts already live stay where they are. Everything shared from now on goes to the new one; grants and queued posts are kept.',
							'social-dispatch'
						) }
					</p>
					<div className="socdis-row">
						<Button
							variant="secondary"
							disabled={ busy || reading || ! chosen.trim() }
							onClick={ () =>
								request(
									async () => {
										await send(
											`/accounts/${ account.id }/move`,
											{ remote_id: chosen.trim() }
										);
										// Closed only once the move worked, so a refusal leaves the choice on screen.
										close();
									},
									__(
										'Saved where it posts.',
										'social-dispatch'
									)
								)
							}
						>
							{ __( 'Post here instead', 'social-dispatch' ) }
						</Button>
						<Button variant="tertiary" onClick={ close }>
							{ __( 'Cancel', 'social-dispatch' ) }
						</Button>
					</div>
				</div>
			) }
		</div>
	);
}
