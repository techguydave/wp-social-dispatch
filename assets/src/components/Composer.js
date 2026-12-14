/**
 * The composer: writes a social post, which exists only to be shared, and then
 * hands over to the item panel to choose accounts and publish.
 */

/**
 * WordPress dependencies
 */
import { Button, Notice, TextareaControl } from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { errorMessage, send } from '../api';
import { ItemPanel } from './ItemPanel';

/**
 * Shows the composer for a new post, or the item panel for an existing one.
 *
 * @param {Object}                    props          Component props.
 * @param {?number}                   props.itemId   The item being edited, or null for a new post.
 * @param {(itemId: ?number) => void} props.onItemId Called with the new item ID after the first save, or null to start over.
 * @return {Element} The screen.
 */
export function Composer( { itemId, onItemId } ) {
	const [ text, setText ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );

	/**
	 * Saves the new post as a draft and opens it.
	 *
	 * @return {Promise<void>} Settles when the request has finished.
	 */
	const create = async () => {
		setBusy( true );
		setError( '' );
		try {
			const item = await send( '/items', { text } );
			setText( '' );
			onItemId( item.id );
		} catch ( e ) {
			setError(
				errorMessage(
					e,
					__(
						'You need Create on at least one account to write a post.',
						'social-dispatch'
					)
				)
			);
		}
		setBusy( false );
	};

	if ( itemId ) {
		return (
			<div className="socdis-composer">
				<p>
					<Button variant="link" onClick={ () => onItemId( null ) }>
						{ __( 'Write another post', 'social-dispatch' ) }
					</Button>
				</p>
				<ItemPanel key={ itemId } itemId={ itemId } />
			</div>
		);
	}

	return (
		<div className="socdis-composer">
			{ error && (
				<Notice status="error" onRemove={ () => setError( '' ) }>
					{ error }
				</Notice>
			) }
			<TextareaControl
				__nextHasNoMarginBottom
				label={ __( 'Post text', 'social-dispatch' ) }
				help={ __(
					'Save the draft, then choose the accounts to share it to.',
					'social-dispatch'
				) }
				value={ text }
				onChange={ setText }
				rows={ 6 }
			/>
			<Button
				variant="primary"
				disabled={ busy || text.trim() === '' }
				onClick={ create }
			>
				{ __( 'Save draft', 'social-dispatch' ) }
			</Button>
		</div>
	);
}
