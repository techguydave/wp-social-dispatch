/**
 * Block editor entry point.
 *
 * Adds a "Social Dispatch" sidebar to the editor of shareable post types, so
 * a post can be shared from where it is written. The sidebar shows the same
 * item panel as the composer; the server decides what the user may see and do.
 */

/**
 * WordPress dependencies
 */
import { Notice } from '@wordpress/components';
import { useSelect } from '@wordpress/data';
import { PluginSidebar, PluginSidebarMoreMenuItem } from '@wordpress/editor';
import { __ } from '@wordpress/i18n';
import { registerPlugin } from '@wordpress/plugins';

/**
 * Internal dependencies
 */
import { ItemPanel } from './components/ItemPanel';
import './style.scss';

/**
 * The sidebar's content for the post being edited.
 *
 * A post that was never saved has no stable content to share yet, so the
 * panel waits for the first save.
 *
 * @return {Element} The sidebar.
 */
export function Sidebar() {
	const { postId, isNew } = useSelect( ( select ) => {
		const editor = select( 'core/editor' );
		return {
			postId: editor.getCurrentPostId(),
			isNew: editor.isEditedPostNew(),
		};
	}, [] );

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
		</>
	);
}

registerPlugin( 'social-dispatch', { render: Sidebar } );
