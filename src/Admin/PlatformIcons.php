<?php
/**
 * The platform icons, for screens that PHP renders.
 *
 * The shapes ship with the plugin in assets/icons/platforms.json, which the
 * JavaScript screens read as well, so no icon is ever loaded from another
 * host. Each is the platform's own mark as one unaltered shape, printed in
 * black, which every platform's brand rules allow on a light background.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Admin;

/**
 * Reads and prints platform icons.
 *
 * @since 0.2.0
 */
final class PlatformIcons {

	/**
	 * The shape used for a platform without an icon of its own, such as one a third party registered.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const FALLBACK = 'generic';

	/**
	 * The shapes, by platform slug, once read.
	 *
	 * @since 0.2.0
	 * @var array<string, string>|null
	 */
	private static ?array $paths = null;

	/**
	 * Returns the SVG path of a platform's icon, on a 24 by 24 grid.
	 *
	 * @since 0.2.0
	 *
	 * @param string $platform The platform slug.
	 * @return string The path data; '' when the icon file cannot be read.
	 */
	public static function path( string $platform ): string {
		if ( null === self::$paths ) {
			self::$paths = array();
			$decoded     = wp_json_file_decode( SOCDIS_PLUGIN_DIR . 'assets/icons/platforms.json', array( 'associative' => true ) );
			foreach ( is_array( $decoded ) ? $decoded : array() as $slug => $path ) {
				// Path data is letters, digits, spaces and a few signs; anything else is not an icon.
				if ( is_string( $path ) && 1 === preg_match( '/^[A-Za-z0-9 .,\-]+$/', $path ) ) {
					self::$paths[ (string) $slug ] = $path;
				}
			}
		}
		return self::$paths[ $platform ] ?? self::$paths[ self::FALLBACK ] ?? '';
	}

	/**
	 * Prints a platform's icon with its name for screen readers.
	 *
	 * @since 0.2.0
	 *
	 * @param string $platform The platform slug.
	 * @param string $name     The platform's name.
	 * @return void
	 */
	public static function render( string $platform, string $name ): void {
		printf(
			'<svg class="socdis-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="16" height="16" fill="#000" role="img" aria-label="%s" style="vertical-align:text-bottom;margin-inline-end:6px"><path d="%s"/></svg>',
			esc_attr( $name ),
			esc_attr( self::path( $platform ) )
		);
	}
}
