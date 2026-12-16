<?php
/**
 * Makes the file an account is sent when its author converted or cropped an image.
 *
 * @package SocialDispatch
 * @since   1.4.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Media;

use SocialDispatch\Adapters\Capabilities;
use SocialDispatch\Adapters\Media;

/**
 * Prepares an image from its attachment and an ImageEdit.
 *
 * The attachment is never changed. The prepared file is written to
 * `uploads/social-dispatch/` under a name made from the attachment, its file
 * and the edit, so the same edit gives the same file and the work is done once.
 * Instagram and Threads fetch media from a public address, which is why the
 * file sits in the uploads folder. Files not used for 30 days are removed; a
 * removed file is simply made again when it is needed.
 *
 * It uses WordPress's own image editor (GD or Imagick on the host), so what it
 * can read depends on the host. When it cannot do what was asked, it says so,
 * and the target is not sent (Validator lists the reason).
 *
 * @since 1.4.0
 */
final class Preparer {

	/**
	 * The folder under the uploads folder that holds prepared files.
	 *
	 * @since 1.4.0
	 * @var string
	 */
	public const DIR = 'social-dispatch';

	/**
	 * How long a prepared file is kept after it was last made or used, in seconds.
	 *
	 * @since 1.4.0
	 * @var int
	 */
	public const KEEP = 30 * 86400;

	/**
	 * JPEG and WebP quality, from the first try to the last, when an image must fit a file size limit.
	 *
	 * @since 1.4.0
	 * @var int[]
	 */
	private const QUALITIES = array( 86, 78, 70 );

	/**
	 * How often an image is made smaller, by a sixth each time, before giving up on a file size limit.
	 *
	 * @since 1.4.0
	 * @var int
	 */
	private const SHRINK_STEPS = 10;

	/**
	 * File extension for each type an image can be converted to.
	 *
	 * @since 1.4.0
	 * @var array<string, string>
	 */
	private const EXTENSIONS = array(
		'image/jpeg' => 'jpg',
		'image/png'  => 'png',
		'image/webp' => 'webp',
		'image/gif'  => 'gif',
	);

