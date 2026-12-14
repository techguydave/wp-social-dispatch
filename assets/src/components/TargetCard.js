/**
 * One target of an item: its account, state, content and the actions the
 * current user may take.
 *
 * The API decides what is shown. A target the user may not view arrives with
 * only its account label, platform and state (docs/ARCHITECTURE.md, section
 * 4.4), and the list of actions comes from the server's permission checks.
 */

/**
 * WordPress dependencies
 */
import {
	Button,
	Card,
	CardBody,
	CardHeader,
	Notice,
	TextControl,
	TextareaControl,
} from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { errorMessage, send } from '../api';
import { actionLabel, formatTime, stateLabel, toUtc } from '../labels';

/**
 * Opens the Media Library and resolves with the chosen attachment IDs.
 *
 * Media comes only from the Media Library, by attachment ID (threat 16).
 *
 * @return {Promise<number[]>} The chosen IDs; empty when the library is not available or nothing was chosen.
 */
export function pickMedia() {
	return new Promise( ( resolve ) => {
		if ( ! window.wp || ! window.wp.media ) {
			resolve( [] );
			return;
		}
		const frame = window.wp.media( {
			title: __( 'Choose media', 'social-dispatch' ),
			multiple: true,
			library: { type: [ 'image', 'video' ] },
		} );
		frame.on( 'select', () =>
			resolve(
				frame
					.state()
					.get( 'selection' )
					.map( ( attachment ) => attachment.id )
			)
		);
		frame.open();
	} );
}

/**
 * Shows a target and lets the user edit and move it.
 *
 * @param {Object}     props          Component props.
 * @param {Object}     props.target   The target, as the API returned it.
 * @param {() => void} props.onChange Called after any successful change, so the parent reloads.
 * @return {Element} The card.
 */
