/**
 * One account's version of an item: the text, link and media it posts, which
 * may differ from the item's own, and a preview laid out like its platform.
 *
 * The API decides what is shown. A target the user may not view arrives with
 * only its account label, platform and state (docs/ARCHITECTURE.md, section
 * 4.4) and gets no editor. Its state and actions are on its account row
 * (AccountRow.js).
 *
 * What the user types is held by the item panel, not here, so that one Save
 * button stores the whole item.
 */

/**
 * WordPress dependencies
 */
import { Button, TextControl, TextareaControl } from '@wordpress/components';
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { eventFacts, get, platformFacts, send } from '../api';
import { Counter } from './Counter';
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
import { MediaEdits } from './MediaEdits';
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
 * Shows one account's version of the item, its fields where the user may
 * change them, and its preview.
 *
 * @param {Object}                    props                Component props.
 * @param {Object}                    props.target         The target, as the API returned it.
 * @param {Object}                    props.edit           The fields overridden for this account, as `storedEdit()` shapes them.
 * @param {?string}                   props.itemText       The item's text as typed so far, when it is edited on the same screen; otherwise null.
 * @param {string}                    props.itemTitle      The title of the shared WordPress post, for the preview's link card; empty for a post written on its own.
 * @param {Object}                    props.mediaInfo      What is known about attachments, by ID.
 * @param {boolean}                   props.busy           Whether a request is running.
 * @param {(change: Object) => void}  props.onEdit         Called with the overridden fields that changed.
 * @param {(items: Object[]) => void} props.onMedia        Called with attachments the user picked, so they can be shown.
 * @param {() => void}                props.onSaveLive     Called to store the edit of a live post.
 * @param {?(reason: string) => void} props.onRejectUpdate Called with a reason to reject the waiting update of a live event (since 2.1.0); null where that cannot be done.
 * @return {Element} The editor.
 */
export function TargetCard( {
	target,
	edit,
	itemText,
	itemTitle = '',
	mediaInfo,
	busy,
	onEdit,
	onMedia,
	onSaveLive,
	onRejectUpdate = null,
} ) {
	const messageFacts = platformFacts( target.platform );
	const actions = target.actions || [];
	const canEdit = actions.includes( 'edit_content' );
	// A live post keeps the media it was sent with: no platform lets it be swapped, and the server ignores it.
	const live = target.state === 'sent';
	const { inherited, inheritedText, text, link, media, mediaItems, embed } =
		contentOf( target, edit, itemText, mediaInfo );
	const dirty =
		JSON.stringify( edit ) !== JSON.stringify( storedEdit( target ) );
	// Set when the post is an event and the account can make one (since 2.0.0).
	const possible = target.event || null;
	const eventEdit = edit.event || storedEvent( null );
	// An account that also posts messages lets the author choose: an event, a message, or both (since 2.0.0).
	const as = possible && possible.choice ? eventEdit.as : 'event';
	// Set only when this account makes an event of the post; the fields below are then the event's.
	const event = possible && as !== 'message' ? possible : null;
	const withMessage = Boolean( event ) && as === 'both';
	const facts = event ? eventFacts( target.platform ) : messageFacts;
	const announcement = eventEdit.announcement ?? text;

	return (
		<div className="socdis-target">
			<div className="socdis-target__fields">
				{ event && event.out_of_date && live && (
					<EventOutOfDate
						series={ event.series }
						sending={ Boolean( event.sending ) }
						requested={ event.requested }
						rejected={ event.rejected || null }
						canEdit={ canEdit }
						busy={ busy }
						onUpdate={ onSaveLive }
						onReject={ onRejectUpdate }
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
				{ canEdit ? (
					<>
						<TextareaControl
							__nextHasNoMarginBottom
							label={
								event
									? __( 'Event name', 'social-dispatch' )
									: __(
											'Text for this account',
											'social-dispatch'
										)
							}
							value={ text }
							onChange={ ( value ) =>
								onEdit( {
									text:
										value === inheritedText ? null : value,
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
										onClick={ () =>
											onEdit( { text: null } )
										}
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
						{ event && (
							<EventFields
								platform={ target.platform }
								event={ event }
								value={ eventEdit }
								onChange={ ( value ) =>
									onEdit( { event: value } )
								}
							/>
						) }
						{ withMessage && (
							<EventMessageFields
								platform={ target.platform }
								name={ text }
								value={ eventEdit }
								onChange={ ( value ) =>
									onEdit( { event: value } )
								}
							/>
						) }
						{ ( withMessage
							? messageFacts.embeds
							: facts.embeds ) && (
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
								onChange={ ( value ) =>
									onEdit( { embed: value } )
								}
							/>
						) }
					</>
				) : (
					<p className="socdis-muted">
						{ __(
							'You may not change what this account posts. The preview shows what it sends.',
							'social-dispatch'
						) }
					</p>
				) }
				{ canEdit && ! live && (
					<>
						<p className="socdis-label">
							{ event
								? __( 'Cover image', 'social-dispatch' )
								: __( 'Media', 'social-dispatch' ) }
						</p>
						{ mediaItems.length > 0 && (
							<MediaEdits
								items={ mediaItems }
								edits={ edit.edits || {} }
								facts={ facts }
								onChange={ ( edits ) => onEdit( { edits } ) }
							/>
						) }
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
											edits: keepEdits(
												edit.edits,
												chosen.map(
													( item ) => item.id
												)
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
									onClick={ () =>
										onEdit( { media: [], edits: {} } )
									}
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
							{ event
								? __(
										'This event is live. Saving changes it on the platform; its cover image stays as it was sent.',
										'social-dispatch'
									)
								: __(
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
						</p>
					</>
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
				{ live && ! canEdit && target.platform_can_edit === false && (
					<p className="socdis-muted">
						{ __(
							'This platform cannot change a post once it is live. To change it, delete it and send it again.',
							'social-dispatch'
						) }
					</p>
				) }
			</div>
			<div className="socdis-target__preview">
				{ withMessage && (
					<Preview
						platform={ target.platform }
						label={ target.account_label }
						text={ announcement }
						link={ link }
						media={ mediaItems }
						title={ itemTitle }
						embed={ embed }
						counter={ ! canEdit }
					/>
				) }
				{ event ? (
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
				) : (
					<Preview
						platform={ target.platform }
						label={ target.account_label }
						text={ text }
						link={ link }
						media={ mediaItems }
						title={ itemTitle }
						embed={ embed }
						counter={ ! canEdit }
					/>
				) }
			</div>
		</div>
	);
}
