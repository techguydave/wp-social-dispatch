<?php
/**
 * WordPress's Imagick image editor, able to lay an image on white.
 *
 * @package SocialDispatch
 * @since   1.4.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Media;

/**
 * Used only while Preparer works on an image.
 *
 * Keeps the first frame of an animated image, so the result is a still
 * image, and lays it on white so transparent areas do not turn black in a
 * JPEG.
 *
 * @since 1.4.0
 */
class FlatteningImagick extends \WP_Image_Editor_Imagick {

	/**
	 * Lays the image on a white background, removing its transparency.
	 *
	 * @since 1.4.0
	 *
	 * @return bool Whether the image was changed.
	 */
	public function flatten_onto_white(): bool {
		if ( ! $this->image instanceof \Imagick ) {
			return false;
		}
		try {
			$this->first_frame();
			$this->image->setImageBackgroundColor( 'white' );
			$this->image = $this->image->mergeImageLayers( \Imagick::LAYERMETHOD_FLATTEN );
			return true;
		} catch ( \Exception $e ) {
			return false;
		}
	}

	/**
	 * Keeps only the first frame of an animated image.
	 *
	 * @since 1.4.0
	 *
	 * @return void
	 */
	public function first_frame(): void {
		if ( $this->image instanceof \Imagick && $this->image->getNumberImages() > 1 ) {
			$this->image->setIteratorIndex( 0 );
			$this->image = $this->image->getImage();
		}
	}
}
