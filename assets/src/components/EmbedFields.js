/**
 * The "Send as an embed" switch and the embed's own fields, for platforms
 * that take embeds (Discord). Since 1.5.0.
 *
 * The title and description follow the shared post until the author changes
 * them; the link and image are the account's own link and first image, set
 * in the fields above. Where the post gives neither a title nor a
 * description (a social post written in the plugin, or a link to another
 * site), turning the switch on fills them from the text already typed (since
 * 2.0.0), so the card does not start out blank.
 */

/**
 * WordPress dependencies
 */
import {
	Button,
	ColorPalette,
	TextControl,
	TextareaControl,
	ToggleControl,
} from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Discord's limits on an embed (docs/PLATFORM-CAPABILITIES.md).
 */
export const EMBED_LIMITS = { title: 256, description: 4096 };

/**
 * A few colours for the card's edge: Discord's own palette.
 */
const COLORS = [
	{ name: __( 'Blurple', 'social-dispatch' ), color: '#5865f2' },
	{ name: __( 'Green', 'social-dispatch' ), color: '#57f287' },
	{ name: __( 'Yellow', 'social-dispatch' ), color: '#fee75c' },
	{ name: __( 'Fuchsia', 'social-dispatch' ), color: '#eb459e' },
	{ name: __( 'Red', 'social-dispatch' ), color: '#ed4245' },
];

/**
 * Turns a stored colour into "#rrggbb".
 *
 * @param {?number} color The colour as 0xRRGGBB; null for none.
 * @return {string|undefined} The colour as hex; undefined for none.
 */
export function toHex( color ) {
	return Number.isInteger( color )
		? `#${ color.toString( 16 ).padStart( 6, '0' ) }`
		: undefined;
}

/**
 * Turns "#rrggbb" into a stored colour.
 *
 * @param {string|undefined} hex The colour as hex.
 * @return {?number} The colour as 0xRRGGBB; null for none or for anything else.
 */
export function fromHex( hex ) {
	const match = /^#?([0-9a-f]{6})$/i.exec( hex || '' );
	return match ? parseInt( match[ 1 ], 16 ) : null;
}

/**
 * Reads the embed stored in a target's override.
 *
 * @param {Object|Array|null|undefined} stored The override’s `embed`.
 * @return {?{title: ?string, description: ?string, color: ?number}} The embed's own fields, null where they follow the post; null when the embed is off.
 */
export function storedEmbed( stored ) {
	if ( ! stored || typeof stored !== 'object' ) {
		return null;
	}
	return {
		title: typeof stored.title === 'string' ? stored.title : null,
		description:
			typeof stored.description === 'string' ? stored.description : null,
		color: Number.isInteger( stored.color ) ? stored.color : null,
	};
}

/**
 * Builds the embed to store: only the fields the author set.
 *
 * @param {Object} embed The embed, as `storedEmbed()` shapes it.
 * @return {Object} The override's `embed`.
 */
export function embedOverride( embed ) {
	const out = {};
	[ 'title', 'description', 'color' ].forEach( ( field ) => {
		if ( embed[ field ] !== null && embed[ field ] !== undefined ) {
			out[ field ] = embed[ field ];
		}
	} );
	return out;
}

/**
 * Makes an embed of the text an account already posts.
 *
 * The first line becomes the title, which is what opens the account's link,
 * and the rest the description. A first line too long for a title is body
 * text, so all of it becomes the description.
 *
 * @param {string} text The text the account posts.
 * @return {{title: ?string, description: ?string, color: null}} The embed's fields; null where the text gives nothing.
 */
export function embedFromText( text ) {
	const lines = String( text || '' )
		.trim()
		.split( /\r?\n/ );
	const first = lines[ 0 ].trim();
	if ( Array.from( first ).length > EMBED_LIMITS.title ) {
		return {
			title: null,
			description: lines.join( '\n' ).trim(),
			color: null,
		};
	}
	const rest = lines.slice( 1 ).join( '\n' ).trim();
	return {
		title: first === '' ? null : first,
		description: rest === '' ? null : rest,
		color: null,
	};
}

/**
 * Shows how much of a limit a field uses.
 *
 * @param {Object} props       Component props.
 * @param {string} props.value The field's text.
 * @param {number} props.limit The most characters allowed.
 * @return {Element} The count.
 */
function Count( { value, limit } ) {
	// Discord counts characters after trimming spaces at both ends.
	const used = Array.from( value.trim() ).length;
	return (
		<span
			className={
				used > limit
					? 'socdis-counter socdis-counter--over'
					: 'socdis-counter'
			}
		>
			{ sprintf(
				/* translators: 1: characters used, 2: most characters allowed. */
				__( '%1$d of %2$d', 'social-dispatch' ),
				used,
				limit
			) }
		</span>
	);
}

