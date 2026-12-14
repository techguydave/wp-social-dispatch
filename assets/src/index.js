/**
 * Admin app entry point.
 *
 * Mounts the Social Dispatch screens into the shell rendered by
 * SocialDispatch\Plugin::render_admin_page(): the Social Queue, the composer
 * and, for settings managers, the permissions matrix.
 */

/**
 * WordPress dependencies
 */
import { TabPanel } from '@wordpress/components';
import { createRoot, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { boot } from './api';
import { Composer } from './components/Composer';
import { Permissions } from './components/Permissions';
import { Queue } from './components/Queue';
import './style.scss';

/**
 * Lists the tabs the current user gets.
 *
 * Hiding the permissions tab is a convenience, not a control: its routes
 * refuse everyone without `socdis_manage_settings`.
 *
 * @param {boolean} manageSettings Whether the user manages settings.
 * @return {Array<{name: string, title: string}>} The tabs.
 */
export function tabs( manageSettings ) {
	const list = [
		{ name: 'queue', title: __( 'Social Queue', 'social-dispatch' ) },
		{ name: 'compose', title: __( 'Compose', 'social-dispatch' ) },
	];
	if ( manageSettings ) {
		list.push( {
			name: 'permissions',
			title: __( 'Accounts and permissions', 'social-dispatch' ),
		} );
	}
	return list;
}

/**
 * The admin app: a tab per screen.
 *
 * @return {Element} The rendered app.
 */
export function App() {
	const { manageSettings, version } = boot();
	const [ tab, setTab ] = useState( 'queue' );
	const [ itemId, setItemId ] = useState( null );

	/**
	 * Opens an item from the queue in the composer.
	 *
	 * @param {number} id The item ID.
	 * @return {void}
	 */
	const open = ( id ) => {
		setItemId( id );
		setTab( 'compose' );
	};

	return (
		<div className="socdis-app">
			<TabPanel
				tabs={ tabs( manageSettings ) }
				selectedTabName={ tab }
				onSelect={ setTab }
			>
				{ ( current ) => (
					<div className="socdis-screen">
						{ current.name === 'queue' && (
							<Queue onOpen={ open } />
						) }
						{ current.name === 'compose' && (
							<Composer
								itemId={ itemId }
								onItemId={ setItemId }
							/>
						) }
						{ current.name === 'permissions' && <Permissions /> }
					</div>
				) }
			</TabPanel>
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
	createRoot( root ).render( <App /> );
	return true;
}

mount( document );
