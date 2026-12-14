/**
 * Admin app entry point.
 *
 * Mounts the Social Dispatch admin screen into the shell rendered by
 * SocialDispatch\Plugin::render_admin_page(). Phase 4 replaces the placeholder
 * with the composer, Social Queue and settings screens.
 */

/**
 * WordPress dependencies
 */
import { createRoot } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import './style.scss';

/**
 * Placeholder screen shown until the real screens exist.
 *
 * @param {Object} props         Component props.
 * @param {string} props.version Plugin version, shown for support requests.
 * @return {Element} The rendered screen.
 */
export function App( { version } ) {
	return (
		<div className="socdis-app">
			<p>
				{ __(
					'Social Dispatch is installed. Accounts, permissions and the Social Queue arrive in the next releases.',
					'social-dispatch'
				) }
			</p>
			{ version && <p className="socdis-app__version">{ version }</p> }
		</div>
	);
}

/**
 * Mounts the app into its root element, if the current page has one.
 *
 * @param {Document} doc The document to mount into.
 * @return {boolean} Whether the app was mounted.
 */
export function mount( doc ) {
	const root = doc.getElementById( 'social-dispatch-root' );
	if ( ! root ) {
		return false;
	}
	createRoot( root ).render( <App version={ root.dataset.version } /> );
	return true;
}

mount( document );
