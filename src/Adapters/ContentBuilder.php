<?php
/**
 * Turns a target into the content an adapter posts.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Adapters;

use SocialDispatch\Events\EventContent;
use SocialDispatch\Media\ImageEdit;
use SocialDispatch\Media\Preparer;
use SocialDispatch\PostTypes\Records;
use SocialDispatch\Targets\EffectiveContent;
use SocialDispatch\Targets\Target;

/**
 * Resolves a target's text, link and Media Library files.
 *
 * Media comes only from the Media Library by attachment ID, and each file's
 * type is detected from its content, not its name (threat 16).
 *
 * @since 0.2.0
 */
final class ContentBuilder {

	/**
	 * Builds the builder.
	 *
	 * @since 0.2.0
	 *
	 * @param EffectiveContent  $effective Base content merged with the target's override.
	 * @param Preparer|null     $preparer  Makes converted and cropped images; since 1.4.0.
	 * @param EventContent|null $events    Reads the event behind a target; since 2.0.0.
	 */
	public function __construct(
		private readonly EffectiveContent $effective,
		private ?Preparer $preparer = null,
		private readonly ?EventContent $events = null,
	) {
	}

	/**
	 * Builds a target's content.
	 *
	 * @since 0.2.0
	 *
	 * @param Target            $target The target.
	 * @param Capabilities|null $caps   The platform's rules, which an image made to fit its file size limit needs. Since 1.4.0.
	 * @return Content Its content.
	 */
	public function build( Target $target, ?Capabilities $caps = null ): Content {
		return $this->make( $this->effective->resolve( $target ), $target, $caps );
	}

	/**
	 * Tells whether a target that is being edited still has the content its edit was agreed for.
	 *
	 * @since 2.0.1
	 *
	 * @param Target $target The target, in `syncing_edit`.
	 * @param int    $now    The current Unix time.
	 * @return bool False when the content changed after the edit was agreed (`EffectiveContent::stands()`).
	 */
	public function edit_stands( Target $target, int $now ): bool {
		return $this->effective->stands( $target, ( $target->remote_state ?? array() )['edit'] ?? null, $now );
	}

	/**
	 * The message that goes out beside a target's event, where its author chose both an event and a message.
	 *
	 * It is the post the target would be as a message alone: the same link,
	 * media and embed, with the event's name as its text unless the author
	 * wrote one for it.
	 *
	 * @since 2.0.0
	 *
	 * @param Target            $target The target.
	 * @param Capabilities|null $caps   The platform's rules.
	 * @return Content|null The message; null when the target makes no message beside an event.
	 */
	public function announcement( Target $target, ?Capabilities $caps = null ): ?Content {
		$resolved = $this->effective->resolve( $target );
		$text     = null === $this->events || ! isset( $resolved['event'] ) ? null : $this->events->announcement( $target, $resolved['text'] );
		if ( null === $text ) {
			return null;
		}
		unset( $resolved['event'] );
		$resolved['text'] = $text;
		return $this->make( $resolved, $target, $caps );
	}

	/**
	 * Builds content from what a target resolves to.
	 *
	 * @since 2.0.0
	 *
	 * @param array{text: string, media: list<int>, alt: array<int, string>, link: string, edits?: array<int, array<string, mixed>>, embed?: array{title?: string, description?: string, color?: int}, event?: array<string, mixed>} $resolved The resolved content.
	 * @param Target                                                                                                                                                                                                                 $target   The target.
	 * @param Capabilities|null                                                                                                                                                                                                      $caps     The platform's rules.
	 * @return Content The content.
	 */
	private function make( array $resolved, Target $target, ?Capabilities $caps ): Content {
		// On a platform that does both, an event's cover follows the event's rules, not a message's.
		$caps     = isset( $resolved['event'] ) ? $caps?->for_event() : $caps;
		$edits    = $resolved['edits'] ?? array();
		$media    = array();
		$missing  = array();
		$problems = array();
		foreach ( $resolved['media'] as $id ) {
			$item = self::media( $id, $resolved['alt'][ $id ] ?? null );
			if ( null === $item ) {
				$missing[] = $id;
				continue;
			}
			// An image the author converted or cropped for this account is sent as that prepared file, never as the original.
			$edit = ImageEdit::from( $edits[ $id ] ?? null );
			if ( null !== $edit ) {
				$this->preparer ??= new Preparer();
				$item             = $this->preparer->prepare( $item, $edit, $caps );
				if ( is_string( $item ) ) {
					$problems[] = $item;
					continue;
				}
			}
			$media[] = $item;
		}

		$card  = self::link_card( $resolved['link'], Records::content_post( $target->item_id ) );
		$embed = null;
		// An event is not a message, so it carries no embed; a message that goes out beside it does.
		if ( isset( $resolved['embed'] ) && ! isset( $resolved['event'] ) ) {
			$settings = $resolved['embed'];
			$images   = array_values( array_filter( $media, static fn ( Media $item ): bool => $item->is_image() ) );
			// Fields the author left alone follow the shared post; the link and the image are the account's own.
			$embed = new Embed(
				$settings['title'] ?? $card['title'],
				$settings['description'] ?? $card['description'],
				$resolved['link'],
				$settings['color'] ?? null,
				$images[0] ?? null
			);
		}

		return new Content(
			$resolved['text'],
			$resolved['link'],
			$media,
			$missing,
			$card['title'],
			$card['description'],
			str_replace( '_', '-', get_locale() ),
			$problems,
			$embed,
			null === $this->events ? null : $this->events->event( $target, $resolved['event'] ?? null )
		);
	}

