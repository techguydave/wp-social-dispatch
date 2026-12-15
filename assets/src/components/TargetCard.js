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
import { platformFacts } from '../api';
import { Counter } from './Counter';
import { Preview } from './Preview';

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
 * Works out what a target posts: its own text, link and media where it has
 * them, and the item's otherwise.
 *
 * @param {Object}  target    The target, as the API returned it.
 * @param {Object}  edit      The fields overridden for this account, as `storedEdit()` shapes them.
 * @param {?string} itemText  The item's text as typed so far, when it is edited on the same screen; otherwise null.
 * @param {Object}  mediaInfo What is known about attachments, by ID.
 * @return {{text: string, link: string, media: number[], mediaItems: Object[], inheritedText: string, inherited: Object}} What is posted.
 */
export function contentOf( target, edit, itemText, mediaInfo ) {
	const inherited = target.inherited || { text: '', link: '', media: [] };
	const inheritedText = itemText ?? inherited.text;
	const media = edit.media ?? inherited.media ?? [];
	return {
		inherited,
		inheritedText,
		text: edit.text ?? inheritedText,
		link: edit.link ?? inherited.link,
		media,
		mediaItems: media.map(
			( id ) => mediaInfo[ id ] || { id, thumb: '', title: `#${ id }` }
		),
	};
}

/**
 * Tells whether an account's version differs from the item's.
 *
 * @param {Object} edit The fields overridden for this account, as `storedEdit()` shapes them.
 * @return {boolean} True when the text, link or media is the account's own.
 */
export function isChanged( edit ) {
	return edit.text !== null || edit.link !== null || edit.media !== null;
}

/**
 * Shows one account's version of the item, its fields where the user may
 * change them, and its preview.
 *
 * @param {Object}                    props            Component props.
 * @param {Object}                    props.target     The target, as the API returned it.
 * @param {Object}                    props.edit       The fields overridden for this account, as `storedEdit()` shapes them.
 * @param {?string}                   props.itemText   The item's text as typed so far, when it is edited on the same screen; otherwise null.
 * @param {string}                    props.itemTitle  The title of the shared WordPress post, for the preview's link card; empty for a post written on its own.
 * @param {Object}                    props.mediaInfo  What is known about attachments, by ID.
 * @param {boolean}                   props.busy       Whether a request is running.
 * @param {(change: Object) => void}  props.onEdit     Called with the overridden fields that changed.
 * @param {(items: Object[]) => void} props.onMedia    Called with attachments the user picked, so they can be shown.
 * @param {() => void}                props.onSaveLive Called to store the edit of a live post.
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
} ) {
	const facts = platformFacts( target.platform );
	const actions = target.actions || [];
	const canEdit = actions.includes( 'edit_content' );
	// A live post keeps the media it was sent with: no platform lets it be swapped, and the server ignores it.
	const live = target.state === 'sent';
	const { inherited, inheritedText, text, link, media, mediaItems } =
		contentOf( target, edit, itemText, mediaInfo );
	const dirty =
		JSON.stringify( edit ) !== JSON.stringify( storedEdit( target ) );

	return (
		<div className="socdis-target">
			<div className="socdis-target__fields">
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
							{ __( 'Media', 'social-dispatch' ) }
						</p>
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
												alt={
													item.alt || item.title || ''
												}
											/>
										) : (
											<span>{ item.title }</span>
										) }
									</li>
								) ) }
							</ul>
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
			</div>
			<div className="socdis-target__preview">
				<Preview
					platform={ target.platform }
					label={ target.account_label }
					text={ text }
					link={ link }
					media={ mediaItems }
					title={ itemTitle }
					counter={ ! canEdit }
				/>
			</div>
		</div>
	);
}
