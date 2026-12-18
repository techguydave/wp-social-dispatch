/**
 * Block editor entry point.
 *
 * Adds Social Dispatch to the editor of shareable post types, so a post can
 * be shared from where it is written:
 *
 * - a sidebar with the short share: the accounts, when, and one button;
 * - the composer in a dialog over the editor, for what needs more room;
 * - a "Social" row in the post's summary;
 * - one sentence in the check before publishing, and the short share again
 *   as a step right after it, because publishing a post in WordPress shares
 *   nothing by itself.
 *
 * All of them draw one state (components/useShare.js), so what is ticked in
 * one place is ticked in every other. The server decides what the user may
 * see and do.
 */

/**
 * WordPress dependencies
 */
import { Button, Notice, PanelBody } from '@wordpress/components';
import { useEvent } from '@wordpress/compose';
import { useDispatch, useSelect } from '@wordpress/data';
import { useEffect, useRef, useState } from '@wordpress/element';
import {
	PluginPostPublishPanel,
	PluginPostStatusInfo,
	PluginPrePublishPanel,
	PluginSidebar,
	PluginSidebarMoreMenuItem,
} from '@wordpress/editor';
import { __, _n, sprintf } from '@wordpress/i18n';
import { registerPlugin } from '@wordpress/plugins';

/**
 * Internal dependencies
 */
import { boot } from './api';
import { ComposerModal } from './components/Composer';
import { QuickShare } from './components/QuickShare';
import { useShare } from './components/useShare';
import { isOpen, summaryOf } from './share';
import {
	firstSight,
	wordingAction,
	wordingMessage,
	wordingToReview,
} from './wording';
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
 * Counts the saves of the post that have ended.
 *
 * The editor saves without reloading, so whatever was loaded about the post
 * before a save (the post's own, and the one of the boxes an events plugin
 * adds below it) has to be loaded again after it.
 *
 * @return {number} How many saves have ended since the editor opened.
 */
function useSavesEnded() {
	const saving = useSelect( ( select ) => {
		const editor = select( 'core/editor' );
		const screen = select( 'core/edit-post' );
		return (
			( editor.isSavingPost() && ! editor.isAutosavingPost() ) ||
			Boolean(
				screen && screen.isSavingMetaBoxes && screen.isSavingMetaBoxes()
			)
		);
	}, [] );
	const [ ended, setEnded ] = useState( 0 );
	const wasSaving = useRef( false );

	useEffect( () => {
		if ( wasSaving.current && ! saving ) {
			setEnded( ( count ) => count + 1 );
		}
		wasSaving.current = saving;
	}, [ saving ] );

	return ended;
}

/**
 * Says, before a post is published, where it stands with its accounts.
 *
 * Publishing a post in WordPress sends nothing by itself, which is easy to
 * forget, so the check before publishing says so, and that sharing is the
 * next step.
 *
 * @param {?Object[]} rows The rows of the account list; null while the post was never saved or cannot be seen.
 * @return {string} One or two sentences.
 */
export function reminder( rows ) {
	const shared = ( rows || [] ).filter( ( row ) => !! row.target );
	const drafts = shared.filter( ( row ) => row.state === 'draft' ).length;
	let stands = __(
		'This is not shared to any account yet.',
		'social-dispatch'
	);
	if ( drafts > 0 ) {
		stands = sprintf(
			/* translators: %d: number of accounts. */
			_n(
				'%d account is ticked and not shared yet.',
				'%d accounts are ticked and not shared yet.',
				drafts,
				'social-dispatch'
			),
			drafts
		);
	} else if ( shared.length > 0 ) {
		return sprintf(
			/* translators: %d: number of accounts. */
			_n(
				'Shared to %d account. Publishing changes nothing there.',
				'Shared to %d accounts. Publishing changes nothing there.',
				shared.length,
				'social-dispatch'
			),
			shared.length
		);
	}
	// Someone who may share nothing is not promised a next step.
	const mayShare = rows ? rows.some( isOpen ) : boot().canCompose;
	return mayShare
		? [
				stands,
				__(
					'Publishing does not share it: you can share it right after, in the next step.',
					'social-dispatch'
				),
			].join( ' ' )
		: stands;
}

/**
 * The ID of the editor notice about wording written for one account, so a later one replaces it.
 */
const WORDING_NOTICE = 'socdis-event-wording';

