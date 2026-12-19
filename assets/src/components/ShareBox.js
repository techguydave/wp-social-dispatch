/**
 * The "Social Dispatch" box of the classic edit screen.
 *
 * The block editor has the plugin's sidebar. Posts edited without it, as the
 * events of most events plugins are, get this box instead. It holds the same
 * short share as the sidebar (the accounts, when, and one button), and opens
 * the composer in a dialog over the edit screen, so sharing never leads away
 * from the post being edited.
 *
 * @since 2.0.0
 */

/**
 * WordPress dependencies
 */
import { Snackbar } from '@wordpress/components';
import { useEvent } from '@wordpress/compose';
import { useEffect, useRef, useState } from '@wordpress/element';

/**
 * Internal dependencies
 */
import { isBehind } from '../share';
import {
	firstSight,
	wordingAction,
	wordingMessage,
	wordingToReview,
} from '../wording';
import { ComposerModal } from './Composer';
import { QuickShare } from './QuickShare';
import { useShare } from './useShare';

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
 * Tells whether a target is expected to change by itself soon.
 *
 * @param {Object} target A target of the post.
 * @return {boolean} True while a job is at work on it, or its platform is behind.
 */
export function isPending( target ) {
	return WORKING.includes( target.state ) || isBehind( target );
}

/**
 * The box: the short share, and the composer in a dialog.
 *
 * Saving an event sends its changes to the platforms a little later, from the
 * queue. Until that has happened the box says so and looks again by itself,
 * so the person who saved sees the platforms catch up without reloading.
 * Wording written for one account is not changed with the event; a toast
 * says so once after the save and opens the composer on that account.
 *
 * @param {Object} props        Component props.
 * @param {number} props.itemId The post being edited.
 * @return {Element} The box.
 */
export function ShareBox( { itemId } ) {
	const share = useShare( itemId );
	const { item, composing } = share;
	const targets = item ? item.targets : null;
	const [ toast, setToast ] = useState( null );
	const [ looks, setLooks ] = useState( 0 );
	const polls = useRef( 0 );
	// The timer outlives the render that set it, so it asks for the newest state when it fires.
	const peek = useEvent( share.peek );
	const waiting = ! composing && !! targets && targets.some( isPending );

	useEffect( () => {
		const review = wordingToReview( targets );
		if ( review && firstSight( itemId, review.token ) ) {
			setToast( review );
		}
	}, [ targets, itemId ] );

	useEffect( () => {
		if ( composing ) {
			// Whatever was done in the composer starts the waiting afresh.
			polls.current = 0;
		}
	}, [ composing ] );

	useEffect( () => {
		if ( ! waiting || polls.current >= POLL_LIMIT ) {
			return undefined;
		}
		const timer = window.setTimeout( () => {
			polls.current += 1;
			peek();
			setLooks( ( count ) => count + 1 );
		}, POLL_EVERY );
		return () => window.clearTimeout( timer );
	}, [ waiting, looks, peek ] );

	return (
		<div className="socdis-share-box">
			<QuickShare share={ share } quiet={ composing } />
			{ toast && ! composing && (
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
									share.review();
								},
							},
						] }
					>
						{ wordingMessage( toast.accounts ) }
					</Snackbar>
				</div>
			) }
			{ composing && <ComposerModal share={ share } /> }
		</div>
	);
}
