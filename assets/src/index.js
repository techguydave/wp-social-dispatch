/**
 * Admin app entry point.
 *
 * Mounts one of the plugin's screens into the shell rendered by
 * SocialDispatch\Plugin: the dashboard, the Social Posts list, the schedule
 * calendar, Settings (accounts and permissions), or the audit log. The shell says which
 * (`data-screen`); the server has already checked that the user may open it,
 * and every route checks again. On WordPress's own edit screen for a social
 * post it mounts the item panel instead, on WordPress's Dashboard the
 * Social Dispatch widget, and on the classic edit screen of a shareable post
 * the Social Dispatch box.
 */

/**
 * WordPress dependencies
 */
import {
	createRoot,
	useCallback,
	useEffect,
	useRef,
	useState,
} from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { addQueryArgs, removeQueryArgs } from '@wordpress/url';

/**
 * Internal dependencies
 */
import { boot } from './api';
import { AuditLog } from './components/AuditLog';
import { Calendar } from './components/Calendar';
import { Dashboard, DashboardWidget } from './components/Dashboard';
import { ItemPanel } from './components/ItemPanel';
import { Permissions } from './components/Permissions';
import { Queue } from './components/Queue';
import { ShareBox } from './components/ShareBox';
import './style.scss';

/**
 * Reads the item the address names (`socdis_item=123`).
 *
 * Notices, emails and the calendar link straight to an item; the API still
 * decides whether this user may see it.
 *
 * @return {?number} The item ID, or null when the address names none.
 */
export function linkedItem() {
	const linked = parseInt(
		new URLSearchParams( window.location.search ).get( 'socdis_item' ) ??
			'',
		10
	);
	return Number.isInteger( linked ) && linked > 0 ? linked : null;
}

/**
 * The Social Posts screen: the list, or one of its items in place of it.
 *
 * An opened row shows its item here, which works for every item the user sees
 * in the list, including posts they may review but not edit, which
 * WordPress's own edit screen would refuse. The address follows, so the
 * browser's Back button returns to the list. Going back to the list asks first
 * when the item has unsaved changes, as leaving the page does.
 *
 * @return {Element} The screen.
 */
export function QueueScreen() {
	const [ itemId, setItemId ] = useState( linkedItem );
	const dirty = useRef( false );
	const onDirty = useCallback( ( value ) => {
		dirty.current = value;
	}, [] );

	/**
	 * Whether the open item may be left: it has nothing unsaved, or the user says so.
	 *
	 * @return {boolean} True to leave.
	 */
	const mayLeave = () =>
		! dirty.current ||
		// eslint-disable-next-line no-alert -- the same browser prompt as leaving the page.
		window.confirm(
			__(
				'You have unsaved changes. Leave without saving them?',
				'social-dispatch'
			)
		);

	useEffect( () => {
		/**
		 * Follows the browser's Back and Forward buttons.
		 *
		 * The address has already changed when this runs, so staying puts the
		 * item's address back.
		 *
		 * @param {PopStateEvent} event The history event.
		 * @return {void}
		 */
		const follow = ( event ) => {
			const next = linkedItem();
			if ( next !== itemId && itemId && ! mayLeave() ) {
				event.stopImmediatePropagation();
				window.history.pushState(
					null,
					'',
					addQueryArgs( window.location.href, {
						socdis_item: itemId,
					} )
				);
				return;
			}
			if ( next !== itemId ) {
				dirty.current = false;
			}
			setItemId( next );
		};
		window.addEventListener( 'popstate', follow );
		return () => window.removeEventListener( 'popstate', follow );
	}, [ itemId ] );

	/**
	 * Opens an item, or goes back to the list, and gives the view its own address.
	 *
	 * @param {?number} id The item to open; null for the list.
	 * @return {void}
	 */
	const open = ( id ) => {
		if ( ! mayLeave() ) {
			return;
		}
		dirty.current = false;
		const { history, location } = window;
		history.pushState(
			null,
			'',
			id
				? addQueryArgs( location.href, { socdis_item: id } )
				: removeQueryArgs( location.href, 'socdis_item' )
		);
		setItemId( id );
	};

	if ( ! itemId ) {
		return <Queue onOpen={ open } />;
	}
	return (
		<>
			<p>
				<a
					href={ boot().urls.queue }
					onClick={ ( event ) => {
						event.preventDefault();
						open( null );
					} }
				>
					{ __( '← Back to Social Posts', 'social-dispatch' ) }
				</a>
			</p>
			<div className="socdis-item-view">
				<ItemPanel
					key={ itemId }
					itemId={ itemId }
					onDirty={ onDirty }
				/>
			</div>
		</>
	);
}

/**
 * The admin app: the screen the shell asked for.
 *
 * Showing a screen is a convenience, not a control: the routes behind the
 * accounts screen refuse everyone without `socdis_manage_settings`, and the
 * one behind the audit log everyone but administrators.
 *
 * @param {Object} props        Component props.
 * @param {string} props.screen "dashboard", "queue", "calendar", "accounts" or "audit".
 * @return {Element} The rendered app.
 */
export function App( { screen } ) {
	const { version } = boot();
	return (
		<div className={ `socdis-app socdis-app--${ screen }` }>
			<div className="socdis-screen">
				{ screen === 'dashboard' && <Dashboard /> }
				{ screen === 'queue' && <QueueScreen /> }
				{ screen === 'calendar' && <Calendar /> }
				{ screen === 'accounts' && <Permissions /> }
				{ screen === 'audit' && <AuditLog /> }
			</div>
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
 * Mounts the app, the Dashboard widget, the Social Dispatch box or the item
 * panel into its root element, if the current page has one.
 *
 * @param {Document} doc The document to mount into.
 * @return {boolean} Whether anything was mounted.
 */
export function mount( doc ) {
	const root = doc.getElementById( 'social-dispatch-root' );
	if ( root ) {
		const { manageSettings, urls } = boot();
		const asked = new URLSearchParams( window.location.search ).get(
			'socdis_tab'
		);
		// Links from before the accounts screen had its own address (emails, bookmarks) still arrive.
		if ( asked === 'permissions' && manageSettings && urls.accounts ) {
			window.location.replace( urls.accounts );
			return false;
		}
		// The queue had the dashboard's address until the dashboard was added; links to a post from then still arrive.
		if (
			root.dataset.screen === 'dashboard' &&
			linkedItem() &&
			urls.queue
		) {
			window.location.replace(
				addQueryArgs( urls.queue, { socdis_item: linkedItem() } )
			);
			return false;
		}
		createRoot( root ).render(
			<App screen={ root.dataset.screen || 'queue' } />
		);
		return true;
	}

	const widget = doc.getElementById( 'social-dispatch-widget' );
	if ( widget ) {
		createRoot( widget ).render(
			<div className="socdis-app">
				<DashboardWidget />
			</div>
		);
		return true;
	}

	const box = doc.getElementById( 'social-dispatch-share' );
	const boxItem = Number( box?.dataset.itemId );
	if ( box && boxItem ) {
		// The box replaces the plain list and link the server drew, which stay when this script does not run.
		createRoot( box ).render(
			<ShareBox
				itemId={ boxItem }
				isEvent={ box.dataset.event === '1' }
			/>
		);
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
