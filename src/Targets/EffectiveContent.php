<?php
/**
 * Works out what a target will actually post.
 *
 * See docs/ARCHITECTURE.md, section 2 ("Base content versus override"): the
 * item's base content merged with the target's override.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Targets;

use SocialDispatch\Adapters\Embed;
use SocialDispatch\Database\Schema;
use SocialDispatch\Events\EventContent;
use SocialDispatch\Media\ImageEdit;
use SocialDispatch\PostTypes\Records;
use SocialDispatch\PostTypes\SocialPost;
use SocialDispatch\Workflow\ContentInspector;

/**
 * Resolves, fingerprints and minimally validates a target's content.
 *
 * Platform-specific rules (lengths, media limits) come with the adapters; in
 * the meantime this only refuses content with nothing to post.
 *
 * @since 0.2.0
 */
final class EffectiveContent implements ContentInspector {

	/**
	 * Builds the resolver.
	 *
	 * @since 2.0.0
	 *
	 * @param EventContent|null $events Reads the event behind an item; null where events play no part.
	 */
	public function __construct( private readonly ?EventContent $events = null ) {
	}

	/**
	 * The resolved content: text, ordered media attachment IDs, alt text by attachment, and link.
	 *
	 * @since 0.2.0
	 *
	 * @param Target $target The target.
	 * @return array{text: string, media: list<int>, alt: array<int, string>, link: string, edits?: array<int, array<string, mixed>>, embed?: array{title?: string, description?: string, color?: int}, event?: array<string, mixed>} The content; `edits` only when an image is converted or cropped, `embed` only when the message is sent as an embed, `event` only when the target makes an event.
	 */
	public function resolve( Target $target ): array {
		$base     = self::base( $target->item_id );
		$override = $target->override ?? array();

		$text  = is_string( $override['text'] ?? null ) ? $override['text'] : $base['text'];
		$link  = is_string( $override['link'] ?? null ) ? $override['link'] : $base['link'];
		$media = $base['media'];
		if ( is_array( $override['media'] ?? null ) ) {
			$media = array();
			foreach ( $override['media'] as $id ) {
				$id = Schema::int( $id );
				if ( $id > 0 ) {
					$media[] = $id;
				}
			}
		}
		$alt = array();
		if ( is_array( $override['alt'] ?? null ) ) {
			foreach ( $override['alt'] as $id => $value ) {
				if ( is_string( $value ) ) {
					$alt[ absint( $id ) ] = $value;
				}
			}
			ksort( $alt );
		}

		$resolved = array(
			'text'  => $text,
			'media' => $media,
			'alt'   => $alt,
			'link'  => $link,
		);
		// Since 1.4.0. Left out when there are none, so content approved before then keeps its hash.
		$edits = self::edits( $override['edits'] ?? null, $media );
		if ( array() !== $edits ) {
			$resolved['edits'] = $edits;
		}
		// Since 1.5.0, likewise only when the embed is on: its settings are part of what is approved.
		$embed = Embed::settings( $override['embed'] ?? null );
		if ( null !== $embed ) {
			$resolved['embed'] = $embed;
		}
		// Since 2.0.0, only for an event shared to an account that makes events: when and where it is are part of what is approved.
		$event = null === $this->events ? null : $this->events->resolve( $target, $link );
		if ( null !== $event ) {
			$resolved['event'] = $event;
		}
		return $resolved;
	}

