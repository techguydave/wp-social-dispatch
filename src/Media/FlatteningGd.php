<?php
/**
 * WordPress's GD image editor, able to lay an image on white.
 *
 * @package SocialDispatch
 * @since   1.4.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Media;

/**
 * Used only while Preparer works on an image.
 *
 * A transparent PNG, WebP or GIF saved as JPEG through GD turns its
 * transparent areas black. Laying it on white first keeps it looking as it
 * does on a white page. GD reads only the first frame of an animated GIF, so
 * the result is already a still image.
 *
 * @since 1.4.0
 */
class FlatteningGd extends \WP_Image_Editor_GD {

	/**
	 * Lays the image on a white background, removing its transparency.
	 *
	 * @since 1.4.0
	 *
	 * @return bool Whether the image was changed.
	 */
	public function flatten_onto_white(): bool {
		$image = $this->image;
		// PHP 8 holds GD images as objects; the plugin needs PHP 8.2.
		if ( ! is_object( $image ) ) {
			return false;
		}
		$width  = imagesx( $image );
		$height = imagesy( $image );
		$canvas = imagecreatetruecolor( max( 1, $width ), max( 1, $height ) );
		if ( false === $canvas ) {
			return false;
		}
		$white = imagecolorallocate( $canvas, 255, 255, 255 );
		if ( false === $white ) {
			return false;
		}
		imagefilledrectangle( $canvas, 0, 0, $width, $height, $white );
		imagealphablending( $canvas, true );
		imagecopy( $canvas, $image, 0, 0, 0, 0, $width, $height );
		$this->image = $canvas;
		return true;
	}
}
