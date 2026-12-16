<?php
/**
 * A rich card sent with a message: title, description, link, colour and image.
 *
 * @package SocialDispatch
 * @since   1.5.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Adapters;

/**
 * One embed, as a platform that takes embeds (Discord) sends it.
 *
 * A target turns the embed on by storing `embed` in its override; the fields
 * it leaves out follow the shared post (its title and excerpt), and the link
 * and image are the target's own link and first image. Since 2.0.1 what the
 * embed takes from the post is approved with the rest: the resolved content
 * names it as `embed_from` (`EffectiveContent::resolve()`). Discord's limits
 * are in docs/PLATFORM-CAPABILITIES.md.
 *
 * @since 1.5.0
 */
final class Embed {

	/**
	 * Longest title Discord takes, in characters.
	 *
	 * @since 1.5.0
	 * @var int
	 */
	public const TITLE_LIMIT = 256;

	/**
	 * Longest description Discord takes, in characters.
	 *
	 * @since 1.5.0
	 * @var int
	 */
	public const DESCRIPTION_LIMIT = 4096;

	/**
	 * Largest colour value: 0xFFFFFF.
	 *
	 * @since 1.5.0
	 * @var int
	 */
	public const COLOR_MAX = 16777215;

	/**
	 * Most characters stored for a field, so a stored override stays small; anything above the limits is reported, not cut.
	 *
	 * @since 1.5.0
	 * @var int
	 */
	private const STORED_MAX = 10000;

	/**
	 * Makes an embed.
	 *
	 * @since 1.5.0
	 *
	 * @param string     $title       Title; empty for none.
	 * @param string     $description Description; empty for none.
	 * @param string     $url         Link the title opens; empty for none.
	 * @param int|null   $color       Colour of the card's edge as 0xRRGGBB; null for the platform's default.
	 * @param Media|null $image       Image shown in the card; one of the message's own files.
	 */
	public function __construct(
		public readonly string $title = '',
		public readonly string $description = '',
		public readonly string $url = '',
		public readonly ?int $color = null,
		public readonly ?Media $image = null,
	) {
	}

	/**
	 * Whether the card would show nothing.
	 *
	 * @since 1.5.0
	 *
	 * @return bool True when it has no title, description, link or image.
	 */
	public function is_empty(): bool {
		return '' === trim( $this->title ) && '' === trim( $this->description ) && '' === $this->url && null === $this->image;
	}

	/**
	 * Reads the embed settings stored in a target's override.
	 *
	 * Used both to clean input and to read what is stored, so the content
	 * hash covers these settings exactly as they are sent. Strings are not
	 * escaped here: they are cleaned when stored (`OverrideInput`) and sent
	 * as JSON text.
	 *
	 * @since 1.5.0
	 *
	 * @param mixed $stored The override's `embed`.
	 * @return array{title?: string, description?: string, color?: int}|null The settings, in a fixed key order; null when the embed is off.
	 */
	public static function settings( mixed $stored ): ?array {
		if ( ! is_array( $stored ) ) {
			return null;
		}
		$settings = array();
		foreach ( array( 'title', 'description' ) as $key ) {
			if ( is_string( $stored[ $key ] ?? null ) ) {
				$settings[ $key ] = mb_substr( $stored[ $key ], 0, self::STORED_MAX );
			}
		}
		$color = self::color( $stored['color'] ?? null );
		if ( null !== $color ) {
			$settings['color'] = $color;
		}
		return $settings;
	}

	/**
	 * Reads a colour given as a number or as "#rrggbb".
	 *
	 * @since 1.5.0
	 *
	 * @param mixed $value The colour.
	 * @return int|null The colour as 0xRRGGBB; null when it is not one.
	 */
	private static function color( mixed $value ): ?int {
		if ( is_string( $value ) && 1 === preg_match( '/\A#?([0-9a-fA-F]{6})\z/', $value, $match ) ) {
			return (int) hexdec( $match[1] );
		}
		if ( is_int( $value ) && $value >= 0 && $value <= self::COLOR_MAX ) {
			return $value;
		}
		return null;
	}
}
