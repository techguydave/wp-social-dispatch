<?php
/**
 * Cleans a target's content override as it arrives from a request.
 *
 * See docs/ARCHITECTURE.md, section 2 ("Base content versus override") and
 * threats 11 and 16: text is stored as plain text, links must be http(s), and
 * media comes only from the Media Library by attachment ID, and since 2.0.0
 * only from files the user could see anyway (threat 2).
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
	 * @return array<string, mixed> The override to store: any of `text`, `link`, `media`, `alt`, `edits`, `embed` and `event`.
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

	/**
	 * Drops from a cleaned override the media its user may not use.
	 *
	 * A target's media is shown to everyone who may view the target and is
	 * sent to the platform, so naming an attachment must not be a way to see
	 * or publish a file the user could not see otherwise. An attachment is
	 * kept when the target or its item already has it, when WordPress lets
	 * the user read it, or when it belongs to the post being shared. A user
	 * who may browse the Media Library (`upload_files`, which is all
	 * WordPress's own media picker asks for) may choose any attachment, as
	 * there. Anything else is left out without a word, like an ID that is
	 * not an attachment at all.
	 *
	 * @since 2.0.0
	 *
	 * @param array<string, mixed> $override     The override, as `sanitize()` returned it.
	 * @param int[]                $known        Attachments the target posts now or its item gives; these need no check.
	 * @param int                  $user_id      The user who sent the override.
	 * @param int                  $content_post The post whose content the target shares; 0 for none.
	 * @return array<string, mixed> The override, with only usable attachments in `media`.
	 */
	public static function usable_media( array $override, array $known, int $user_id, int $content_post ): array {
		if ( ! is_array( $override['media'] ?? null ) || user_can( $user_id, 'upload_files' ) ) {
			return $override;
		}
		$kept = array();
		foreach ( $override['media'] as $id ) {
			$id = is_numeric( $id ) ? absint( $id ) : 0;
			if ( $id <= 0 ) {
				continue;
			}
			$attached_here = $content_post > 0 && wp_get_post_parent_id( $id ) === $content_post;
			if ( in_array( $id, $known, true ) || $attached_here || user_can( $user_id, 'read_post', $id ) ) {
				$kept[] = $id;
			}
		}
		$override['media'] = $kept;
		return $override;
	}
}
