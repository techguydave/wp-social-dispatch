/**
 * The accounts of a post, as one list for every place a post is shared from:
 * the block editor's sidebar, the box on a classic edit screen and the
 * composer.
 *
 * First come the accounts the post is on its way to or out on, each with a
 * sign for where it stands. Then the accounts that can still be chosen, each
 * with a tick box: ticking one adds it to the post as a draft, unticking it
 * takes the draft off again. A click on an account opens its details.
 *
 * The API decides what is listed and what can be ticked
 * (docs/ARCHITECTURE.md, section 4.4).
 *
 * @since 2.2.0
 */

/**
 * WordPress dependencies
 */
import {
	BaseControl,
	Button,
	CheckboxControl,
	Icon,
	VisuallyHidden,
} from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { GLYPHS, allows, isOpen, statusOf } from '../share';
import { Confirm } from './Confirm';
import { Stack } from './Layout';
import { PlatformIcon } from './PlatformIcon';

/**
 * Asks before an account is taken off a post together with what was written for it.
 *
 * @param {Object}     props           Component props.
 * @param {Object}     props.row       The account's row.
 * @param {() => void} props.onConfirm Called when the user goes ahead.
 * @param {() => void} props.onCancel  Called when the user backs out.
 * @return {Element} The dialog.
 */
export function RemoveConfirm( { row, onConfirm, onCancel } ) {
	return (
		<Confirm
			title={ sprintf(
				/* translators: %s: account label. */
				__( 'Remove %s from this post?', 'social-dispatch' ),
				row.name
			) }
			confirmLabel={ __( 'Remove', 'social-dispatch' ) }
			isDestructive
			onConfirm={ onConfirm }
			onCancel={ onCancel }
		>
			<p>
				{ __(
					'What you changed for this account is lost. Nothing was sent to it yet.',
					'social-dispatch'
				) }
			</p>
		</Confirm>
	);
}

/**
 * One account in the list: a tick box while it can still be chosen, otherwise
 * a sign for where it stands, and a button that opens its details.
 *
 * @param {Object}                props          Component props.
 * @param {Object}                props.share    The item and what the user chose (useShare).
 * @param {Object}                props.row      The account's row.
 * @param {boolean}               props.current  Whether its details are showing beside the list.
 * @param {boolean}               props.chevron  Whether to hint that the row opens something elsewhere.
 * @param {(row: Object) => void} props.onOpen   Called to open its details.
 * @param {(on: boolean) => void} props.onToggle Called when the tick box changes.
 * @return {Element} The row.
 */
function AccountRow( { share, row, current, chevron, onOpen, onToggle } ) {
	const status = statusOf( row );
	// A draft can be unticked only where the server says it may be removed.
	const tickable =
		isOpen( row ) && ( row.state === 'none' || allows( row, 'remove' ) );
	return (
		<li className="socdis-dest">
			{ tickable ? (
				<CheckboxControl
					__nextHasNoMarginBottom
					className="socdis-dest__tick"
					checked={ share.ticked( row ) }
					onChange={ onToggle }
					aria-label={ sprintf(
						/* translators: %s: account label. */
						__( 'Share to %s', 'social-dispatch' ),
						row.name
					) }
				/>
			) : (
				<span
					className={ `socdis-dest__glyph is-${ status.tone }` }
					aria-hidden="true"
				>
					<Icon icon={ GLYPHS[ row.state ] || 'minus' } size={ 20 } />
				</span>
			) }
			<Button
				className="socdis-dest__open"
				onClick={ () => onOpen( row ) }
				aria-current={ current ? 'true' : undefined }
			>
				<PlatformIcon
					platform={ row.platform }
					size={ 24 }
					decorative
				/>
				<span className="socdis-dest__text">
					<span className="socdis-dest__name">{ row.name }</span>
					<span
						className={ `socdis-dest__status is-${ status.tone }` }
					>
						{ status.full ? (
							<>
								<VisuallyHidden>{ status.full }</VisuallyHidden>
								<span aria-hidden="true">{ status.text }</span>
							</>
						) : (
							status.text
						) }
					</span>
				</span>
				{ chevron && (
					<Icon
						className="socdis-dest__chevron"
						icon="arrow-right-alt2"
						size={ 16 }
					/>
				) }
			</Button>
		</li>
	);
}

/**
 * The accounts of a post.
 *
 * @param {Object}                props          Component props.
 * @param {Object}                props.share    The item and what the user chose (useShare).
 * @param {?string}               props.current  The key of the account whose details are showing beside the list; null where none are.
 * @param {boolean}               props.chevrons Whether rows hint that they open something elsewhere.
 * @param {(row: Object) => void} props.onOpen   Called to open an account's details.
 * @return {Element} The list.
 */
export function AccountList( {
	share,
	current = null,
	chevrons = false,
	onOpen,
} ) {
	const [ asking, setAsking ] = useState( null );
	const shared = share.rows.filter( ( row ) => ! isOpen( row ) );
	const open = share.rows.filter( isOpen );
	const asked = share.rows.find( ( row ) => row.key === asking ) || null;

	/**
	 * Draws one account.
	 *
	 * @param {Object} row The account's row.
	 * @return {Element} The row.
	 */
	const draw = ( row ) => (
		<AccountRow
			key={ row.key }
			share={ share }
			row={ row }
			current={ current === row.key }
			chevron={ chevrons }
			onOpen={ onOpen }
			onToggle={ ( on ) => {
				// What was written for one account goes with its draft, so that asks first.
				if ( ! on && row.custom ) {
					setAsking( row.key );
				} else {
					share.toggle( row, on );
				}
			} }
		/>
	);

	return (
		<Stack className="socdis-dests">
			{ shared.length > 0 && (
				<ul
					className="socdis-dests__group"
					aria-label={ __( 'Shared to', 'social-dispatch' ) }
				>
					{ shared.map( draw ) }
				</ul>
			) }
			{ open.length > 0 && (
				<fieldset className="socdis-dests__pick">
					<BaseControl.VisualLabel as="legend">
						{ shared.length > 0
							? __( 'Also share to', 'social-dispatch' )
							: __( 'Share to', 'social-dispatch' ) }
					</BaseControl.VisualLabel>
					<ul className="socdis-dests__group">
						{ open.map( draw ) }
					</ul>
				</fieldset>
			) }
			{ asked && (
				<RemoveConfirm
					row={ asked }
					onConfirm={ () => {
						setAsking( null );
						share.toggle( asked, false );
					} }
					onCancel={ () => setAsking( null ) }
				/>
			) }
		</Stack>
	);
}
