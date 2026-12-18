<?php
/**
 * Decides what a user is shown of a target.
 *
 * See docs/ARCHITECTURE.md, section 4.4: a user who may not view a target's
 * content gets only the account label, the platform and the state. Fields are
 * listed one by one so nothing added to a row later leaks by default (threat 15).
 * Since 2.0.0 the full view names its content with `content_hash`, which the
 * screens send back when the user approves or sends it (threat 6).
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Rest;

use SocialDispatch\Adapters\ContentBuilder;
use SocialDispatch\Access\TargetAuthorizer;
use SocialDispatch\Accounts\AccountRepository;
use SocialDispatch\Adapters\Registry;
use SocialDispatch\Events\EventSync;
use SocialDispatch\Permissions\TargetAbility;
use SocialDispatch\PostTypes\Records;
use SocialDispatch\Targets\EffectiveContent;
use SocialDispatch\Targets\ItemState;
use SocialDispatch\Targets\Target;

/**
 * Serialises targets for REST responses.
 *
 * @since 0.2.0
 */
final class TargetPresenter {

	/**
	 * Builds the presenter.
	 *
	 * @since 0.2.0
	 *
	 * @param TargetAuthorizer  $authorizer Target permission checks.
	 * @param AccountRepository $accounts   Accounts.
	 * @param EffectiveContent  $content    Content resolution.
	 * @param Registry          $registry   The adapters.
	 * @param EventSync|null    $events     Describes a target's event and its dates; since 2.0.0.
	 */
	public function __construct(
		private readonly TargetAuthorizer $authorizer,
		private readonly AccountRepository $accounts,
		private readonly EffectiveContent $content,
		private readonly Registry $registry,
		private readonly ?EventSync $events = null,
	) {
	}

	/**
	 * Whether the user may see the target's content.
	 *
	 * @since 0.2.0
	 *
	 * @param Target $target  The target.
	 * @param int    $user_id The user.
	 * @return bool True when allowed.
	 */
	public function can_view( Target $target, int $user_id ): bool {
		return $this->authorizer->can( $user_id, TargetAbility::ViewContent, $target );
	}

	/**
	 * Whether a target posts a message, rather than only keeping an event in step on its platform.
	 *
	 * @since 2.4.0
	 *
	 * @param Target $target The target.
	 * @return bool False only for an event that goes out as an event alone; true wherever events are not read.
	 */
	public function posts_message( Target $target ): bool {
		return null === $this->events || $this->events->posts_message( $target );
	}

	/**
	 * The target as the user may see it: in full, or label, platform and state only.
	 *
	 * @since 0.2.0
	 *
	 * @param Target $target  The target.
	 * @param int    $user_id The user.
	 * @return array<string, mixed> The response fields.
	 */
	public function present( Target $target, int $user_id ): array {
		$account = $this->accounts->find( $target->account_id );
		$adapter = null === $account ? null : $this->registry->get( $account->platform );
		$partial = array(
			'partial'       => true,
			'account_label' => null === $account ? '' : $account->label,
			'platform'      => null === $account ? '' : $account->platform,
			// The platform's name says no more than its slug, which section 4.4 already allows.
			'platform_name' => null === $adapter ? ( null === $account ? '' : $account->platform ) : $adapter->name(),
			'state'         => $target->state->value,
		);
		if ( ! $this->can_view( $target, $user_id ) ) {
			return $partial;
		}

		$content   = $this->content->resolve( $target );
		$inherited = $this->content->inherited( $target->item_id );
		$actions   = array();
		foreach ( TargetAbility::cases() as $ability ) {
			if ( TargetAbility::ViewContent !== $ability && $this->authorizer->can( $user_id, $ability, $target ) ) {
				$actions[] = $ability->value;
			}
		}

		return array(
			'partial'           => false,
			'id'                => $target->id,
			'item_id'           => $target->item_id,
			'item_title'        => self::item_title( $target->item_id ),
			'item_kind'         => Records::kind( $target->item_id ),
			'account_id'        => $target->account_id,
			'author_id'         => $target->author_id,
			'author_name'       => $target->author_name,
			'override'          => $target->override ?? array(),
			'content'           => $content,
			// Since 2.0.0: names this content when the user approves or sends it, so that what is authorised is what they were shown (threat 6). Only for those who see the content: to anyone else it would confirm a guess at it.
			'content_hash'      => EffectiveContent::hash_of( $content ),
			// What the item itself gives, so the screen can tell inherited content from content changed for this account.
			'inherited'         => $inherited,
			// Since 2.3.0 also the shared media the account leaves out, so the screen can offer to put it back.
			'media_preview'     => self::media_preview( array_values( array_unique( array_merge( $content['media'], $inherited['media'] ) ) ) ),
			'scheduled_at'      => self::date( $target->scheduled_at ),
			'authorized_by'     => $target->authorized_by,
			'authorized_via'    => $target->authorized_via,
			'attempts'          => $target->attempts,
			'remote_url'        => $target->remote_url,
			'last_error'        => $target->last_error,
			'rejection_comment' => $target->rejection_comment,
			'actions'           => $actions,
			// So the screen can say why a live post offers no edit, instead of just showing no button.
			'platform_can_edit' => null !== $adapter && $adapter->capabilities()->can_edit,
			'deletes_left'      => null === $account ? null : self::deletes_left( $account->health ),
			// Since 1.5.0: what an embed's title and description show when the author leaves them alone. Since 2.0.1 only a post visitors can open, or the shared post itself, fills them (threat 20).
			'embed_defaults'    => null !== $adapter && $adapter->capabilities()->embeds ? ContentBuilder::link_card( $content['link'], Records::content_post( $target->item_id ) ) : null,
			'item_status'       => ItemState::of( $target->item_id ),
			// Since 2.0.0: for a target that makes an event, its dates and whether the platform is behind; otherwise null.
			'event'             => null === $this->events ? null : $this->events->summary( $target, $user_id ),
		) + $partial;
	}

