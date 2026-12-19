/**
 * Shared media: the images a social post gives every account, and how one
 * account adds to them, leaves some out and puts all of them in order.
 *
 * The rules mirror `SocialDispatch\Media\SharedMedia` on the server: an
 * account posts the shared images it does not leave out, then its own, in
 * its own order where it has one; a shared image added later goes to the end
 * of that order (docs/ARCHITECTURE.md, section 2, "Shared media").
 *
 * @since 2.3.0
 */

/**
 * WordPress dependencies
 */
import { Button, Modal, Notice } from '@wordpress/components';
import { useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { get, platformFacts, send } from '../api';
import { Row, Stack } from './Layout';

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
 * The most images in one list; no supported platform takes more in a post (`SharedMedia::MAX`).
 *
 * @type {number}
 */
export const MAX_MEDIA = 10;

/**
 * Lays out what an account posts: the shared images with its own choices applied.
 *
 * @param {number[]} shared The shared images, in order.
 * @param {Object}   edit   The account's choices: `extra`, `hidden` and `order`, as `storedEdit()` shapes them.
 * @return {number[]} The images it posts, in order.
 */
export function arrangeMedia( shared, edit ) {
	const hidden = edit.hidden || [];
	const all = [];
	[ ...shared, ...( edit.extra || [] ) ].forEach( ( id ) => {
		if (
			! all.includes( id ) &&
			! ( shared.includes( id ) && hidden.includes( id ) )
		) {
			all.push( id );
		}
	} );
	if ( ! edit.order || edit.order.length === 0 ) {
		return all;
	}
	const arranged = edit.order.filter( ( id ) => all.includes( id ) );
	all.forEach( ( id ) => {
		if ( ! arranged.includes( id ) ) {
			arranged.push( id );
		}
	} );
	return arranged;
}

/**
 * Works out the choices that lay the shared images out to exactly the given list.
 *
 * @param {number[]} shared The shared images, in order.
 * @param {number[]} wanted What the account is to post, in order.
 * @return {{extra: number[], hidden: number[], order: ?number[]}} The choices; `order` is null where the plain layout already gives the list.
 */
export function choicesFor( shared, wanted ) {
	const choices = {
		extra: wanted.filter( ( id ) => ! shared.includes( id ) ),
		hidden: shared.filter( ( id ) => ! wanted.includes( id ) ),
		order: null,
	};
	const plain = arrangeMedia( shared, choices );
	if ( JSON.stringify( plain ) !== JSON.stringify( wanted ) ) {
		choices.order = [ ...wanted ];
	}
	return choices;
}

/**
 * The most images an account of a platform posts.
 *
 * @param {Object} facts The platform's facts from the boot data.
 * @return {number} The limit, at most `MAX_MEDIA`.
 */
export function mediaLimit( facts ) {
	return facts.max_media > 0
		? Math.min( facts.max_media, MAX_MEDIA )
		: MAX_MEDIA;
}

/**
 * Finds the platform among the ticked accounts that takes the fewest images.
 *
 * @param {Object[]} targets The targets the item is shared to.
 * @return {{limit: number, name: string}} That many images, and the platform's name; an empty name when no account is ticked.
 */
export function sharedLimit( targets ) {
	let found = { limit: MAX_MEDIA, name: '' };
	targets.forEach( ( target ) => {
		const facts = platformFacts( target.platform );
		const limit = mediaLimit( facts );
		if ( ! found.name || limit < found.limit ) {
			found = { limit, name: facts.name || target.platform };
		}
	} );
	return found;
}

/**
 * Moves one entry of a list to another place.
 *
 * @param {number[]} list The list.
 * @param {number}   from Where the entry is.
 * @param {number}   to   Where it goes.
 * @return {number[]} A new list.
 */
function moved( list, from, to ) {
	if ( to < 0 || to >= list.length || from === to ) {
		return list;
	}
	const next = [ ...list ];
	const [ entry ] = next.splice( from, 1 );
	next.splice( to, 0, entry );
	return next;
}

/**
 * Describes an image the screen knows nothing about yet.
 *
 * @param {Object} mediaInfo What is known about attachments, by ID.
 * @param {number} id        The attachment ID.
 * @return {Object} What is known, or a stand-in with its ID as its name.
 */
function infoOf( mediaInfo, id ) {
	return mediaInfo[ id ] || { id, thumb: '', title: `#${ id }` };
}

/**
 * A row of numbered images, each with buttons to move it and, where allowed, to take it out.
 *
 * Images can also be dragged into place. The buttons do the same for anyone
 * who does not use a mouse.
 *
 * @param {Object}                    props          Component props.
 * @param {Object[]}                  props.items    The images, in order, as the API or the Media Library describes them.
 * @param {string}                    props.label    What the list is, for screen readers.
 * @param {boolean}                   props.large    Whether the images are drawn large, as in the arrange dialog.
 * @param {?(id: number) => string}   props.badgeOf  The word on an image, such as "Shared"; null for none.
 * @param {?(list: number[]) => void} props.onOrder  Called with the IDs in their new order; null when the order is fixed here.
 * @param {?(id: number) => void}     props.onRemove Called to take an image out; null when none can be.
 * @param {?(id: number) => string}   props.removeOf The label of an image's remove button.
 * @param {?() => void}               props.onAdd    Called by the add tile; null for no add tile.
 * @param {string}                    props.addLabel The add tile's label.
 * @param {boolean}                   props.disabled Whether the buttons are off while something is saved.
 * @return {Element} The list.
 */
export function MediaTiles( {
	items,
	label,
	large = false,
	badgeOf = null,
	onOrder = null,
	onRemove = null,
	removeOf = null,
	onAdd = null,
	addLabel = '',
	disabled = false,
} ) {
	const dragged = useRef( null );
	const ids = items.map( ( item ) => item.id );
	const move = ( from, to ) => onOrder && onOrder( moved( ids, from, to ) );

	return (
		<ul
			className={ `socdis-media${ large ? ' is-large' : '' }` }
			aria-label={ label }
		>
			{ items.map( ( item, index ) => {
				const badge = badgeOf ? badgeOf( item.id ) : '';
				return (
					<li
						key={ item.id }
						className="socdis-media__tile"
						draggable={ !! onOrder && ! disabled }
						onDragStart={ ( event ) => {
							dragged.current = index;
							event.dataTransfer.effectAllowed = 'move';
						} }
						onDragOver={ ( event ) => {
							if ( onOrder && dragged.current !== null ) {
								event.preventDefault();
							}
						} }
						onDrop={ ( event ) => {
							event.preventDefault();
							if ( dragged.current !== null ) {
								move( dragged.current, index );
							}
							dragged.current = null;
						} }
						onDragEnd={ () => {
							dragged.current = null;
						} }
					>
						{ item.thumb ? (
							<img src={ item.thumb } alt={ item.title } />
						) : (
							<span className="socdis-media__name">
								{ item.title }
							</span>
						) }
						<span
							className="socdis-media__order"
							aria-hidden="true"
						>
							{ index + 1 }
						</span>
						{ badge && (
							<span className="socdis-media__badge">
								{ badge }
							</span>
						) }
						{ ( onOrder || onRemove ) && (
							<span className="socdis-media__tools">
								{ onOrder && (
									<Button
										size="small"
										icon="arrow-left-alt2"
										className="socdis-media__earlier"
										label={ sprintf(
											/* translators: %s: name of an image. */
											__(
												'Move %s earlier',
												'social-dispatch'
											),
											item.title
										) }
										disabled={ disabled || index === 0 }
										accessibleWhenDisabled
										onClick={ () =>
											move( index, index - 1 )
										}
									/>
								) }
								{ onOrder && (
									<Button
										size="small"
										icon="arrow-right-alt2"
										className="socdis-media__later"
										label={ sprintf(
											/* translators: %s: name of an image. */
											__(
												'Move %s later',
												'social-dispatch'
											),
											item.title
										) }
										disabled={
											disabled ||
											index === items.length - 1
										}
										accessibleWhenDisabled
										onClick={ () =>
											move( index, index + 1 )
										}
									/>
								) }
								{ onRemove && (
									<Button
										size="small"
										icon="no-alt"
										label={
											removeOf
												? removeOf( item.id )
												: sprintf(
														/* translators: %s: name of an image. */
														__(
															'Remove %s',
															'social-dispatch'
														),
														item.title
													)
										}
										disabled={ disabled }
										accessibleWhenDisabled
										onClick={ () => onRemove( item.id ) }
									/>
								) }
							</span>
						) }
					</li>
				);
			} ) }
			{ onAdd && (
				<li className="socdis-media__tile is-add">
					<Button
						className="socdis-media__add"
						icon="plus-alt2"
						label={ addLabel }
						disabled={ disabled }
						accessibleWhenDisabled
						onClick={ onAdd }
					/>
				</li>
			) }
		</ul>
	);
}

/**
 * The label above a list of images, with how many there are against the limit.
 *
 * @param {Object} props       Component props.
 * @param {string} props.label The label.
 * @param {number} props.count How many images there are.
 * @param {number} props.limit How many fit.
 * @return {Element} The heading row.
 */
function MediaHead( { label, count, limit } ) {
	return (
		<Row className="socdis-media-head" align="baseline" gap={ 3 }>
			<p className="socdis-label">{ label }</p>
			<span
				className={ `socdis-media-head__count${
					count > limit ? ' is-over' : ''
				}` }
			>
				{ sprintf(
					/* translators: 1: number of images, 2: the most there may be. */
					__( '%1$d of %2$d', 'social-dispatch' ),
					count,
					limit
				) }
			</span>
		</Row>
	);
}

/**
 * The images a social post gives every account, in one order.
 *
 * As many fit as the ticked platform that takes the fewest allows.
 *
 * @param {Object} props       Component props.
 * @param {Object} props.share The item and what the user chose (useShare).
 * @return {Element} The field.
 */
export function SharedMediaField( { share } ) {
	const { media, mediaInfo, busy } = share;
	const { limit, name } = sharedLimit( share.targets );
	const items = media.map( ( id ) => infoOf( mediaInfo, id ) );
	const over = media.length - limit;

	return (
		<div className="socdis-media-field">
			<MediaHead
				label={ __( 'Media', 'social-dispatch' ) }
				count={ media.length }
				limit={ limit }
			/>
			<MediaTiles
				items={ items }
				label={ __( 'Media for every account', 'social-dispatch' ) }
				onOrder={ share.setMedia }
				onRemove={ ( id ) =>
					share.setMedia( media.filter( ( one ) => one !== id ) )
				}
				onAdd={
					media.length < limit
						? async () => {
								const chosen = await pickMedia();
								if ( chosen.length ) {
									share.addMedia( chosen );
									const next = [ ...media ];
									chosen.forEach( ( item ) => {
										if ( ! next.includes( item.id ) ) {
											next.push( item.id );
										}
									} );
									share.setMedia( next.slice( 0, limit ) );
								}
							}
						: null
				}
				addLabel={
					media.length
						? __( 'Add media', 'social-dispatch' )
						: __( 'Choose media', 'social-dispatch' )
				}
				disabled={ busy }
			/>
			<p className="socdis-muted">
				{ name
					? sprintf(
							/* translators: 1: platform name, 2: number of images. */
							_n(
								'Every account gets these, in this order. %1$s takes the fewest: %2$d.',
								'Every account gets these, in this order. %1$s takes the fewest: %2$d.',
								limit,
								'social-dispatch'
							),
							name,
							limit
						)
					: __(
							'Every account gets these, in this order.',
							'social-dispatch'
						) }
			</p>
			{ over > 0 && (
				<Notice status="warning" isDismissible={ false }>
					{ sprintf(
						/* translators: 1: platform name, 2: number of images allowed, 3: number of images to remove. */
						_n(
							'%1$s takes at most %2$d. Remove %3$d image, or leave images out for that account.',
							'%1$s takes at most %2$d. Remove %3$d images, or leave images out for that account.',
							over,
							'social-dispatch'
						),
						name,
						limit,
						over
					) }
				</Notice>
			) }
		</div>
	);
}

/**
 * Turns an account's stored choices into the lists the arrange dialog works on.
 *
 * @param {number[]} shared The shared images, in order.
 * @param {Object}   edit   The account's choices, as `storedEdit()` shapes them.
 * @return {{list: number[], extra: number[], hidden: number[]}} What the account posts in order, its own images, and the shared ones it leaves out.
 */
function startOf( shared, edit ) {
	if ( edit.media !== null ) {
		// A complete list of its own, stored before 2.3.0: the dialog shows it as shared and own images.
		const { extra, hidden } = choicesFor( shared, edit.media );
		return { list: [ ...edit.media ], extra, hidden };
	}
	return {
		list: arrangeMedia( shared, edit ),
		extra: ( edit.extra || [] ).filter( ( id ) => ! shared.includes( id ) ),
		hidden: ( edit.hidden || [] ).filter( ( id ) => shared.includes( id ) ),
	};
}

/**
 * The dialog in which all of one account's images are put in order: the
 * shared ones and its own, with shared ones it leaves out to put back.
 *
 * @param {Object}                   props         Component props.
 * @param {Object}                   props.target  The target, as the API returned it.
 * @param {Object}                   props.edit    The account's choices, as `storedEdit()` shapes them.
 * @param {number[]}                 props.shared  The shared images, in order.
 * @param {Object}                   props.facts   The platform's facts.
 * @param {Object}                   props.share   The item and what the user chose (useShare).
 * @param {(change: Object) => void} props.onDone  Called with the account's new choices.
 * @param {() => void}               props.onClose Closes the dialog.
 * @return {Element} The dialog.
 */
export function ArrangeDialog( {
	target,
	edit,
	shared,
	facts,
	share,
	onDone,
	onClose,
} ) {
	const [ state, setState ] = useState( () => startOf( shared, edit ) );
	const { list, extra, hidden } = state;
	const limit = mediaLimit( facts );
	const name = facts.name || target.platform;
	const isShared = ( id ) => shared.includes( id );

	const remove = ( id ) =>
		setState( {
			list: list.filter( ( one ) => one !== id ),
			extra: extra.filter( ( one ) => one !== id ),
			hidden: isShared( id ) ? [ ...hidden, id ] : hidden,
		} );

	const putBack = ( id ) =>
		setState( {
			list: [ ...list, id ],
			extra,
			hidden: hidden.filter( ( one ) => one !== id ),
		} );

	const add = async () => {
		const chosen = await pickMedia();
		if ( ! chosen.length ) {
			return;
		}
		share.addMedia( chosen );
		const next = { list: [ ...list ], extra: [ ...extra ], hidden };
		chosen.forEach( ( item ) => {
			if ( next.list.includes( item.id ) || next.list.length >= limit ) {
				return;
			}
			next.list.push( item.id );
			if ( isShared( item.id ) ) {
				next.hidden = next.hidden.filter( ( one ) => one !== item.id );
			} else {
				next.extra.push( item.id );
			}
		} );
		setState( next );
	};

	const done = () => {
		const plain = arrangeMedia( shared, { extra, hidden } );
		onDone( {
			media: null,
			extra,
			hidden,
			order:
				JSON.stringify( plain ) === JSON.stringify( list )
					? null
					: list,
		} );
	};

	return (
		<Modal
			className="socdis-arrange"
			title={ sprintf(
				/* translators: %s: account label. */
				__( 'Media for %s', 'social-dispatch' ),
				target.account_label
			) }
			size="large"
			onRequestClose={ onClose }
		>
			<Stack gap={ 4 }>
				<Row
					className="socdis-arrange__intro"
					align="flex-start"
					gap={ 4 }
				>
					<p className="socdis-muted">
						{ sprintf(
							/* translators: %s: platform name. */
							__(
								'Drag the images into the order %s should show them, or use the arrows. Shared images go to every account; the others only to this one.',
								'social-dispatch'
							),
							name
						) }
					</p>
					<span
						className={ `socdis-media-head__count${
							list.length > limit ? ' is-over' : ''
						}` }
					>
						{ sprintf(
							/* translators: 1: number of images, 2: the most there may be. */
							__( '%1$d of %2$d', 'social-dispatch' ),
							list.length,
							limit
						) }
					</span>
				</Row>
				{ list.length > 0 ? (
					<MediaTiles
						large
						items={ list.map( ( id ) =>
							infoOf( share.mediaInfo, id )
						) }
						label={ sprintf(
							/* translators: %s: account label. */
							__( 'Media for %s', 'social-dispatch' ),
							target.account_label
						) }
						badgeOf={ ( id ) =>
							isShared( id )
								? __( 'Shared', 'social-dispatch' )
								: __( 'Only here', 'social-dispatch' )
						}
						onOrder={ ( next ) =>
							setState( { ...state, list: next } )
						}
						onRemove={ remove }
						removeOf={ ( id ) => {
							const title = infoOf( share.mediaInfo, id ).title;
							return isShared( id )
								? sprintf(
										/* translators: 1: name of an image, 2: account label. */
										__(
											'Leave %1$s out for %2$s',
											'social-dispatch'
										),
										title,
										target.account_label
									)
								: sprintf(
										/* translators: 1: name of an image, 2: account label. */
										__(
											'Remove %1$s from %2$s',
											'social-dispatch'
										),
										title,
										target.account_label
									);
						} }
					/>
				) : (
					<p className="socdis-note">
						{ __(
							'This account posts no images.',
							'social-dispatch'
						) }
					</p>
				) }
				{ list.length > limit && (
					<Notice status="warning" isDismissible={ false }>
						{ sprintf(
							/* translators: 1: platform name, 2: number of images. */
							__(
								'%1$s takes at most %2$d images in a post.',
								'social-dispatch'
							),
							name,
							limit
						) }
					</Notice>
				) }
				{ hidden.length > 0 && (
					<div className="socdis-arrange__left-out">
						<p className="socdis-label">
							{ __(
								'Shared, but left out here',
								'social-dispatch'
							) }
						</p>
						<MediaTiles
							items={ hidden.map( ( id ) =>
								infoOf( share.mediaInfo, id )
							) }
							label={ __(
								'Shared images left out for this account',
								'social-dispatch'
							) }
						/>
						<Row gap={ 2 }>
							{ hidden.map( ( id ) => (
								<Button
									key={ id }
									variant="link"
									disabled={ list.length >= limit }
									accessibleWhenDisabled
									onClick={ () => putBack( id ) }
								>
									{ sprintf(
										/* translators: %s: name of an image. */
										__( 'Put back %s', 'social-dispatch' ),
										infoOf( share.mediaInfo, id ).title
									) }
								</Button>
							) ) }
						</Row>
					</div>
				) }
				<Row className="socdis-arrange__buttons" gap={ 3 }>
					<Button
						__next40pxDefaultSize
						variant="secondary"
						disabled={ list.length >= limit }
						accessibleWhenDisabled
						onClick={ add }
					>
						{ sprintf(
							/* translators: %s: platform name. */
							__( 'Add images for %s', 'social-dispatch' ),
							name
						) }
					</Button>
					<span className="socdis-arrange__end">
						<Button
							__next40pxDefaultSize
							variant="tertiary"
							onClick={ onClose }
						>
							{ __( 'Cancel', 'social-dispatch' ) }
						</Button>
						<Button
							__next40pxDefaultSize
							variant="primary"
							onClick={ () => {
								done();
								onClose();
							} }
						>
							{ __( 'Done', 'social-dispatch' ) }
						</Button>
					</span>
				</Row>
			</Stack>
		</Modal>
	);
}

/**
 * One account's images: the shared ones it posts and its own, in its order,
 * with the way to arrange them.
 *
 * @param {Object}                   props          Component props.
 * @param {Object}                   props.target   The target, as the API returned it.
 * @param {Object}                   props.edit     The account's choices, as `storedEdit()` shapes them.
 * @param {number[]}                 props.shared   The shared images, in order.
 * @param {number[]}                 props.media    What the account posts, in order.
 * @param {Object}                   props.facts    The platform's facts, for an event those of an event.
 * @param {boolean}                  props.event    Whether the account makes an event, whose first image is its cover.
 * @param {Object}                   props.share    The item and what the user chose (useShare).
 * @param {(change: Object) => void} props.onChange Called with the account's new choices.
 * @return {Element} The field.
 */
export function AccountMedia( {
	target,
	edit,
	shared,
	media,
	facts,
	event,
	share,
	onChange,
} ) {
	const [ arranging, setArranging ] = useState( false );
	const limit = mediaLimit( facts );
	const own = media.filter( ( id ) => ! shared.includes( id ) ).length;
	const sharedHere = media.length - own;
	const left = shared.filter( ( id ) => ! media.includes( id ) ).length;

	let help = '';
	if ( media.length === 0 && shared.length === 0 ) {
		help = __(
			'No images. Add some for this account only, if you like.',
			'social-dispatch'
		);
	} else if ( own === 0 && left === 0 ) {
		help = __(
			'The shared images. Add more for this account only, or change their order here.',
			'social-dispatch'
		);
	} else if ( left === 0 ) {
		help = sprintf(
			/* translators: 1: number of shared images, 2: number of images only this account posts. */
			__(
				'%1$d shared and %2$d only for this account.',
				'social-dispatch'
			),
			sharedHere,
			own
		);
	} else if ( own === 0 ) {
		help = sprintf(
			/* translators: 1: number of shared images posted, 2: number of shared images left out. */
			__(
				'%1$d shared; %2$d shared left out for this account.',
				'social-dispatch'
			),
			sharedHere,
			left
		);
	} else {
		help = sprintf(
			/* translators: 1: number of shared images posted, 2: number of images only this account posts, 3: number of shared images left out. */
			__(
				'%1$d shared, %2$d only for this account and %3$d shared left out.',
				'social-dispatch'
			),
			sharedHere,
			own,
			left
		);
	}

	return (
		<div className="socdis-media-field">
			<MediaHead
				label={
					event
						? __(
								'Images (the first is the cover)',
								'social-dispatch'
							)
						: __( 'Media', 'social-dispatch' )
				}
				count={ media.length }
				limit={ limit }
			/>
			{ media.length > 0 && (
				<MediaTiles
					items={ media.map( ( id ) =>
						infoOf( share.mediaInfo, id )
					) }
					label={ sprintf(
						/* translators: %s: account label. */
						__( 'Media for %s', 'social-dispatch' ),
						target.account_label
					) }
					badgeOf={ ( id ) =>
						shared.includes( id )
							? ''
							: __( 'Only here', 'social-dispatch' )
					}
				/>
			) }
			<Row gap={ 3 }>
				<Button
					variant="link"
					disabled={ share.busy }
					accessibleWhenDisabled
					onClick={ () => setArranging( true ) }
				>
					{ __( 'Arrange for this account', 'social-dispatch' ) }
				</Button>
			</Row>
			<p className="socdis-muted">{ help }</p>
			{ arranging && (
				<ArrangeDialog
					target={ target }
					edit={ edit }
					shared={ shared }
					facts={ facts }
					share={ share }
					onDone={ onChange }
					onClose={ () => setArranging( false ) }
				/>
			) }
		</div>
	);
}
