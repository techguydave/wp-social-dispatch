/**
 * One target of an item: its account, state, content and the actions the
 * current user may take.
 *
 * The API decides what is shown. A target the user may not view arrives with
 * only its account label, platform and state (docs/ARCHITECTURE.md, section
 * 4.4), and the list of actions comes from the server's permission checks.
 *
 * What the user types is held by the item panel, not here, so that one Save
 * button stores the whole item.
 */

/**
 * WordPress dependencies
 */
import {
	Button,
	Card,
	CardBody,
	CardHeader,
	Notice,
	TextControl,
	TextareaControl,
} from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { platformFacts } from '../api';
import {
	actionLabel,
	formatTime,
	stateLabel,
	textLength,
	toUtc,
} from '../labels';
import { Confirm } from './Confirm';
import { PlatformIcon } from './PlatformIcon';
import { Preview } from './Preview';
import { SchedulePicker } from './SchedulePicker';

/**
 * Opens the Media Library and resolves with the chosen attachments.
 *
 * Media comes only from the Media Library, by attachment ID (threat 16).
 *
 * @return {Promise<Object[]>} The chosen attachments, each with `id`, `thumb`, `title`, `mime` and `alt`; empty when the library is not available or nothing was chosen.
 */
export function pickMedia() {
	return new Promise( ( resolve ) => {
		if ( ! window.wp || ! window.wp.media ) {
			resolve( [] );
			return;
		}
		const frame = window.wp.media( {
			title: __( 'Choose media', 'social-dispatch' ),
			multiple: true,
			library: { type: [ 'image', 'video' ] },
		} );
		frame.on( 'select', () =>
			resolve(
				frame
					.state()
					.get( 'selection' )
					.map( ( attachment ) => {
						const data = attachment.toJSON();
						return {
							id: data.id,
							thumb:
								data.sizes?.thumbnail?.url ||
								data.sizes?.medium?.url ||
								( data.type === 'image' ? data.url : '' ) ||
								data.icon ||
								'',
							title: data.title || data.filename || '',
							mime: data.mime || '',
							alt: data.alt || '',
						};
					} )
			)
		);
		frame.open();
	} );
}

/**
 * Reads what a target overrides, out of what the API returned.
 *
 * `null` for a field means the target uses the item's own content there.
 *
 * @param {Object} target The target, as the API returned it.
 * @return {{text: ?string, link: ?string, media: ?number[]}} The overridden fields.
 */
export function storedEdit( target ) {
	const override = target.override || {};
	return {
		text: typeof override.text === 'string' ? override.text : null,
		link: typeof override.link === 'string' ? override.link : null,
		media: Array.isArray( override.media ) ? override.media : null,
	};
}

/**
 * Builds the override to store for a target from what the user chose.
 *
 * Fields left at `null` are left out, so they keep following the item.
 *
 * @param {Object} target The target, as the API returned it.
 * @param {Object} edit   The overridden fields, as `storedEdit()` shapes them.
 * @return {Object} The override for `POST /targets/{id}`.
 */
export function overrideFor( target, edit ) {
	const override = {};
	// Alternative texts are not edited here; they stay as they are stored.
	if ( target.override && target.override.alt ) {
		override.alt = target.override.alt;
	}
	[ 'text', 'link', 'media' ].forEach( ( field ) => {
		if ( edit[ field ] !== null ) {
			override[ field ] = edit[ field ];
		}
	} );
	return override;
}

/**
 * Shows how much of a platform's text limit is used.
 *
 * @param {Object} props          Component props.
 * @param {string} props.platform The platform slug.
 * @param {string} props.text     The text.
 * @return {?Element} The counter; nothing for a platform without a known limit.
 */
export function Counter( { platform, text } ) {
	const facts = platformFacts( platform );
	if ( ! facts.text_limit ) {
		return null;
	}
	const length = textLength( text, facts.text_unit );
	const over = length > facts.text_limit;
	return (
		<span
			className={ `socdis-counter${ over ? ' socdis-counter--over' : '' }` }
		>
			{ over
				? sprintf(
						/* translators: 1: length of the text, 2: longest text the platform allows, 3: platform name. */
						__(
							'%1$d of %2$d: too long for %3$s',
							'social-dispatch'
						),
						length,
						facts.text_limit,
						facts.name
					)
				: sprintf(
						/* translators: 1: length of the text, 2: longest text the platform allows. */
						__( '%1$d of %2$d', 'social-dispatch' ),
						length,
						facts.text_limit
					) }
		</span>
	);
}

/**
 * Shows a target and lets the user edit and move it.
 *
 * @param {Object}                                 props            Component props.
 * @param {Object}                                 props.target     The target, as the API returned it.
 * @param {Object}                                 props.edit       The fields overridden for this account, as `storedEdit()` shapes them.
 * @param {?string}                                props.itemText   The item's text as typed so far, when it is edited on the same screen; otherwise null.
 * @param {Object}                                 props.mediaInfo  What is known about attachments, by ID.
 * @param {boolean}                                props.busy       Whether a request is running.
 * @param {(change: Object) => void}               props.onEdit     Called with the overridden fields that changed.
 * @param {(items: Object[]) => void}              props.onMedia    Called with attachments the user picked, so they can be shown.
 * @param {(action: string, body: Object) => void} props.onAction   Called to apply an action to the target.
 * @param {() => void}                             props.onSaveLive Called to store the edit of a live post.
 * @return {Element} The card.
 */