	/**
	 * The hash of a target's content as it is stored now: what `content_hash` holds in the target's own response.
	 *
	 * @since 2.0.0
	 *
	 * @param Target $target The target.
	 * @return string 64 hexadecimal characters.
	 */
	public function content_hash( Target $target ): string {
		return $this->content->hash( $target );
	}

	/**
	 * The attachments a target already has to do with: those it posts now, and those its item gives.
	 *
	 * Whoever may view the target sees these already, so an edit may keep
	 * them without a further check (`OverrideInput::usable_media()`).
	 *
	 * @since 2.0.0
	 *
	 * @param Target $target The target.
	 * @return list<int> Attachment IDs.
	 */
	public function known_media( Target $target ): array {
		return array_values( array_unique( array_merge( $this->content->resolve( $target )['media'], $this->content->inherited( $target->item_id )['media'] ) ) );
	}

	/**
	 * What the screens need to show a target's media: a small image, a name and a type.
	 *
	 * Only shown to users who may view the target's content, of which its media is part.
	 *
	 * @since 0.2.0
	 *
	 * @param array<mixed, mixed> $ids Attachment IDs.
	 * @return list<array{id: int, thumb: string, title: string, mime: string, url: string, width: int, height: int, bytes: int}> One entry per attachment that still exists.
	 */
	public static function media_preview( array $ids ): array {
		$out = array();
		foreach ( $ids as $id ) {
			$id         = is_numeric( $id ) ? absint( $id ) : 0;
			$attachment = $id > 0 ? get_post( $id ) : null;
			if ( ! $attachment instanceof \WP_Post || 'attachment' !== $attachment->post_type ) {
				continue;
			}
			// For a video WordPress has no small image of its own; the icon stands in.
			$thumb = wp_get_attachment_image_url( $id, 'thumbnail', true );
			$mime  = get_post_mime_type( $id );
			$url   = wp_get_attachment_url( $id );
			$meta  = wp_get_attachment_metadata( $id );
			$file  = get_attached_file( $id );
			$bytes = is_string( $file ) && is_file( $file ) ? filesize( $file ) : false;
			$out[] = array(
				'id'     => $id,
				'thumb'  => false === $thumb ? '' : $thumb,
				'title'  => EffectiveContent::plain_title( $attachment ),
				'mime'   => false === $mime ? '' : $mime,
				// Since 1.4.0: what the Convert and Crop controls need. The address is the Media Library's own public one.
				'url'    => false === $url ? '' : $url,
				'width'  => is_array( $meta ) ? absint( $meta['width'] ?? 0 ) : 0,
				'height' => is_array( $meta ) ? absint( $meta['height'] ?? 0 ) : 0,
				'bytes'  => false === $bytes ? 0 : $bytes,
			);
		}
		return $out;
	}

	/**
	 * How many deletes a platform with a daily delete allowance has left, as of its last check.
	 *
	 * @since 0.2.0
	 *
	 * @param array<string, mixed> $health The account's stored health facts.
	 * @return int|null The number left; null when the platform reports no such allowance.
	 */
	public static function deletes_left( array $health ): ?int {
		$quota = $health['quota'] ?? null;
		if ( ! is_array( $quota ) || ! is_int( $quota['deletes_total'] ?? null ) || ! is_int( $quota['deletes_used'] ?? null ) ) {
			return null;
		}
		return max( 0, $quota['deletes_total'] - $quota['deletes_used'] );
	}

	/**
	 * Formats a Unix time as a UTC RFC 3339 date-time.
	 *
	 * @since 0.2.0
	 *
	 * @param int|null $timestamp Unix time.
	 * @return string|null The date-time, or null.
	 */
	public static function date( ?int $timestamp ): ?string {
		return null === $timestamp ? null : gmdate( 'Y-m-d\TH:i:s\Z', $timestamp );
	}

	/**
	 * A short name for an item: its title, or the start of a social post's text.
	 *
	 * @since 0.2.0
	 * @since 1.2.0 An attached record is named after the post it announces, or the copy of its title once that post is gone.
	 *
	 * @param int $item_id The WordPress item.
	 * @return string Plain text; '' when the item is gone.
	 */
	public static function item_title( int $item_id ): string {
		$source = Records::source( $item_id );
		$post   = get_post( $source > 0 && get_post( $source ) instanceof \WP_Post ? $source : $item_id );
		if ( ! $post instanceof \WP_Post ) {
			return '';
		}
		$title = '' !== $post->post_title ? $post->post_title : $post->post_content;
		return wp_html_excerpt( EffectiveContent::plain( $title ), 80, '…' );
	}
}
