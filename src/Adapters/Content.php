<?php
/**
 * What a target will post.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Adapters;

/**
 * A target's resolved content: text, link and media, plus what a link card needs.
 *
 * @since 0.2.0
 */
final class Content {

	/**
	 * Builds content.
	 *
	 * @since 0.2.0
	 *
	 * @param string     $text             The post text.
	 * @param string     $link             A link to share; empty for none.
	 * @param Media[]    $media            Media, in order.
	 * @param int[]      $missing          Attachment IDs that no longer have a readable file.
	 * @param string     $link_title       Title for a link card, known only for the site's own posts.
	 * @param string     $link_description Description for a link card.
	 * @param string     $locale           The site's language as a BCP 47 tag, such as "en-GB".
	 * @param string[]   $problems        Why an image could not be prepared as the author asked (converted or cropped). Since 1.4.0.
	 * @param Embed|null $embed         The card to send with the message, on platforms that take one; null for none. Since 1.5.0.
	 * @param Event|null $event         The event to make, when the content is an event and the account takes events; the text is then its name. Since 2.0.0.
	 */
	public function __construct(
		public readonly string $text,
		public readonly string $link = '',
		public readonly array $media = array(),
		public readonly array $missing = array(),
		public readonly string $link_title = '',
		public readonly string $link_description = '',
		public readonly string $locale = '',
		public readonly array $problems = array(),
		public readonly ?Embed $embed = null,
		public readonly ?Event $event = null,
	) {
	}

	/**
	 * The same content for another date of its event.
	 *
	 * @since 2.0.0
	 *
	 * @param Event|null $event The event on that date.
	 * @return Content The content.
	 */
	public function with_event( ?Event $event ): Content {
		return new self( $this->text, $this->link, $this->media, $this->missing, $this->link_title, $this->link_description, $this->locale, $this->problems, $this->embed, $event );
	}

	/**
	 * An event's description as a platform shows it: the description, then the link on its own line.
	 *
	 * @since 2.0.0
	 *
	 * @return string The description; empty when the content is not an event.
	 */
	public function event_description(): string {
		if ( null === $this->event ) {
			return '';
		}
		$text = trim( $this->event->description );
		if ( '' === $this->link || str_contains( $text, $this->link ) ) {
			return $text;
		}
		return '' === $text ? $this->link : $text . "\n\n" . $this->link;
	}

	/**
	 * The text of a message that may carry an embed.
	 *
	 * When the embed's title already opens the link, the link is left out of
	 * the text, so the platform does not draw a second card for it.
	 *
	 * @since 1.5.0
	 *
	 * @return string The text, with or without the link.
	 */
	public function message_text(): string {
		if ( null !== $this->embed && '' !== $this->embed->url && $this->embed->url === $this->link ) {
			return trim( $this->text );
		}
		return $this->text_with_link();
	}

	/**
	 * The text as posted on platforms where a link travels inside the text.
	 *
	 * @since 0.2.0
	 *
	 * @return string The text, with the link on its own last line unless the text already holds it.
	 */
	public function text_with_link(): string {
		$text = trim( $this->text );
		if ( '' === $this->link || str_contains( $text, $this->link ) ) {
			return $text;
		}
		return '' === $text ? $this->link : $text . "\n\n" . $this->link;
	}

	/**
	 * The images among the media.
	 *
	 * @since 0.2.0
	 *
	 * @return list<Media> Images, in order.
	 */
	public function images(): array {
		return array_values( array_filter( $this->media, static fn ( Media $item ): bool => $item->is_image() ) );
	}

	/**
	 * The videos among the media.
	 *
	 * @since 0.2.0
	 *
	 * @return list<Media> Videos, in order.
	 */
	public function videos(): array {
		return array_values( array_filter( $this->media, static fn ( Media $item ): bool => $item->is_video() ) );
	}
}