	/**
	 * Describes a link for a link card or an embed.
	 *
	 * The link is the author's to set, and WordPress reads an address such
	 * as `?p=123` as any post of any type. So a post describes itself only
	 * when every visitor could open it: published, without a password, and of
	 * a type the site shows. A reusable block, a form entry or somebody
	 * else's social post is published too, and is nobody's to read through a
	 * card (threat 20). The post the target itself shares is let through
	 * whatever its type, because whoever sees the target sees that post
	 * already: an events plugin's repeating event, for one, is of a type
	 * that has no page.
	 *
	 * @since 1.5.0
	 * @since 2.0.1 Takes the shared post, and describes no other post that visitors cannot open.
	 *
	 * @param string $link   The link.
	 * @param int    $shared The post the target shares (`Records::content_post()`); 0 when no target is at hand.
	 * @return array{title: string, description: string} The title and a short description; empty strings when the link is not a published post of this site that visitors can open.
	 */
	public static function link_card( string $link, int $shared = 0 ): array {
		$post_id = '' === $link ? 0 : url_to_postid( $link );
		$post    = $post_id > 0 ? get_post( $post_id ) : null;
		// Only a published post of this site describes itself here; any other link is described by its own page.
		if ( ! $post instanceof \WP_Post || 'publish' !== $post->post_status || '' !== $post->post_password || ( $post->ID !== $shared && ! is_post_publicly_viewable( $post ) ) ) {
			return array(
				'title'       => '',
				'description' => '',
			);
		}
		return array(
			'title'       => EffectiveContent::plain_title( $post ),
			'description' => wp_trim_words( EffectiveContent::plain( strip_shortcodes( '' !== $post->post_excerpt ? $post->post_excerpt : $post->post_content ) ), 40, '…' ),
		);
	}

	/**
	 * Describes one attachment.
	 *
	 * @since 0.2.0
	 *
	 * @param int         $id  Attachment ID.
	 * @param string|null $alt Alternative text set on the target; null to use the Media Library's.
	 * @return Media|null The media item; null when the attachment or its file is gone.
	 */
	private static function media( int $id, ?string $alt ): ?Media {
		$path = 'attachment' === get_post_type( $id ) ? get_attached_file( $id ) : false;
		$url  = wp_get_attachment_url( $id );
		if ( ! is_string( $path ) || ! is_string( $url ) || ! is_file( $path ) || ! is_readable( $path ) ) {
			return null;
		}
		$checked = wp_check_filetype_and_ext( $path, basename( $path ) );
		$mime    = is_string( $checked['type'] ) && '' !== $checked['type'] ? $checked['type'] : 'application/octet-stream';
		$meta    = wp_get_attachment_metadata( $id );
		// WordPress's own description of the attachment, which includes the alternative text set in the Media Library.
		$library = wp_prepare_attachment_for_js( $id );
		$size    = filesize( $path );
		return new Media(
			$id,
			$path,
			$url,
			$mime,
			false === $size ? 0 : $size,
			is_array( $meta ) ? Data::int( $meta, 'width' ) : 0,
			is_array( $meta ) ? Data::int( $meta, 'height' ) : 0,
			$alt ?? ( is_array( $library ) ? Data::str( $library, 'alt' ) : '' )
		);
	}
}
