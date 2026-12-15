/**
 * Converting and cropping an image for one account.
 *
 * The author decides: nothing is converted or cropped until they press a
 * button (Dave's decision 2026-12-15). What they ask for is stored with the
 * account's version of the post under `edits`, is part of the approved
 * content, and is prepared on the server just before the post is checked or
 * sent (src/Media/Preparer.php). The Media Library file is never changed.
 */

/**
 * WordPress dependencies
 */
import { Button, Modal } from '@wordpress/components';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

/**
 * The names people know file types by.
 *
 * @type {Object<string, string>}
 */
const TYPE_NAMES = {
	'image/jpeg': 'JPEG',
	'image/png': 'PNG',
	'image/webp': 'WebP',
	'image/gif': 'GIF',
};

/**
 * Shapes offered for a crop, as width divided by height.
 *
 * @type {{label: string, ratio: number}[]}
 */
const SHAPES = [
	{ label: '1:1', ratio: 1 },
	{ label: '4:5', ratio: 0.8 },
	{ label: '1.91:1', ratio: 1.91 },
	{ label: '16:9', ratio: 16 / 9 },
];

/**
 * Names a file type.
 *
 * @param {string} type A MIME type.
 * @return {string} Such as "JPEG".
 */
export function typeName( type ) {
	return (
		TYPE_NAMES[ type ] || ( type.split( '/' )[ 1 ] || type ).toUpperCase()
	);
}

/**
 * The shapes a platform takes, for the crop dialog.
 *
 * @param {Object} facts The platform's facts from the boot data.
 * @return {{label: string, ratio: number}[]} The shapes within the platform's limits.
 */
export function shapesFor( facts ) {
	const min = facts.ratio_min || 0;
	const max = facts.ratio_max || 0;
	return SHAPES.filter(
		( shape ) =>
			( ! min || shape.ratio >= min - 0.001 ) &&
			( ! max || shape.ratio <= max + 0.001 )
	);
}

/**
 * Works out what keeps an image from being sent to a platform as it is.
 *
 * @param {Object} item  The image: `mime`, `bytes`, `width` and `height`, as the API or the Media Library gave them.
 * @param {Object} facts The platform's facts from the boot data.
 * @param {Object} edit  What the author already asked for this image, if anything.
 * @return {{convertTo: string, tooBig: boolean, badShape: boolean}} The type to convert to (empty when the type is fine), whether the file is over the size limit, and whether its shape is outside the platform's limits.
 */
export function imageProblems( item, facts, edit = {} ) {
	const types = facts.image_types || [];
	let convertTo = '';
	if ( types.length && item.mime && ! types.includes( item.mime ) ) {
		convertTo = types.includes( 'image/jpeg' ) ? 'image/jpeg' : types[ 0 ];
	}
	const tooBig =
		facts.image_bytes > 0 &&
		item.bytes > 0 &&
		item.bytes > facts.image_bytes;
	let ratio = item.width && item.height ? item.width / item.height : 0;
	if ( edit.crop && ratio ) {
		ratio =
			( edit.crop[ 2 ] * item.width ) / ( edit.crop[ 3 ] * item.height );
	}
	const rounded = Math.round( ratio * 100 ) / 100;
	const badShape =
		rounded > 0 &&
		( ( facts.ratio_min > 0 && rounded < facts.ratio_min ) ||
			( facts.ratio_max > 0 && rounded > facts.ratio_max ) );
	return { convertTo, tooBig, badShape };
}

/**
 * Formats a file size the way WordPress does.
 *
 * @param {number} bytes A size in bytes.
 * @return {string} Such as "8 MB".
 */
function size( bytes ) {
	if ( bytes >= 1000000 ) {
		return sprintf(
			/* translators: %s: number of megabytes. */
			__( '%s MB', 'social-dispatch' ),
			String( Math.round( ( bytes / 1000000 ) * 10 ) / 10 )
		);
	}
	return sprintf(
		/* translators: %s: number of kilobytes. */
		__( '%s KB', 'social-dispatch' ),
		String( Math.round( bytes / 1000 ) )
	);
}

/**
 * Shows the part of an image a crop keeps.
 *
 * The box takes the crop's shape, so the image inside can be placed exactly.
 *
 * @param {Object}   props       Component props.
 * @param {Object}   props.item  The image, with `url`, `width` and `height`.
 * @param {number[]} props.crop  The crop: x, y, width and height as shares of the image.
 * @param {string}   props.alt   The image's alternative text.
 * @param {Object}   props.style Extra styles for the box.
 * @return {Element} The cropped image.
 */
