<?php
/**
 * One media file of a post.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Adapters;

/**
 * A Media Library attachment, as adapters need it.
 *
 * @since 0.2.0
 */
final class Media {

	/**
	 * Builds a media item.
	 *
	 * @since 0.2.0
	 *
	 * @param int    $id     Attachment ID.
	 * @param string $path   Absolute path of the file on this server.
	 * @param string $url    Its public URL.
	 * @param string $mime   MIME type detected from the file's content.
	 * @param int    $bytes  File size.
	 * @param int    $width  Pixel width; 0 when unknown.
	 * @param int    $height Pixel height; 0 when unknown.
	 * @param string $alt    Alternative text.
	 */
	public function __construct(
		public readonly int $id,
		public readonly string $path,
		public readonly string $url,
		public readonly string $mime,
		public readonly int $bytes,
		public readonly int $width = 0,
		public readonly int $height = 0,
		public readonly string $alt = '',
	) {
	}

	/**
	 * Whether this is an image.
	 *
	 * @since 0.2.0
	 *
	 * @return bool True for image types.
	 */
	public function is_image(): bool {
		return str_starts_with( $this->mime, 'image/' );
	}

	/**
	 * Whether this is a video.
	 *
	 * @since 0.2.0
	 *
	 * @return bool True for video types.
	 */
	public function is_video(): bool {
		return str_starts_with( $this->mime, 'video/' );
	}

	/**
	 * The file's name, for uploads.
	 *
	 * @since 0.2.0
	 *
	 * @return string The base name.
	 */
	public function filename(): string {
		return basename( $this->path );
	}
}
