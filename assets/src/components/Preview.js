/**
 * A picture of a post as it will go to one account, laid out like the
 * platform shows posts: the account's name, the text, the media and the link
 * in the places that platform puts them.
 *
 * It is an approximation drawn from the plugin's own markup. Nothing is loaded
 * from the platforms (no fonts, images, styles or link cards), and the only
 * logo used is the bundled single-colour icon. Each platform decides the final
 * look, including any link card it builds from the linked page.
 */

/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { platformFacts } from '../api';
import { PlatformIcon } from './PlatformIcon';
import { Counter } from './Counter';
import { CroppedImage } from './MediaEdits';

/**
 * The platforms with a layout of their own; any other platform gets the plain one.
 */
export const PREVIEW_LAYOUTS = [
	'facebook',
	'instagram',
	'threads',
	'bluesky',
	'discord',
];

/**
 * Makes the one or two letters shown in place of an account's picture.
 *
 * The account's real picture is never fetched from the platform.
 *
 * @param {string} label The account's label.
 * @return {string} Up to two capital letters; "?" when the label has none.
 */
export function initials( label ) {
	const words = String( label || '' )
		.replace( /^[@#]/, '' )
		.split( /[\s._-]+/ )
		.filter( ( word ) => /\p{L}|\p{N}/u.test( word ) );
	if ( words.length === 0 ) {
		return '?';
	}
	const letters =
		words.length === 1
			? Array.from( words[ 0 ] ).slice( 0, 2 )
			: [ Array.from( words[ 0 ] )[ 0 ], Array.from( words[ 1 ] )[ 0 ] ];
	return letters.join( '' ).toUpperCase();
}

/**
 * Reads the host name out of a link, for a link card.
 *
 * @param {string} link The link.
 * @return {string} The host without "www."; the link itself when it cannot be read.
 */
export function hostOf( link ) {
	try {
		return new window.URL( link ).hostname.replace( /^www\./, '' );
	} catch {
		return link;
	}
}

/**
 * Shows the account's stand-in picture.
 *
 * @param {Object} props       Component props.
 * @param {string} props.label The account's label.
 * @return {Element} The picture.
 */
function Avatar( { label } ) {
	return (
		<span className="socdis-pv__avatar" aria-hidden="true">
			{ initials( label ) }
		</span>
	);
}

/**
 * Tells whether an image is cropped for this account and can be drawn so.
 *
 * @param {Object} item The media item.
 * @return {boolean} True when it has a crop, an address and its size.
 */
function cropped( item ) {
	return Boolean(
		item.edit && item.edit.crop && item.url && item.width && item.height
	);
}

/**
 * The picture in one tile: cropped when the image is cropped for the account.
 *
 * @param {Object} props      Component props.
 * @param {Object} props.item The media item.
 * @return {Element} The picture, or the file's name when there is none.
 */
function TileImage( { item } ) {
	const alt = item.alt || item.title || '';
	if ( cropped( item ) ) {
		return (
			<CroppedImage
				item={ item }
				crop={ item.edit.crop }
				alt={ alt }
				style={ { width: '100%', height: '100%' } }
			/>
		);
	}
	if ( item.thumb ) {
		return <img src={ item.thumb } alt={ alt } />;
	}
	return <span>{ item.title }</span>;
}

/**
 * Shows the media, as thumbnails in a grid of up to four.
 *
 * @param {Object}   props       Component props.
 * @param {Object[]} props.media The media, each with `id`, `thumb`, `title` and `alt`, and `edit`, `url`, `width` and `height` when it is cropped.
 * @return {?Element} The grid; nothing without media.
 */
function Media( { media } ) {
	if ( media.length === 0 ) {
		return null;
	}
	const shown = media.slice( 0, 4 );
	return (
		<div
			className={ `socdis-pv__media socdis-pv__media--${ shown.length }` }
		>
			{ shown.map( ( item, index ) => (
				<div
					className="socdis-pv__tile"
					key={ `${ item.id }-${ index }` }
					// A cropped image shows in its new shape, as the platform will get it.
					style={
						cropped( item )
							? {
									aspectRatio: `${
										item.edit.crop[ 2 ] * item.width
									} / ${ item.edit.crop[ 3 ] * item.height }`,
								}
							: undefined
					}
				>
					<TileImage item={ item } />
					{ index === 3 && media.length > 4 && (
						<span className="socdis-pv__more">
							{ sprintf(
								/* translators: %d: number of media items not shown. */
								__( '+%d', 'social-dispatch' ),
								media.length - 4
							) }
						</span>
					) }
				</div>
			) ) }
		</div>
	);
}

/**
 * Shows where the platform puts a card for the link.
 *
 * Only the host and, for a shared WordPress post, its title are known here:
 * the platform reads the rest from the linked page.
 *
 * @param {Object} props       Component props.
 * @param {string} props.link  The link.
 * @param {string} props.title The title of the shared post; empty for none.
 * @return {Element} The card.
 */
function LinkCard( { link, title } ) {
	return (
		<div className="socdis-pv__card">
			<span className="socdis-pv__host">{ hostOf( link ) }</span>
			{ title && <strong>{ title }</strong> }
		</div>
	);
}

/**
 * Shows a Discord embed: a card with a coloured edge, the title (a link when
 * there is one), the description and the image. Since 1.5.0.
 *
 * @param {Object} props       Component props.
 * @param {Object} props.embed The embed as sent: `title`, `description`, `url`, `color` (0xRRGGBB or null) and `image` (a media item or null).
 * @return {Element} The card.
 */
function EmbedCard( { embed } ) {
	const edge = Number.isInteger( embed.color )
		? `#${ embed.color.toString( 16 ).padStart( 6, '0' ) }`
		: undefined;
	const title = embed.title.trim();
	return (
		<div
			className="socdis-pv__embed"
			style={ edge ? { borderInlineStartColor: edge } : undefined }
		>
			{ title && (
				<strong
					className={
						embed.url
							? 'socdis-pv__embed-title socdis-pv__embed-title--link'
							: 'socdis-pv__embed-title'
					}
				>
					{ title }
				</strong>
			) }
			{ embed.description.trim() && (
				<p className="socdis-pv__embed-text">
					{ embed.description.trim() }
				</p>
			) }
			{ embed.image && <Media media={ [ embed.image ] } /> }
		</div>
	);
}

/**
 * Shows the preview.
 *
 * @param {Object}   props          Component props.
 * @param {string}   props.platform The platform slug.
 * @param {string}   props.label    The account's label.
 * @param {string}   props.text     The text that will be posted.
 * @param {string}   props.link     The link that will be posted; empty for none.
 * @param {Object[]} props.media    The media that will be posted, each with `id`, `thumb`, `title` and `mime`.
 * @param {string}   props.title    The title of the shared WordPress post, for the link card; empty for a post written on its own.
 * @param {?Object}  props.embed    The embed as sent, or null for none. Since 1.5.0.
 * @param {boolean}  props.counter  Whether to show how much of the platform's text limit is used; off where the text field beside it already does.
 * @return {Element} The preview.
 */
export function Preview( {
	platform,
	label,
	text,
	link,
	media,
	title = '',
	embed = null,
	counter = true,
} ) {
	const facts = platformFacts( platform );
	const layout = PREVIEW_LAYOUTS.includes( platform ) ? platform : 'plain';
	const empty = text.trim() === '' && ! link && media.length === 0;
	const body = text.trim() !== '' && (
		<p className="socdis-pv__text">{ text }</p>
	);
	const name = (
		<span className="socdis-pv__name">
			<strong>{ label }</strong>
			{ layout === 'discord' && (
				<span className="socdis-pv__tag">
					{ __( 'App', 'social-dispatch' ) }
				</span>
			) }
		</span>
	);
	// A platform that shows media does not also draw a card for the link.
	const card = link && media.length === 0 && (
		<LinkCard link={ link } title={ title } />
	);

	let inner;
	if ( layout === 'instagram' ) {
		inner = (
			<>
				<div className="socdis-pv__head">
					<Avatar label={ label } />
					{ name }
				</div>
				{ media.length > 0 ? (
					<Media media={ media.slice( 0, 1 ) } />
				) : (
					<div className="socdis-pv__missing">
						{ __(
							'Instagram needs an image or a video.',
							'social-dispatch'
						) }
					</div>
				) }
				<p className="socdis-pv__text">
					<strong>{ label }</strong> { text }
				</p>
				{ link && (
					<p className="socdis-pv__aside">
						{ __(
							'Instagram does not make links in a caption clickable.',
							'social-dispatch'
						) }
					</p>
				) }
			</>
		);
	} else if ( layout === 'facebook' ) {
		inner = (
			<>
				<div className="socdis-pv__head">
					<Avatar label={ label } />
					{ name }
				</div>
				{ body }
				<Media media={ media } />
				{ card }
			</>
		);
	} else if ( layout === 'plain' ) {
		inner = (
			<>
				<p className="socdis-pv__head">
					<PlatformIcon platform={ platform } decorative />
					{ name }
					<span className="socdis-muted">{ facts.name }</span>
				</p>
				{ body }
				{ link && ! ( embed && embed.url === link ) && (
					<p className="socdis-pv__link">{ link }</p>
				) }
				<Media
					media={
						embed && embed.image
							? media.filter( ( item ) => item !== embed.image )
							: media
					}
				/>
				{ embed && <EmbedCard embed={ embed } /> }
			</>
		);
	} else {
		// Threads, Bluesky and Discord put the picture beside the post.
		inner = (
			<div className="socdis-pv__side">
				<Avatar label={ label } />
				<div className="socdis-pv__column">
					{ name }
					{ body }
					{ layout === 'discord' &&
						link &&
						! ( embed && embed.url === link ) && (
							<span className="socdis-pv__link">{ link }</span>
						) }
					<Media
						media={
							layout === 'discord' && embed && embed.image
								? media.filter(
										( item ) => item !== embed.image
									)
								: media
						}
					/>
					{ layout === 'discord' && embed ? (
						<EmbedCard embed={ embed } />
					) : (
						card
					) }
				</div>
			</div>
		);
	}

	return (
		<figure
			className={ `socdis-preview socdis-pv socdis-pv--${ layout }` }
			aria-label={ sprintf(
				/* translators: 1: account label, 2: platform name. */
				__( 'Preview for %1$s on %2$s', 'social-dispatch' ),
				label,
				facts.name
			) }
		>
			<div className="socdis-pv__post">
				{ empty ? (
					<p className="socdis-muted">
						{ __(
							'There is nothing to post yet.',
							'social-dispatch'
						) }
					</p>
				) : (
					inner
				) }
			</div>
			<figcaption className="socdis-preview__note">
				<span>
					{ sprintf(
						/* translators: %s: platform name. */
						__(
							'An approximation: %s decides the final look, including any link card.',
							'social-dispatch'
						),
						facts.name
					) }
				</span>
				{ counter && <Counter platform={ platform } text={ text } /> }
			</figcaption>
		</figure>
	);
}
