<?php
/**
 * What one platform allows.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Adapters;

/**
 * A platform's row of the matrix in docs/PLATFORM-CAPABILITIES.md.
 *
 * The screens read it through REST for counters and hints, and Validator
 * applies it, so a new adapter needs no JavaScript for basic support.
 *
 * @since 0.2.0
 */
final class Capabilities {

	/**
	 * Text is counted in UTF-16 code units, as JavaScript's length does.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const UNIT_CHARACTERS = 'characters';

	/**
	 * Text is counted in grapheme clusters (what a reader sees as one character).
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const UNIT_GRAPHEMES = 'graphemes';

	/**
	 * Threads' rule: characters, except that emoji count as their UTF-8 bytes.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const UNIT_THREADS = 'threads';

	/**
	 * Builds a capability row.
	 *
	 * @since 0.2.0
	 *
	 * @param int               $text_limit         Longest text, in $text_unit.
	 * @param string            $text_unit          One of the UNIT_ constants.
	 * @param int               $text_bytes         Longest text in UTF-8 bytes; 0 for no byte limit.
	 * @param bool              $requires_media     Whether a post must carry media.
	 * @param int               $max_media          Most media items in one post.
	 * @param int               $max_videos         Most videos in one post.
	 * @param bool              $mix_media          Whether images and video may share a post.
	 * @param string[]          $image_types        Accepted image MIME types.
	 * @param string[]          $video_types        Accepted video MIME types.
	 * @param int               $image_bytes        Largest image file.
	 * @param int               $video_bytes        Largest video file.
	 * @param int               $alt_limit          Longest alternative text; 0 when unsupported.
	 * @param bool              $can_edit           Whether a live post's text can be changed.
	 * @param bool              $can_delete         Whether a live post can be deleted.
	 * @param bool              $async              Whether publishing may finish in a later poll.
	 * @param bool              $needs_public_media Whether the platform fetches media from the site's public URLs.
	 * @param float             $image_ratio_min    Narrowest image the platform takes, as width divided by height; 0 for no limit. Since 1.4.0.
	 * @param float             $image_ratio_max    Widest image the platform takes, as width divided by height; 0 for no limit. Since 1.4.0.
	 * @param bool              $embeds             Whether a message can carry an embed (a card with title, description, link and image). Since 1.5.0.
	 * @param bool              $events             Whether the account makes calendar events out of the events of an events plugin. Since 2.0.0.
	 * @param int               $event_description  Longest event description, with its link; 0 for no limit. Since 2.0.0.
	 * @param bool              $event_routes       Whether routes of the platform can be attached to an event. Since 2.0.0.
	 * @param Capabilities|null $event_rules        For a platform that posts messages and makes events: the rules of an event, whose `text_limit` is the longest event name. Null on a platform that makes events only, whose own row holds those rules. Since 2.0.0.
	 */
	public function __construct(
		public readonly int $text_limit,
		public readonly string $text_unit = self::UNIT_CHARACTERS,
		public readonly int $text_bytes = 0,
		public readonly bool $requires_media = false,
		public readonly int $max_media = 0,
		public readonly int $max_videos = 0,
		public readonly bool $mix_media = false,
		public readonly array $image_types = array(),
		public readonly array $video_types = array(),
		public readonly int $image_bytes = 0,
		public readonly int $video_bytes = 0,
		public readonly int $alt_limit = 0,
		public readonly bool $can_edit = false,
		public readonly bool $can_delete = false,
		public readonly bool $async = false,
		public readonly bool $needs_public_media = false,
		public readonly float $image_ratio_min = 0.0,
		public readonly float $image_ratio_max = 0.0,
		public readonly bool $embeds = false,
		public readonly bool $events = false,
		public readonly int $event_description = 0,
		public readonly bool $event_routes = false,
		public readonly ?Capabilities $event_rules = null,
	) {
	}

	/**
	 * The rules an event follows on this platform.
	 *
	 * @since 2.0.0
	 *
	 * @return Capabilities The event's own rules where the platform also posts messages; otherwise this row.
	 */
	public function for_event(): Capabilities {
		return $this->event_rules ?? $this;
	}

	/**
	 * Whether the platform posts messages (as every platform does, except one that makes events only).
	 *
	 * @since 2.0.0
	 *
	 * @return bool False when all it makes is events.
	 */
	public function posts_messages(): bool {
		return ! $this->events || null !== $this->event_rules;
	}

	/**
	 * The row as the REST API returns it.
	 *
	 * @since 0.2.0
	 *
	 * @return array<string, mixed> Every field, by name.
	 */
	public function to_array(): array {
		return array(
			'text_limit'         => $this->text_limit,
			'text_unit'          => $this->text_unit,
			'text_bytes'         => $this->text_bytes,
			'requires_media'     => $this->requires_media,
			'max_media'          => $this->max_media,
			'max_videos'         => $this->max_videos,
			'mix_media'          => $this->mix_media,
			'image_types'        => $this->image_types,
			'video_types'        => $this->video_types,
			'image_bytes'        => $this->image_bytes,
			'video_bytes'        => $this->video_bytes,
			'alt_limit'          => $this->alt_limit,
			'can_edit'           => $this->can_edit,
			'can_delete'         => $this->can_delete,
			'async'              => $this->async,
			'needs_public_media' => $this->needs_public_media,
			'image_ratio_min'    => $this->image_ratio_min,
			'image_ratio_max'    => $this->image_ratio_max,
			'embeds'             => $this->embeds,
			'events'             => $this->events,
			'event_description'  => $this->event_description,
			'event_routes'       => $this->event_routes,
			'event_rules'        => $this->event_rules?->to_array(),
		);
	}
}
