/**
 * One account's version of an item: the text, link and media it posts, which
 * may differ from the item's own, and a preview laid out like its platform.
 *
 * The API decides what is shown. A target the user may not view arrives with
 * only its account label, platform and state (docs/ARCHITECTURE.md, section
 * 4.4) and gets no fields. Where the account stands and what can be done
 * about it is in its header (AccountDetail.js).
 *
 * An account posts the item's own content until "Customise for this account"
 * is turned on: only then are its text, link and media shown as fields
 * (since 2.2.0). What the user types is held by the share state
 * (useShare.js), not here, so that one Save button stores the whole item.
 */

/**
 * WordPress dependencies
 */
import {
	Button,
	Notice,
	TextControl,
	TextareaControl,
	ToggleControl,
} from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { eventFacts, get, platformFacts, send } from '../api';
import { Counter, tooLong } from './Counter';
import { EmbedFields, embedOverride, storedEmbed } from './EmbedFields';
import {
	EventChoice,
	EventDates,
	EventFields,
	EventMessageFields,
	EventOutOfDate,
	EventPreview,
	eventOverride,
	storedEvent,
} from './EventFields';
import { Stack } from './Layout';
import { MediaEdits, imageProblems } from './MediaEdits';
import { Preview } from './Preview';

/**
 * Describes a Media Library attachment the way the edit screen uses it.
 *
 * @param {Object} data The attachment, as `wp.media` gives it.
 * @return {Object} `id`, `thumb`, `title`, `mime`, `alt`, `url`, `width`, `height` and `bytes`.
 */
function describe( data ) {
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
		url: data.url || '',
		width: data.width || 0,
		height: data.height || 0,
		bytes: data.filesizeInBytes || 0,
	};
}

/**
 * Opens the Media Library and resolves with the chosen attachments.
 *
 * Media comes only from the Media Library, by attachment ID (threat 16). The
 * picker opens on the Social Dispatch collection, with a second tab for all
 * media; whatever is chosen joins the collection.
 *
 * @return {Promise<Object[]>} The chosen attachments, as `describe()` shapes them; empty when the library is not available or nothing was chosen.
 */
export async function pickMedia() {
	const media = window.wp && window.wp.media;
	if ( ! media ) {
		return [];
	}
	let ids = [];
	try {
		ids = ( await get( '/media/collection' ) ).ids || [];
	} catch {
		// Without the collection the picker still offers all media.
	}
	return new Promise( ( resolve ) => {
		const type = [ 'image', 'video' ];
		const frame = media( {
			title: __( 'Choose media', 'social-dispatch' ),
			multiple: true,
			state: 'socdis-collection',
			states: [
				new media.controller.Library( {
					id: 'socdis-collection',
					title: __( 'Social Dispatch', 'social-dispatch' ),
					priority: 10,
					// Show the files, not the upload area that a user's last choice may have left open.
					content: 'browse',
					contentUserSetting: false,
					multiple: true,
					// An empty collection must show nothing, not everything.
					library: media.query( {
						type,
						post__in: ids.length ? ids : [ 0 ],
					} ),
				} ),
				new media.controller.Library( {
					id: 'library',
					title: __( 'All media', 'social-dispatch' ),
					priority: 20,
					// Show the files, not the upload area that a user's last choice may have left open.
					content: 'browse',
					contentUserSetting: false,
					multiple: true,
					library: media.query( { type } ),
				} ),
			],
		} );
		frame.on( 'select', () => {
			const chosen = frame
				.state()
				.get( 'selection' )
				.map( ( attachment ) => describe( attachment.toJSON() ) );
			if ( chosen.length ) {
				send( '/media/collection', {
					ids: chosen.map( ( item ) => item.id ),
				} ).catch( () => {} );
			}
			resolve( chosen );
		} );
		frame.open();
	} );
}

/**
 * Reads what a target overrides, out of what the API returned.
 *
 * `null` for a field means the target uses the item's own content there.
 *
 * @param {Object} target The target, as the API returned it.
 * @return {{text: ?string, link: ?string, media: ?number[], edits: Object, embed: ?Object, event: Object}} The overridden fields, how images are converted or cropped for this account (by attachment ID), the embed (null when off), and the account's own event description and routes.
 */
