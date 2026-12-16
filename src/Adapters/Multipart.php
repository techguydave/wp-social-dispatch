<?php
/**
 * Builds multipart/form-data request bodies.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Adapters;

/**
 * Encodes fields and files for an upload.
 *
 * WordPress's HTTP API has no multipart encoder, so platforms that take
 * files beside other fields (Discord) get the body from here.
 *
 * @since 0.2.0
 */
final class Multipart {

	/**
	 * Builds a body.
	 *
	 * @since 0.2.0
	 * @since 2.0.0 A field may hold a list, sent as one part per value under `name[]`; the fields' content type can be left out.
	 *
	 * @param array<string, string|list<string>>                                  $fields     Plain fields, by name.
	 * @param array<string, array{filename: string, mime: string, bytes: string}> $files      Files, by field name.
	 * @param string                                                              $boundary   A boundary that does not occur in the content; random by default.
	 * @param string                                                              $field_type The content type each plain field is sent with; empty for none, as a web form sends them.
	 * @return array{body: string, content_type: string} The body and its Content-Type header.
	 */
	public static function build( array $fields, array $files, string $boundary = '', string $field_type = 'application/json' ): array {
		$boundary = '' === $boundary ? 'socdis-' . bin2hex( random_bytes( 16 ) ) : $boundary;
		$type     = '' === $field_type ? '' : 'Content-Type: ' . self::quote( $field_type ) . "\r\n";
		$body     = '';
		foreach ( $fields as $name => $value ) {
			foreach ( is_array( $value ) ? $value : array( $value ) as $one ) {
				$body .= '--' . $boundary . "\r\n"
					. 'Content-Disposition: form-data; name="' . self::quote( is_array( $value ) ? $name . '[]' : $name ) . "\"\r\n"
					. $type . "\r\n"
					. $one . "\r\n";
			}
		}
		foreach ( $files as $name => $file ) {
			$body .= '--' . $boundary . "\r\n"
				. 'Content-Disposition: form-data; name="' . self::quote( $name ) . '"; filename="' . self::quote( $file['filename'] ) . "\"\r\n"
				. 'Content-Type: ' . self::quote( $file['mime'] ) . "\r\n\r\n"
				. $file['bytes'] . "\r\n";
		}
		return array(
			'body'         => $body . '--' . $boundary . "--\r\n",
			'content_type' => 'multipart/form-data; boundary=' . $boundary,
		);
	}

	/**
	 * Makes a value safe inside a quoted header parameter.
	 *
	 * A file name is user-controlled: a quote or line break in it must not
	 * end the parameter or start a new header.
	 *
	 * @since 0.2.0
	 *
	 * @param string $value The value.
	 * @return string The value without control characters, quotes or backslashes.
	 */
	private static function quote( string $value ): string {
		$clean = preg_replace( '/[\x00-\x1f\x7f"\\\\]/', '_', $value );
		return null === $clean ? 'file' : $clean;
	}
}