export function CroppedImage( { item, crop, alt = '', style = {} } ) {
	const [ x, y, w, h ] = crop;
	return (
		<span
			className="socdis-cropped"
			style={ {
				aspectRatio: `${ w * item.width } / ${ h * item.height }`,
				...style,
			} }
		>
			<img
				src={ item.url }
				alt={ alt }
				style={ {
					width: `${ 100 / w }%`,
					height: `${ 100 / h }%`,
					left: `${ ( -x / w ) * 100 }%`,
					top: `${ ( -y / h ) * 100 }%`,
				} }
			/>
		</span>
	);
}

/**
 * The largest crop of a shape that fits the image, centred.
 *
 * @param {number} ratio  The shape, as width divided by height.
 * @param {number} width  The image's width in pixels.
 * @param {number} height The image's height in pixels.
 * @return {number[]} The crop: x, y, width and height as shares.
 */
export function centredCrop( ratio, width, height ) {
	const imageRatio = width / height;
	if ( ratio >= imageRatio ) {
		const h = imageRatio / ratio;
		return [ 0, ( 1 - h ) / 2, 1, h ];
	}
	const w = ratio / imageRatio;
	return [ ( 1 - w ) / 2, 0, w, 1 ];
}

/**
 * Keeps a crop inside the image and no smaller than the server accepts.
 *
 * @param {number[]} crop The crop: x, y, width and height as shares.
 * @return {number[]} The crop, inside the image, each share to four decimals.
 */
function clamp( crop ) {
	const min = 0.05;
	let [ x, y, w, h ] = crop;
	w = Math.min( 1, Math.max( min, w ) );
	h = Math.min( 1, Math.max( min, h ) );
	x = Math.min( 1 - w, Math.max( 0, x ) );
	y = Math.min( 1 - h, Math.max( 0, y ) );
	return [ x, y, w, h ].map( ( v ) => Math.round( v * 10000 ) / 10000 );
}

/**
 * The dialog that sets a crop: a box over the image that can be moved and
 * resized, with the platform's shapes and a free shape.
 *
 * The box moves by dragging it or with the arrow keys, and resizes by
 * dragging its corner or with Shift and the arrow keys.
 *
 * @param {Object}                    props         Component props.
 * @param {Object}                    props.item    The image, with `url`, `width`, `height` and `title`.
 * @param {Object}                    props.facts   The platform's facts from the boot data.
 * @param {?number[]}                 props.crop    The crop stored so far; null for none.
 * @param {(crop: ?number[]) => void} props.onApply Called with the crop to keep; null to keep the whole image.
 * @param {() => void}                props.onClose Called when the dialog closes without a change.
 * @return {Element} The dialog.
 */