/**
 * Warns, after an event is saved, about accounts whose own wording did not follow the change.
 *
 * The editor saves without reloading, so the post's accounts are looked at
 * again each time a save ends, and a toast is raised when the server says
 * such wording needs a look. Its button opens the composer on that account.
 *
 * @param {Object} props        Component props.
 * @param {Object} props.share  The item and what the user chose (useShare).
 * @param {number} props.postId The post being edited.
 * @return {null} Nothing is drawn here; the editor shows the notice.
 */
export function WordingWatch( { share, postId } ) {
	const { createWarningNotice } = useDispatch( 'core/notices' );
	const targets = share.item ? share.item.targets : null;
	// The toast outlives the render that raised it, so its button asks for the newest state when it is pressed.
	const review = useEvent( share.review );

	useEffect( () => {
		const found = wordingToReview( targets );
		if ( ! found || ! firstSight( postId, found.token ) ) {
			return;
		}
		createWarningNotice( wordingMessage( found.accounts ), {
			id: WORDING_NOTICE,
			type: 'snackbar',
			explicitDismiss: true,
			actions: [
				{
					label: wordingAction(),
					onClick: () => review(),
				},
			],
		} );
	}, [ targets, postId, createWarningNotice, review ] );

	return null;
}

/**
 * Everything Social Dispatch adds to the editor of one post.
 *
 * A post that was never saved has no stable content to share yet, so its
 * accounts are loaded after the first save. After each later save they are
 * loaded again: the server approves and sends only what the screen has shown.
 *
 * @param {Object}  props        Component props.
 * @param {number}  props.postId The post being edited.
 * @param {boolean} props.isNew  Whether the post was never saved.
 * @return {Element} The sidebar, the summary row, the steps around publishing, the watch for wording a change left behind, and the composer while it is open.
 */
function Shared( { postId, isNew } ) {
	const saves = useSavesEnded();
	const share = useShare( postId, { enabled: ! isNew, refresh: saves } );
	const { openGeneralSidebar } = useDispatch( 'core/edit-post' );
	const { item, rows, composing } = share;
	const summary = summaryOf( item ? rows : null );

	return (
		<>
			<PluginSidebarMoreMenuItem target="socdis-sidebar">
				{ __( 'Social Dispatch', 'social-dispatch' ) }
			</PluginSidebarMoreMenuItem>
			<PluginSidebar
				name="socdis-sidebar"
				className="socdis-sidebar"
				title={ __( 'Social Dispatch', 'social-dispatch' ) }
				icon="share"
			>
				{ isNew ? (
					<PanelBody>
						<Notice status="info" isDismissible={ false }>
							{ __(
								'Save the post as a draft first. Then you can choose where to share it.',
								'social-dispatch'
							) }
						</Notice>
					</PanelBody>
				) : (
					<QuickShare share={ share } panels quiet={ composing } />
				) }
			</PluginSidebar>
			{ ( isNew || item ) && (
				<PluginPostStatusInfo className="socdis-summary-row">
					<span className="socdis-summary-row__label">
						{ __( 'Social', 'social-dispatch' ) }
					</span>
					<Button
						size="compact"
						variant="tertiary"
						onClick={ () => openGeneralSidebar( SIDEBAR ) }
						aria-label={ sprintf(
							/* translators: %s: where the post stands, such as "3 accounts, 1 not shared yet". */
							__(
								'Social: %s. Open Social Dispatch',
								'social-dispatch'
							),
							summary
						) }
					>
						{ summary }
					</Button>
				</PluginPostStatusInfo>
			) }
			{ ( isNew || item ) && (
				<PluginPrePublishPanel
					title={ __( 'Social Dispatch', 'social-dispatch' ) }
					initialOpen
				>
					<p className="socdis-publish-panel">
						{ reminder( item ? rows : null ) }
					</p>
				</PluginPrePublishPanel>
			) }
			{ ! isNew && item && rows.length > 0 && (
				<PluginPostPublishPanel
					title={
						item.is_event
							? __( 'Share this event', 'social-dispatch' )
							: __( 'Share this post', 'social-dispatch' )
					}
					initialOpen
				>
					<QuickShare share={ share } quiet={ composing } />
				</PluginPostPublishPanel>
			) }
			<WordingWatch share={ share } postId={ postId } />
			{ composing && <ComposerModal share={ share } /> }
		</>
	);
}

/**
 * Social Dispatch in the block editor.
 *
 * @return {Element} What the plugin adds for the post being edited, started again when the editor moves to another post.
 */
export function Root() {
	const { postId, isNew } = usePost();
	return (
		<Shared key={ postId } postId={ postId } isNew={ isNew || ! postId } />
	);
}

registerPlugin( 'social-dispatch', { render: Root } );