/**
 * Shows the switch and, when it is on, the embed's fields.
 *
 * @param {Object}                               props          Component props.
 * @param {?Object}                              props.embed    The embed, as `storedEmbed()` shapes it; null when off.
 * @param {{title: string, description: string}} props.defaults What the title and description show when left alone.
 * @param {string}                               props.text     The text the account posts, which fills a card that would start out blank.
 * @param {boolean}                              props.hasLink  Whether the account posts a link, which the title then opens.
 * @param {boolean}                              props.hasImage Whether the account posts an image, which the card then shows.
 * @param {(embed: ?Object) => void}             props.onChange Called with the new embed, or null to turn it off.
 * @return {Element} The fields.
 */
export function EmbedFields( {
	embed,
	defaults,
	text = '',
	hasLink,
	hasImage,
	onChange,
} ) {
	const on = embed !== null;
	const title = on ? ( embed.title ?? defaults.title ) : '';
	const description = on ? ( embed.description ?? defaults.description ) : '';
	const change = ( fields ) => onChange( { ...embed, ...fields } );
	// Blank boxes are filled from what is already typed; boxes the post fills keep following the post.
	const blank = ! defaults.title && ! defaults.description;

	/**
	 * The embed as it starts when the switch is turned on.
	 *
	 * @return {Object} Its fields: taken from the text where the card would be blank, otherwise all following the post.
	 */
	const turnedOn = () =>
		blank
			? embedFromText( text )
			: { title: null, description: null, color: null };

	return (
		<div className="socdis-embed-fields">
			<ToggleControl
				__nextHasNoMarginBottom
				label={ __( 'Send as an embed', 'social-dispatch' ) }
				help={ __(
					'A card under the text with a title, a description, the link and the first image.',
					'social-dispatch'
				) }
				checked={ on }
				onChange={ ( checked ) =>
					onChange( checked ? turnedOn() : null )
				}
			/>
			{ on && (
				<>
					<TextControl
						__next40pxDefaultSize
						__nextHasNoMarginBottom
						label={ __( 'Embed title', 'social-dispatch' ) }
						value={ title }
						onChange={ ( value ) =>
							change( {
								title: value === defaults.title ? null : value,
							} )
						}
					/>
					<p className="socdis-under">
						<span className="socdis-muted">
							{ embed.title === null
								? __(
										'Follows the post’s title.',
										'social-dispatch'
									)
								: __(
										'Changed for this account.',
										'social-dispatch'
									) }{ ' ' }
							{ embed.title !== null && (
								<Button
									variant="link"
									onClick={ () => change( { title: null } ) }
								>
									{ __(
										'Use the post’s title again',
										'social-dispatch'
									) }
								</Button>
							) }
						</span>
						<Count value={ title } limit={ EMBED_LIMITS.title } />
					</p>
					<TextareaControl
						__nextHasNoMarginBottom
						label={ __( 'Embed description', 'social-dispatch' ) }
						value={ description }
						rows={ 3 }
						onChange={ ( value ) =>
							change( {
								description:
									value === defaults.description
										? null
										: value,
							} )
						}
					/>
					<p className="socdis-under">
						<span className="socdis-muted">
							{ embed.description === null
								? __(
										'Follows the post’s excerpt.',
										'social-dispatch'
									)
								: __(
										'Changed for this account.',
										'social-dispatch'
									) }{ ' ' }
							{ embed.description !== null && (
								<Button
									variant="link"
									onClick={ () =>
										change( { description: null } )
									}
								>
									{ __(
										'Use the post’s excerpt again',
										'social-dispatch'
									) }
								</Button>
							) }
						</span>
						<Count
							value={ description }
							limit={ EMBED_LIMITS.description }
						/>
					</p>
					<fieldset className="socdis-embed-fields__color">
						<legend className="socdis-label">
							{ __( 'Embed colour', 'social-dispatch' ) }
						</legend>
						<ColorPalette
							colors={ COLORS }
							value={ toHex( embed.color ) }
							onChange={ ( hex ) =>
								change( { color: fromHex( hex ) } )
							}
							disableCustomColors
							clearable
						/>
						<TextControl
							__next40pxDefaultSize
							__nextHasNoMarginBottom
							className="socdis-embed-fields__custom"
							label={ __( 'Other colour', 'social-dispatch' ) }
							type="color"
							value={ toHex( embed.color ) || '#1e1f22' }
							onChange={ ( hex ) =>
								change( { color: fromHex( hex ) } )
							}
						/>
					</fieldset>
					<p className="socdis-muted">
						{ hasLink
							? __(
									'The title opens the link above.',
									'social-dispatch'
								)
							: __(
									'Add a link above to make the title open it.',
									'social-dispatch'
								) }{ ' ' }
						{ hasImage
							? __(
									'The first image under Media is shown in the card.',
									'social-dispatch'
								)
							: __(
									'Add an image under Media to show one in the card.',
									'social-dispatch'
								) }
					</p>
				</>
			) }
		</div>
	);
}
