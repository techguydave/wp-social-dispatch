/**
 * One place per screen for the outcome of what the user just did.
 *
 * Every action reports here in the same way: a green notice when it worked, a
 * yellow one when part of it was skipped, a red one when it failed. The notice
 * component announces its text to screen readers.
 */

/**
 * WordPress dependencies
 */
import { Notice } from '@wordpress/components';
import { useCallback, useState } from '@wordpress/element';

/**
 * Holds a screen's notice.
 *
 * @return {{element: ?Element, notify: (status: string, text: string) => void, clear: () => void}} The notice to render, and the functions that set and remove it.
 */
export function useFeedback() {
	const [ notice, setNotice ] = useState( null );
	const notify = useCallback(
		( status, text ) => setNotice( { status, text, key: Date.now() } ),
		[]
	);
	const clear = useCallback( () => setNotice( null ), [] );
	const element = notice ? (
		<Notice
			key={ notice.key }
			className="socdis-notice"
			status={ notice.status }
			politeness={ notice.status === 'error' ? 'assertive' : 'polite' }
			onRemove={ clear }
		>
			{ notice.text }
		</Notice>
	) : null;
	return { element, notify, clear };
}
