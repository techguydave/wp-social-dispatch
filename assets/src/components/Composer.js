/**
 * The composer: everything about sharing one post, in one place.
 *
 * The accounts are listed on the left; what the chosen one posts is in the
 * middle; how it will look there is on the right. One bar at the bottom holds
 * the time and the one button. The same composer is the page of a post on
 * Social Posts, the edit screen of a social post, and the dialog that opens
 * over a post's or an event's own edit screen, so sharing never leads away
 * from what is being edited.
 *
 * The state behind it is useShare.js. Where the composer is a dialog, the
 * short list beside the editor draws the same state.
 *
 * @since 2.2.0
 */

/**
 * WordPress dependencies
 */
import { Button, Icon, Modal, Notice, Spinner } from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { asksOf, isOpen, plan } from '../share';
import { DetailHeader, RejectAllDialog } from './AccountDetail';
import { AccountFields, AccountPreview } from './AccountFields';
import { AccountList } from './AccountList';
import { ItemNotices, ShareNotice } from './Attention';
import { Confirm } from './Confirm';
import { Row, Stack } from './Layout';
import { PostFields, PostPreview } from './PostFields';
import { NoAccounts, onlyLooks, viewerText } from './QuickShare';
import { useShare } from './useShare';
import { WhenRow } from './WhenRow';

/**
 * The key under which the composer shows what the post gives every account, instead of one account.
 *
 * @since 2.3.0
 *
 * @type {string}
 */
const POST = 'post';

/**
 * The bar with the time and the one button, or, for someone the post waits
 * for, the buttons that approve and reject it.
 *
 * @param {Object} props       Component props.
 * @param {Object} props.share The item and what the user chose (useShare).
 * @return {Element} The bar.
 */
export function ShareBar( { share } ) {
	const { rows, when, setWhen, dirty, busy, canSave, canStore } = share;
	const [ rejecting, setRejecting ] = useState( false );
	const [ going, setGoing ] = useState( false );
	const todo = plan( rows, when );
	const asks = asksOf( rows );
	const anyOpen = rows.some( isOpen );
	// With nothing of the reader's own to share, the bar is about what waits for them.
	const approving = asks.all.length > 0 && ! todo.enabled;

	let line = todo.line;
	if ( dirty ) {
		line = share.needsAccount
			? __( 'Tick an account to save this post.', 'social-dispatch' )
			: __( 'You have unsaved changes.', 'social-dispatch' );
	} else if ( approving ) {
		line = sprintf(
			/* translators: %d: number of accounts. */
			_n(
				'%d account is waiting for your approval.',
				'%d accounts are waiting for your approval.',
				asks.all.length,
				'social-dispatch'
			),
			asks.all.length
		);
	} else if ( ! anyOpen ) {
		line = onlyLooks( rows ) && rows.length > 0 ? viewerText() : '';
	} else if ( todo.note ) {
		line = `${ todo.line } ${ todo.note }`;
	}

	return (
		<div className="socdis-bar">
			<p className="socdis-note socdis-bar__line" aria-live="polite">
				{ line }
			</p>
			<Row className="socdis-bar__buttons" gap={ 3 }>
				{ ! approving && anyOpen && (
					<WhenRow
						value={ when }
						onChange={ setWhen }
						disabled={ busy }
						placement="top-end"
						inline
					/>
				) }
				{ canSave && (
					<Button
						__next40pxDefaultSize
						variant="secondary"
						disabled={ busy || ! canStore }
						accessibleWhenDisabled
						onClick={ share.save }
					>
						{ __( 'Save', 'social-dispatch' ) }
					</Button>
				) }
				{ approving && asks.rejectable.length > 0 && (
					<Button
						__next40pxDefaultSize
						variant="secondary"
						isDestructive
						disabled={ busy }
						accessibleWhenDisabled
						onClick={ () => setRejecting( true ) }
					>
						{ asks.rejectable.length > 1
							? __( 'Reject all…', 'social-dispatch' )
							: __( 'Reject…', 'social-dispatch' ) }
					</Button>
				) }
				{ approving && asks.approvable.length > 0 && (
					<Button
						__next40pxDefaultSize
						variant="primary"
						disabled={ busy }
						accessibleWhenDisabled
						onClick={ share.approveAll }
					>
						{ asks.approvable.length > 1
							? sprintf(
									/* translators: %d: number of accounts. */
									__( 'Approve all %d', 'social-dispatch' ),
									asks.approvable.length
								)
							: __( 'Approve', 'social-dispatch' ) }
					</Button>
				) }
				{ ! approving && anyOpen && (
					<Button
						__next40pxDefaultSize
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
				) }
			</Row>
			{ rejecting && (
				<RejectAllDialog
					share={ share }
					onClose={ () => setRejecting( false ) }
				/>
			) }
		</div>
	);
}

