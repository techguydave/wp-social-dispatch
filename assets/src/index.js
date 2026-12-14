/**
 * Admin app entry point.
 *
 * Mounts the Social Dispatch screens into the shell rendered by
 * SocialDispatch\Plugin::render_admin_page(): the Social Queue and, for
 * settings managers, the permissions matrix. On WordPress's own edit screen
 * for a social post it mounts the item panel instead.
 */

/**
 * WordPress dependencies
 */
import { Button, TabPanel } from '@wordpress/components';
import { createRoot, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { addQueryArgs } from '@wordpress/url';

/**
 * Internal dependencies
 */
import { boot } from './api';
import { ItemPanel } from './components/ItemPanel';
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
 * A row opened from the queue shows its item in place of the queue. That works
 * for every item the user sees there, including posts they may review but not
 * edit, which WordPress's own edit screen would refuse.
 *
 * @return {Element} The rendered app.
 */
export function App() {
	const { manageSettings, version } = boot();
	// The OAuth callback returns to the accounts tab (`socdis_tab=permissions`); the server still decides who may use it.
	const query = new URLSearchParams( window.location.search );
	const asked = query.get( 'socdis_tab' );
	const [ tab, setTab ] = useState(
		manageSettings && asked === 'permissions' ? 'permissions' : 'queue'
	);
	// Notices and emails link straight to an item (`socdis_item=123`); the API still decides whether this user may see it.
	const linked = parseInt( query.get( 'socdis_item' ) ?? '', 10 );
	const [ itemId, setItemId ] = useState(
		Number.isInteger( linked ) && linked > 0 ? linked : null
	);

	return (
		<div className="socdis-app">
			<TabPanel
				tabs={ tabs( manageSettings ) }
				selectedTabName={ tab }
				onSelect={ setTab }
			>
				{ ( current ) => (
					<div className="socdis-screen">
						{ current.name === 'queue' && ! itemId && (
							<Queue onOpen={ setItemId } />
						) }
						{ current.name === 'queue' && itemId && (
							<>
								<p>
									<Button
										variant="link"
										onClick={ () => setItemId( null ) }
									>
										{ __(
											'Back to the Social Queue',
											'social-dispatch'
										) }
									</Button>
								</p>
								<ItemPanel key={ itemId } itemId={ itemId } />
							</>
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
 * The item panel on WordPress's edit screen for a social post.
 *
 * @param {Object} props        Component props.
 * @param {number} props.itemId The social post's ID.
 * @return {Element} The panel.
 */
export function EditScreen( { itemId } ) {
	/**
	 * Gives a post begun on the "Add" screen the address of its edit screen.
	 *
	 * Once something is saved the post exists; without this, reloading the
	 * "Add" screen would start a new, empty post.
	 *
	 * @return {void}
	 */
	const keepAddress = () => {
		const { history, location } = window;
		if ( location.pathname.endsWith( '/post-new.php' ) ) {
			history.replaceState(
				null,
				'',
				addQueryArgs( 'post.php', { post: itemId, action: 'edit' } )
			);
		}
	};

	return (
		<div className="socdis-app socdis-edit-screen">
			<ItemPanel itemId={ itemId } onSaved={ keepAddress } />
		</div>
	);
}

/**
 * Mounts the app, or the item panel, into its root element, if the current
 * page has one.
 *
 * @param {Document} doc The document to mount into.
 * @return {boolean} Whether anything was mounted.
 */
export function mount( doc ) {
	const root = doc.getElementById( 'social-dispatch-root' );
	if ( root ) {
		createRoot( root ).render( <App /> );
		return true;
	}

	const panel = doc.getElementById( 'social-dispatch-item' );
	const itemId = Number( panel?.dataset.itemId );
	if ( ! panel || ! itemId ) {
		return false;
	}
	// The panel sits inside WordPress's post form and saves through the REST API, so pressing Enter in one of its fields must not submit that form.
	panel
		.closest( 'form' )
		?.addEventListener( 'submit', ( event ) => event.preventDefault() );
	createRoot( panel ).render( <EditScreen itemId={ itemId } /> );
	return true;
}

mount( document );