export function CropDialog( { item, facts, crop, onApply, onClose } ) {
	const shapes = shapesFor( facts );
	const [ box, setBox ] = useState( crop || [ 0, 0, 1, 1 ] );
	const [ shape, setShape ] = useState( null );
	const area = useRef( null );
	const drag = useRef( null );
	const imageRatio = item.width / item.height;

	/**
	 * Sets the box to a shape, as large as fits and centred.
	 *
	 * @param {?number} ratio The shape; null for a free one.
	 * @return {void}
	 */
	const choose = ( ratio ) => {
		setShape( ratio );
		if ( ratio ) {
			setBox( clamp( centredCrop( ratio, item.width, item.height ) ) );
		}
	};

	/**
	 * Resizes the box from its bottom-right corner, keeping the chosen shape.
	 *
	 * @param {number[]} from The box before the change.
	 * @param {number}   dw   Change in width, as a share.
	 * @param {number}   dh   Change in height, as a share.
	 * @return {number[]} The new box.
	 */
	const resize = ( from, dw, dh ) => {
		let w = from[ 2 ] + dw;
		let h = from[ 3 ] + dh;
		if ( shape ) {
			// Width follows height through the shape and the image's own proportions.
			h =
				Math.abs( dw ) > Math.abs( dh )
					? ( w * imageRatio ) / shape
					: h;
			w = ( h * shape ) / imageRatio;
			if ( from[ 0 ] + w > 1 ) {
				w = 1 - from[ 0 ];
				h = ( w * imageRatio ) / shape;
			}
			if ( from[ 1 ] + h > 1 ) {
				h = 1 - from[ 1 ];
				w = ( h * shape ) / imageRatio;
			}
		}
		return clamp( [
			from[ 0 ],
			from[ 1 ],
			Math.min( w, 1 - from[ 0 ] ),
			Math.min( h, 1 - from[ 1 ] ),
		] );
	};

	useEffect( () => {
		/**
		 * Follows the pointer while the box is dragged.
		 *
		 * @param {PointerEvent} event The pointer event.
		 * @return {void}
		 */
		const move = ( event ) => {
			const current = drag.current;
			if ( ! current || ! area.current ) {
				return;
			}
			const rect = area.current.getBoundingClientRect();
			const dx = ( event.clientX - current.x ) / rect.width;
			const dy = ( event.clientY - current.y ) / rect.height;
			const from = current.box;
			setBox(
				current.mode === 'move'
					? clamp( [
							from[ 0 ] + dx,
							from[ 1 ] + dy,
							from[ 2 ],
							from[ 3 ],
						] )
					: resize( from, dx, dy )
			);
		};
		/**
		 * Ends a drag.
		 *
		 * @return {void}
		 */
		const stop = () => {
			drag.current = null;
		};
		window.addEventListener( 'pointermove', move );
		window.addEventListener( 'pointerup', stop );
		return () => {
			window.removeEventListener( 'pointermove', move );
			window.removeEventListener( 'pointerup', stop );
		};
	} );

	/**
	 * Starts dragging the box or its corner.
	 *
	 * @param {PointerEvent} event The pointer event.
	 * @param {string}       mode  "move" or "resize".
	 * @return {void}
	 */
	const start = ( event, mode ) => {
		event.preventDefault();
		event.stopPropagation();
		drag.current = { mode, x: event.clientX, y: event.clientY, box };
	};

	/**
	 * Moves or resizes the box with the keyboard.
	 *
	 * @param {KeyboardEvent} event The key event.
	 * @return {void}
	 */
	const key = ( event ) => {
		const step = 0.01;
		const moves = {
			ArrowLeft: [ -step, 0 ],
			ArrowRight: [ step, 0 ],
			ArrowUp: [ 0, -step ],
			ArrowDown: [ 0, step ],
		};
		const delta = moves[ event.key ];
		if ( ! delta ) {
			return;
		}
		event.preventDefault();
		setBox(
			event.shiftKey
				? resize( box, delta[ 0 ], delta[ 1 ] )
				: clamp( [
						box[ 0 ] + delta[ 0 ],
						box[ 1 ] + delta[ 1 ],
						box[ 2 ],
						box[ 3 ],
					] )
		);
	};

	const pixels = sprintf(
		/* translators: 1: width in pixels, 2: height in pixels. */
		__( '%1$d × %2$d pixels', 'social-dispatch' ),
		Math.round( box[ 2 ] * item.width ),
		Math.round( box[ 3 ] * item.height )
	);
	const whole =
		box[ 0 ] === 0 && box[ 1 ] === 0 && box[ 2 ] >= 1 && box[ 3 ] >= 1;

	return (
		<Modal
			title={ sprintf(
				/* translators: 1: image name, 2: platform name. */
				__( 'Crop %1$s for %2$s', 'social-dispatch' ),
				item.title || __( 'image', 'social-dispatch' ),
				facts.name
			) }
			onRequestClose={ onClose }
			className="socdis-crop-dialog"
			size="large"
		>
			<div
				className="socdis-row socdis-row--tight"
				role="group"
				aria-label={ __( 'Shape', 'social-dispatch' ) }
			>
				{ shapes.map( ( one ) => (
					<Button
						key={ one.label }
						variant="secondary"
						isPressed={ shape === one.ratio }
						onClick={ () => choose( one.ratio ) }
					>
						{ one.label }
					</Button>
				) ) }
				<Button
					variant="secondary"
					isPressed={ shape === null }
					onClick={ () => choose( null ) }
				>
					{ __( 'Free', 'social-dispatch' ) }
				</Button>
			</div>
			<div
				className="socdis-crop"
				ref={ area }
				style={ {
					aspectRatio: `${ item.width } / ${ item.height }`,
					// The width follows the height left in the dialog (about 70% of the window, less its own rows), so a tall image keeps its shape and the buttons stay in view.
					width: `min(100%, calc(max(200px, 70vh - 310px) * ${ item.width } / ${ item.height }))`,
				} }
			>
				<img src={ item.url } alt="" draggable={ false } />
				<div
					className="socdis-crop__box"
					role="slider"
					tabIndex={ 0 }
					aria-label={ __(
						'Crop area. Arrow keys move it; Shift and arrow keys resize it.',
						'social-dispatch'
					) }
					aria-valuetext={ pixels }
					aria-valuenow={ Math.round( box[ 2 ] * 100 ) }
					style={ {
						left: `${ box[ 0 ] * 100 }%`,
						top: `${ box[ 1 ] * 100 }%`,
						width: `${ box[ 2 ] * 100 }%`,
						height: `${ box[ 3 ] * 100 }%`,
					} }
					onPointerDown={ ( event ) => start( event, 'move' ) }
					onKeyDown={ key }
				>
					<span
						className="socdis-crop__handle"
						aria-hidden="true"
						onPointerDown={ ( event ) => start( event, 'resize' ) }
					/>
				</div>
			</div>
			<p className="socdis-muted">{ pixels }</p>
			<div className="socdis-row socdis-row--tight">
				<Button
					variant="primary"
					onClick={ () => onApply( whole ? null : clamp( box ) ) }
				>
					{ __( 'Use this crop', 'social-dispatch' ) }
				</Button>
				<Button variant="tertiary" onClick={ onClose }>
					{ __( 'Cancel', 'social-dispatch' ) }
				</Button>
			</div>
		</Modal>
	);
}

