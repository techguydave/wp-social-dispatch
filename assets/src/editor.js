/**
 * Block editor entry point.
 *
 * Adds Social Dispatch to the editor of shareable post types, so a post can
 * be shared from where it is written: a sidebar with the same item panel as
 * the composer, a short summary in the post's settings, and a reminder in the
 * pre-publish check. The server decides what the user may see and do.
 */

/**
 * WordPress dependencies
 */
import { Button, Notice } from '@wordpress/components';
import { useDispatch, useSelect } from '@wordpress/data';
import {
	PluginDocumentSettingPanel,
	PluginPrePublishPanel,
	PluginSidebar,
	PluginSidebarMoreMenuItem,
} from '@wordpress/editor';
import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { registerPlugin } from '@wordpress/plugins';

/**
 * Internal dependencies
 */
import { get } from './api';
import { ITEM_EVENT, ItemPanel } from './components/ItemPanel';
import { AccountName } from './components/PlatformIcon';
import { stateLabel } from './labels';
import './style.scss';

/**
 * The name the editor knows the sidebar by.
 */
const SIDEBAR = 'social-dispatch/socdis-sidebar';

/**
 * Reads the post being edited.
 *
 * @return {{postId: number, isNew: boolean}} Its ID, and whether it was never saved.
 */
function usePost() {
	return useSelect( ( select ) => {
		const editor = select( 'core/editor' );
		return {
			postId: editor.getCurrentPostId(),
			isNew: editor.isEditedPostNew(),
		};
	}, [] );
}

/**
 * Loads the accounts a post is shared to, and keeps them current while the
 * sidebar changes them.
 *
 * @param {number}  postId The post.
 * @param {boolean} isNew  Whether the post was never saved, so it cannot be shared yet.
 * @return {?Object[]} The targets; null while loading, or when the user may not see the item.
 */
export function useTargets( postId, isNew ) {
	const [ targets, setTargets ] = useState( null );

	useEffect( () => {
		if ( isNew || ! postId ) {
			return undefined;
		}
		get( `/items/${ postId }` )
			.then( ( item ) => setTargets( item.targets ) )
			.catch( () => setTargets( null ) );
		/**
		 * Takes the item from the sidebar's panel when it loads or changes it.
		 *
		 * @param {Event} event The panel's event, carrying the item.
		 * @return {void}
		 */
		const follow = ( event ) => {
			if ( event.detail && event.detail.id === postId ) {
				setTargets( event.detail.targets );
			}
		};
		window.addEventListener( ITEM_EVENT, follow );
		return () => window.removeEventListener( ITEM_EVENT, follow );
	}, [ postId, isNew ] );

	return targets;
}

/**
 * A button that opens the Social Dispatch sidebar.
 *
 * @param {Object} props         Component props.
 * @param {string} props.variant The button's look.
 * @return {Element} The button.
 */
export function OpenSidebar( { variant = 'secondary' } ) {
	const { openGeneralSidebar } = useDispatch( 'core/edit-post' );
	return (
		<Button
			variant={ variant }
			onClick={ () => openGeneralSidebar( SIDEBAR ) }
		>
			{ __( 'Open Social Dispatch', 'social-dispatch' ) }
		</Button>
	);
}

/**
 * The summary in the post's settings: each account with its state.
 *
 * @return {Element} The panel.
 */
export function Summary() {
	const { postId, isNew } = usePost();
	const targets = useTargets( postId, isNew );

	return (
		<PluginDocumentSettingPanel
			name="socdis-summary"
			title={ __( 'Social Dispatch', 'social-dispatch' ) }
			className="socdis-summary"
		>
			<div className="socdis-app">
				{ ( isNew || ! targets || targets.length === 0 ) && (
					<p className="socdis-muted">
						{ isNew
							? __(
									'Save the post as a draft first. Then you can choose where to share it.',
									'social-dispatch'
								)
							: __(
									'Not shared to any account yet.',
									'social-dispatch'
								) }
					</p>
				) }
				{ ! isNew && targets && targets.length > 0 && (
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
							</li>
						) ) }
					</ul>
				) }
				{ ! isNew && <OpenSidebar /> }
			</div>
		</PluginDocumentSettingPanel>
	);
}

/**
 * Describes, before a post is published, what will and will not be shared.
 *
 * Publishing a post in WordPress sends nothing by itself, which is easy to
 * forget, so the pre-publish check says where the post stands.
 *
 * @param {?Object[]} targets The post's targets, or null when unknown.
 * @return {string} One sentence.
 */
export function reminder( targets ) {
	if ( ! targets || targets.length === 0 ) {
		return __(
			'This post is not shared to any account. Publishing it here does not post it anywhere else.',
			'social-dispatch'
		);
	}
	const drafts = targets.filter(
		( target ) => target.state === 'draft'
	).length;
	if ( drafts > 0 ) {
		return sprintf(
			/* translators: %d: number of accounts. */
			_n(
				'%d account is still a draft. Publishing the post does not send it: open Social Dispatch and choose Publish all drafts.',
				'%d accounts are still drafts. Publishing the post does not send them: open Social Dispatch and choose Publish all drafts.',
				drafts,
				'social-dispatch'
			),
			drafts
		);
	}
	return sprintf(
		/* translators: %d: number of accounts. */
		_n(
			'Shared to %d account. Open Social Dispatch to see where it stands.',
			'Shared to %d accounts. Open Social Dispatch to see where each stands.',
			targets.length,
			'social-dispatch'
		),
		targets.length
	);
}

/**
 * The reminder in the pre-publish check.
 *
 * @return {Element} The panel.
 */
export function PrePublish() {
	const { postId, isNew } = usePost();
	const targets = useTargets( postId, isNew );

	return (
		<PluginPrePublishPanel
			name="socdis-prepublish"
			title={ __( 'Social Dispatch', 'social-dispatch' ) }
			initialOpen
		>
			<div className="socdis-app">
				<p>{ reminder( targets ) }</p>
				{ ! isNew && <OpenSidebar /> }
			</div>
		</PluginPrePublishPanel>
	);
}

/**
 * The sidebar's content for the post being edited.
 *
 * A post that was never saved has no stable content to share yet, so the
 * panel waits for the first save.
 *
 * @return {Element} The sidebar, with the summary and the pre-publish reminder.
 */
export function Sidebar() {
	const { postId, isNew } = usePost();

	return (
		<>
			<PluginSidebarMoreMenuItem target="socdis-sidebar">
				{ __( 'Social Dispatch', 'social-dispatch' ) }
			</PluginSidebarMoreMenuItem>
			<PluginSidebar
				name="socdis-sidebar"
				title={ __( 'Social Dispatch', 'social-dispatch' ) }
				icon="share"
			>
				<div className="socdis-app socdis-sidebar">
					{ isNew || ! postId ? (
						<Notice status="info" isDismissible={ false }>
							{ __(
								'Save the post as a draft first. Then you can choose where to share it.',
								'social-dispatch'
							) }
						</Notice>
					) : (
						<ItemPanel key={ postId } itemId={ postId } />
					) }
				</div>
			</PluginSidebar>
			<Summary />
			<PrePublish />
		</>
	);
}

registerPlugin( 'social-dispatch', { render: Sidebar } );