	/**
	 * Reads how each image is converted or cropped, for the images the target posts.
	 *
	 * @since 1.4.0
	 *
	 * @param mixed $stored The override's `edits`.
	 * @param int[] $media  The attachment IDs the target posts.
	 * @return array<int, array<string, mixed>> Each edit in its stored shape, by attachment ID, in ID order.
	 */
	private static function edits( mixed $stored, array $media ): array {
		if ( ! is_array( $stored ) ) {
			return array();
		}
		$edits = array();
		foreach ( $stored as $id => $data ) {
			$id   = absint( $id );
			$edit = ImageEdit::from( $data );
			// An edit of an image the target no longer posts changes nothing that is sent.
			if ( null !== $edit && in_array( $id, $media, true ) ) {
				$edits[ $id ] = $edit->to_array();
			}
		}
		ksort( $edits );
		return $edits;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.2.0
	 *
	 * @param Target $target The target.
	 * @return string SHA-256 of the resolved content in a fixed key order.
	 */
	public function hash( Target $target ): string {
		return self::hash_of( $this->resolve( $target ) );
	}

	/**
	 * The hash of content that is resolved already.
	 *
	 * @since 2.0.0
	 *
	 * @param array<string, mixed> $resolved What `resolve()` returned.
	 * @return string SHA-256 of the content in a fixed key order, as 64 hexadecimal characters.
	 */
	public static function hash_of( array $resolved ): string {
		$encoded = wp_json_encode( $resolved );
		return hash( 'sha256', false === $encoded ? '' : $encoded );
	}

	/**
	 * {@inheritDoc}
	 *
	 * The dates stand beside the hash because a series' hash leaves them
	 * out, so that new dates go out under the approval the series has. An
	 * edit of what is live is another matter: it moves and removes dates,
	 * and may only do so as far as its giver saw.
	 *
	 * @since 2.0.1
	 *
	 * @param Target   $target The target.
	 * @param int|null $now    The current Unix time; null for the system clock.
	 * @return array{hash: string, dates: array<int|string, array{0: int, 1: int}>} The content's hash and, for an event, the start and end of each of its dates by the date's key.
	 */
	public function snapshot( Target $target, ?int $now = null ): array {
		$dates   = array();
		$details = null === $this->events ? null : $this->events->details( $target, $now );
		foreach ( null === $details ? array() : $details->occurrences as $occurrence ) {
			$dates[ $occurrence->key ] = array( $occurrence->start, $occurrence->end );
		}
		return array(
			'hash'  => $this->hash( $target ),
			'dates' => $dates,
		);
	}

	/**
	 * Tells whether a target's content is still what an edit of its live post was agreed for.
	 *
	 * The content must hash as it did, and every date the event had must be
	 * when it was. A date that is no longer listed has either begun, which is
	 * only time passing (a series lists what is to come), or was taken away,
	 * which is a change. A date that is new is not one: a series' dates go
	 * out under the approval it has.
	 *
	 * @since 2.0.1
	 *
	 * @param Target $target The target, as it is now.
	 * @param mixed  $agreed What `snapshot()` gave when the edit was agreed, as stored with the edit; anything else for an edit queued before 2.0.1.
	 * @param int    $now    The current Unix time.
	 * @return bool False when the content changed since; true when it stands, and for an edit that names no content.
	 */
	public function stands( Target $target, mixed $agreed, int $now ): bool {
		if ( ! is_array( $agreed ) || ! is_string( $agreed['hash'] ?? null ) ) {
			return true;
		}
		$current = $this->snapshot( $target, $now );
		if ( ! hash_equals( $agreed['hash'], $current['hash'] ) ) {
			return false;
		}
		foreach ( is_array( $agreed['dates'] ?? null ) ? $agreed['dates'] : array() as $key => $span ) {
			$start = is_array( $span ) ? Schema::int( $span[0] ?? 0 ) : 0;
			$end   = is_array( $span ) ? Schema::int( $span[1] ?? 0 ) : 0;
			$date  = $current['dates'][ $key ] ?? null;
			if ( null === $date ? $start > $now : array( $start, $end ) !== $date ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.2.0
	 *
	 * @param Target $target The target.
	 * @return string|null A user-safe reason, or null when valid.
	 */
	public function problem( Target $target ): ?string {
		$content = $this->resolve( $target );
		if ( '' === trim( $content['text'] ) && array() === $content['media'] && '' === $content['link'] ) {
			return __( 'There is nothing to post: add text, media or a link.', 'social-dispatch' );
		}
		return null;
	}

	/**
	 * The content a target of this item posts when it overrides nothing.
	 *
	 * Lets the screens show which parts of a target's content come from the
	 * item and which were changed for one account.
	 *
	 * @since 0.2.0
	 *
	 * @param int $item_id The WordPress item.
	 * @return array{text: string, media: list<int>, link: string} The item's own content.
	 */
	public function inherited( int $item_id ): array {
		return self::base( $item_id );
	}

	/**
	 * A post's title as plain text, the way its author typed it.
	 *
	 * `get_the_title()` gives the title as a web page shows it: with curly
	 * quotes and dashes as HTML entities (`&#8211;`), and with "Private:" in
	 * front. A platform takes text, not HTML, and would show those entities
	 * letter by letter.
	 *
	 * @since 2.0.0
	 *
	 * @param \WP_Post $post The post.
	 * @return string The title without tags, with its HTML entities turned into the characters they stand for.
	 */
	public static function plain_title( \WP_Post $post ): string {
		return self::plain( $post->post_title );
	}

	/**
	 * Turns a piece of a post into plain text.
	 *
	 * @since 2.0.0
	 *
	 * @param string $html Text as WordPress stores it, which may hold tags and HTML entities.
	 * @return string The text without tags, with its HTML entities turned into the characters they stand for.
	 */
	public static function plain( string $html ): string {
		// Tags go first, so that a tag an author typed as text (`&lt;b&gt;`) stays text.
		return trim( html_entity_decode( wp_strip_all_tags( $html, true ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	/**
	 * The item's base content.
	 *
	 * @since 0.2.0
	 * @since 1.2.0 An attached record gives its source's content.
	 *
	 * @param int $item_id The WordPress item.
	 * @return array{text: string, media: list<int>, link: string} The base content.
	 */
	private static function base( int $item_id ): array {
		// An attached record announces its source exactly as the source was announced before records existed, so approved content keeps its hash.
		$post = get_post( Records::content_post( $item_id ) );
		if ( ! $post instanceof \WP_Post ) {
			return array(
				'text'  => '',
				'media' => array(),
				'link'  => '',
			);
		}
		$thumbnail = absint( get_post_thumbnail_id( $post ) );

		// A social post is its own content; a shared post is announced with its title and link.
		if ( SocialPost::TYPE === $post->post_type ) {
			return array(
				'text'  => $post->post_content,
				'media' => $thumbnail > 0 ? array( $thumbnail ) : array(),
				'link'  => '',
			);
		}
		$link = get_permalink( $post );
		return array(
			'text'  => self::plain_title( $post ),
			'media' => $thumbnail > 0 ? array( $thumbnail ) : array(),
			'link'  => false === $link ? '' : $link,
		);
	}
}