/**
 * A small picture of an image, cropped when it is cropped for the account.
 *
 * @param {Object}    props      Component props.
 * @param {Object}    props.item The media item.
 * @param {?number[]} props.crop The crop; null for none.
 * @return {Element} The picture, or the file's name when there is none.
 */
function Thumb( { item, crop } ) {
	const alt = item.alt || item.title || '';
	if ( crop ) {
		return <CroppedImage item={ item } crop={ crop } alt={ alt } />;
	}
	if ( item.thumb ) {
		return <img src={ item.thumb } alt={ alt } />;
	}
	return <span>{ item.title }</span>;
}

/**
 * The images of one account's version, each with what keeps it from being
 * sent and the buttons that fix it: Convert, Make smaller and Crop.
 *
 * @param {Object}                  props          Component props.
 * @param {Object[]}                props.items    The media, as the API or the Media Library gave them.
 * @param {Object}                  props.edits    Edits by attachment ID.
 * @param {Object}                  props.facts    The platform's facts from the boot data.
 * @param {(edits: Object) => void} props.onChange Called with all the edits after one changed.
 * @return {Element} The list.
 */
export function MediaEdits( { items, edits, facts, onChange } ) {
	const [ cropping, setCropping ] = useState( null );

	/**
	 * Changes one image's edit, dropping it when it asks for nothing.
	 *
	 * @param {number}  id     The attachment ID.
	 * @param {?Object} fields The fields to change; null to drop the edit.
	 * @return {void}
	 */
	const change = ( id, fields ) => {
		const next = { ...edits };
		const merged = fields ? { ...( edits[ id ] || {} ), ...fields } : {};
		Object.keys( merged ).forEach( ( field ) => {
			if ( merged[ field ] === null || merged[ field ] === undefined ) {
				delete merged[ field ];
			}
		} );
		if ( Object.keys( merged ).length ) {
			next[ id ] = merged;
		} else {
			delete next[ id ];
		}
		onChange( next );
	};

	return (
		<ul
			className="socdis-media-edits"
			aria-label={ __( 'Media', 'social-dispatch' ) }
		>
			{ items.map( ( item ) => {
				const edit = edits[ item.id ] || {};
				const image = ( item.mime || '' ).startsWith( 'image/' );
				const { convertTo, tooBig, badShape } = image
					? imageProblems( item, facts, edit )
					: {};
				const converted = edit.type || ( edit.fit ? item.mime : '' );
				const canCrop = image && item.url && item.width && item.height;
				const notes = [];
				if ( edit.type ) {
					notes.push(
						sprintf(
							/* translators: %s: file type, such as JPEG. */
							__( 'Will be sent as %s.', 'social-dispatch' ),
							typeName( edit.type )
						)
					);
					if (
						edit.type === 'image/jpeg' &&
						item.mime !== 'image/jpeg'
					) {
						notes.push(
							__(
								'Any transparent areas become white.',
								'social-dispatch'
							)
						);
					}
				}
				if ( converted && item.mime === 'image/gif' ) {
					notes.push(
						__(
							'Only the first frame of an animation is sent.',
							'social-dispatch'
						)
					);
				}
				if ( edit.fit && facts.image_bytes > 0 ) {
					notes.push(
						sprintf(
							/* translators: %s: file size limit, such as 8 MB. */
							__(
								'Made smaller if needed to fit %s.',
								'social-dispatch'
							),
							size( facts.image_bytes )
						)
					);
				}
				if ( edit.crop ) {
					notes.push(
						__( 'Cropped for this account.', 'social-dispatch' )
					);
				}
				const problems = [];
				if ( convertTo && ! edit.type ) {
					problems.push(
						sprintf(
							/* translators: 1: platform name, 2: file type it does not take, such as PNG. */
							__(
								'%1$s does not take %2$s images.',
								'social-dispatch'
							),
							facts.name,
							typeName( item.mime )
						)
					);
				}
				if ( tooBig && ! edit.fit ) {
					problems.push(
						sprintf(
							/* translators: 1: file size, 2: platform name, 3: its limit. */
							__(
								'It is %1$s; %2$s takes up to %3$s.',
								'social-dispatch'
							),
							size( item.bytes ),
							facts.name,
							size( facts.image_bytes )
						)
					);
				}
				if ( badShape ) {
					problems.push(
						sprintf(
							/* translators: %s: platform name. */
							__(
								'Its shape is outside what %s takes: crop it.',
								'social-dispatch'
							),
							facts.name
						)
					);
				}
				let fixLabel = '';
				if ( convertTo && ! edit.type ) {
					fixLabel = tooBig
						? sprintf(
								/* translators: %s: file type, such as JPEG. */
								__(
									'Convert to %s and make smaller',
									'social-dispatch'
								),
								typeName( convertTo )
							)
						: sprintf(
								/* translators: %s: file type, such as JPEG. */
								__( 'Convert to %s', 'social-dispatch' ),
								typeName( convertTo )
							);
				} else if ( tooBig && ! edit.fit ) {
					fixLabel = __( 'Make smaller', 'social-dispatch' );
				}
				return (
					<li key={ item.id } className="socdis-media-edits__item">
						<span className="socdis-media-edits__thumb">
							<Thumb
								item={ item }
								crop={ canCrop ? edit.crop : null }
							/>
						</span>
						<span className="socdis-media-edits__body">
							{ problems.map( ( problem ) => (
								<span
									key={ problem }
									className="socdis-counter socdis-counter--over"
								>
									{ problem }
								</span>
							) ) }
							{ notes.map( ( note ) => (
								<span key={ note } className="socdis-muted">
									{ note }
								</span>
							) ) }
							<span className="socdis-row socdis-row--tight">
								{ fixLabel && (
									<Button
										variant="secondary"
										size="compact"
										onClick={ () =>
											change( item.id, {
												type: convertTo || edit.type,
												// Made smaller only when it is too large as it is.
												fit: tooBig || edit.fit,
											} )
										}
									>
										{ fixLabel }
									</Button>
								) }
								{ canCrop && (
									<Button
										variant="secondary"
										size="compact"
										onClick={ () => setCropping( item ) }
									>
										{ edit.crop
											? __(
													'Change crop',
													'social-dispatch'
												)
											: __( 'Crop', 'social-dispatch' ) }
									</Button>
								) }
								{ Object.keys( edit ).length > 0 && (
									<Button
										variant="link"
										onClick={ () =>
											change( item.id, null )
										}
									>
										{ __(
											'Use the original',
											'social-dispatch'
										) }
									</Button>
								) }
							</span>
						</span>
					</li>
				);
			} ) }
			{ cropping && (
				<CropDialog
					item={ cropping }
					facts={ facts }
					crop={ ( edits[ cropping.id ] || {} ).crop || null }
					onApply={ ( crop ) => {
						change( cropping.id, { crop } );
						setCropping( null );
					} }
					onClose={ () => setCropping( null ) }
				/>
			) }
		</ul>
	);
}