export function storedEdit( target ) {
	const override = target.override || {};
	return {
		text: typeof override.text === 'string' ? override.text : null,
		link: typeof override.link === 'string' ? override.link : null,
		media: Array.isArray( override.media ) ? override.media : null,
		edits:
			override.edits &&
			typeof override.edits === 'object' &&
			! Array.isArray( override.edits )
				? override.edits
				: {},
		embed: storedEmbed( override.embed ),
		event: storedEvent( override.event ),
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
	if ( edit.edits && Object.keys( edit.edits ).length ) {
		override.edits = edit.edits;
	}
	if ( edit.embed ) {
		override.embed = embedOverride( edit.embed );
	}
	const event = edit.event ? eventOverride( edit.event ) : null;
	if ( event ) {
		override.event = event;
	}
	return override;
}

/**
 * Works out what a target posts: its own text, link and media where it has
 * them, and the item's otherwise.
 *
 * @param {Object}  target    The target, as the API returned it.
 * @param {Object}  edit      The fields overridden for this account, as `storedEdit()` shapes them.
 * @param {?string} itemText  The item's text as typed so far, when it is edited on the same screen; otherwise null.
 * @param {Object}  mediaInfo What is known about attachments, by ID.
 * @return {{text: string, link: string, media: number[], mediaItems: Object[], inheritedText: string, inherited: Object, embed: ?Object}} What is posted; `embed` is the card as sent, or null.
 */
export function contentOf( target, edit, itemText, mediaInfo ) {
	const inherited = target.inherited || { text: '', link: '', media: [] };
	const inheritedText = itemText ?? inherited.text;
	const media = edit.media ?? inherited.media ?? [];
	const link = edit.link ?? inherited.link;
	const mediaItems = media.map( ( id ) => ( {
		...( mediaInfo[ id ] || { id, thumb: '', title: `#${ id }` } ),
		edit: ( edit.edits || {} )[ id ] || null,
	} ) );
	const defaults = target.embed_defaults || { title: '', description: '' };
	return {
		inherited,
		inheritedText,
		text: edit.text ?? inheritedText,
		link,
		media,
		mediaItems,
		embed: edit.embed
			? {
					title: edit.embed.title ?? defaults.title,
					description: edit.embed.description ?? defaults.description,
					color: edit.embed.color,
					url: link,
					image:
						mediaItems.find( ( item ) =>
							String( item.mime || '' ).startsWith( 'image/' )
						) || null,
				}
			: null,
	};
}

/**
 * Keeps only the edits of images an account still posts.
 *
 * @param {Object}   edits Edits by attachment ID.
 * @param {number[]} ids   The attachments posted.
 * @return {Object} The edits that still apply.
 */
export function keepEdits( edits, ids ) {
	const kept = {};
	Object.keys( edits || {} ).forEach( ( id ) => {
		if ( ids.includes( Number( id ) ) ) {
			kept[ id ] = edits[ id ];
		}
	} );
	return kept;
}

/**
 * Tells whether an account's version differs from the item's.
 *
 * @param {Object} edit The fields overridden for this account, as `storedEdit()` shapes them.
 * @return {boolean} True when the text, link or media is the account's own, an image is converted or cropped for it, it is sent as an embed, or its event has a description or routes of its own.
 */
export function isChanged( edit ) {
	return (
		edit.text !== null ||
		edit.link !== null ||
		edit.media !== null ||
		Object.keys( edit.edits || {} ).length > 0 ||
		Boolean( edit.embed ) ||
		Boolean( edit.event && eventOverride( edit.event ) )
	);
}

/**
 * Tells whether an account posts wording, a link or media of its own.
 *
 * This is what "Customise for this account" stands for. How an image is
 * converted or cropped, an embed and what an event goes out as are settings
 * beside it, and do not count.
 *
 * @since 2.2.0
 *
 * @param {Object} edit The fields overridden for this account, as `storedEdit()` shapes them.
 * @return {boolean} True when its text, link or media is its own, or its event has a description, routes or a message text of its own.
 */
export function isCustom( edit ) {
	const event = edit.event || storedEvent( null );
	return (
		edit.text !== null ||
		edit.link !== null ||
		edit.media !== null ||
		event.description !== null ||
		event.routes.length > 0 ||
		event.announcement !== null
	);
}

/**
 * Takes an account back to the item's own content.
 *
 * @since 2.2.0
 *
 * @param {Object} target The target, as the API returned it.
 * @param {Object} edit   The fields overridden for this account, as `storedEdit()` shapes them.
 * @return {Object} The change that makes the text, link, media and the event's wording follow the item again. Edits of images the item itself gives are kept, and so are the embed and what an event goes out as.
 */
export function withoutCustom( target, edit ) {
	const event = edit.event || storedEvent( null );
	return {
		text: null,
		link: null,
		media: null,
		edits: keepEdits( edit.edits, ( target.inherited || {} ).media || [] ),
		event: {
			...event,
			description: null,
			routes: [],
			announcement: null,
		},
	};
}

/**
 * Works out what an account makes of the item: a message, an event, or both.
 *
 * @since 2.2.0
 *
 * @param {Object} target The target, as the API returned it.
 * @param {Object} edit   The fields overridden for this account, as `storedEdit()` shapes them.
 * @return {{possible: ?Object, eventEdit: Object, event: ?Object, withMessage: boolean, messageFacts: Object, facts: Object}} The event the account could make (null for none), the account's own event settings, the event it does make (null when it posts a message), whether a message goes out beside the event, the platform's limits on a message, and the limits on what the account makes.
 */
export function shapeOf( target, edit ) {
	const messageFacts = platformFacts( target.platform );
	// Set when the post is an event and the account can make one (since 2.0.0).
	const possible = target.event || null;
	const eventEdit = edit.event || storedEvent( null );
	// An account that also posts messages lets the author choose: an event, a message, or both (since 2.0.0).
	const as = possible && possible.choice ? eventEdit.as : 'event';
	// Set only when this account makes an event of the post; the fields are then the event's.
	const event = possible && as !== 'message' ? possible : null;
	return {
		possible,
		eventEdit,
		event,
		withMessage: Boolean( event ) && as === 'both',
		messageFacts,
		facts: event ? eventFacts( target.platform ) : messageFacts,
	};
}

/**
 * Tells whether one of an account's images cannot be sent as it is, or was already converted or cropped for it.
 *
 * @since 2.2.0
 *
 * @param {Object[]} mediaItems The media, as `contentOf()` lists them.
 * @param {Object}   facts      The platform's facts from the boot data.
 * @return {boolean} True when the list of images has something to show or fix.
 */
export function mediaNeedsLook( mediaItems, facts ) {
	return mediaItems.some( ( item ) => {
		if ( item.edit ) {
			return true;
		}
		if ( ! String( item.mime || '' ).startsWith( 'image/' ) ) {
			return false;
		}
		const { convertTo, tooBig, badShape } = imageProblems( item, facts );
		return Boolean( convertTo ) || tooBig || badShape;
	} );
}

/**
 * Says what an account gets while nothing is customised for it.
 *
 * @since 2.2.0
 *
 * @param {Object}  share The item and what the user chose (useShare).
 * @param {boolean} event Whether the account makes an event.
 * @param {string}  name  The platform's name.
 * @return {string} One sentence.
 */
function followsText( share, event, name ) {
	if ( event ) {
		return sprintf(
			/* translators: %s: platform name. */
			__(
				'Off: %s gets the name, description, link and picture of the event.',
				'social-dispatch'
			),
			name
		);
	}
	if ( share.item.kind === 'attached' ) {
		return sprintf(
			/* translators: %s: platform name. */
			__(
				'Off: %s gets the title, link and featured image of the post.',
				'social-dispatch'
			),
			name
		);
	}
	return sprintf(
		/* translators: %s: platform name. */
		__( 'Off: %s gets the text of the post.', 'social-dispatch' ),
		name
	);
}

/**
 * Says why the fields of an account are not shown.
 *
 * @since 2.2.0
 *
 * @param {Object}  target The target, as the API returned it.
 * @param {boolean} event  Whether the account makes an event.
 * @return {string} One sentence.
 */
function fixedText( target, event ) {
	const actions = target.actions || [];
	if ( target.state === 'sent' && actions.includes( 'edit_content' ) ) {
		return event
			? __(
					'This event is live. To change its wording, choose Edit the live event from the menu above.',
					'social-dispatch'
				)
			: __(
					'This post is live. To change its text, choose Edit the live post from the menu above.',
					'social-dispatch'
				);
	}
	if ( target.state === 'sent' && target.platform_can_edit === false ) {
		return __(
			'This platform cannot change a post once it is live. To change it, delete it and send it again.',
			'social-dispatch'
		);
	}
	if ( actions.includes( 'withdraw' ) ) {
		return __(
			'To change what this account posts, withdraw it to a draft first.',
			'social-dispatch'
		);
	}
	return __(
		'You may not change what this account posts. The preview shows what it sends.',
		'social-dispatch'
	);
}

/**
 * Shows what one account posts and, where the user may change it, the fields
 * to do so.
 *
 * @since 2.2.0
 *
 * @param {Object} props        Component props.
 * @param {Object} props.share  The item and what the user chose (useShare).
 * @param {Object} props.target The target, as the API returned it.
 * @return {Element} The fields.
 */
export function AccountFields( { share, target } ) {
	const edit = share.editOf( target );
	const { busy, mediaInfo } = share;
	const actions = target.actions || [];
	// A live post keeps the media it was sent with: no platform lets it be swapped, and the server ignores it.
	const live = target.state === 'sent';
	const editing = live && share.liveEdit === target.id;
	const canEdit = actions.includes( 'edit_content' );
	const editable = canEdit && ( ! live || editing );
	const { inherited, inheritedText, text, link, media, mediaItems, embed } =
		contentOf(
			target,
			edit,
			share.editsText ? share.text : null,
			mediaInfo
		);
	const dirty =
		JSON.stringify( edit ) !== JSON.stringify( storedEdit( target ) );
	const { possible, eventEdit, event, withMessage, messageFacts, facts } =
		shapeOf( target, edit );
	const announcement = eventEdit.announcement ?? text;
	// Open from the start where something is already the account's own, so nothing that is posted is hidden behind the switch.
	const [ open, setOpen ] = useState( isCustom( edit ) );
	const custom = open || isCustom( edit ) || editing;
	const onEdit = ( change ) => share.editTarget( target, change );
	// With the fields closed nothing counts the text, so a text the platform refuses is named here, with the way to shorten it.
	const nameOver = Boolean( event ) && tooLong( target.platform, text, true );
	const textOver =
		( ! event || withMessage ) &&
		tooLong( target.platform, withMessage ? announcement : text );

	const wording = editable && custom && (
		<>
			<TextareaControl
				__nextHasNoMarginBottom
				label={
					event
						? __( 'Event name', 'social-dispatch' )
						: __( 'Text for this account', 'social-dispatch' )
				}
				value={ text }
				onChange={ ( value ) =>
					onEdit( {
						text: value === inheritedText ? null : value,
					} )
				}
				rows={ event ? 2 : 4 }
			/>
			<p className="socdis-under">
				<span className="socdis-muted">
					{ edit.text === null &&
						( event
							? __(
									'Follows the event’s title.',
									'social-dispatch'
								)
							: __(
									'Follows the post’s own text.',
									'social-dispatch'
								) ) }
					{ edit.text !== null &&
						__(
							'Changed for this account.',
							'social-dispatch'
						) }{ ' ' }
					{ edit.text !== null && (
						<Button
							variant="link"
							onClick={ () => onEdit( { text: null } ) }
						>
							{ event
								? __(
										'Use the event’s title again',
										'social-dispatch'
									)
								: __(
										'Use the post’s text again',
										'social-dispatch'
									) }
						</Button>
					) }
				</span>
				<Counter
					platform={ target.platform }
					text={ text }
					event={ Boolean( event ) }
				/>
			</p>
			<TextControl
				__next40pxDefaultSize
				__nextHasNoMarginBottom
				label={ __( 'Link', 'social-dispatch' ) }
				help={
					event
						? __(
								'Added under the event’s description.',
								'social-dispatch'
							)
						: undefined
				}
				type="url"
				value={ link }
				onChange={ ( value ) =>
					onEdit( {
						link: value === inherited.link ? null : value,
					} )
				}
			/>
			{ edit.link !== null && (
				<p className="socdis-under">
					<span className="socdis-muted">
						{ __( 'Changed for this account.', 'social-dispatch' ) }{ ' ' }
						<Button
							variant="link"
							onClick={ () => onEdit( { link: null } ) }
						>
							{ __(
								'Use the post’s link again',
								'social-dispatch'
							) }
						</Button>
					</span>
				</p>
			) }
			{ event && (
				<EventFields
					platform={ target.platform }
					event={ event }
					value={ eventEdit }
					onChange={ ( value ) => onEdit( { event: value } ) }
				/>
			) }
			{ withMessage && (
				<EventMessageFields
					platform={ target.platform }
					name={ text }
					value={ eventEdit }
					onChange={ ( value ) => onEdit( { event: value } ) }
				/>
			) }
		</>
	);

	const mediaField = editable && ! live && (
		<div className="socdis-detail__media">
			{ ( custom || mediaNeedsLook( mediaItems, facts ) ) && (
				<p className="socdis-label">
					{ event
						? __( 'Cover image', 'social-dispatch' )
						: __( 'Media', 'social-dispatch' ) }
				</p>
			) }
			{ mediaItems.length > 0 &&
				( custom || mediaNeedsLook( mediaItems, facts ) ) && (
					<MediaEdits
						items={ mediaItems }
						edits={ edit.edits || {} }
						facts={ facts }
						onChange={ ( edits ) => onEdit( { edits } ) }
					/>
				) }
			{ custom && (
				<p className="socdis-row socdis-row--tight">
					<Button
						variant="secondary"
						onClick={ async () => {
							const chosen = await pickMedia();
							if ( chosen.length ) {
								share.addMedia( chosen );
								onEdit( {
									media: chosen.map( ( item ) => item.id ),
									edits: keepEdits(
										edit.edits,
										chosen.map( ( item ) => item.id )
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
							onClick={ () => onEdit( { media: [], edits: {} } ) }
						>
							{ __( 'Remove media', 'social-dispatch' ) }
						</Button>
					) }
					{ edit.media !== null && (
						<Button
							variant="link"
							onClick={ () =>
								onEdit( {
									media: null,
									edits: keepEdits(
										edit.edits,
										inherited.media || []
									),
								} )
							}
						>
							{ __(
								'Use the post’s media again',
								'social-dispatch'
							) }
						</Button>
					) }
				</p>
			) }
			{ facts.requires_media && media.length === 0 && (
				<p className="socdis-counter socdis-counter--over">
					{ sprintf(
						/* translators: %s: platform name. */
						__(
							'%s needs an image or a video; it cannot post text alone.',
							'social-dispatch'
						),
						facts.name
					) }{ ' ' }
					{ ! custom && (
						<Button
							variant="link"
							onClick={ () => setOpen( true ) }
						>
							{ __(
								'Customise for this account',
								'social-dispatch'
							) }
						</Button>
					) }
				</p>
			) }
			{ facts.max_media > 0 && media.length > facts.max_media && (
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
		</div>
	);

	return (
		<Stack className="socdis-detail__fields" gap={ 5 }>
			{ target.state === 'failed' && target.last_error && (
				<Notice status="error" isDismissible={ false }>
					{ target.last_error }
				</Notice>
			) }
			{ target.state !== 'failed' && target.last_error && (
				<Notice status="warning" isDismissible={ false }>
					{ target.last_error }
				</Notice>
			) }
			{ target.rejection_comment && (
				<Notice status="warning" isDismissible={ false }>
					{ sprintf(
						/* translators: %s: the approver's comment. */
						__(
							'Rejected: “%s” Change it and share it again.',
							'social-dispatch'
						),
						target.rejection_comment
					) }
				</Notice>
			) }
			{ event && event.out_of_date && live && (
				<EventOutOfDate
					series={ event.series }
					sending={ Boolean( event.sending ) }
					requested={ event.requested }
					rejected={ event.rejected || null }
					canEdit={ canEdit }
					busy={ busy }
					onUpdate={ () => share.saveLive( target ) }
					onReject={ ( why ) => share.rejectUpdate( target, why ) }
				/>
			) }
			{ canEdit && possible && possible.choice && (
				<EventChoice
					platform={ target.platform }
					value={ eventEdit }
					live={ live }
					onChange={ ( value ) => onEdit( { event: value } ) }
				/>
			) }
			{ editable && ! editing && (
				<ToggleControl
					__nextHasNoMarginBottom
					label={ __(
						'Customise for this account',
						'social-dispatch'
					) }
					help={
						custom
							? sprintf(
									/* translators: %s: account label. */
									__(
										'Changes here apply to %s only.',
										'social-dispatch'
									),
									target.account_label
								)
							: followsText(
									share,
									Boolean( event ),
									messageFacts.name
								)
					}
					checked={ custom }
					onChange={ ( on ) => {
						setOpen( on );
						if ( ! on && isCustom( edit ) ) {
							onEdit( withoutCustom( target, edit ) );
						}
					} }
				/>
			) }
			{ editable && ! custom && ( nameOver || textOver ) && (
				<p className="socdis-counter socdis-counter--over">
					<Counter
						platform={ target.platform }
						text={ ! nameOver && withMessage ? announcement : text }
						event={ nameOver }
					/>{ ' ' }
					<Button variant="link" onClick={ () => setOpen( true ) }>
						{ __(
							'Customise for this account',
							'social-dispatch'
						) }
					</Button>
				</p>
			) }
			{ wording }
			{ mediaField }
			{ editable &&
				( withMessage ? messageFacts.embeds : facts.embeds ) && (
					<EmbedFields
						embed={ edit.embed }
						defaults={
							target.embed_defaults || {
								title: '',
								description: '',
							}
						}
						text={ withMessage ? announcement : text }
						hasLink={ Boolean( link ) }
						hasImage={ Boolean( embed && embed.image ) }
						onChange={ ( value ) => onEdit( { embed: value } ) }
					/>
				) }
			{ editing && (
				<div className="socdis-detail__live">
					<p className="socdis-note">
						{ event
							? __(
									'Saving changes the event on the platform; its cover image stays as it was sent.',
									'social-dispatch'
								)
							: __(
									'Saving changes the text on the platform; its media stays as it was sent.',
									'social-dispatch'
								) }
					</p>
					<p className="socdis-row socdis-row--tight">
						<Button
							__next40pxDefaultSize
							variant="primary"
							disabled={ busy || ! dirty }
							accessibleWhenDisabled
							onClick={ () => share.saveLive( target ) }
						>
							{ event
								? __(
										'Save and update the live event',
										'social-dispatch'
									)
								: __(
										'Save and update the live post',
										'social-dispatch'
									) }
						</Button>
						<Button
							__next40pxDefaultSize
							variant="tertiary"
							disabled={ busy }
							onClick={ () => share.stopLiveEdit( target ) }
						>
							{ __( 'Cancel', 'social-dispatch' ) }
						</Button>
					</p>
				</div>
			) }
			{ ! editable && (
				<p className="socdis-note">
					{ fixedText( target, Boolean( event ) ) }
				</p>
			) }
			{ event && <EventDates event={ event } /> }
			{ event && event.message_url && (
				<p className="socdis-muted">
					<a
						href={ event.message_url }
						target="_blank"
						rel="noreferrer"
					>
						{ __(
							'View the message posted with this event',
							'social-dispatch'
						) }
					</a>
				</p>
			) }
		</Stack>
	);
}

/**
 * Shows how one account's version will look on its platform.
 *
 * @since 2.2.0
 *
 * @param {Object} props        Component props.
 * @param {Object} props.share  The item and what the user chose (useShare).
 * @param {Object} props.target The target, as the API returned it.
 * @return {Element} The preview: the message, the event, or both.
 */
export function AccountPreview( { share, target } ) {
	const edit = share.editOf( target );
	const canEdit = ( target.actions || [] ).includes( 'edit_content' );
	const { text, link, mediaItems, embed } = contentOf(
		target,
		edit,
		share.editsText ? share.text : null,
		share.mediaInfo
	);
	const { eventEdit, event, withMessage } = shapeOf( target, edit );
	const message = (
		<Preview
			platform={ target.platform }
			label={ target.account_label }
			text={ withMessage ? ( eventEdit.announcement ?? text ) : text }
			link={ link }
			media={ mediaItems }
			title={ share.itemTitle }
			embed={ embed }
			counter={ ! canEdit }
		/>
	);
	return (
		<Stack className="socdis-detail__preview" gap={ 4 }>
			{ ( withMessage || ! event ) && message }
			{ event && (
				<EventPreview
					platform={ target.platform }
					label={ target.account_label }
					name={ text }
					description={
						eventEdit.description ?? event.description ?? ''
					}
					link={ link }
					event={ event }
					cover={
						mediaItems.find( ( item ) =>
							String( item.mime || '' ).startsWith( 'image/' )
						) || null
					}
				/>
			) }
		</Stack>
	);
}