/**
 * Says that the post, or what was left of it, is no longer the reader's to see.
 *
 * @param {Object} props       Component props.
 * @param {Object} props.share The item and what the user chose (useShare).
 * @return {Element} The outcome of what led here, and the notice.
 */
function Hidden( { share } ) {
	return (
		<Stack className="socdis-app socdis-composer__hidden" gap={ 3 }>
			<ShareNotice share={ share } />
			<Notice status="warning" isDismissible={ false }>
				{ __(
					'There is nothing here that you are allowed to see.',
					'social-dispatch'
				) }
			</Notice>
		</Stack>
	);
}

/**
 * What the middle and the right of the composer show for the chosen account.
 *
 * @param {Object}  props       Component props.
 * @param {Object}  props.share The item and what the user chose (useShare).
 * @param {?Object} props.row   The chosen account's row; null for the post itself.
 * @param {number}  props.level The heading level of the account's name.
 * @return {{main: Element, preview: ?Element}} The two columns.
 */
function columnsFor( { share, row, level } ) {
	if ( ! row ) {
		if ( share.editsText || share.editsMedia ) {
			return {
				main: <PostFields share={ share } />,
				preview: <PostPreview share={ share } />,
			};
		}
		return { main: <NoAccounts />, preview: null };
	}
	const head = <DetailHeader share={ share } row={ row } level={ level } />;
	if ( ! row.target ) {
		return {
			main: (
				<>
					{ head }
					<p className="socdis-note">
						{ __(
							'Not shared to this account. Tick it in the list to add it; you can then change what it posts.',
							'social-dispatch'
						) }
					</p>
				</>
			),
			preview: (
				<p className="socdis-note">
					{ share.item.is_event
						? __(
								'Tick the account to see how the event will look there.',
								'social-dispatch'
							)
						: __(
								'Tick the account to see how the post will look there.',
								'social-dispatch'
							) }
				</p>
			),
		};
	}
	if ( row.target.partial ) {
		return {
			main: (
				<>
					{ head }
					<p className="socdis-note">
						{ __(
							'You can see that this account is included, but not its content.',
							'social-dispatch'
						) }
					</p>
				</>
			),
			preview: null,
		};
	}
	return {
		main: (
			<>
				{ head }
				<AccountFields
					key={ row.target.id }
					share={ share }
					target={ row.target }
				/>
			</>
		),
		preview: <AccountPreview share={ share } target={ row.target } />,
	};
}

/**
 * The composer.
 *
 * @param {Object}  props         Component props.
 * @param {Object}  props.share   The item and what the user chose (useShare); its item is loaded.
 * @param {boolean} props.inModal Whether it fills a dialog, which scrolls each column by itself.
 * @return {Element} The composer.
 */
export function Composer( { share, inModal = false } ) {
	const { rows, selected, setSelected } = share;
	// A post written for social accounts has a text of its own, which every account takes; since 2.3.0 every post its user may edit has media for every account too.
	const hasPost = share.editsText || share.editsMedia;
	const chosen = rows.find( ( row ) => row.key === selected ) || null;
	// Without a choice, a social post opens on its own text; a shared post on the first account it is shared to, or where it is shared to none yet, the first that can be ticked.
	const first = rows.find( ( row ) => !! row.target ) || rows[ 0 ] || null;
	const onPost =
		hasPost && ( selected === POST || ( ! chosen && share.editsText ) );
	const shown = onPost ? null : chosen || first;
	const { main, preview } = columnsFor( {
		share,
		row: shown,
		level: inModal ? 2 : 3,
	} );

	return (
		<div
			className={ `socdis-app socdis-composer${
				inModal ? ' is-modal' : ''
			}` }
		>
			<div className="socdis-composer__notices">
				<ShareNotice share={ share } />
				<ItemNotices share={ share } />
			</div>
			<div className="socdis-composer__body">
				<div className="socdis-composer__list">
					{ hasPost && (
						<ul className="socdis-dests__group socdis-composer__post">
							<li className="socdis-dest">
								<Button
									className="socdis-dest__open"
									onClick={ () => setSelected( POST ) }
									aria-current={ shown ? undefined : 'true' }
								>
									<Icon icon="edit" size={ 24 } />
									<span className="socdis-dest__text">
										<span className="socdis-dest__name">
											{ __(
												'The post',
												'social-dispatch'
											) }
										</span>
										<span className="socdis-dest__status is-plain">
											{ share.editsText
												? __(
														'Text and media for every account',
														'social-dispatch'
													)
												: __(
														'Media for every account',
														'social-dispatch'
													) }
										</span>
									</span>
								</Button>
							</li>
						</ul>
					) }
					<AccountList
						share={ share }
						current={ shown ? shown.key : null }
						onOpen={ ( row ) => setSelected( row.key ) }
					/>
					{ hasPost && rows.length === 0 && <NoAccounts /> }
				</div>
				<div className="socdis-composer__main">{ main }</div>
				<div className="socdis-composer__preview">{ preview }</div>
			</div>
			<ShareBar share={ share } />
		</div>
	);
}

