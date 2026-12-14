/**
 * An item and its targets: the heart of the social post edit screen and of the
 * block editor sidebar.
 *
 * Shows every account the item is shared to, lets the user add accounts they
 * hold Create on, and "publishes" the item: each draft is sent where the user
 * holds Send and submitted for approval where they hold only Create
 * (docs/ARCHITECTURE.md, Example 3).
 */

/**
 * WordPress dependencies
 */
import {
	Button,
	Notice,
	SelectControl,
	Spinner,
	TextControl,
	TextareaControl,
} from '@wordpress/components';
import { useCallback, useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { errorMessage, get, send } from '../api';
import { toUtc } from '../labels';
import { TargetCard } from './TargetCard';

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
 * Shows an item's text (for social posts), its targets and the publish controls.
 *
 * @param {Object}                  props         Component props.
 * @param {number}                  props.itemId  The WordPress post ID of the item.
 * @param {?(item: Object) => void} props.onSaved Called with the item after each change that was stored.
 * @return {Element} The panel.
 */
export function ItemPanel( { itemId, onSaved = null } ) {
	const [ item, setItem ] = useState( null );
	const [ text, setText ] = useState( '' );
	const [ account, setAccount ] = useState( '' );
	const [ when, setWhen ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ notice, setNotice ] = useState( null );
	const [ reloads, setReloads ] = useState( 0 );

	/**
	 * Stores a freshly loaded item.
	 *
	 * @param {Object} loaded The item, as the API returned it.
	 * @return {void}
	 */
	const accept = useCallback( ( loaded ) => {
		setItem( loaded );
		setText( loaded.text ?? '' );
		setAccount( '' );
		setReloads( ( count ) => count + 1 );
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

	/**
	 * Runs a request for this item and shows its outcome.
	 *
	 * @param {string}                      path    Path below the item; empty for the item itself.
	 * @param {Object}                      data    The request body.
	 * @param {?(result: Object) => string} success Builds the success message from the response; null for none.
	 * @return {Promise<void>} Settles when the request has finished.
	 */
	const run = async ( path, data, success = null ) => {
		setBusy( true );
		setNotice( null );
		try {
			// Text typed but not saved yet would be lost when the item is reloaded, so it is stored first.
			if (
				path !== '' &&
				item.can_edit &&
				text !== ( item.text ?? '' )
			) {
				await send( `/items/${ itemId }`, { text } );
			}
			const result = await send( `/items/${ itemId }${ path }`, data );
			accept( result );
			if ( onSaved ) {
				onSaved( result );
			}
			if ( success ) {
				setNotice( { status: 'success', text: success( result ) } );
			}
		} catch ( e ) {
			setNotice( {
				status: 'error',
				text: errorMessage(
					e,
					__( 'That did not work. Try again.', 'social-dispatch' )
				),
			} );
		}
		setBusy( false );
	};

	if ( item === null ) {
		return <Spinner />;
	}
	if ( item === false ) {
		return (
			<Notice status="warning" isDismissible={ false }>
				{ __(
					'There is nothing here that you are allowed to see.',
					'social-dispatch'
				) }
			</Notice>
		);
	}

	const hasDrafts = item.targets.some(
		( target ) => ! target.partial && target.state === 'draft'
	);

	return (
		<div className="socdis-item">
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
			{ notice && (
				<Notice
					status={ notice.status }
					onRemove={ () => setNotice( null ) }
				>
					{ notice.text }
				</Notice>
			) }
			{ item.is_social_post && item.can_edit && (
				<>
					<TextareaControl
						__nextHasNoMarginBottom
						label={ __( 'Post text', 'social-dispatch' ) }
						help={ __(
							'Every account posts this text unless you change it for that account below.',
							'social-dispatch'
						) }
						value={ text }
						onChange={ setText }
						rows={ 5 }
					/>
					<Button
						variant="secondary"
						disabled={ busy || text === ( item.text ?? '' ) }
						onClick={ () => run( '', { text } ) }
					>
						{ __( 'Save text', 'social-dispatch' ) }
					</Button>
				</>
			) }
			<h3>{ __( 'Accounts', 'social-dispatch' ) }</h3>
			{ item.targets.length === 0 && (
				<p className="socdis-muted">
					{ __(
						'This is not shared to any account yet.',
						'social-dispatch'
					) }
				</p>
			) }
			{ item.targets.map( ( target, index ) => (
				<TargetCard
					key={ `${ target.id ?? `partial-${ index }` }-${ reloads }` }
					target={ target }
					onChange={ load }
				/>
			) ) }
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
								label: option.label,
							} ) ),
						] }
					/>
					<Button
						variant="secondary"
						disabled={ busy || ! account }
						onClick={ () =>
							run( '/targets', {
								account_id: Number( account ),
							} )
						}
					>
						{ __( 'Add', 'social-dispatch' ) }
					</Button>
				</div>
			) }
			{ hasDrafts && (
				<div className="socdis-publish">
					<TextControl
						__next40pxDefaultSize
						__nextHasNoMarginBottom
						label={ __(
							'Send at (site time; leave empty for now)',
							'social-dispatch'
						) }
						type="datetime-local"
						value={ when }
						onChange={ setWhen }
					/>
					<Button
						variant="primary"
						disabled={ busy }
						onClick={ () =>
							run(
								'/publish',
								toUtc( when )
									? { scheduled_at: toUtc( when ) }
									: {},
								publishSummary
							)
						}
					>
						{ __( 'Publish all drafts', 'social-dispatch' ) }
					</Button>
					<p className="socdis-muted">
						{ __(
							'Drafts are sent where you may send, and submitted for approval elsewhere.',
							'social-dispatch'
						) }
					</p>
				</div>
			) }
		</div>
	);
}