export function TargetCard( {
	target,
	edit,
	itemText,
	mediaInfo,
	busy,
	onEdit,
	onMedia,
	onAction,
	onSaveLive,
} ) {
	const [ when, setWhen ] = useState( '' );
	const [ comment, setComment ] = useState( '' );
	const [ asking, setAsking ] = useState( '' );
	const [ preview, setPreview ] = useState( false );
	const facts = platformFacts( target.platform );

	const header = (
		<CardHeader>
			<span className="socdis-target__account">
				<PlatformIcon platform={ target.platform } decorative />
				<strong>{ target.account_label }</strong>
				<span className="socdis-muted">
					{ target.platform_name || facts.name }
				</span>
			</span>
			<span className={ `socdis-state socdis-state--${ target.state }` }>
				{ stateLabel( target.state ) }
			</span>
		</CardHeader>
	);

	if ( target.partial ) {
		return (
			<Card className="socdis-target" size="small">
				{ header }
				<CardBody>
					<p className="socdis-muted">
						{ __(
							'You can see that this account is included, but not its content.',
							'social-dispatch'
						) }
					</p>
				</CardBody>
			</Card>
		);
	}

	const actions = target.actions || [];
	const canEdit = actions.includes( 'edit_content' );
	// A live post keeps the media it was sent with: no platform lets it be swapped, and the server ignores it.
	const live = target.state === 'sent';
	const inherited = target.inherited || { text: '', link: '', media: [] };
	const inheritedText = itemText ?? inherited.text;
	const text = edit.text ?? inheritedText;
	const link = edit.link ?? inherited.link;
	const media = edit.media ?? inherited.media ?? [];
	const mediaItems = media.map(
		( id ) => mediaInfo[ id ] || { id, thumb: '', title: `#${ id }` }
	);
	const dirty =
		JSON.stringify( edit ) !== JSON.stringify( storedEdit( target ) );

	/**
	 * Starts an action. Reject, delete and delete-and-repost ask first,
	 * because they need a comment or cannot be undone.
	 *
	 * @param {string} action The action name.
	 * @return {void}
	 */
	const act = ( action ) => {
		if ( [ 'reject', 'delete', 'delete_and_repost' ].includes( action ) ) {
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

	const takesTime =
		actions.includes( 'send' ) || actions.includes( 'reschedule' );
	const fieldId = `socdis-target-${ target.id }`;

	return (
		<Card className="socdis-target" size="small">
			{ header }
			<CardBody>
				{ target.rejection_comment && (
					<Notice status="warning" isDismissible={ false }>
						{ sprintf(
							/* translators: %s: the approver's comment. */
							__( 'Rejected: %s', 'social-dispatch' ),
							target.rejection_comment
						) }
					</Notice>
				) }
				{ target.last_error && (
					<Notice status="error" isDismissible={ false }>
						{ target.last_error }
					</Notice>
				) }
				{ canEdit ? (
					<>
						<TextareaControl
							__nextHasNoMarginBottom
							label={ __(
								'Text for this account',
								'social-dispatch'
							) }
							value={ text }
							onChange={ ( value ) =>
								onEdit( {
									text:
										value === inheritedText ? null : value,
								} )
							}
							rows={ 4 }
						/>
						<p className="socdis-under">
							<span className="socdis-muted">
								{ edit.text === null
									? __(
											'Follows the post’s own text.',
											'social-dispatch'
										)
									: __(
											'Changed for this account.',
											'social-dispatch'
										) }{ ' ' }
								{ edit.text !== null && (
									<Button
										variant="link"
										onClick={ () =>
											onEdit( { text: null } )
										}
									>
										{ __(
											'Use the post’s text again',
											'social-dispatch'
										) }
									</Button>
								) }
							</span>
							<Counter
								platform={ target.platform }
								text={ text }
							/>
						</p>
						<TextControl
							__next40pxDefaultSize
							__nextHasNoMarginBottom
							label={ __( 'Link', 'social-dispatch' ) }
							type="url"
							value={ link }
							onChange={ ( value ) =>
								onEdit( {
									link:
										value === inherited.link ? null : value,
								} )
							}
						/>
						{ edit.link !== null && (
							<p className="socdis-under">
								<span className="socdis-muted">
									{ __(
										'Changed for this account.',
										'social-dispatch'
									) }{ ' ' }
									<Button
										variant="link"
										onClick={ () =>
											onEdit( { link: null } )
										}
									>
										{ __(
											'Use the post’s link again',
											'social-dispatch'
										) }
									</Button>
								</span>
							</p>
						) }
					</>
				) : (
					<>
						<p className="socdis-content">{ text }</p>
						{ link && <p className="socdis-muted">{ link }</p> }
					</>
				) }
				{ mediaItems.length > 0 && (
					<ul
						className="socdis-media"
						aria-label={ __( 'Media', 'social-dispatch' ) }
					>
						{ mediaItems.map( ( item ) => (
							<li key={ item.id }>
								{ item.thumb ? (
									<img
										src={ item.thumb }
										alt={ item.alt || item.title || '' }
									/>
								) : (
									<span>{ item.title }</span>
								) }
							</li>
						) ) }
					</ul>
				) }
				{ canEdit && ! live && (
					<>
						<p className="socdis-row socdis-row--tight">
							<Button
								variant="secondary"
								onClick={ async () => {
									const chosen = await pickMedia();
									if ( chosen.length ) {
										onMedia( chosen );
										onEdit( {
											media: chosen.map(
												( item ) => item.id
											),
										} );
									}
								} }
							>
								{ media.length
									? __( 'Change media', 'social-dispatch' )
									: __( 'Choose media', 'social-dispatch' ) }
							</Button>
							{ media.length > 0 && (
								<Button
									variant="tertiary"
									onClick={ () => onEdit( { media: [] } ) }
								>
									{ __( 'Remove media', 'social-dispatch' ) }
								</Button>
							) }
							{ edit.media !== null && (
								<Button
									variant="link"
									onClick={ () => onEdit( { media: null } ) }
								>
									{ __(
										'Use the post’s media again',
										'social-dispatch'
									) }
								</Button>
							) }
						</p>
						{ facts.requires_media && media.length === 0 && (
							<p className="socdis-counter socdis-counter--over">
								{ sprintf(
									/* translators: %s: platform name. */
									__(
										'%s needs an image or a video; it cannot post text alone.',
										'social-dispatch'
									),
									facts.name
								) }
							</p>
						) }
						{ facts.max_media > 0 &&
							media.length > facts.max_media && (
								<p className="socdis-counter socdis-counter--over">
									{ sprintf(
										/* translators: 1: platform name, 2: number of media items. */
										_n(
											'%1$s takes at most %2$d media item in a post.',
											'%1$s takes at most %2$d media items in a post.',
											facts.max_media,
											'social-dispatch'
										),
										facts.name,
										facts.max_media
									) }
								</p>
							) }
					</>
				) }
				{ canEdit && live && (
					<>
						<p className="socdis-muted">
							{ __(
								'This post is live. Saving changes its text on the platform; its media stays as it was sent.',
								'social-dispatch'
							) }
						</p>
						<p>
							<Button
								variant="secondary"
								disabled={ busy || ! dirty }
								onClick={ onSaveLive }
							>
								{ __(
									'Save and update the live post',
									'social-dispatch'
								) }
							</Button>
						</p>
					</>
				) }
				{ live && ! canEdit && target.platform_can_edit === false && (
					<p className="socdis-muted">
						{ __(
							'This platform cannot change a post once it is live. To change it, delete it and send it again.',
							'social-dispatch'
						) }
					</p>
				) }
				<p>
					<Button
						variant="link"
						aria-expanded={ preview }
						aria-controls={ `${ fieldId }-preview` }
						onClick={ () => setPreview( ! preview ) }
					>
						{ preview
							? __( 'Hide preview', 'social-dispatch' )
							: __( 'Preview', 'social-dispatch' ) }
					</Button>
				</p>
				<div id={ `${ fieldId }-preview` }>
					{ preview && (
						<Preview
							platform={ target.platform }
							label={ target.account_label }
							text={ text }
							link={ link }
							media={ mediaItems }
						/>
					) }
				</div>
				<ul className="socdis-facts">
					{ Number.isInteger( target.deletes_left ) &&
						actions.includes( 'delete' ) && (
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
					{ target.author_name && (
						<li>
							{ sprintf(
								/* translators: %s: author name. */
								__( 'Author: %s', 'social-dispatch' ),
								target.author_name
							) }
						</li>
					) }
					{ target.scheduled_at && (
						<li>
							{ sprintf(
								/* translators: %s: date and time. */
								__( 'Scheduled for %s', 'social-dispatch' ),
								formatTime( target.scheduled_at )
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
								{ __(
									'View the live post',
									'social-dispatch'
								) }
							</a>
						</li>
					) }
				</ul>
				{ takesTime && (
					<SchedulePicker
						id={ `${ fieldId }-when` }
						value={ when }
						onChange={ setWhen }
					/>
				) }
				<p className="socdis-row socdis-row--tight">
					{ actions
						.filter( ( action ) => action !== 'edit_content' )
						.map( ( action ) => (
							<Button
								key={ action }
								variant={
									[ 'approve', 'send', 'submit' ].includes(
										action
									)
										? 'primary'
										: 'secondary'
								}
								isDestructive={ [
									'reject',
									'delete',
									'delete_and_repost',
								].includes( action ) }
								disabled={ busy }
								onClick={ () => act( action ) }
							>
								{ action === 'send' && when
									? __( 'Schedule', 'social-dispatch' )
									: actionLabel( action ) }
							</Button>
						) ) }
				</p>
			</CardBody>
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
		</Card>
	);
}
