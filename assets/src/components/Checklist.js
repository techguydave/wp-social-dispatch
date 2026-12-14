/**
 * The first steps on a new site, shown to settings managers above the Social
 * Queue until all are done or the list is hidden.
 *
 * Hiding it is remembered in this browser only: it is a hint, not a setting.
 */

/**
 * WordPress dependencies
 */
import { Button, Card, CardBody, CardHeader } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { boot, get } from '../api';

/**
 * The key the "hidden" choice is stored under in the browser.
 */
const HIDDEN_KEY = 'socdisChecklistHidden';

/**
 * Reads whether the user hid the list in this browser.
 *
 * @return {boolean} True when hidden, or when the browser's storage cannot be read.
 */
function isHidden() {
	try {
		return window.localStorage.getItem( HIDDEN_KEY ) === '1';
	} catch {
		return false;
	}
}

/**
 * Shows the steps.
 *
 * @param {Object}  props          Component props.
 * @param {boolean} props.hasPosts Whether anything has been shared yet.
 * @return {?Element} The list; nothing for other users, once every step is done, or when hidden.
 */
export function Checklist( { hasPosts } ) {
	const { manageSettings, canCompose, urls } = boot();
	const [ matrix, setMatrix ] = useState( null );
	const [ hidden, setHidden ] = useState( isHidden );

	useEffect( () => {
		if ( manageSettings && ! hidden ) {
			get( '/grants' )
				.then( setMatrix )
				.catch( () => setMatrix( null ) );
		}
	}, [ manageSettings, hidden ] );

	if ( ! manageSettings || hidden || matrix === null ) {
		return null;
	}

	const steps = [
		{
			done: matrix.accounts.length > 0,
			text: __( 'Connect an account', 'social-dispatch' ),
			href: urls.accounts,
		},
		{
			done: matrix.grants.length > 0,
			text: __(
				'Decide who may write, approve and send posts for it',
				'social-dispatch'
			),
			href: urls.accounts,
		},
		{
			done: hasPosts,
			text: __( 'Share your first post', 'social-dispatch' ),
			href: canCompose ? urls.newPost : '',
		},
	];
	if ( steps.every( ( step ) => step.done ) ) {
		return null;
	}

	return (
		<Card className="socdis-checklist" size="small">
			<CardHeader>
				<h2>{ __( 'Getting started', 'social-dispatch' ) }</h2>
				<Button
					variant="link"
					onClick={ () => {
						try {
							window.localStorage.setItem( HIDDEN_KEY, '1' );
						} catch {
							// Without storage the list is hidden until the page is loaded again.
						}
						setHidden( true );
					} }
				>
					{ __( 'Hide', 'social-dispatch' ) }
				</Button>
			</CardHeader>
			<CardBody>
				<ol>
					{ steps.map( ( step ) => (
						<li
							key={ step.text }
							className={
								step.done ? 'socdis-checklist__done' : undefined
							}
						>
							<span
								className={ `dashicons dashicons-${
									step.done ? 'yes-alt' : 'marker'
								}` }
								aria-hidden="true"
							/>
							{ step.done || ! step.href ? (
								step.text
							) : (
								<a href={ step.href }>{ step.text }</a>
							) }
							<span className="screen-reader-text">
								{ step.done
									? __( '(done)', 'social-dispatch' )
									: __( '(to do)', 'social-dispatch' ) }
							</span>
						</li>
					) ) }
				</ol>
				<p className="socdis-muted">
					{ __(
						'The Help button at the top of each screen explains the rights and states.',
						'social-dispatch'
					) }
				</p>
			</CardBody>
		</Card>
	);
}
