/**
 * One account of an item in the side column of the edit screen: its state,
 * what is next for it, and the actions the current user may take.
 *
 * The most likely next step is one button; the others are under "More
 * actions". The list of actions comes from the server's permission checks
 * (docs/ARCHITECTURE.md, section 4.4).
 */

/**
 * WordPress dependencies
 */
import { Button, DropdownMenu, TextareaControl } from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { platformFacts } from '../api';
import { actionLabel, formatTime, stateLabel, toUtc } from '../labels';
import { Confirm } from './Confirm';
import { PlatformIcon } from './PlatformIcon';
import { SchedulePicker } from './SchedulePicker';

/**
 * The actions that can be the account's one main button, most likely first.
 */
export const PRIMARY_ORDER = [
	'approve',
	'send',
	'submit',
	'retry',
	'reschedule',
];

/**
 * The actions that cannot be undone or need a comment, so they ask first.
 */
const ASKS_FIRST = [ 'reject', 'delete', 'delete_and_repost' ];

/**
 * Splits the actions a user may take into the main one and the rest.
 *
 * Editing is not an action here: it happens in the account's tab.
 *
 * @param {string[]} actions The actions the API allows.
 * @return {{primary: string, others: string[]}} The main action (empty for none) and the others, in the API's order.
 */
export function splitActions( actions ) {
	const usable = actions.filter( ( action ) => action !== 'edit_content' );
	const primary =
		PRIMARY_ORDER.find( ( action ) => usable.includes( action ) ) || '';
	return {
		primary,
		others: usable.filter( ( action ) => action !== primary ),
	};
}

/**
 * Shows one account, and lets the user move it on.
 *
 * @param {Object}                                 props          Component props.
 * @param {Object}                                 props.target   The target, as the API returned it.
 * @param {boolean}                                props.changed  Whether this account posts its own text, link or media.
 * @param {boolean}                                props.busy     Whether a request is running.
 * @param {?() => void}                            props.onOpen   Called to show this account's version; null when it has none to show.
 * @param {(action: string, body: Object) => void} props.onAction Called to apply an action to the target.
 * @return {Element} The row.
 */
