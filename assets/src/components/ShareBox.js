/**
 * The "Social Dispatch" box of the classic edit screen.
 *
 * The block editor has the plugin's sidebar. Posts edited without it, as the
 * events of most events plugins are, get this box instead: it lists where the
 * post is shared and opens the item panel in a dialog over the edit screen,
 * so sharing never leads away from the post being edited.
 *
 * @since 2.0.0
 */

/**
 * WordPress dependencies
 */
import { Button, Modal, Snackbar } from '@wordpress/components';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { stateLabel } from '../labels';
import {
	firstSight,
	wordingAction,
	wordingMessage,
	wordingToReview,
} from '../wording';
import { ItemPanel, useItemTargets } from './ItemPanel';
import { AccountName } from './PlatformIcon';

/**
 * How often the box asks again while a platform is still being brought up to date, in milliseconds.
 */
const POLL_EVERY = 15000;

/**
 * How many times it asks before leaving the rest to the next page load.
 */
const POLL_LIMIT = 20;

/**
 * States in which a job is still at work on a target.
 */
const WORKING = [ 'sending', 'syncing_edit', 'deleting' ];

/**
 * Tells whether an event on its platform is behind the event in WordPress.
 *
 * @param {Object} target A target of the post.
 * @return {boolean} True when it is live and differs from what WordPress now holds.
 */
export function isBehind( target ) {
	return (
		target.state === 'sent' &&
		!! target.event &&
		!! target.event.out_of_date
	);
}

/**
 * Says why a platform does not show the event's latest changes yet.
 *
 * @param {Object} event The target's event summary, as the API gives it.
 * @return {string} One sentence: the update is on its way by itself, waits for approval, was rejected (since 2.1.0), or is simply not there yet.
 */
export function behindText( event ) {
	if ( event.sending ) {
		return __(
			'Your latest changes are on their way to the platform.',
			'social-dispatch'
		);
	}
	if ( event.rejected ) {
		return __(
			'The latest changes were rejected and are not on the platform. Open the post to see why.',
			'social-dispatch'
		);
	}
	if ( event.requested ) {
		return __(
			'The latest changes are waiting for approval before they go to the platform.',
			'social-dispatch'
		);
	}
	return __(
		'Your latest changes are not on the platform yet.',
		'social-dispatch'
	);
}

/**
 * Tells whether a target is expected to change by itself soon.
 *
 * @param {Object} target A target of the post.
 * @return {boolean} True while a job is at work on it, or its platform is behind.
 */
export function isPending( target ) {
	return WORKING.includes( target.state ) || isBehind( target );
}

/**
 * The box: the accounts the post is shared to, and the button that opens the dialog.
 *
 * Saving an event sends its changes to the platforms a little later, from the
 * queue. Until that has happened the box says so and looks again by itself,
 * so the person who saved sees the platforms catch up without reloading.
 * Wording written for one account is not changed with the event; a toast
 * says so once after the save and leads to the dialog.
 *
 * @param {Object}  props         Component props.
 * @param {number}  props.itemId  The post being edited.
 * @param {boolean} props.isEvent Whether the post is an event of an events plugin.
 * @return {Element} The box.
 */
export function ShareBox( { itemId, isEvent = false } ) {
	const [ open, setOpen ] = useState( false );
	const [ refresh, setRefresh ] = useState( 0 );
	const dirty = useRef( false );
	const polls = useRef( 0 );
	const targets = useItemTargets( itemId, false, refresh );
	const waiting = ! open && !! targets && targets.some( isPending );
	const [ toast, setToast ] = useState( null );

	useEffect( () => {
		const review = wordingToReview( targets );
		if ( review && firstSight( itemId, review.token ) ) {
			setToast( review );
		}
	}, [ targets, itemId ] );

	useEffect( () => {
		if ( ! waiting || polls.current >= POLL_LIMIT ) {
			return undefined;
		}
		const timer = window.setTimeout( () => {
			polls.current += 1;
			setRefresh( ( count ) => count + 1 );
		}, POLL_EVERY );
		return () => window.clearTimeout( timer );
	}, [ waiting, refresh ] );

	/**
	 * Closes the dialog, asking first when something typed in it was not saved.
	 *
	 * @return {void}
	 */
	const close = () => {
		if (
			dirty.current &&
			// eslint-disable-next-line no-alert -- the same browser prompt as leaving the page.
			! window.confirm(
				__(
					'You have unsaved changes. Close without saving them?',
					'social-dispatch'
				)
			)
		) {
			return;
		}
		dirty.current = false;
		polls.current = 0;
		setOpen( false );
		setRefresh( ( count ) => count + 1 );
	};

	const label = isEvent
		? __( 'Share this event', 'social-dispatch' )
		: __( 'Share this post', 'social-dispatch' );

	return (
		<div className="socdis-app socdis-share-box">
			{ ( ! targets || targets.length === 0 ) && (
				<p className="socdis-muted">
					{ __(
						'Not shared to any account yet.',
						'social-dispatch'
					) }
				</p>
			) }
			{ targets && targets.length > 0 && (
				<ul className="socdis-summary__list">
					{ targets.map( ( target, index ) => (
						<li key={ target.id ?? `partial-${ index }` }>
							<AccountName
								platform={ target.platform }
								label={ target.account_label }
							/>
							<span
								className={ `socdis-state socdis-state--${ target.state }` }
							>
								{ stateLabel( target.state ) }
							</span>
							{ isBehind( target ) && (
								<span className="socdis-share-box__behind">
									{ behindText( target.event ) }
								</span>
							) }
						</li>
					) ) }
				</ul>
			) }
			<p>
				<Button variant="secondary" onClick={ () => setOpen( true ) }>
					{ label }
				</Button>
			</p>
			{ toast && ! open && (
				<div className="socdis-toast">
					<Snackbar
						className="socdis-toast__warning"
						politeness="assertive"
						explicitDismiss
						onRemove={ () => setToast( null ) }
						actions={ [
							{
								label: wordingAction(),
								onClick: () => {
									setToast( null );
									setOpen( true );
								},
							},
						] }
					>
						{ wordingMessage( toast.accounts ) }
					</Snackbar>
				</div>
			) }
			{ open && (
				<Modal
					title={ label }
					className="socdis-share-modal"
					size="fill"
					onRequestClose={ close }
				>
					<div className="socdis-app socdis-item-view">
						<ItemPanel
							itemId={ itemId }
							onDirty={ ( value ) => {
								dirty.current = value;
							} }
						/>
					</div>
				</Modal>
			) }
		</div>
	);
}
