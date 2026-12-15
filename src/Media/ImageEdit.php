<?php
/**
 * What an author asked to change about one image for one account.
 *
 * @package SocialDispatch
 * @since   1.4.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Media;

/**
 * One image's edit, as stored in a target's override under `edits`.
 *
 * An edit never changes the attachment: the image is prepared from it just
 * before it is checked or sent (Preparer). It is part of the approved content,
 * so changing it after approval sends the target back for approval.
 *
 * The stored shape is `{ "type"?: string, "fit"?: true, "crop"?: [x, y, w, h] }`,
 * where the crop is a share of the image's width and height (0 to 1).
 *
 * @since 1.4.0
 */
final class ImageEdit {

	/**
	 * The file types an image can be converted to.
	 *
	 * @since 1.4.0
	 * @var string[]
	 */
	public const TYPES = array( 'image/jpeg', 'image/png', 'image/webp' );

	/**
	 * The smallest share of a side a crop may keep, so a crop is never a sliver.
	 *
	 * @since 1.4.0
	 * @var float
	 */
	public const MIN_SIDE = 0.05;

	/**
	 * Builds an edit.
	 *
	 * @since 1.4.0
	 *
	 * @param string       $type The file type to send the image as; empty to keep its own.
	 * @param bool         $fit  Whether to make the image smaller until it is within the platform's file size limit.
	 * @param float[]|null $crop The part of the image to keep, as x, y, width and height shares; null for all of it.
	 */
	public function __construct(
		public readonly string $type = '',
		public readonly bool $fit = false,
		public readonly ?array $crop = null,
	) {
	}

	/**
	 * Reads an edit from stored or submitted data.
	 *
	 * @since 1.4.0
	 *
	 * @param mixed $data The edit as stored or submitted.
	 * @return self|null The edit; null when it asks for nothing.
	 */
	public static function from( mixed $data ): ?self {
		if ( ! is_array( $data ) ) {
			return null;
		}
		$type = is_string( $data['type'] ?? null ) && in_array( $data['type'], self::TYPES, true ) ? $data['type'] : '';
		$fit  = true === ( $data['fit'] ?? null );
		$crop = self::crop( $data['crop'] ?? null );
		if ( '' === $type && ! $fit && null === $crop ) {
			return null;
		}
		return new self( $type, $fit, $crop );
	}

	/**
	 * The edit as it is stored, with only the fields it uses.
	 *
	 * @since 1.4.0
	 *
	 * @return array<string, mixed> The stored shape.
	 */
	public function to_array(): array {
		$out = array();
		if ( '' !== $this->type ) {
			$out['type'] = $this->type;
		}
		if ( $this->fit ) {
			$out['fit'] = true;
		}
		if ( null !== $this->crop ) {
			$out['crop'] = $this->crop;
		}
		return $out;
	}

	/**
	 * Reads a crop: four shares that describe a rectangle inside the image.
	 *
	 * @since 1.4.0
	 *
	 * @param mixed $crop The crop as stored or submitted.
	 * @return float[]|null The crop, each share rounded to four decimals; null when it is not a usable crop, or keeps the whole image.
	 */
	private static function crop( mixed $crop ): ?array {
		if ( ! is_array( $crop ) || 4 !== count( $crop ) ) {
			return null;
		}
		$values = array();
		foreach ( array_values( $crop ) as $value ) {
			if ( ! is_int( $value ) && ! is_float( $value ) ) {
				return null;
			}
			$values[] = round( (float) $value, 4 );
		}
		list( $x, $y, $width, $height ) = $values;
		if ( $x < 0 || $y < 0 || $width < self::MIN_SIDE || $height < self::MIN_SIDE || $x + $width > 1.0001 || $y + $height > 1.0001 ) {
			return null;
		}
		// Keeping everything is no crop at all, so it does not count as a change.
		if ( 0.0 === $x && 0.0 === $y && $width >= 1.0 && $height >= 1.0 ) {
			return null;
		}
		return array( $x, $y, min( $width, 1 - $x ), min( $height, 1 - $y ) );
	}
}