/**
 * The composer in a dialog over an edit screen.
 *
 * Closing it with something unsaved asks first, and then drops what was
 * typed: nothing may stay behind that a later press of "Share" beside the
 * editor would store unseen.
 *
 * @param {Object} props       Component props.
 * @param {Object} props.share The item and what the user chose (useShare).
 * @return {Element} The dialog.
 */
export function ComposerModal( { share } ) {
	const [ leaving, setLeaving ] = useState( false );
	const { item } = share;
	let title = __( 'Share this post', 'social-dispatch' );
	if ( share.itemTitle ) {
		title = sprintf(
			/* translators: %s: title of the post being shared. */
			__( 'Share “%s”', 'social-dispatch' ),
			share.itemTitle
		);
	} else if ( item && item.is_event ) {
		title = __( 'Share this event', 'social-dispatch' );
	}

	return (
		<Modal
			className="socdis-composer-modal"
			title={ title }
			size="fill"
			onRequestClose={ () =>
				share.dirty ? setLeaving( true ) : share.stopComposing()
			}
		>
			{ item ? (
				<Composer share={ share } inModal />
			) : (
				<Hidden share={ share } />
			) }
			{ leaving && (
				<Confirm
					title={ __( 'Close without saving?', 'social-dispatch' ) }
					confirmLabel={ __(
						'Close without saving',
						'social-dispatch'
					) }
					isDestructive
					onConfirm={ () => {
						setLeaving( false );
						share.discard();
						share.stopComposing();
					} }
					onCancel={ () => setLeaving( false ) }
				>
					<p>
						{ __(
							'What you changed since the last save is lost.',
							'social-dispatch'
						) }
					</p>
				</Confirm>
			) }
		</Modal>
	);
}

/**
 * The composer as a page: a post opened from Social Posts, and the edit
 * screen of a social post.
 *
 * @param {Object}                    props         Component props.
 * @param {number}                    props.itemId  The WordPress post ID of the item.
 * @param {?(item: Object) => void}   props.onSaved Called with the item after each change that was stored.
 * @param {?(dirty: boolean) => void} props.onDirty Called when unsaved changes appear or are gone.
 * @return {Element} The page.
 */
export function ComposerPage( { itemId, onSaved = null, onDirty = null } ) {
	const share = useShare( itemId, { onSaved, onDirty } );
	const { item } = share;
	if ( item === null ) {
		return <Spinner />;
	}
	if ( item === false ) {
		return <Hidden share={ share } />;
	}
	return (
		<>
			{ item.kind === 'attached' && (
				<Row
					className="socdis-composer-page__head"
					align="baseline"
					gap={ 3 }
				>
					<h2 className="socdis-composer-page__title">
						{ sprintf(
							/* translators: %s: title of the post being shared. */
							__( 'Share “%s”', 'social-dispatch' ),
							item.title || __( '(no title)', 'social-dispatch' )
						) }
					</h2>
					{ item.source_edit_url && (
						<a href={ item.source_edit_url }>
							{ item.is_event
								? __( 'Edit the event', 'social-dispatch' )
								: __( 'Edit the post', 'social-dispatch' ) }
						</a>
					) }
				</Row>
			) }
			<Composer share={ share } />
		</>
	);
}
