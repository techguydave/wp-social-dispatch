/**
 * The head of one account's details in the composer: its name, where it
 * stands, and what the reader can do about it.
 *
 * The step that is most likely next is a button; the rest is under "More
 * actions". Which actions exist comes from the server's permission checks
 * (docs/ARCHITECTURE.md, section 4.4), and the server checks again when one
 * is taken. Whatever cannot be undone, or needs a word of explanation, asks
 * first.
 *
 * @since 2.2.0
 */

/**
 * WordPress dependencies
 */
import {
	Button,
	DropdownMenu,
	MenuGroup,
	MenuItem,
	TextareaControl,
} from '@wordpress/components';
import { dateI18n } from '@wordpress/date';
import { useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { platformFacts } from '../api';
import { actionLabel, formatLocal, toUtc } from '../labels';
import { allows, asksOf, isOpen, statusOf } from '../share';
import { shapeOf } from './AccountFields';
import { RemoveConfirm } from './AccountList';
import { Confirm } from './Confirm';
import { Row } from './Layout';
import { PlatformIcon } from './PlatformIcon';
import { TimePicker } from './WhenRow';

/**
 * The states in which a post is on its platform, so a link to it leads somewhere.
 */
const LIVE = [ 'sent', 'syncing_edit', 'deleting', 'delete_failed' ];

/**
 * Asks for the reason, then rejects the post on every account where the reader may reject it (since 2.1.0).
 *
 * @param {Object}     props         Component props.
 * @param {Object}     props.share   The item and what the user chose (useShare).
 * @param {() => void} props.onClose Called when the dialog closes, whichever way.
 * @return {Element} The dialog.
 */
export function RejectAllDialog( { share, onClose } ) {
	const [ reason, setReason ] = useState( '' );
	const count = asksOf( share.rows ).rejectable.length;
	return (
		<Confirm
			title={ sprintf(
				/* translators: %d: number of accounts. */
				_n(
					'Reject this post on %d account?',
					'Reject this post on all %d accounts?',
					count,
					'social-dispatch'
				),
				count
			) }
			confirmLabel={ __( 'Reject', 'social-dispatch' ) }
			isDestructive
			disabled={ reason.trim() === '' }
			onConfirm={ () => {
				onClose();
				share.rejectAll( reason );
			} }
			onCancel={ onClose }
		>
			<p>
				{ __(
					'Each account goes back to its author as a draft, with your reason.',
					'social-dispatch'
				) }
			</p>
			<TextareaControl
				__nextHasNoMarginBottom
				label={ __(
					'Why is it rejected? The author sees this.',
					'social-dispatch'
				) }
				value={ reason }
				onChange={ setReason }
			/>
		</Confirm>
	);
}

/**
 * Asks when an approved or scheduled account should go out.
 *
 * @param {Object}                 props           Component props.
 * @param {Object}                 props.row       The account's row.
 * @param {(time: string) => void} props.onConfirm Called with the chosen time as "YYYY-MM-DDTHH:MM:SS" in the site's time zone; empty for at once.
 * @param {() => void}             props.onCancel  Called when the user backs out.
 * @return {Element} The dialog.
 */
function WhenDialog( { row, onConfirm, onCancel } ) {
	const planned = row.target.scheduled_at;
	// A time that is still to come is where the picker starts; the server takes "now" as well.
	const [ time, setTime ] = useState(
		planned && new Date( planned ).getTime() > Date.now()
			? dateI18n( 'Y-m-d\\TH:i:s', planned )
			: ''
	);
	return (
		<Confirm
			title={ sprintf(
				/* translators: %s: account label. */
				__( 'When should %s go out?', 'social-dispatch' ),
				row.name
			) }
			confirmLabel={
				time
					? __( 'Schedule', 'social-dispatch' )
					: __( 'Send now', 'social-dispatch' )
			}
			onConfirm={ () => onConfirm( time ) }
			onCancel={ onCancel }
		>
			<TimePicker
				title={
					time
						? formatLocal( time )
						: __( 'Immediately', 'social-dispatch' )
				}
				value={ time }
				onChange={ setTime }
				onNow={ () => setTime( '' ) }
			/>
		</Confirm>
	);
}

/**
 * The buttons and the menu that fit where an account stands.
 *
 * @param {Object} props       Component props.
 * @param {Object} props.share The item and what the user chose (useShare).
 * @param {Object} props.row   The account's row; its target is one the reader sees in full.
 * @return {?Element} The actions; nothing when the reader may take none.
 */
function Actions( { share, row } ) {
	const { target } = row;
	const { busy } = share;
	const [ asking, setAsking ] = useState( '' );
	const [ comment, setComment ] = useState( '' );
	const name = platformFacts( row.platform ).name;
	const { event } = shapeOf( target, share.editOf( target ) );

	/**
	 * Tells whether the server lets the reader take an action on this account.
	 *
	 * @param {string} action The action, as the API lists it.
	 * @return {boolean} True when allowed.
	 */
	const can = ( action ) => allows( row, action );

	/**
	 * Opens the dialog that asks before an action.
	 *
	 * @param {string} about What it asks about.
	 * @return {void}
	 */
	const ask = ( about ) => {
		setComment( '' );
		setAsking( about );
	};

	/**
	 * Draws a button of the head.
	 *
	 * @param {string}     label   Its words.
	 * @param {() => void} onClick What it does.
	 * @param {Object}     more    Further props of the button.
	 * @return {Element} The button.
	 */
	const button = ( label, onClick, more = {} ) => (
		<Button
			key={ label }
			size="compact"
			variant="secondary"
			disabled={ busy }
			accessibleWhenDisabled
			onClick={ onClick }
			{ ...more }
		>
			{ label }
		</Button>
	);

	const buttons = [];
	const items = [];
	const withdraw = {
		label: actionLabel( 'withdraw' ),
		onClick: () => share.act( target, 'withdraw' ),
	};

	if ( LIVE.includes( row.state ) && target.remote_url ) {
		buttons.push(
			<Button
				key="view"
				size="compact"
				variant="secondary"
				href={ target.remote_url }
				target="_blank"
				rel="noreferrer noopener"
				icon="external"
				iconPosition="right"
			>
				{ sprintf(
					/* translators: %s: platform name. */
					__( 'View on %s', 'social-dispatch' ),
					name
				) }
			</Button>
		);
	}

	switch ( row.state ) {
		case 'draft':
			// The one button of the bar shares every ticked account; this shares one of them alone.
			if ( can( 'send' ) ) {
				items.push( {
					label: share.when
						? __( 'Schedule this account only', 'social-dispatch' )
						: __( 'Share this account only', 'social-dispatch' ),
					onClick: () => share.act( target, 'send', share.timing() ),
				} );
			} else if ( can( 'submit' ) ) {
				items.push( {
					label: __( 'Submit this account only', 'social-dispatch' ),
					onClick: () =>
						share.act( target, 'submit', share.timing() ),
				} );
			}
			if ( can( 'remove' ) ) {
				items.push( {
					label: __( 'Remove from this post', 'social-dispatch' ),
					isDestructive: true,
					onClick: () =>
						row.custom
							? ask( 'remove' )
							: share.toggle( row, false ),
				} );
			}
			break;
		case 'pending_approval':
			if ( can( 'reject' ) ) {
				buttons.push(
					button(
						__( 'Reject…', 'social-dispatch' ),
						() => ask( 'reject' ),
						{ isDestructive: true }
					)
				);
			}
			if ( can( 'approve' ) ) {
				buttons.push(
					button( actionLabel( 'approve' ), () =>
						share.act( target, 'approve' )
					)
				);
			}
			if ( can( 'withdraw' ) ) {
				if ( buttons.length === 0 ) {
					buttons.push( button( withdraw.label, withdraw.onClick ) );
				} else {
					items.push( withdraw );
				}
			}
			if (
				can( 'reject' ) &&
				asksOf( share.rows ).rejectable.length > 1
			) {
				items.push( {
					label: __( 'Reject on every account…', 'social-dispatch' ),
					isDestructive: true,
					onClick: () => ask( 'reject_all' ),
				} );
			}
			break;
		case 'approved':
			if ( can( 'reschedule' ) ) {
				buttons.push(
					button( __( 'Schedule…', 'social-dispatch' ), () =>
						ask( 'when' )
					),
					button( __( 'Send now', 'social-dispatch' ), () =>
						share.act( target, 'reschedule' )
					)
				);
			}
			if ( can( 'withdraw' ) ) {
				items.push( withdraw );
			}
			break;
		case 'scheduled':
			if ( can( 'reschedule' ) ) {
				buttons.push(
					button( __( 'Reschedule…', 'social-dispatch' ), () =>
						ask( 'when' )
					)
				);
			}
			if ( can( 'unschedule' ) ) {
				items.push( {
					label: actionLabel( 'unschedule' ),
					onClick: () => share.act( target, 'unschedule' ),
				} );
			}
			if ( can( 'withdraw' ) ) {
				items.push( withdraw );
			}
			break;
		case 'failed':
			if ( can( 'retry' ) ) {
				buttons.push(
					button( actionLabel( 'retry' ), () =>
						share.act( target, 'retry' )
					)
				);
			}
			if ( can( 'withdraw' ) ) {
				if ( buttons.length === 0 ) {
					buttons.push( button( withdraw.label, withdraw.onClick ) );
				} else {
					items.push( withdraw );
				}
			}
			break;
		case 'delete_failed':
			if ( can( 'delete' ) ) {
				buttons.push(
					button(
						__( 'Try the delete again…', 'social-dispatch' ),
						() => ask( 'delete' ),
						{ isDestructive: true }
					)
				);
			}
			break;
		case 'sent':
			if ( can( 'edit_content' ) && share.liveEdit !== target.id ) {
				items.push( {
					label: event
						? __( 'Edit the live event', 'social-dispatch' )
						: __( 'Edit the live post', 'social-dispatch' ),
					onClick: () => share.startLiveEdit( target ),
				} );
			}
			if ( can( 'delete' ) ) {
				items.push( {
					label: sprintf(
						/* translators: %s: platform name. */
						__( 'Delete from %s…', 'social-dispatch' ),
						name
					),
					isDestructive: true,
					onClick: () => ask( 'delete' ),
				} );
			}
			if ( can( 'delete_and_repost' ) ) {
				items.push( {
					label: __( 'Delete and repost…', 'social-dispatch' ),
					isDestructive: true,
					onClick: () => ask( 'delete_and_repost' ),
				} );
			}
			break;
		default:
			break;
	}

	if ( buttons.length === 0 && items.length === 0 ) {
		return null;
	}

	return (
		<>
			<Row className="socdis-detail__actions">
				{ buttons }
				{ items.length > 0 && (
					<DropdownMenu
						icon="ellipsis"
						label={ sprintf(
							/* translators: %s: account label. */
							__( 'More actions for %s', 'social-dispatch' ),
							row.name
						) }
						toggleProps={ {
							size: 'compact',
							disabled: busy,
							accessibleWhenDisabled: true,
						} }
						popoverProps={ { placement: 'bottom-end' } }
					>
						{ ( { onClose } ) => (
							<MenuGroup>
								{ items.map( ( item ) => (
									<MenuItem
										key={ item.label }
										isDestructive={ !! item.isDestructive }
										onClick={ () => {
											onClose();
											item.onClick();
										} }
									>
										{ item.label }
									</MenuItem>
								) ) }
							</MenuGroup>
						) }
					</DropdownMenu>
				) }
			</Row>
			{ asking === 'reject' && (
				<Confirm
					title={ sprintf(
						/* translators: %s: account label. */
						__( 'Reject the post for %s?', 'social-dispatch' ),
						row.name
					) }
					confirmLabel={ actionLabel( 'reject' ) }
					isDestructive
					disabled={ comment.trim() === '' }
					onConfirm={ () => {
						setAsking( '' );
						share.act( target, 'reject', { comment } );
					} }
					onCancel={ () => setAsking( '' ) }
				>
					<TextareaControl
						__nextHasNoMarginBottom
						label={ __(
							'Why is it rejected? The author sees this.',
							'social-dispatch'
						) }
						value={ comment }
						onChange={ setComment }
					/>
				</Confirm>
			) }
			{ asking === 'reject_all' && (
				<RejectAllDialog
					share={ share }
					onClose={ () => setAsking( '' ) }
				/>
			) }
			{ asking === 'when' && (
				<WhenDialog
					row={ row }
					onConfirm={ ( time ) => {
						setAsking( '' );
						share.act(
							target,
							'reschedule',
							toUtc( time ) ? { scheduled_at: toUtc( time ) } : {}
						);
					} }
					onCancel={ () => setAsking( '' ) }
				/>
			) }
			{ asking === 'remove' && (
				<RemoveConfirm
					row={ row }
					onConfirm={ () => {
						setAsking( '' );
						share.toggle( row, false );
					} }
					onCancel={ () => setAsking( '' ) }
				/>
			) }
			{ ( asking === 'delete' || asking === 'delete_and_repost' ) && (
				<Confirm
					title={
						asking === 'delete'
							? __(
									'Delete the live post from the platform?',
									'social-dispatch'
								)
							: __(
									'Delete the live post and post it again?',
									'social-dispatch'
								)
					}
					confirmLabel={ actionLabel( asking ) }
					isDestructive
					onConfirm={ () => {
						const action = asking;
						setAsking( '' );
						share.act(
							target,
							action,
							action === 'delete_and_repost'
								? { confirm: true }
								: {}
						);
					} }
					onCancel={ () => setAsking( '' ) }
				>
					<p>
						{ asking === 'delete'
							? sprintf(
									/* translators: %s: account label. */
									__(
										'This removes the live post from %s. It cannot be undone; the post stays in WordPress.',
										'social-dispatch'
									),
									row.name
								)
							: sprintf(
									/* translators: %s: account label. */
									__(
										'This removes the live post from %s and sends it again as a new post. Likes, replies and links to the old post are lost.',
										'social-dispatch'
									),
									row.name
								) }
					</p>
				</Confirm>
			) }
		</>
	);
}

/**
 * What else is worth knowing about an account: who wrote its version, and how many deletes its platform still allows.
 *
 * @param {Object} row The account's row; its target is one the reader sees in full.
 * @return {string[]} One sentence each; empty when there is nothing to add.
 */
function factsOf( row ) {
	const { target } = row;
	const facts = [];
	if ( target.author_name ) {
		facts.push(
			sprintf(
				/* translators: %s: author name. */
				__( 'Author: %s', 'social-dispatch' ),
				target.author_name
			)
		);
	}
	if ( Number.isInteger( target.deletes_left ) && allows( row, 'delete' ) ) {
		facts.push(
			sprintf(
				/* translators: %d: number of deletes. */
				_n(
					'This platform allows %d more delete today.',
					'This platform allows %d more deletes today.',
					target.deletes_left,
					'social-dispatch'
				),
				target.deletes_left
			)
		);
	}
	return facts;
}

/**
 * The account's name, where it stands and its actions.
 *
 * @param {Object} props       Component props.
 * @param {Object} props.share The item and what the user chose (useShare).
 * @param {Object} props.row   The account's row.
 * @param {number} props.level The heading level that fits where the composer is shown.
 * @return {Element} The head.
 */
export function DetailHeader( { share, row, level = 3 } ) {
	const status = statusOf( row );
	const name = platformFacts( row.platform ).name;
	const full = !! row.target && ! row.target.partial;
	// A tick box already says whether a plain draft is included; anything else is worth words.
	const where =
		isOpen( row ) && status.tone === 'plain'
			? ''
			: status.full || status.text;
	const facts = full ? factsOf( row ) : [];
	const Name = `h${ level }`;
	return (
		<div className="socdis-detail__head">
			<div className="socdis-detail__who">
				<PlatformIcon
					platform={ row.platform }
					size={ 32 }
					decorative
				/>
				<div>
					<Name className="socdis-detail__name">{ row.name }</Name>
					<p className="socdis-note">
						{ name }
						{ where && (
							<>
								{ ' · ' }
								<span
									className={ `socdis-tone is-${ status.tone }` }
								>
									{ where }
								</span>
							</>
						) }
					</p>
					{ facts.length > 0 && (
						<p className="socdis-note socdis-note--small">
							{ facts.join( ' ' ) }
						</p>
					) }
				</div>
			</div>
			{ full && <Actions share={ share } row={ row } /> }
		</div>
	);
}