export function AccountRow( { target, changed, busy, onOpen, onAction } ) {
	const [ when, setWhen ] = useState( '' );
	const [ comment, setComment ] = useState( '' );
	const [ asking, setAsking ] = useState( '' );
	const facts = platformFacts( target.platform );
	const { primary, others } = splitActions(
		target.partial ? [] : target.actions || []
	);
	// A draft takes its time from the Send box, which publishes every draft at once.
	const takesTime =
		others.includes( 'reschedule' ) ||
		primary === 'reschedule' ||
		( target.state !== 'draft' &&
			[ primary, ...others ].includes( 'send' ) );
	const fieldId = `socdis-account-${ target.id ?? 'partial' }`;

	/**
	 * Starts an action. Reject, delete and delete-and-repost ask first,
	 * because they need a comment or cannot be undone.
	 *
	 * @param {string} action The action name.
	 * @return {void}
	 */
	const act = ( action ) => {
		if ( ASKS_FIRST.includes( action ) ) {
			setComment( '' );
			setAsking( action );
			return;
		}
		const body = {};
		if ( [ 'send', 'reschedule' ].includes( action ) && toUtc( when ) ) {
			body.scheduled_at = toUtc( when );
		}
		onAction( action, body );
	};

	/**
	 * Goes ahead with what the open dialog asked about.
	 *
	 * @return {void}
	 */
	const confirm = () => {
		const action = asking;
		setAsking( '' );
		if ( action === 'reject' ) {
			onAction( action, { comment } );
		} else if ( action === 'delete_and_repost' ) {
			onAction( action, { confirm: true } );
		} else {
			onAction( action, {} );
		}
	};

	/**
	 * Names an action on its button: "Schedule" in place of "Send" once a time is chosen.
	 *
	 * @param {string} action The action name.
	 * @return {string} The label.
	 */
	const label = ( action ) =>
		action === 'send' && when
			? __( 'Schedule', 'social-dispatch' )
			: actionLabel( action );

	return (
		<li className="socdis-account-row">
			<div className="socdis-account-row__head">
				<PlatformIcon platform={ target.platform } decorative />
				<span className="socdis-account-row__name">
					<strong>{ target.account_label }</strong>
					<span className="socdis-muted">
						{ target.platform_name || facts.name }
					</span>
				</span>
				<span
					className={ `socdis-state socdis-state--${ target.state }` }
				>
					{ stateLabel( target.state ) }
				</span>
			</div>
			{ target.partial ? (
				<p className="socdis-muted">
					{ __(
						'You can see that this account is included, but not its content.',
						'social-dispatch'
					) }
				</p>
			) : (
				<>
					{ target.rejection_comment && (
						<p className="socdis-account-row__warning">
							{ sprintf(
								/* translators: %s: the approver's comment. */
								__( 'Rejected: %s', 'social-dispatch' ),
								target.rejection_comment
							) }
						</p>
					) }
					{ target.last_error && (
						<p className="socdis-account-row__error">
							{ target.last_error }
						</p>
					) }
					<ul className="socdis-facts">
						{ target.scheduled_at && (
							<li>
								{ sprintf(
									/* translators: %s: date and time. */
									__( 'Scheduled for %s', 'social-dispatch' ),
									formatTime( target.scheduled_at )
								) }
							</li>
						) }
						{ target.author_name && (
							<li>
								{ sprintf(
									/* translators: %s: author name. */
									__( 'Author: %s', 'social-dispatch' ),
									target.author_name
								) }
							</li>
						) }
						{ Number.isInteger( target.deletes_left ) &&
							others.includes( 'delete' ) && (
								<li>
									{ sprintf(
										/* translators: %d: number of deletes. */
										_n(
											'This platform allows %d more delete today.',
											'This platform allows %d more deletes today.',
											target.deletes_left,
											'social-dispatch'
										),
										target.deletes_left
									) }
								</li>
							) }
						{ target.remote_url && (
							<li>
								<a
									href={ target.remote_url }
									target="_blank"
									rel="noreferrer noopener"
								>
									{ sprintf(
										/* translators: %s: platform name. */
										__( 'View on %s', 'social-dispatch' ),
										facts.name
									) }
								</a>
							</li>
						) }
					</ul>
					<p className="socdis-account-row__version">
						<span className="socdis-muted">
							{ changed
								? __(
										'Changed for this account.',
										'social-dispatch'
									)
								: __(
										'Posts the post’s own content.',
										'social-dispatch'
									) }
						</span>{ ' ' }
						{ onOpen && (
							<Button variant="link" onClick={ onOpen }>
								{ __(
									'Preview and change',
									'social-dispatch'
								) }
							</Button>
						) }
					</p>
					{ takesTime && (
						<SchedulePicker
							id={ `${ fieldId }-when` }
							value={ when }
							onChange={ setWhen }
						/>
					) }
					{ ( primary || others.length > 0 ) && (
						<div className="socdis-row socdis-row--tight">
							{ primary && (
								<Button
									__next40pxDefaultSize
									variant={
										[
											'approve',
											'send',
											'submit',
										].includes( primary )
											? 'primary'
											: 'secondary'
									}
									disabled={ busy }
									onClick={ () => act( primary ) }
								>
									{ label( primary ) }
								</Button>
							) }
							{ others.length > 0 && (
								<DropdownMenu
									icon="ellipsis"
									label={ sprintf(
										/* translators: %s: account label. */
										__(
											'More actions for %s',
											'social-dispatch'
										),
										target.account_label
									) }
									toggleProps={ {
										disabled: busy,
										__next40pxDefaultSize: true,
									} }
									controls={ others.map( ( action ) => ( {
										title: label( action ),
										isDestructive:
											ASKS_FIRST.includes( action ) &&
											action !== 'reject',
										onClick: () => act( action ),
									} ) ) }
								/>
							) }
						</div>
					) }
				</>
			) }
			{ asking === 'reject' && (
				<Confirm
					title={ __( 'Reject this post?', 'social-dispatch' ) }
					confirmLabel={ __( 'Reject', 'social-dispatch' ) }
					isDestructive
					disabled={ comment.trim() === '' }
					onConfirm={ confirm }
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
					onConfirm={ confirm }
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
									target.account_label
								)
							: sprintf(
									/* translators: %s: account label. */
									__(
										'This removes the live post from %s and sends it again as a new post. Likes, replies and links to the old post are lost.',
										'social-dispatch'
									),
									target.account_label
								) }
					</p>
				</Confirm>
			) }
		</li>
	);
}
