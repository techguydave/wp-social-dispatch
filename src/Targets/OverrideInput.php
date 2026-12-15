<?php
/**
 * Cleans a target's content override as it arrives from a request.
 *
 * See docs/ARCHITECTURE.md, section 2 ("Base content versus override") and
 * threats 11 and 16: text is stored as plain text, links must be http(s), and
 * media comes only from the Media Library by attachment ID.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Targets;

use SocialDispatch\Adapters\Embed;
use SocialDispatch\Events\EventContent;
use SocialDispatch\Media\ImageEdit;

/**
 * Turns untrusted input into an override that is safe to store.
 *
 * @since 0.2.0
 */
final class OverrideInput {

	/**
	 * The most attachments one target may carry; no supported platform takes more.
	 *
	 * @since 0.2.0
	 * @var int
	 */
	public const MAX_MEDIA = 10;

	/**
	 * Cleans an override. A field left out, or null, inherits the item's base content.
	 *
	 * @since 0.2.0
	 *
	 * @param array<mixed> $input The submitted override.
	 * @return array<string, mixed> The override to store: any of `text`, `link`, `media`, `alt`, `edits` and `embed`.
	 */
	public static function sanitize( array $input ): array {
		$clean = array();

		if ( is_string( $input['text'] ?? null ) ) {
			$clean['text'] = sanitize_textarea_field( $input['text'] );
		}

		if ( is_string( $input['link'] ?? null ) ) {
			// An empty link is a real choice: post without the item's link.
			$clean['link'] = '' === trim( $input['link'] ) ? '' : esc_url_raw( $input['link'], array( 'http', 'https' ) );
		}

		if ( is_array( $input['media'] ?? null ) ) {
			$clean['media'] = array();
			foreach ( $input['media'] as $id ) {
				$id = is_numeric( $id ) ? absint( $id ) : 0;
				if ( $id > 0 && 'attachment' === get_post_type( $id ) && ! in_array( $id, $clean['media'], true ) && count( $clean['media'] ) < self::MAX_MEDIA ) {
					$clean['media'][] = $id;
				}
			}
		}

		if ( is_array( $input['alt'] ?? null ) ) {
			$clean['alt'] = array();
			foreach ( $input['alt'] as $id => $text ) {
				$id = is_numeric( $id ) ? absint( $id ) : 0;
				if ( $id > 0 && is_string( $text ) && 'attachment' === get_post_type( $id ) && count( $clean['alt'] ) < self::MAX_MEDIA ) {
					$clean['alt'][ (string) $id ] = sanitize_text_field( $text );
				}
			}
		}

		// Since 1.4.0: how each image is converted or cropped for this account. Only images can be edited.
		if ( is_array( $input['edits'] ?? null ) ) {
			$clean['edits'] = array();
			foreach ( $input['edits'] as $id => $data ) {
				$id   = is_numeric( $id ) ? absint( $id ) : 0;
				$edit = ImageEdit::from( $data );
				$mime = $id > 0 ? get_post_mime_type( $id ) : false;
				if ( null !== $edit && is_string( $mime ) && str_starts_with( $mime, 'image/' ) && count( $clean['edits'] ) < self::MAX_MEDIA ) {
					$clean['edits'][ (string) $id ] = $edit->to_array();
				}
			}
		}

		// Since 1.5.0: send the message as an embed, with its own title, description and colour where given.
		if ( is_array( $input['embed'] ?? null ) ) {
			$embed = $input['embed'];
			if ( is_string( $embed['title'] ?? null ) ) {
				$embed['title'] = sanitize_text_field( $embed['title'] );
			}
			if ( is_string( $embed['description'] ?? null ) ) {
				$embed['description'] = sanitize_textarea_field( $embed['description'] );
			}
			$clean['embed'] = Embed::settings( $embed ) ?? array();
		}

		// Since 2.0.0: an event's description for this account, the platform's routes to attach to it, and what the event goes out as on an account that posts messages too.
		if ( is_array( $input['event'] ?? null ) ) {
			$event = $input['event'];
			if ( is_string( $event['description'] ?? null ) ) {
				$event['description'] = sanitize_textarea_field( $event['description'] );
			}
			// Since 2.0.0: the text of the message that goes out beside the event.
			if ( is_string( $event['announcement'] ?? null ) ) {
				$event['announcement'] = sanitize_textarea_field( $event['announcement'] );
			}
			$event = EventContent::settings( $event );
			if ( array() === $event['routes'] ) {
				unset( $event['routes'] );
			}
			if ( array() !== $event ) {
				$clean['event'] = $event;
			}
		}

		return $clean;
	}
}