	/**
	 * Prepares an image as the edit asks.
	 *
	 * @since 1.4.0
	 *
	 * @param Media             $original The attachment's own file.
	 * @param ImageEdit         $edit     What to change.
	 * @param Capabilities|null $caps     The platform's rules; without them, `fit` does nothing.
	 * @return Media|string The prepared file (same attachment ID and alternative text), or why it could not be made.
	 */
	public function prepare( Media $original, ImageEdit $edit, ?Capabilities $caps ): Media|string {
		if ( ! $original->is_image() ) {
			return $original;
		}
		$type  = '' !== $edit->type ? $edit->type : $original->mime;
		$limit = $edit->fit && null !== $caps ? $caps->image_bytes : 0;
		$ext   = self::EXTENSIONS[ $type ] ?? '';
		$dir   = self::dir();
		if ( '' === $ext || null === $dir ) {
			/* translators: %s: file name. */
			return sprintf( __( '%s could not be prepared: the uploads folder cannot be written to.', 'social-dispatch' ), $original->filename() );
		}

		$mtime = filemtime( $original->path );
		$name  = substr( hash( 'sha256', (string) wp_json_encode( array( $original->id, $original->path, false === $mtime ? 0 : $mtime, $original->bytes, $edit->to_array(), $type, $limit ) ) ), 0, 32 ) . '.' . $ext;
		$path  = $dir['path'] . '/' . $name;
		$url   = $dir['url'] . '/' . $name;

		if ( ! is_file( $path ) ) {
			$made = $this->make( $original, $edit, $type, $limit, $path );
			if ( is_string( $made ) ) {
				return $made;
			}
		} else {
			// Marks the file as used, so the clean-up keeps it.
			touch( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch -- the plugin's own file in its uploads folder; WP_Filesystem may need credentials.
		}

		self::clean_up( $dir['path'] );
		return self::media( $original, $path, $url, $type );
	}

	/**
	 * Writes the prepared file.
	 *
	 * @since 1.4.0
	 *
	 * @param Media     $original The attachment's own file.
	 * @param ImageEdit $edit     What to change.
	 * @param string    $type     The file type to write.
	 * @param int       $limit    Largest file allowed, in bytes; 0 for no limit.
	 * @param string    $path     Where to write it.
	 * @return true|string True when written; otherwise why not.
	 */
	private function make( Media $original, ImageEdit $edit, string $type, int $limit, string $path ): bool|string {
		$name = $original->filename();
		if ( ! wp_image_editor_supports( array( 'mime_type' => $type ) ) ) {
			/* translators: 1: file name, 2: file type such as JPEG. */
			return sprintf( __( '%1$s could not be converted: this server cannot write %2$s images.', 'social-dispatch' ), $name, self::label( $type ) );
		}

		$editor = self::editor( $original->path );
		if ( ! $editor instanceof \WP_Image_Editor ) {
			/* translators: %s: file name. */
			return sprintf( __( '%s could not be prepared: this server cannot read that kind of image.', 'social-dispatch' ), $name );
		}

		if ( null !== $edit->crop ) {
			$size                           = $editor->get_size();
			list( $x, $y, $width, $height ) = $edit->crop;
			$cropped                        = $editor->crop(
				(int) round( $x * $size['width'] ),
				(int) round( $y * $size['height'] ),
				max( 1, (int) round( $width * $size['width'] ) ),
				max( 1, (int) round( $height * $size['height'] ) )
			);
			if ( is_wp_error( $cropped ) ) {
				/* translators: %s: file name. */
				return sprintf( __( '%s could not be cropped.', 'social-dispatch' ), $name );
			}
		}

		// A JPEG has no transparency, and a prepared image is always still: only the first frame of an animation is sent.
		if ( 'image/jpeg' === $type && 'image/jpeg' !== $original->mime && ( $editor instanceof FlatteningGd || $editor instanceof FlatteningImagick ) ) {
			$editor->flatten_onto_white();
		} elseif ( $editor instanceof FlatteningImagick ) {
			$editor->first_frame();
		}

		$qualities = 'image/png' === $type || 'image/gif' === $type ? array( 0 ) : self::QUALITIES;
		for ( $step = 0; $step <= self::SHRINK_STEPS; $step++ ) {
			if ( $step > 0 ) {
				$size = $editor->get_size();
				$editor->resize( max( 1, (int) floor( $size['width'] * 5 / 6 ) ), max( 1, (int) floor( $size['height'] * 5 / 6 ) ) );
			}
			foreach ( $qualities as $quality ) {
				if ( $quality > 0 ) {
					$editor->set_quality( $quality );
				}
				$saved = self::save( $editor, $path, $type );
				if ( is_string( $saved ) ) {
					return sprintf( $saved, $name );
				}
				clearstatcache( true, $path );
				$bytes = filesize( $path );
				if ( 0 === $limit || ( false !== $bytes && $bytes <= $limit ) ) {
					return true;
				}
			}
		}
		wp_delete_file( $path );
		/* translators: 1: file name, 2: size limit. */
		return sprintf( __( '%1$s could not be made smaller than %2$s.', 'social-dispatch' ), $name, size_format( $limit, 1 ) );
	}

	/**
	 * Saves the image in exactly the type asked for.
	 *
	 * @since 1.4.0
	 *
	 * @param \WP_Image_Editor $editor The image.
	 * @param string           $path   Where to write it.
	 * @param string           $type   The file type to write.
	 * @return true|string True when written; otherwise why not, with %s for the file name.
	 */
	private static function save( \WP_Image_Editor $editor, string $path, string $type ): bool|string {
		// A site may ask WordPress to write every JPEG as WebP; the platform's rule wins here.
		$keep  = static fn (): array => array();
		add_filter( 'image_editor_output_format', $keep, PHP_INT_MAX );
		$saved = $editor->save( $path, $type );
		remove_filter( 'image_editor_output_format', $keep, PHP_INT_MAX );
		if ( is_wp_error( $saved ) || ! is_array( $saved ) || ( $saved['mime-type'] ?? '' ) !== $type || ( $saved['path'] ?? '' ) !== $path ) {
			if ( is_array( $saved ) && is_string( $saved['path'] ?? null ) && $saved['path'] !== $path ) {
				wp_delete_file( $saved['path'] );
			}
			/* translators: %s: file name. */
			return __( '%s could not be saved in the uploads folder.', 'social-dispatch' );
		}
		return true;
	}

	/**
	 * Opens an image in one of the plugin's own editors.
	 *
	 * @since 1.4.0
	 *
	 * @param string $path The image file.
	 * @return \WP_Image_Editor|null The editor; null when the host cannot read the image.
	 */
	private static function editor( string $path ): ?\WP_Image_Editor {
		$ours   = static fn (): array => array( FlatteningImagick::class, FlatteningGd::class );
		add_filter( 'wp_image_editors', $ours, PHP_INT_MAX );
		$editor = wp_get_image_editor( $path );
		remove_filter( 'wp_image_editors', $ours, PHP_INT_MAX );
		return $editor instanceof \WP_Image_Editor ? $editor : null;
	}

	/**
	 * Describes the prepared file the way the adapters read media.
	 *
	 * @since 1.4.0
	 *
	 * @param Media  $original The attachment's own file.
	 * @param string $path     The prepared file.
	 * @param string $url      Its public address.
	 * @param string $type     Its file type.
	 * @return Media The prepared file.
	 */
	private static function media( Media $original, string $path, string $url, string $type ): Media {
		$size  = wp_getimagesize( $path );
		$bytes = filesize( $path );
		return new Media(
			$original->id,
			$path,
			$url,
			$type,
			false === $bytes ? 0 : $bytes,
			is_array( $size ) ? (int) $size[0] : 0,
			is_array( $size ) ? (int) $size[1] : 0,
			$original->alt
		);
	}

	/**
	 * The folder for prepared files, made when missing.
	 *
	 * @since 1.4.0
	 *
	 * @return array{path: string, url: string}|null Its path and address; null when it cannot be made.
	 */
	public static function dir(): ?array {
		$uploads = wp_upload_dir( null, false );
		if ( ! empty( $uploads['error'] ) || ! is_string( $uploads['basedir'] ) || ! is_string( $uploads['baseurl'] ) ) {
			return null;
		}
		$path = $uploads['basedir'] . '/' . self::DIR;
		if ( ! wp_mkdir_p( $path ) ) {
			return null;
		}
		// No listing of the folder on servers that list folders without an index.
		if ( ! is_file( $path . '/index.php' ) ) {
			file_put_contents( $path . '/index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a one-line guard file in the plugin's own uploads folder; WP_Filesystem may need credentials.
		}
		return array(
			'path' => $path,
			'url'  => set_url_scheme( $uploads['baseurl'] . '/' . self::DIR ),
		);
	}

	/**
	 * Removes prepared files that were not made or used for 30 days, at most once a day.
	 *
	 * @since 1.4.0
	 *
	 * @param string $dir The folder for prepared files.
	 * @return void
	 */
	private static function clean_up( string $dir ): void {
		if ( false !== get_transient( 'socdis_media_cleanup' ) ) {
			return;
		}
		set_transient( 'socdis_media_cleanup', 1, 86400 );
		$files = glob( $dir . '/*' );
		foreach ( false === $files ? array() : $files as $file ) {
			// Only files this class names: 32 hexadecimal characters and an image extension.
			if ( 1 !== preg_match( '/^[0-9a-f]{32}\.(jpg|png|webp|gif)$/', basename( $file ) ) ) {
				continue;
			}
			$mtime = filemtime( $file );
			if ( false !== $mtime && $mtime < time() - self::KEEP ) {
				wp_delete_file( $file );
			}
		}
	}

	/**
	 * Names a file type the way people know it.
	 *
	 * @since 1.4.0
	 *
	 * @param string $type A MIME type, such as image/jpeg.
	 * @return string Such as "JPEG".
	 */
	public static function label( string $type ): string {
		return strtoupper( 'image/jpeg' === $type ? 'jpeg' : substr( $type, (int) strrpos( $type, '/' ) + 1 ) );
	}
}