export function TargetCard( { target, onChange } ) {
	const [ text, setText ] = useState( target.content?.text ?? '' );
	const [ link, setLink ] = useState( target.content?.link ?? '' );
	const [ media, setMedia ] = useState( target.content?.media ?? [] );
	const [ when, setWhen ] = useState( '' );
	const [ comment, setComment ] = useState( '' );
	const [ armed, setArmed ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );

	const header = (
		<CardHeader>
			<strong>{ target.account_label }</strong>
			<span className={ `socdis-state socdis-state--${ target.state }` }>
				{ stateLabel( target.state ) }
			</span>
		</CardHeader>
	);

	if ( target.partial ) {
		return (
			<Card className="socdis-target" size="small">
				{ header }
				<CardBody>
					<p className="socdis-muted">
						{ __(
							'You can see that this account is included, but not its content.',
							'social-dispatch'
						) }
					</p>
				</CardBody>
			</Card>
		);
	}

	const actions = target.actions || [];
	const canEdit = actions.includes( 'edit_content' );
	// A live post keeps the media it was sent with: no platform lets it be swapped, and the server ignores it.
	const live = target.state === 'sent';

	/**
	 * Runs a request for this target and reports the outcome.
	 *
	 * @param {string} path Path below the target, such as "/approve"; empty for the target itself.
	 * @param {Object} data The request body.
	 * @return {Promise<void>} Settles when the request has finished.
	 */
	const run = async ( path, data ) => {
		setBusy( true );
		setError( '' );
		try {
			await send( `/targets/${ target.id }${ path }`, data );
			setArmed( '' );
			onChange();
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
	 * Starts an action. Reject, delete and delete-and-repost take a second,
	 * explicit step first, because they need a comment or cannot be undone.
	 *
	 * @param {string} action The action name.
	 * @return {void}
	 */
	const act = ( action ) => {
		const twoStep = [ 'reject', 'delete', 'delete_and_repost' ];
		if ( twoStep.includes( action ) && armed !== action ) {
			setArmed( action );
			return;
		}
		const data = {};
		if ( [ 'send', 'reschedule' ].includes( action ) && toUtc( when ) ) {
			data.scheduled_at = toUtc( when );
		}
		if ( action === 'reject' ) {
			data.comment = comment;
		}
		if ( action === 'delete_and_repost' ) {
			data.confirm = true;
		}
		run( `/${ action }`, data );
	};

	/**
	 * Builds the override to save: what was overridden before, plus the fields
	 * the user changed. Untouched fields keep inheriting the item's content.
	 *
	 * @return {Object} The override.
	 */
	const changes = () => {
		const override = { ...( target.override || {} ) };
		if ( text !== ( target.content?.text ?? '' ) ) {
			override.text = text;
		}
		if ( link !== ( target.content?.link ?? '' ) ) {
			override.link = link;
		}
		if (
			JSON.stringify( media ) !==
			JSON.stringify( target.content?.media ?? [] )
		) {
			override.media = media;
		}
		return override;
	};

	const takesTime =
		actions.includes( 'send' ) || actions.includes( 'reschedule' );

	return (
		<Card className="socdis-target" size="small">
			{ header }
			<CardBody>
				{ error && (
					<Notice status="error" isDismissible={ false }>
						{ error }
					</Notice>
				) }
				{ target.rejection_comment && (
					<Notice status="warning" isDismissible={ false }>
						{ sprintf(
							/* translators: %s: the approver's comment. */
							__( 'Rejected: %s', 'social-dispatch' ),
							target.rejection_comment
						) }
					</Notice>
				) }
				{ target.last_error && (
					<Notice status="error" isDismissible={ false }>
						{ target.last_error }
					</Notice>
				) }
				{ canEdit ? (
					<>
						<TextareaControl
							__nextHasNoMarginBottom
							label={ __(
								'Text for this account',
								'social-dispatch'
							) }
							value={ text }
							onChange={ setText }
							rows={ 4 }
						/>
						<TextControl
							__next40pxDefaultSize
							__nextHasNoMarginBottom
							label={ __( 'Link', 'social-dispatch' ) }
							type="url"
							value={ link }
							onChange={ setLink }
						/>
						{ live && (
							<p className="socdis-muted">
								{ __(
									'This post is live. Saving changes its text on the platform; its media stays as it was sent.',
									'social-dispatch'
								) }
							</p>
						) }
						{ ! live && (
							<p className="socdis-row">
								<Button
									variant="secondary"
									onClick={ async () => {
										const chosen = await pickMedia();
										if ( chosen.length ) {
											setMedia( chosen );
										}
									} }
								>
									{ __( 'Choose media', 'social-dispatch' ) }
								</Button>
								{ media.length > 0 && (
									<Button
										variant="tertiary"
										onClick={ () => setMedia( [] ) }
									>
										{ __(
											'Remove media',
											'social-dispatch'
										) }
									</Button>
								) }
								<span className="socdis-muted">
									{ sprintf(
										/* translators: %d: number of attached media files. */
										__(
											'Media files: %d',
											'social-dispatch'
										),
										media.length
									) }
								</span>
							</p>
						) }
						<Button
							variant="secondary"
							disabled={ busy }
							onClick={ () => run( '', { override: changes() } ) }
						>
							{ live
								? __(
										'Save and update the live post',
										'social-dispatch'
									)
								: __( 'Save changes', 'social-dispatch' ) }
						</Button>
					</>
				) : (
					<>
						<p className="socdis-content">
							{ target.content?.text }
						</p>
						{ target.content?.link && (
							<p className="socdis-muted">
								{ target.content.link }
							</p>
						) }
					</>
				) }
				{ live && ! canEdit && target.platform_can_edit === false && (
					<p className="socdis-muted">
						{ __(
							'This platform cannot change a post once it is live. To change it, delete it and send it again.',
							'social-dispatch'
						) }
					</p>
				) }
				<ul className="socdis-facts">
					{ Number.isInteger( target.deletes_left ) &&
						actions.includes( 'delete' ) && (
							<li>
								{ sprintf(
									/* translators: %d: number of deletes. */
									_n(
										'This platform allows %d more delete today.',
										'This platform allows %d more deletes today.',
										target.deletes_left,
										'social-dispatch'
									),
									target.deletes_left
								) }
							</li>
						) }
					{ target.author_name && (
						<li>
							{ sprintf(
								/* translators: %s: author name. */
								__( 'Author: %s', 'social-dispatch' ),
								target.author_name
							) }
						</li>
					) }
					{ target.scheduled_at && (
						<li>
							{ sprintf(
								/* translators: %s: date and time. */
								__( 'Scheduled for %s', 'social-dispatch' ),
								formatTime( target.scheduled_at )
							) }
						</li>
					) }
					{ target.remote_url && (
						<li>
							<a
								href={ target.remote_url }
								target="_blank"
								rel="noreferrer noopener"
							>
								{ __(
									'View the live post',
									'social-dispatch'
								) }
							</a>
						</li>
					) }
				</ul>
				{ takesTime && (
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
				) }
				{ armed === 'reject' && (
					<TextareaControl
						__nextHasNoMarginBottom
						label={ __(
							'Why is it rejected? The author sees this.',
							'social-dispatch'
						) }
						value={ comment }
						onChange={ setComment }
					/>
				) }
				{ ( armed === 'delete' || armed === 'delete_and_repost' ) && (
					<Notice status="warning" isDismissible={ false }>
						{ __(
							'This removes the live post from the platform. Press the button again to confirm.',
							'social-dispatch'
						) }
					</Notice>
				) }
				<p className="socdis-row">
					{ actions
						.filter( ( action ) => action !== 'edit_content' )
						.map( ( action ) => (
							<Button
								key={ action }
								variant={
									[ 'approve', 'send', 'submit' ].includes(
										action
									)
										? 'primary'
										: 'secondary'
								}
								isDestructive={ [
									'reject',
									'delete',
									'delete_and_repost',
								].includes( action ) }
								disabled={ busy }
								onClick={ () => act( action ) }
							>
								{ armed === action
									? sprintf(
											/* translators: %s: the action being confirmed, such as "Reject". */
											__(
												'Confirm: %s',
												'social-dispatch'
											),
											actionLabel( action )
										)
									: actionLabel( action ) }
							</Button>
						) ) }
				</p>
			</CardBody>
		</Card>
	);
}
