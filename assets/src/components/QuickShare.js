/**
 * The short way to share a post, for narrow places: the block editor's
 * sidebar, the step after publishing and the box on a classic edit screen.
 *
 * It answers three questions and no more: where (the account list), when (the
 * "When" row) and go (one button, which reads "Share now", "Schedule" or
 * "Submit for approval" by what pressing it does). Whatever needs more room,
 * such as wording for one account or a preview, opens in the composer.
 *
 * @since 2.2.0
 */

/**
 * WordPress dependencies
 */
import { Button, Notice, PanelBody, Spinner } from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { boot } from '../api';
import { canAct, isOpen, plan } from '../share';
import { AccountList } from './AccountList';
import { Attention, ItemNotices, ShareNotice } from './Attention';
import { Stack } from './Layout';
import { WhenRow } from './WhenRow';

/**
 * Says that the reader may look but not share.
 *
 * @return {string} One sentence.
 */
export function viewerText() {
	return __(
		'You can see where this is shared. Sharing it needs more rights.',
		'social-dispatch'
	);
}

/**
 * Tells whether the reader can only look: they may not write social posts, tick an account or do anything with one.
 *
 * @param {Object[]} rows The rows of the account list.
 * @return {boolean} True for a reader who can only look.
 */
export function onlyLooks( rows ) {
	return ! boot().canCompose && ! canAct( rows );
}

/**
 * Says that there is no account the reader could share to, and what to do about it.
 *
 * @return {Element} One or two sentences, with a link to Settings for someone who manages them.
 */
export function NoAccounts() {
	return (
		<p className="socdis-note">
			{ __(
				'There is no account you may share this to. Ask an administrator for the Create right on an account.',
				'social-dispatch'
			) }{ ' ' }
			{ boot().manageSettings && (
				<a href={ boot().urls.accounts }>
					{ __( 'Open Settings', 'social-dispatch' ) }
				</a>
			) }
		</p>
	);
}

/**
 * When, and the one button.
 *
 * @param {Object} props       Component props.
 * @param {Object} props.share The item and what the user chose (useShare).
 * @return {?Element} The section; nothing when no account can be ticked.
 */
function QuickBar( { share } ) {
	const { rows, when, setWhen, busy } = share;
	const [ going, setGoing ] = useState( false );
	if ( ! rows.some( isOpen ) ) {
		return onlyLooks( rows ) ? (
			<p className="socdis-note">{ viewerText() }</p>
		) : null;
	}
	const todo = plan( rows, when );
	return (
		<Stack className="socdis-quick__bar" gap={ 3 }>
			<WhenRow value={ when } onChange={ setWhen } disabled={ busy } />
			<Button
				__next40pxDefaultSize
				className="socdis-quick__go"
				variant="primary"
				disabled={ busy || ! todo.enabled }
				accessibleWhenDisabled
				isBusy={ going }
				onClick={ async () => {
					setGoing( true );
					await share.shareAll();
					setGoing( false );
				} }
			>
				{ todo.label }
			</Button>
			{ ( ! todo.enabled || todo.note ) && (
				<p className="socdis-note socdis-note--small">
					{ todo.enabled ? todo.note : todo.line }
				</p>
			) }
		</Stack>
	);
}

/**
 * The short share.
 *
 * @param {Object}  props        Component props.
 * @param {Object}  props.share  The item and what the user chose (useShare).
 * @param {boolean} props.panels Whether to draw the block editor's panel sections, for the sidebar.
 * @param {boolean} props.quiet  Whether the outcome of an action is shown elsewhere at the moment (the composer is open over this), so it is not said twice.
 * @return {Element} The accounts, the time and the button.
 */
export function QuickShare( { share, panels = false, quiet = false } ) {
	const { item, rows } = share;

	/**
	 * Lays out the two sections: as panels of the sidebar, or stacked.
	 *
	 * @param {Element}  first  What needs attention, and the accounts.
	 * @param {?Element} second The time and the button.
	 * @return {Element} The short share.
	 */
	const frame = ( first, second = null ) =>
		panels ? (
			<div className="socdis-app socdis-quick">
				<PanelBody>{ first }</PanelBody>
				{ second && <PanelBody>{ second }</PanelBody> }
			</div>
		) : (
			<Stack className="socdis-app socdis-quick">
				{ first }
				{ second }
			</Stack>
		);

	if ( item === null ) {
		return frame( <Spinner /> );
	}
	if ( item === false ) {
		return frame(
			<Stack gap={ 3 }>
				{ ! quiet && <ShareNotice share={ share } /> }
				<Notice status="warning" isDismissible={ false }>
					{ __(
						'There is nothing here that you are allowed to see.',
						'social-dispatch'
					) }
				</Notice>
			</Stack>
		);
	}

	const open = ( row ) => share.compose( row.key );
	const bar = <QuickBar share={ share } />;
	return frame(
		<Stack>
			{ ! quiet && <ShareNotice share={ share } /> }
			<ItemNotices share={ share } />
			<Attention share={ share } onOpen={ open } />
			{ rows.length > 0 ? (
				<AccountList share={ share } chevrons onOpen={ open } />
			) : (
				<NoAccounts />
			) }
		</Stack>,
		rows.some( isOpen ) || ( rows.length > 0 && onlyLooks( rows ) )
			? bar
			: null
	);
}
